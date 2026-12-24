<?php

/**
 * Describes the API in the OpenAPI 3 format, limited to what the current
 * caller may do. Import it into Postman, Insomnia or Swagger UI; the
 * bundled index.php uses it as well.
 */
class OpenApi
{
    /** @param Resource[] $resources */
    public static function build(array $resources, string $server, bool $login): array
    {
        $paths = array();
        foreach ($resources as $res) {
            $ops = array_values(array_filter(array('select', 'insert', 'update', 'delete'), array($res, 'allows')));
            if (!$ops) {
                continue;
            }
            $can = array_flip($ops);
            $body = array('required' => true, 'content' => array('application/json' => array(
                'schema' => array('type' => 'object', 'properties' => self::properties($res, true)))));
            $collection = array('x-table' => array(
                'path' => $res->path, 'id' => $res->idCol, 'operations' => $ops, 'columns' => self::columns($res)));
            $item = array('parameters' => array(array('name' => 'id', 'in' => 'path', 'required' => true,
                'schema' => array('type' => 'string'))));

            if (isset($can['select'])) {
                $collection['get'] = self::operation($res, 'List rows') + array('parameters' => self::query());
                $item['get'] = self::operation($res, 'Read one row');
            }
            if (isset($can['insert'])) {
                $collection['post'] = self::operation($res, 'Add a row', '201') + array('requestBody' => $body);
            }
            if (isset($can['update'])) {
                $item['patch'] = self::operation($res, 'Change a row') + array('requestBody' => $body);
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
            'info' => array('title' => 'MySQL-JSONify', 'version' => '4.0.0'),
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
                        'properties' => self::properties($res, false)))))))),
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

    private static function writable(Resource $res, array $c): bool
    {
        return !$c['autoIncrement'] && !$c['generated'] && $res->mayWrite($c['name'])
            && !isset($res->ownershipPreview()[$c['name']]);
    }

    private static function properties(Resource $res, bool $forWrite)
    {
        $out = array();
        foreach ($res->schema as $name => $c) {
            $secret = in_array($name, $res->hashed, true);
            if ($forWrite ? (self::writable($res, $c) && ($secret || in_array($name, $res->columns, true)))
                : in_array($name, $res->columns, true)) {
                $out[$name] = array('type' => self::jsonType($c['type']), 'nullable' => $c['nullable'])
                    + ($secret ? array('format' => 'password', 'writeOnly' => true) : array());
            }
        }
        return $out ?: new stdClass();
    }

    private static function columns(Resource $res): array
    {
        $out = array();
        foreach ($res->schema as $name => $c) {
            $visible = in_array($name, $res->columns, true);
            $secret = in_array($name, $res->hashed, true);
            if ($visible || ($secret && ($res->allows('insert') || $res->allows('update')))) {
                $out[] = array('name' => $name, 'type' => $c['type'], 'visible' => $visible, 'secret' => $secret,
                    'writable' => self::writable($res, $c), 'nullable' => $c['nullable'],
                    'required' => !$c['nullable'] && !$c['hasDefault'], 'maxLength' => $c['maxLength']);
            }
        }
        return $out;
    }
}
