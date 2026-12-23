<?php
/**
 * replace_component_test.php — what a swap keeps, and what it refuses.
 *
 * Covers audit findings IMS-SRV-006, IMS-HW-003, IMS-SRV-008, IMS-SRV-012 and IMS-CMD-003.
 * Judged by the real rules on real models; no database. Exit 0 = all pass.
 */

error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '1');

$ROOT = dirname(__DIR__, 2);
putenv('JWT_SECRET=test-only-not-a-secret'); // BaseFunctions.php will not load without one
$_ENV['JWT_SECRET'] = 'test-only-not-a-secret';
require_once $ROOT . '/core/helpers/BaseFunctions.php';
require_once $ROOT . '/core/models/commands/RemoveComponentCommand.php';
require_once $ROOT . '/core/models/commands/ReplaceComponentCommand.php';

$fails = 0;
function check($label, $cond, $detail = '') {
    global $fails;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " [$detail]") . "\n";
    if (!$cond) { $fails++; }
}

const BOARD = '9faa71a2-1b67-5847-9472-fd98bb267234';      // DL380 Gen10: riser slots only
const PLAIN_CASE = 'abaa2c58-c08c-46f0-abcf-2242400e907c'; // no SAS or NVMe backplane
const CPU = '6def2015-bbf6-478d-8e48-4ae32d5443c1';
const RISER = 'b83d1f60-7e2c-4a95-8f4b-3e6a0c9d2b57';      // three x16 slots
const SMALL_RISER = 'f8979637-29c4-4eff-b101-9794ec9d3615'; // one slot
const CARD = 'da6c533b-7475-4364-989c-f6c7dd442efa';       // X710-DA2, two SFP+ ports
const OPTIC = '32bc2712-98a6-421f-85f5-4efb68e4ee00';
const RAM = 'c0d1e2f3-a4b5-4c6d-9e7f-8a9b0c1d2e3f';
const SAS_DRIVE = '3a7e5b91-c48d-4f02-b6d7-1e9a04c8f5b2';

function row($id, $type, $spec, $parent = null, $slot = null) {
    return ['id' => $id, 'component_type' => $type, 'spec_uuid' => $spec, 'inventory_table' => $type . 'inventory', 'inventory_id' => $id,
            'serial_number' => null, 'parent_id' => $parent, 'slot_ref' => $slot, 'source' => 'rows', 'status_v2' => null];
}
function hidden($object, $name, $value = null) {
    $p = new ReflectionProperty($object, $name);
    $p->setAccessible(true);
    if (func_num_args() === 3) { $p->setValue($object, $value); }
    return $p->getValue($object);
}
/** Swap row $id for $new: [target state, command] or the refusal's error_type. */
function swap(array $rows, $id, $new) {
    $state = new TargetState($rows);
    $old = $state->find($id);
    $cmd = new ReplaceComponentCommand(new PDO('sqlite::memory:'), 's', $old['component_type'], $old['spec_uuid'], null, $new);
    hidden($cmd, 'oldRow', $old);
    $m = new ReflectionMethod($cmd, 'buildReplacedTarget');
    $m->setAccessible(true);
    try { return [$m->invoke($cmd, $state), $cmd]; } catch (CommandFailed $e) { return $e->errorType; }
}
function judge(TargetState $state, $trigger) { return (new ValidationEngine())->evaluate($state, $trigger); }
function part(TargetState $state, $type) { $rows = $state->byType($type); return end($rows); }
function messages($verdict) { return implode(' | ', array_map(function ($r) { return $r->ruleId() . ': ' . $r->message(); }, $verdict->failures())); }

$base = [row(1, 'chassis', PLAIN_CASE), row(2, 'motherboard', BOARD), row(3, 'cpu', CPU), row(4, 'cpu', CPU)];
$slots = (new TargetState($base))->byResource('riser_slot');
$carded = array_merge($base, [row(10, 'risercard', RISER, null, $slots[0]['slot_ref']),
    row(11, 'nic', CARD, null, 'riser_10_pcie_2_x16'), row(12, 'sfp', OPTIC, 11, 'port_1')]);

echo "-- a module stays in its card --\n";
[$after, $cmd] = swap($carded, 12, OPTIC);
check('the new module sits in the same card and port', part($after, 'sfp')['parent_id'] === 11 && part($after, 'sfp')['slot_ref'] === 'port_1');
check('and that card is what gets saved', hidden($cmd, 'newParentId') === 11);
$second = new TargetState(array_merge($after->components(), [row(13, 'sfp', OPTIC, 11, 'port_1')]));
check('so a second module on that port is refused', judge($second, Trigger::ADD)->blocking());

echo "-- swapping a riser --\n";
[$after, $cmd] = swap($carded, 10, RISER);
$newRiser = part($after, 'risercard')['id'];
$own = array_column(array_filter($after->byResource('pcie_slot'), function ($s) use ($newRiser) { return $s['owner_component_id'] === $newRiser; }), 'slot_ref');
check('its card moves to the same slot of the new one', part($after, 'nic')['slot_ref'] === $own[1], (string)part($after, 'nic')['slot_ref']);
check('the swap is allowed', !judge($after, Trigger::REPLACE)->blocking(), messages(judge($after, Trigger::REPLACE)));
check('and the card is re-seated in the saved build', array_keys(hidden($cmd, 'movedCards')) === [11]);
check('a riser without that slot is refused', swap($carded, 10, SMALL_RISER) === 'riser_slot_mismatch');

echo "-- faults that are not the swap's --\n";
$drive = array_merge($base, [row(20, 'storage', SAS_DRIVE), row(21, 'ram', RAM)]);
[$after] = swap($drive, 21, RAM);
$verdict = judge($after, Trigger::REPLACE);
check('memory can be swapped beside a drive with no path', !$verdict->blocking(), messages($verdict));
check('and the drive is still mentioned', strpos(messages($verdict), 'SAS drive') !== false, messages($verdict));
[$after] = swap(array_merge($carded, [row(13, 'sfp', OPTIC, 11, 'port_2')]), 11, '64992d14-c775-4002-8ed5-419404909d75');
check('a swap that breaks something itself is refused', judge($after, Trigger::REPLACE)->blocking());

echo "-- the advice when a removal is blocked --\n";
function advice(array $rows, $id) {
    foreach (judge(TargetStateBuilder::withRemove(new TargetState($rows), $id, false), Trigger::REMOVE)->failures() as $r) {
        if ($r->ruleId() === 'dependency.blocked_removal') { return $r->details()['cascade_helps'] ?? null; }
    }
    return 'not blocked';
}
check('removing a card with its modules can be done together', advice($carded, 11) === true);
check('a card in a riser has to come out first', advice($carded, 10) === false);

echo "-- a preview checks what the change would --\n";
class NoLockPDO extends PDO {
    #[\ReturnTypeWillChange]
    public function prepare($sql, $options = []) { return parent::prepare(preg_replace('/\bFOR UPDATE\b/', '', $sql), $options); }
}
$pdo = new NoLockPDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE server_configurations (config_uuid TEXT, configuration_status INT, status_v2 TEXT, is_virtual INT, revision INT)");
$pdo->exec("INSERT INTO server_configurations VALUES ('s', 0, 'draft', 0, 5)");
$error = null;
try { (new RemoveComponentCommand($pdo, 's', 'ram', RAM, null, false, 0, 4))->dryRun(); } catch (Throwable $e) { $error = $e->errorType ?? $e->getMessage(); }
check('a build changed since it was read is refused', $error === 'revision_mismatch', (string)$error);

echo "\n" . ($fails === 0 ? "ALL PASS\n" : "$fails FAILURE(S)\n");
exit($fails === 0 ? 0 : 1);
