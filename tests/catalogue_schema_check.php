<?php
/**
 * catalogue_schema_check.php — every model in ims-data satisfies its schema, including the
 * boards and chassis described inside server platforms (audit finding IMS-HW-015).
 * Exit 0 = all pass.
 */

$ROOT = dirname(__DIR__) . '/core/models/components';
foreach (['ComponentSpecPaths', 'SpecProjector', 'SpecValidator'] as $class) {
    require_once "$ROOT/$class.php";
}
$projected = SpecProjector::projectAll();
$problems = SpecValidator::validateAll($projected) ?? [['component_type' => '-', 'display_name' => '-', 'message' => 'no schemas were loaded']];
foreach ($projected as $type => $records) {
    if (!is_file("$ROOT/schemas/$type.schema.json")) {
        $problems[] = ['component_type' => $type, 'display_name' => '-', 'message' => 'has no schema'];
    }
}

// The check has to notice a board's mistake inside a platform.
$broken = $projected['serverplatform'][0];
$broken['specs']['system_board']['memory']['slot'] = $broken['specs']['system_board']['memory']['slots'];
unset($broken['specs']['system_board']['memory']['slots']);
if (!SpecValidator::validateAll(['serverplatform' => [$broken]])) {
    $problems[] = ['component_type' => 'serverplatform', 'display_name' => 'self-test', 'message' => 'a board without memory.slots was accepted'];
}

foreach ($problems as $p) {
    echo "  FAIL  {$p['component_type']} {$p['display_name']}: {$p['message']}\n";
}
echo $problems ? count($problems) . " FAILURE(S)\n" : 'ALL PASS (' . array_sum(array_map('count', $projected)) . " models)\n";
exit($problems ? 1 : 0);
