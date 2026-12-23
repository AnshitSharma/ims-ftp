<?php
/**
 * catalogue_slots_test.php — each physical slot and port is counted once, as the hardware has it.
 *
 * Covers audit findings IMS-HW-001, IMS-HW-009 and IMS-HW-016. Real models, no database.
 * Exit 0 = all pass.
 */

error_reporting(E_ALL & ~E_DEPRECATED);
$ROOT = dirname(__DIR__, 3);
require_once $ROOT . '/core/models/config/ResourceCatalog.php';
require_once $ROOT . '/core/models/validation/TargetState.php';
require_once $ROOT . '/core/models/validation/ValidationEngine.php';
require_once $ROOT . '/core/models/components/PlatformSpecIndex.php';

$fails = 0;
function check($label, $cond, $detail = '') {
    global $fails;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " [$detail]") . "\n";
    if (!$cond) { $fails++; }
}
function row($id, $type, $spec, $parent = null, $slot = null) {
    return ['id' => $id, 'component_type' => $type, 'spec_uuid' => $spec, 'inventory_table' => null, 'inventory_id' => null,
            'serial_number' => null, 'parent_id' => $parent, 'slot_ref' => $slot, 'source' => 'rows', 'status_v2' => null];
}
function refusals(TargetState $state, $rule) {
    return array_values(array_filter((new ValidationEngine())->evaluate($state, Trigger::ADD)->failures(), function ($r) use ($rule) {
        return $r->ruleId() === $rule && $r->severity() === Severity::ERROR;
    }));
}
/** The uuid of the board that ships in the named platform. */
function platformBoard($model) {
    $found = null;
    $walk = function ($node) use (&$walk, &$found, $model) {
        if (!is_array($node)) { return; }
        if (isset($node['system_board']['uuid']) && $node['model'] === $model) { $found = $node['system_board']['uuid']; }
        foreach ($node as $child) { $walk($child); }
    };
    $walk(json_decode(file_get_contents(ComponentSpecPaths::getPath('serverplatform')), true));
    return $found;
}

$r650 = platformBoard('PowerEdge R650xs 8SFF');
$slots = (new TargetState([row(1, 'motherboard', $r650), row(2, 'risercard', 'c4e8a2d7-61f9-4b3e-a07c-2d5f8e9b1c43', null, 'riser_1_x16')]))->byResource('pcie_slot');
check('an R650xs with a riser has its three slots, not four', count($slots) === 3, implode(' ', array_column($slots, 'slot_ref')));
$r630 = platformBoard('PowerEdge R630 8SFF');
$slots = (new TargetState([row(1, 'motherboard', $r630), row(2, 'risercard', '3a0c6f1e-5b7d-4c2a-9e81-0d6c2b4f7a31', null, 'riser_1_x16')]))->byResource('pcie_slot');
check('an R630, whose slots all come from risers, still gets them', count($slots) === 1);

$drive = null;
$walk = function ($node) use (&$walk, &$drive) {
    if (!is_array($node)) { return; }
    if (($node['form_factor'] ?? '') === 'M.2 2280' && isset($node['uuid'])) { $drive = $drive ?? $node['uuid']; }
    foreach ($node as $child) { $walk($child); }
};
$walk(json_decode(file_get_contents(ComponentSpecPaths::getPath('storage')), true));
foreach (['a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b4c5d' => 'B660M DS3H', 'c48f2973-bead-4ad5-af4d-56cc15efcceb' => 'B550M DS3H', 'b6c7d8e9-f0a1-4b2c-9d4e-5f6a7b8c9d0e' => 'B550M DS3H AC R2'] as $board => $name) {
    $two = [row(1, 'motherboard', $board), row(2, 'storage', $drive), row(3, 'storage', $drive)];
    check("$name takes two M.2 drives and refuses a third", !refusals(new TargetState($two), 'storage.m2_capacity')
        && refusals(new TargetState(array_merge($two, [row(4, 'storage', $drive)])), 'storage.m2_capacity'));
}

$fc630 = platformBoard('PowerEdge FC630 2SFF');
$state = new TargetState([row(1, 'motherboard', $fc630), row(2, 'nic', 'onboard-' . substr($fc630, 0, 8) . '-1', 1),
    row(3, 'sfp', '32bc2712-98a6-421f-85f5-4efb68e4ee00', 2, 'port_1')]);
check('an FC630 has no cage for a module', count(refusals($state, 'net.sfp_port')) > 0,
    implode(' | ', array_map(function ($r) { return $r->ruleId() . ': ' . $r->message(); }, (new ValidationEngine())->evaluate($state, Trigger::ADD)->failures())));

echo "\n" . ($fails === 0 ? "ALL PASS\n" : "$fails FAILURE(S)\n");
exit($fails === 0 ? 0 : 1);
