<?php
/**
 * Regression checks for the representative sale-limit helper.
 * No DB required. Run from the repo root:
 *
 *   php tests/agent_sale_limits_regression.php
 */

require_once __DIR__ . '/../agent_sale_limits.php';
require_once __DIR__ . '/../lib/amounts.php';

$failures = 0;
$passed = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures, $passed;
    if ($ok) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failures++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
    }
}

echo "== agent_sale_evaluate ==\n";

$result = agent_sale_evaluate(['is_agent' => false], 40000);
check('non-agent is rejected', $result['code'] === 'not_agent', var_export($result, true));
check('non-agent has no remaining', $result['remaining'] === null, var_export($result, true));

$result = agent_sale_evaluate([
    'is_agent' => true,
    'min' => 50000,
    'max' => 0,
    'cap' => 0,
    'current' => 0,
], 40000);
check('amount below minimum is rejected', $result['code'] === 'min', var_export($result, true));

$result = agent_sale_evaluate([
    'is_agent' => true,
    'min' => 0,
    'max' => 55000,
    'cap' => 0,
    'current' => 0,
], 60000);
check('amount above maximum is rejected', $result['code'] === 'max', var_export($result, true));

$result = agent_sale_evaluate([
    'is_agent' => true,
    'min' => 0,
    'max' => 0,
    'cap' => 100000,
    'current' => 90000,
], 20000);
check('sale exceeding cap is rejected', $result['code'] === 'cap', var_export($result, true));

$result = agent_sale_evaluate([
    'is_agent' => true,
    'min' => 0,
    'max' => 0,
    'cap' => 100000,
    'current' => 90000,
], 10000);
check('sale exactly exhausting cap is allowed', $result['code'] === 'ok', var_export($result, true));
check('exhausted cap leaves zero remaining', $result['remaining'] === 0, var_export($result, true));

$result = agent_sale_evaluate([
    'is_agent' => true,
    'min' => 0,
    'max' => 0,
    'period' => 'none',
    'cap' => 100000,
    'current' => 90000,
], 20000);
check('dormant cap is ignored when period is none', $result['code'] === 'ok', var_export($result, true));
check('dormant cap reports no remaining', $result['remaining'] === null, var_export($result, true));

echo "\n== source contract ==\n";

$source = @file_get_contents(__DIR__ . '/../agent_sale_limits.php');
$source = $source === false ? '' : $source;

check('helper reads botsaz', strpos($source, 'botsaz') !== false);
check('helper filters sales with time_sell BETWEEN', strpos($source, 'time_sell BETWEEN') !== false);
check('helper checks the agent role', strpos($source, "\$row['agent']") !== false);
check('helper filters invoice Status IN', strpos($source, 'Status IN') !== false);
check('helper does not CAST time_sell', preg_match('/\bCAST\s*\(/i', $source) !== 1);
check(
    'limits_get reports null remaining when no cap is active',
    strpos($source, "\$capActive = \$period !== 'none' && \$cap > 0;") !== false
    && strpos($source, '$capActive ? max(0, $cap - $current) : null') !== false
);

echo "\n" . ($failures === 0 ? 'PASS' : "FAILURES: {$failures}") . "\n";
exit($failures === 0 ? 0 : 1);
