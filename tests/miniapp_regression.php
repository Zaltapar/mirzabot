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
check('token is re-read after rotation', strpos($verify, "select('user'") !== false || strpos($verify, 'select("user"') !== false);
check('rate limiter hashes identifiers', strpos($rate, 'hash(') !== false);
check('rate limiter cleans old windows', strpos($rate, 'DELETE FROM rate_limits') !== false);

echo $fail === 0 ? "\nALL MINIAPP CHECKS PASSED\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
