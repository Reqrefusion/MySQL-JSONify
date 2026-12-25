<?php

/**
 * Describes the API in the OpenAPI 3 format, limited to what the current
 * caller may do. Import it into Postman, Insomnia or Swagger UI; the
 * bundled index.php uses it as well.
 */
class OpenApi
{
    /** @param Resource[] $resources */
    public static function build(array $resources, callable $resource, Connect $db, string $server,
        bool $login): array
    {
        $paths = array();
        foreach ($resources as $res) {
            $ops = array_values(array_filter(array('select', 'insert', 'update', 'delete'), array($res, 'allows')));
            if (!$ops) {
                continue;
            }
            $can = array_flip($ops);
            $body = function (string $op) use ($res) {
                return array('required' => true, 'content' => array('application/json' => array(
                    'schema' => array('type' => 'object', 'properties' => self::properties($res, $op)))));
            };
            $collection = array('x-table' => array(
                'path' => $res->path, 'title' => $res->conf['title'] ?? $res->path, 'id' => $res->idCol,
                'operations' => $ops, 'deleteScope' => $res->scope('delete'),
                'menu' => $res->conf['menu'] ?? true,
                'columns' => self::columns($res, $resource, $db)));
            $item = array('parameters' => array(array('name' => 'id', 'in' => 'path', 'required' => true,
                'schema' => array('type' => 'string'))));

            if (isset($can['select'])) {
                $collection['get'] = self::operation($res, 'List rows') + array('parameters' => self::query());
                $item['get'] = self::operation($res, 'Read one row');
            }
            if (isset($can['insert'])) {
                $collection['post'] = self::operation($res, 'Add a row', '201') + array('requestBody' => $body('insert'));
            }
            if (isset($can['update'])) {
                $item['patch'] = self::operation($res, 'Change a row') + array('requestBody' => $body('update'));
            }
            if (isset($can['delete'])) {
                $item['delete'] = self::operation($res, 'Delete a row');
            }
            $paths['/' . $res->path] = $collection;
            if ($res->idCol !== null) {
                $paths['/' . $res->path . '/{id}'] = $item;
            }
        }
        if ($login) {
            $text = array('type' => 'string');
            $paths['/login'] = array('post' => array('summary' => 'Get a token',
                'requestBody' => array('required' => true, 'content' => array('application/json' => array(
                    'schema' => array('type' => 'object', 'required' => array('username', 'password'),
                        'properties' => array('username' => $text, 'password' => $text))))),
                'responses' => array('200' => array('description' => 'Token in info.login.token'))));
        }
        return array(
            'openapi' => '3.0.3',
            'info' => array('title' => 'MySQL-JSONify', 'version' => '5.0.0'),
            'servers' => array(array('url' => $server)),
            'components' => array('securitySchemes' => array(
                'bearer' => array('type' => 'http', 'scheme' => 'bearer', 'bearerFormat' => 'JWT'))),
            'security' => array(new stdClass(), array('bearer' => array())),
            'paths' => $paths ?: new stdClass(),
        );
    }

    private static function operation(Resource $res, string $summary, string $status = '200'): array
    {
        return array('tags' => array($res->path), 'summary' => $summary, 'responses' => array(
            $status => array('description' => 'OK', 'content' => array('application/json' => array(
                'schema' => array('type' => 'object', 'properties' => array(
                    'info' => array('type' => 'object'),
                    'data' => array('type' => 'array', 'items' => array('type' => 'object',
                        'properties' => self::properties($res, 'select')))))))),
            'default' => array('description' => '{"error": "message"}')));
    }

    private static function query(): array
    {
        $out = array();
        foreach (array('select' => 'Columns, e.g. name,price', 'order' => 'e.g. price,desc',
            'search' => 'Text to find in any column', 'filter' => 'e.g. laptop,category,eq', 'limit' => 'Rows per page',
            'page' => 'Page number, from 1', 'offset' => 'Rows to skip') as $name => $text) {
            $number = in_array($name, array('limit', 'page', 'offset'), true);
            $out[] = array('name' => $name, 'in' => 'query', 'description' => $text,
                'schema' => array('type' => $number ? 'integer' : 'string'));
        }
        return $out;
    }

    private static function jsonType(string $type): string
    {
        if (strpos($type, 'int') !== false || $type === 'year') {
            return 'integer';
        }
        // DECIMAL is sent as text so that no digits are lost.
        return in_array($type, array('float', 'double'), true) ? 'number' : 'string';
    }

    /** Request or response properties for one action. */
    private static function properties(Resource $res, string $op)
    {
        $names = $op === 'select' ? array_merge($res->columns, $res->masked) : array_keys($res->writable($op));
        $out = array();
        foreach ($res->schema as $name => $c) {
            if (in_array($name, $names, true)) {
                $secret = in_array($name, $res->hashed, true);
                $type = $c['type'] === 'list'
                    ? array('type' => 'array', 'items' => array('type' => 'string'))
                    : array('type' => self::jsonType($c['type']));
                $out[$name] = $type + array('nullable' => $c['nullable'])
                    + ($c['options'] !== null ? array('enum' => $c['options']) : array())
                    + ($secret ? array('format' => 'password', 'writeOnly' => true) : array());
            }
        }
        return $out ?: new stdClass();
    }

    /** The rows a field can point to, as far as the caller may see them. */
    private static function choices(array $rel, callable $resource, Connect $db): ?array
    {
        $target = $resource((string)$rel['to']);
        if (!in_array($rel['label'], $target->columns, true)) {
            return null;
        }
        $sql = 'SELECT v.' . backTick($rel['id']) . ' AS id, v.' . backTick($rel['label']) . ' AS label FROM ' .
            backTick($target->table) . ' AS v';
        $params = array();
        if ($target->readOwnOnly) {
            $sql .= ' WHERE ' . $target->ownCondition();
            $params[] = $target->userId();
        }
        return $db->rows($sql . ' ORDER BY 2 LIMIT 500', $params);
    }

    private static function columns(Resource $res, callable $resource, Connect $db): array
    {
        $insert = $res->writable('insert');
        $update = $res->writable('update');
        $out = array();
        foreach ($res->schema as $name => $c) {
            $visible = in_array($name, $res->columns, true) || in_array($name, $res->masked, true);
            $insertable = isset($insert[$name]) && !($name === $res->owner && $res->fillsOwner());
            $rel = $res->relations[$name] ?? $res->links[$name] ?? null;
            $choices = $rel && isset($rel['to']) ? self::choices($rel, $resource, $db) : null;
            if ($visible || $insertable || isset($update[$name])) {
                $out[] = array('name' => $name, 'label' => $res->conf['labels'][$name] ?? $name,
                    'multiple' => $c['type'] === 'list', 'choices' => $choices,
                    'type' => $c['type'], 'visible' => $visible,
                    'sortable' => in_array($name, $res->columns, true),
                    'secret' => in_array($name, $res->hashed, true), 'insertable' => $insertable,
                    'update' => $update[$name] ?? 'no', 'options' => $c['options'], 'nullable' => $c['nullable'],
                    'required' => !$c['nullable'] && !$c['hasDefault'], 'maxLength' => $c['maxLength']);
            }
        }
        $order = array_flip(array_keys((array)($res->conf['labels'] ?? array())));
        if ($order) {
            $place = function (array $c) use ($order, $res) {
                return $c['name'] === $res->idCol ? -1 : ($order[$c['name']] ?? 1000);
            };
            usort($out, function ($a, $b) use ($place) {
                return $place($a) <=> $place($b);
            });
        }
        return $out;
    }
}
