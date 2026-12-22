<?php
/**
 * Static regression checks for Task 8: cron, API, panel, agent-expiry, and
 * gateway cashback hardening.
 *
 * Every flow touched by this task needs a live MySQL/Telegram/panel
 * environment, so this guard asserts the required source shape instead. Run
 * from the repo root:
 *
 *   php tests/payment_ops_regression.php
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
        return;
    }
    $failures++;
    echo "[FAIL] {$name}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
}

function src(string $relativePath): string
{
    global $repoRoot;
    $content = @file_get_contents($repoRoot . '/' . $relativePath);
    return $content === false ? '' : $content;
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

function segment(string $source, string $startNeedle, string $endNeedle, int $window = 4000): string
{
    $start = strpos($source, $startNeedle);
    if ($start === false) {
        return '';
    }
    $end = strpos($source, $endNeedle, $start + strlen($startNeedle));
    $length = $end === false ? $window : $end - $start;
    return substr($source, $start, $length);
}

echo "== croncard auto-confirm ==\n";
$croncard = src('cronbot/croncard.php');
check('croncard reads the autoconfirmmax setting', strpos($croncard, 'autoconfirmmax') !== false);
check(
    'croncard treats an invalid autoconfirmmax as skip, not unlimited',
    strpos($croncard, '$autoconfirmmax = normalize_non_negative_amount($autoconfirmmaxRaw);') !== false
    && strpos($croncard, 'if ($autoconfirmmax === null)') !== false
    && strpos($croncard, 'auto-confirm skipped: invalid autoconfirmmax') !== false
    && strpos($croncard, '?? 0;') === false
);
check(
    'croncard skips receipts without message_id',
    preg_match('/empty\(\s*\$Payment_report\[\s*[\'"]message_id[\'"]\s*\]\s*\)/', $croncard) === 1
);
check(
    'croncard compares Payment_report.price with payable_amount',
    strpos($croncard, 'payable_amount') !== false
    && strpos($croncard, "\$Payment_report['price']") !== false
);
check(
    'croncard normalizes Payment_report.price once',
    strpos($croncard, '$paymentAmount = normalize_amount_input($Payment_report[\'price\']') !== false
);
check(
    'croncard fails closed on an invalid price',
    strpos($croncard, '$paymentAmount === null || $paymentAmount <= 0') !== false
);
check(
    'croncard no longer intvals Payment_report.price',
    strpos($croncard, "intval(\$Payment_report['price'])") === false
);
check(
    'croncard uses the normalized amount for cap, comparison, and report',
    substr_count($croncard, '$paymentAmount') >= 5
);
check(
    'croncard uses the normalized amount for cashback',
    strpos($croncard, '($paymentAmount * $pricecashback)') !== false
    && strpos($croncard, "(\$Payment_report['price'] * \$pricecashback)") === false
);
check(
    'croncard uses the normalized amount in the admin report',
    strpos($croncard, "newPaymentAutoConfirm'], \$Balance_id['id'], \$paymentAmount,") !== false
);
check(
    'croncard keeps the atomic paid claim',
    strpos($croncard, "payment_Status = 'paid'") !== false
    && strpos($croncard, 'rowCount() === 0') !== false
);
check(
    'croncard gates cashback on a successful DirectPayment',
    strpos($croncard, "\$directPaymentResult = DirectPayment(") !== false
    && strpos($croncard, "if (\$deliveredOk &&") !== false
);
check(
    'croncard gates the auto-confirm channel report on a delivered payment',
    strpos($croncard, "if (\$deliveredOk && strlen(\$setting['Channel_Report']) > 0)") !== false
);
// Task 10: cron auto-confirm must never auto-pay duplicate-flagged receipts.
$cronLockPos = strpos($croncard, "receipt_lock_acquire('mirza_receipt_gate', 5)");
$cronGatePos = strpos($croncard, "receipt_paid_gate(\$Payment_report['id_order'], false, '')");
$cronUpdatePos = strpos($croncard, "SET payment_Status = 'paid', dec_not_confirmed");
$cronDirectPos = strpos($croncard, "DirectPayment(\$Payment_report['id_order']");
$cronFinallyPos = strpos($croncard, 'finally', $cronDirectPos === false ? 0 : $cronDirectPos);
$cronReleasePos = strpos($croncard, "receipt_lock_release('mirza_receipt_gate')");
$cronSkipPos = strpos($croncard, 'if ($skipRow)');
$cronCashbackPos = strpos($croncard, '$pricecashback = select(');
check(
    'croncard acquires the receipt gate lock before the paid gate',
    $cronLockPos !== false && $cronGatePos !== false && $cronLockPos < $cronGatePos
);
check(
    'croncard orders lock < gate < paid UPDATE < DirectPayment',
    $cronLockPos !== false && $cronGatePos !== false && $cronUpdatePos !== false && $cronDirectPos !== false
    && $cronLockPos < $cronGatePos && $cronGatePos < $cronUpdatePos && $cronUpdatePos < $cronDirectPos
);
check(
    'croncard paid UPDATE is guarded by receipt_duplicate_of_order_id IS NULL',
    strpos($croncard, 'receipt_duplicate_of_order_id IS NULL') !== false
    && $cronUpdatePos !== false
    && strpos(substr($croncard, $cronUpdatePos, 400), 'receipt_duplicate_of_order_id IS NULL') !== false
);
check(
    'croncard runs DirectPayment inside the lock and releases in finally',
    $cronDirectPos !== false && $cronFinallyPos !== false && $cronReleasePos !== false
    && $cronDirectPos < $cronFinallyPos && $cronFinallyPos < $cronReleasePos
    && strpos($croncard, 'if ($receiptGateLockHeld)') !== false
);
$cronBlockedSlice = ($cronGatePos !== false && $cronUpdatePos !== false && $cronUpdatePos > $cronGatePos)
    ? substr($croncard, $cronGatePos, $cronUpdatePos - $cronGatePos)
    : '';
check(
    'croncard blocked duplicate path logs croncard context and skips the row',
    $cronBlockedSlice !== ''
    && strpos($cronBlockedSlice, "mirzaReportCriticalError(") !== false
    && strpos($cronBlockedSlice, "'croncard'") !== false
    && strpos($cronBlockedSlice, 'duplicate receipt skipped') !== false
    && strpos($cronBlockedSlice, '$skipRow = true') !== false
);
check(
    'croncard continues past cashback and report when the row is skipped',
    $cronSkipPos !== false && $cronCashbackPos !== false && $cronSkipPos < $cronCashbackPos
    && strpos(substr($croncard, $cronSkipPos, 80), 'continue;') !== false
);
// Final-review fix 7: outer catch around per-row gate/claim logs, skips row, finally releases.
$cronOuterCatchPos = strpos($croncard, 'catch (Throwable $receiptGateError)');
$cronOuterCatchSlice = '';
if ($cronOuterCatchPos !== false && $cronFinallyPos !== false && $cronFinallyPos > $cronOuterCatchPos) {
    $cronOuterCatchSlice = substr($croncard, $cronOuterCatchPos, $cronFinallyPos - $cronOuterCatchPos);
}
check(
    'croncard outer catch logs croncard critical error, skips row, and finally still releases the lock',
    $cronOuterCatchPos !== false && $cronOuterCatchSlice !== ''
    && strpos($cronOuterCatchSlice, "mirzaReportCriticalError(") !== false
    && strpos($cronOuterCatchSlice, "'croncard'") !== false
    && strpos($cronOuterCatchSlice, '$skipRow = true') !== false
    && $cronFinallyPos !== false && $cronReleasePos !== false && $cronFinallyPos < $cronReleasePos
);

echo "\n== payment reconcile top-ups ==\n";
$reconcile = src('cronbot/payment_reconcile.php');
$topupBranch = segment(
    $reconcile,
    'if (!$invoice && !$service) {',
    "if (\$invoice && \$invoiceStatus === 'unpaid') {"
);
check('payment_reconcile top-up branch is present', $topupBranch !== '');
check(
    'payment_reconcile top-up branch calls credit_topup',
    strpos($topupBranch, "credit_topup(\$order['id_order'])") !== false
);
check(
    'payment_reconcile top-up branch has no manual addBalance credit',
    strpos($topupBranch, 'addBalance(') === false
);
check(
    'payment_reconcile top-up branch has no duplicate delivered claim',
    strpos($topupBranch, "reconciled = 'delivered'") === false
);
check(
    'payment_reconcile normalizes the top-up amount once',
    strpos($topupBranch, "normalize_amount_input(\$order['price']") !== false
);
check(
    'payment_reconcile reports a delayed credit instead of a missing one',
    strpos($topupBranch, 'credit was delayed') !== false
    && strpos($topupBranch, 'was paid but never credited') === false
);
check(
    'payment_reconcile normalizes every credit/refund amount',
    substr_count($reconcile, "normalize_amount_input(\$order['price']") >= 3
);
check(
    'payment_reconcile no longer intvals order prices',
    strpos($reconcile, "intval(\$order['price'])") === false
);

echo "\n== agent expiry reset ==\n";
$expireagent = src('cronbot/expireagent.php');
check(
    'expireagent resets role and expiry',
    strpos($expireagent, "agent = 'f'") !== false
    && strpos($expireagent, 'expire = NULL') !== false
);
check('expireagent resets pricediscount', strpos($expireagent, "pricediscount = '0'") !== false);
check('expireagent resets maxbuyagent', strpos($expireagent, "maxbuyagent = '0'") !== false);
check('expireagent resets saleperiodagent', strpos($expireagent, "saleperiodagent = 'none'") !== false);
check(
    'expireagent re-checks expiry atomically in the UPDATE',
    strpos($expireagent, 'WHERE id = ? AND CAST(expire AS UNSIGNED) < ?') !== false
);
check(
    'expireagent uses one cutoff for SELECT and UPDATE',
    strpos($expireagent, '$expireCutoff = time();') !== false
    && strpos($expireagent, "execute([':now' => \$expireCutoff])") !== false
    && strpos($expireagent, "execute([\$user['id'], \$expireCutoff])") !== false
);
$expireLoop = segment($expireagent, 'while ($user = $stmt->fetch', '$textreport = sprintf', 1600);
check('expireagent requires the conditional UPDATE to win exactly one row', strpos($expireLoop, '$stmtExpire->rowCount() !== 1') !== false && strpos($expireLoop, 'continue;') !== false);
check(
    'expireagent notifies only after a won claim',
    $expireLoop !== ''
    && strpos($expireLoop, 'sendmessage(') !== false
    && strpos($expireLoop, '$stmtExpire->rowCount()') !== false
    && strpos($expireLoop, '$stmtExpire->rowCount()') < strpos($expireLoop, 'sendmessage(')
);
check(
    'expireagent sends the channel report only after a won claim',
    strpos($expireagent, 'rowCount()') !== false
    && strpos($expireagent, "telegram('sendmessage'") !== false
    && strpos($expireagent, 'rowCount()') < strpos($expireagent, "telegram('sendmessage'")
);
check(
    'expireagent also clears the agent sale-limit fields',
    strpos($expireagent, "minsaleagent = '0'") !== false
    && strpos($expireagent, "maxsaleagent = '0'") !== false
    && strpos($expireagent, "salecapagent = '0'") !== false
    && strpos($expireagent, 'minperiodagent = 0') !== false
    && strpos($expireagent, "minperiodwarn = ''") !== false
    && strpos($expireagent, "minperiodcheck = ''") !== false
);
$admin = src('admin.php');
$removeAgentBranch = segment(
    $admin,
    "preg_match('/removeagent_(\\w+)/'",
    "preg_match('/addagent_(\\w+)/'",
    1600
);
check('admin removeagent branch is extractable', $removeAgentBranch !== '');
check(
    'admin removeagent clears role, discount, purchase cap, and expiry like the cron',
    strpos($removeAgentBranch, 'update("user", "agent", "f", "id", $id_user);') !== false
    && strpos($removeAgentBranch, 'update("user", "pricediscount", "0", "id", $id_user);') !== false
    && strpos($removeAgentBranch, 'update("user", "maxbuyagent", "0", "id", $id_user);') !== false
    && strpos($removeAgentBranch, 'update("user", "expire", null, "id", $id_user);') !== false
);

echo "\n== API user endpoints ==\n";
$api = src('api/users.php');
$apiAddBalance = functionBody($api, 'usr_add_balance');
check('api usr_add_balance is defined', $apiAddBalance !== '');
check('api add_balance normalizes the amount', strpos($apiAddBalance, 'normalize_amount_input') !== false);
check(
    'api add_balance writes an api BalanceLog row with actor 0',
    strpos($apiAddBalance, "'api'") !== false
    && strpos($apiAddBalance, "'0'") !== false
    && strpos($apiAddBalance, 'log_balance_change') !== false
);
check('api add_balance guards the 32-bit overflow', strpos($apiAddBalance, '2147483647') !== false);
check('api add_balance uses addBalance', strpos($apiAddBalance, 'addBalance(') !== false);

$apiIdHelper = functionBody($api, 'api_user_string_id');
check('api string-id helper rejects non-scalars', strpos($apiIdHelper, 'is_scalar($data[\'chat_id\'])') !== false);
check('api string-id helper trims to a string', strpos($apiIdHelper, 'trim((string) $data[\'chat_id\'])') !== false);
check('api string-id helper requires digits', strpos($apiIdHelper, 'ctype_digit($userId)') !== false);
check(
    'api add_balance passes the chat id through as a string',
    strpos($apiAddBalance, 'api_user_string_id($data)') !== false
    && strpos($apiAddBalance, "intval(\$data['chat_id'])") === false
);
check(
    'api user getter binds chat_id as a string',
    strpos(functionBody($api, 'usr_user'), 'api_user_string_id($data)') !== false
    && strpos(functionBody($api, 'usr_user'), "intval(\$data['chat_id'])") === false
    && strpos(functionBody($api, 'usr_user'), 'PDO::PARAM_STR') !== false
);
check(
    'api withdrawal binds chat_id as a string',
    strpos(functionBody($api, 'usr_withdrawal'), 'api_user_string_id($data)') !== false
    && strpos(functionBody($api, 'usr_withdrawal'), "intval(\$data['chat_id'])") === false
);
check(
    'api set limit test binds chat_id as a string',
    strpos(functionBody($api, 'usr_set_limit_test'), 'api_user_string_id($data)') !== false
    && strpos(functionBody($api, 'usr_set_limit_test'), "intval(\$data['chat_id'])") === false
);

$repFields = ['minsaleagent', 'maxsaleagent', 'saleperiodagent', 'salecapagent', 'minperiodagent'];
$apiUser = functionBody($api, 'usr_user');
$apiUsers = functionBody($api, 'usr_users');
$apiSetLimits = functionBody($api, 'usr_set_agent_limits');
foreach ($repFields as $field) {
    check("api user getter exposes {$field}", strpos($apiUser, $field) !== false);
    check("api users list exposes {$field}", strpos($apiUsers, $field) !== false);
    check("api agent-limit setter writes {$field}", strpos($apiSetLimits, $field) !== false);
}
check(
    'api agent-limit setter validates the sale period',
    strpos($apiSetLimits, "['none', 'daily', 'monthly']") !== false
    || strpos($apiSetLimits, '["none", "daily", "monthly"]') !== false
);
check(
    'api agent-limit setter passes the chat id through as a string',
    strpos($apiSetLimits, 'api_user_string_id($data)') !== false
    && strpos($apiSetLimits, "intval(\$data['chat_id'])") === false
);
check(
    'api agent-limit setter locks the user row in a transaction',
    strpos($apiSetLimits, 'beginTransaction') !== false
    && strpos($apiSetLimits, 'FOR UPDATE') !== false
    && strpos($apiSetLimits, '$pdo->commit()') !== false
);
check(
    'api agent-limit setter resets the floor markers on a floor/period change',
    strpos($apiSetLimits, 'agent_sale_floor_next_markers(') !== false
);
check(
    'api agent-limit setter rejects a floor above the cap',
    strpos($apiSetLimits, 'floor_above_cap') !== false
);
check(
    'api dispatches the agent-limit setter',
    strpos($api, "'set_agent_limits' => usr_set_agent_limits") !== false
);

echo "\n== API payment privacy projection (Task 12) ==\n";
$paymentApi = src('api/payment.php');
$payPaymentBody = functionBody($paymentApi, 'pay_payment');
check('api pay_payment is defined', $payPaymentBody !== '');
check(
    'api pay_payment does not select Payment_report star',
    strpos($payPaymentBody, 'select("Payment_report", "*"') === false
    && strpos($payPaymentBody, "select('Payment_report', '*')") === false
    && strpos($payPaymentBody, 'SELECT * FROM Payment_report') === false
);
check(
    'api pay_payment projects exact safe columns',
    preg_match('/SELECT\s+id_order\s*,\s*id_user\s*,\s*time\s*,\s*price\s*,\s*payment_Status\s*,\s*Payment_Method\s*,\s*purpose\s+FROM\s+Payment_report\s+WHERE\s+id_order\s*=\s*\?/i', $payPaymentBody) === 1,
    'payPaymentBody=' . substr($payPaymentBody, 0, 400)
);
check('api pay_payment body has no receipt_ column', strpos($payPaymentBody, 'receipt_') === false);
check('api pay_payment body has no dec_not_confirmed', strpos($payPaymentBody, 'dec_not_confirmed') === false);
check(
    'api pay_payment fetches assoc via prepared statement',
    strpos($payPaymentBody, 'fetch(PDO::FETCH_ASSOC)') !== false
    && strpos($payPaymentBody, '$pdo->prepare') !== false
);
check(
    'api pay_payment keeps not-found and success responses',
    strpos($payPaymentBody, 'payment not found') !== false
    && strpos($payPaymentBody, 'Successful') !== false
);
$pendingSegment12 = segment(
    $admin,
    "\$text == \$textbotlang['keyboard']['pendingReceipts']",
    'elseif ($datain == "removeresid")',
    4000
);
check('admin pending list segment is extractable', $pendingSegment12 !== '');
check('admin pending list marks flagged rows', strpos($pendingSegment12, 'receipt_row_is_flagged(') !== false);
check('admin pending list prefixes flagged button with warning marker', strpos($pendingSegment12, '⚠️ ') !== false);
check(
    'admin pending list keeps confirm reject showinfo buttons',
    strpos($pendingSegment12, 'Confirm_pay_') !== false
    && strpos($pendingSegment12, 'reject_pay_') !== false
    && strpos($pendingSegment12, 'showinfopay_') !== false
);
$showinfoSegment12 = segment(
    $admin,
    "preg_match('/showinfopay_(\\w+)/'",
    "\$text == \$textbotlang['keyboard']['setInbound']",
    4000
);
check('admin showinfopay segment is extractable', $showinfoSegment12 !== '');
check('admin showinfopay checks flagged row', strpos($showinfoSegment12, 'receipt_row_is_flagged(') !== false);
check(
    'admin showinfopay shows duplicate match metadata escaped',
    strpos($showinfoSegment12, 'receipt_duplicate_match_type') !== false
    && strpos($showinfoSegment12, 'receipt_duplicate_distance') !== false
    && strpos($showinfoSegment12, 'receipt_duplicate_of_order_id') !== false
    && strpos($showinfoSegment12, 'receipt_duplicate_detected_at') !== false
    && strpos($showinfoSegment12, 'htmlspecialchars(') !== false
    && strpos($showinfoSegment12, 'ENT_QUOTES') !== false
    && strpos($showinfoSegment12, 'ENT_SUBSTITUTE') !== false
);
check(
    'admin showinfopay shows override metadata when present',
    strpos($showinfoSegment12, 'receipt_duplicate_override_by') !== false
    && strpos($showinfoSegment12, 'receipt_duplicate_override_at') !== false
);

echo "\n== panel user balance ==\n";
$panelUser = src('panel/user.php');
check('panel normalizes balance changes', strpos($panelUser, 'normalize_amount_input') !== false);
check(
    'panel uses addBalance and deductBalance',
    strpos($panelUser, 'addBalance(') !== false
    && strpos($panelUser, 'deductBalance(') !== false
);
check(
    'panel logs balance changes with source panel',
    strpos($panelUser, 'log_balance_change') !== false
    && strpos($panelUser, "'panel'") !== false
);
check('panel guards the 32-bit overflow', strpos($panelUser, '2147483647') !== false);
check(
    'panel keeps the page user id as a validated string',
    strpos($panelUser, '$id = (int)') === false
    && strpos($panelUser, 'ctype_digit($id)') !== false
    && strpos($panelUser, 'is_scalar($rawId)') !== false
);
check(
    'panel uses the locked user id for balance credit',
    strpos($panelUser, '$lockedUserId = trim((string) ($lockedUser[\'id\'] ?? \'\'))') !== false
    && strpos($panelUser, 'addBalance($lockedUserId, $amount)') !== false
    && strpos($panelUser, 'addBalance($id, $amount)') === false
);
$panelLogPos = strpos($panelUser, 'log_balance_change(');
$panelLockedIdPos = $panelLogPos === false ? false : strpos($panelUser, '$lockedUserId', $panelLogPos);
check(
    'panel logs the locked user id',
    $panelLogPos !== false
    && $panelLockedIdPos !== false
    && ($panelLockedIdPos - $panelLogPos) < 80
    && strpos($panelUser, '(string) $id') === false
);
check(
    'panel aligns the deduction floor with deductBalance semantics',
    strpos($panelUser, "=== 'n2'") !== false
    && strpos($panelUser, '$minBalance = $negativeAllowance > 0 ? -$negativeAllowance : -2147483648;') !== false
    && strpos($panelUser, '$minBalance = 0;') !== false
    && strpos($panelUser, '$before - $amount < $minBalance') !== false
);
$panelTryPos = strpos($panelUser, 'try {');
$panelActorPos = strpos($panelUser, '$adminRow = db_fetch');
$panelCatchPos = strpos($panelUser, 'catch (Throwable $e)');
check(
    'panel resolves the admin actor inside the protected block',
    $panelTryPos !== false
    && $panelActorPos !== false
    && $panelCatchPos !== false
    && $panelTryPos < $panelActorPos
    && $panelActorPos < $panelCatchPos
);

echo "\n== gateway cashback gating ==\n";
$cashbackFiles = [
    'cronbot/croncard.php',
    'cronbot/iranpay1.php',
    'cronbot/plisio.php',
    'payment/nowpayment.php',
    'payment/iranpay1.php',
    'payment/iranpay2.php',
    'payment/iranpay4.php',
    'payment/zarinpal.php',
    'payment/aqayepardakht.php',
    'payment/variza_webhook.php',
    'index.php',
];
$gateLine = "\$deliveredOk = (\$directPaymentResult['ok'] ?? false) && \$reconciledState !== 'held_limit';";
foreach ($cashbackFiles as $relativePath) {
    $source = src($relativePath);
    check(
        "{$relativePath} captures the DirectPayment result",
        strpos($source, '$directPaymentResult = DirectPayment(') !== false
    );
    check(
        "{$relativePath} skips cashback for held_limit payments",
        strpos($source, $gateLine) !== false
    );
    check(
        "{$relativePath} applies cashback only when delivered",
        strpos($source, 'if ($deliveredOk &&') !== false
    );
}

echo "\n== receipt reopening guards ==\n";
$indexSource = src('index.php');
$sendCartBranch = segment(
    $indexSource,
    'preg_match(\'/^sendresidcart-(.*)/\'',
    'preg_match(\'/^sendresidarze-(.*)/\''
);
$sendArzeBranch = segment(
    $indexSource,
    'preg_match(\'/^sendresidarze-(.*)/\'',
    '} elseif ($user[\'step\'] == "getresidcurrency") {'
);
$getResidBranch = segment(
    $indexSource,
    '} elseif ($user[\'step\'] == "getresidcurrency") {',
    '} elseif ($user[\'step\'] == "cart_to_cart_user") {'
);
$cartToCartBranch = segment(
    $indexSource,
    '} elseif ($user[\'step\'] == "cart_to_cart_user") {',
    '} elseif ($datain == "Discount") {'
);
check('sendresidcart branch is extractable', $sendCartBranch !== '');
check('sendresidarze branch is extractable', $sendArzeBranch !== '');
check('getresidcurrency branch is extractable', $getResidBranch !== '');
check('cart_to_cart_user branch is extractable', $cartToCartBranch !== '');
$terminalStatusCheck = 'in_array($paymentStatus, [\'paid\', \'reject\', \'rejected\', \'expire\'], true)';
$normalisePaymentStatus = '$paymentStatus = strtolower(trim((string) ($payemntcheck[\'payment_Status\'] ?? \'\')));';
foreach (['sendresidcart' => $sendCartBranch, 'sendresidarze' => $sendArzeBranch] as $branchName => $branch) {
    check(
        "{$branchName} normalizes the payment status",
        strpos($branch, $normalisePaymentStatus) !== false
    );
    check(
        "{$branchName} blocks paid, reject, rejected, and expire receipts",
        strpos($branch, $terminalStatusCheck) !== false
    );
}
check(
    'sendresidcart keeps the paid and expire user notices',
    strpos($sendCartBranch, '$textbotlang[\'users\'][\'Balance\'][\'alreadyConfirmed\']') !== false
    && strpos($sendCartBranch, '$textbotlang[\'users\'][\'Balance\'][\'transactionExpired\']') !== false
);
check(
    'sendresidarze keeps the paid and expire user notices',
    strpos($sendArzeBranch, '$textbotlang[\'users\'][\'Balance\'][\'alreadyConfirmed\']') !== false
    && strpos($sendArzeBranch, '$textbotlang[\'users\'][\'Balance\'][\'transactionExpired\']') !== false
);

$receiptClaimSql = 'UPDATE Payment_report SET payment_Status=\'waiting\', at_updated=? WHERE id_order=? AND id_user=? AND payment_Status NOT IN (\'paid\',\'reject\',\'rejected\',\'expire\')';
check(
    'receipt claims use the terminal-status guarded atomic update',
    substr_count($indexSource, $receiptClaimSql) >= 2
);
$getResidGuardPos = strpos($getResidBranch, 'receipt_text_guard_accepts(');
$getResidStepPos = strpos($getResidBranch, "step('home'");
$getResidClaimPos = strpos($getResidBranch, $receiptClaimSql);
$getResidNotifyPos = strpos($getResidBranch, 'foreach ($admin_ids as $notifyAdmin)');
$getResidDecPos = strpos($getResidBranch, 'dec_not_confirmed');
check(
    'getresidcurrency text guard runs before clearing step, claiming, and dec_not_confirmed',
    $getResidGuardPos !== false
    && strpos($getResidBranch, 'receipt_text_guard_accepts((string)$text, receipt_main_ignored_labels(), true)') !== false
    && $getResidStepPos !== false
    && $getResidClaimPos !== false
    && $getResidDecPos !== false
    && $getResidGuardPos < $getResidStepPos
    && $getResidStepPos < $getResidClaimPos
    && $getResidClaimPos < $getResidDecPos
);
check(
    'getresidcurrency supersedes the old hasReceipt validation',
    strpos($getResidBranch, '$hasReceipt = !empty($photo) || trim((string) $text) !== \'\';') === false
);
check(
    'getresidcurrency rejects invalid media with onlyOneImage and back keyboard',
    strpos($getResidBranch, '$textbotlang[\'users\'][\'Balance\'][\'onlyOneImage\'], $backuser') !== false
);
check(
    'getresidcurrency rejects invalid text with askReceiptImage and back keyboard',
    strpos($getResidBranch, '$textbotlang[\'users\'][\'Balance\'][\'askReceiptImage\'], $backuser') !== false
);
check(
    'getresidcurrency claims the receipt before notifying admins',
    $getResidClaimPos !== false
    && $getResidNotifyPos !== false
    && $getResidClaimPos < $getResidNotifyPos
);
$getResidClaimBlock = $getResidClaimPos === false ? '' : substr($getResidBranch, $getResidClaimPos, 1400);
check(
    'getresidcurrency refuses a lost claim without notifying admins',
    strpos($getResidClaimBlock, 'rowCount() !== 1') !== false
    && strpos($getResidClaimBlock, 'return;') !== false
);
$cartClaimPos = strpos($cartToCartBranch, $receiptClaimSql);
$cartNotifyPos = strpos($cartToCartBranch, 'foreach ($admin_ids as $notifyAdmin)');
check(
    'cart_to_cart_user claims the receipt before notifying admins',
    $cartClaimPos !== false
    && $cartNotifyPos !== false
    && $cartClaimPos < $cartNotifyPos
);
$cartClaimBlock = $cartClaimPos === false ? '' : substr($cartToCartBranch, $cartClaimPos, 1400);
check(
    'cart_to_cart_user refuses a lost claim without notifying admins',
    strpos($cartClaimBlock, 'rowCount() !== 1') !== false
    && strpos($cartClaimBlock, 'return;') !== false
);
$cartGuardPos = strpos($cartToCartBranch, 'receipt_text_guard_accepts(');
$cartStepPos = strpos($cartToCartBranch, "step('home'");
check(
    'cart_to_cart_user text guard runs before clearing step and uses main ignored labels',
    $cartGuardPos !== false
    && strpos($cartToCartBranch, 'receipt_text_guard_accepts((string)$text, receipt_main_ignored_labels(), true)') !== false
    && $cartStepPos !== false
    && $cartGuardPos < $cartStepPos
);
check(
    'cart_to_cart_user supersedes the old photo-only guard',
    strpos($cartToCartBranch, 'if (!$photo or isset($update[\'message\'][\'media_group_id\']))') === false
);
check(
    'cart_to_cart_user rejects invalid media with onlyOneImage and back keyboard',
    strpos($cartToCartBranch, '$textbotlang[\'users\'][\'Balance\'][\'onlyOneImage\'], $backuser') !== false
);
check(
    'cart_to_cart_user rejects invalid text with askReceiptImage and back keyboard',
    strpos($cartToCartBranch, '$textbotlang[\'users\'][\'Balance\'][\'askReceiptImage\'], $backuser') !== false
);
$getResidCapturePos = strpos($getResidBranch, 'receipt_capture_and_flag(');
$getResidRowCountPos = strpos($getResidBranch, 'rowCount() !== 1');
$cartCapturePos = strpos($cartToCartBranch, 'receipt_capture_and_flag(');
$cartRowCountPos = strpos($cartToCartBranch, 'rowCount() !== 1');
$getResidLostClaimSlice = ($getResidRowCountPos !== false && $getResidCapturePos !== false && $getResidCapturePos > $getResidRowCountPos)
    ? substr($getResidBranch, $getResidRowCountPos, $getResidCapturePos - $getResidRowCountPos)
    : '';
$cartLostClaimSlice = ($cartRowCountPos !== false && $cartCapturePos !== false && $cartCapturePos > $cartRowCountPos)
    ? substr($cartToCartBranch, $cartRowCountPos, $cartCapturePos - $cartRowCountPos)
    : '';
check(
    'both receipt branches capture and flag after the lost-claim block and before notifying',
    $getResidCapturePos !== false
    && $cartCapturePos !== false
    && strpos($getResidLostClaimSlice, 'return;') !== false
    && strpos($cartLostClaimSlice, 'return;') !== false
    && $getResidNotifyPos !== false
    && $cartNotifyPos !== false
    && $getResidCapturePos < $getResidNotifyPos
    && $cartCapturePos < $cartNotifyPos
);
check(
    'both receipt branches render the duplicate warning and send the prior preview',
    strpos($getResidBranch, 'receipt_render_duplicate_warning(') !== false
    && strpos($getResidBranch, 'receipt_send_prior_preview(') !== false
    && strpos($cartToCartBranch, 'receipt_render_duplicate_warning(') !== false
    && strpos($cartToCartBranch, 'receipt_send_prior_preview(') !== false
);
$cartPhotoGuardPos = strpos($cartToCartBranch, 'if ($photo)');
$cartSendPhotoPos = strpos($cartToCartBranch, "telegram('sendphoto'");
check(
    'cart_to_cart_user guards sendphoto with if ($photo)',
    $cartPhotoGuardPos !== false
    && $cartSendPhotoPos !== false
    && $cartPhotoGuardPos < $cartSendPhotoPos
    && ($cartSendPhotoPos - $cartPhotoGuardPos) < 300
);

echo "\n== bottype filtering in payment reconcile ==\n";
$paidSelection = segment(
    $reconcile,
    'SELECT * FROM Payment_report',
    '$stmt->execute',
    1200
);
check(
    'payment_reconcile excludes agent-bot payments from the paid selection',
    strpos($paidSelection, "AND (bottype IS NULL OR bottype = '')") !== false
);
check(
    'the bottype filter stays on the paid reconciliation query',
    strpos($paidSelection, "payment_Status = 'paid'") !== false
    && strpos($paidSelection, "AND (bottype IS NULL OR bottype = '')") !== false
);

echo "\n== DirectPayment unpaid-only claims ==\n";
$functionSource = src('function.php');
$directPaymentBody = functionBody($functionSource, 'DirectPayment');
check('DirectPayment is extractable', $directPaymentBody !== '');
check(
    'DirectPayment claims only unpaid invoices',
    strpos($directPaymentBody, "UPDATE invoice SET Status = 'active' WHERE id_invoice = ? AND Status = 'unpaid'") !== false
);
check(
    'DirectPayment no longer reactivates any non-active invoice',
    strpos($directPaymentBody, "Status <> 'active'") === false
);
check(
    'DirectPayment claims only unpaid service_other orders',
    strpos($directPaymentBody, "UPDATE service_other SET status = 'paid' WHERE id = ? AND status = 'unpaid'") !== false
);
$serviceClaimPos = strpos($directPaymentBody, "UPDATE service_other SET status = 'paid' WHERE id = ? AND status = 'unpaid'");
$serviceClaimBlock = $serviceClaimPos === false ? '' : substr($directPaymentBody, $serviceClaimPos, 400);
check(
    'DirectPayment refuses a lost service_other claim',
    strpos($serviceClaimBlock, 'rowCount() !== 1') !== false
    && strpos($serviceClaimBlock, 'return') !== false
);
check(
    'DirectPayment releases the service claim when a panel call throws',
    strpos($directPaymentBody, '$revertServiceClaim = static function ()') !== false
    && substr_count($directPaymentBody, '$revertServiceClaim();') >= 3
    && strpos($directPaymentBody, "UPDATE service_other SET status = 'unpaid' WHERE id = ? AND status = 'paid'") !== false
);
$settlementStart = strpos($directPaymentBody, 'if ($orderType != "topup")');
$settlementBlock = $settlementStart === false ? '' : substr($directPaymentBody, $settlementStart, 1600);
check(
    'DirectPayment reverts the service claim when wallet settlement throws',
    strpos($settlementBlock, 'catch (Throwable $e)') !== false
    && strpos($settlementBlock, '$revertServiceClaim();') !== false
);
check(
    'DirectPayment claim revert covers the settlement and every service panel call',
    substr_count($directPaymentBody, '$revertServiceClaim();') >= 5
);
$terminalListPos = strpos($directPaymentBody, '$terminalStatuses');
$terminalListBlock = $terminalListPos === false ? '' : substr($directPaymentBody, $terminalListPos, 400);
$missingTerminal = [];
foreach (['removebyadmin', 'removebyuser', 'disablebyadmin', 'disabled', 'failed', 'removetime'] as $terminalStatus) {
    if (strpos(strtolower($terminalListBlock), $terminalStatus) === false) {
        $missingTerminal[] = $terminalStatus;
    }
}
check(
    'DirectPayment explicitly rejects terminal order statuses',
    $missingTerminal === [],
    'missing=' . implode(',', $missingTerminal)
);
check(
    'DirectPayment returns a clear closed-order result without refunding',
    strpos($directPaymentBody, "code' => 'order_closed'") !== false
    && strpos($directPaymentBody, 'cannot be delivered') !== false
);
$terminalCheckPos = strpos($directPaymentBody, '$terminalStatuses');
$alreadyRefundPos = strpos($directPaymentBody, 'addBalance($Balance_id[\'id\'], intval($Payment_report[\'price\']))');
check(
    'terminal orders are rejected before the already-delivered refund path',
    $terminalCheckPos !== false
    && $alreadyRefundPos !== false
    && $terminalCheckPos < $alreadyRefundPos
);

echo "\n";
if ($failures > 0) {
    echo "FAILURES: {$failures}\n";
    exit(1);
}

echo "PASS: {$passed} checks\n";
exit(0);
