<?php
/**
 * hardware_limits_test.php - what the rules say about parts the catalogue knows only
 * partly: Fibre Channel cards, NVMe connections, lanes, power and slot-to-CPU wiring.
 * Real ims-data, no database. Exit 0 = all pass.
 */
error_reporting(E_ALL);
ini_set('display_errors', '1');

$ROOT = dirname(__DIR__, 3);
require_once $ROOT . '/core/models/config/ResourceCatalog.php';
require_once $ROOT . '/core/models/validation/TargetState.php';
foreach (['NetSfpPortRule', 'StorageInterfacePathRule', 'PcieLaneBudgetRule', 'SystemPsuCapacityRule', 'PcieSlotPlacementRule'] as $rule) {
    require_once "$ROOT/core/models/validation/rules/$rule.php";
}

$fails = 0;
function check($label, $cond) {
    global $fails;
    echo ($cond ? '  PASS' : '  FAIL') . "  $label\n";
    if (!$cond) { $fails++; }
}
function part($id, $type, $uuid, $parent = null, $slot = null) {
    return ['id' => $id, 'component_type' => $type, 'spec_uuid' => $uuid, 'inventory_table' => null, 'inventory_id' => null,
        'serial_number' => null, 'parent_id' => $parent, 'slot_ref' => $slot, 'source' => 'rows'];
}
function parts($count, $from, $type, $uuid) {
    $rows = [];
    for ($i = 0; $i < $count; $i++) { $rows[] = part($from + $i, $type, $uuid); }
    return $rows;
}
function warns($result) { return !$result->passed() && $result->severity() === Severity::WARNING; }
function refuses($result) { return !$result->passed() && $result->severity() === Severity::ERROR; }

const QLE2692 = '9a219157-5237-4f04-ac4c-317fdfa50bbf';
const SAS_OUTSIDE = 'fe9f525f-8676-43e6-9e9d-fe7c3c7022be';   // LSI 9400-8e
const FC_16G = 'cac77c50-d2a0-4dd2-9bdf-67343061cfb2';
const ETH_10G = '32bc2712-98a6-421f-85f5-4efb68e4ee00';
const NIC_SFPP = 'da6c533b-7475-4364-989c-f6c7dd442efa';
const DL380_BOARD = 'd8e9f0a1-b2c3-4d4e-bf6a-7b8c9d0e1f2a';   // 4 U.2 ports, 2 sockets
const DL380_CASE_OPTIONAL = '91f1ecd2-8925-4020-b236-e751826fad43';
const R740XD_REAR_NVME = 'a89ed71e-2566-49fc-9665-0bdf2d23f518'; // 4 rear bays take NVMe
const SR650_CASE = 'db4f34f7-c047-4b55-97a4-8033997563b8';     // nvme_bays 8
const U2_NO_WIDTH = 'd55d78c2-cdb6-47da-bd96-0e7e8cbdb201';    // no lanes, no power figure
const U2_X4 = 'f8c1d24e-30ab-4a76-9f5c-6b0e2d7a91c3';
const SAS_DRIVE = '3a7e5b91-c48d-4f02-b6d7-1e9a04c8f5b2';
const TWO_SOCKET = '5a7c9e2b-4d6f-8a1c-3e5b-7f9d2a4c6e8b';    // slots do not name their CPU
const CPU = '545e143b-57b3-419e-86e5-1df6f7aa8fd3';

echo "-- Fibre Channel cards hold Fibre Channel modules --\n";
$sfp = new NetSfpPortRule();
$fc = function ($module, $port, $card = QLE2692, $type = 'hbacard') use ($sfp) {
    return $sfp->evaluate(new TargetState([part(1, $type, $card), part(2, 'sfp', $module, 1, $port)]));
};
check('16G FC module in a QLE2692 port is accepted', $fc(FC_16G, 'port_1')->passed());
check('the same module in an Ethernet card is refused', refuses($fc(FC_16G, 'port_1', NIC_SFPP, 'nic')));
check('an Ethernet module in the QLE2692 is refused', refuses($fc(ETH_10G, 'port_1')));
check('port 3 of a two-port card is refused', refuses($fc(FC_16G, 'port_3')));
check('a SAS card with outside ports holds no module', refuses($fc(FC_16G, 'port_1', SAS_OUTSIDE)));

echo "-- drives against the connections there are --\n";
$path = new StorageInterfacePathRule();
$drives = function ($case, $count, $board = DL380_BOARD, $extra = []) use ($path) {
    return $path->evaluate(new TargetState(array_merge([part(1, 'motherboard', $board), part(2, 'chassis', $case)], $extra, parts($count, 10, 'storage', U2_X4))));
};
check('4 U.2 drives on 4 board ports: fine', $drives(DL380_CASE_OPTIONAL, 4)->passed());
$eight = $drives(DL380_CASE_OPTIONAL, 8);
check('8 U.2 drives on 4 ports: warned, not refused', warns($eight));
check('and the optional NVMe backplane is named', strpos($eight->message(), 'optional NVMe backplane') !== false);
$case = function ($uuid, $count) use ($path) {
    return $path->evaluate(new TargetState(array_merge([part(2, 'chassis', $uuid)], parts($count, 10, 'storage', U2_X4))));
};
check('4 drives in the 4 rear NVMe bays: fine', $case(R740XD_REAR_NVME, 4)->passed());
check('12 drives where only the 4 rear bays take NVMe: warned', warns($case(R740XD_REAR_NVME, 12)));
check('8 drives in 8 NVMe bays: fine', $case(SR650_CASE, 8)->passed());
check('9 drives in 8 NVMe bays: warned', warns($case(SR650_CASE, 9)));
$sas = $path->evaluate(new TargetState([part(1, 'hbacard', SAS_OUTSIDE), part(2, 'storage', SAS_DRIVE)]));
check('a SAS card with outside ports only does not carry an inside drive: warned', warns($sas));
check('no SAS card at all is still refused', refuses($path->evaluate(new TargetState([part(2, 'storage', SAS_DRIVE)]))));

echo "-- lanes of drives with no stated width --\n";
$lanes = new PcieLaneBudgetRule();
$few = $lanes->evaluate(new TargetState(array_merge([part(1, 'cpu', CPU)], parts(2, 10, 'storage', U2_NO_WIDTH))));
check('2 such drives fit, and the message says they are not counted', $few->passed() && strpos($few->message(), 'not counting 2') !== false);
$many = $lanes->evaluate(new TargetState(array_merge([part(1, 'cpu', CPU)], parts(24, 10, 'storage', U2_NO_WIDTH))));
check('24 such drives at x4 pass one CPU\'s lanes: warned, not refused', warns($many));

echo "-- power --\n";
$power = new SystemPsuCapacityRule();
$known = $power->evaluate(new TargetState(array_merge([part(1, 'chassis', DL380_CASE_OPTIONAL), part(2, 'cpu', CPU)], parts(3, 10, 'storage', U2_NO_WIDTH))));
check('parts without a figure are counted in the message', $known->passed() && strpos($known->message(), '3 part(s) have no power figure') !== false);
$none = $power->evaluate(new TargetState(array_merge([part(1, 'chassis', DL380_CASE_OPTIONAL)], parts(3, 10, 'storage', U2_NO_WIDTH))));
check('nothing but parts without figures: warned, not OK', warns($none));
$usable = $known->details()['usable_watts'];
$full = $power->evaluate(new TargetState(array_merge([part(1, 'chassis', DL380_CASE_OPTIONAL), part(2, 'cpu', CPU)], parts((int)ceil($usable / 8), 10, 'storage', U2_NO_WIDTH))));
check('their usual draw would cross the limit: warned, not refused', warns($full));
$draw = SystemPsuCapacityRule::draw(new TargetState([part(2, 'cpu', CPU), part(3, 'storage', U2_NO_WIDTH)]));
check('the summary figure works without a chassis', $draw['total_watts'] > 0 && $draw['parts_without_figure'] === 1);

echo "-- slots with no CPU wiring in the catalogue --\n";
$slots = new PcieSlotPlacementRule();
$rows = (new TargetState([part(1, 'motherboard', TWO_SOCKET)]))->byResource('pcie_slot');
$wide = array_values(array_filter($rows, function ($row) { return substr($row['slot_ref'], -4) === '_x16'; }));
check('the board has an x16 slot with no wiring recorded', isset($wide[0]) && !isset($wide[0]['cpu_socket']));
$card = part(5, 'nic', NIC_SFPP, null, $wide[0]['slot_ref'] ?? null);
$board = part(1, 'motherboard', TWO_SOCKET);
$one = $slots->evaluate(new TargetState([$board, part(2, 'cpu', CPU), $card]));
check('one CPU of two: warned that the wiring is not known', warns($one) && strpos($one->message(), 'Not known which CPU') === 0);
check('both CPUs: nothing to say', $slots->evaluate(new TargetState([$board, part(2, 'cpu', CPU), part(3, 'cpu', CPU), $card]))->passed());
$other = $slots->evaluate(new TargetState([$board, part(2, 'cpu', CPU), $card, part(9, 'storage', SAS_DRIVE)], null, 9));
check('not repeated while adding another part', $other->passed());

echo $fails === 0 ? "\nALL PASS\n" : "\n$fails FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
