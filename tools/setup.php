<?php

/** Creates details.php by asking a few questions: php tools/setup.php */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$target = getenv('JSONIFY_CONFIG') ?: dirname(__DIR__) . '/details.php';
if (file_exists($target)) {
    fwrite(STDERR, "$target already exists. Remove it first to start over.\n");
    exit(1);
}

function ask(string $question, string $default = '', bool $secret = false): string
{
    echo $question . ($default !== '' ? " [$default]" : '') . ': ';
    $hide = $secret && DIRECTORY_SEPARATOR === '/' && stream_isatty(STDIN);
    if ($hide) {
        shell_exec('stty -echo');
    }
    $line = fgets(STDIN);
    if ($hide) {
        shell_exec('stty echo');
        echo "\n";
    }
    if ($line === false) {
        fwrite(STDERR, "\nStopped, nothing was written.\n");
        exit(1);
    }
    $line = rtrim($line, "\r\n");
    return $line === '' ? $default : $line;
}

function yes(string $question, bool $default): bool
{
    return stripos(ask("$question (y/n)", $default ? 'y' : 'n'), 'y') === 0;
}

$db = array(
    'host' => ask('Database server', 'localhost'),
    'port' => (int)ask('Port', '3306'),
    'dbname' => ask('Database name'),
    'username' => ask('Database user'),
    'password' => ask('Database password', '', true),
);
try {
    $pdo = new PDO("mysql:host={$db['host']};port={$db['port']};dbname={$db['dbname']};charset=utf8mb4",
        $db['username'], $db['password'], array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
} catch (PDOException $e) {
    fwrite(STDERR, 'Could not connect: ' . $e->getMessage() . "\n");
    exit(1);
}
$tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
echo "Connected. Tables: " . (implode(', ', $tables) ?: 'none') . "\n\n";

$conf = array(
    'serverKey' => bin2hex(random_bytes(32)),
    'database' => $db,
    'guestLevel' => 999,
    'maxLimit' => 1000,
    'allowOrigin' => null,
);

$users = 'jsonify_users';
if (yes("Use a login table ($users) with an administrator account?", true)) {
    if (!in_array($users, $tables, true)) {
        $pdo->exec("CREATE TABLE `$users` (
            `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `username` VARCHAR(120) NOT NULL UNIQUE,
            `password` VARCHAR(255) NOT NULL,
            `authority` INT NOT NULL DEFAULT 1
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    if ((int)$pdo->query("SELECT COUNT(*) FROM `$users` WHERE authority = 0")->fetchColumn() === 0) {
        $name = ask('Administrator name', 'admin');
        do {
            $password = ask('Administrator password (at least 8 characters)', '', true);
        } while (strlen($password) < 8);
        $pdo->prepare("INSERT INTO `$users` (username, password, authority) VALUES (?, ?, 0)")
            ->execute(array($name, password_hash($password, PASSWORD_DEFAULT)));
    }
    $conf['login'] = array('table' => $users, 'userId' => 'id', 'username' => 'username',
        'password' => 'password', 'authorityLevel' => 'authority',
        'expirationRemainingHours' => 6, 'maxAttempts' => 5, 'lockMinutes' => 15);
    $conf['paths'][$users] = array('name' => $users, 'select' => 0, 'insert' => 0, 'update' => 0, 'delete' => 0);
}
foreach ($tables as $table) {
    if ($table !== $users && yes("Offer table '$table' through the API?", true)) {
        $public = yes("  May everyone read '$table' without logging in?", false);
        $conf['paths'][$table] = array('name' => $table, 'select' => $public ? 999 : 0,
            'insert' => 0, 'update' => 0, 'delete' => 0);
    }
}
$conf += array('paths' => array());

$text = "<?php\n\n// Written by tools/setup.php. All options are explained in details.php.templ.\nreturn " .
    var_export($conf, true) . ";\n";
if (file_put_contents($target, $text) === false) {
    fwrite(STDERR, "Could not write $target\n");
    exit(1);
}
echo "\nDone: $target\nTry it: php -S 127.0.0.1:8000   then open http://127.0.0.1:8000/index.php\n";
