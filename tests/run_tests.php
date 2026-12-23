<?php
/**
 * The one check command: lints every tracked PHP file, then runs every test in tests/.
 * No database and no network. The deploy workflow runs this first.
 *
 *   php tests/run_tests.php            summary, plus the output of anything that fails
 *   php tests/run_tests.php --verbose  every test's output
 *
 * Tests are found by globbing, so a new file is picked up by itself. Files starting with "_"
 * are helpers. Exit 0 = everything passed, 1 = something failed.
 */

declare(strict_types=1);

const PARALLEL = 6;
const TIMEOUT_SECONDS = 60;

/**
 * Tests that read ims-data/, which lives in the other repository. Without a catalogue they are
 * reported as skipped. A test missing from this list fails instead, so it cannot be lost quietly.
 */
const NEEDS_CATALOGUE = [
    'cable_catalogue_check.php',
    'catalogue_schema_check.php',
    'catalogue_uuid_gate.php',
    'spec_repository_equivalence.php',
    'unit/compatibility/compatible_listing_engine_test.php',
    'unit/compatibility/cpu_identity_matcher_test.php',
    'unit/compatibility/storage_bay_placement_test.php',
    'unit/replace_component_test.php',
    'unit/rules/catalogue_slots_test.php',
    'unit/rules/hardware_limits_test.php',
    'unit/rules/cpu_generation_rule_test.php',
    'unit/rules/cpu_rules_test.php',
    'unit/rules/dependency_rule_test.php',
    'unit/rules/lane_rule_test.php',
    'unit/rules/memory_rules_test.php',
    'unit/rules/net_rules_test.php',
    'unit/rules/slot_rules_test.php',
    'unit/rules/storage_rules_test.php',
    'unit/rules/system_rules_test.php',
    'unit/validation/m2_capacity_rule_test.php',
];

$root = dirname(__DIR__);
$verbose = in_array('--verbose', $argv, true);

/** Every .php file under $dir, as paths relative to it. */
function phpFilesUnder(string $dir): array
{
    $files = [];
    $skip = function ($file) {
        return !in_array($file->getFilename(), ['.git', '.catalogue', 'node_modules'], true);
    };
    $all = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), $skip));
    foreach ($all as $file) {
        if ($file->getExtension() === 'php') {
            $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
        }
    }
    sort($files);
    return $files;
}

/** Runs the commands a few at a time. Returns name => [exit code, output]. */
function runAll(array $commands): array
{
    $results = [];
    $running = [];
    while ($commands || $running) {
        while ($commands && count($running) < PARALLEL) {
            $name = array_key_first($commands);
            $out = tmpfile();
            $process = proc_open($commands[$name], [1 => $out, 2 => $out], $pipes);
            unset($commands[$name]);
            $running[$name] = [$process, $out, time()];
        }
        foreach ($running as $name => [$process, $out, $started]) {
            $status = proc_get_status($process);
            $timedOut = $status['running'] && time() - $started > TIMEOUT_SECONDS;
            if ($status['running'] && !$timedOut) {
                continue;
            }
            if ($timedOut) {
                proc_terminate($process);
            }
            rewind($out);
            $text = stream_get_contents($out) . ($timedOut ? "\nstopped after " . TIMEOUT_SECONDS . "s\n" : '');
            $results[$name] = [$timedOut ? 124 : $status['exitcode'], $text];
            proc_close($process);
            fclose($out);
            unset($running[$name]);
        }
        usleep(5000);
    }
    ksort($results);
    return $results;
}

$failed = 0;

$sources = phpFilesUnder($root);
$lint = [];
foreach ($sources as $file) {
    $lint[$file] = [PHP_BINARY, '-l', "$root/$file"];
}
foreach (runAll($lint) as [$code, $output]) {
    if ($code !== 0) {
        $failed++;
        echo trim($output) . "\n";
    }
}
echo 'lint: ' . count($sources) . " files, $failed failed\n\n";

$catalogue = is_dir(getenv('IMS_DATA_PATH') ?: dirname($root) . '/ims-data');
$tests = [];
$skipped = [];
foreach (phpFilesUnder(__DIR__) as $file) {
    if ($file === basename(__FILE__) || basename($file)[0] === '_') {
        continue;
    }
    if (!$catalogue && in_array($file, NEEDS_CATALOGUE, true)) {
        $skipped[] = $file;
        continue;
    }
    $tests[$file] = [PHP_BINARY, __DIR__ . '/' . $file];
}

$testsFailed = 0;
foreach (runAll($tests) as $file => [$code, $output]) {
    echo ($code === 0 ? 'pass  ' : 'FAIL  ') . $file . "\n";
    if ($code !== 0) {
        $testsFailed++;
    }
    if ($code !== 0 || $verbose) {
        echo '      ' . str_replace("\n", "\n      ", rtrim($output)) . "\n";
    }
}
foreach ($skipped as $file) {
    echo "skip  $file (no ims-data catalogue here)\n";
}
echo "\ntests: " . (count($tests) - $testsFailed) . " passed, $testsFailed failed, " . count($skipped) . " skipped\n";

exit($failed + $testsFailed === 0 && $tests ? 0 : 1);
