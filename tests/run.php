<?php

/**
 * End-to-end tests. They RESET the sample tables, so use an empty database:
 *   TEST_DB=jsonify_test TEST_USER=root TEST_PASS=secret php tests/run.php
 */
if (PHP_SAPI !== 'cli') {
    exit;
}
$root = dirname(__DIR__);
$db = getenv('TEST_DB');
if (!$db) {
    fwrite(STDERR, "Set TEST_DB to an empty test database (its sample tables are replaced).\n");
    exit(2);
}
$host = getenv('TEST_HOST') ?: '127.0.0.1';
$user = getenv('TEST_USER') ?: 'root';
$pass = (string)getenv('TEST_PASS');
$pdo = new PDO("mysql:host=$host;dbname=$db;charset=utf8mb4", $user, $pass,
    array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
foreach (preg_split('/;\s*\n/', file_get_contents("$root/mysql-jsonify.sql")) as $statement) {
    if (trim($statement) !== '') {
        $pdo->exec($statement);
    }
}
$pdo->exec("INSERT INTO users (username, password) VALUES ('legacy', 'oldplain')"); // id 6
$pdo->exec('INSERT INTO user_roles (user_id, role_id) VALUES (6, 3)');
$pdo->exec('DROP TABLE IF EXISTS test_codes, test_pairs');
$pdo->exec('CREATE TABLE test_codes (code VARCHAR(10) PRIMARY KEY, label VARCHAR(50) NULL)');
$pdo->exec('CREATE TABLE test_pairs (a INT, b INT, PRIMARY KEY (a, b))');
$pdo->exec('INSERT INTO test_pairs VALUES (1, 1), (1, 2)');

$conf = include "$root/details.php.templ";
$conf['serverKey'] = bin2hex(random_bytes(32));
$conf['database'] = array('host' => $host, 'dbname' => $db, 'username' => $user, 'password' => $pass);
$conf['allowOrigin'] = array('https://app.example.com');
$conf['maxLimit'] = 8;
$conf['headerPrivateToken'] = 'HTTP_X_PRIVATE_KEY';
$conf['headerPublicToken'] = 'HTTP_X_PUBLIC_KEY';
// Tables nobody described: relations come from their foreign keys alone.
foreach (array('DROP TABLE IF EXISTS test_book_tags, test_book_details, test_books, test_authors, test_tags',
    'CREATE TABLE test_authors (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50) NOT NULL)',
    'CREATE TABLE test_tags (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(50) NOT NULL)',
    'CREATE TABLE test_books (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50) NOT NULL, author_id INT NULL,
        FOREIGN KEY (author_id) REFERENCES test_authors (id) ON DELETE SET NULL)',
    'CREATE TABLE test_book_tags (book_id INT, tag_id INT, PRIMARY KEY (book_id, tag_id),
        FOREIGN KEY (book_id) REFERENCES test_books (id) ON DELETE CASCADE,
        FOREIGN KEY (tag_id) REFERENCES test_tags (id) ON DELETE CASCADE)',
    'CREATE TABLE test_book_details (book_id INT PRIMARY KEY, pages INT NOT NULL, isbn VARCHAR(20) NOT NULL,
        FOREIGN KEY (book_id) REFERENCES test_books (id) ON DELETE CASCADE)',
) as $sql) {
    $pdo->exec($sql);
}
$conf['paths']['books'] = array('name' => 'test_books');
$conf['paths']['authors'] = array('name' => 'test_authors');
$conf['paths']['tags'] = array('name' => 'test_tags');
$conf['paths']['mine'] = array('owner' => $conf['paths']['products']['owner'],
    'fields' => $conf['paths']['products']['fields'], 'name' => 'products');
$conf['paths']['codes'] = array('name' => 'test_codes');
$conf['paths']['pairs'] = array('name' => 'test_pairs');
$conf['paths']['dropbox'] = array('name' => 'test_codes');

/** Id of a field in the catalogue, adding it when needed. */
$field = function (string $section, string $name) use ($pdo): int {
    $pdo->prepare('INSERT IGNORE INTO resources (name) VALUES (?)')->execute(array($section));
    $pdo->prepare('INSERT IGNORE INTO fields (resource_id, name, label)
        SELECT id, ?, ? FROM resources WHERE name = ?')->execute(array($name, "$section.$name", $section));
    return (int)$pdo->query('SELECT id FROM fields WHERE label = ' . $pdo->quote("$section.$name"))->fetchColumn();
};
/** Add a rule and give it to a role name or a user id. */
$rule = function ($who, $section, $name, $select = null, $insert = null, $update = null, $delete = null)
    use ($pdo, $field) {
    $pdo->prepare('INSERT INTO permissions (field_id, can_select, can_insert, can_update, can_delete)
        VALUES (?, ?, ?, ?, ?)')->execute(array($field($section, $name), $select, $insert, $update, $delete));
    $id = $pdo->lastInsertId();
    if (is_int($who)) {
        $pdo->prepare('INSERT INTO user_permissions (user_id, permission_id) VALUES (?, ?)')->execute(array($who, $id));
    } else {
        $pdo->prepare('INSERT INTO role_permissions (role_id, permission_id)
            SELECT id, ? FROM roles WHERE name = ?')->execute(array($id, $who));
    }
};
$rule('logged_in', 'mine', '*', 'own');
$rule('everyone', 'codes', '*', 'all', 'all', 'all', 'all');
$rule('everyone', 'pairs', '*', 'all', null, null, 'all');
$rule('everyone', 'dropbox', '*', null, 'all');

$file = tempnam(sys_get_temp_dir(), 'jsonify');
$log = tempnam(sys_get_temp_dir(), 'jsonify');
$save = function (array $c) use ($file) {
    file_put_contents($file, '<?php return ' . var_export($c, true) . ';');
};
$save($conf);
$port = (int)(getenv('TEST_PORT') ?: 8099);
$server = proc_open(array(PHP_BINARY, '-d', 'opcache.enable=0', '-S', "127.0.0.1:$port", '-t', $root),
    array(1 => array('file', $log, 'a'), 2 => array('file', $log, 'a')), $pipes, $root,
    array_merge(getenv(), array('JSONIFY_CONFIG' => $file)));
register_shutdown_function(function () use ($server, $file, $log) {
    proc_terminate($server);
    @unlink($file);
    @unlink($log);
});
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}

/** Returns [status, decoded body, raw headers]. */
function api(string $method, string $path, $body = null, array $headers = array()): array
{
    global $port;
    if (is_array($body)) {
        $body = json_encode($body);
        $headers[] = 'Content-Type: application/json';
    }
    $text = file_get_contents("http://127.0.0.1:$port/" . $path, false, stream_context_create(array('http' => array(
        'method' => $method, 'header' => implode("\r\n", $headers), 'content' => (string)$body,
        'ignore_errors' => true, 'follow_location' => 0))));
    preg_match('/ (\d{3})/', $http_response_header[0], $m);
    return array((int)$m[1], json_decode($text, true) ?? $text, implode("\n", $http_response_header));
}
$passed = 0;
$failed = 0;
function same(string $name, $expected, $actual): void
{
    global $passed, $failed;
    if ($expected === $actual) {
        $passed++;
        return;
    }
    $failed++;
    echo "FAIL $name\n  expected " . json_encode($expected) . "\n  got      " . json_encode($actual) . "\n";
}
function ids(array $response): array
{
    return is_array($response[1]) ? array_column($response[1]['data'] ?? array(), 'id') : array($response[0]);
}
function login(string $name, string $password): array
{
    $r = api('POST', 'api.php/login', array('username' => $name, 'password' => $password));
    return array('Authorization: Bearer ' . ($r[1]['info']['login']['token'] ?? ''));
}
$p = 'api.php/products';
function row(array $r): array
{
    return is_array($r[1]) ? ($r[1]['data'][0] ?? array()) : array();
}
function value(string $sql)
{
    global $pdo;
    return $pdo->query($sql)->fetchColumn();
}

// Reading: related tables appear as fields of one row
$r = api('GET', "$p/3");
same('one product, one row', array('id' => 3, 'name' => 'Apple iPhone 6',
    'price' => '630.00', 'categories' => array('Apple', 'Mobile Phone')), row($r));
same('page', array(3, 4), ids(api('GET', "$p?limit=2&page=2")));
same('limit is capped', 8, count(api('GET', "$p?limit=5000")[1]['data']));
same('sort by price', array(4, 7), ids(api('GET', "$p?order=price,desc&limit=2")));
same('price range', array(4, 7), ids(api('GET', "$p?where[price][ge]=1000")));
same('by category', array(4, 7, 8), ids(api('GET', "$p?where[categories]=Laptop")));
same('by either category', array(4, 7, 8, 9, 10), ids(api('GET', "$p?where[categories][in]=Laptop,Camera")));
same('two categories', array(7), ids(api('GET', "$p?where[categories]=Laptop&where[name][cs]=Mac")));
same('not in a category', 7, api('GET', "$p?where[categories][neq]=Laptop")[1]['info']['rowCount']);
same('filter syntax on a list', array(3, 6, 7), ids(api('GET', "$p?filter=Apple,categories,eq")));
same('search looks into categories', array(9, 10), ids(api('GET', "$p?search=camera")));
same('select fields', array('price' => '600.00'), row(api('GET', "$p/1?select=price")));
same('missing row', 404, api('GET', "$p/999")[0]);
same('unknown column', 400, api('GET', "$p?where[nope]=1")[0]);
same('relation tables are not paths', 404, api('GET', 'api.php/user_products')[0]);

// Permissions
same('guest does not see who is responsible', false, array_key_exists('owners', row(api('GET', "$p/1"))));
same('guest cannot filter by it', 400, api('GET', "$p?where[owners]=Steve")[0]);
same('guest cannot insert', 401, api('POST', $p, array('name' => 'x'))[0]);
same('guest cannot delete', 401, api('DELETE', "$p/1")[0]);
same('guest cannot read users', 401, api('GET', 'api.php/users')[0]);
same('bad token', 401, api('GET', $p, null, array('Authorization: Bearer abc'))[0]);
same('wrong password', 401, api('POST', 'api.php/login', array('username' => 'Steve', 'password' => 'no'))[0]);
$admin = login('Nicklas766', 'pass1');
$jessica = login('Jessica', 'pass3');   // editor
$steve = login('Steve', 'pass4');       // user 4, products 6 and 10
$adam = login('Adam', 'pass5');         // user 5; locked out further down
$john = login('legacy', 'oldplain');    // user 6
$r = api('GET', 'api.php/users/4', null, $admin);
same('roles come along, no password', array('id' => 4, 'username' => 'Steve',
    'products' => array('Apple iPad', 'Nikon D7100 DSLR Camera'), 'roles' => array('user')), row($r));
require "$root/headerToken.php";
$key = (new HeaderToken())->mkToken('server1', $conf['serverKey']);
same('server header', 200, api('GET', 'api.php/users', null, array('X-Public-Key: server1', "X-Private-Key: $key"))[0]);

// Writing through relations
$r = api('POST', $p, array('name' => 'Kalem', 'price' => 5, 'categories' => array('Camera', 'Apple'),
    'owners' => array('Nicklas766')), $steve);
$new = row($r)['id'] ?? 0;
same('new product is mine', array(201, array('Steve'), array('Apple', 'Camera'), '5.00'),
    array($r[0], row($r)['owners'] ?? null, row($r)['categories'] ?? null, row($r)['price'] ?? null));
same('cannot choose somebody else', array('owners'), $r[1]['info']['ignored'] ?? null);
same('unknown category', 400, api('PATCH', "$p/$new", array('categories' => array('Nope')), $steve)[0]);
same('failed write changes nothing', 2, (int)value("SELECT COUNT(*) FROM product_categories WHERE product_id = $new"));
same('categories replaced', array('Laptop'), row(api('PATCH', "$p/$new", array('categories' => array('Laptop')), $steve))['categories'] ?? null);
same('category by id', array('T.V'), row(api('PATCH', "$p/$new", array('categories' => array(3)), $steve))['categories'] ?? null);
same('list in a plain field', 400, api('PATCH', "$p/$new", array('name' => array('a')), $steve)[0]);
same('broken insert leaves no row', 409, api('POST', 'api.php/categories', array('name' => 'Camera'), $admin)[0]);

// Price rules and history
same('price change for Steve only on own', '6.00', row(api('PATCH', "$p/$new", array('price' => 6), $steve))['price'] ?? null);
same('still one price row', 1, (int)value("SELECT COUNT(*) FROM prices WHERE product_id = $new"));
/** Log entries of one table as [who, action, old, new]. */
function logged(string $table, string $where = '1'): array
{
    global $pdo;
    return array_map(function ($r) {
        return array($r['username'], $r['action'], json_decode((string)$r['old_values'], true),
            json_decode((string)$r['new_values'], true));
    }, $pdo->query("SELECT * FROM logs WHERE table_name = '$table' AND $where ORDER BY id")->fetchAll());
}
$history = logged('prices', "JSON_VALUE(COALESCE(new_values, old_values), '$.amount') IN ('5.00', '6.00')");
same('price change is logged', array('Steve', 'update', array('amount' => '5.00'), array('amount' => '6.00')),
    $history[count($history) - 1] ?? null);
$before = (int)value('SELECT COUNT(*) FROM logs');
api('PATCH', "$p/$new", array('price' => 6), $steve);
same('no change, no log', $before, (int)value('SELECT COUNT(*) FROM logs'));
same('not on a foreign row', 404, api('PATCH', "$p/1", array('price' => 1), $steve)[0]);
$r = api('POST', $p, array('name' => 'Defter', 'price' => 3), $john);
$johns = row($r)['id'] ?? 0;
same('user sets the first price', '3.00', row($r)['price'] ?? null);
same('but cannot change it', 403, api('PATCH', "$p/$johns", array('price' => 4), $john)[0]);
$r = api('PATCH', "$p/$johns", array('price' => 4, 'name' => 'Ajanda'), $john);
same('other fields still change', array(array('price'), 'Ajanda', '3.00'),
    array($r[1]['info']['ignored'] ?? null, row($r)['name'] ?? null, row($r)['price'] ?? null));
same('the log is not for users', 403, api('GET', 'api.php/log', null, $john)[0]);
same('prices are not a path of their own', 404, api('GET', 'api.php/prices', null, $admin)[0]);

// Who may delete
same('own product only', 404, api('DELETE', "$p/1", null, $steve)[0]);
same('one user may do less', 403, api('DELETE', "$p/5", null, $adam)[0]);
same('editor cannot delete', 403, api('DELETE', "$p/1", null, $jessica)[0]);
same('editor changes any product', 200, api('PATCH', "$p/1", array('price' => 610), $jessica)[0]);
same('owner deletes', 200, api('DELETE', "$p/$new", null, $steve)[0]);
same('what goes with it is logged', array(1, 1, 1, 1), array(
    count(logged('products', "action = 'delete' AND row_key = '$new'")),
    count(logged('prices', "action = 'delete' AND JSON_VALUE(old_values, '$.product_id') = $new")),
    count(logged('user_products', "action = 'delete' AND row_key = '4,$new'")),
    min(1, count(logged('product_categories', "action = 'delete' AND row_key LIKE '$new,%'")))));
same('links and prices go too', 0, (int)value("SELECT (SELECT COUNT(*) FROM prices WHERE product_id = $new)
    + (SELECT COUNT(*) FROM user_products WHERE product_id = $new)
    + (SELECT COUNT(*) FROM product_categories WHERE product_id = $new)"));
same('update needs a condition', 400, api('PATCH', $p, array('name' => 'x'), $admin)[0]);
same('delete needs a condition', 400, api('DELETE', $p, null, $admin)[0]);
same('update by category', 3, api('PATCH', "$p?where[categories]=Laptop", array('categories' => array('Laptop', 'Tablet')), $admin)[1]['info']['rowsAffected'] ?? null);
same('admin names the owner', array('Jessica'), row(api('PATCH', "$p/1", array('owners' => array('Jessica')), $admin))['owners'] ?? null);
same('own rows only when reading', array(6, 10), ids(api('GET', 'api.php/mine', null, $steve)));
same('own rows need a login', 401, api('GET', 'api.php/mine')[0]);

// Several roles: the most generous one counts
$r = api('PATCH', 'api.php/users/6', array('roles' => array('user', 'editor')), $admin);
same('admin gives a second role', array('editor', 'user'), row($r)['roles'] ?? null);
same('both roles count at once', 200, api('PATCH', "$p/$johns", array('price' => 4), $john)[0]);
api('PATCH', 'api.php/users/6', array('roles' => array('user')), $admin);
same('taking it back is immediate', 403, api('PATCH', "$p/$johns", array('price' => 5), $john)[0]);
$rule('user', 'products', 'price', null, null, 'own');
same('two rules about one role: stricter', 403, api('PATCH', "$p/$johns", array('price' => 5), $john)[0]);
$rule(6, 'products', 'price', null, null, 'own');
same('a rule for one user wins', 200, api('PATCH', "$p/$johns", array('price' => 5), $john)[0]);

// Fields visible on own rows only
$rule('user', 'products', 'categories', 'own');
$r = api('GET', "$p?where[id][in]=1,6", null, $steve)[1]['data'];
same('shown on own rows only', array(false, true), array(array_key_exists('categories', $r[0]), array_key_exists('categories', $r[1])));
same('cannot be filtered', 400, api('GET', "$p?where[categories]=Tablet", null, $steve)[0]);
same('or searched', array(), ids(api('GET', "$p?search=Tablet", null, $steve)));
same('own rows are listed', array(6, 10), api('GET', "$p?where[id][in]=1,6,10", null, $steve)[1]['info']['ownIds'] ?? null);

// Users and their roles
$r = api('GET', 'api.php/users', null, $steve)[1]['data'];
same('roles visible on own row only', array(4), array_column(array_filter($r, function ($u) {
    return array_key_exists('roles', $u);
}), 'id'));
$rule('logged_in', 'users', '*', null, 'all', 'own');
same('a wildcard never gives you a role', 403, api('PATCH', 'api.php/users/4', array('roles' => array('admin')), $steve)[0]);
$r = api('POST', 'api.php/users', array('username' => 'sneaky', 'password' => 'x-123456', 'roles' => array('admin')), $steve);
same('nor a new account one', array(201, '0'), array($r[0], (string)value("SELECT COUNT(*) FROM user_roles j JOIN users u ON u.id = j.user_id WHERE username = 'sneaky'")));
same('change own password', 200, api('PATCH', 'api.php/users/4', array('password' => 'pass4'), $steve)[0]);
$steve = login('Steve', 'pass4');
same('not somebody else\'s', 404, api('PATCH', 'api.php/users/5', array('password' => 'hacked-1'), $steve)[0]);
$r = api('POST', 'api.php/users', array('username' => 'ayse', 'password' => 'gizli-123', 'roles' => array('user')), $admin);
$ayse = row($r)['id'] ?? 0;
same('new user with a role', array('user'), row($r)['roles'] ?? null);
same('stored as hash', '$', value("SELECT LEFT(password, 1) FROM users WHERE username = 'ayse'"));
$token = login('ayse', 'gizli-123');
api('PATCH', "api.php/users/$ayse", array('password' => 'yeni-12345'), $admin);
same('password change ends sessions', 401, api('GET', $p, null, $token)[0]);
$token = login('ayse', 'yeni-12345');
api('DELETE', "api.php/users/$ayse", null, $admin);
same('deleted user is out', 401, api('GET', $p, null, $token)[0]);
same('old plain password is upgraded', '$', value("SELECT LEFT(password, 1) FROM users WHERE username = 'legacy'"));
$codes = array();
for ($i = 0; $i < 6; $i++) {
    $codes[] = api('POST', 'api.php/login', array('username' => 'Adam', 'password' => "no$i"))[0];
}
same('login limit', array(401, 401, 401, 401, 401, 429), $codes);

// Rules are data the admin edits
same('editor cannot read the rules', 403, api('GET', 'api.php/permissions', null, $jessica)[0]);
$catId = $field('categories', '*');
$r = api('POST', 'api.php/permissions', array('field_id' => $catId, 'can_select' => 'no', 'users' => array('Steve')), $admin);
same('admin adds a rule for a user', array(201, array('Steve'), array()),
    array($r[0], row($r)['users'] ?? null, row($r)['roles'] ?? null));
$ruleId = row($r)['id'] ?? 0;
same('which counts at once', 403, api('GET', 'api.php/categories', null, $steve)[0]);
api('PATCH', "api.php/permissions/$ruleId", array('users' => array()), $admin);
same('taking the link away ends it', 200, api('GET', 'api.php/categories', null, $steve)[0]);
api('PATCH', "api.php/permissions/$ruleId", array('roles' => array('user')), $admin);
same('the same rule given to a role', 403, api('GET', 'api.php/categories', null, $steve)[0]);
api('DELETE', "api.php/permissions/$ruleId", null, $admin);
same('its links go with it', 0, (int)$pdo->query("SELECT COUNT(*) FROM role_permissions WHERE permission_id = $ruleId")->fetchColumn());
same('wrong rule value', 400, api('POST', 'api.php/permissions', array('field_id' => $catId, 'can_select' => 'yes'), $admin)[0]);
same('a rule needs a real field', 409, api('POST', 'api.php/permissions', array('field_id' => 99999, 'can_select' => 'all'), $admin)[0]);

// Other kinds of keys
same('text key insert', 'A1', api('POST', 'api.php/codes', array('code' => 'A1', 'label' => 'x'))[1]['data'][0]['code'] ?? null);
same('duplicate key', 409, api('POST', 'api.php/codes', array('code' => 'A1'))[0]);
$r = api('PATCH', 'api.php/codes/A1', array('label' => null));
same('set to null', array(array('code' => 'A1', 'label' => null)), $r[1]['data']);
$r = api('POST', 'api.php/dropbox', array('code' => 'B1'));
same('no read, no echo', array(201, array()), array($r[0], $r[1]['data'] ?? null));
same('two-column key is refused', 400, api('DELETE', 'api.php/pairs?id=1')[0]);

// Relations found by themselves
api('POST', 'api.php/authors', array('name' => 'Orhan'), $admin);
api('POST', 'api.php/tags', array('title' => 'roman'), $admin);
$r = api('POST', 'api.php/books', array('name' => 'Kar', 'author_id' => 1, 'tags' => array('roman'),
    'pages' => 436, 'isbn' => 'x1'), $admin);
same('one row from four tables', array('id' => 1, 'name' => 'Kar', 'author_id' => 1, 'tags' => array('roman'),
    'pages' => 436, 'isbn' => 'x1'), row($r));
same('seen from the other side', array('Kar'), row(api('GET', 'api.php/tags/1', null, $admin))['books'] ?? null);
same('child value changes', 500, row(api('PATCH', 'api.php/books/1', array('pages' => 500), $admin))['pages'] ?? null);
same('private names are not listed', false, array_key_exists('users', row(api('GET', "$p/1"))));
$rule('logged_in', 'users', 'products', null, null, 'own');
$before = (int)value('SELECT COUNT(*) FROM user_products');
api('PATCH', 'api.php/users/4', array('products' => array(1)), $steve);
same('nobody claims a product from the other side without a rule for it', true,
    (int)value('SELECT COUNT(*) FROM user_products') === $before);
$rule('everyone', 'tags', '*', null, null, 'all');
api('DELETE', 'api.php/authors/1', null, $admin);
same('a link set to empty is logged', array(array('author_id' => null)),
    array_column(logged('test_books', "action = 'update'"), 3));

// The catalogue of sections and fields
api('GET', 'api.php/openapi.json', null, $admin);
same('new tables appear among the fields', 1, (int)value("SELECT COUNT(*) FROM fields WHERE label = 'books.tags'"));
same('the catalogue is not edited by hand', 403, api('POST', 'api.php/fields', array('name' => 'x'), $admin)[0]);
same('removed rule links are logged', true, count(logged('role_permissions', "action = 'delete'")) > 0);

// The log
$all = $pdo->query('SELECT old_values, new_values FROM logs')->fetchAll(PDO::FETCH_NUM);
same('no password or hash in the log', 0, preg_match('/\$2y\$|gizli|oldplain|yeni-12345/', json_encode($all)));
same('a password change is still visible', true, in_array(array('Nicklas766', 'update', array('password' => '***'),
    array('password' => '***')), logged('users'), false) || value("SELECT COUNT(*) FROM logs
    WHERE table_name = 'users' AND new_values LIKE '%\"password\":\"***\"%'") > 0);
same('roles are logged', true, count(logged('user_roles', "username = 'Nicklas766'")) > 0);
same('rules are logged', 'insert', logged('permissions', "username = 'Nicklas766'")[0][1] ?? null);
$r = api('GET', 'api.php/log?limit=1', null, $admin);
same('admin reads it, newest first', (int)value('SELECT MAX(id) FROM logs'), (int)($r[1]['data'][0]['id'] ?? 0));
same('even the admin cannot add to it', 403, api('POST', 'api.php/log', array('table_name' => 'x'), $admin)[0]);
same('or delete from it', 403, api('DELETE', 'api.php/log/1', null, $admin)[0]);
$before = (int)value('SELECT COUNT(*) FROM logs');
api('POST', 'api.php/categories', array('name' => 'Camera'), $admin);
same('a failed write leaves no trace', $before, (int)value('SELECT COUNT(*) FROM logs'));

// Description, CORS, pages
$spec = api('GET', 'api.php/openapi.json')[1];
same('guest sees no users', false, isset($spec['paths']['/users']));
same('guest sees no writes', false, isset($spec['paths']['/products']['post']));
$spec = api('GET', 'api.php/openapi.json', null, $admin)[1];
same('admin sees users', true, isset($spec['paths']['/users']['post'], $spec['paths']['/users/{id}']['delete']));
$table = $spec['paths']['/products']['x-table'];
$fields = array_column($table['columns'], null, 'name');
same('screen gets names', array('Ürünler', 'Kategoriler', true), array($table['title'], $fields['categories']['label'], $fields['categories']['multiple']));
same('and choices', true, in_array('Laptop', array_column($fields['categories']['choices'], 'label'), true));
$save(array('guestLevel' => 999) + $conf);
same('old settings are refused', 500, api('GET', $p)[0]);
$save($conf);
$r = api('GET', 'api.php/nope', null, array('Origin: https://app.example.com'));
same('CORS on errors', true, strpos($r[2], 'Access-Control-Allow-Origin: https://app.example.com') !== false);
$r = api('GET', $p, null, array('Origin: https://other.example'));
same('CORS other site', false, strpos($r[2], 'Access-Control-Allow-Origin'));
same('preflight', 204, api('OPTIONS', $p)[0]);
$r = api('GET', 'index.php');
same('index page', array(200, true), array($r[0], strpos((string)$r[1], '<title>MySQL-JSONify') !== false));
same('table page moved', 301, api('GET', 'table.php')[0]);
$save(array('serverKey' => 'CHANGE-ME') + $conf);
same('template key is refused', 500, api('GET', $p)[0]);

$notices = preg_grep('/PHP (Warning|Notice|Deprecated|Fatal)|Uncaught/', file($log));
same('no PHP warnings', array(), array_values($notices));

$pdo->exec('DROP TABLE test_codes, test_pairs, test_book_tags, test_book_details, test_books, test_authors, test_tags');
echo "$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
