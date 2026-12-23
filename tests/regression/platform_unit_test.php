<?php
/**
 * platform_unit_test.php — installing a compute platform claims the box that is really in the
 * server, and ports built into a board are never counted or offered as spare network cards.
 *
 * Covers audit findings IMS-INV-003, 005, 015, IMS-SRV-005, IMS-PIPE-014 and 031. In-memory SQLite.
 * Exit 0 = all pass.
 */

error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '1');

$ROOT = dirname(__DIR__, 2);
putenv('JWT_SECRET=test-only-not-a-secret'); // BaseFunctions.php will not load without one
$_ENV['JWT_SECRET'] = 'test-only-not-a-secret';
require_once $ROOT . '/core/helpers/BaseFunctions.php';
require_once $ROOT . '/core/models/server/ServerBuilder.php';
require_once $ROOT . '/core/models/server/ServerPlatformCatalog.php';
require_once $ROOT . '/core/models/commands/RemoveComponentCommand.php';
require_once $ROOT . '/core/models/commands/ReplaceComponentCommand.php';
require_once $ROOT . '/core/models/pipelines/RequestActionExecutor.php';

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
        if (strpos($sql, 'INFORMATION_SCHEMA.TABLES') !== false) {
            $sql = 'SELECT name AS TABLE_NAME FROM sqlite_master';
        }
        return parent::query($sql);
    }
}
$pdo = new TestPDO('sqlite::memory:', null, null,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE serverplatforminventory (ID INTEGER PRIMARY KEY, UUID TEXT, AssetTag TEXT, SerialNumber TEXT, Status INT,
    ServerUUID TEXT, Location TEXT, location_uuid TEXT, StoreLocation TEXT)');
$pdo->exec('CREATE TABLE server_configurations (config_uuid TEXT, configuration_status INT, is_virtual INT, location_uuid TEXT)');

$catalog = new ServerPlatformCatalog($pdo);
/** [ID, serial, site, status?] rows, then what claimUnit() says: the ID, 'choose', or the refusal. */
function claim(array $boxes, $serial, $site, $inventoryId = null) {
    global $pdo, $catalog;
    $pdo->exec('DELETE FROM serverplatforminventory');
    foreach ($boxes as $b) {
        $pdo->prepare("INSERT INTO serverplatforminventory VALUES (?, 'v', ?, ?, ?, NULL, ?, ?, NULL)")
            ->execute([$b[0], "TAG-$b[0]", $b[1], $b[3] ?? 1, strtoupper((string)$b[2]), $b[2]]);
    }
    $r = $catalog->claimUnit(['serial_number' => $serial, 'location_uuid' => $site], 'v', $inventoryId);
    return isset($r['unit']) ? (int)$r['unit']['ID'] : (($r['data']['error_type'] ?? '') === 'choose_unit' ? 'choose' : $r['error']);
}

echo "-- which box --\n";
check('the only box at the site is taken', claim([[1, null, 'a']], 'S1', 'a') === 1);
check('of two sites, the box at the server is taken', claim([[1, null, 'a'], [2, null, 'b']], 'S1', 'b') === 2);
check('a box only at another site is refused, naming it', strpos((string)claim([[1, null, 'a']], 'S1', 'b'), 'TAG-1 is at A') !== false);
check('a box named by ID at another site is refused too', is_string(claim([[1, null, 'a'], [2, null, 'b']], 'S1', 'b', 1)));
check("the box with the server's serial is preferred", claim([[1, null, 'a'], [2, 's1', 'a']], 'S1', 'a') === 2);
check('several that fit are asked about', claim([[1, null, 'a'], [2, null, 'a']], 'S1', 'a') === 'choose');
check('and the answer is used', claim([[1, null, 'a'], [2, null, 'a']], 'S1', 'a', 2) === 2);
check('a box with a different serial is not taken', strpos((string)claim([[1, 'OTHER', 'a']], 'S1', 'a'), 'SN OTHER') !== false);
check('and is passed over for one without', claim([[1, 'OTHER', 'a'], [2, null, 'a']], 'S1', 'a') === 2);
check('a serial that another box holds is refused', strpos((string)claim([[1, null, 'a'], [2, 'S1', 'a', 2]], 'S1', 'a'), 'TAG-2') !== false);
check('a chosen box that has gone is refused', strpos((string)claim([[1, null, 'a', 2], [2, null, 'a']], 'S1', 'a', 1), 'not available') !== false);
check('no box at all is refused', strpos((string)claim([], 'S1', 'a'), 'No available unit') !== false);
check('a server without a site is refused', strpos((string)claim([[1, null, 'a']], 'S1', ''), 'no site') !== false);

echo "-- built-in ports are not stock --\n";
$pdo->exec('CREATE TABLE nicinventory (ID INTEGER PRIMARY KEY, UUID TEXT, AssetTag TEXT, SerialNumber TEXT, Status INT, ServerUUID TEXT,
    Location TEXT, location_uuid TEXT, RackPosition TEXT, Notes TEXT, SourceType TEXT)');
$pdo->exec("INSERT INTO nicinventory (ID, UUID, Status, SourceType) VALUES (1, 'card', 1, 'component'), (2, 'card', 2, NULL),
    (3, 'onboard-a-1', 1, 'onboard'), (4, 'onboard-a-2', 2, 'onboard')");
$counts = getDashboardData($pdo, [])['component_counts']['nic'];
check('the dashboard counts only cards', $counts['total'] === 2 && $counts['available'] === 1 && $counts['in_use'] === 1, json_encode($counts));
check('the list and its total agree', array_map('intval', array_column(getComponentsByType($pdo, 'nic'), 'ID')) === [2, 1] && getComponentCountByType($pdo, 'nic') === 2);
check('other types are untouched', count(getComponentsByType($pdo, 'serverplatform')) === 1);

echo "-- parts that cannot be taken out alone --\n";
function row($id, $type, $table, $spec) {
    return ['id' => $id, 'component_type' => $type, 'spec_uuid' => $spec, 'inventory_table' => $table, 'inventory_id' => $id,
            'serial_number' => null, 'parent_id' => null, 'slot_ref' => null, 'source' => 'rows', 'status_v2' => null];
}
function refusal($command, array $rows, $method = 'buildTarget') {
    $m = new ReflectionMethod($command, $method);
    $m->setAccessible(true);
    try {
        $method === 'buildTarget' ? $m->invoke($command, new TargetState($rows), []) : $m->invoke($command, new TargetState($rows));
    } catch (CommandFailed $e) { return $e->errorType; }
    return null;
}
check('a board that came with the platform says so', refusal(new RemoveComponentCommand($pdo, 's', 'motherboard', 'b'),
    [row(1, 'motherboard', 'serverplatforminventory', 'b')]) === 'platform_owned');
check('a board with ports cannot be swapped in one step', refusal(new ReplaceComponentCommand($pdo, 's', 'motherboard', 'b', null, 'c'),
    [row(1, 'motherboard', 'motherboardinventory', 'b'), row(2, 'nic', 'nicinventory', 'onboard-b-1')], 'buildReplacedTarget') === 'board_has_ports');
$check = (new RequestActionExecutor($pdo))->preflight('server.component.remove',
    ['config_uuid' => 'aaaaaaaa-0000-4000-8000-000000000001', 'component_type' => 'nic', 'component_uuid' => 'onboard-b-1']);
check('a Request to remove a port says why not', !$check['valid'] && strpos($check['errors'][0], 'built into the system board') !== false);

echo "\n" . ($fails === 0 ? "ALL PASS\n" : "$fails FAILURE(S)\n");
exit($fails === 0 ? 0 : 1);
