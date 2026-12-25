<?php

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
