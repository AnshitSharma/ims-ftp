<?php
/**
 * roles_api_test.php — roles-create, roles-update and roles-assign, run through the real handler
 * and the real ACL and GrantPolicy classes on an in-memory SQLite database.
 *
 * Covers audit findings IMS-API-008, IMS-AUTH-021 and IMS-API-006. Exit 0 = all pass.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$ROOT = dirname(__DIR__, 2);
require_once $ROOT . '/core/auth/ACL.php';

$fails = 0;
function check($label, $cond) {
    global $fails;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . "\n";
    if (!$cond) { $fails++; }
}

/** Not an Exception, so the handler's own catch blocks let it through, as exit() would. */
class Answered extends Error {}

function send_json_response($success, $authenticated, $code, $message, $data = null) {
    $GLOBALS['answer'] = ['code' => $code, 'message' => $message, 'data' => $data];
    throw new Answered();
}
function userHasRole($pdo, $userId, $role) {
    $stmt = $pdo->prepare('SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.name = ?');
    $stmt->execute([$userId, $role]);
    return (bool)$stmt->fetchColumn();
}
// The endpoint gate is not under test. The permission named not.held is one nobody holds.
$denied = ['not.held'];
function hasPermission($pdo, $permission, $userId) { return !in_array($permission, $GLOBALS['denied'], true); }
function requireGrantPolicy() { require_once dirname(__DIR__, 2) . '/core/helpers/GrantPolicy.php'; }
function logActivity() {}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$now = function () { return '2026-12-24 00:00:00'; };
$pdo->sqliteCreateFunction('NOW', $now, 0);
$pdo->exec('CREATE TABLE roles (id INTEGER PRIMARY KEY, name TEXT UNIQUE, display_name TEXT, description TEXT,
    is_system INT DEFAULT 0, is_default INT DEFAULT 0, updated_at TEXT)');
$pdo->exec('CREATE TABLE permissions (id INTEGER PRIMARY KEY, name TEXT, is_basic INT)');
$pdo->exec('CREATE TABLE role_permissions (role_id INT, permission_id INT, granted INT)');
$pdo->exec('CREATE TABLE user_roles (id INTEGER PRIMARY KEY, user_id INT, role_id INT, assigned_by INT, UNIQUE(user_id, role_id))');
$pdo->exec("INSERT INTO roles (id, name, display_name, is_default) VALUES
    (1, 'super_admin', 'Super', 0), (2, 'admin', 'Admin', 0), (3, 'viewer', 'Viewer', 1), (4, 'manager', 'Manager', 0)");
$pdo->exec("INSERT INTO permissions VALUES (1, 'cpu.view', 1), (2, 'ram.view', 1), (3, 'cpu.edit', 0), (4, 'not.held', 0)");
$pdo->exec('INSERT INTO user_roles (user_id, role_id) VALUES (10, 2), (20, 3)');

$user = ['id' => 10];   // an admin
$acl = new ACL($pdo);
$GLOBALS['acl'] = $acl;

function call(string $action, array $post): array {
    global $pdo, $user, $acl, $ROOT;
    $_GET = [];
    $_POST = ['action' => "roles-$action"] + $post;
    $GLOBALS['answer'] = null;
    try {
        include $ROOT . '/api/handlers/acl/roles_api.php';
    } catch (Answered $e) {
    }
    return $GLOBALS['answer'];
}
function column(string $sql): array {
    global $pdo;
    return array_map('intval', $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN));
}
function permissionsOf($roleId): array {
    return column('SELECT permission_id FROM role_permissions WHERE granted = 1 AND role_id = ' . (int)$roleId . ' ORDER BY 1');
}

echo "-- roles-create --\n";
$new = ['display_name' => 'New', 'description' => ''];
$r = call('create', $new + ['name' => 'none', 'basic_permissions' => 'false']);
check("the text 'false' gives no basic permissions", $r['code'] === 201 && permissionsOf($r['data']['role_id']) === []);
$r = call('create', $new + ['name' => 'basic']);
check('leaving the flag out still gives the basic ones', permissionsOf($r['data']['role_id']) === [1, 2]);
$r = call('create', $new + ['name' => 'chosen', 'basic_permissions' => 'false', 'permissions' => [3 => '1']]);
check('chosen permissions are saved in the same call', permissionsOf($r['data']['role_id']) === [3]);
$r = call('create', $new + ['name' => 'toomuch', 'permissions' => [4 => '1']]);
check('a permission the caller does not hold is refused', $r['code'] === 403);
check('and no role is left behind', column("SELECT COUNT(*) FROM roles WHERE name = 'toomuch'") === [0]);
foreach (['3.6', '4x', '-4', '999'] as $key) {
    $r = call('create', $new + ['name' => 'oddkey', 'permissions' => [$key => '1']]);
    check("permission key '$key' is refused on create", $r['code'] === 400 && column("SELECT COUNT(*) FROM roles WHERE name = 'oddkey'") === [0]);
}
$r = call('update_permissions', ['role_id' => 3, 'permissions' => ['3.6' => '1']]);
check('and on update_permissions', $r['code'] === 400 && permissionsOf(3) === []);
$denied[] = 'users.manage_roles';
$r = call('create', $new + ['name' => 'sneaky', 'is_default' => 'true']);
check('creating a default role needs the right to assign roles', $r['code'] === 403 && column('SELECT id FROM roles WHERE is_default = 1') === [3]);
$r = call('update', ['id' => 4, 'display_name' => 'Manager', 'is_default' => 'true']);
check('and so does moving the default', $r['code'] === 403 && column('SELECT id FROM roles WHERE is_default = 1') === [3]);
$r = call('update', ['id' => 3, 'display_name' => 'Viewer', 'is_default' => 'true']);
check('editing the text of the current default does not', $r['code'] === 200);
$denied = ['not.held'];

echo "-- roles-update --\n";
$edit = ['id' => 4, 'display_name' => 'Manager', 'description' => 'new text'];
$r = call('update', $edit);
check('without is_default the default role does not move', $r['code'] === 200 && column('SELECT id FROM roles WHERE is_default = 1') === [3]);
$r = call('update', $edit + ['is_default' => 'false']);
check("is_default 'false' on another role changes nothing", $r['code'] === 200 && column('SELECT id FROM roles WHERE is_default = 1') === [3]);
$r = call('update', $edit + ['is_default' => 'true']);
check('ticking the box moves the default, and only one role has it', $r['code'] === 200 && column('SELECT id FROM roles WHERE is_default = 1') === [4]);
$r = call('update', $edit + ['is_default' => 'false']);
check('the default cannot be cleared, only moved', $r['code'] === 409 && column('SELECT id FROM roles WHERE is_default = 1') === [4]);
$r = call('update', ['id' => 1, 'display_name' => 'Super', 'is_default' => 'true']);
check('an admin cannot make super_admin the default', $r['code'] === 403 && column('SELECT id FROM roles WHERE is_default = 1') === [4]);

echo "-- roles-assign with replace_role_id --\n";
$rolesOf20 = 'SELECT role_id FROM user_roles WHERE user_id = 20 ORDER BY 1';
$r = call('assign', ['user_id' => 20, 'role_id' => 4, 'replace_role_id' => 3]);
check('the user ends with the new role only', $r['code'] === 200 && column($rolesOf20) === [4]);
$r = call('assign', ['user_id' => 20, 'role_id' => 1, 'replace_role_id' => 4]);
check('the role ceiling still applies, and nothing changes', $r['code'] === 403 && column($rolesOf20) === [4]);
foreach (['4.0', '04', ' 4'] as $same) {
    $r = call('assign', ['user_id' => 20, 'role_id' => 4, 'replace_role_id' => $same]);
    check("the same role written as '$same' does not leave the user with none", column($rolesOf20) === [4]);
}
$pdo->exec("CREATE TRIGGER no_delete BEFORE DELETE ON user_roles BEGIN SELECT RAISE(ABORT, 'simulated'); END");
$r = call('assign', ['user_id' => 20, 'role_id' => 3, 'replace_role_id' => 4]);
check('if the old role cannot be removed, the new one is not kept', $r['code'] === 500 && column($rolesOf20) === [4]);

echo "\n" . ($fails === 0 ? "ALL PASS\n" : "$fails FAILURE(S)\n");
exit($fails === 0 ? 0 : 1);
