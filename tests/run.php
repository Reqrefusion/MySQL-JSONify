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
$pdo->exec("INSERT INTO users (username, password, authority) VALUES ('legacy', 'oldplain', 1)");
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
$conf['paths']['mine'] = array('name' => 'Shop_Products', 'owner' => array('column' => 'user_id', 'read' => true));
$conf['paths']['old'] = array('name' => 'Shop_Products', 'update' => 1, 'ifUpdate' => array('user_id' => 0));
$conf['paths']['codes'] = array('name' => 'test_codes', 'insert' => 999, 'update' => 999, 'delete' => 999);
$conf['paths']['pairs'] = array('name' => 'test_pairs', 'delete' => 999);
$conf['paths']['dropbox'] = array('name' => 'test_codes', 'select' => 0, 'insert' => 999);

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

// Reading
$r = api('GET', "$p?limit=2&page=2");
same('page', array(3, 4), ids($r));
same('page info', array(10, 2, 2, 5), array($r[1]['info']['rowCount'], $r[1]['info']['page'], $r[1]['info']['limit'], $r[1]['info']['numberOfPages']));
same('limit is capped', 8, count(api('GET', "$p?limit=5000")[1]['data']));
same('offset', array(10), ids(api('GET', "$p?offset=9")));
same('order without column', 10, ids(api('GET', "$p?order=desc"))[0]);
same('order', array(4, 7), ids(api('GET', "$p?order=price,desc&limit=2")));
same('unknown order column', 400, api('GET', "$p?order=nope")[0]);
same('select', array(array('price' => 600)), api('GET', "$p?select=price&id=1")[1]['data']);
same('repeated select', 200, api('GET', "$p?select=id,id")[0]);
same('unknown select column', 400, api('GET', "$p?select=nope")[0]);
same('list as parameter', 400, api('GET', "$p?select[]=id")[0]);
same('text as limit', 400, api('GET', "$p?limit=abc")[0]);
same('one row', array(5), ids(api('GET', "$p/5")));
same('missing row', 404, api('GET', "$p/999")[0]);
same('half-numeric id', 400, api('GET', "$p?id=5abc")[0]);
same('unknown path', 404, api('GET', 'api.php/nope')[0]);
same('unknown method', 405, api('TRACE', $p)[0]);

// Filters
same('filter eq', array(4, 7, 8), ids(api('GET', "$p?filter=Laptop,category,eq")));
same('filter any column', array(8), ids(api('GET', "$p?filter=Dell")));
same('filter in', array(4, 7, 8, 9, 10), ids(api('GET', "$p?filter=Laptop,Camera,category,in")));
same('filter between', array(1, 3, 6, 10), ids(api('GET', "$p?filter=800,600,price,bt")));
foreach (array('lt' => array(2), 'le' => array(2, 9), 'gt' => array(4), 'ge' => array(4, 7)) as $op => $want) {
    $value = $op[0] === 'l' ? 550 : 1000;
    same("filter $op", $want, ids(api('GET', "$p?filter=$value,price,$op")));
}
same('filter and', array(4), ids(api('GET', "$p?filter=Laptop,category,eq,AND;1000,price,gt")));
same('filter last part empty', array(8), ids(api('GET', "$p?filter=Dell;")));
same('filter percent sign is text', array(), ids(api('GET', "$p?filter=" . rawurlencode('%,product_name,cs'))));
same('between with one value', 400, api('GET', "$p?filter=5,price,bt")[0]);
same('where', array(7), ids(api('GET', "$p?where[category]=Laptop&where[price][ge]=1000&where[price][lt]=1200")));
same('where in', array(1, 2), ids(api('GET', "$p?where[id][in]=1,2")));
same('where unknown column', 400, api('GET', "$p?where[nope]=1")[0]);
same('search', array(9, 10), ids(api('GET', "$p?search=dslr")));

// Permissions
same('guest cannot insert', 401, api('POST', $p, array('product_name' => 'x'))[0]);
same('guest cannot update', 401, api('PATCH', "$p/1", array('price' => 1))[0]);
same('guest cannot delete', 401, api('DELETE', "$p/1")[0]);
same('guest cannot read users', 401, api('GET', 'api.php/users')[0]);
same('bad token', 401, api('GET', $p, null, array('Authorization: Bearer abc'))[0]);
same('wrong password', 401, api('POST', 'api.php/login', array('username' => 'Steve', 'password' => 'no'))[0]);
$admin = login('Nicklas766', 'pass1');
$steve = login('Steve', 'pass4'); // id 4, owns products 6 and 10
$old = api('POST', 'api.php/users?statement=login', 'username=Steve&password=pass4',
    array('Content-Type: application/x-www-form-urlencoded'))[1]['info']['login']['token'];
same('old login and token parameter', 403, api('GET', "api.php/users?token=$old")[0]);
$r = api('GET', 'api.php/users', null, $admin);
same('password is never shown', array('id', 'username', 'authority'), array_keys($r[1]['data'][0]));
same('password cannot be selected', 400, api('GET', 'api.php/users?select=password', null, $admin)[0]);
same('password cannot be filtered', 400, api('GET', 'api.php/users?where[password][sw]=x', null, $admin)[0]);
same('password cannot be sorted by', 400, api('GET', 'api.php/users?order=password', null, $admin)[0]);
require "$root/headerToken.php";
$key = (new HeaderToken())->mkToken('server1', $conf['serverKey']);
same('server header', 200, api('GET', 'api.php/users', null, array('X-Public-Key: server1', "X-Private-Key: $key"))[0]);
same('wrong server header', 401, api('GET', 'api.php/users', null, array('X-Public-Key: server2', "X-Private-Key: $key"))[0]);

// Writing and ownership
$r = api('POST', $p, array('user_id' => 1, 'product_name' => "Çay Bardağı, O'Hara", 'price' => 10, 'category' => 'Ev', 'typo' => 1), $steve);
$new = $r[1]['data'][0]['id'] ?? 0;
same('insert', array(201, 4, "Çay Bardağı, O'Hara"), array($r[0], $r[1]['data'][0]['user_id'] ?? null, $r[1]['data'][0]['product_name'] ?? null));
same('ignored fields are reported', array('user_id', 'typo'), $r[1]['info']['ignored'] ?? null);
same('comma in a filter value', array($new), ids(api('GET', "$p?filter=" . rawurlencode("Çay Bardağı, O'Hara,product_name,eq"))));
same('own row', 11, api('PATCH', "$p/$new", array('price' => 11), $steve)[1]['data'][0]['price'] ?? null);
same('saving the same value', 200, api('PATCH', "$p/$new", array('price' => 11), $steve)[0]);
same('foreign row update', 404, api('PATCH', "$p/1", array('price' => 1), $steve)[0]);
same('foreign row PUT in URL', 404, api('PUT', "$p?id=1&price=1", null, $steve)[0]);
same('foreign row delete', 404, api('DELETE', "$p/1", null, $steve)[0]);
same('row cannot be given away', 400, api('PATCH', "$p/$new", array('user_id' => 1), $steve)[0]);
same('ifUpdate still works', 404, api('PATCH', 'api.php/old/1', array('price' => 1), $steve)[0]);
same('nothing changed for others', 600, (int)$pdo->query('SELECT price FROM Shop_Products WHERE id = 1')->fetchColumn());
same('owner may delete', 200, api('DELETE', "$p/$new", null, $steve)[0]);
same('admin may edit any row', 200, api('PUT', "$p?id=1&price=601", null, $admin)[0]);
same('POST update', 602, api('POST', "$p?statement=update", array('id' => 1, 'price' => 602), $admin)[1]['data'][0]['price'] ?? null);
same('POST update needs an id', 400, api('POST', "$p?statement=update", array('price' => 1), $admin)[0]);
same('update needs a condition', 400, api('PATCH', $p, array('price' => 1), $admin)[0]);
same('delete needs a condition', 400, api('DELETE', $p, null, $admin)[0]);
same('delete with unknown column', 400, api('DELETE', "$p?filter=5,prize,eq", null, $admin)[0]);
same('update by filter', 3, api('PATCH', "$p?where[category]=Laptop", array('category' => 'Notebook'), $admin)[1]['info']['rowsAffected'] ?? null);
same('wrong type', 400, api('PATCH', "$p/1", array('price' => 'cheap'), $admin)[0]);
same('broken JSON', 400, api('POST', $p, '{', array_merge($admin, array('Content-Type: application/json')))[0]);
same('own rows only when reading', array(6, 10), ids(api('GET', 'api.php/mine', null, $steve)));
same('own rows need a login', 401, api('GET', 'api.php/mine')[0]);

// Other kinds of keys
same('text key insert', 'A1', api('POST', 'api.php/codes', array('code' => 'A1', 'label' => 'x'))[1]['data'][0]['code'] ?? null);
same('duplicate key', 409, api('POST', 'api.php/codes', array('code' => 'A1'))[0]);
$r = api('PATCH', 'api.php/codes/A1', array('label' => null));
same('set to null', array(array('code' => 'A1', 'label' => null)), $r[1]['data']);
$r = api('POST', 'api.php/dropbox', array('code' => 'B1'));
same('no read, no echo', array(201, array()), array($r[0], $r[1]['data'] ?? null));
same('two-column key is refused', 400, api('DELETE', 'api.php/pairs?id=1')[0]);

// Users
$r = api('POST', 'api.php/users', array('username' => 'ayse', 'password' => 'gizli-123', 'authority' => 1), $admin);
same('new user', 201, $r[0]);
$ayse = $r[1]['data'][0]['id'] ?? 0;
same('stored as hash', '$', $pdo->query("SELECT LEFT(password, 1) FROM users WHERE username = 'ayse'")->fetchColumn());
$token = login('ayse', 'gizli-123');
same('new user can log in', 200, api('GET', $p, null, $token)[0]);
api('PATCH', "api.php/users/$ayse", array('password' => 'yeni-12345'), $admin);
same('password change ends sessions', 401, api('GET', $p, null, $token)[0]);
$token = login('ayse', 'yeni-12345');
api('PATCH', "api.php/users/$ayse", array('authority' => 0), $admin);
same('level change is immediate', 200, api('GET', 'api.php/users', null, $token)[0]);
api('DELETE', "api.php/users/$ayse", null, $admin);
same('deleted user is out', 401, api('GET', $p, null, $token)[0]);
login('legacy', 'oldplain');
same('old plain password is upgraded', '$', $pdo->query("SELECT LEFT(password, 1) FROM users WHERE username = 'legacy'")->fetchColumn());
same('and still works', 200, api('GET', $p, null, login('legacy', 'oldplain'))[0]);
$codes = array();
for ($i = 0; $i < 6; $i++) {
    $codes[] = api('POST', 'api.php/login', array('username' => 'Adam', 'password' => "no$i"))[0];
}
same('login limit', array(401, 401, 401, 401, 401, 429), $codes);
same('right password is locked too', 429, api('POST', 'api.php/login', array('username' => 'Adam', 'password' => 'pass5'))[0]);
same('other users are not', 200, api('POST', 'api.php/login', array('username' => 'Steve', 'password' => 'pass4'))[0]);

// Description, CORS, pages
$spec = api('GET', 'api.php/openapi.json')[1];
same('guest sees no users', false, isset($spec['paths']['/users']));
same('guest sees no writes', false, isset($spec['paths']['/products']['post']));
$spec = api('GET', 'api.php/openapi.json', null, $admin)[1];
same('admin sees users', true, isset($spec['paths']['/users']['post'], $spec['paths']['/users/{id}']['delete']));
same('password is write-only', false, isset($spec['paths']['/users']['get']['responses']['200']['content']['application/json']['schema']['properties']['data']['items']['properties']['password']));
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

$pdo->exec('DROP TABLE test_codes, test_pairs');
echo "$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
