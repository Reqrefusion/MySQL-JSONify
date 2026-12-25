<?php

/** JSON API entry point. Every answer, including errors, leaves from here. */
require_once __DIR__ . '/config.php';

function sendCors($allowed): void
{
    if (!$allowed) {
        return;
    }
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($allowed === '*') {
        header('Access-Control-Allow-Origin: *');
    } else {
        header('Vary: Origin');
        if (!in_array($origin, (array)$allowed, true)) {
            return;
        }
        header('Access-Control-Allow-Origin: ' . $origin);
    }
    header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Authorization, Content-Type');
    header('Access-Control-Max-Age: 600');
}

function handle(array $obj): array
{
    $request = new DataHandler();
    $connect = new Connect($obj['database']);
    $obj = Relations::expand($obj, $connect);
    $journal = new Journal($connect, $obj);
    $auth = new Auth($obj, $connect, $journal);
    $login = $obj['login'] ?? array();
    $known = isset($obj['paths'][$request->path]);
    $statement = $request->params['statement'] ?? '';

    if ($request->method === 'POST' && ($statement === 'login' || ($request->path === 'login' && !$known))) {
        return array('info' => array('login' => $auth->login($request->body)), 'data' => array());
    }

    $auth->identify();
    $journal->actor($auth->userId, $auth->username);
    $permissions = new Permissions($connect, $obj['permissionsTable'] ?? 'permissions',
        $login['roles'] ?? array(), $auth->userId, $auth->roles, $auth->identified);
    $resource = function (string $name) use ($obj, $login, $connect, $auth, $permissions) {
        $conf = $obj['paths'][$name];
        // Nobody rewrites history: the log can only be read.
        if (in_array(strtolower($conf['name']), array(strtolower($obj['logTable'] ?? 'logs'),
            Catalog::RESOURCES, Catalog::FIELDS), true)) {
            $conf['readonly'] = true;
        }
        return new Resource($name, $conf, $obj['paths'], $login, $connect, $auth, $permissions, $obj['guarded']);
    };
    if ($request->path === 'openapi.json' && !$known && $request->method === 'GET') {
        Catalog::sync($obj['paths'], $connect);
        $names = array_map('strval', array_keys($obj['paths']));
        return OpenApi::build(array_map($resource, $names), $resource, $connect, $_SERVER['SCRIPT_NAME'], (bool)$login);
    }
    if (!$known) {
        throw new ApiException('Unknown path', 404);
    }

    $resource = $resource($request->path);
    $sql = new SQLify($resource, $request, $connect, (int)($obj['maxLimit'] ?? 1000), $journal);
    switch ($request->method) {
        case 'GET':
        case 'HEAD':
            return $sql->select();
        case 'PUT':
        case 'PATCH':
            return $sql->update();
        case 'DELETE':
            return $sql->delete();
        case 'POST':
            // Some hosts block PUT and DELETE; POST with `statement` replaces them.
            if ($statement === 'update' || $statement === 'delete') {
                $id = $resource->idCol === null ? null : ($request->body[$resource->idCol] ?? null);
                return $sql->$statement($id);
            }
            if ($statement !== '' && $statement !== 'insert') {
                throw new ApiException('Unknown statement');
            }
            if ($request->pathId !== null) {
                throw new ApiException('Use PATCH to change an existing row', 405);
            }
            $answer = $sql->insert();
            http_response_code(201);
            return $answer;
    }
    throw new ApiException('Method not allowed', 405, array('Allow: GET, POST, PUT, PATCH, DELETE'));
}

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

try {
    $obj = loadConfig();
    sendCors($obj['allowOrigin'] ?? null);
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
    $answer = handle($obj);
} catch (ApiException $e) {
    http_response_code($e->status);
    foreach ($e->headers as $line) {
        header($line);
    }
    // header('WWW-Authenticate') may change the status, so set it last.
    http_response_code($e->status);
    $answer = array('error' => $e->getMessage());
} catch (Throwable $e) {
    error_log('[MySQL-JSONify] ' . $e);
    http_response_code(500);
    $answer = array('error' => 'Internal error');
}
echo json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
