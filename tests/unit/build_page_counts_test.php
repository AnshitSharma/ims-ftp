<?php
/**
 * build_page_counts_test.php — the slots, M.2 sockets and drive bays the build page shows are the
 * ones the engine counts. Real catalogue, ServerBuilder on an in-memory SQLite database.
 * Also: the board's special connectors (rNDC, PERC Mini...) are reported, and a free one keeps its
 * card type on offer when no PCIe slot is. Covers IMS-DUP-001 and IMS-DUP-004. Exit 0 = all pass.
 */

error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '1');
putenv('JWT_SECRET=test-only-not-a-secret'); // BaseFunctions.php will not load without one
$_ENV['JWT_SECRET'] = 'test-only-not-a-secret';

$ROOT = dirname(__DIR__, 2);
require_once $ROOT . '/core/models/server/ServerBuilder.php';
require_once $ROOT . '/core/models/server/BuildAffordances.php';

$fails = 0;
function check($label, $cond) {
    global $fails;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . "\n";
    if (!$cond) { $fails++; }
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE config_components (id INTEGER PRIMARY KEY, config_uuid TEXT, component_type TEXT, inventory_table TEXT, inventory_id INT,
    spec_uuid TEXT, serial_number TEXT, parent_id INT, slot_ref TEXT, added_at TEXT, removed_at TEXT)');

/** The full catalogue id that starts with $prefix. */
function model($type, $prefix) {
    $ids = array_merge(ComponentDataService::getInstance()->allSpecUuids($type), array_keys(PlatformSpecIndex::load()[$type] ?? []));
    foreach ($ids as $id) {
        if (strpos($id, $prefix) === 0) { return $id; }
    }
    throw new RuntimeException("$type $prefix is no longer in the catalogue");
}
/** The first drive with this form factor and interface. */
function drive($formFactor, $interface) {
    foreach (ComponentDataService::getInstance()->allSpecUuids('storage') as $id) {
        $spec = ComponentDataService::getInstance()->findComponentByUuid('storage', $id);
        if ($spec['form_factor'] === $formFactor && stripos($spec['interface'], $interface) !== false) { return $id; }
    }
    throw new RuntimeException("no $formFactor $interface drive in the catalogue");
}
/** @return array [slots block, drive bays, connection type of each drive, connection of each drive] */
function page(array $rows) {
    global $pdo;
    static $n = 0;
    $config = 'build-' . (++$n);
    $insert = $pdo->prepare('INSERT INTO config_components (config_uuid, component_type, spec_uuid, slot_ref) VALUES (?, ?, ?, ?)');
    $drives = [];
    foreach ($rows as $row) {
        $insert->execute([$config, $row[0], $row[1], $row[2] ?? null]);
        if ($row[0] === 'storage') { $drives[] = (int)$pdo->lastInsertId(); }
    }
    $builder = new ServerBuilder($pdo);
    $read = new ReflectionMethod($builder, 'storageConnections');
    $read->setAccessible(true);
    $connections = $read->invoke($builder, $config);
    $storage = array_map(function ($id) use ($connections) {
        return ['uuid' => 'x', 'config_component_id' => $id, 'connection' => $connections[$id] ?? null];
    }, $drives);
    $storage = $builder->getStorageConnectivity($config, ['storage' => $storage]);
    return [$builder->getSlotTracking($config), $storage['drive_bays'],
        array_column($storage['connections'], 'connection_type'), array_map(function ($id) use ($connections) { return $connections[$id]; }, $drives)];
}

$board = ['motherboard', model('motherboard', '60d66b7b')];     // B550M: 2 M.2, no slot can split
$noM2Board = ['motherboard', model('motherboard', 'c7d8e9f0')]; // MD90: no M.2
$mixedCase = ['chassis', model('chassis', 'a15032c0')];         // 8 x 2.5 and 4 x 3.5, SATA and SAS
$sataCase = ['chassis', model('chassis', 'df5c3bf7')];          // 4 x 3.5, SATA only
$hba = ['hbacard', model('hbacard', 'd42a1e8f'), 'pcie_1_x16']; // 9400-8i: 8 ports
$fcCard = ['hbacard', null, 'pcie_2_x1'];                       // no inside ports
foreach (ComponentDataService::getInstance()->allSpecUuids('hbacard') as $id) {
    if (ComponentDataService::getInstance()->findComponentByUuid('hbacard', $id)['protocol'] === 'Fibre Channel') { $fcCard[1] = $id; }
}
$smallCase = $sasCase = $u2Board = null;
$specs = new DataExtractionUtilities();
foreach (array_merge(ComponentDataService::getInstance()->allSpecUuids('chassis'), array_keys(PlatformSpecIndex::load()['chassis'])) as $id) {
    $spec = $specs->getChassisSpecifications($id);
    $sizes = json_encode($spec['drive_bays'] ?? '');
    if (strpos($sizes, '2.5') === false || strpos($sizes, '3.5') !== false) { continue; }
    $smallCase = $smallCase ?? ['chassis', $id];
    if (empty($spec['backplane']['supports_nvme'])) { $sasCase = $sasCase ?? ['chassis', $id]; }
}
foreach (array_merge(ComponentDataService::getInstance()->allSpecUuids('motherboard'), array_keys(PlatformSpecIndex::load()['motherboard'])) as $id) {
    if ((int)($specs->getMotherboardByUUID($id)['storage']['nvme']['u2_slots']['count'] ?? 0) > 0) { $u2Board = ['motherboard', $id]; break; }
}
$big = ['storage', drive('3.5-inch', 'SATA')];
$m2 = ['storage', drive('M.2 2280', 'NVMe')];
$sata = ['storage', drive('2.5-inch', 'SATA')];
$sas = ['storage', drive('2.5-inch', 'SAS 12')];
$u2 = ['storage', drive('2.5-inch U.2', 'NVMe')];
$m2Counts = function ($slots) {
    return [$slots['m2']['motherboard_slots']['used'], $slots['m2']['expansion_card_slots']['used'], $slots['m2']['used_count'], $slots['m2']['available_count']];
};

echo "-- M.2 --\n";
[$slots, , $types] = page([$board, $m2, $m2]);
check('two drives fill a board of two, both connected', $m2Counts($slots) === [2, 0, 2, 0] && $types === ['motherboard_m2', 'motherboard_m2']);
[$slots, , $types] = page([$board, ['pciecard', model('pciecard', '347b307d'), 'pcie_2_x1'], $m2, $m2, $m2]);
check('the third goes to the adapter, and no drive is counted twice', $m2Counts($slots) === [2, 1, 3, 0] && $types[2] === 'pcie_adapter');
[$slots, , $types] = page([$noM2Board, ['pciecard', model('pciecard', 'db350eef'), 'pcie_1_x16'], $m2, $m2, $m2]);
check('a drive with no socket left is counted and not connected', $m2Counts($slots) === [1, 2, 3, 0] && $types[2] === 'not_connected');
[$slots] = page([$board, ['pciecard', model('pciecard', '327851ef'), 'pcie_1_x16']]);
check('a passive adapter in a slot that cannot split offers one socket', $slots['m2']['expansion_card_slots']['total'] === 1);

echo "-- bays --\n";
[, $bays, $types] = page([$board, $mixedCase, $m2, $sata]);
check('an M.2 drive takes no bay, the drive beside it does', $bays['used'] === 1 && $types === ['motherboard_m2', 'chassis_bay']);
[, $bays, $types] = page([$board, $smallCase, $big]);
check('a 3.5" drive in a chassis with 2.5" bays only is not connected, SATA ports or not', $bays['used'] === 0 && $types === ['not_connected']);
[, , $types, $paths] = page([$u2Board, $sasCase, $u2]);
check('a U.2 drive on the board\'s own U.2 port needs no controller', $types === ['chassis_bay']
    && $paths[0]['compatibility_type'] === 'backward_compatible' && $paths[0]['controller_uuid'] === $u2Board[1]);
[, , $types] = page([$fcCard, $sata]);
check('a Fibre Channel card is not a drive controller', $types === ['not_connected']);
[, , $types, $paths] = page([$board, $sataCase, $fcCard, $hba, $sas]);
check('a SAS drive the backplane cannot carry names the SAS card', $types === ['chassis_bay'] && $paths[0]['controller_uuid'] === $hba[1]);
[, $bays, $types] = page(array_merge([$board, $mixedCase, $hba], array_fill(0, 9, $sas)));
check('nine SAS drives on an 8-port card stay in their bays', $bays['used'] === 9 && array_unique($types) === ['chassis_bay']);
[, , $types] = page([$board, $mixedCase, ['pciecard', model('pciecard', '626131c9'), 'pcie_1_x16'], $u2]);
check('a U.2 drive on a U.2 card is connected', $types === ['chassis_bay']);
[, $bays, $types] = page([$board, $sataCase, $sas]);
check('a SAS drive with no path is not', $bays['used'] === 0 && $types === ['not_connected']);
[, $bays] = page(array_merge([$board, $sataCase], array_fill(0, 5, $sata)));
check('five drives in four bays read 5 of 4', $bays === ['total' => 4, 'used' => 5, 'available' => 0]);

echo "-- slots --\n";
$wired = null;
foreach (PlatformSpecIndex::load()['motherboard'] as $id => $spec) {
    if (isset($spec['expansion_slots']['pcie_slots'][0]['cpu_socket'])) { $wired = ['motherboard', $id]; break; }
}
[$slots] = page([$wired]);
$plan = SlotPlanner::plan(new TargetState([['id' => 1, 'component_type' => 'motherboard', 'spec_uuid' => $wired[1], 'parent_id' => null, 'slot_ref' => null]]), 'pcie_slot', 'x8');
check('before a CPU is in, the CPU 1 slots are offered, as the planner fills them', $plan['ok']
    && in_array($plan['slot_ref'], array_merge(...array_values($slots['pcie']['available_slots'])), true));
$riser = ['risercard', ComponentDataService::getInstance()->allSpecUuids('risercard')[0]];
[$slots] = page([['motherboard', model('motherboard', 'e3f4a5b6')], $riser + [2 => 'riser_1_x16'], $riser + [2 => 'riser_9_x16']]);
check('a riser in a bay the board lacks takes no bay', $slots['riser']['used_count'] === 1 && $slots['riser']['available_count'] === 1);

echo "-- special connectors --\n";
$r630 = null;
foreach (array_merge(ComponentDataService::getInstance()->allSpecUuids('motherboard'), array_keys(PlatformSpecIndex::load()['motherboard'])) as $id) {
    if (isset($specs->getMotherboardByUUID($id)['dedicated_slots']['rndc'])) { $r630 = ['motherboard', $id]; break; }
}
$rndc = ['nic', model('nic', '3b81e5ca')];
$perc = ['hbacard', model('hbacard', 'a28949ae')];
$offer = function ($type, array $slots, array $components = ['motherboard' => [[]]]) use ($pdo) {
    $slots['pcie'] = ['success' => true, 'total_count' => 1, 'used_count' => 1, 'available_count' => 0] + $slots['pcie'];
    $options = (new BuildAffordances($pdo))->forConfiguration('x', $components, $slots, []);
    return [$options[$type]['available'], $options[$type]['can_add']];
};
[$slots] = page([$r630]);
check('a Dell board shows its rNDC and PERC Mini connectors, free', array_column($slots['dedicated'], 'unit', 'kind') === ['rndc' => null, 'mini_perc' => null]
    && array_column($slots['dedicated'], 'component_type') === ['nic', 'hbacard']);
check('with every PCIe slot taken, both card types can still be added', $offer('nic', $slots) === [true, true] && $offer('hbacard', $slots) === [true, true]);
check('an ordinary PCIe card cannot', $offer('pciecard', $slots) === [true, false]);
[$slots] = page([$r630, $rndc]);
check('the rNDC sits in its connector, not in a PCIe slot', $slots['dedicated'][0]['spec_uuid'] === $rndc[1] && $slots['dedicated'][0]['unit'] > 0 && $slots['pcie']['used_count'] === 0);
check('then no second network card, while the controller can be added', $offer('nic', $slots) === [true, false] && $offer('hbacard', $slots) === [true, true]);
[$slots] = page([$r630, $rndc, $perc]);
check('both connectors taken', count(array_filter(array_column($slots['dedicated'], 'unit'))) === 2 && $offer('hbacard', $slots) === [true, false]);
[$slots] = page([$board, $rndc]);
check('a card the board has no connector for is still shown', count($slots['dedicated']) === 1 && $slots['dedicated'][0]['spec_uuid'] === $rndc[1]);
[$slots] = page([$board]);
check('a board without special connectors shows none', $slots['dedicated'] === []);

echo "\n" . ($fails === 0 ? "ALL PASS\n" : "$fails FAILURE(S)\n");
exit($fails === 0 ? 0 : 1);
