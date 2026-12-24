<?php
/** rate_limiter_test.php — old counters are deleted, current ones are kept (IMS-INFRA-007). Exit 0 = all pass. */
require_once dirname(__DIR__, 2) . '/core/helpers/RateLimiter.php';
$dir = dirname(__DIR__, 2) . '/logs/rate_limits';
$limiter = new RateLimiter();
$file = function ($key) use ($dir) { return "$dir/" . md5($key) . '.json'; };
$limiter->hit('test-old', 60);
$limiter->hit('test-new', 60);
touch($file('test-old'), time() - 90000);
$limiter->cleanup();
clearstatcache();
$ok = !file_exists($file('test-old')) && file_exists($file('test-new'));
$limiter->clear('test-new');
echo $ok ? "ALL PASS\n" : "FAILED\n";
exit($ok ? 0 : 1);
