<?php
/**
 * type_lists_test.php — every PHP list of component types names the same types as
 * VALID_COMPONENT_TYPES (IMS-DUP-007). A type missing from one fails quietly. The browser's
 * lists are checked in IMS-Frontend (.github/deploy/check-lists.js). Exit 0 = all pass.
 *
 * Read as text: loading BaseFunctions.php needs a database and a secret.
 */
$root = dirname(__DIR__, 2);
$block = function ($file, $start, $end) use ($root) {
    $s = file_get_contents("$root/$file");
    $i = strpos($s, $start);
    return $i === false ? '' : substr($s, $i + strlen($start), strpos($s, $end, $i + strlen($start)) - $i - strlen($start));
};
$names = function ($text, $pattern = "/'([a-z]+)'/") {
    preg_match_all($pattern, preg_replace('~//.*~', '', $text), $m);
    sort($m[1]);
    return $m[1];
};
$keys = "/'([a-z]+)'\s*=>/";
require_once "$root/core/models/components/ComponentSpecPaths.php";
$specPaths = array_keys(ComponentSpecPaths::getAll());
sort($specPaths);

$expected = $names($block('core/helpers/BaseFunctions.php', "define('VALID_COMPONENT_TYPES', [", ']'));
$lists = [
    'ComponentSpecPaths' => $specPaths,
    'LocationResolver::COMPONENT_TYPES' => $names($block('core/models/location/LocationResolver.php', 'const COMPONENT_TYPES = [', '];')),
    'WorkflowConfig fallback' => $names($block('core/config/WorkflowConfig.php', "return ['cpu'", ']') . "'cpu'"),
    'asset tag codes' => $names($block('core/helpers/Inventory.php', '$codes = [', '];'), $keys),
    'type manifest' => $names($block('core/helpers/Inventory.php', '$meta = [', "\n    ];"), "/^\s*'([a-z]+)'\s*=>/m"),
];

$ok = count($expected) >= 14;
echo ($ok ? '  PASS  ' : '  FAIL  ') . count($expected) . " types\n";
foreach ($lists as $name => $found) {
    $same = $found === $expected;
    $ok = $ok && $same;
    echo ($same ? '  PASS  ' : '  FAIL  ') . $name
        . ($same ? '' : ': missing [' . implode(',', array_diff($expected, $found)) . '] extra [' . implode(',', array_diff($found, $expected)) . ']') . "\n";
}
echo $ok ? "ALL PASS\n" : "FAILED\n";
exit($ok ? 0 : 1);
