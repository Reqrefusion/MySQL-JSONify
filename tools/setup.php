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
    'permissionsTable' => 'permissions',
    'maxLimit' => 1000,
    'allowOrigin' => null,
    'paths' => array(),
);

$rules = 'permissions';
$users = 'users';
$roles = 'roles';
$links = 'user_roles';
$engine = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
$scope = "ENUM('no','own','all') NULL";

$expected = array($users => array('id', 'username', 'password'), $roles => array('id', 'name'),
    $links => array('user_id', 'role_id'), 'resources' => array('id', 'name'),
    'fields' => array('id', 'resource_id', 'name', 'label'), $rules => array('id', 'field_id', 'can_select'),
    'role_permissions' => array('role_id', 'permission_id'), 'user_permissions' => array('user_id', 'permission_id'),
    'logs' => array('id', 'table_name', 'row_key', 'action', 'old_values', 'new_values'));
foreach ($expected as $table => $columns) {
    if (in_array($table, $tables, true)
        && array_diff($columns, $pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN))) {
        fwrite(STDERR, "The table '$table' already exists with another layout; nothing was changed.\n" .
            "Rename it, or use a different database.\n");
        exit(1);
    }
}

$pdo->exec("CREATE TABLE IF NOT EXISTS `$users` (
    `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `username` VARCHAR(120) NOT NULL UNIQUE,
    `password` VARCHAR(255) NOT NULL
) $engine");
$pdo->exec("CREATE TABLE IF NOT EXISTS `$roles` (
    `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(60) NOT NULL UNIQUE
) $engine");
$pdo->exec("CREATE TABLE IF NOT EXISTS `$links` (
    `user_id` INT NOT NULL,
    `role_id` INT NOT NULL,
    PRIMARY KEY (`user_id`, `role_id`),
    FOREIGN KEY (`user_id`) REFERENCES `$users` (`id`) ON DELETE CASCADE,
    FOREIGN KEY (`role_id`) REFERENCES `$roles` (`id`) ON DELETE CASCADE
) $engine");
$pdo->exec("CREATE TABLE IF NOT EXISTS `resources` (
    `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(120) NOT NULL UNIQUE
) $engine");
$pdo->exec("CREATE TABLE IF NOT EXISTS `fields` (
    `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `resource_id` INT NOT NULL,
    `name` VARCHAR(120) NOT NULL,
    `label` VARCHAR(250) NOT NULL,
    UNIQUE KEY (`resource_id`, `name`),
    FOREIGN KEY (`resource_id`) REFERENCES `resources` (`id`) ON DELETE CASCADE
) $engine");
$pdo->exec("CREATE TABLE IF NOT EXISTS `$rules` (
    `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `field_id` INT NOT NULL,
    `can_select` $scope, `can_insert` $scope, `can_update` $scope, `can_delete` $scope,
    FOREIGN KEY (`field_id`) REFERENCES `fields` (`id`) ON DELETE CASCADE
) $engine");
foreach (array(array('role_permissions', 'role_id', $roles), array('user_permissions', 'user_id', $users))
    as list($table, $column, $parent)) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `$table` (
        `$column` INT NOT NULL,
        `permission_id` INT NOT NULL,
        PRIMARY KEY (`$column`, `permission_id`),
        FOREIGN KEY (`$column`) REFERENCES `$parent` (`id`) ON DELETE CASCADE,
        FOREIGN KEY (`permission_id`) REFERENCES `$rules` (`id`) ON DELETE CASCADE
    ) $engine");
}
$log = 'logs';
$pdo->exec("CREATE TABLE IF NOT EXISTS `$log` (
    `id` BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `user_id` INT NULL,
    `username` VARCHAR(120) NULL,
    `table_name` VARCHAR(64) NOT NULL,
    `row_key` VARCHAR(191) NOT NULL,
    `action` ENUM('insert','update','delete') NOT NULL,
    `old_values` LONGTEXT NULL,
    `new_values` LONGTEXT NULL,
    KEY (`table_name`, `row_key`)
) $engine");
foreach (array('admin', 'everyone', 'logged_in') as $name) {
    $pdo->prepare("INSERT IGNORE INTO `$roles` (name) VALUES (?)")->execute(array($name));
}

/** Add a rule for a role: one field of one section, and what may be done. */
$add = function (string $role, string $section, string $field, ?string $select, ?string $insert = null,
    ?string $update = null, ?string $delete = null) use ($pdo, $rules, $roles): void {
    $pdo->prepare('INSERT IGNORE INTO resources (name) VALUES (?)')->execute(array($section));
    $pdo->prepare('INSERT IGNORE INTO fields (resource_id, name, label)
        SELECT id, ?, ? FROM resources WHERE name = ?')->execute(array($field, "$section.$field", $section));
    $pdo->prepare("INSERT INTO `$rules` (field_id, can_select, can_insert, can_update, can_delete)
        SELECT id, ?, ?, ?, ? FROM fields WHERE label = ?")
        ->execute(array($select, $insert, $update, $delete, "$section.$field"));
    $pdo->prepare("INSERT INTO role_permissions (role_id, permission_id)
        SELECT id, ? FROM `$roles` WHERE name = ?")->execute(array($pdo->lastInsertId(), $role));
};
$count = function (string $sql) use ($pdo): int {
    return (int)$pdo->query($sql)->fetchColumn();
};
if ($count("SELECT COUNT(*) FROM `$rules`") === 0) {
    $add('admin', '*', '*', 'all', 'all', 'all', 'all');
    // Everyone with an account sees it and may change its password.
    $add('logged_in', 'users', '*', 'own');
    $add('logged_in', 'users', 'password', null, null, 'own');
}

if ($count("SELECT COUNT(*) FROM `$links` j JOIN `$roles` r ON r.id = j.role_id WHERE r.name = 'admin'") === 0) {
    $name = ask('Administrator name', 'admin');
    do {
        $password = ask('Administrator password (at least 8 characters)', '', true);
    } while (strlen($password) < 8);
    $pdo->prepare("INSERT INTO `$users` (username, password) VALUES (?, ?)")
        ->execute(array($name, password_hash($password, PASSWORD_DEFAULT)));
    $pdo->prepare("INSERT INTO `$links` (user_id, role_id) SELECT ?, id FROM `$roles` WHERE name = 'admin'")
        ->execute(array($pdo->lastInsertId()));
}
$conf['login'] = array('table' => $users, 'userId' => 'id', 'username' => 'username', 'password' => 'password',
    'roles' => array('table' => $roles, 'name' => 'name', 'through' => $links, 'user' => 'user_id', 'role' => 'role_id'),
    'expirationRemainingHours' => 6, 'maxAttempts' => 5, 'lockMinutes' => 15);
$conf['paths'] = array(
    'users' => array('name' => $users, 'owner' => 'id', 'skip' => array('user_permissions')),
    'roles' => array('name' => $roles, 'skip' => array('role_permissions')),
);
$conf['logTable'] = $log;
$own = array($users, $roles, $links, $rules, $log, 'resources', 'fields',
    'role_permissions', 'user_permissions');
foreach ($tables as $table) {
    if (!in_array($table, $own, true) && !isset($conf['paths'][$table]) && yes("Offer table '$table' through the API?", true)) {
        $conf['paths'][$table] = array('name' => $table);
        if (yes("  May everyone read '$table' without logging in?", false)) {
            $add('everyone', $table, '*', 'all');
        }
    }
}
$conf['paths']['permissions'] = array('name' => $rules);
$conf['paths']['sections'] = array('name' => 'resources', 'menu' => false);
$conf['paths']['fields'] = array('name' => 'fields', 'menu' => false, 'label' => 'label');
$conf['paths']['log'] = array('name' => $log, 'order' => 'id,desc');
echo "Relations are read from the foreign keys of your tables.\n";
echo "\nOnly administrators may write. Add more rules under 'permissions' in the admin screen.\n";

$text = "<?php\n\n// Written by tools/setup.php. All options are explained in details.php.templ.\nreturn " .
    var_export($conf, true) . ";\n";
if (file_put_contents($target, $text) === false) {
    fwrite(STDERR, "Could not write $target\n");
    exit(1);
}
echo "\nDone: $target\nTry it: php -S 127.0.0.1:8000   then open http://127.0.0.1:8000/index.php\n";
