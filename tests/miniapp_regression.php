<?php
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void {
    global $fail;
    echo ($ok ? "[PASS] " : "[FAIL] ") . $name . "\n";
    if (!$ok) { $fail++; }
}
function src(string $path): string {
    $content = @file_get_contents($path);
    return $content === false ? '' : $content;
}
$verify = src($root . '/api/verify.php');
$miniapp = src($root . '/api/miniapp.php');
$rate = src($root . '/lib/rate_limit.php');

check('verify uses the shared rate limiter', strpos($verify, 'rate_limit_check(') !== false);
check('verify rate-limits by telegram id and ip', strpos($verify, "'verify'") !== false && strpos($verify, "'verify_ip'") !== false);
check('verify rejects future auth_date with skew', strpos($verify, 'auth_date') !== false && strpos($verify, '60') !== false);
check('token rotation is conditional', strpos($verify, 'token_expires_at') !== false && strpos($verify, "IS NULL OR") !== false);
$verifyReRead = false;
foreach (explode("\n", $verify) as $verifyLine) {
    if (strpos($verifyLine, "select('user'") !== false && strpos($verifyLine, "'cache' => false") !== false) {
        $verifyReRead = true;
        break;
    }
}
check('token is re-read after rotation', $verifyReRead);
check('rate limiter hashes identifiers', strpos($rate, 'hash(') !== false);
check('rate limiter cleans old windows', strpos($rate, 'DELETE FROM rate_limits') !== false);
check('miniapp enforces token expiry', strpos($miniapp, 'token_expires_at') !== false);
check('miniapp has a logout action', strpos($miniapp, "'logout'") !== false && strpos($miniapp, 'mini_logout(') !== false);
check('miniapp writes an audit log entry', strpos($miniapp, 'logApiRequest(') !== false);
check('purchase uses an idempotency key', strpos($miniapp, 'Idempotency-Key') !== false || strpos($miniapp, 'idempotency_key') !== false);
check('idempotency stores responses', strpos($miniapp, 'INSERT INTO idempotency_keys') !== false);
check('idempotency replays stored responses', strpos($miniapp, 'idem_hash') !== false);
$claimStart = strpos($miniapp, 'function mini_idempotency_claim');
$claimEnd = strpos($miniapp, 'function mini_idempotency_store');
$claimSrc = ($claimStart !== false && $claimEnd !== false && $claimEnd > $claimStart) ? substr($miniapp, $claimStart, $claimEnd - $claimStart) : '';
check('idempotency claim tolerates a missing table', strpos($claimSrc, 'try {') !== false && strpos($claimSrc, 'catch (Throwable') !== false);
$purchaseStart = strpos($miniapp, 'function mini_purchase');
$purchaseEnd = strpos($miniapp, 'function mini_owns_service');
$purchaseSrc = ($purchaseStart !== false && $purchaseEnd !== false && $purchaseEnd > $purchaseStart) ? substr($miniapp, $purchaseStart, $purchaseEnd - $purchaseStart) : '';
check('only a successful purchase is stored', substr_count($purchaseSrc, 'mini_idempotency_store($pdo,') === 1);
$replayPos = strpos($miniapp, "'state'] === 'replay'");
$replaySrc = $replayPos === false ? '' : substr($miniapp, $replayPos, 250);
check('idempotent replay returns HTTP 200 with the stored body', strpos($replaySrc, 'http_response_code(200)') !== false && strpos($replaySrc, '$idem[\'response\']') !== false);

echo $fail === 0 ? "\nALL MINIAPP CHECKS PASSED\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
