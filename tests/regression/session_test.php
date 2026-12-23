<?php
/**
 * session_test.php - refresh tokens work once, a reused one ends its sign-in, sign-out works with
 * an expired access token, and the checks on edited accounts. SQLite in memory. Exit 0 = all pass.
 */
error_reporting(E_ALL);
ini_set('display_errors', '1');
$ROOT = dirname(__DIR__, 2);
require_once $ROOT . '/core/auth/JWTHelper.php';
require_once $ROOT . '/core/helpers/Users.php';
require_once $ROOT . '/api/handlers/auth/auth_api.php';

$fails = 0;
function check($label, $cond) {
    global $fails;
    echo ($cond ? '  PASS' : '  FAIL') . "  $label\n";
    if (!$cond) { $fails++; }
}
class Answered extends Error {}
function send_json_response($success, $authenticated, $code, $message, $data = null) {
    $GLOBALS['answer'] = ['code' => $code, 'data' => $data];
    throw new Answered();
}
function logActivity() {}
function getUserPermissions() { return []; }
class SessionPDO extends PDO {
    #[\ReturnTypeWillChange]
    public function prepare($sql, $options = []) {
        return parent::prepare(str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $sql), $options);
    }
}
$shift = 0;
$pdo = new SessionPDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->sqliteCreateFunction('NOW', function () { return date('Y-m-d H:i:s', time() + $GLOBALS['shift']); }, 0);
$pdo->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, email TEXT, firstname TEXT, lastname TEXT, status TEXT, password_changed_at TEXT)");
$pdo->exec("INSERT INTO users VALUES (1, 'one', 'one@x.in', 'O', 'N', 'active', NULL)");
$pdo->exec('CREATE TABLE auth_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, token TEXT UNIQUE, created_at TEXT, expires_at TEXT, last_used_at TEXT, family_id TEXT, rotated_at TEXT)');
$pdo->exec('CREATE TABLE revoked_tokens (jti TEXT PRIMARY KEY, user_id INT, expires_at TEXT)');
$pdo->exec('CREATE TABLE roles (id INT, name TEXT)');
$pdo->exec('CREATE TABLE user_roles (user_id INT, role_id INT)');
$columns = function ($there) {
    $GLOBALS['_schema_column_cache']['auth_tokens.family_id'] = $there;
    $GLOBALS['_schema_column_cache']['auth_tokens.rotated_at'] = $there;
};
define('JWT_EXPIRY_HOURS', 1);
JWTHelper::init('test-secret');
$count = function () use ($pdo) { return (int)$pdo->query('SELECT COUNT(*) FROM auth_tokens')->fetchColumn(); };
$signIn = function () use ($pdo) { $t = JWTHelper::generateRefreshToken(); JWTHelper::storeRefreshToken($pdo, 1, $t); return $t; };
$use = function ($t) use ($pdo) { $r = JWTHelper::useRefreshToken($pdo, $t); return $r ? $r['refresh_token'] : false; };

echo "-- before the seeder --\n";
$columns(false);
$old = $signIn();
check('a token is not exchanged, and keeps working', $use($old) === null && $use($old) === null);
check('an unknown token is refused', $use('nope') === false);

echo "-- after the seeder --\n";
$columns(true);
$next = $use($old);
check('a token from before the seeder is exchanged', is_string($next) && $next !== $old);
$a = $signIn(); $b = $use($a);
check('the new token ends when the old one would have', count(array_unique($pdo->query("SELECT expires_at FROM auth_tokens ORDER BY id DESC LIMIT 2")->fetchAll(PDO::FETCH_COLUMN))) === 1);
check('a second tab within a minute is still served', is_string($use($a)));
$shift = 61;
check('a lost answer: the old token works while its successor was never used', is_string($c = $use($a)));
$shift = 200;
$d = $use($c);
$other = $signIn();
check('a spent token whose successor was used is refused', is_string($d) && $use($a) === false);
check('and that ends the whole sign-in, for both holders', $use($d) === false && $use($b) === false);
check('but not the other sign-ins of that user', is_string($use($other)) && is_string($use($next)));
$pdo->exec("UPDATE users SET status = 'inactive'");
check('an inactive user gets nothing', $use($signIn()) === false);
$pdo->exec("UPDATE users SET status = 'active'");

echo "-- through the handlers --\n";
$run = function ($handler, array $post, $access = null) {
    $_POST = $post; $_SERVER['HTTP_AUTHORIZATION'] = $access ? "Bearer $access" : '';
    try { $handler(); } catch (Answered $e) {}
    return $GLOBALS['answer'];
};
$pdo->exec('DELETE FROM auth_tokens');
$session = buildUserSession($pdo, $pdo->query('SELECT * FROM users')->fetch(PDO::FETCH_ASSOC), true);
$r = $run('handleTokenRefresh', ['refresh_token' => $session['tokens']['refresh_token']]);
check('refresh answers with the next token', $r['code'] === 200 && $r['data']['refresh_token'] !== $session['tokens']['refresh_token']);
$expired = JWTHelper::generateToken(['user_id' => 1], -10);
$signIn();
$run('handleLogout', ['refresh_token' => $r['data']['refresh_token']], $expired);
check('sign-out with an expired access token ends that session only', $count() === 1);
$run('handleLogout', [], JWTHelper::generateToken(['user_id' => 1]));
check('sign-out with a valid one ends them all and blocks it', $count() === 0 && (int)$pdo->query('SELECT COUNT(*) FROM revoked_tokens')->fetchColumn() === 1);
$run('handleLogout', ['refresh_token' => 'nope'], $expired);
check('signing out twice is not an error', $GLOBALS['answer']['code'] === 200);
$pdo->exec('ALTER TABLE auth_tokens RENAME TO gone');
check('a database fault is not a refusal', $run('handleTokenRefresh', ['refresh_token' => 'x'])['code'] === 503);

echo "-- account values --\n";
check('good values pass', userFieldProblem(['username' => 'abc', 'email' => 'a@b.in', 'status' => 'inactive']) === null);
foreach ([['status' => 'retired'], ['status' => ['active']], ['email' => 'nonsense'], ['email' => str_repeat('a', 45) . '@b.com'], ['username' => 'ab'], ['username' => str_repeat('u', 31)]] as $wrong) {
    check('refused: ' . substr(json_encode($wrong), 0, 40), is_string(userFieldProblem($wrong)));
}

echo $fails === 0 ? "\nALL PASS\n" : "\n$fails FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
