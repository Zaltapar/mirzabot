<?php
/**
 * Static regression checks for the hardened deposit helpers in function.php.
 * No DB required. Run from the repo root:
 *
 *   php tests/deposit_core_regression.php
 */

$repoRoot = dirname(__DIR__);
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
 * Return the full source body (including braces) of a named function.
 * Token-based scanning keeps braces inside strings/comments out of the count.
 */
function functionBody(string $source, string $name): string
{
    $tokens = token_get_all($source);
    $count = count($tokens);

    for ($i = 0; $i < $count; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
            continue;
        }

        $j = $i + 1;
        while ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
            $j++;
        }
        if ($j >= $count || !is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING || $tokens[$j][1] !== $name) {
            continue;
        }

        $k = $j + 1;
        while ($k < $count && $tokens[$k] !== '{') {
            $k++;
        }
        if ($k >= $count) {
            return '';
        }

        $depth = 0;
        $interpolation = 0;
        $body = '';
        for ($m = $k; $m < $count; $m++) {
            $token = $tokens[$m];
            $body .= is_array($token) ? $token[1] : $token;

            // Braces inside "{$var}" are not code block delimiters.
            if (is_array($token) && ($token[0] === T_CURLY_OPEN || $token[0] === T_DOLLAR_OPEN_CURLY_BRACES)) {
                $interpolation++;
                continue;
            }
            if ($token === '{') {
                $depth++;
            } elseif ($token === '}') {
                if ($interpolation > 0) {
                    $interpolation--;
                    continue;
                }
                $depth--;
                if ($depth === 0) {
                    return $body;
                }
            }
        }
    }

    return '';
}

$source = @file_get_contents($repoRoot . '/function.php');
$source = $source === false ? '' : $source;

function hasFunction(string $source, string $name): bool
{
    return preg_match('/function\s+' . preg_quote($name, '/') . '\s*\(/', $source) === 1;
}

function keyExists(string $body, string $key): bool
{
    return strpos($body, "'" . $key . "'") !== false || strpos($body, '"' . $key . '"') !== false;
}

echo "== helper definitions ==\n";

$expectedFunctions = [
    'deposit_limits_get',
    'deposit_method_limits_get',
    'validate_topup_amount',
    'deposit_daily_total',
    'credit_topup',
    'claimPaymentPaid',
    'log_balance_change',
    'create_payment_report',
    'get_payment_gateways_config',
    'payment_method_enabled',
    'hold_payment_for_review',
    'notify_payment_held',
    'deposit_message_lookup',
    'deposit_message',
];

foreach ($expectedFunctions as $functionName) {
    check("{$functionName} is defined", hasFunction($source, $functionName));
}

$bodies = [];
foreach ($expectedFunctions as $functionName) {
    $bodies[$functionName] = functionBody($source, $functionName);
    check("{$functionName} has a parseable body", $bodies[$functionName] !== '');
}

echo "\n== deposit_limits_get ==\n";
$depositLimits = $bodies['deposit_limits_get'];
foreach (['minbalance', 'maxbalance', 'resolve_group_limit', '20000', '1000000'] as $needle) {
    check("deposit_limits_get uses {$needle}", strpos($depositLimits, $needle) !== false);
}

echo "\n== deposit_method_limits_get ==\n";
$methodLimits = $bodies['deposit_method_limits_get'];
foreach (['minbalancecart', 'maxbalancecart', 'minbalanceplisio', 'maxbalanceplisio', 'minbalanceiranpay', 'maxbalanceiranpay', 'minbalancestar', 'maxbalancestar'] as $needle) {
    check("deposit_method_limits_get uses {$needle}", strpos($methodLimits, $needle) !== false);
}
check(
    'deposit_method_limits_get has no global fallback',
    strpos($methodLimits, 'deposit_limits_get(') === false
    && strpos($methodLimits, '$fallback') === false
);
check(
    'deposit_method_limits_get returns raw zero values when unset',
    strpos($methodLimits, "'min' => \$min === null ? 0 : (int) \$min") !== false
    && strpos($methodLimits, "'max' => \$max === null ? 0 : (int) \$max") !== false
);
check(
    'deposit_method_limits_get returns no limits for unknown methods',
    strpos($methodLimits, "return ['min' => 0, 'max' => 0];") !== false
);
check(
    'deposit_method_limits_get resolves cart-to-card min by role with scalar fallback',
    strpos($methodLimits, 'if ($minKey === \'minbalancecart\')') !== false
    && strpos($methodLimits, 'resolve_group_limit($minRaw, $role, null)') !== false
);
check(
    'deposit_method_limits_get keeps non-cart min/max scalar (no global min/max leak)',
    strpos($methodLimits, 'normalize_non_negative_amount($minRaw)') !== false
    && strpos($methodLimits, 'normalize_non_negative_amount($maxRaw)') !== false
);

echo "\n== validate_topup_amount ==\n";
$validate = $bodies['validate_topup_amount'];
foreach (['normalize_amount_input', 'deposit_limits_get', 'deposit_method_limits_get', 'dailydepositlimit', 'maxwalletbalance', 'deposit_daily_total', '2147483647', 'excludePaymentId'] as $needle) {
    check("validate_topup_amount uses {$needle}", strpos($validate, $needle) !== false);
}
check(
    'validate_topup_amount delegates the daily sum to deposit_daily_total',
    strpos($validate, 'deposit_daily_total($userId, $excludePaymentId)') !== false
    && strpos($validate, 'FROM Payment_report') === false
);

echo "\n== localized deposit messages ==\n";
$faLang = require $repoRoot . '/lang/fa.php';
$enLang = require $repoRoot . '/lang/en.php';
$depositMessageKeys = [
    'invalidAmount',
    'userNotFound',
    'min',
    'max',
    'methodMin',
    'methodMax',
    'dailyLimit',
    'walletLimit',
    'overflow',
    'orderAmountMismatch',
    'alreadyDelivered',
    'paymentCreateFailed',
    'orderNotFound',
    'invalidPurpose',
    'invalidStep',
    'linkFailed',
    'shortfallMin',
];
foreach ($depositMessageKeys as $messageKey) {
    check(
        "fa.php defines deposit error {$messageKey}",
        isset($faLang['users']['Balance']['depositErrors'][$messageKey])
        && $faLang['users']['Balance']['depositErrors'][$messageKey] !== ''
    );
    check(
        "en.php defines deposit error {$messageKey}",
        isset($enLang['users']['Balance']['depositErrors'][$messageKey])
        && $enLang['users']['Balance']['depositErrors'][$messageKey] !== ''
    );
}
check(
    'validate_topup_amount routes every message through deposit_message',
    substr_count($validate, 'deposit_message(') >= 7
);
check(
    'validate_topup_amount has a dedicated shortfall message',
    strpos($validate, "'shortfall'") !== false
    && strpos($validate, "deposit_message('shortfallMin'") !== false
);
check(
    'create_payment_report routes messages through deposit_message',
    substr_count($bodies['create_payment_report'], 'deposit_message(') >= 8
);
check(
    'deposit_message_lookup prefers the active language, then English, then Persian',
    strpos($bodies['deposit_message_lookup'], 'global $textbotlang') !== false
    && strpos($bodies['deposit_message_lookup'], "lang/en.php") !== false
    && strpos($bodies['deposit_message_lookup'], "lang/fa.php") !== false
    && strpos($bodies['deposit_message_lookup'], '$englishFallback') !== false
);
$enPos = strpos($bodies['deposit_message_lookup'], '$readPath($englishDefaults');
$faPos = strpos($bodies['deposit_message_lookup'], '$readPath($persianDefaults');
check('English defaults are merged before Persian defaults', $enPos !== false && $faPos !== false && $enPos < $faPos);

echo "\n== credit_topup ==\n";
$credit = $bodies['credit_topup'];
foreach (['inTransaction', 'FOR UPDATE', "reconciled='delivered'", 'held_limit', 'BalanceLog', 'log_balance_change(', 'validate_topup_amount', 'addBalance', '2147483647', 'hold_payment_for_review', 'already_closed', 'deposit_daily_total'] as $needle) {
    check("credit_topup contains {$needle}", strpos($credit, $needle) !== false);
}
$lockPos = strpos($credit, 'SELECT Balance, agent FROM user WHERE id = ? FOR UPDATE');
$dailyRecheckPos = strpos($credit, 'deposit_daily_total($userId, $paymentId)');
$addBalancePos = strpos($credit, 'addBalance($userId, $amount);');
check(
    'credit_topup re-checks the daily total after locking the user',
    $lockPos !== false && $dailyRecheckPos !== false && $addBalancePos !== false
    && $lockPos < $dailyRecheckPos && $dailyRecheckPos < $addBalancePos
);
check(
    'credit_topup keeps the wallet cap check under the same lock',
    strpos($credit, 'maxwalletbalance') !== false
    && $lockPos !== false
    && strpos($credit, 'maxwalletbalance') > $lockPos
);
$creditDupGatePos = strpos($credit, 'receipt_paid_gate(');
if ($creditDupGatePos === false) {
    $creditDupGatePos = strpos($credit, 'receipt_row_is_flagged(');
}
$creditClaimPos = strpos($credit, "reconciled='delivered'");
check(
    'credit_topup duplicate defense runs before its claim UPDATE',
    strpos($credit, '$allowDuplicateOverride') !== false
    && strpos($credit, "'code' => 'duplicate'") !== false
    && $creditDupGatePos !== false && $creditClaimPos !== false && $creditDupGatePos < $creditClaimPos
);
check(
    'credit_topup requires recorded override_by and override_at when overriding',
    strpos($credit, 'receipt_duplicate_override_by') !== false
    && strpos($credit, 'receipt_duplicate_override_at') !== false
);
check(
    'credit_topup never records the override itself',
    strpos($credit, 'receipt_record_override(') === false
);

echo "\n== claimPaymentPaid ==\n";
$claim = $bodies['claimPaymentPaid'];
foreach (["payment_Status NOT IN ('paid', 'reject', 'rejected', 'expire')", 'refunded_at', "reconciled = ''", 'held_limit', 'notify_payment_held'] as $needle) {
    check("claimPaymentPaid contains {$needle}", strpos($claim, $needle) !== false);
}
check(
    'claimPaymentPaid does not pre-claim paid or closed rows',
    strpos($claim, "payment_Status <> 'paid'") === false
    && strpos($claim, "SET payment_Status = 'paid'") !== false
);
check(
    'claimPaymentPaid routes closed rows to held_limit without overwriting terminal reconciled states',
    strpos($claim, "(reconciled IS NULL OR reconciled = '' OR reconciled = 'held_limit')") !== false
    && strpos($claim, "reconciled <> 'delivered'") === false
);

echo "\n== deposit_daily_total ==\n";
$daily = $bodies['deposit_daily_total'];
foreach (["DateTimeZone('Asia/Tehran')", 'deposit_period_bounds', 'excludePaymentId', "'held_limit'", "'refunded'", "'orphan'", 'payment_Status = \'paid\''] as $needle) {
    check("deposit_daily_total uses {$needle}", strpos($daily, $needle) !== false);
}
check(
    'deposit_daily_total excludes the current payment',
    strpos($daily, 'id_order <> ?') !== false
);
check(
    'credit_topup bypasses the select cache for payment state',
    strpos($credit, "select(\"Payment_report\", \"*\", \"id_order\", \$paymentId, \"select\", ['cache' => false])") !== false
);

echo "\n== hold_payment_for_review ==\n";
$hold = $bodies['hold_payment_for_review'];
foreach (["reconciled='held_limit'", 'refunded_at', 'notify_payment_held', 'error_log'] as $needle) {
    check("hold_payment_for_review contains {$needle}", strpos($hold, $needle) !== false);
}

echo "\n== deposit window timezone and exclusions ==\n";
$dailyWindow = $bodies['deposit_daily_total'];
foreach (["new DateTimeZone('Asia/Tehran')", "modify('-30 minutes')", "'add balance by admin'", "'low balance by admin'", 'refunded_at', "'held_limit'", "'refunded'", "'orphan'"] as $needle) {
    check("deposit_daily_total excludes/uses {$needle}", strpos($dailyWindow, $needle) !== false);
}
check('deposit_daily_total does not use a process-time cutoff', strpos($dailyWindow, "date('Y/m/d H:i:s', time() - 1800)") === false);
check('validate_topup_amount delegates the window to the daily helper', strpos($validate, 'FROM Payment_report') === false);
check('create_payment_report writes Tehran time', strpos($bodies['create_payment_report'], "new DateTimeZone('Asia/Tehran')") !== false);

echo "\n== log_balance_change ==\n";
$logBalance = $bodies['log_balance_change'];
foreach (['BalanceLog', 'balance_before', 'balance_after', 'ref_id', 'actor_id', "DateTimeZone('Asia/Tehran')"] as $needle) {
    check("log_balance_change uses {$needle}", strpos($logBalance, $needle) !== false);
}
check(
    'log_balance_change does not use process-time date()',
    strpos($logBalance, "date('Y-m-d H:i:s')") === false
);
$markRefunded = functionBody($source, 'mirzaMarkPaymentRefunded');
check(
    'mirzaMarkPaymentRefunded writes Tehran time',
    strpos($markRefunded, "DateTimeZone('Asia/Tehran')") !== false
    && strpos($markRefunded, "date('Y/m/d H:i:s')") === false
);

echo "\n== create_payment_report ==\n";
$create = $bodies['create_payment_report'];
foreach (['purpose', 'linkPaymentToOrder', 'payable_amount', 'validate_topup_amount', 'get_step_payment_buy', 'get_step_payment_service', 'bin2hex(random_bytes(', 'already_delivered', "'active'", "'paid'"] as $needle) {
    check("create_payment_report uses {$needle}", strpos($create, $needle) !== false);
}
foreach (['beginTransaction()', 'rollBack()', 'commit()', 'FOR UPDATE'] as $needle) {
    check("create_payment_report order branch uses {$needle}", strpos($create, $needle) !== false);
}
check('create_payment_report rechecks invoice row before insert/link', strpos($create, 'SELECT id_invoice, id_user, payable_amount, Status, id_payment FROM invoice') !== false);
check('create_payment_report rechecks service row before insert/link', strpos($create, 'SELECT id, id_user, payable_amount, status, id_payment FROM service_other') !== false);

echo "\n== linkPaymentToOrder return contract ==\n";
$link = functionBody($source, 'linkPaymentToOrder');
check('linkPaymentToOrder reports rowCount > 0', strpos($link, 'rowCount() > 0') !== false);
check(
    'linkPaymentToOrder tries the id_user-guarded update first',
    strpos($link, 'UPDATE invoice SET id_payment = ? WHERE id_invoice = ? AND id_user = ?') !== false
    && strpos($link, 'UPDATE service_other SET id_payment = ? WHERE id = ? AND id_user = ?') !== false
);
$invoiceGuarded = strpos($link, 'UPDATE invoice SET id_payment = ? WHERE id_invoice = ? AND id_user = ?');
$invoiceFallback = strpos($link, 'UPDATE invoice SET id_payment = ? WHERE id_invoice = ?"');
$invoiceReadBack = strpos($link, 'select("invoice", "id_payment"');
check(
    'linkPaymentToOrder falls back to invoice update without id_user, then reads back',
    $invoiceGuarded !== false && $invoiceFallback !== false && $invoiceReadBack !== false
    && $invoiceGuarded < $invoiceFallback && $invoiceFallback < $invoiceReadBack
);
$serviceGuarded = strpos($link, 'UPDATE service_other SET id_payment = ? WHERE id = ? AND id_user = ?');
$serviceFallback = strpos($link, 'UPDATE service_other SET id_payment = ? WHERE id = ?"');
$serviceReadBack = strpos($link, 'select("service_other", "id_payment"');
check(
    'linkPaymentToOrder falls back to service update without id_user, then reads back',
    $serviceGuarded !== false && $serviceFallback !== false && $serviceReadBack !== false
    && $serviceGuarded < $serviceFallback && $serviceFallback < $serviceReadBack
);
check('linkPaymentToOrder retries only when the guarded update misses', substr_count($link, 'if (!$updated)') >= 2);
check('linkPaymentToOrder read-back confirms the link by order id', strpos($link, "select(\"invoice\", \"id_payment\"") !== false && strpos($link, "select(\"service_other\", \"id_payment\"") !== false);
check('linkPaymentToOrder read-back uses cache-bypass', substr_count($link, "'cache' => false") >= 2);
check('linkPaymentToOrder only returns true on actual link match', strpos($link, "=== \$orderId") !== false);
check(
    'linkPaymentToOrder logs final failures with order diagnostics',
    strpos($link, 'error_log(sprintf(') !== false
    && strpos($link, 'linkPaymentToOrder failed: table=%s orderId=%s userId=%s processingValue=%s step=%s rowExists=%s currentIdPayment=%s') !== false
);
foreach (['table=', 'orderId=', 'userId=', 'processingValue=', 'step=', 'rowExists=', 'currentIdPayment='] as $needle) {
    check("linkPaymentToOrder failure log includes {$needle}", strpos($link, $needle) !== false);
}
check('linkPaymentToOrder keeps step(home) on success', strpos($link, "step('home', \$userId)") !== false);

echo "\n== gateway registry ==\n";
$gateways = $bodies['get_payment_gateways_config'];
$callbacks = [
    'cart_to_offline',
    'aqayepardakht',
    'zarinpal',
    'variza',
    'plisio',
    'nowpayment',
    'iranpay1',
    'iranpay2',
    'iranpay3',
    'iranpay4',
    'digitaltron',
    'startelegrams',
];
foreach ($callbacks as $callback) {
    check("gateway registry contains {$callback}", keyExists($gateways, $callback));
}
foreach (['status_key', 'on_value', 'min_key', 'max_key', 'label'] as $key) {
    check("gateway registry entries contain {$key}", keyExists($gateways, $key));
}

if (preg_match('/[\'"]iranpay3[\'"]\s*=>\s*\[(.*?)\]/s', $gateways, $iranpay3Match) === 1) {
    $iranpay3 = $iranpay3Match[1];
    check('iranpay3 uses minbalanceiranpay', keyExists($iranpay3, 'minbalanceiranpay'));
    check('iranpay3 uses maxbalanceiranpay', keyExists($iranpay3, 'maxbalanceiranpay'));
    check('iranpay3 avoids minbalanceiranpay3', strpos($iranpay3, 'minbalanceiranpay3') === false);
} else {
    check('iranpay3 registry entry is readable', false);
}

echo "\n== gateway status helper ==\n";
$enabled = $bodies['payment_method_enabled'];
foreach (['get_payment_gateways_config', 'status_key', 'on_value'] as $needle) {
    check("payment_method_enabled uses {$needle}", strpos($enabled, $needle) !== false);
}

echo "\n== held-payment notification ==\n";
$notify = $bodies['notify_payment_held'];
foreach (['select("admin"', 'sendmessage', 'error_log'] as $needle) {
    check("notify_payment_held uses {$needle}", strpos($notify, $needle) !== false);
}
foreach (['inline_keyboard', 'override_deposit_', 'refund_held_order_', 'manageuser_', 'json_encode', "['Admin', 'depositSettings', 'overrideDeposit']", "['Admin', 'depositSettings', 'refundHeldOrder']", "['Admin', 'manageUser', 'manageUserBtn']", 'normalize_non_negative_amount'] as $needle) {
    check("notify_payment_held attaches {$needle}", strpos($notify, $needle) !== false);
}
check(
    'notify_payment_held only offers override for recoverable top-ups',
    strpos($notify, '$recoverable && $purpose === \'topup\'') !== false
    && strpos($notify, "'add balance by admin'") !== false
    && strpos($notify, "'low balance by admin'") !== false
);
check(
    'notify_payment_held offers refunds only for held order payments',
    strpos($notify, '$purpose === \'order\'') !== false
    && strpos($notify, '$reconciled === \'held_limit\'') !== false
);
check(
    'notify_payment_held skips support recipients',
    strpos($notify, "=== 'support'") !== false
);
check(
    'notify_payment_held hides administrator money buttons from sellers',
    strpos($notify, "\$adminRole === 'administrator' ? \$keyboard : \$sellerKeyboard") !== false
);
check(
    'notify_payment_held sends the role-specific inline keyboard',
    strpos($notify, 'sendmessage($adminId, $text, $recipientKeyboard, \'HTML\')') !== false
);

echo "\n== DirectPayment ==\n";
$direct = functionBody($source, 'DirectPayment');
check('DirectPayment calls credit_topup', strpos($direct, 'credit_topup(') !== false);
check('DirectPayment handles amount_mismatch', strpos($direct, 'amount_mismatch') !== false);
check('DirectPayment holds order mismatches for review', strpos($direct, 'hold_payment_for_review') !== false);
check('DirectPayment holds unsupported service types', strpos($direct, 'unsupported_type') !== false);
$deliveredPos = strpos($direct, 'Payment was already delivered; amount refunded.');
$mismatchPos = strpos($direct, 'amount_mismatch');
check('DirectPayment checks delivered state before mismatch', $deliveredPos !== false && $mismatchPos !== false && $deliveredPos < $mismatchPos);
check('DirectPayment returns delivered status', strpos($direct, "'code' => 'delivered'") !== false);
check('DirectPayment no longer credits top-ups directly', strpos($direct, 'addBalance($Payment_report[\'id_user\']') === false);
check(
    'DirectPayment forwards duplicateOverrideAuthorized to credit_topup',
    strpos($direct, 'credit_topup($Payment_report[\'id_order\'], false, $duplicateOverrideAuthorized)') !== false
);

echo "\n" . ($failures === 0 ? 'PASS' : "FAILURES: {$failures}") . "\n";
exit($failures === 0 ? 0 : 1);
