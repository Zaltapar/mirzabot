<?php
/**
 * Static regression checks for Task 7: deposit admin settings, permissions,
 * manual override, and balance history.
 *
 * These flows live inside admin.php's large procedural dispatcher and require a
 * live MySQL/Telegram environment, so the regression guard asserts their source
 * shape instead. Run from the repo root:
 *
 *   php tests/admin_deposit_settings_regression.php
 */

$root = dirname(__DIR__);
$admin = file_get_contents($root . '/admin.php');
$keyboard = file_get_contents($root . '/keyboard.php');
$admin = $admin === false ? '' : $admin;
$keyboard = $keyboard === false ? '' : $keyboard;

$failures = [];
function check(string $description, bool $condition, string $detail = ''): void
{
    global $failures;
    if ($condition) {
        echo "PASS: $description\n";
        return;
    }
    $failures[] = $description;
    echo "FAIL: $description" . ($detail !== '' ? " -- $detail" : '') . "\n";
}

function branch_segment(string $source, string $branchStart, int $window = 500): string
{
    $position = strpos($source, $branchStart);
    if ($position === false) {
        return '';
    }
    return substr($source, $position, $window);
}

function branch_has_admin_gate(string $source, string $branchStart, int $window = 500): bool
{
    $segment = branch_segment($source, $branchStart, $window);
    return strpos($segment, "\$adminrulecheck['rule'] == \"administrator\"") !== false
        || strpos($segment, "\$adminrulecheck['rule'] == 'administrator'") !== false;
}

echo "== deposit settings ==\n";
check('admin.php references the daily deposit limit setting', strpos($admin, 'dailydepositlimit') !== false);
check('admin.php references the wallet balance limit setting', strpos($admin, 'maxwalletbalance') !== false);
check('admin.php references the auto-confirm cap setting', strpos($admin, 'autoconfirmmax') !== false);
check(
    'admin.php validates wallet limit against the 32-bit maximum',
    strpos($admin, '2147483647') !== false && strpos($admin, 'maxwalletbalance') !== false
);
check('admin.php reuses normalize_amount_input', strpos($admin, 'normalize_amount_input') !== false);
check('admin.php reuses normalize_non_negative_amount', strpos($admin, 'normalize_non_negative_amount') !== false);
check('admin.php resolves group limits through resolve_group_limit', strpos($admin, 'resolve_group_limit') !== false);

echo "\n== manual credit permissions ==\n";
$creditBranches = [
    'addbalamceuser_ callback' => '} elseif (preg_match(\'/addbalamceuser_(\\w+)/\'',
    'addbalanceuser_ callback' => '} elseif (preg_match(\'/addbalanceuser_(\\w+)/\'',
    'addbalanceusercurrent step' => '} elseif ($user[\'step\'] == "addbalanceusercurrent"',
    'lowbalanceuser_ callback' => '} elseif (preg_match(\'/lowbalanceuser_(\\w+)/\'',
    'addbalanceuser step' => '} elseif ($user[\'step\'] == "addbalanceuser"',
    'addbalancemanual step' => '} elseif ($user[\'step\'] == "addbalancemanual"',
];
foreach ($creditBranches as $label => $branchStart) {
    check($label . ' is administrator-only', branch_has_admin_gate($admin, $branchStart));
    check($label . ' does not keep the Seller role', strpos(branch_segment($admin, $branchStart), '"Seller"') === false);
}

$manualCreditBranch = branch_segment($admin, '} elseif ($user[\'step\'] == "addbalancemanual"', 3000);
check(
    'manual payment credit claims the payment status atomically',
    strpos($manualCreditBranch, "SET payment_Status='paid', reconciled='manual'") !== false
    && strpos($manualCreditBranch, 'rowCount()') !== false
);
check(
    'manual payment credit writes a manual BalanceLog entry',
    strpos($manualCreditBranch, 'log_balance_change(') !== false
    && strpos($manualCreditBranch, "'manual'") !== false
);
check('manual payment credit records a price difference reason', strpos($manualCreditBranch, 'manualCreditDiff') !== false);
check('balance adjustments use addBalance', strpos($admin, 'addBalance(') !== false);
check('balance adjustments use deductBalance', strpos($admin, 'deductBalance(') !== false);

echo "\n== deposit override ==\n";
check('admin.php handles the override_deposit_ callback', strpos($admin, 'override_deposit_') !== false);
check('override requires an administrator', branch_has_admin_gate($admin, '} elseif (preg_match(\'/override_deposit_(\\w+)/\'', 700));
check('override asks for a reason through override_deposit_reason', strpos($admin, 'override_deposit_reason') !== false);
check('override calls credit_topup with allowLimitOverride', strpos($admin, 'credit_topup($id_order, true)') !== false);
check('override logs the manual_override source', strpos($admin, 'manual_override') !== false);
check('override understands held_limit payments', strpos($admin, 'held_limit') !== false);
check('order payments are routed to manual review instead of credit_topup', strpos($admin, 'overrideOrderManual') !== false);

echo "\n== balance history ==\n";
check('manage user exposes a balancelog_ button', strpos($admin, '"balancelog_"') !== false);
check('balance history reads the BalanceLog table', strpos($admin, 'BalanceLog') !== false);
check('balance history limits the query to the last 10 rows', strpos($admin, 'LIMIT 10') !== false);
check('balance history notes that routine order deductions are excluded', strpos($admin, 'balanceHistoryNote') !== false);

echo "\n== payment settings menu ==\n";
foreach (['dailydepositlimitaccount', 'maxwalletbalanceaccount', 'autoconfirmmaxaccount'] as $callback) {
    check("keyboard.php has the {$callback} button", strpos($keyboard, $callback) !== false);
}
check('keyboard.php builds the gateway menu from get_payment_gateways_config', strpos($keyboard, 'get_payment_gateways_config') !== false);
check('keyboard.php gateway menu keeps min/max keys', strpos($keyboard, 'min_key') !== false && strpos($keyboard, 'max_key') !== false);

echo "\n" . ($failures === [] ? 'PASS' : 'FAILURES: ' . count($failures)) . "\n";
exit($failures === [] ? 0 : 1);
