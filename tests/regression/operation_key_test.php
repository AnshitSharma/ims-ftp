<?php
/**
 * operation_key_test.php - one click adds one unit: idempotency keys of single and bulk
 * adds, including a request that stopped half way. SQLite in memory. Exit 0 = all pass.
 */
error_reporting(E_ALL);
ini_set('display_errors', '1');
$ROOT = dirname(__DIR__, 2);
require_once $ROOT . '/core/helpers/SchemaHelper.php';
require_once $ROOT . '/core/helpers/Inventory.php';

$fails = 0;
function check($label, $cond) {
    global $fails;
    echo ($cond ? '  PASS' : '  FAIL') . "  $label\n";
    if (!$cond) { $fails++; }
}
class KeyPDO extends PDO {
    #[\ReturnTypeWillChange]
    public function prepare($sql, $options = []) {
        return parent::prepare(str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $sql), $options);
    }
}
$pdo = new KeyPDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE bulk_operation_keys (user_id INT, module TEXT, idempotency_key TEXT, operation TEXT, http_code INT,
    response_json TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, completed_at TEXT, PRIMARY KEY (user_id, module, idempotency_key))');
$GLOBALS['_schema_table_cache']['bulk_operation_keys'] = true;
$claim = function ($key, $request, $user = 1) use ($pdo) { return claimOperationKey($pdo, $user, 'ram', 'add', $key, $request); };

check('no key: the add runs as before', $claim('', ['a'])['state'] === 'none');
check('a new key is claimed', $claim('k', ['a'])['state'] === 'claimed');
check('the same request again while it runs is told to wait', $claim('k', ['a'])['state'] === 'busy');
check('another user may use the same text', $claim('k', ['a'], 2)['state'] === 'claimed');

finishOperationKey($pdo, 1, 'ram', 'k', ['a'], 201, ['asset_tag' => 'T1']);
$again = $claim('k', ['a']);
check('a finished request answers the same again', $again['state'] === 'done' && $again['http_code'] === 201 && $again['response'] === ['asset_tag' => 'T1']);
$other = $claim('k', ['b']);
check('other values under a used key are refused, naming the unit', $other['state'] === 'changed' && $other['response']['asset_tag'] === 'T1');

$claim('half', ['x', 'y']);
noteOperationProgress($pdo, 1, 'ram', 'half', ['x', 'y'], [['index' => 0, 'success' => true]]);
check('a stopped request is not taken over at once', $claim('half', ['x', 'y'])['state'] === 'busy');
$pdo->exec("UPDATE bulk_operation_keys SET created_at = datetime('now', '-11 minutes') WHERE idempotency_key = 'half'");
$resumed = $claim('half', ['x', 'y']);
check('after 10 minutes it is, with what was already done', $resumed['state'] === 'resumed' && count($resumed['results']) === 1);
check('and by one retry only', $claim('half', ['x', 'y'])['state'] === 'busy');

$claim('bad', ['z']);
releaseOperationKey($pdo, 1, 'ram', 'bad');
check('a refused add gives its key back', $claim('bad', ['corrected'])['state'] === 'claimed');
releaseOperationKey($pdo, 1, 'ram', 'k');
check('a finished key is never given back', $claim('k', ['a'])['state'] === 'done');

$pdo->exec("INSERT INTO bulk_operation_keys VALUES (1, 'ram', 'old', 'bulk-add', 201, '{\"total\":2}', '2026-01-01 00:00:00', '2026-01-01 00:00:01')");
check('keys stored before this change still answer', $claim('old', ['anything']) === ['state' => 'done', 'http_code' => 201, 'response' => ['total' => 2]]);

echo $fails === 0 ? "\nALL PASS\n" : "\n$fails FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
