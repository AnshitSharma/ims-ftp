<?php
/**
 * stock_log_test.php — every stock and account change leaves its record, and a refused or failed
 * one leaves none. Runs the real functions on an in-memory SQLite database with a one-model catalogue.
 *
 * Covers audit findings IMS-INV-001, 006, 019, 020 and IMS-SEC-002. Exit 0 = all pass.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$ROOT = dirname(__DIR__, 2);
$CATALOGUE = sys_get_temp_dir() . '/ims-stock-log-' . getmypid();
mkdir("$CATALOGUE/cpu", 0700, true);
const MODEL = '11111111-2222-4333-8444-555555555555';
file_put_contents("$CATALOGUE/cpu/Cpu-details-level-3.json",
    json_encode([['brand' => 'Test', 'models' => [['model' => 'T1', 'UUID' => MODEL]]]]));
register_shutdown_function(function () use ($CATALOGUE) {
    unlink("$CATALOGUE/cpu/Cpu-details-level-3.json");
    rmdir("$CATALOGUE/cpu");
    rmdir($CATALOGUE);
});
putenv("IMS_DATA_PATH=$CATALOGUE");
$_ENV['IMS_DATA_PATH'] = $CATALOGUE;
putenv('JWT_SECRET=test-only-not-a-secret');
$_ENV['JWT_SECRET'] = 'test-only-not-a-secret';

/** Not an Exception, so the handler's own catch blocks let it through, as exit() would. */
class Answered extends Error {}
function send_json_response($success, $authenticated, $code, $message, $data = null) {
    $GLOBALS['answer'] = ['code' => $code, 'message' => $message];
    throw new Answered();
}
class JWTHelper {
    public static function cleanupExpiredTokens($pdo) {}
    public static function generateToken($claims, $expiry) { return 't'; }
    public static function generateRefreshToken() { return 'r'; }
    public static function storeRefreshToken($pdo, $id, $token, $expiry) {}
    public static function getTokenFromHeader() { return 't'; }
    public static function verifyToken($token, $pdo = null) { return ['user_id' => 7]; }
}
function requireGrantPolicy() {}
require_once $ROOT . '/core/auth/ACL.php';
foreach (['SchemaHelper', 'Acl', 'Inventory', 'Users', 'ActivityLog', 'GrantPolicy', 'RateLimiter'] as $helper) {
    require_once $ROOT . "/core/helpers/$helper.php";
}
require_once $ROOT . '/core/models/server/ServerBuilder.php';
require_once $ROOT . '/core/models/commands/AddComponentCommand.php';
require_once $ROOT . '/core/models/commands/RemoveComponentCommand.php';
require_once $ROOT . '/core/models/commands/ReplaceComponentCommand.php';
require_once $ROOT . '/core/models/commands/TransitionStatusCommand.php';
require_once $ROOT . '/core/models/rack/RackEnclosure.php';
require_once $ROOT . '/api/handlers/users/users_api.php';
require_once $ROOT . '/api/handlers/auth/auth_api.php';

define('VALID_COMPONENT_TYPES', ['cpu', 'ram', 'storage', 'motherboard', 'nic', 'caddy', 'chassis', 'pciecard', 'risercard',
    'hbacard', 'sfp', 'serverplatform', 'networkdevice', 'cable']);

$fails = 0;
function check($label, $cond) {
    global $fails;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . "\n";
    if (!$cond) { $fails++; }
}

/** MariaDB syntax SQLite lacks. Nothing here inserts a duplicate or runs in parallel. */
class TestPDO extends PDO {
    #[\ReturnTypeWillChange]
    public function prepare($sql, $options = []) {
        if (strpos($sql, 'INFORMATION_SCHEMA.COLUMNS') !== false) {
            return parent::prepare('SELECT name FROM pragma_table_info(?)');
        }
        $sql = preg_replace(['/ON DUPLICATE KEY UPDATE.*/s', '/\bFOR UPDATE\b/'], '', $sql);
        return parent::prepare(preg_replace('/DELETE target FROM config_components target.*/s',
            'DELETE FROM config_components WHERE config_uuid = ?', $sql), $options);
    }
}

$pdo = new TestPDO('sqlite::memory:', null, null,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->sqliteCreateFunction('NOW', function () { return '2026-12-24 00:00:00'; }, 0);
$pdo->sqliteCreateFunction('CURDATE', function () { return '2026-12-24'; }, 0);

$unitColumns = 'ID INTEGER PRIMARY KEY, UUID TEXT, AssetTag TEXT, SerialNumber TEXT UNIQUE, Status INT DEFAULT 1, status_v2 TEXT,
    ServerUUID TEXT, Location TEXT, location_uuid TEXT, RackPosition TEXT, StoreLocation TEXT, PurchaseDate TEXT,
    InstallationDate TEXT, WarrantyEndDate TEXT, Flag TEXT, Notes TEXT, CreatedAt TEXT, UpdatedAt TEXT, VendorID INT';
foreach (VALID_COMPONENT_TYPES as $type) {
    $pdo->exec("CREATE TABLE {$type}inventory ($unitColumns)");
    $GLOBALS['_schema_table_cache'][$type . 'inventory'] = true;
    foreach (['location_uuid', 'AssetTag', 'StoreLocation'] as $column) {
        $GLOBALS['_schema_column_cache']["{$type}inventory.$column"] = true;
    }
}
$pdo->exec('ALTER TABLE raminventory ADD FailDate TEXT'); // set up like the four tables that have it
$LOG = 'CREATE TABLE inventory_log (id INTEGER PRIMARY KEY, user_id INT, component_type TEXT, component_id INT, action TEXT,
    old_data TEXT, new_data TEXT, notes TEXT, ip_address TEXT, user_agent TEXT, created_at TEXT)';
$pdo->exec($LOG);
$pdo->exec('CREATE TABLE component_movements (id INTEGER PRIMARY KEY, component_type TEXT, inventory_id INT, component_uuid TEXT,
    component_name TEXT, serial_number TEXT, asset_tag TEXT, from_location_uuid TEXT, from_location_name TEXT, from_store_location TEXT,
    to_location_uuid TEXT, to_location_name TEXT, to_store_location TEXT, reason TEXT, ticket_id INT, handover_user_id INT,
    moved_by INT, moved_at TEXT)');
$pdo->exec('CREATE TABLE server_movements (id INTEGER PRIMARY KEY, config_uuid TEXT, from_location_uuid TEXT, from_location_name TEXT,
    from_rack_uuid TEXT, from_rack_name TEXT, from_floor TEXT, from_start_u INT, from_u_height INT, to_location_uuid TEXT,
    to_location_name TEXT, to_rack_uuid TEXT, to_rack_name TEXT, to_floor TEXT, to_start_u INT, to_u_height INT, components_moved INT,
    reason TEXT, ticket_id INT, moved_by INT, moved_at TEXT)');
$pdo->exec('CREATE TABLE locations (location_uuid TEXT, name TEXT, is_active INT)');
$pdo->exec("INSERT INTO locations VALUES ('noida', 'Noida', 1), ('jaipur', 'Jaipur', 1)");
$pdo->exec('CREATE TABLE server_configurations (id INTEGER PRIMARY KEY, config_uuid TEXT, server_name TEXT, created_by INT, chassis_uuid TEXT,
    motherboard_uuid TEXT, power_consumption REAL, compatibility_score REAL, validation_results TEXT, configuration_status INT, status_v2 TEXT,
    location TEXT, location_uuid TEXT, rack_position TEXT, created_at TEXT, updated_at TEXT, is_virtual INT DEFAULT 0, revision INT DEFAULT 0)');
$pdo->exec('CREATE TABLE config_components (id INTEGER PRIMARY KEY, config_uuid TEXT, component_type TEXT, inventory_table TEXT, inventory_id INT,
    spec_uuid TEXT, serial_number TEXT, parent_id INT, slot_ref TEXT, added_at TEXT, added_by INT, removed_at TEXT)');
$pdo->exec('CREATE TABLE config_resources (config_uuid TEXT, provider_id INT, consumer_id INT)');
$pdo->exec('CREATE TABLE config_events (config_uuid TEXT, revision INT, event TEXT, component_type TEXT, component_id INT, actor INT,
    payload TEXT, created_at TEXT)');
$pdo->exec('CREATE TABLE server_configuration_history (config_uuid TEXT)');
$pdo->exec('CREATE TABLE racks (rack_uuid TEXT, name TEXT, total_u INT, floor TEXT, location_uuid TEXT)');
$pdo->exec("INSERT INTO racks VALUES ('rack', 'R1', 42, '2', 'noida')");
$pdo->exec('CREATE TABLE rack_enclosures (enclosure_uuid TEXT, rack_uuid TEXT, name TEXT, model TEXT, chassis_uuid TEXT, start_u INT, u_height INT,
    slot_count INT, serial_number TEXT, notes TEXT, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE rack_servers (config_uuid TEXT, rack_uuid TEXT, start_u INT, u_height INT, enclosure_uuid TEXT, slot_index INT, updated_at TEXT)');
foreach (['component_movements', 'server_movements', 'locations', 'rack_enclosures'] as $table) {
    $GLOBALS['_schema_table_cache'][$table] = true;
}
foreach (['racks.location_uuid', 'racks.floor', 'server_configurations.location_uuid', 'rack_servers.enclosure_uuid', 'rack_servers.slot_index'] as $c) {
    $GLOBALS['_schema_column_cache'][$c] = true;
}
foreach (['rack_network_devices', 'server_ip_addresses'] as $table) { $GLOBALS['_schema_table_cache'][$table] = false; }

function rows($sql) { global $pdo; return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC); }
/** The rows written since the last call. */
function fresh($table = 'inventory_log') {
    static $seen = [];
    $new = rows("SELECT * FROM $table WHERE id > " . ($seen[$table] ?? 0) . ' ORDER BY id');
    if ($new) { $seen[$table] = end($new)['id']; }
    return $new;
}
function threw(callable $f) { try { $f(); return null; } catch (Exception $e) { return $e; } }

// The parsed-catalogue cache is a file in logs/; the one-model catalogue must not land in it.
$cache = new ReflectionProperty('ComponentDataService', 'specCache');
$cache->setAccessible(true);
$cache->setValue(ComponentDataService::getInstance(), null);

echo "-- stock units --\n";
$made = addComponent($pdo, 'cpu', ['UUID' => MODEL, 'SerialNumber' => 'SN1', 'location_uuid' => 'noida', 'Notes' => 'first'], 7);
$log = fresh();
check('adding a unit writes one row, with who and which', count($log) === 1 && $log[0]['action'] === 'Component created'
    && $log[0]['user_id'] == 7 && $log[0]['component_type'] === 'cpu' && $log[0]['component_id'] == $made['id']
    && strpos($log[0]['notes'], $made['asset_tag']) !== false && strpos($log[0]['notes'], 'SN1') !== false);
check('and its values', (json_decode($log[0]['new_data'] ?? '', true)['Location'] ?? null) === 'Noida');
check('a refused add writes none', threw(function () use ($pdo) { addComponent($pdo, 'cpu', ['UUID' => MODEL], 7); }) !== null && !fresh());

updateComponent($pdo, 'cpu', $made['id'], ['Status' => '0', 'Notes' => 'second'], 8);
$log = fresh();
check('an edit writes one row with the old and new values', count($log) === 1 && $log[0]['action'] === 'Component updated' && $log[0]['user_id'] == 8
    && json_decode($log[0]['old_data'], true)['Notes'] === 'first' && json_decode($log[0]['new_data'], true)['Notes'] === 'second');
check('readable in the notes', strpos($log[0]['notes'], 'Status: Available -> Failed; Notes: first -> second') !== false);
check('and no movement', !fresh('component_movements'));
updateComponent($pdo, 'cpu', $made['id'], ['Status' => '0', 'Notes' => 'second', 'SerialNumber' => 'SN1'], 8);
check('saving without a change writes none', !fresh());
check('a refused edit writes none', threw(function () use ($pdo, $made) { updateComponent($pdo, 'cpu', $made['id'], ['Status' => '2'], 8); }) !== null && !fresh());

updateComponent($pdo, 'cpu', $made['id'], ['location_uuid' => 'jaipur', 'StoreLocation' => 'Shelf 1'], 8);
$moves = fresh('component_movements');
check('a new site writes one movement row', count($moves) === 1 && $moves[0]['from_location_name'] === 'Noida' && $moves[0]['to_location_name'] === 'Jaipur'
    && $moves[0]['to_store_location'] === 'Shelf 1' && $moves[0]['moved_by'] == 8 && $moves[0]['inventory_id'] == $made['id']);
check('and one activity row', count(fresh()) === 1);

updateComponent($pdo, 'cpu', $made['id'], ['Notes' => "\u{092D} caf\u{00E9}"], 8);
$log = fresh();
check('letters the notes column cannot hold become ?, and stay in the values', strpos($log[0]['notes'], "? caf\u{00E9}") !== false
    && json_decode($log[0]['new_data'], true)['Notes'] === "\u{092D} caf\u{00E9}");

$pdo->exec("INSERT INTO config_components (id, config_uuid, component_type, inventory_table, inventory_id, removed_at) VALUES
    (900, 'c', 'cpu', 'cpuinventory', {$made['id']}, NULL), (901, 'c', 'cpu', 'cpuinventory', {$made['id']}, '2026-01-01'), (902, 'c', 'ram', 'raminventory', {$made['id']}, NULL)");
updateComponent($pdo, 'cpu', $made['id'], ['SerialNumber' => 'SN9'], 8);
check('the copy of a serial in the build follows an edit, and only that one',
    array_column(rows('SELECT serial_number s FROM config_components ORDER BY id'), 's') === ['SN9', null, null]);
updateComponent($pdo, 'cpu', $made['id'], ['SerialNumber' => 'SN1'], 8);
$pdo->exec('DELETE FROM config_components');
fresh();

echo "-- the log cannot be written --\n";
$pdo->exec('ALTER TABLE inventory_log RENAME TO away');
$count = rows('SELECT COUNT(*) n FROM cpuinventory')[0]['n'];
check('nothing is added', threw(function () use ($pdo) { addComponent($pdo, 'cpu', ['UUID' => MODEL, 'Location' => 'Noida'], 7); }) !== null
    && rows('SELECT COUNT(*) n FROM cpuinventory')[0]['n'] == $count);
check('nothing is edited', threw(function () use ($pdo, $made) { updateComponent($pdo, 'cpu', $made['id'], ['Notes' => 'x', 'location_uuid' => 'noida'], 7); }) !== null
    && rows('SELECT Location l FROM cpuinventory')[0]['l'] === 'Jaipur' && !fresh('component_movements'));
check('nothing is deleted', threw(function () use ($pdo, $made) { deleteComponent($pdo, 'cpu', $made['id'], 7); }) !== null
    && rows('SELECT COUNT(*) n FROM cpuinventory')[0]['n'] == $count);
$pdo->exec('ALTER TABLE away RENAME TO inventory_log');

deleteComponent($pdo, 'cpu', $made['id'], 9);
$log = fresh();
check('a delete keeps the last values', count($log) === 1 && $log[0]['action'] === 'Component deleted' && $log[0]['user_id'] == 9
    && json_decode($log[0]['old_data'], true)['SerialNumber'] === 'SN1');
deleteComponent($pdo, 'cpu', $made['id'], 9);
check('deleting a unit that is gone writes none', !fresh());

echo "-- parts in servers --\n";
function server($uuid, $id) {
    global $pdo;
    $pdo->exec("INSERT INTO server_configurations (id, config_uuid, server_name, configuration_status, status_v2, location_uuid) VALUES ($id, '$uuid', 'Server $id', 0, 'draft', 'noida')");
}
function apply($command, array $set) {
    global $pdo;
    foreach ($set as $name => $value) {
        $p = new ReflectionProperty($command, $name); $p->setAccessible(true); $p->setValue($command, $value);
    }
    $m = new ReflectionMethod($command, 'apply'); $m->setAccessible(true);
    $pdo->beginTransaction();
    $m->invoke($command, $pdo, (new ReflectionClass('TargetState'))->newInstanceWithoutConstructor());
    $pdo->commit();
}
server('conf-1', 31);
$pdo->exec("INSERT INTO hbacardinventory (ID, UUID, AssetTag, SerialNumber, Status) VALUES (48, 'hba', 'BDC-HBA-000048', 'H48', 1), (49, 'hba', 'BDC-HBA-000049', NULL, 1)");
$unit = function ($id, $serial) { return ['table' => 'hbacardinventory', 'data' => ['ID' => $id, 'SerialNumber' => $serial]]; };
apply(new AddComponentCommand($pdo, 'conf-1', 'hbacard', 'hba', [], 7), ['resolvedInventoryRow' => $unit(48, 'H48')]);
$log = fresh();
check('adding a part names the exact unit', count($log) === 1 && $log[0]['action'] === 'Component added' && $log[0]['component_type'] === 'server'
    && $log[0]['component_id'] == 31 && $log[0]['user_id'] == 7 && strpos($log[0]['notes'], 'BDC-HBA-000048, SN H48') !== false
    && json_decode($log[0]['new_data'], true)['inventory_id'] === 48);
check('in the words the dashboard reads', preg_match('/^(?:Added|Removed) (\w+) \(/', $log[0]['notes']) === 1
    && strpos($log[0]['notes'], 'server config conf-1') !== false);
$event = json_decode(rows('SELECT payload p FROM config_events')[0]['p'], true);
check('and so does the build event', ($event['inventory_id'] ?? null) == 48 && $event['inventory_table'] === 'hbacardinventory');

// MariaDB returns whole numbers; SQLite on PHP 8.0 returns text.
$live = rows('SELECT * FROM config_components')[0];
$live['id'] = (int)$live['id'];
apply(new ReplaceComponentCommand($pdo, 'conf-1', 'hbacard', 'hba', null, 'hba', [], 8), ['oldRow' => $live, 'newInventoryRow' => $unit(49, null)]);
$log = fresh();
check('a replace writes what came out and what went in', array_column($log, 'action') === ['Component removed', 'Component added']
    && strpos($log[0]['notes'], 'BDC-HBA-000048') !== false && strpos($log[1]['notes'], 'BDC-HBA-000049') !== false);

$live = rows('SELECT * FROM config_components WHERE removed_at IS NULL')[0];
$live['id'] = (int)$live['id'];
apply(new RemoveComponentCommand($pdo, 'conf-1', 'hbacard', 'hba', null, false, 9), ['targetRow' => $live]);
$log = fresh();
check('a remove names the exact unit', count($log) === 1 && $log[0]['action'] === 'Component removed' && strpos($log[0]['notes'], 'BDC-HBA-000049') !== false);

$builder = new ServerBuilder($pdo);
server('conf-2', 32);
$pdo->exec("INSERT INTO storageinventory (ID, UUID, AssetTag, Status, ServerUUID) VALUES (5, 'ssd', 'BDC-STO-000005', 2, 'conf-2'), (6, 'ssd', 'BDC-STO-000006', 2, 'conf-2')");
$pdo->exec("INSERT INTO serverplatforminventory (ID, UUID, AssetTag, Status, ServerUUID) VALUES (3, 'box', 'BDC-SRV-000003', 2, 'conf-2')");
$pdo->exec('ALTER TABLE inventory_log RENAME TO away');
$result = $builder->deleteConfiguration('conf-2', true, 9);
$pdo->exec('ALTER TABLE away RENAME TO inventory_log');
check('a server is not deleted when the log cannot be written', !$result['success']
    && count(rows("SELECT ID FROM storageinventory WHERE ServerUUID = 'conf-2'")) === 2);
$result = $builder->deleteConfiguration('conf-2', false, 9);
check('a refused server delete writes none', !$result['success'] && !fresh());
$result = $builder->deleteConfiguration('conf-2', true, 9);
$log = fresh();
check('deleting a server with three parts leaves three rows', $result['success'] && $result['components_released'] === 3 && count($log) === 3
    && array_unique(array_column($log, 'user_id')) == [9] && strpos($log[0]['notes'], 'Server 32') !== false);
check('each naming its unit', array_map(function ($r) { return json_decode($r['old_data'], true)['asset_tag']; }, $log)
    === ['BDC-STO-000005', 'BDC-STO-000006', 'BDC-SRV-000003']);

server('conf-3', 33);
$pdo->exec("UPDATE storageinventory SET Status = 2, ServerUUID = 'conf-3' WHERE ID = 5");
$pdo->beginTransaction();
$builder->clearConfigurationComponents('conf-3', 9);
$pdo->commit();
$log = fresh();
check('clearing a server records its parts too', count($log) === 1 && $log[0]['component_id'] == 33 && strpos($log[0]['notes'], 'BDC-STO-000005') !== false);

foreach (['platform_uuid', 'platform_version_uuid', 'platform_name', 'serial_number'] as $column) { $pdo->exec("ALTER TABLE server_configurations ADD $column TEXT"); }
$retire = function ($config, $virtual, $to = 'retired') use ($pdo) {
    $pdo->exec("UPDATE storageinventory SET Status = 2, ServerUUID = '$config' WHERE ID = 5");
    $pdo->exec("UPDATE server_configurations SET platform_name = 'Box' WHERE config_uuid = '$config'");
    apply(new TransitionStatusCommand($pdo, $config, $to, '', 9), ['isVirtual' => $virtual]);
    return rows("SELECT s.Status s, s.ServerUUID u, c.platform_name p, c.status_v2 v FROM storageinventory s, server_configurations c
                  WHERE s.ID = 5 AND c.config_uuid = '$config'")[0];
};
server('conf-5', 45);
fresh();
check('deploying a server keeps its parts', $retire('conf-5', false, 'deployed') == ['s' => 2, 'u' => 'conf-5', 'p' => 'Box', 'v' => 'deployed'] && !fresh());
check('retiring one returns them to stock', $retire('conf-5', false) == ['s' => 1, 'u' => null, 'p' => null, 'v' => 'retired']);
$log = fresh();
check('and the log says why', count($log) === 1 && strpos($log[0]['notes'], 'server was retired') !== false);
check('a virtual build keeps its design', $retire('conf-5', true)['p'] === 'Box');

$serial = function () { return rows("SELECT serial_number n FROM server_configurations WHERE config_uuid = 'conf-5'")[0]['n']; };
$pdo->exec("UPDATE server_configurations SET serial_number = 'OWN' WHERE config_uuid = 'conf-5'");
$pdo->exec("INSERT INTO rack_servers VALUES ('conf-5', 'rack', 30, 2, NULL, NULL, NULL), ('conf-6', 'rack', 32, 2, NULL, NULL, NULL)");
fresh('server_movements');
$retire('conf-5', false);
$moves = fresh('server_movements');
check('a retired server leaves its rack, and the move is recorded', !rows("SELECT 1 FROM rack_servers WHERE config_uuid = 'conf-5'")
    && count($moves) === 1 && $moves[0]['from_start_u'] == 30 && $moves[0]['to_rack_uuid'] === null && $moves[0]['reason'] === 'Server retired');
check('no other server does', count(rows("SELECT 1 FROM rack_servers WHERE config_uuid = 'conf-6'")) === 1);
check('it keeps a serial of its own', $serial() === 'OWN');
$pdo->exec("INSERT INTO serverplatforminventory (ID, UUID, SerialNumber, Status, ServerUUID) VALUES (9, 'box', 'OWN', 2, 'conf-5')");
$retire('conf-5', false);
$box = rows('SELECT Status s, ServerUUID u, SerialNumber n FROM serverplatforminventory WHERE ID = 9')[0];
check('a serial it shares with its box stays with the box only', $serial() === null && $box == ['s' => 1, 'u' => null, 'n' => 'OWN']);
$pdo->exec("DELETE FROM rack_servers");
$pdo->exec("DELETE FROM serverplatforminventory WHERE ID = 9");
$pdo->exec('UPDATE storageinventory SET Status = 1, ServerUUID = NULL WHERE ID = 5');
fresh();

echo "-- status, failure date and site (IMS-INV-016, 017, 018, 023) --\n";
server('conf-4', 36);
$today = todayInIndia();
$pdo->exec("INSERT INTO raminventory (ID, UUID, AssetTag, Status, Location, location_uuid) VALUES (1, 'dimm', 'BDC-RAM-000001', 1, 'Noida', 'noida')");
$ram = function () { return rows('SELECT Status s, status_v2 v, FailDate f, ServerUUID u FROM raminventory WHERE ID = 1')[0]; };
updateComponent($pdo, 'ram', 1, ['Status' => '0'], 8);
check('a unit marked failed gets the date', $ram()['f'] === $today);
updateComponent($pdo, 'ram', 1, ['Status' => '0', 'FailDate' => '2026-01-02'], 8);
check('a date that was given is kept', $ram()['f'] === '2026-01-02');
updateComponent($pdo, 'ram', 1, ['Status' => '1'], 8);
check('a unit that works again has none', $ram()['f'] === null);

$claim = function () { $GLOBALS['pdo']->exec("UPDATE raminventory SET Status = 2, ServerUUID = 'conf-4' WHERE ID = 1"); };
$claim();
$e = threw(function () use ($pdo) { updateComponent($pdo, 'ram', 1, ['location_uuid' => 'jaipur', 'Location' => 'Jaipur'], 8); });
check('the site of an installed unit cannot be edited', $e instanceof InvalidArgumentException && strpos($e->getMessage(), 'follow the server') !== false);
check('its other fields can', threw(function () use ($pdo) { updateComponent($pdo, 'ram', 1, ['Location' => 'Noida', 'Notes' => 'n'], 8); }) === null);
fresh();

$row = ['id' => 0, 'component_type' => 'ram', 'spec_uuid' => 'dimm', 'inventory_table' => 'raminventory', 'inventory_id' => 1, 'serial_number' => null, 'slot_ref' => null];
apply(new RemoveComponentCommand($pdo, 'conf-4', 'ram', 'dimm', null, false, 9, null, 1, false, true, 'ECC errors'), ['targetRow' => $row]);
$log = fresh();
check('a part removed as failed is failed, with the date', $ram() == ['s' => 0, 'v' => 'failed', 'f' => $today, 'u' => null]);
check('and the log says why', count($log) === 1 && strpos($log[0]['notes'], 'Marked as failed: ECC errors') !== false);

$gate = new ReflectionMethod('AddComponentCommand', 'assertInventoryAvailability');
$gate->setAccessible(true);
$command = new AddComponentCommand($pdo, 'conf-4', 'ram', 'dimm', ['override_used' => true], 7);
check('a failed unit cannot be installed, override or not', threw(function () use ($gate, $command) {
    $gate->invoke($command, ['Status' => 0], ['is_virtual' => 0], ['override_used' => true]);
}) instanceof CommandFailed);

echo "-- enclosure --\n";
$pdo->exec("INSERT INTO rack_enclosures (enclosure_uuid, rack_uuid, name, start_u, u_height, slot_count) VALUES ('enc', 'rack', 'Box', 10, 2, 4)");
foreach ([34, 35] as $slot => $id) {
    server("conf-$id", $id);
    $pdo->exec("INSERT INTO rack_servers VALUES ('conf-$id', 'rack', 10, 2, 'enc', " . ($slot + 1) . ', NULL)');
}
$pdo->exec("UPDATE rack_enclosures SET start_u = 20");
$moved = RackEnclosure::restampSleds($pdo, 'enc', 9);
$moves = fresh('server_movements');
check('moving a box with two servers writes two movement rows', $moved === 2 && count($moves) === 2 && $moves[0]['from_start_u'] == 10
    && $moves[0]['to_start_u'] == 20 && $moves[0]['moved_by'] == 9 && strpos($moves[0]['reason'], 'Box') !== false);

echo "-- accounts --\n";
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT UNIQUE, email TEXT, password TEXT, firstname TEXT, lastname TEXT,
    status TEXT DEFAULT \'active\', created_at TEXT, password_changed_at TEXT)');
$pdo->exec('CREATE TABLE roles (id INTEGER PRIMARY KEY, name TEXT, is_default INT)');
$pdo->exec("INSERT INTO roles VALUES (1, 'super_admin', 0), (6, 'viewer', 1)");
$pdo->exec('CREATE TABLE user_roles (id INTEGER PRIMARY KEY, user_id INT, role_id INT, assigned_by INT, assigned_at TEXT)');
$pdo->exec('CREATE TABLE permissions (id INTEGER PRIMARY KEY, name TEXT, is_basic INT)');
$pdo->exec('CREATE TABLE role_permissions (role_id INT, permission_id INT, granted INT)');
$pdo->exec('CREATE TABLE user_permissions (user_id INT, permission_id INT)');
$pdo->exec('CREATE TABLE auth_tokens (user_id INT)');
$pdo->exec('CREATE TABLE notifications (id INTEGER PRIMARY KEY, user_id INT)');
$pdo->exec('CREATE TABLE password_resets (user_id INT, token TEXT, expires_at TEXT, used_at TEXT)');
$pdo->prepare("INSERT INTO users (id, username, password) VALUES (7, 'boss', ?)")->execute([password_hash('Right-pass1', PASSWORD_BCRYPT, ['cost' => 4])]);
$pdo->exec('INSERT INTO user_roles (user_id, role_id) VALUES (7, 1)');
function ask(callable $f, array $post) {
    $GLOBALS['_permission_cache'] = [];
    $_POST = $post; $_GET = []; $GLOBALS['answer'] = null;
    try { $f(); } catch (Answered $e) {}
    return $GLOBALS['answer']['code'] ?? null;
}
function users($operation, array $post) {
    return ask(function () use ($operation) { handleUserOperations($operation, ['id' => 7, 'username' => 'boss']); }, $post);
}
$one = function ($action) { $log = fresh(); return count($log) === 1 && $log[0]['action'] === $action ? $log[0] : null; };

check('creating a user', users('create', ['username' => 'anna', 'email' => 'a@example.invalid', 'password' => 'Secret-pass1']) === 201 && ($row = $one('User created')) && $row['user_id'] == 7);
$anna = (int)rows("SELECT id FROM users WHERE username = 'anna'")[0]['id'];
check('without the password', strpos(json_encode($row), 'Secret-pass1') === false && strpos(json_encode($row), '$2y') === false);
check('a refused create writes none', users('create', ['username' => 'anna', 'email' => 'b@example.invalid', 'password' => 'Secret-pass1']) === 400 && !fresh());
check('editing a user', users('update', ['user_id' => $anna, 'status' => 'inactive']) === 200 && ($row = $one('User updated')) && strpos($row['notes'], 'status: active -> inactive') !== false);
check('editing nothing writes none', users('update', ['user_id' => $anna, 'status' => 'inactive']) === 200 && !fresh());
check('a user that does not exist is not updated', users('update', ['user_id' => 999, 'status' => 'inactive']) === 404 && !fresh());
check('an id is a whole number', users('get', ['user_id' => $anna . 'abc']) === 400 && users('get', ['user_id' => $anna]) === 200);
check('deleting a user', users('delete', ['user_id' => $anna]) === 200 && ($row = $one('User deleted')) && strpos($row['notes'], 'anna') !== false);

foreach (['boss', 'nobody-here', 'boss:unknown', 'nobody-here:unknown'] as $name) { (new RateLimiter())->clear("login-fail:$name"); }
check('signing in', ask('handleLogin', ['username' => 'boss', 'password' => 'Right-pass1']) === 200 && ($row = $one('User login')) && $row['user_id'] == 7);
check('a failed sign-in names the account, not an actor', ask('handleLogin', ['username' => 'boss', 'password' => 'Typed-pass1']) === 401
    && ($row = $one('Login failed')) && $row['user_id'] === null && $row['component_id'] == 7 && strpos(json_encode($row), 'Typed-pass1') === false);
check('an unknown name is not stored', ask('handleLogin', ['username' => 'nobody-here', 'password' => 'x']) === 401
    && ($row = $one('Login failed')) && strpos(json_encode($row), 'nobody-here') === false);
for ($i = 0; $i < 8; $i++) { ask('handleLogin', ['username' => 'nobody-here', 'password' => 'x']); }
check('repeated failures stop at the limit', $GLOBALS['answer']['code'] === 429 && count(fresh()) === 4);
foreach (['boss', 'nobody-here', 'boss:unknown', 'nobody-here:unknown'] as $name) { (new RateLimiter())->clear("login-fail:$name"); }
check('signing out', ask('handleLogout', []) === 200 && $one('User logout'));
check('changing your password', ask('handleChangePassword', ['current_password' => 'Right-pass1', 'new_password' => 'Other-pass1']) === 200 && $one('Password changed'));
$pdo->exec("INSERT INTO password_resets VALUES (7, '" . hash('sha256', 'link') . "', '2099-01-01 00:00:00', NULL)");
check('using a reset link', ask('handleResetPassword', ['token' => 'link', 'new_password' => 'Third-pass1']) === 200 && $one('Password changed'));

check('a day filter means that day in India', buildInventoryLogFilters(['date_from' => '2026-12-02', 'date_to' => '2026-12-02'])[1]
    === [':date_from' => '2026-12-01 18:30:00', ':date_to' => '2026-12-02 18:29:59']);

echo "\n" . ($fails === 0 ? "ALL PASS\n" : "$fails FAILURE(S)\n");
exit($fails === 0 ? 0 : 1);
