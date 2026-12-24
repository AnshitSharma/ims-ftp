<?php
/**
 * unit_release_test.php — a remove or replace touches the unit that was named and no other, and
 * the build details say which unit each drive is. Real commands, ConfigReadRouter and
 * ServerBuilder on an in-memory SQLite database.
 *
 * Covers audit findings IMS-SRV-002, IMS-INV-004, IMS-SRV-007 and the backend half of IMS-SRV-003. Exit 0 = all pass.
 */

error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '1');

$ROOT = dirname(__DIR__, 2);
// A catalogue of one two-port card, for the SFP ports.
$CATALOGUE = sys_get_temp_dir() . '/ims-unit-release-' . getmypid();
mkdir("$CATALOGUE/nic", 0700, true);
file_put_contents("$CATALOGUE/nic/nic-level-3.json", json_encode([['brand' => 'T', 'series' => [['name' => 'S', 'models' => [
    ['uuid' => 'aaaaaaaa-1111-4222-8333-444444444444', 'model' => 'Two', 'ports' => 2, 'port_type' => 'SFP+']]]]]]));
register_shutdown_function(function () use ($CATALOGUE) {
    unlink("$CATALOGUE/nic/nic-level-3.json");
    rmdir("$CATALOGUE/nic");
    rmdir($CATALOGUE);
});
putenv("IMS_DATA_PATH=$CATALOGUE");
$_ENV['IMS_DATA_PATH'] = $CATALOGUE;
putenv('JWT_SECRET=test-only-not-a-secret'); // BaseFunctions.php will not load without one
$_ENV['JWT_SECRET'] = 'test-only-not-a-secret';
require_once $ROOT . '/core/models/server/ServerBuilder.php';
require_once $ROOT . '/core/models/commands/AddComponentCommand.php';
require_once $ROOT . '/core/models/commands/RemoveComponentCommand.php';
require_once $ROOT . '/core/models/commands/ReplaceComponentCommand.php';

// The parsed-catalogue cache is a file in logs/; this catalogue must not land in it.
$cache = new ReflectionProperty('ComponentDataService', 'specCache');
$cache->setAccessible(true);
$cache->setValue(ComponentDataService::getInstance(), null);

$fails = 0;
function check($label, $cond) {
    global $fails;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . "\n";
    if (!$cond) { $fails++; }
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->sqliteCreateFunction('NOW', function () { return '2026-12-24 00:00:00'; }, 0);
$pdo->sqliteCreateFunction('CURDATE', function () { return '2026-12-24'; }, 0);
foreach (['hbacardinventory', 'storageinventory'] as $table) {
    $pdo->exec("CREATE TABLE $table (ID INTEGER PRIMARY KEY, UUID TEXT, AssetTag TEXT, SerialNumber TEXT, Status INT, status_v2 TEXT,
        ServerUUID TEXT, Location TEXT, RackPosition TEXT, InstallationDate TEXT, UpdatedAt TEXT, Notes TEXT)");
}
$pdo->exec("INSERT INTO hbacardinventory (ID, UUID, SerialNumber, Status, ServerUUID) VALUES
    (47, 'other-hba', 'OTHER', 2, 'other-server'), (48, 'my-hba', 'MINE', 2, 'my-server'), (49, 'my-hba', 'THEIRS', 2, 'other-server')");
$status = function ($id) use ($pdo) { return (int)$pdo->query("SELECT Status FROM hbacardinventory WHERE ID = $id")->fetchColumn(); };

function row($id, $table, $inventoryId, $spec, $serial = null) {
    return ['id' => $id, 'component_type' => 'hbacard', 'spec_uuid' => $spec, 'inventory_table' => $table,
            'inventory_id' => $inventoryId, 'serial_number' => $serial, 'parent_id' => null, 'slot_ref' => null,
            'source' => 'rows', 'status_v2' => null];
}
/** What buildTarget() picks to take out: the row, or the refusal. */
function picked($command, array $rows, $property) {
    $build = new ReflectionMethod($command, 'buildTarget');
    $build->setAccessible(true);
    try {
        $build->invoke($command, new TargetState($rows), ['is_virtual' => 1]);
    } catch (CommandFailed $e) {
        // A virtual build checks the incoming model last, after the outgoing unit is chosen.
        if ($e->getMessage() !== 'Component new-hba is not a known hbacard specification') { return $e; }
    }
    $chosen = new ReflectionProperty($command, $property);
    $chosen->setAccessible(true);
    return $chosen->getValue($command);
}
function replace($pdo, $inventoryId) {
    return new ReplaceComponentCommand($pdo, 'my-server', 'hbacard', 'my-hba', null, 'new-hba', [], 1, null, $inventoryId, true);
}

echo "-- replace --\n";
$embedded = row(1, 'serverplatforminventory', 47, 'my-hba');
$stocked = row(2, 'hbacardinventory', 48, 'my-hba', 'MINE');
foreach ([47, null] as $id) {
    $r = picked(replace($pdo, $id), [$embedded], 'oldRow');
    check('a controller built into the platform is refused, ' . ($id ? 'named by ID' : 'not named'),
        $r instanceof CommandFailed && $r->errorType === 'platform_owned' && $r->httpStatus === 409);
}
$r = picked(replace($pdo, null), [$embedded, $stocked], 'oldRow');
check('beside a stocked card of the same model, the stocked one is chosen', is_array($r) && $r['id'] === 2);
$r = picked(replace($pdo, 48), [$embedded, $stocked], 'oldRow');
check('a stocked card named by ID is chosen', is_array($r) && $r['id'] === 2);

echo "-- release --\n";
$builder = new ServerBuilder($pdo);
$release = function ($id) use ($builder) {
    return $builder->updateComponentStatusAndServerUuid('hbacard', 'my-hba', 1, null, 'test', null, null, null, $id, 'my-server');
};
check('an ID that belongs to another model frees nothing', $release(47) === false && $status(47) === 2);
check('a unit another server holds is not freed', $release(49) === false && $status(49) === 2);
check("the server's own unit is freed", $release(48) !== false && $status(48) === 1);

echo "-- remove --\n";
$twins = [row(3, 'hbacardinventory', 60, 'my-hba'), row(4, 'hbacardinventory', 61, 'my-hba')];
$r = picked(new RemoveComponentCommand($pdo, 'my-server', 'hbacard', 'my-hba', null, false, 1, null, 61), $twins, 'targetRow');
check('of two cards without serials, the one named by ID is taken', is_array($r) && $r['id'] === 4);

$pdo->exec("INSERT INTO hbacardinventory (ID, UUID, SerialNumber, Status, ServerUUID) VALUES (61, 'my-hba', 'LATE', 2, 'my-server')");
$r = picked(new RemoveComponentCommand($pdo, 'my-server', 'hbacard', 'my-hba', 'LATE', false, 1), $twins, 'targetRow');
check('a serial entered after the install still finds its unit', is_array($r) && $r['id'] === 4);
$r = picked(new ReplaceComponentCommand($pdo, 'my-server', 'hbacard', 'my-hba', 'LATE', 'new-hba', [], 1), $twins, 'oldRow');
check('in a replace too', is_array($r) && $r['id'] === 4);
$r = picked(new RemoveComponentCommand($pdo, 'my-server', 'hbacard', 'my-hba', 'WRONG', false, 1, null, 61), $twins, 'targetRow');
check('the ID decides when the serial does not match', is_array($r) && $r['id'] === 4);
$r = picked(new RemoveComponentCommand($pdo, 'my-server', 'hbacard', 'my-hba', 'WRONG', false, 1), $twins, 'targetRow');
check('a serial nobody has is refused', $r instanceof CommandFailed && $r->errorType === 'component_not_found');

echo "-- build details --\n";
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT)');
$pdo->exec('CREATE TABLE server_configurations (config_uuid TEXT, server_name TEXT, created_by INT, chassis_uuid TEXT, motherboard_uuid TEXT,
    power_consumption REAL, validation_results TEXT, configuration_status INT, created_at TEXT, updated_at TEXT, is_virtual INT)');
$pdo->exec("INSERT INTO server_configurations (config_uuid, server_name, created_by, configuration_status) VALUES ('my-server', 'S', 1, 0)");
$pdo->exec('CREATE TABLE config_components (id INTEGER PRIMARY KEY, config_uuid TEXT, component_type TEXT, inventory_table TEXT, inventory_id INT,
    spec_uuid TEXT, serial_number TEXT, parent_id INT, slot_ref TEXT, added_at TEXT, removed_at TEXT)');
$pdo->exec('CREATE TABLE serverplatforminventory (id INTEGER PRIMARY KEY, status_v2 TEXT)');
$pdo->exec("INSERT INTO config_components (id, config_uuid, component_type, inventory_table, inventory_id, spec_uuid, serial_number) VALUES
    (70, 'my-server', 'storage', 'storageinventory', 5, 'drive', 'A'), (71, 'my-server', 'storage', 'storageinventory', 6, 'drive', 'B'),
    (72, 'my-server', 'hbacard', 'serverplatforminventory', 47, 'my-hba', NULL)");
$details = $builder->getConfigurationDetails('my-server');
$drives = $details['components']['storage'] ?? [];
check('each drive carries its own row and stock ID',
    array_column($drives, 'config_component_id') === [70, 71] && array_column($drives, 'inventory_id') === [5, 6]);
$connections = $builder->getStorageConnectivity('my-server', $details['components'] ?? [])['connections'];
check('and so does each bay', array_column($connections, 'config_component_id') === [70, 71]
    && array_column($connections, 'serial_number') === ['A', 'B']);
$card = $details['components']['hbacard'][0] ?? [];
check('a built-in controller is given no stock ID', ($card['config_component_id'] ?? null) === 72
    && array_key_exists('inventory_id', $card) && $card['inventory_id'] === null);

$pdo->exec("INSERT INTO storageinventory (ID, UUID, AssetTag, SerialNumber, Status, ServerUUID) VALUES
    (5, 'drive', 'TAG-5', NULL, 2, 'my-server'), (6, 'drive', 'TAG-6', 'LATER', 2, 'my-server')");
$pdo->exec("UPDATE config_components SET serial_number = NULL WHERE component_type = 'storage'");
$drives = $builder->getConfigurationDetails('my-server')['components']['storage'];
check('each drive shows its own serial and asset tag, never its twin\'s',
    array_column($drives, 'serial_number') === [null, 'LATER'] && array_column($drives, 'asset_tag') === ['TAG-5', 'TAG-6']);

echo "-- two identical network cards --\n";
$card = 'aaaaaaaa-1111-4222-8333-444444444444';
$pdo->exec('CREATE TABLE nicinventory (ID INTEGER PRIMARY KEY, UUID TEXT, SourceType TEXT, ParentComponentUUID TEXT, OnboardNICIndex INT)');
$pdo->exec("INSERT INTO config_components (id, config_uuid, component_type, inventory_table, inventory_id, spec_uuid, parent_id, slot_ref) VALUES
    (80, 'my-server', 'nic', 'nicinventory', 1, '$card', NULL, 'a'), (81, 'my-server', 'nic', 'nicinventory', 2, '$card', NULL, 'b')");
$ports = [];
foreach ([80, 80, 81, 81] as $i => $parent) {
    $port = $builder->autoAssignSFPPort($card, 'my-server', $parent);
    $ports[] = "$parent:$port";
    $pdo->exec("INSERT INTO config_components (id, config_uuid, component_type, inventory_table, inventory_id, spec_uuid, parent_id, slot_ref)
        VALUES (" . (90 + $i) . ", 'my-server', 'sfp', 'sfpinventory', $i, 'optic', $parent, 'port_$port')");
}
check('four modules fit, two per card', $ports === ['80:1', '80:2', '81:1', '81:2']);
check('and a fifth does not', $builder->autoAssignSFPPort($card, 'my-server', 80) === null);
$parent = function (array $options) use ($pdo, $card) {
    $command = new AddComponentCommand($pdo, 'my-server', 'sfp', 'optic', $options);
    $find = new ReflectionMethod($command, 'resolveParentId');
    $find->setAccessible(true);
    $nic = function ($id) use ($card) { return ['component_type' => 'nic'] + row($id, 'nicinventory', $id, $card); };
    return $find->invoke($command, new TargetState([$nic(80), $nic(81)]));
};
check('the named card takes the module', $parent(['parent_nic_uuid' => $card, 'parent_nic_id' => 81]) === 81);
check('without a name the first one does', $parent(['parent_nic_uuid' => $card]) === 80);

echo "\n" . ($fails === 0 ? "ALL PASS\n" : "$fails FAILURE(S)\n");
exit($fails === 0 ? 0 : 1);
