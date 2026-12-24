<?php

/**
 * Loads the library and the configuration into $obj.
 *
 * The configuration is details.php, or the file named by the environment
 * variable JSONIFY_CONFIG (handy for keeping it outside the web folder).
 * Create a `.debug` file next to this one to show PHP errors while developing.
 */
error_reporting(E_ALL);
ini_set('display_errors', file_exists(__DIR__ . '/.debug') ? '1' : '0');
ini_set('log_errors', '1');

require_once __DIR__ . '/classes/ApiException.php';
require_once __DIR__ . '/classes/functions.php';
require_once __DIR__ . '/classes/Connect.php';
require_once __DIR__ . '/classes/RateLimiter.php';
require_once __DIR__ . '/classes/Auth.php';
require_once __DIR__ . '/classes/dataHandler.php';
require_once __DIR__ . '/classes/SQLify.php';
require_once __DIR__ . '/classes/OpenApi.php';
require_once __DIR__ . '/jwt.php';
require_once __DIR__ . '/headerToken.php';

function loadConfig(): array
{
    $file = getenv('JSONIFY_CONFIG') ?: __DIR__ . '/details.php';
    $conf = is_file($file) ? include $file : null;
    $problem = null;
    if (!is_array($conf)) {
        $problem = "$file is missing; run: php tools/setup.php";
    } elseif (!is_string($conf['serverKey'] ?? null) || strlen($conf['serverKey']) < 32
        || strpos($conf['serverKey'], 'CHANGE-ME') === 0) {
        // With a known key anybody could create an admin token.
        $problem = 'serverKey must be your own random value of at least 32 characters';
    } elseif (empty($conf['database']) || !is_array($conf['paths'] ?? null)) {
        $problem = 'database or paths is missing from the configuration';
    }
    if ($problem !== null) {
        error_log('[MySQL-JSONify] ' . $problem);
        throw new ApiException('Server is not configured yet (see the PHP error log)', 500);
    }
    return $conf;
}
