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
    'croncard skips receipts without message_id',
    preg_match('/empty\(\s*\$Payment_report\[\s*[\'"]message_id[\'"]\s*\]\s*\)/', $croncard) === 1
);
check(
    'croncard compares Payment_report.price with payable_amount',
    strpos($croncard, 'payable_amount') !== false
    && strpos($croncard, "\$Payment_report['price']") !== false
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

echo "\n== agent expiry reset ==\n";
$expireagent = src('cronbot/expireagent.php');
check(
    'expireagent resets role and expiry',
    strpos($expireagent, "agent = 'f'") !== false
    && strpos($expireagent, 'expire = NULL') !== false
);
check('expireagent resets pricediscount', strpos($expireagent, "pricediscount = '0'") !== false);
check('expireagent resets maxbuyagent', strpos($expireagent, "maxbuyagent = '0'") !== false);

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

$repFields = ['minsaleagent', 'maxsaleagent', 'saleperiodagent', 'salecapagent'];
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
    'api dispatches the agent-limit setter',
    strpos($api, "'set_agent_limits' => usr_set_agent_limits") !== false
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

echo "\n";
if ($failures > 0) {
    echo "FAILURES: {$failures}\n";
    exit(1);
}

echo "PASS: {$passed} checks\n";
exit(0);
