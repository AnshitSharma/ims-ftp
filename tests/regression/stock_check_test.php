<?php
/**
 * stock_check_test.php — the records check lists each kind of disagreement once, and a failed
 * location update stops the move instead of being logged and forgotten.
 *
 * Covers audit findings IMS-INV-008 and 012. In-memory SQLite. Exit 0 = all pass.
 */

error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '1');

$ROOT = dirname(__DIR__, 2);
putenv('JWT_SECRET=test-only-not-a-secret');
$_ENV['JWT_SECRET'] = 'test-only-not-a-secret';
require_once $ROOT . '/core/helpers/BaseFunctions.php';
require_once $ROOT . '/core/helpers/StockCheck.php';
require_once $ROOT . '/core/models/location/LocationResolver.php';

$fails = 0;
function check($label, $cond, $detail = '') {
    global $fails;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " [$detail]") . "\n";
    if (!$cond) { $fails++; }
}
class TestPDO extends PDO {
    #[\ReturnTypeWillChange]
    public function prepare($sql, $options = []) { return parent::prepare(preg_replace('/\bFOR UPDATE\b/', '', $sql), $options); }
    #[\ReturnTypeWillChange]
    public function query($sql, $mode = null, ...$args) {
        if (preg_match("/^SHOW COLUMNS FROM `(\\w+)` LIKE '(\\w+)'/", $sql, $m)) {
            $sql = "SELECT name FROM pragma_table_info('$m[1]') WHERE name = '$m[2]'";
        } elseif (preg_match("/^SHOW TABLES LIKE '(\\w+)'/", $sql, $m)) {
            $sql = "SELECT name FROM sqlite_master WHERE name = '$m[1]'";
        }
        return parent::query($sql);
    }
}
$pdo = new TestPDO('sqlite::memory:', null, null,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->sqliteCreateFunction('NOW', function () { return '2026-01-01 00:00:00'; });
$unit = '(ID INTEGER PRIMARY KEY, UUID TEXT, AssetTag TEXT, SerialNumber TEXT, Status INT, ServerUUID TEXT, Location TEXT, location_uuid TEXT, RackPosition TEXT, UpdatedAt TEXT';
$pdo->exec("CREATE TABLE raminventory $unit)");
$pdo->exec("CREATE TABLE serverplatforminventory $unit)");
$pdo->exec("CREATE TABLE nicinventory $unit, SourceType TEXT)");
$pdo->exec('CREATE TABLE server_configurations (id INTEGER PRIMARY KEY, config_uuid TEXT, server_name TEXT, serial_number TEXT, is_virtual INT,
    location TEXT, location_uuid TEXT, chassis_uuid TEXT, rack_position TEXT)');
$pdo->exec('CREATE TABLE config_components (id INTEGER PRIMARY KEY, config_uuid TEXT, component_type TEXT, inventory_table TEXT, inventory_id INT,
    serial_number TEXT, removed_at TEXT)');
$pdo->exec('CREATE TABLE racks (rack_uuid TEXT, name TEXT, location TEXT, location_uuid TEXT, total_u INT)');
$pdo->exec('CREATE TABLE rack_servers (rack_uuid TEXT, config_uuid TEXT, start_u INT, u_height INT)');
$pdo->exec('CREATE TABLE locations (location_uuid TEXT, name TEXT)');
$pdo->exec("INSERT INTO locations VALUES ('a', 'A'), ('b', 'B')");
$pdo->exec("INSERT INTO racks VALUES ('r', 'Rack', 'A', 'a', 42)");
$pdo->exec("INSERT INTO server_configurations (id, config_uuid, server_name, serial_number, is_virtual, location, location_uuid) VALUES
    (1, 's1', 'one', 'S1', 0, 'A', 'a'), (2, 's2', 'two', 'S2', 0, 'A', 'a'), (3, 'v', 'virtual', NULL, 1, NULL, NULL)");
$pdo->exec("INSERT INTO rack_servers VALUES ('r', 's1', 10, 2), ('r', 's2', 12, 1)");
$pdo->exec("INSERT INTO raminventory (ID, SerialNumber, Status, ServerUUID, location_uuid) VALUES (1, 'R1', 2, 's1', 'a'), (2, 'R2', 1, NULL, 'b')");
$pdo->exec("INSERT INTO serverplatforminventory (ID, SerialNumber, Status, ServerUUID, location_uuid) VALUES (1, 's1', 2, 's1', 'a')");
$pdo->exec("INSERT INTO nicinventory (ID, Status, ServerUUID, SourceType) VALUES (1, 2, 's1', 'onboard')");
$pdo->exec("INSERT INTO config_components (id, config_uuid, component_type, inventory_table, inventory_id, serial_number, removed_at) VALUES
    (1, 's1', 'ram', 'raminventory', 1, NULL, NULL), (2, 's1', 'chassis', 'serverplatforminventory', 1, 's1', NULL),
    (3, 's1', 'nic', 'nicinventory', 1, NULL, NULL), (4, 'v', 'ram', NULL, NULL, NULL, NULL), (5, 's2', 'ram', 'raminventory', 99, NULL, '2026-01-01')");

function counts() {
    global $pdo;
    $r = StockCheck::run($pdo);
    return ['agree' => $r['agree']] + array_filter(array_column($r['checks'], 'count', 'key'));
}
echo "-- the records check --\n";
check('records that agree give an empty report', counts() === ['agree' => true], json_encode(counts()));
$cases = [
    'missing_unit'    => ['UPDATE config_components SET removed_at = NULL WHERE id = 5'],
    'unit_elsewhere'  => ["UPDATE raminventory SET ServerUUID = 's2' WHERE ID = 1"],
    'two_servers'     => ["INSERT INTO config_components VALUES (6, 's2', 'ram', 'raminventory', 1, NULL, NULL)"],
    'in_use_nowhere'  => ['UPDATE raminventory SET Status = 2 WHERE ID = 2'],
    'free_but_bound'  => ["UPDATE raminventory SET ServerUUID = 's1' WHERE ID = 2"],
    'platform_serial' => ["UPDATE serverplatforminventory SET SerialNumber = 'X' WHERE ID = 1"],
    'serial_copy'     => ["UPDATE config_components SET serial_number = 'X' WHERE id = 1"],
    'overlap'         => ["UPDATE rack_servers SET start_u = 11 WHERE config_uuid = 's2'"],
    'site'            => ["UPDATE raminventory SET location_uuid = 'b' WHERE ID = 1"],
    'loose_port'      => ['UPDATE nicinventory SET Status = 1, ServerUUID = NULL WHERE ID = 1', 'DELETE FROM config_components WHERE id = 3'],
];
foreach ($cases as $key => $changes) {
    $pdo->beginTransaction();
    array_map([$pdo, 'exec'], $changes);
    $got = counts();
    check("$key is reported", !$got['agree'] && ($got[$key] ?? 0) === 1, json_encode($got));
    $pdo->rollBack();
}

echo "-- a failed location update --\n";
$pdo->exec("UPDATE racks SET location = 'B', location_uuid = 'b'");
$moved = LocationResolver::syncRack($pdo, 'r');
check('a rack that changes site takes its parts along', $moved === ['configs' => 2, 'components' => 3], json_encode($moved));
$pdo->exec("CREATE TRIGGER boom BEFORE UPDATE ON raminventory BEGIN SELECT RAISE(ABORT, 'boom'); END");
$threw = false;
try { LocationResolver::syncRack($pdo, 'r'); } catch (PDOException $e) { $threw = true; }
check('an error in one table reaches the caller', $threw);

echo "\n" . ($fails === 0 ? "ALL PASS\n" : "$fails FAILURE(S)\n");
exit($fails === 0 ? 0 : 1);
