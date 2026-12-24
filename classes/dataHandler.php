<?php

/**
 * One configured path (table) as seen by the current caller: which columns
 * exist, what the caller may do, and which rows they are limited to.
 */
class Resource
{
    public string $path;
    public string $table;
    public array $conf;
    public array $schema;
    /** Columns that may be returned, filtered and sorted. */
    public array $columns;
    public ?string $idCol = null;
    /** Columns whose values are stored as password hashes. */
    public array $hashed = array();
    /** Columns the caller may not write: column => required level. */
    public array $protected = array();

    private Auth $auth;

    public function __construct(string $path, array $conf, array $login, Connect $connect, Auth $auth)
    {
        $this->path = $path;
        $this->conf = $conf;
        $this->auth = $auth;
        $this->table = $conf['name'];
        $this->schema = $connect->schema($this->table);
        $names = array_keys($this->schema);

        $hidden = (array)($conf['hidden'] ?? array());
        $this->hashed = (array)($conf['hashed'] ?? array());
        $this->protected = (array)($conf['notUpdate'] ?? array());
        if ($login && strcasecmp($login['table'], $this->table) === 0) {
            // Safe defaults for the users table, even if nothing is configured.
            $hidden[] = $login['password'];
            $this->hashed[] = $login['password'];
            $this->protected += array($login['authorityLevel'] => 0);
        }
        $this->columns = array_values(array_diff($names, $hidden));

        $primary = array_keys(array_filter($this->schema, function ($c) {
            return $c['primary'];
        }));
        if (isset($conf['key'])) {
            $this->idCol = arrayCheck($conf['key'], $names);
        } elseif (count($primary) === 1) {
            $this->idCol = $primary[0];
        } elseif (!$primary) {
            $this->idCol = arrayCheck('id', $names);
        } // a key made of several columns cannot be addressed by one id
    }

    /** Reads are public and writes are admin-only unless configured. */
    public function allows(string $op): bool
    {
        $required = isset($this->conf[$op]) ? (int)$this->conf[$op]
            : ($op === 'select' ? $this->auth->guestLevel : 0);
        return $this->auth->level <= $required;
    }

    public function requirePermission(string $op): void
    {
        if (!$this->allows($op)) {
            throw $this->auth->identified
                ? new ApiException("You are not allowed to $op here", 403)
                : new ApiException('Please log in first', 401, array('WWW-Authenticate: Bearer'));
        }
    }

    /** Values that limit the caller to their own rows: column => user id. */
    public function ownership(string $op): array
    {
        $limits = array();
        $owner = $this->conf['owner'] ?? null;
        if ($owner && ($op !== 'select' || !empty($owner['read']))
            && $this->auth->level > (int)($owner['bypassLevel'] ?? 0)) {
            $limits[$owner['column']] = $this->auth->userId;
        }
        if ($op === 'update') { // older spelling, updates only
            foreach ((array)($this->conf['ifUpdate'] ?? array()) as $col => $level) {
                if ($this->auth->level > (int)$level) {
                    $limits[$col] = $this->auth->userId;
                }
            }
        }
        if ($limits && $this->auth->userId === null) {
            throw new ApiException('Please log in first', 401, array('WWW-Authenticate: Bearer'));
        }
        return $limits;
    }

    /** Columns filled in automatically for this caller (never throws). */
    public function ownershipPreview(): array
    {
        $owner = $this->conf['owner'] ?? null;
        return $owner && $this->auth->level > (int)($owner['bypassLevel'] ?? 0)
            ? array($owner['column'] => true) : array();
    }

    public function mayWrite(string $col): bool
    {
        return !isset($this->protected[$col]) || $this->auth->level <= (int)$this->protected[$col];
    }

    /** Validate an id; MySQL would otherwise read "5abc" as 5. */
    public function id($value): string
    {
        if ($this->idCol === null) {
            throw new ApiException('This table has no single id column');
        }
        if (!is_scalar($value) || (string)$value === '') {
            throw new ApiException('Invalid id');
        }
        $value = (string)$value;
        if (strpos($this->schema[$this->idCol]['type'], 'int') !== false
            && !preg_match('/^-?\d+$/', $value)) {
            throw new ApiException('Invalid id');
        }
        return $value;
    }
}

/** Parses the HTTP request: path, id, query parameters and body. */
class DataHandler
{
    private const PARAMS = array('select', 'order', 'id', 'filter', 'search', 'limit',
        'offset', 'page', 'statement', 'token');

    public string $method;
    public string $path = '';
    /** Id taken from /path/id, or null. */
    public ?string $pathId = null;
    public array $params = array();
    public array $where = array();
    public array $body;

    public function __construct()
    {
        $this->method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $this->parsePath();

        foreach (self::PARAMS as $name) {
            if (isset($_GET[$name])) {
                if (!is_string($_GET[$name])) {
                    throw new ApiException("Parameter '$name' must be a single value");
                }
                $this->params[$name] = $_GET[$name];
            }
        }
        foreach (array('limit', 'offset', 'page') as $name) {
            if (($this->params[$name] ?? '') === '') {
                unset($this->params[$name]);
            } elseif (!ctype_digit($this->params[$name]) || strlen($this->params[$name]) > 12) {
                throw new ApiException("Parameter '$name' must be a whole number");
            }
        }
        if (isset($_GET['where'])) {
            if (!is_array($_GET['where'])) {
                throw new ApiException('Use where[column]=value');
            }
            $this->where = $_GET['where'];
        }
        $this->body = $this->parseBody();
    }

    private function parsePath(): void
    {
        $url = (string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        $pos = strpos($url, '/api.php');
        if ($pos !== false) {
            $rest = substr($url, $pos + strlen('/api.php'));
        } else { // rewritten URL such as /api/products/5
            $rest = $_SERVER['PATH_INFO'] ?? '/' . basename($url);
        }
        $parts = array_map('rawurldecode', explode('/', trim($rest, '/')));
        if (count($parts) > 2) {
            throw new ApiException('Unknown path', 404);
        }
        $this->path = $parts[0];
        $this->pathId = isset($parts[1]) && $parts[1] !== '' ? $parts[1] : null;
    }

    private function parseBody(): array
    {
        if ($this->method === 'GET' || $this->method === 'HEAD') {
            return array();
        }
        $type = strtolower($_SERVER['CONTENT_TYPE'] ?? '');
        if (strpos($type, 'json') !== false) {
            $raw = (string)file_get_contents('php://input');
            $body = $raw === '' ? array() : json_decode($raw, true);
            if (!is_array($body)) {
                throw new ApiException('Malformed JSON body');
            }
        } elseif ($this->method === 'POST') {
            $body = $_POST;
        } else { // PHP only fills $_POST for POST requests
            parse_str((string)file_get_contents('php://input'), $body);
        }
        foreach ($body as $key => $value) {
            if (is_array($value)) {
                throw new ApiException("Field '$key' must be a single value");
            }
        }
        // Older clients send update values in the URL: PUT ?id=1&price=5
        if ($this->method === 'PUT' && !$body) {
            foreach (array_diff_key($_GET, array_flip(self::PARAMS), array('where' => 1)) as $k => $v) {
                if (is_string($v)) {
                    $body[$k] = $v;
                }
            }
        }
        return $body;
    }
}
