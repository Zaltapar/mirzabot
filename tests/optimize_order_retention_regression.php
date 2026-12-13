<?php
/**
 * Static regression for cronbot/optimize_order.php retention of the
 * browser-login tables (runtime review F3/F4): widget_verify_log and
 * widget_audit are pruned by age, widget_oauth_state / widget_oidc_bridge /
 * widget_replay by unix expires_at, and the rate-limit journal by stale
 * window. Each prune is isolated so a not-yet-migrated install cannot break
 * the invoice/log cleanup that runs before it.
 *
 * Standalone: no DB, no network. Run from the repo root:
 *
 *   php tests/optimize_order_retention_regression.php
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$repoRoot = dirname(__DIR__);
$failures = 0;
$passed = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures, $passed;
    if ($ok) {
        $passed++;
        echo "[PASS] {$name}\n";
        return;
    }
    $failures++;
    echo "[FAIL] {$name}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
}

$source = (string) @file_get_contents($repoRoot . '/cronbot/optimize_order.php');
check('optimize_order.php is readable', $source !== '');

echo "\n== retention of browser-login tables + rate-limit journal ==\n";
foreach (['widget_verify_log', 'widget_audit', 'widget_oauth_state', 'widget_oidc_bridge', 'widget_replay', 'rate_limits'] as $table) {
    check("prunes {$table}", preg_match('/DELETE FROM ' . preg_quote($table, '/') . '\b/', $source) === 1);
}
check(
    'audit retention cutoff uses the same DATETIME format as the writers',
    strpos($source, "date('Y/m/d H:i:s', \$now - 30 * 86400)") !== false
);
check(
    'ephemeral OIDC/replay stores prune by unix expires_at',
    substr_count($source, 'WHERE expires_at <= ?') >= 3
);
check(
    'rate-limit journal prunes stale windows',
    strpos($source, 'DELETE FROM rate_limits WHERE window_start < ?') !== false
);
check(
    'each prune is isolated from the rest of the cron',
    strpos($source, 'catch (Throwable $e)') !== false
        && strpos($source, 'optimize_order prune failed') !== false
);
check(
    'pre-existing invoice / log / callback cleanup is retained',
    strpos($source, 'DELETE FROM invoice WHERE Status IN') !== false
        && strpos($source, 'DELETE FROM logs_api') !== false
        && strpos($source, 'DELETE FROM callback_token') !== false
);

echo "\n================ RESULT ================\n";
echo "Passed: {$passed}, Failed: {$failures}\n";
exit($failures === 0 ? 0 : 1);
