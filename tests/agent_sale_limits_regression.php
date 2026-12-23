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

echo "\n== period sales floor ==\n";
$result = agent_sale_evaluate([
    'is_agent' => true, 'min' => 0, 'max' => 0, 'period' => 'daily',
    'cap' => 0, 'floor' => 100000, 'current' => 1000,
], 50000);
check('the floor is not a per-sale block', $result['code'] === 'ok', var_export($result, true));
$markers = agent_sale_floor_markers('monthly', 100000);
check('markers start the check at the already-ended window', $markers['warn'] === '' && strpos($markers['check'], 'monthly:') === 0);
check('a zero floor clears the markers', agent_sale_floor_markers('monthly', 0) === ['warn' => '', 'check' => '']);
check('no period clears the markers', agent_sale_floor_markers('none', 100000) === ['warn' => '', 'check' => '']);
$lockedMarkers = ['minperiodwarn' => 'daily:2026-12-22', 'minperiodcheck' => 'daily:2026-12-21'];
check(
    'a cap-only edit preserves the locked markers',
    agent_sale_floor_next_markers(['cap' => 5], $lockedMarkers, 'daily', 1000)
        === ['warn' => 'daily:2026-12-22', 'check' => 'daily:2026-12-21']
);
$freshMarkers = agent_sale_floor_next_markers(['floor' => 1000], $lockedMarkers, 'daily', 1000);
check('a floor edit restarts the markers', $freshMarkers['warn'] === '' && strpos($freshMarkers['check'], 'daily:') === 0);
$floorSource = file_get_contents(__DIR__ . '/../agent_sale_limits.php') ?: '';
check('helper reads the floor column', strpos($floorSource, 'minperiodagent') !== false);
check('helper selects only the floor column, never the markers', strpos($floorSource, 'SELECT id, agent, minsaleagent, maxsaleagent, saleperiodagent, salecapagent, minperiodagent FROM user WHERE id = ?') !== false);
check('helper computes turnover for an active floor without a cap', strpos($floorSource, '($capActive || $floorActive)') !== false);
check('helper reports below-floor state', strpos($floorSource, "'below_floor' => \$belowFloor") !== false && strpos($floorSource, "'floor_active' => \$floorActive") !== false);

check('a rep floor wins over the global floor', agent_sale_effective_floor('monthly', 100000, 50000) === ['floor' => 100000, 'period' => 'monthly', 'source' => 'rep']);
check('a rep floor with no period stays dormant even with a global floor', agent_sale_effective_floor('none', 100000, 50000) === ['floor' => 100000, 'period' => 'none', 'source' => 'rep']);
check('the global floor defaults a period-less rep to monthly', agent_sale_effective_floor('none', 0, 50000) === ['floor' => 50000, 'period' => 'monthly', 'source' => 'global']);
check('the global floor follows a daily rep period', agent_sale_effective_floor('daily', 0, 50000) === ['floor' => 50000, 'period' => 'daily', 'source' => 'global']);
check('an unknown period under the global floor is monthly', agent_sale_effective_floor('', 0, 50000) === ['floor' => 50000, 'period' => 'monthly', 'source' => 'global']);
check('no rep and no global floor is inactive', agent_sale_effective_floor('monthly', 0, 0) === ['floor' => 0, 'period' => 'none', 'source' => 'none']);
check('negative values clamp to zero', agent_sale_effective_floor('daily', -5, -1) === ['floor' => 0, 'period' => 'none', 'source' => 'none']);

echo "\n" . ($failures === 0 ? 'PASS' : "FAILURES: {$failures}") . "\n";
exit($failures === 0 ? 0 : 1);
