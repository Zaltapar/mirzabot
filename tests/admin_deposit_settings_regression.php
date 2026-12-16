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
$sharedFunctions = file_get_contents($root . '/function.php');
$sharedFunctions = $sharedFunctions === false ? '' : $sharedFunctions;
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
check(
    'minbalancecart uses role picker flow (not scalar save)',
    strpos($admin, "depositSettingsRoleKeyboard('minbalancecart')") !== false
    && strpos($admin, "depositrole_(dailydepositlimit|maxwalletbalance|minbalancecart)") !== false
);
check(
    'deposit_limit_amount accepts minbalancecart and saves via admin_deposit_group_save',
    strpos($admin, "['dailydepositlimit', 'maxwalletbalance', 'minbalancecart']") !== false
    && strpos($admin, "admin_deposit_group_save(\$settingName, \$role, \$amount);") !== false
);
check(
    'old scalar getmaincart minbalancecart step is removed',
    strpos($admin, "step(\"getmaincart\"") === false
    && strpos($admin, "step('getmaincart'") === false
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

$manualCreditBranch = branch_segment($admin, '} elseif ($user[\'step\'] == "addbalancemanual"', 2500);
$manualReasonBranch = branch_segment($admin, '} elseif ($user[\'step\'] == "manual_balance_reason"', 12000);
$manualAddBranch = branch_segment($admin, '} elseif ($user[\'step\'] == "addbalanceusercurrent"', 1800);
$manualDeductBranch = branch_segment($admin, '} elseif ($user[\'step\'] == "addbalanceuser"', 1800);
$manualAddHelper = branch_segment($sharedFunctions, 'function admin_manual_balance_add', 3500);
$manualDeductHelper = branch_segment($sharedFunctions, 'function admin_manual_balance_deduct', 3500);
$manualCreditHelper = branch_segment($sharedFunctions, 'function admin_manual_payment_credit', 6000);
check(
    'manual payment credit asks for a mandatory reason before applying',
    strpos($manualCreditBranch, "manualReasonPrompt") !== false
    && strpos($manualCreditBranch, "step('manual_balance_reason'") !== false
    && strpos($manualCreditBranch, 'log_balance_change(') === false
);
check(
    'direct balance add asks for a mandatory reason before applying',
    strpos($manualAddBranch, 'manualReasonPrompt') !== false
    && strpos($manualAddBranch, "step('manual_balance_reason'") !== false
);
check(
    'direct balance deduction asks for a mandatory reason before applying',
    strpos($manualDeductBranch, 'manualReasonPrompt') !== false
    && strpos($manualDeductBranch, "step('manual_balance_reason'") !== false
);
check(
    'manual reason step rejects empty input',
    strpos($manualReasonBranch, '$reason === \'\'') !== false
    && strpos($manualReasonBranch, "manualReasonRequired") !== false
);
check(
    'manual reason step applies add, deduct, and payment actions',
    strpos($manualReasonBranch, 'admin_manual_balance_add(') !== false
    && strpos($manualReasonBranch, 'admin_manual_balance_deduct(') !== false
    && strpos($manualReasonBranch, 'admin_manual_payment_credit(') !== false
);
check(
    'manual payment credit claims the payment status atomically',
    strpos($manualCreditHelper, "SET payment_Status='paid', reconciled='manual'") !== false
    && strpos($manualCreditHelper, 'rowCount()') !== false
);
check(
    'manual payment credit refuses delivered, refunded, or orphaned rows',
    strpos($manualCreditHelper, "(reconciled IS NULL OR reconciled = '' OR reconciled = 'held_limit')") !== false
    && strpos($manualCreditHelper, 'refunded_at') !== false
);
check(
    'manual payment credit writes a manual BalanceLog entry with the reason',
    strpos($manualCreditHelper, 'log_balance_change(') !== false
    && strpos($manualCreditHelper, "'manual'") !== false
    && strpos($manualCreditHelper, '$reason') !== false
);
check('manual payment credit records a price difference reason', strpos($manualReasonBranch, 'manualCreditDiff') !== false);
check(
    'manual add inserts a reconciled manual row',
    strpos($manualAddHelper, 'id_invoice,reconciled') !== false
    && strpos($manualAddHelper, "'manual'") !== false
);
check(
    'manual deduction inserts a reconciled manual row',
    strpos($manualDeductHelper, 'id_invoice,reconciled') !== false
    && strpos($manualDeductHelper, "'manual'") !== false
);
check(
    'manual credit row is protected by the 32-bit overflow guard',
    strpos($manualCreditHelper, '$before + $amount > 2147483647') !== false
);
check(
    'manual add row is protected by the 32-bit overflow guard',
    strpos($manualAddHelper, '$before + $amount > 2147483647') !== false
);
$manualGatePos = strpos($manualCreditHelper, 'receipt_paid_gate(');
$manualClaimNeedlePos = strpos($manualCreditHelper, "SET payment_Status='paid', reconciled='manual'");
$manualClaimRowCountPos = strpos($manualCreditHelper, 'rowCount() !== 1');
$manualRecordPos = strpos($manualCreditHelper, 'receipt_record_override(');
check(
    'manual payment credit gates duplicates before the claim UPDATE',
    strpos($manualCreditHelper, '$allowDuplicateOverride') !== false
    && strpos($manualCreditHelper, "'code' => 'duplicate'") !== false
    && $manualGatePos !== false && $manualClaimNeedlePos !== false && $manualGatePos < $manualClaimNeedlePos
);
check(
    'manual payment credit records override only after the claim rowCount check',
    $manualRecordPos !== false && $manualClaimRowCountPos !== false && $manualRecordPos > $manualClaimRowCountPos
    && strpos($manualCreditHelper, "receipt_record_override(\$paymentId, \$actorId, '', true)") !== false
);
check(
    'reason step carries manual_duplicate_override under the receipt lock to manual credit',
    strpos($manualReasonBranch, 'manual_duplicate_override') !== false
    && strpos($manualReasonBranch, '$allowDup') !== false
    && strpos($manualReasonBranch, 'admin_manual_payment_credit($paymentId, $amount, $logReason, (string) $from_id, $allowDup)') !== false
    && strpos($manualReasonBranch, "receipt_lock_acquire('mirza_receipt_gate', 5)") !== false
    && strpos($manualReasonBranch, "receipt_lock_release('mirza_receipt_gate')") !== false
);
check(
    'reason step handles the duplicate code with the credit override button',
    strpos($manualReasonBranch, "=== 'duplicate'") !== false
    && strpos($manualReasonBranch, 'duplicateCreditBtn') !== false
    && strpos($manualReasonBranch, 'dup_override_credit_') !== false
);
check(
    'amount step copies order-bound duplicate_credit_override into context and clears the marker',
    strpos($manualCreditBranch, "'manual_duplicate_override' =>") !== false
    && strpos($manualCreditBranch, "'duplicate_credit_override:' . (\$id_order ?? '')") !== false
    && strpos($manualCreditBranch, "'duplicate_credit_override'") === false
    && strpos($manualCreditBranch, 'update("user", "Processing_value_one", "none"') !== false
);
$addBalanceManualBranch = branch_segment($admin, '} elseif (preg_match(\'/addbalamceuser_(\\w+)/\'', 4000);
$addBalanceGatePos = strpos($addBalanceManualBranch, 'receipt_paid_gate(');
$addBalanceStepPos = strpos($addBalanceManualBranch, "step('addbalancemanual'");
check(
    'addbalamceuser_ duplicate pre-check runs before the manual amount step',
    $addBalanceGatePos !== false && $addBalanceStepPos !== false && $addBalanceGatePos < $addBalanceStepPos
    && strpos($addBalanceManualBranch, 'dup_override_credit_') !== false
    && strpos($addBalanceManualBranch, 'duplicateCreditBtn') !== false
    && strpos($addBalanceManualBranch, 'reject_pay_') !== false
);
check(
    'fa and en define duplicateCreditBtn',
    preg_match("/'duplicateCreditBtn'\\s*=>/", $fa) === 1 && preg_match("/'duplicateCreditBtn'\\s*=>/", $en) === 1
);
check('balance adjustments use addBalance', strpos($admin, 'addBalance(') !== false);
check('balance adjustments use deductBalance', strpos($admin, 'deductBalance(') !== false);
check(
    'manual add and deduct buttons are administrator-only in manageuser',
    preg_match('/if \(\$adminrulecheck\[\'rule\'\] === \'administrator\'\) \{\s*\$keyboardmanage\[\'inline_keyboard\'\]\[\] = \[\s*\[\'text\' => \$textbotlang\[\'Admin\'\]\[\'manageUser\'\]\[\'addBalanceUser\'\]/s', $admin) === 1
);

echo "\n== confirm payment delivery ==\n";
$confirmStart = strpos($admin, '} elseif (preg_match(\'/Confirm_pay_(\\w+)/\'');
$confirmEnd = $confirmStart === false ? false : strpos($admin, "preg_match('/reject_pay_(\\w+)/'", $confirmStart);
$confirmBranch = ($confirmStart !== false && $confirmEnd !== false) ? substr($admin, $confirmStart, $confirmEnd - $confirmStart) : '';
check(
    'DirectPayment is wrapped in try/catch',
    strpos($confirmBranch, 'catch (Throwable $directPaymentError)') !== false
    && strpos($confirmBranch, 'DirectPayment($order_id)') !== false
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
check(
    'Confirm_pay_ uses the tightened claimPaymentPaid predicate',
    strpos($confirmBranch, 'claimPaymentPaid($order_id)') !== false
    && strpos($confirmBranch, "payment_Status NOT IN ('paid', 'reject')") === false
    && strpos($confirmBranch, 'refunded_at') !== false
);
check(
    'Confirm_pay_ refuses refunded and expired rows before delivery',
    strpos($confirmBranch, "['paid', 'reject', 'rejected', 'expire']") !== false
);
$confirmLockPos = strpos($confirmBranch, 'receipt_lock_acquire(');
$confirmGatePos = strpos($confirmBranch, "receipt_paid_gate(\$order_id, false, '')");
$confirmClaimPos = strpos($confirmBranch, 'claimPaymentPaid($order_id)');
$confirmDirectPos = strpos($confirmBranch, 'DirectPayment($order_id)');
$confirmFinallyPos = strpos($confirmBranch, 'finally');
$confirmReleasePos = strpos($confirmBranch, 'receipt_lock_release(');
check(
    'Confirm_pay_ acquires lock before gate before claim before DirectPayment',
    $confirmLockPos !== false && $confirmGatePos !== false && $confirmClaimPos !== false && $confirmDirectPos !== false
    && $confirmLockPos < $confirmGatePos && $confirmGatePos < $confirmClaimPos && $confirmClaimPos < $confirmDirectPos
);
check(
    'Confirm_pay_ releases lock inside finally',
    $confirmFinallyPos !== false && $confirmReleasePos !== false && $confirmFinallyPos < $confirmReleasePos
    && strpos($confirmBranch, "receipt_lock_acquire('mirza_receipt_gate', 5)") !== false
    && strpos($confirmBranch, "receipt_lock_release('mirza_receipt_gate')") !== false
);
check(
    'Confirm_pay_ blocked path warns with override and reject buttons',
    strpos($confirmBranch, 'duplicateOverrideAlert') !== false
    && strpos($confirmBranch, "receipt_render_duplicate_warning(\$receiptGate['match'])") !== false
    && strpos($confirmBranch, 'receipt_send_prior_preview($from_id,') !== false
    && strpos($confirmBranch, '"dup_override_" . $order_id') !== false
    && strpos($confirmBranch, 'duplicateOverrideBtn') !== false
    && strpos($confirmBranch, '"reject_pay_" . $order_id') !== false
);
$limitedRoleStart = strpos($admin, '$limitedRoleCallbackPrefixes');
$limitedRoleSegment = '';
if ($limitedRoleStart !== false) {
    $limitedRoleEnd = strpos($admin, '];', $limitedRoleStart);
    $limitedRoleSegment = $limitedRoleEnd === false ? '' : substr($admin, $limitedRoleStart, $limitedRoleEnd - $limitedRoleStart);
}
check(
    'limited role allowlist admits dup_override_ prefix',
    strpos($limitedRoleSegment, '"dup_override_"') !== false
);
$dupOverrideNeedle = "preg_match('/^dup_override_(\\w+)\$/'";
$dupOverrideStart = strpos($admin, $dupOverrideNeedle);
$dupOverrideEnd = ($dupOverrideStart !== false && $confirmStart !== false && $confirmStart > $dupOverrideStart) ? $confirmStart : false;
$dupOverrideBranch = ($dupOverrideStart !== false && $dupOverrideEnd !== false) ? substr($admin, $dupOverrideStart, $dupOverrideEnd - $dupOverrideStart) : '';
check(
    'dup_override_ confirm branch is anchored and positioned before Confirm_pay_',
    $dupOverrideBranch !== '' && $dupOverrideStart < $confirmStart
    && strpos($dupOverrideBranch, "preg_match('/Confirm_pay_(\\w+)/'") === false
);
check(
    'dup_override_ confirm branch allows administrator or Seller',
    strpos($dupOverrideBranch, '$adminrulecheck[\'rule\'] == "administrator"') !== false
    && strpos($dupOverrideBranch, '$adminrulecheck[\'rule\'] == "Seller"') !== false
);
$dupGatePos = strpos($dupOverrideBranch, "receipt_paid_gate(\$order_id, true, '')");
$dupRecordPos = strpos($dupOverrideBranch, "receipt_record_override(\$order_id, (string)\$from_id, '', true)");
$dupDirectPos = strpos($dupOverrideBranch, "DirectPayment(\$order_id, 'images.jpg', true)");
$dupLockPos = strpos($dupOverrideBranch, 'receipt_lock_acquire(');
$dupFinallyPos = strpos($dupOverrideBranch, 'finally');
$dupReleasePos = strpos($dupOverrideBranch, 'receipt_lock_release(');
check(
    'dup_override_ locks, gates with override, records override before authorized DirectPayment',
    $dupLockPos !== false && $dupGatePos !== false && $dupRecordPos !== false && $dupDirectPos !== false
    && $dupLockPos < $dupGatePos && $dupGatePos < $dupRecordPos && $dupRecordPos < $dupDirectPos
    && $dupFinallyPos !== false && $dupReleasePos !== false && $dupFinallyPos < $dupReleasePos
);
check(
    'dup_override_ claims before recording override',
    strpos($dupOverrideBranch, 'claimPaymentPaid($order_id)') !== false
    && strpos($dupOverrideBranch, 'claimPaymentPaid($order_id)') < $dupRecordPos
);
$dupCreditNeedle = "preg_match('/^dup_override_credit_(\\w+)\$/'";
$dupCreditStart = strpos($admin, $dupCreditNeedle);
$dupCreditEnd = ($dupCreditStart !== false && $dupOverrideStart !== false && $dupOverrideStart > $dupCreditStart) ? $dupOverrideStart : false;
$dupCreditBranch = ($dupCreditStart !== false && $dupCreditEnd !== false) ? substr($admin, $dupCreditStart, $dupCreditEnd - $dupCreditStart) : '';
check(
    'dup_override_credit_ branch is positioned before generic dup_override_ and Confirm_pay_',
    $dupCreditStart !== false && $dupOverrideStart !== false && $confirmStart !== false
    && $dupCreditStart < $dupOverrideStart && $dupOverrideStart < $confirmStart
);
check(
    'dup_override_credit_ branch is administrator-only without Seller',
    strpos($dupCreditBranch, '$adminrulecheck[\'rule\'] == "administrator"') !== false
    && strpos($dupCreditBranch, '"Seller"') === false
);
check(
    'generic dup_override_ branch keeps Seller eligibility',
    strpos($dupOverrideBranch, '"Seller"') !== false
);
check(
    'dup_override_credit_ continues the manual amount flow with the order-bound override marker',
    strpos($dupCreditBranch, "\"duplicate_credit_override:\" . \$order_id") !== false
    && strpos($dupCreditBranch, "\"duplicate_credit_override\"") === false
    && strpos($dupCreditBranch, "step('addbalancemanual'") !== false
);
// Final-review fix 4: non-administrator credit refusal before generic dup_override_.
$dupCreditRefusalNeedle = "preg_match('/^dup_override_credit_(\\w+)\$/'";
$dupCreditAdminPosFix4 = strpos($admin, $dupCreditRefusalNeedle);
$dupCreditRefusalNeedleFull = "preg_match('/^dup_override_credit_(\\w+)\$/'";
$dupCreditRefusalPosFix4 = strpos($admin, $dupCreditRefusalNeedleFull, $dupCreditAdminPosFix4 === false ? 0 : $dupCreditAdminPosFix4 + 1);
$dupCreditRefusalBranchFix4 = ($dupCreditRefusalPosFix4 !== false && $dupOverrideStart !== false && $dupOverrideStart > $dupCreditRefusalPosFix4)
    ? substr($admin, $dupCreditRefusalPosFix4, $dupOverrideStart - $dupCreditRefusalPosFix4) : '';
check(
    'dup_override_credit_ non-administrator refusal is explicit before generic dup_override_',
    $dupCreditRefusalPosFix4 !== false && $dupOverrideStart !== false
    && $dupCreditRefusalPosFix4 > $dupCreditAdminPosFix4 && $dupCreditRefusalPosFix4 < $dupOverrideStart
    && strpos($dupCreditRefusalBranchFix4, '$adminrulecheck[\'rule\'] != "administrator"') !== false
);
check(
    'dup_override_credit_ non-administrator refusal alerts reviewedPayment and returns without transactionDeleted',
    strpos($dupCreditRefusalBranchFix4, "answerCallbackQuery") !== false
    && strpos($dupCreditRefusalBranchFix4, "['Admin']['Payment']['reviewedPayment']") !== false
    && strpos($dupCreditRefusalBranchFix4, 'transactionDeleted') === false
    && strpos($dupCreditRefusalBranchFix4, 'return;') !== false
);
// Final-review fix 1 (main): record_override failure after claim holds for review, no delivery.
$dupRecordFailureSliceFix1 = ($dupRecordPos !== false && $dupDirectPos !== false && $dupDirectPos > $dupRecordPos)
    ? substr($dupOverrideBranch, $dupRecordPos, $dupDirectPos - $dupRecordPos) : '';
check(
    'dup_override_ record failure holds payment for review and alerts without delivery',
    $dupRecordFailureSliceFix1 !== ''
    && strpos($dupRecordFailureSliceFix1, 'hold_payment_for_review($order_id,') !== false
    && strpos($dupRecordFailureSliceFix1, 'duplicateOverrideAlert') !== false
    && strpos($dupRecordFailureSliceFix1, 'error_log(') !== false
    && strpos($dupRecordFailureSliceFix1, 'DirectPayment($order_id') === false
);
// Final-review fix 5: dup_override_ blocked path warns with preview + override/reject keyboard.
$dupBlockedSliceFix5 = '';
$dupBlockedGatePosFix5 = strpos($dupOverrideBranch, "receipt_paid_gate(\$order_id, true, '')");
$dupBlockedClaimPosFix5 = strpos($dupOverrideBranch, 'claimPaymentPaid($order_id)');
if ($dupBlockedGatePosFix5 !== false && $dupBlockedClaimPosFix5 !== false && $dupBlockedClaimPosFix5 > $dupBlockedGatePosFix5) {
    $dupBlockedSliceFix5 = substr($dupOverrideBranch, $dupBlockedGatePosFix5, $dupBlockedClaimPosFix5 - $dupBlockedGatePosFix5);
}
check(
    'dup_override_ blocked path sends warning, prior preview, and override/reject keyboard without claim',
    $dupBlockedSliceFix5 !== ''
    && strpos($dupBlockedSliceFix5, "receipt_render_duplicate_warning(\$receiptGate['match'])") !== false
    && strpos($dupBlockedSliceFix5, 'receipt_send_prior_preview($from_id,') !== false
    && strpos($dupBlockedSliceFix5, 'duplicateOverrideBtn') !== false
    && strpos($dupBlockedSliceFix5, '"dup_override_" . $order_id') !== false
    && strpos($dupBlockedSliceFix5, '"reject_pay_" . $order_id') !== false
    && strpos($dupBlockedSliceFix5, 'claimPaymentPaid($order_id)') === false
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
$recoverableFingerprintPos = strpos($recoverableHelper, 'receipt_row_has_fingerprint');
$recoverableHeldPos = strpos($recoverableHelper, "=== 'held_limit'");
check(
    'override helper rejects receipt-bearing rows before held_limit acceptance',
    $recoverableFingerprintPos !== false && $recoverableHeldPos !== false
    && $recoverableFingerprintPos < $recoverableHeldPos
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
check(
    'override button is limited to top-up payments',
    strpos(branch_segment($admin, '} elseif (preg_match(\'/viewpaymentuser_(\\w+)/\'', 1600), '$paymentPurpose === \'topup\'') !== false
);

echo "\n== held order refund ==\n";
$refundBranch = branch_segment($admin, '} elseif (preg_match(\'/refund_held_order_(\\w+)/\'', 5000);
check('admin.php handles the refund_held_order_ callback', $refundBranch !== '');
check(
    'held order refund is administrator-only',
    branch_has_admin_gate($admin, '} elseif (preg_match(\'/refund_held_order_(\\w+)/\'', 700)
);
check(
    'held order refund claims reconciled held_limit atomically',
    strpos($refundBranch, "reconciled = 'refunded'") !== false
    && strpos($refundBranch, "AND reconciled = 'held_limit'") !== false
    && strpos($refundBranch, 'rowCount() !== 1') !== false
);
check(
    'held order refund requires a paid payment row and no prior refund',
    strpos($refundBranch, "payment_Status = 'paid'") !== false
    && strpos($refundBranch, 'refunded_at') !== false
);
check(
    'held order refund refuses active or paid order rows',
    strpos($refundBranch, 'refundHeldOrderActive') !== false
);
check(
    'held order refund credits the wallet and writes a refund BalanceLog row',
    strpos($refundBranch, 'addBalance($userId, $amount)') !== false
    && strpos($refundBranch, "log_balance_change(\$userId, \$amount, \$before, \$before + \$amount, 'refund'") !== false
);
check(
    'held order refund refuses an already active or paid order',
    strpos($refundBranch, 'refundHeldOrderActive') !== false
);
$refundKeyboard = branch_segment($admin, 'function admin_payment_review_keyboard', 1800);
check(
    'payment review keyboard exposes the held order refund to administrators only',
    strpos($refundKeyboard, "role === 'administrator'") !== false
    && strpos($refundKeyboard, 'admin_payment_refundable($payment)') !== false
    && strpos($refundKeyboard, 'refund_held_order_') !== false
);
$refundableHelper = branch_segment($admin, 'function admin_payment_refundable', 2000);
check(
    'refundable helper requires held_limit order purpose and open order',
    strpos($refundableHelper, "'held_limit'") !== false
    && strpos($refundableHelper, "'order'") !== false
    && strpos($refundableHelper, "'active'") !== false
    && strpos($refundableHelper, "'paid'") !== false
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
