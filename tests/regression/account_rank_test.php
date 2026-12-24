<?php
/**
 * account_rank_test.php — who may reset, delete, edit and give roles to whom, run through the real
 * handlers, permission helpers and GrantPolicy on an in-memory SQLite database.
 *
 * Covers audit findings IMS-AUTH-001, 003, 005, 008 and 012. Exit 0 = all pass.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$ROOT = dirname(__DIR__, 2);
require_once $ROOT . '/core/auth/ACL.php';
foreach (['Acl', 'Users', 'ActivityLog', 'GrantPolicy'] as $helper) {
    require_once $ROOT . "/core/helpers/$helper.php";
}

$fails = 0;
function check($label, $cond) {
    global $fails;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . "\n";
    if (!$cond) { $fails++; }
}

/** Not an Exception, so the handler's own catch blocks let it through, as exit() would. */
class Answered extends Error {}

function send_json_response($success, $authenticated, $code, $message, $data = null) {
    $GLOBALS['answer'] = ['code' => $code, 'message' => $message];
    throw new Answered();
}
function requireGrantPolicy() {}

require_once $ROOT . '/api/handlers/users/users_api.php';
require_once $ROOT . '/api/handlers/acl/acl_api.php';

// The delete handler alone: the rest of server_api.php runs on include.
$source = file_get_contents($ROOT . '/api/handlers/server/server_api.php');
$start = strpos($source, 'function handleDeleteConfiguration(');
eval(substr($source, $start, strpos($source, "\n}", $start) + 2 - $start));

class ServerConfiguration {
    public static function loadByUuid($pdo, $uuid) { return new self(); }
    public function get($field) { return ['created_by' => 99, 'configuration_status' => 1, 'id' => 7][$field]; }
}
class SchemaHelper { public static function hasTable($pdo, $table) { return false; } }
class FakeBuilder {
    public function deleteConfiguration($uuid, $force) { return ['success' => true, 'components_released' => 0]; }
}

/** SQLite has no ON DUPLICATE KEY. No case here inserts a duplicate, so the clause is dropped. */
class TestPDO extends PDO {
    #[\ReturnTypeWillChange]
    public function prepare($sql, $options = []) {
        return parent::prepare(preg_replace('/ON DUPLICATE KEY UPDATE.*/s', '', $sql), $options);
    }
}

const SUPER = 10; const ADMIN = 20; const HELPDESK = 30; const TECH = 40; const MANAGER = 50; const VIEWER = 60;
$HASH = password_hash('Own-pass1', PASSWORD_BCRYPT, ['cost' => 4]);

function freshDatabase() {
    global $pdo, $HASH;
    $pdo = new TestPDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->sqliteCreateFunction('NOW', function () { return '2026-12-24 00:00:00'; }, 0);
    $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, email TEXT, password TEXT, firstname TEXT,
        lastname TEXT, status TEXT, created_at TEXT, password_changed_at TEXT)');
    $pdo->exec('CREATE TABLE roles (id INTEGER PRIMARY KEY, name TEXT, display_name TEXT, description TEXT,
        is_system INT DEFAULT 0, is_default INT DEFAULT 0, updated_at TEXT)');
    $pdo->exec('CREATE TABLE permissions (id INTEGER PRIMARY KEY, name TEXT, is_basic INT DEFAULT 0)');
    $pdo->exec('CREATE TABLE role_permissions (role_id INT, permission_id INT, granted INT)');
    $pdo->exec('CREATE TABLE user_permissions (id INTEGER PRIMARY KEY, user_id INT, permission_id INT, created_at TEXT)');
    $pdo->exec('CREATE TABLE user_roles (id INTEGER PRIMARY KEY, user_id INT, role_id INT, assigned_by INT)');
    $pdo->exec('CREATE TABLE auth_tokens (user_id INT)');
    $pdo->exec('CREATE TABLE notifications (id INTEGER PRIMARY KEY, user_id INT)');
    $pdo->exec('CREATE TABLE password_resets (user_id INT)');
    $pdo->exec('CREATE TABLE inventory_log (user_id INT, component_type TEXT, component_id INT, action TEXT, old_data TEXT, new_data TEXT, notes TEXT,
        ip_address TEXT, user_agent TEXT, created_at TEXT)');
    $pdo->exec("INSERT INTO roles (id, name) VALUES (1,'super_admin'),(2,'admin'),(3,'helpdesk'),(4,'technician'),(5,'manager'),(6,'viewer')");
    $names = ['users.create', 'users.edit', 'users.delete', 'users.manage_roles', 'acl.manage', 'cpu.view',
              'server.delete', 'server.delete_all', 'server.edit_all'];
    foreach ($names as $i => $name) {
        $pdo->exec('INSERT INTO permissions (id, name) VALUES (' . ($i + 1) . ", '$name')");
    }
    foreach ([3 => [1, 2, 3, 4, 5, 6], 4 => [6, 7, 8], 5 => [6, 7, 8, 9], 6 => [6]] as $role => $permissions) {
        foreach ($permissions as $id) { $pdo->exec("INSERT INTO role_permissions VALUES ($role, $id, 1)"); }
    }
    // A row that is switched off is not something the role grants.
    $pdo->exec('INSERT INTO role_permissions VALUES (6, 9, 0)');
    foreach ([SUPER => 1, 11 => 1, ADMIN => 2, 21 => 2, HELPDESK => 3, TECH => 4, MANAGER => 5, VIEWER => 6] as $id => $role) {
        $pdo->prepare("INSERT INTO users (id, username, email, password, status) VALUES (?, ?, ?, ?, 'active')")
            ->execute([$id, "user$id", "u$id@example.invalid", $HASH]);
        $pdo->exec("INSERT INTO user_roles (user_id, role_id) VALUES ($id, $role)");
    }
}
function run(callable $handler, $actorId, array $post) {
    global $pdo, $answer;
    $GLOBALS['_permission_cache'] = [];
    $_GET = []; $_POST = $post; $answer = null;
    $user = ['id' => $actorId, 'username' => "user$actorId"];
    try { $handler($user); } catch (Answered $e) {}
    return $GLOBALS['answer']['code'];
}
function users($operation, $actorId, array $post) {
    return run(function ($user) use ($operation) { handleUserOperations($operation, $user); }, $actorId, $post);
}
function roles($operation, $actorId, array $post) {
    return run(function ($user) use ($operation) {
        global $pdo, $ROOT;
        $acl = new ACL($pdo);
        $_POST['action'] = "roles-$operation";
        include $ROOT . '/api/handlers/acl/roles_api.php';
    }, $actorId, $post);
}
function value($sql) { global $pdo; return $pdo->query($sql)->fetchColumn(); }
function refusals($actorId) { return (int)value("SELECT COUNT(*) FROM inventory_log WHERE action = 'access_refused' AND user_id = $actorId"); }
function clearLimiter() {
    require_once dirname(__DIR__, 2) . '/core/helpers/RateLimiter.php';
    foreach ([SUPER, ADMIN] as $id) { (new RateLimiter())->clear("users-reset-password:$id"); }
}

$reset = ['new_password' => 'New-pass1', 'confirm_password' => 'New-pass1', 'admin_password' => 'Own-pass1'];
$actions = [
    'reset-password' => function ($a, $t) use ($reset) { return users('reset-password', $a, ['user_id' => $t] + $reset); },
    'delete'         => function ($a, $t) { return users('delete', $a, ['user_id' => $t]); },
    'update e-mail'  => function ($a, $t) { return users('update', $a, ['user_id' => $t, 'email' => 'x@example.invalid']); },
];
$name = [SUPER => 'super_admin', 11 => 'super_admin', ADMIN => 'admin', 21 => 'admin', HELPDESK => 'helpdesk', VIEWER => 'viewer'];

echo "-- actor rank against target rank --\n";
clearLimiter();
foreach ($actions as $label => $do) {
    foreach ([[ADMIN, 11, 403], [HELPDESK, 11, 403], [HELPDESK, 21, 403],
              [SUPER, 11, 200], [SUPER, 21, 200], [ADMIN, 21, 200], [ADMIN, VIEWER, 200]] as [$actor, $target, $want]) {
        freshDatabase();
        $before = value("SELECT password || email || status FROM users WHERE id = $target");
        $code = $do($actor, $target);
        $ok = $code === $want;
        if ($want === 403) {
            $ok = $ok && value("SELECT password || email || status FROM users WHERE id = $target") === $before
                && (int)value("SELECT COUNT(*) FROM user_roles WHERE user_id = $target") === 1;
            // Password reset turns helpdesk away at its own role check, before rank is looked at.
            if (!($label === 'reset-password' && $actor === HELPDESK)) { $ok = $ok && refusals($actor) === 1; }
        }
        check("$label: {$name[$actor]} on {$name[$target]} gives $want" . ($want === 403 ? ', changes nothing, is logged' : ''), $ok);
    }
}
clearLimiter();

echo "-- user IDs --\n";
freshDatabase();
check("delete with '11.4' is refused, not rounded", users('delete', ADMIN, ['user_id' => '11.4']) === 400 && value('SELECT COUNT(*) FROM users WHERE id = 11') == 1);
check("own account written as '20.0' is still not deletable", users('delete', ADMIN, ['user_id' => '20.0']) === 400);
check("own e-mail through '20.0' is refused", users('update', ADMIN, ['user_id' => '20.0', 'email' => 'x@example.invalid']) === 400
    && value('SELECT email FROM users WHERE id = 20') === 'u20@example.invalid');

echo "-- giving a role --\n";
freshDatabase();
$new = ['username' => 'newuser', 'email' => 'n@example.invalid', 'password' => 'New-pass1'];
check('helpdesk cannot assign manager, which holds more', roles('assign', HELPDESK, ['user_id' => VIEWER, 'role_id' => 5]) === 403
    && value('SELECT COUNT(*) FROM user_roles WHERE role_id = 5 AND user_id = ' . VIEWER) == 0);
check('and it is logged', refusals(HELPDESK) === 1);
check('nor to itself', roles('assign', HELPDESK, ['user_id' => HELPDESK, 'role_id' => 5]) === 403);
check('nor on a new account', users('create', HELPDESK, $new + ['role_id' => 5]) === 403 && value("SELECT COUNT(*) FROM users WHERE username = 'newuser'") == 0);
check('helpdesk can assign viewer, all of which it holds', roles('assign', HELPDESK, ['user_id' => TECH, 'role_id' => 6]) === 200);
check('helpdesk can still take a stronger role away', roles('remove_user', HELPDESK, ['user_id' => TECH, 'role_id' => 4]) === 200);
check('admin can assign manager', roles('assign', ADMIN, ['user_id' => VIEWER, 'role_id' => 5]) === 200);
check('admin cannot assign super_admin', roles('assign', ADMIN, ['user_id' => ADMIN, 'role_id' => 1]) === 403);
check('admin cannot change what super_admin holds, and it is logged',
    roles('update_permissions', ADMIN, ['role_id' => 1, 'permissions' => [6 => '1']]) === 403 && refusals(ADMIN) === 2);

echo "-- acl-assign_permission --\n";
freshDatabase();
$grant = function ($actor, $target, $permission) {
    return run(function ($user) { handleACLOperations('assign_permission', $user); }, $actor, ['user_id' => $target, 'permission' => $permission]);
};
$direct = 'SELECT COUNT(*) FROM user_permissions';
check('a permission the actor does not hold is refused', $grant(HELPDESK, VIEWER, 'server.edit_all') === 403 && value($direct) == 0);
check('so is a more senior account', $grant(HELPDESK, SUPER, 'cpu.view') === 403 && value($direct) == 0);
check('a held permission is given', $grant(HELPDESK, TECH, 'users.edit') === 200 && value($direct) == 1);
check('and leaves an activity row', value("SELECT COUNT(*) FROM inventory_log WHERE action = 'assign_permission' AND component_id = " . TECH) == 1);
check('an unknown permission is still a 400', $grant(ADMIN, VIEWER, 'no.such') === 400);

echo "-- deleting another person's build --\n";
$deleteBuild = function ($actor) {
    return run(function ($user) { handleDeleteConfiguration(new FakeBuilder(), $user); }, $actor, ['config_uuid' => 'x']);
};
check('technician, who may not edit it, is refused', $deleteBuild(TECH) === 403);
check('manager, who may, is not', $deleteBuild(MANAGER) === 200);
check('admin is not', $deleteBuild(ADMIN) === 200);
$pdo->exec('DELETE FROM role_permissions WHERE role_id = 5 AND permission_id = 8');
check('manager without server.delete_all is refused', $deleteBuild(MANAGER) === 403);
check('the owner always may', $deleteBuild(99) === 200);

echo "\n" . ($fails === 0 ? "ALL PASS\n" : "$fails FAILURE(S)\n");
exit($fails === 0 ? 0 : 1);
