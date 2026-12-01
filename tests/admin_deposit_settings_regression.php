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
$fa = file_get_contents($root . '/lang/fa.php');
$en = file_get_contents($root . '/lang/en.php');
$admin = $admin === false ? '' : $admin;
$keyboard = $keyboard === false ? '' : $keyboard;
$fa = $fa === false ? '' : $fa;
$en = $en === false ? '' : $en;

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
$groupSaveBranch = branch_segment($admin, 'function admin_deposit_group_save', 900);
check(
    'allusers saves every role key explicitly',
    strpos($groupSaveBranch, "\$role === 'allusers'") !== false
    && strpos($groupSaveBranch, "['f', 'n', 'n2']") !== false
    && strpos($groupSaveBranch, '$values[$allRole] = $amount;') !== false
);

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

$manualCreditBranch = branch_segment($admin, '} elseif ($user[\'step\'] == "addbalancemanual"', 5000);
$manualAddBranch = branch_segment($admin, '} elseif ($user[\'step\'] == "addbalanceusercurrent"', 3500);
$manualDeductBranch = branch_segment($admin, '} elseif ($user[\'step\'] == "addbalanceuser"', 3500);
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
check(
    'manual add inserts a reconciled manual row',
    strpos($manualAddBranch, 'id_invoice,reconciled') !== false
    && strpos($manualAddBranch, '$reconciled = "manual";') !== false
);
check(
    'manual deduction inserts a reconciled manual row',
    strpos($manualDeductBranch, 'id_invoice,reconciled') !== false
    && strpos($manualDeductBranch, '$reconciled = "manual";') !== false
);
check(
    'manual credit row is protected by the 32-bit overflow guard',
    strpos($manualCreditBranch, '$before + $amount > 2147483647') !== false
);
check(
    'manual add row is protected by the 32-bit overflow guard',
    strpos($manualAddBranch, '$before + $amount > 2147483647') !== false
);
check('balance adjustments use addBalance', strpos($admin, 'addBalance(') !== false);
check('balance adjustments use deductBalance', strpos($admin, 'deductBalance(') !== false);

echo "\n== confirm payment delivery ==\n";
$confirmBranch = branch_segment($admin, '} elseif (preg_match(\'/Confirm_pay_(\\w+)/\'', 7000);
check(
    'DirectPayment is wrapped in try/catch',
    strpos($confirmBranch, 'try {') !== false
    && strpos($confirmBranch, 'DirectPayment($order_id)') !== false
    && strpos($confirmBranch, 'catch (Throwable $directPaymentError)') !== false
);
check(
    'held or failed delivery is gated before the approved message',
    strpos($confirmBranch, '$deliveredOk = ($directPaymentResult[\'ok\'] ?? false) && $reconciledState !== \'held_limit\';') !== false
    && strpos($confirmBranch, 'if (!$deliveredOk)') !== false
    && strpos($confirmBranch, 'paymentHeldReview') !== false
    && strpos($confirmBranch, 'paymentFailedReview') !== false
);
$failedGatePos = strpos($confirmBranch, 'if (!$deliveredOk)');
$approvedPos = strpos($confirmBranch, 'paymentApproved');
check(
    'approved report only runs after the held/failed gate',
    $failedGatePos !== false && $approvedPos !== false && $failedGatePos < $approvedPos
);
check(
    'cashback runs only for successful non-held deliveries',
    strpos($confirmBranch, 'if ($deliveredOk && $pricecashback != "0"') !== false
    && strpos($confirmBranch, 'mirzaPaymentWasRefunded($order_id)') !== false
);
check(
    'confirm flow has no catch-and-compensate credit',
    strpos($confirmBranch, 'addBalance($Payment_report[\'id_user\'], intval($Payment_report[\'price\']))') === false
);

echo "\n== deposit override ==\n";
check('admin.php handles the override_deposit_ callback', strpos($admin, 'override_deposit_') !== false);
check('override requires an administrator', branch_has_admin_gate($admin, '} elseif (preg_match(\'/override_deposit_(\\w+)/\'', 700));
check('override asks for a reason through override_deposit_reason', strpos($admin, 'override_deposit_reason') !== false);
check('override calls credit_topup with allowLimitOverride', strpos($admin, 'credit_topup($id_order, true)') !== false);
check('override logs the manual_override source', strpos($admin, 'manual_override') !== false);
check('override understands held_limit payments', strpos($admin, 'held_limit') !== false);
check('order payments are routed to manual review instead of credit_topup', strpos($admin, 'overrideOrderManual') !== false);
$recoverableHelper = branch_segment($admin, 'function admin_deposit_override_recoverable', 1800);
$manualMethodHelper = branch_segment($admin, 'function admin_deposit_is_manual_method', 500);
check(
    'override helper rejects manual balance methods',
    strpos($recoverableHelper, 'admin_deposit_is_manual_method') !== false
    && strpos($manualMethodHelper, "add balance by admin") !== false
    && strpos($manualMethodHelper, "low balance by admin") !== false
);
check(
    'override helper accepts held_limit and non-terminal statuses',
    strpos($recoverableHelper, "=== 'held_limit'") !== false
    && strpos($recoverableHelper, "['unpaid', 'waiting']") !== false
);
check(
    'override helper rejects settled and refunded rows',
    strpos($recoverableHelper, "['delivered', 'manual', 'refunded', 'orphan']") !== false
    && strpos($recoverableHelper, 'refunded_at') !== false
);
$overrideBranch = branch_segment($admin, '} elseif (preg_match(\'/override_deposit_(\\w+)/\'', 5000);
check(
    'override callback enforces the recoverable-payment helper',
    substr_count($overrideBranch, 'admin_deposit_override_recoverable($Payment_report)') >= 1
);
check(
    'override button is only shown for recoverable payments',
    strpos(branch_segment($admin, '} elseif (preg_match(\'/viewpaymentuser_(\\w+)/\'', 1200), 'admin_deposit_override_recoverable($paymentUser)') !== false
);
check(
    'order manual-review route no longer points at Confirm_pay_',
    strpos($overrideBranch, 'Confirm_pay_') === false
);

echo "\n== balance history ==\n";
check('manage user exposes a balancelog_ button', strpos($admin, '"balancelog_"') !== false);
check('balance history reads the BalanceLog table', strpos($admin, 'BalanceLog') !== false);
check('balance history limits the query to the last 10 rows', strpos($admin, 'LIMIT 10') !== false);
check('balance history notes that routine order deductions are excluded', strpos($admin, 'balanceHistoryNote') !== false);
check(
    'balance history caveat is appended outside the non-empty branch',
    preg_match('/^    \$historyText \.= "\\\\n" \. depositSettingsText\(\'balanceHistoryNote\'\);/m', $admin) === 1
);
$faTitle = preg_match('/\'balanceHistoryTitle\'\s*=>\s*"([^"]*)"/', $fa, $faTitleMatch) === 1 ? $faTitleMatch[1] : '';
$enTitle = preg_match('/\'balanceHistoryTitle\'\s*=>\s*"([^"]*)"/', $en, $enTitleMatch) === 1 ? $enTitleMatch[1] : '';
check(
    'balance history title is plain text, not HTML markup',
    $faTitle !== '' && $enTitle !== ''
    && strpos($faTitle, '<b>') === false && strpos($faTitle, '<code>') === false
    && strpos($enTitle, '<b>') === false && strpos($enTitle, '<code>') === false
);

echo "\n== payment settings menu ==\n";
foreach (['dailydepositlimitaccount', 'maxwalletbalanceaccount', 'autoconfirmmaxaccount'] as $callback) {
    check("keyboard.php has the {$callback} button", strpos($keyboard, $callback) !== false);
}
check('keyboard.php builds the gateway menu from get_payment_gateways_config', strpos($keyboard, 'get_payment_gateways_config') !== false);
check('keyboard.php gateway menu keeps min/max keys', strpos($keyboard, 'min_key') !== false && strpos($keyboard, 'max_key') !== false);
$depositLabelsHelper = branch_segment($keyboard, 'function depositSettingsLabels', 700);
check(
    'deposit translations always merge per-key English defaults',
    strpos($depositLabelsHelper, "array_replace(\$english['Admin']['depositSettings'] ?? [], \$labels)") !== false
    && strpos($depositLabelsHelper, "if (!isset(\$labels['dailyLimit']))") === false
);

echo "\n" . ($failures === [] ? 'PASS' : 'FAILURES: ' . count($failures)) . "\n";
exit($failures === [] ? 0 : 1);
