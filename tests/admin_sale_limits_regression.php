<?php
/**
 * Static regression checks for the representative sale-limit admin UI.
 *
 * The bot has no unit-test harness and this task is a source-shape change, so
 * the assertions below read admin.php, keyboard.php and the language files.
 * Run from the repo root:
 *
 *   php tests/admin_sale_limits_regression.php
 */

$root = dirname(__DIR__);
$admin = file_get_contents($root . '/admin.php');
$keyboard = file_get_contents($root . '/keyboard.php');
$fa = file_get_contents($root . '/lang/fa.php');
$en = file_get_contents($root . '/lang/en.php');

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

/**
 * Return the source starting at the first occurrence of $needle.
 */
function branch_after(string $source, string $needle, int $length = 1800): string
{
    $pos = strpos($source, $needle);
    if ($pos === false) {
        return '';
    }
    return substr($source, $pos, $length);
}

/**
 * True when a snippet starting at $needle contains $expected within $length.
 */
function snippet_contains(string $source, string $needle, string $expected, int $length = 500): bool
{
    $snippet = branch_after($source, $needle, $length);
    return $snippet !== '' && strpos($snippet, $expected) !== false;
}

/**
 * The administrator guard must sit on the exact one-line elseif that opens the
 * handler branch, not merely somewhere in the file.
 */
function elseif_has_guard(string $source, string $needle): bool
{
    foreach (explode("\n", $source) as $line) {
        if (strpos($line, '} elseif') !== false && strpos($line, $needle) !== false) {
            return strpos($line, '$adminrulecheck[\'rule\'] == "administrator"') !== false;
        }
    }
    return false;
}

echo "== admin callbacks and buttons ==\n";

foreach (['agentsale_', 'setminsale_', 'setmaxsale_', 'saleperiod_', 'setsalecap_', 'agentsalestats_'] as $callback) {
    check("admin.php contains {$callback}", strpos($admin, $callback) !== false);
}

check(
    'manageuser sale button is administrator-only',
    snippet_contains(
        $admin,
        "in_array(\$user['agent'], ['n', 'n2'], true) && \$adminrulecheck['rule'] === 'administrator'",
        'agentsale_',
        300
    )
);

check(
    'manageuser summary is administrator-only',
    snippet_contains(
        $admin,
        "\$adminrulecheck['rule'] === 'administrator' && in_array(\$user['agent'], ['n', 'n2'], true)",
        'admin_agent_sale_summary',
        300
    )
);

echo "\n== FSM prompts and steps ==\n";

$minPrompt = branch_after($admin, "preg_match('/setminsale_(\\w+)/'", 900);
check('min prompt uses the fallback askMin text', strpos($minPrompt, "agentSaleText('askMin')") !== false);
check('min prompt sets the getminsaleagent step in context', strpos($minPrompt, "step('getminsaleagent', \$from_id)") !== false);

$maxPrompt = branch_after($admin, "preg_match('/setmaxsale_(\\w+)/'", 900);
check('max prompt uses the fallback askMax text', strpos($maxPrompt, "agentSaleText('askMax')") !== false);
check('max prompt sets the getmaxsaleagent step in context', strpos($maxPrompt, "step('getmaxsaleagent', \$from_id)") !== false);

$capPrompt = branch_after($admin, "preg_match('/setsalecap_(\\w+)/'", 900);
check('cap prompt uses the fallback askCap text', strpos($capPrompt, "agentSaleText('askCap')") !== false);
check('cap prompt sets the getsalecapagent step in context', strpos($capPrompt, "step('getsalecapagent', \$from_id)") !== false);

$minStep = branch_after($admin, '$user[\'step\'] == "getminsaleagent"', 1800);
check('min step rejects invalid amounts with the fallback text', strpos($minStep, "agentSaleText('invalidAmount')") !== false);
check('min step rejects max below min with the fallback text', strpos($minStep, "agentSaleText('maxBelowMin')") !== false);
check(
    'min step persists minsaleagent',
    strpos($minStep, 'update("user", "minsaleagent", $newMin, "id", $user[\'Processing_value\'])') !== false
);

$maxStep = branch_after($admin, '$user[\'step\'] == "getmaxsaleagent"', 1800);
check('max step rejects invalid amounts with the fallback text', strpos($maxStep, "agentSaleText('invalidAmount')") !== false);
check('max step rejects max below min with the fallback text', strpos($maxStep, "agentSaleText('maxBelowMin')") !== false);
check(
    'max step persists maxsaleagent',
    strpos($maxStep, 'update("user", "maxsaleagent", $newMax, "id", $user[\'Processing_value\'])') !== false
);

$capStep = branch_after($admin, '$user[\'step\'] == "getsalecapagent"', 1800);
check('cap step rejects invalid amounts with the fallback text', strpos($capStep, "agentSaleText('invalidAmount')") !== false);
check('cap step rejects caps below current turnover with the fallback text', strpos($capStep, "agentSaleText('capBelowCurrent')") !== false);
check(
    'cap step persists salecapagent',
    strpos($capStep, 'update("user", "salecapagent", $newCap, "id", $user[\'Processing_value\'])') !== false
);

echo "\n== period changes ==\n";

$periodSet = branch_after($admin, "preg_match('/saleperiod_set_(none|daily|monthly)_(\\w+)/'", 2600);
check('period menu uses the fallback askPeriod text', strpos(branch_after($admin, "preg_match('/saleperiod_(\\w+)/'", 900), "agentSaleText('askPeriod')") !== false);
check(
    'period change rejects a stored cap below the new period turnover',
    strpos($periodSet, "if (\$period !== 'none' && \$limits['cap'] > 0)") !== false
    && strpos($periodSet, 'agent_sale_current_total') !== false
    && strpos($periodSet, "agentSaleText('capBelowCurrent')") !== false
);
check(
    'period change persists saleperiodagent and resets the floor markers after validation',
    strpos($periodSet, 'UPDATE user SET saleperiodagent = ?, minperiodwarn = ?, minperiodcheck = ? WHERE id = ?') !== false
);

echo "\n== summary and validation ==\n";

$summaryFn = branch_after($admin, 'function admin_agent_sale_summary', 1500);
check('summary reuses the helper current turnover when a cap exists', strpos($summaryFn, "\$current = (int) (\$limits['current'] ?? 0);") !== false);
check('summary only queries turnover when no cap is stored', strpos($summaryFn, "if (\$cap === 0 && \$period !== 'none')") !== false);
check('summary no longer declares the unused textbotlang global', strpos($summaryFn, 'global $textbotlang;') === false);
check(
    'min handler normalizes the amount',
    substr_count($admin, 'normalize_non_negative_amount($text)') >= 3,
    'expected normalization in min, max and cap handlers'
);
check(
    'phase-2 enforcement note is present',
    strpos($fa, 'اعمال در ربات فروش: فاز بعد') !== false
);

echo "\n== language fallback accessor ==\n";

check('keyboard.php defines the agentSaleText fallback accessor', strpos($keyboard, 'function agentSaleText(') !== false);
check(
    'handlers never read Admin agentSale labels directly',
    strpos($admin, "['Admin']['agentSale']") === false
);
check(
    'handlers route prompts and errors through agentSaleText',
    substr_count($admin, 'agentSaleText(') >= 15,
    'expected every handler message to use the fallback accessor'
);

echo "\n== administrator-only handlers ==\n";

$guardedCallbacks = [
    "preg_match('/agentsale_(\\w+)/'",
    "preg_match('/setminsale_(\\w+)/'",
    "preg_match('/setmaxsale_(\\w+)/'",
    "preg_match('/saleperiod_(\\w+)/'",
    "preg_match('/saleperiod_set_(none|daily|monthly)_(\\w+)/'",
    "preg_match('/setsalecap_(\\w+)/'",
    "preg_match('/agentsalestats_(\\w+)/'",
];
foreach ($guardedCallbacks as $handler) {
    check(
        "{$handler} elseif is gated by administrator",
        elseif_has_guard($admin, $handler),
        'guard must be on the exact elseif line'
    );
}

$guardedSteps = [
    '$user[\'step\'] == "getminsaleagent"',
    '$user[\'step\'] == "getmaxsaleagent"',
    '$user[\'step\'] == "getsalecapagent"',
];
foreach ($guardedSteps as $handler) {
    check(
        "{$handler} elseif is gated by administrator",
        elseif_has_guard($admin, $handler),
        'guard must be on the exact elseif line'
    );
}

echo "\n== keyboard builders ==\n";

check(
    'keyboard.php defines the sale-limit submenu builder',
    strpos($keyboard, 'function agentSaleLimitsKeyboard(') !== false
);
check(
    'keyboard.php defines the period selection builder',
    strpos($keyboard, 'function agentSalePeriodKeyboard(') !== false
);
foreach (['saleperiod_set_none_', 'saleperiod_set_daily_', 'saleperiod_set_monthly_'] as $callback) {
    check("keyboard.php contains {$callback}", strpos($keyboard, $callback) !== false);
}
check(
    'keyboard builder uses the new language labels',
    strpos($keyboard, "['Admin']['agentSale']") !== false
);

echo "\n== language labels ==\n";

check(
    'fa.php defines the manage-sale button label',
    strpos($fa, "'agentSaleManage'") !== false
    && strpos($fa, 'مدیریت فروش نماینده') !== false
);
check(
    'fa.php defines the sale-limit label group',
    strpos($fa, "'agentSale' =>") !== false
);
foreach (['حداقل مبلغ فروش', 'حداکثر مبلغ فروش', 'سقف فروش دوره', 'دوره فروش'] as $label) {
    check("fa.php contains Persian label: {$label}", strpos($fa, $label) !== false);
}
check(
    'fa.php includes the phase-2 note copy',
    strpos($fa, 'اعمال در ربات فروش: فاز بعد') !== false
);
check(
    'en.php defines the manage-sale button label',
    strpos($en, "'agentSaleManage'") !== false
    && strpos($en, 'Manage representative sales') !== false
);
check(
    'en.php defines the sale-limit label group',
    strpos($en, "'agentSale' =>") !== false
);

echo "\n== period sales floor ==\n";
check('admin.php contains the floor callback', strpos($admin, 'setminfloor_') !== false);
$floorPrompt = branch_after($admin, "preg_match('/setminfloor_(\\w+)/'", 1200);
check('floor prompt uses the fallback askFloor text', strpos($floorPrompt, "agentSaleText('askFloor')") !== false);
check('floor prompt sets the getminflooragent step', strpos($floorPrompt, "step('getminflooragent', \$from_id)") !== false);
$floorStep = branch_after($admin, '$user[\'step\'] == "getminflooragent"', 2200);
check('floor step rejects invalid amounts', strpos($floorStep, "agentSaleText('invalidAmount')") !== false);
check('floor step rejects a floor above the cap', strpos($floorStep, "agentSaleText('floorAboveCap')") !== false);
check(
    'floor step persists the floor and both markers',
    strpos($floorStep, 'minperiodagent = ?') !== false
    && strpos($floorStep, 'minperiodwarn = ?') !== false
    && strpos($floorStep, 'minperiodcheck = ?') !== false
);
check(
    'floor step restarts the markers only for a changed floor',
    strpos($floorStep, "\$floorChange = \$newFloor !== (int) (\$limits['floor'] ?? 0) ? ['floor' => \$newFloor] : [];") !== false
    && strpos($floorStep, 'agent_sale_floor_next_markers($floorChange,') !== false
);
check('keyboard.php exposes the floor button', strpos($keyboard, "'setFloor'") !== false && strpos($keyboard, 'setminfloor_') !== false);
check('summary renders the floor line', strpos($admin, "agentSaleText('setFloor')") !== false || strpos($admin, "\$floor > 0") !== false);
check(
    'removeagent_ clears the floor and both markers',
    (static function () use ($admin): bool {
        $branch = branch_after($admin, "preg_match('/removeagent_(\\w+)/'", 2200);
        return strpos($branch, 'minperiodagent = 0') !== false
            && strpos($branch, "minperiodwarn = ''") !== false
            && strpos($branch, "minperiodcheck = ''") !== false;
    })()
);
$periodSet = branch_after($admin, "preg_match('/saleperiod_set_(none|daily|monthly)_(\\w+)/'", 2600);
check(
    'period change resets the floor markers',
    strpos($periodSet, 'minperiodwarn = ?') !== false
    && strpos($periodSet, 'minperiodcheck = ?') !== false
);
$capStepFloor = branch_after($admin, '$user[\'step\'] == "getsalecapagent"', 1800);
check('cap step rejects a cap below the floor', strpos($capStepFloor, "agentSaleText('floorAboveCap')") !== false);

echo "\n" . ($failures === 0 ? 'PASS' : "FAILURES: {$failures}") . "\n";
exit($failures === 0 ? 0 : 1);
