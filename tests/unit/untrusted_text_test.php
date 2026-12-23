<?php
/**
 * untrusted_text_test.php — text people type never becomes markup, and exception text never
 * reaches the person asking. Covers audit findings IMS-SEC-010, IMS-SEC-008 and IMS-SEC-011.
 * No database. Exit 0 = all pass.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

putenv('JWT_SECRET=test-secret-for-untrusted-text-0123456789abcdef');
$ROOT = dirname(__DIR__, 2);
require_once $ROOT . '/core/helpers/BaseFunctions.php';
require_once $ROOT . '/core/helpers/EmailHelper.php';

$fails = 0;
function check($label, $cond) {
    global $fails;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . "\n";
    if (!$cond) { $fails++; }
}
function refused($serial) {
    try {
        assertPlainSerial(['SerialNumber' => $serial]);
        return false;
    } catch (InvalidArgumentException $e) {
        return true;
    }
}

check('a serial with markup is refused', refused('<img src=x onerror=alert(1)>'));
check('ordinary serials pass', !refused('S3Z8NB0K/12-34 (A)') && !refused("O'Neil & Co") && !refused(null));
$inventory = file_get_contents($ROOT . '/core/helpers/Inventory.php');
check('adding and editing a unit both check it', substr_count($inventory, 'assertPlainSerial($safeData);') === 2);

$template = new ReflectionMethod('EmailHelper', 'getPasswordResetEmailTemplate');
$template->setAccessible(true);
$html = $template->invoke(null, '<b>x</b>', 'https://example.test/reset?token=abc&u=1');
check('the reset mail shows a username as text', strpos($html, 'Hello &lt;b&gt;x&lt;/b&gt;,') !== false && strpos($html, '<b>x</b>') === false);
check('and its link still works', strpos($html, 'href="https://example.test/reset?token=abc&amp;u=1"') !== false);

foreach (['PipelineManager', 'PipelineTemplateManager', 'RequestActionExecutor'] as $class) {
    $src = file_get_contents("$ROOT/core/models/pipelines/$class.php");
    check("$class does not append exception text to an answer", !preg_match("/: ' \\. \\\$e->getMessage\\(\\)\\]/", $src));
}

echo "\n" . ($fails === 0 ? "ALL PASS\n" : "$fails FAILURE(S)\n");
exit($fails === 0 ? 0 : 1);
