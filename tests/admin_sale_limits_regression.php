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
 * True when a single source line contains both needles. Admin callbacks are
 * one-line elseif conditions, so the administrator guard must sit on the same
 * line as the callback pattern.
 */
function line_has_both(string $source, string $first, string $second): bool
{
    foreach (explode("\n", $source) as $line) {
        if (strpos($line, $first) !== false && strpos($line, $second) !== false) {
            return true;
        }
    }
    return false;
}

echo "== admin callbacks and buttons ==\n";

foreach (['agentsale_', 'setminsale_', 'setmaxsale_', 'saleperiod_', 'setsalecap_', 'agentsalestats_'] as $callback) {
    check("admin.php contains {$callback}", strpos($admin, $callback) !== false);
}

check(
    'manageuser keyboard adds agentsale_ for both representative roles',
    strpos($admin, "\"agentsale_\" . \$id_user") !== false
    && preg_match('/in_array\(\$user\[\'agent\'\],\s*\[\s*\'n\'\s*,\s*\'n2\'\s*\],\s*true\)/', $admin) === 1
);

check(
    'manageuser text appends the representative sale summary',
    strpos($admin, 'agent_sale_limits_get($id_user, $pdo)') !== false
);

echo "\n== FSM steps and validation ==\n";

foreach (['getminsaleagent', 'getmaxsaleagent', 'getsalecapagent'] as $step) {
    check("admin.php contains {$step} step", strpos($admin, $step) !== false);
}

check(
    'min handler normalizes the amount',
    substr_count($admin, 'normalize_non_negative_amount($text)') >= 3,
    'expected normalization in min, max and cap handlers'
);
check(
    'min/max cross validation rejects max below min',
    strpos($admin, 'maxBelowMin') !== false
);
check(
    'cap validation rejects caps below current period sales',
    strpos($admin, 'capBelowCurrent') !== false
);
check(
    'period handler persists saleperiodagent',
    strpos($admin, '"saleperiodagent"') !== false || strpos($admin, "'saleperiodagent'") !== false
);
check(
    'cap handler persists salecapagent',
    strpos($admin, '"salecapagent"') !== false || strpos($admin, "'salecapagent'") !== false
);
check(
    'admin summary helper renders current sales and remaining cap',
    strpos($admin, 'admin_agent_sale_summary') !== false
    && substr_count($admin, 'admin_agent_sale_summary(') >= 3
);
check(
    'phase-2 enforcement note is present',
    strpos($fa, 'اعمال در ربات فروش: فاز بعد') !== false
);

echo "\n== administrator-only handlers ==\n";

$guarded = [
    'agentsale_',
    'setminsale_',
    'setmaxsale_',
    'saleperiod_',
    'saleperiod_set_',
    'setsalecap_',
    'agentsalestats_',
    'getminsaleagent',
    'getmaxsaleagent',
    'getsalecapagent',
];
foreach ($guarded as $handler) {
    check(
        "{$handler} is gated by administrator",
        line_has_both($admin, $handler, '$adminrulecheck[\'rule\'] == "administrator"'),
        'guard must be on the same elseif line'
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

echo "\n" . ($failures === 0 ? 'PASS' : "FAILURES: {$failures}") . "\n";
exit($failures === 0 ? 0 : 1);
