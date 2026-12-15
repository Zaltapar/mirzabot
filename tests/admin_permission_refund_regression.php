<?php
/**
 * Static regression guards for admin destructive-callback permissions, the
 * remove-service-and-refund flow, the typebalanceall callback typo, and
 * main-bot filtering of agent Payment_report rows.
 *
 * These branches live inside admin.php's procedural dispatcher and need a live
 * MySQL/Telegram/panel environment, so the guards assert source shape instead.
 * Run from the repo root:
 *
 *   php tests/admin_permission_refund_regression.php
 */

$root = dirname(__DIR__);
$admin = file_get_contents($root . '/admin.php');
$functions = file_get_contents($root . '/function.php');
$functions = $functions === false ? '' : $functions;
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

function segment_after(string $source, string $needle, int $window = 600): string
{
    $position = strpos($source, $needle);
    if ($position === false) {
        return '';
    }
    return substr($source, $position, $window);
}

function segment_between(string $source, string $startNeedle, string $endNeedle, int $limit = 12000): string
{
    $start = strpos($source, $startNeedle);
    if ($start === false) {
        return '';
    }
    $end = strpos($source, $endNeedle, $start);
    if ($end === false) {
        return substr($source, $start, $limit);
    }
    return substr($source, $start, $end - $start);
}

function branch_is_admin_only(string $source, string $branchStart): bool
{
    $segment = segment_after($source, $branchStart, 700);
    $bracePos = strpos($segment, '{');
    $header = $bracePos === false ? $segment : substr($segment, 0, $bracePos + 1);
    return strpos($header, "\$adminrulecheck['rule'] == \"administrator\"") !== false
        || strpos($header, "\$adminrulecheck['rule'] == 'administrator'") !== false;
}

echo "== destructive manage-user callbacks are administrator-only ==\n";
$destructiveBranches = [
    'ban/block user list callback' => '} elseif ((preg_match(\'/banuserlist_(\\w+)/\'',
    'block confirmation callback' => '} elseif ((preg_match(\'/acceptblock_(\\w+)/\'',
    'verify user callback' => '} elseif (preg_match(\'/verify_(\\w+)/\'',
    'unverify user callback' => '} elseif (preg_match(\'/unverify-(\\w+)/\'',
    'remove service callback' => '} elseif (preg_match(\'/removeservice-(.*)/\'',
    'remove service and refund callback' => '} elseif (preg_match(\'/removeserviceandback-(\\w+)/\'',
    'enable config queue callback' => 'elseif (preg_match(\'/activeconfig-(\\w+)/\'',
    'disable config queue callback' => '} elseif (preg_match(\'/disableconfig-(\\w+)/\'',
    'admin account status prompt callback' => '} elseif (preg_match(\'/changestatusadmin_(\\w+)/\'',
    'admin account status confirmation callback' => '} elseif (preg_match(\'/confirmaccountdisableadmin_(\\w+)/\'',
    'delete service confirmation callback' => '} elseif (preg_match(\'/removefull-(.*)/\'',
    'delete service final callback' => '} elseif (preg_match(\'/confirmremovefulls-(.*)/\'',
];
foreach ($destructiveBranches as $label => $branchStart) {
    check($label . ' is administrator-only', branch_is_admin_only($admin, $branchStart));
}

echo "\n== manage-user keyboard hides administrator-only actions ==\n";
$manageRowsStart = strpos($admin, '$manageUserRows = [];');
$manageRows = $manageRowsStart === false ? '' : substr($admin, $manageRowsStart, 5000);
check('manage-user keyboard rows block located', $manageRows !== '');

foreach ([
    'ban user button' => 'banuserlist_',
    'verify user button' => 'verify_',
    'disable account button' => 'disableconfig-',
] as $label => $needle) {
    $needlePos = strpos($manageRows, $needle);
    $adminIfPos = $needlePos === false ? false : strrpos(substr($manageRows, 0, $needlePos), "if (\$adminrulecheck['rule'] === 'administrator')");
    check(
        $label . ' is inside an administrator conditional',
        $needlePos !== false && $adminIfPos !== false && ($needlePos - $adminIfPos) < 400
    );
}

foreach ([
    'refresh info action' => 'updateinfouser_',
    'view orders action' => 'vieworderuser_',
    'send message action' => 'sendmessageuser_',
    'view payments action' => 'viewpaymentuser_',
] as $label => $needle) {
    check('safe ' . $label . ' remains available', strpos($manageRows, $needle) !== false);
}

$invoiceRemovePos = strpos($admin, '"removeservice-" . $OrderUser[\'id_invoice\']');
$invoiceRemoveBefore = $invoiceRemovePos === false ? '' : substr($admin, max(0, $invoiceRemovePos - 500), 500);
check(
    'invoice remove-service buttons are inside an administrator conditional',
    $invoiceRemovePos !== false
    && strpos($invoiceRemoveBefore, "if (\$adminrulecheck['rule'] === 'administrator')") !== false
);
$invoiceFullPos = strpos($admin, '"removefull-" . $OrderUser[\'id_invoice\']');
$invoiceFullBefore = $invoiceFullPos === false ? '' : substr($admin, max(0, $invoiceFullPos - 700), 700);
check(
    'invoice delete-full button is inside an administrator conditional',
    $invoiceFullPos !== false
    && strpos($invoiceFullBefore, "if (\$adminrulecheck['rule'] === 'administrator')") !== false
);

echo "\n== remove-service-and-refund is paid-only and single-claim ==\n";
$refundBranch = segment_between(
    $admin,
    "} elseif (preg_match('/removeserviceandback-(\\w+)/'",
    '} elseif ($datain == "discountcode_create"'
);
check('remove-service-and-refund branch located', $refundBranch !== '');
check(
    'refund branch rejects unpaid and already-removed invoices',
    strpos($refundBranch, '$refundableInvoiceStatuses = [\'active\', \'end_of_time\', \'end_of_volume\', \'sendedwarn\', \'send_on_hold\', \'disablebyadmin\']') !== false
    && strpos($refundBranch, '!in_array($invoiceStatus, $refundableInvoiceStatuses, true)') !== false
);
check(
    'missing panel user returns before removal or refund',
    ($userNotFoundPos = strpos($refundBranch, "textbotlang['users']['status']['userNotFound']")) !== false
    && ($userNotFoundReturnPos = strpos($refundBranch, 'return;', $userNotFoundPos)) !== false
    && $userNotFoundReturnPos < strpos($refundBranch, '$ManagePanel->RemoveUser(')
);
check(
    'unsuccessful panel response returns before removal or refund',
    ($unsuccessfulPos = strpos($refundBranch, '($DataUserOut[\'status\'] ?? \'\') == "Unsuccessful"')) !== false
    && ($unsuccessfulReturnPos = strpos($refundBranch, 'return;', $unsuccessfulPos)) !== false
);
check(
    'invalid/negative invoice prices are rejected before removal or refund',
    strpos($refundBranch, '$refundAmount = normalize_non_negative_amount($info_product[\'price_product\'] ?? null);') !== false
    && strpos($refundBranch, 'if ($refundAmount === null)') !== false
);
$beginTxPos = strpos($refundBranch, '$pdo->beginTransaction();');
$claimPos = strpos($refundBranch, '$claim = $pdo->prepare("UPDATE invoice SET Status = \'removebyadmin\'');
$claimRowCountPos = strpos($refundBranch, '$claim->rowCount() !== 1', $claimPos === false ? 0 : $claimPos);
$removeResultPos = strpos($refundBranch, '$removeResult = $ManagePanel->RemoveUser(');
$addBalancePos = strpos($refundBranch, 'addBalance(');
check(
    'invoice status is claimed atomically inside the refund transaction before removal/refund',
    $beginTxPos !== false
    && $claimPos !== false
    && $beginTxPos < $claimPos
    && $claimPos < $removeResultPos
    && $claimPos < $addBalancePos
    && strpos(substr($refundBranch, $claimPos, 400), "Status IN ('active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold', 'disablebyadmin')") !== false
    && $claimRowCountPos !== false
    && $claimRowCountPos < $addBalancePos
);
check(
    'failed panel removal rolls back the claimed invoice status',
    $removeResultPos !== false
    && ($removeReturnPos = strpos($refundBranch, 'return;', $removeResultPos)) !== false
    && ($removeRollbackPos = strpos($refundBranch, '$pdo->rollBack();', $removeResultPos)) !== false
    && $removeRollbackPos < $removeReturnPos
);
check(
    'refund uses addBalance and log_balance_change helpers',
    $addBalancePos !== false
    && strpos($refundBranch, 'log_balance_change(') !== false
    && strpos($refundBranch, 'update("user", "Balance"') === false
);

echo "\n== typebalanceall callback and whitelist ==\n";
check(
    'user-group N button uses typebalanceall_n',
    strpos($admin, "'callback_data' => 'typebalanceall_n'") !== false
    && strpos($admin, 'typebalanceall_nl') === false
);
$typeBalanceBranch = segment_after($admin, "} elseif (preg_match('/typebalanceall_(\\w+)/'", 900);
check(
    'legacy nl value is normalized to n',
    strpos($typeBalanceBranch, "\$typeagent === 'nl'") !== false
    && strpos($typeBalanceBranch, "\$typeagent = 'n';") !== false
);
check(
    'agent type is whitelisted to f/n/n2/all and invalid values return',
    strpos($typeBalanceBranch, "in_array(\$typeagent, ['f', 'n', 'n2', 'all'], true)") !== false
    && strpos($typeBalanceBranch, 'return;') !== false
);

echo "\n== agent-bot Payment_report rows are excluded from main-bot admin flows ==\n";
check(
    'main-bot payment helper exists (R2 single copy in function.php, absent from admin.php) and checks bottype',
    substr_count($functions, 'function admin_payment_is_main_bot(array $payment): bool') === 1
    && strpos($admin, 'function admin_payment_is_main_bot(') === false
    && strpos($functions, "trim((string) (\$payment['bottype'] ?? '')) === ''") !== false
);
check(
    'override recoverability rejects agent-bot rows',
    strpos(segment_after($admin, 'function admin_deposit_override_recoverable', 500), 'admin_payment_is_main_bot($payment)') !== false
);
check(
    'refundability rejects agent-bot rows',
    strpos(segment_after($admin, 'function admin_payment_refundable', 500), 'admin_payment_is_main_bot($payment)') !== false
);
check(
    'viewpaymentuser query filters agent-bot rows',
    strpos(segment_after($admin, "} elseif (preg_match('/viewpaymentuser_(\\w+)/'", 500), "WHERE id_user = ? AND (bottype IS NULL OR bottype = '')") !== false
);
check(
    'pending receipt list filters agent-bot rows',
    strpos(segment_after($admin, "\$text == \$textbotlang['keyboard']['pendingReceipts']", 500), "payment_Status = 'waiting' AND (bottype IS NULL OR bottype = '')") !== false
);
check(
    'bulk pending-receipt rejection filters agent-bot rows',
    strpos(segment_after($admin, '} elseif ($datain == "removeresid") {', 600), "payment_Status = 'waiting' AND (bottype IS NULL OR bottype = '')") !== false
);
check(
    'single receipt deletion filters agent-bot rows',
    strpos(segment_after($admin, "} elseif (preg_match('/removeresid_(\\w+)/'", 400), "id_order = :id_order AND (bottype IS NULL OR bottype = '')") !== false
);
check(
    'payment method statistics filter agent-bot rows',
    strpos(segment_after($admin, '$sqlsum = "SELECT SUM(price) AS sumpay', 400), "payment_Status = 'paid' AND (bottype IS NULL OR bottype = '')") !== false
);
check(
    'manual payment credit claim filters agent-bot rows (R2 single copy in function.php)',
    strpos(segment_after($functions, 'function admin_manual_payment_credit', 2500), "AND (bottype IS NULL OR bottype = '')") !== false
);
check(
    'held-order refund claim filters agent-bot rows',
    strpos(segment_after($admin, "} elseif (preg_match('/refund_held_order_(\\w+)/'", 3000), "AND (bottype IS NULL OR bottype = '')") !== false
);

if ($failures) {
    fwrite(STDERR, "\n" . count($failures) . " regression check(s) FAILED.\n");
    exit(1);
}
echo "\nAll regression checks passed.\n";
exit(0);
