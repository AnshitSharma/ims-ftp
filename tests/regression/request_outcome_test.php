<?php
/**
 * request_outcome_test.php — a request says what it really did, and asks for what its approval needs.
 * Runs the real pipeline classes on an in-memory SQLite database.
 *
 * Covers audit findings IMS-PIPE-001, 002, 007, 008 and 009. Exit 0 = all pass.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$ROOT = dirname(__DIR__, 2);
$CATALOGUE = sys_get_temp_dir() . '/ims-request-outcome-' . getmypid();
mkdir($CATALOGUE, 0700, true);
register_shutdown_function(function () use ($CATALOGUE) { rmdir($CATALOGUE); });
putenv("IMS_DATA_PATH=$CATALOGUE");
$_ENV['IMS_DATA_PATH'] = $CATALOGUE;

define('VALID_COMPONENT_TYPES', ['cpu', 'ram', 'storage', 'motherboard', 'nic', 'caddy', 'chassis', 'pciecard', 'risercard',
    'hbacard', 'sfp', 'serverplatform', 'networkdevice', 'cable']);
require_once $ROOT . '/core/models/pipelines/PipelineManager.php';

$fails = 0;
function check($label, $cond, $detail = '') {
    global $fails;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " [$detail]") . "\n";
    if (!$cond) { $fails++; }
}

/** Drops the locking syntax SQLite lacks, and keeps the statements so their order can be checked. */
class TestPDO extends PDO {
    public $log = [];
    #[\ReturnTypeWillChange]
    public function prepare($sql, $options = []) {
        $this->log[] = trim(preg_replace('/\s+/', ' ', $sql));
        if (strpos($sql, 'INFORMATION_SCHEMA.COLUMNS') !== false) {
            return parent::prepare('SELECT name FROM pragma_table_info(?)');
        }
        return parent::prepare(preg_replace('/\bFOR UPDATE\b/', '', $sql), $options);
    }
    #[\ReturnTypeWillChange]
    public function query($sql, $mode = null, ...$args) {
        if (preg_match("/^SHOW COLUMNS FROM `(\w+)` LIKE '(\w+)'/", $sql, $m)) {
            $sql = "SELECT name FROM pragma_table_info('$m[1]') WHERE name = '$m[2]'";
        } elseif (preg_match("/^SHOW TABLES LIKE '(\w+)'/", $sql, $m)) {
            $sql = "SELECT name FROM sqlite_master WHERE name = '$m[1]'";
        }
        return parent::query($sql);
    }
}

$pdo = new TestPDO('sqlite::memory:', null, null,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->sqliteCreateFunction('NOW', function () { return '2026-12-24 00:00:00'; }, 0);
$pdo->sqliteCreateFunction('SUBSTRING', function ($s, $from) { return substr((string)$s, $from - 1); }, 2);

const NOIDA = 'aaaaaaaa-0000-4000-8000-000000000001';
const JAIPUR = 'aaaaaaaa-0000-4000-8000-000000000002';
const LOOSE = 'bbbbbbbb-0000-4000-8000-000000000001';
const RACKED = 'bbbbbbbb-0000-4000-8000-000000000002';
const RACK = 'cccccccc-0000-4000-8000-000000000001';

$pdo->exec("
CREATE TABLE users (id INTEGER PRIMARY KEY, firstname TEXT, lastname TEXT, username TEXT, email TEXT, status TEXT);
CREATE TABLE roles (id INTEGER PRIMARY KEY, name TEXT, display_name TEXT);
CREATE TABLE user_roles (user_id INT, role_id INT);
CREATE TABLE tickets (id INTEGER PRIMARY KEY, ticket_number TEXT, title TEXT, description TEXT, status TEXT, priority TEXT,
    target_server_uuid TEXT, pipeline_template_id INT, pipeline_type_name TEXT, current_stage_progress_id INT, parent_ticket_id INT,
    created_by INT, assigned_to INT, rejection_reason TEXT, completion_notes TEXT, created_at TEXT, updated_at TEXT, submitted_at TEXT, completed_at TEXT);
CREATE TABLE ticket_actions (id INTEGER PRIMARY KEY, ticket_id INT, position INT, action_type TEXT, payload TEXT,
    status TEXT DEFAULT 'pending', result TEXT, executed_at TEXT, updated_at TEXT);
CREATE TABLE ticket_stage_progress (id INTEGER PRIMARY KEY, ticket_id INT, stage_template_id INT, name TEXT, position INT, status TEXT,
    assigned_to_user_id INT, assigned_to_role_id INT, claimed_by_user_id INT, claimed_at TEXT, started_at TEXT, completed_at TEXT,
    completed_by_user_id INT, notes TEXT, effect_type TEXT, effect_config TEXT, created_at TEXT, updated_at TEXT);
CREATE TABLE ticket_history (id INTEGER PRIMARY KEY, ticket_id INT, action TEXT, old_value TEXT, new_value TEXT, changed_by INT,
    notes TEXT, ip_address TEXT, user_agent TEXT, created_at TEXT);
CREATE TABLE pipeline_templates (id INTEGER PRIMARY KEY, name TEXT, description TEXT, is_active INT, is_system INT, asks_for_server INT,
    asks_for_components INT, created_by INT, created_at TEXT, updated_at TEXT);
CREATE TABLE pipeline_stages (id INTEGER PRIMARY KEY, pipeline_template_id INT, name TEXT, instructions TEXT, position INT,
    default_assignee_user_id INT, default_assignee_role_id INT, effect_type TEXT, effect_config TEXT, created_at TEXT, updated_at TEXT);
CREATE TABLE locations (location_uuid TEXT, name TEXT, is_active INT);
CREATE TABLE racks (rack_uuid TEXT, name TEXT, location TEXT, location_uuid TEXT, floor TEXT, total_u INT);
CREATE TABLE rack_servers (id INTEGER PRIMARY KEY, rack_uuid TEXT, config_uuid TEXT, start_u INT, u_height INT, enclosure_uuid TEXT, slot_index INT);
CREATE TABLE rack_enclosures (enclosure_uuid TEXT, rack_uuid TEXT, name TEXT, chassis_uuid TEXT, model TEXT, start_u INT, u_height INT, slot_rows INT, slot_cols INT);
CREATE TABLE server_configurations (config_uuid TEXT, server_name TEXT, serial_number TEXT, description TEXT, notes TEXT, is_virtual INT DEFAULT 0,
    status_v2 TEXT, configuration_status INT, chassis_uuid TEXT, location TEXT, location_uuid TEXT, rack_position TEXT, updated_at TEXT);
CREATE TABLE server_movements (id INTEGER PRIMARY KEY, config_uuid TEXT,
    from_location_uuid TEXT, from_location_name TEXT, from_rack_uuid TEXT, from_rack_name TEXT, from_floor TEXT, from_start_u INT, from_u_height INT,
    to_location_uuid TEXT, to_location_name TEXT, to_rack_uuid TEXT, to_rack_name TEXT, to_floor TEXT, to_start_u INT, to_u_height INT,
    components_moved INT, reason TEXT, ticket_id INT, moved_by INT, moved_at TEXT);
INSERT INTO users VALUES (1,'','','boss','','active'),(2,'','','asker','','active'),(3,'','','gone','','inactive'),(4,'','','tech','','active');
INSERT INTO roles VALUES (1,'super_admin','Super admin'),(2,'admin','Admin'),(3,'crew','Crew'),(4,'empty','Empty');
INSERT INTO user_roles VALUES (1,2),(4,3),(3,4);
INSERT INTO pipeline_templates VALUES (1,'Fit','',1,0,0,0,1,'','');
INSERT INTO pipeline_stages (id,pipeline_template_id,name,position,default_assignee_user_id,default_assignee_role_id) VALUES
    (1,1,'Left',1,3,NULL),(2,1,'Here',2,4,NULL),(3,1,'Nobody',3,NULL,4),(4,1,'Crew',4,NULL,3);
INSERT INTO locations VALUES ('" . NOIDA . "','Noida',1),('" . JAIPUR . "','Jaipur',1),('old','Closed site',0);
INSERT INTO racks VALUES ('" . RACK . "','R1','Noida','" . NOIDA . "',NULL,42);
INSERT INTO server_configurations (config_uuid,server_name,location,location_uuid,status_v2) VALUES
    ('" . LOOSE . "','loose','Noida','" . NOIDA . "','draft'),('" . RACKED . "','racked','Noida','" . NOIDA . "','draft');
INSERT INTO rack_servers (rack_uuid,config_uuid,start_u,u_height) VALUES ('" . RACK . "','" . RACKED . "',5,1);
");

foreach (VALID_COMPONENT_TYPES as $type) {
    $pdo->exec("CREATE TABLE {$type}inventory (ID INTEGER PRIMARY KEY, UUID TEXT, SerialNumber TEXT, Status INT, ServerUUID TEXT,
        Location TEXT, location_uuid TEXT, RackPosition TEXT, StoreLocation TEXT, UpdatedAt TEXT)");
}
$pdo->exec("INSERT INTO cpuinventory (ID,UUID,Status,ServerUUID,Location,location_uuid) VALUES (1,'m',2,'" . LOOSE . "','Noida','" . NOIDA . "')");

$requests = 0;
/** A request on its second step; $ran says whether step 1 already did its work. */
function request($ran) {
    global $pdo, $requests;
    $id = ++$requests;
    $pdo->exec("INSERT INTO tickets (id,ticket_number,title,status,pipeline_template_id,created_by) VALUES ($id,'T-$id','t','in_progress',1,2)");
    $pdo->exec("INSERT INTO ticket_stage_progress (id,ticket_id,name,position,status,assigned_to_user_id) VALUES
        (" . ($id * 10) . ",$id,'One',1,'completed',1),(" . ($id * 10 + 1) . ",$id,'Two',2,'active',1)");
    $pdo->prepare("INSERT INTO ticket_actions (ticket_id,position,action_type,payload,status) VALUES ($id,1,'server.config.update',?,?)")
        ->execute([json_encode(['config_uuid' => LOOSE, 'server_name' => 'loose', 'fields' => ['notes' => 'x']]), $ran ? 'executed' : 'pending']);
    return $id;
}
function lastNote($id) {
    global $pdo;
    return (string)$pdo->query("SELECT notes FROM ticket_history WHERE ticket_id=$id AND action IN ('pipeline_rejected','pipeline_cancelled') ORDER BY id DESC LIMIT 1")->fetchColumn();
}

$manager = new PipelineManager($pdo);

echo "-- PIPE-001: ending a request names the work that stays done --\n";
foreach (['reject', 'cancel'] as $how) {
    foreach ([true, false] as $ran) {
        $id = request($ran);
        $r = $how === 'reject' ? $manager->rejectStage($id, $id * 10 + 1, 1, 'no', true) : $manager->cancelPipeline($id, 1, 'no');
        $said = $r['message'] ?? '';
        check("$how works" . ($ran ? ' after work ran' : ' before any work'), $r['success'], implode('; ', $r['errors']));
        check($ran ? "$how names what was done" : "$how says nothing was performed",
            $ran ? strpos($said, 'NOT undone') !== false && strpos($said, 'nothing') === false : strpos($said, 'nothing was performed') !== false, $said);
        check("$how: the history agrees", (strpos(lastNote($id), 'NOT undone') !== false) === $ran, lastNote($id));
    }
}
$id = request(true);
$r = $manager->cancelPipeline($id, 2, 'no', true);
check('the requester still cannot cancel after work ran', !$r['success']);

echo "-- PIPE-007: the request is locked before anything is read --\n";
foreach (['completeStage' => [null, true], 'rejectStage' => ['no', true]] as $method => $rest) {
    $id = request(false);
    $pdo->log = [];
    $manager->$method($id, $id * 10 + 1, 1, ...$rest);
    check("$method locks the request first", preg_match('/FROM tickets WHERE id = \? FOR UPDATE$/', $pdo->log[0] ?? '') === 1, $pdo->log[0] ?? 'nothing ran');
}

echo "-- PIPE-008: a step whose usual owner left goes to the admins --\n";
$pdo->exec('DELETE FROM tickets');
$pdo->exec('DELETE FROM ticket_stage_progress');
$pdo->exec('DELETE FROM ticket_history');
$r = $manager->createPipeline(1, ['title' => 'New', 'description' => 'd'], 2);
check('the request is created', $r['success'], implode('; ', $r['errors'] ?? []));
$owners = [];
foreach ($pdo->query('SELECT name, assigned_to_user_id u, assigned_to_role_id r FROM ticket_stage_progress ORDER BY position')->fetchAll() as $s) {
    $owners[$s['name']] = $s['u'] ? "user {$s['u']}" : "role {$s['r']}";
}
check('an inactive person is replaced by the admins', ($owners['Left'] ?? '') === 'role 2', json_encode($owners));
check('a team with nobody active is too', ($owners['Nobody'] ?? '') === 'role 2', json_encode($owners));
check('working owners are kept', ($owners['Here'] ?? '') === 'user 4' && ($owners['Crew'] ?? '') === 'role 3', json_encode($owners));
check('the history says so, once per step', (int)$pdo->query("SELECT COUNT(*) FROM ticket_history WHERE action='stage_reassigned'")->fetchColumn() === 2);

$executor = new RequestActionExecutor($pdo);
$ask = function ($type, $payload) use ($executor) {
    $r = $executor->preflight($type, $payload);
    return $r['valid'] ? '' : implode('; ', $r['errors']);
};

echo "-- PIPE-009: a rack needs a position --\n";
$move = ['config_uuid' => LOOSE, 'location_uuid' => NOIDA, 'rack_uuid' => RACK];
check('a rack alone is refused', strpos($ask('server.relocate', $move), 'start U') !== false, $ask('server.relocate', $move));
check('start U 0 is refused', $ask('server.relocate', $move + ['start_u' => '0']) !== '');
check('a start U is enough', $ask('server.relocate', $move + ['start_u' => '7']) === '', $ask('server.relocate', $move + ['start_u' => '7']));
$bay = $move + ['enclosure_uuid' => RACK, 'slot_index' => '1'];
check('a bay is enough', strpos($ask('server.relocate', $bay), 'start U') === false, $ask('server.relocate', $bay));
check('a location alone is enough', $ask('server.relocate', ['config_uuid' => LOOSE, 'location_uuid' => JAIPUR]) === '');

echo "-- PIPE-002: a location change moves the server, or is refused --\n";
$edit = function ($uuid, $fields) { return ['config_uuid' => $uuid, 'fields' => $fields]; };
check('an unknown location is refused', strpos($ask('server.config.update', $edit(LOOSE, ['location' => 'Nowhere'])), 'does not exist') !== false);
check('a retired one too', $ask('server.config.update', $edit(LOOSE, ['location' => 'Closed site'])) !== '');
check('a racked server is sent to Move server', strpos($ask('server.config.update', $edit(RACKED, ['location' => 'Jaipur'])), 'Move server') !== false);
check('its own location is not a change', $ask('server.config.update', $edit(RACKED, ['location' => 'Noida', 'notes' => 'n'])) === '');
$r = $executor->execute('server.config.update', $edit(LOOSE, ['location' => 'Jaipur', 'notes' => 'new']), 2, 99);
check('approval works', $r['success'], implode('; ', $r['errors']));
$row = $pdo->query("SELECT location, location_uuid, notes FROM server_configurations WHERE config_uuid='" . LOOSE . "'")->fetch();
check('the name and the site both changed', $row['location'] === 'Jaipur' && $row['location_uuid'] === JAIPUR, json_encode($row));
check('the other field too', $row['notes'] === 'new');
$part = $pdo->query('SELECT Location, location_uuid FROM cpuinventory')->fetch();
check('the part inside moved with it', $part['Location'] === 'Jaipur' && $part['location_uuid'] === JAIPUR, json_encode($part));
check('the move is in the movement history', (int)$pdo->query('SELECT COUNT(*) FROM server_movements')->fetchColumn() === 1);

echo "-- PIPE-012, 015, 016, 034, 036: the exact unit --\n";
const MODEL = 'dddddddd-0000-4000-8000-000000000001';
$pdo->exec("INSERT INTO raminventory (ID,UUID,SerialNumber,Status,Location,location_uuid) VALUES
    (1,'" . MODEL . "','SA',1,'Jaipur','" . JAIPUR . "'),(2,'" . MODEL . "','SB',1,'Noida','" . NOIDA . "')");
$fit = ['config_uuid' => LOOSE, 'component_type' => 'ram', 'component_uuid' => MODEL];
check('several free units and none named is refused', strpos($ask('server.component.add', $fit), '2 units of this model are free') !== false, $ask('server.component.add', $fit));
$at = function ($unit) { global $pdo; return LocationResolver::checkComponentForConfig($pdo, LOOSE, 'ram', MODEL, null, $unit)['match']; };
check('the location answer is about the named unit', $at(1) === true && $at(2) === false && $at(null) === true, json_encode([$at(1), $at(2), $at(null)]));
check('a retired site is refused for a handover', $ask('inventory.component.relocate', ['component_type' => 'ram', 'inventory_id' => 1, 'location_uuid' => 'eeeeeeee-0000-4000-8000-000000000001']) !== '');
check('an unknown server is refused', strpos($ask('server.relocate', ['config_uuid' => MODEL, 'location_uuid' => NOIDA]), 'no longer exists') !== false);
$pdo->exec("INSERT INTO tickets (id,ticket_number,status) VALUES (900,'T-900','in_progress'),(901,'T-901','in_progress'),(902,'T-902','completed')");
$pdo->exec("UPDATE tickets SET parent_ticket_id = 900 WHERE id = 901");
foreach ([900, 901, 902] as $id) {
    $pdo->prepare("INSERT INTO ticket_actions (ticket_id,position,action_type,payload) VALUES (?,1,'server.component.add',?)")->execute([$id, json_encode($fit + ['inventory_id' => 2])]);
}
$named = function ($id) use ($pdo) { return RequestActionExecutor::openRequestsNaming($pdo, $id)['ram#2'] ?? []; };
check('open requests naming a unit are found', $named(0) === ['T-900', 'T-901'], json_encode($named(0)));
check('its own prerequisite does not count', $named(900) === [] && $named(901) === [], json_encode([$named(900), $named(901)]));
$text = json_encode($executor->details('server.component.add', $fit + ['inventory_id' => 2], true, 900), JSON_UNESCAPED_UNICODE);
check('the approver sees the unit and where it is', strpos($text, 'SN SB') !== false && strpos($text, 'free at Noida') !== false, $text);
$text = json_encode($executor->details('server.config.update', $edit(LOOSE, ['notes' => 'later']), true, 1), JSON_UNESCAPED_UNICODE);
check('and the old and new value', strpos($text, 'new → later') !== false, $text);

echo "-- PIPE-037: an old copy of a type cannot be saved --\n";
$types = new PipelineTemplateManager($pdo);
$pdo->exec("UPDATE pipeline_templates SET updated_at = 'later', is_active = 0");
$r = $types->updateTemplate(1, ['description' => 'mine'], 1, 'earlier');
check('it is refused', !$r['success'] && !empty($r['stale']), json_encode($r));
check('the current copy is saved', $types->updateTemplate(1, ['description' => 'mine'], 1, 'later')['success']);

echo "-- INV-010, INV-011, DUP-002: racks and sites --\n";
$site = function ($uuid) use ($pdo) { return LocationResolver::siteProblem($pdo, $uuid)['code'] ?? 0; };
check('an active, a retired and an unknown site', [$site(NOIDA), $site('old'), $site('none')] === [0, 400, 404]);
$reads = function () use ($pdo) {
    $pdo->log = [];
    $found = array_column(RackPlacement::occupancy($pdo, RACK), 'label');
    return [$found, count(preg_grep('/FROM rack_\w+ .*FOR UPDATE$/', $pdo->log))];
};
[$found, $locked] = $reads();
check('a page reads a rack without a lock', $locked === 0 && in_array('racked', $found, true), json_encode([$found, $locked]));
$pdo->beginTransaction();
[$again, $locked] = $reads();
$pdo->rollBack();
check('a placement reads it with one', $locked >= 1 && $again === $found, json_encode([$again, $locked]));

echo "-- PIPE-025, PIPE-041: who is told, and who may take a step --\n";
$pdo->exec("
CREATE TABLE notifications (id INTEGER PRIMARY KEY, user_id INT, event TEXT, ticket_id INT, actor_user_id INT, title TEXT, body TEXT, link TEXT);
CREATE TABLE notification_deliveries (id INTEGER PRIMARY KEY);
CREATE TABLE user_notification_prefs (user_id INT, email_enabled INT, teams_enabled INT);");
foreach (['notifications', 'notification_deliveries', 'user_notification_prefs'] as $table) {
    $GLOBALS['_schema_table_cache'][$table] = true;
}
if (!function_exists('userHasRole')) {
    function userHasRole($pdo, $userId, $role) { return (int)$userId === 1 && $role === 'admin'; }
}
$told = function ($id) use ($pdo) {
    return $pdo->query("SELECT event || ':' || user_id FROM notifications WHERE ticket_id = $id ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
};
$id = request(false);
$pdo->exec("UPDATE ticket_stage_progress SET assigned_to_user_id = NULL, assigned_to_role_id = 3 WHERE id = " . ($id * 10 + 1));
$manager->cancelPipeline($id, 1, 'no');
check('a cancel tells the requester and the step owner', $told($id) === ['pipeline_cancelled:2', 'pipeline_cancelled:4'], json_encode($told($id)));
$id = request(false);
$pdo->exec("UPDATE ticket_stage_progress SET assigned_to_user_id = 2 WHERE id = " . ($id * 10 + 1));
$manager->cancelPipeline($id, 1, 'no');
check('somebody who is both hears once', $told($id) === ['pipeline_cancelled:2'], json_encode($told($id)));
$id = request(false);
$pdo->exec("INSERT INTO ticket_stage_progress (id,ticket_id,name,position,status,assigned_to_user_id) VALUES (" . ($id * 10 + 2) . ",$id,'Three',3,'pending',1)");
$manager->reassignStage($id, $id * 10 + 2, 'user', 4, 1);
check('a waiting step is reassigned quietly', $told($id) === [], json_encode($told($id)));
$manager->reassignStage($id, $id * 10 + 1, 'user', 4, 1);
check('the step in hand is not', $told($id) === ['stage_reassigned:4'], json_encode($told($id)));
$id = request(false);
$pdo->exec("UPDATE ticket_stage_progress SET assigned_to_user_id = NULL, assigned_to_role_id = 2, effect_type = 'execute_request' WHERE id = " . ($id * 10 + 1));
$pdo->exec("UPDATE ticket_actions SET payload = '{\"config_uuid\":\"none\",\"fields\":{\"notes\":\"x\"}}' WHERE ticket_id = $id");
$pdo->exec("UPDATE tickets SET created_by = 1 WHERE id = $id");
$r = $manager->claimStage($id, $id * 10 + 1, 1, true);
check('the requester cannot take the step that approves it', !$r['success'] && strpos($r['errors'][0], 'own request') !== false, json_encode($r));
$pdo->exec("UPDATE tickets SET created_by = 2 WHERE id = $id");
$r = $manager->claimStage($id, $id * 10 + 1, 1, true);
check('another admin can', $r['success'], json_encode($r));
$r = $manager->completeStage($id, $id * 10 + 1, 1, null, true);
check('a failed approval tells the requester', !$r['success'] && $told($id) === ['execution_failed:2'], json_encode([$r['errors'], $told($id)]));

echo $fails === 0 ? "ALL PASS\n" : "$fails FAILED\n";
exit($fails === 0 ? 0 : 1);
