<?php
/**
 * Regression checks for paying the FULL order amount through a gateway.
 * No DB, no network. Run from the repo root:
 *
 *   php tests/full_gateway_payment_regression.php
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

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
        $body = '';
        for ($m = $k; $m < $count; $m++) {
            $token = $tokens[$m];
            $body .= is_array($token) ? $token[1] : $token;
            if ($token === '{') {
                $depth++;
            } elseif ($token === '}') {
                $depth--;
                if ($depth === 0) {
                    return $body;
                }
            }
        }
    }
    return '';
}

/**
 * Return a whole named function declaration (signature included) for eval().
 */
function functionSource(string $source, string $name): string
{
    if (preg_match('/^function ' . preg_quote($name, '/') . '\([^\n]*\n?\{.*?^\}/ms', $source, $m) === 1) {
        return $m[0];
    }
    return '';
}

echo "== 1. paymentKeyboardWithFullAmount behaviour ==\n";
$functionSrc = src('function.php');
$helper = functionBody($functionSrc, 'paymentKeyboardWithFullAmount');
check('paymentKeyboardWithFullAmount is defined in function.php', $helper !== '');
if ($helper !== '') {
    $GLOBALS['textbotlang'] = ['users' => ['sell' => ['payFullWithGateway' => '💳 Pay full']]];
    eval(functionSource($functionSrc, 'paymentKeyboardWithFullAmount'));

    $baseKeyboard = json_encode([
        'inline_keyboard' => [
            [['text' => 'Card', 'callback_data' => 'cart_to_offline']],
            [['text' => 'Close', 'callback_data' => 'colselist']],
        ],
    ]);

    $withChoice = paymentKeyboardWithFullAmount($baseKeyboard, 100000, 40000, 60000);
    $decoded = json_decode($withChoice, true);
    $rows = $decoded['inline_keyboard'] ?? [];
    $choiceRow = null;
    foreach ($rows as $row) {
        if (($row[0]['callback_data'] ?? '') === 'payfull') {
            $choiceRow = $row;
        }
    }
    check('shortfall order gets the full-amount choice', is_array($choiceRow));
    check('full-amount choice is labelled from the lang key', ($choiceRow[0]['text'] ?? '') === '💳 Pay full');
    check('full-amount choice sits before the close button', (($rows[count($rows) - 1][0]['callback_data'] ?? '') === 'colselist') && (($rows[count($rows) - 2][0]['callback_data'] ?? '') === 'payfull'));
    check('original gateway rows are preserved', (($rows[0][0]['callback_data'] ?? '') === 'cart_to_offline') && count($rows) === 3);

    check('no choice once the full amount is already payable', paymentKeyboardWithFullAmount($baseKeyboard, 100000, 100000, 0) === $baseKeyboard);
    check('no choice when the wallet can cover the order', paymentKeyboardWithFullAmount($baseKeyboard, 100000, 40000, 100000) === $baseKeyboard);
    check('no choice for an over-payable order', paymentKeyboardWithFullAmount($baseKeyboard, 100000, 120000, 0) === $baseKeyboard);
    check('no choice for a zero-price order', paymentKeyboardWithFullAmount($baseKeyboard, 0, 0, 0) === $baseKeyboard);
    check('no choice for a zero payable amount', paymentKeyboardWithFullAmount($baseKeyboard, 100000, 0, 0) === $baseKeyboard);
    check('malformed keyboard JSON is returned unchanged', paymentKeyboardWithFullAmount('not-json', 100000, 40000, 0) === 'not-json');

    unset($GLOBALS['textbotlang']);
}

echo "\n== 2. payfull callback switches the order to the full amount ==\n";
$index = src('index.php');
$handlerStart = strpos($index, '} elseif ($datain == "payfull") {');
$handlerEnd = $handlerStart === false ? false : strpos($index, '} elseif (in_array($user[\'step\'], ["get_step_payment"', $handlerStart);
$handler = ($handlerStart === false || $handlerEnd === false) ? '' : substr($index, $handlerStart, $handlerEnd - $handlerStart);
check('payfull callback handler exists', $handler !== '');
check('handler is limited to order payment steps', strpos($handler, "['get_step_payment_buy', 'get_step_payment_service']") !== false);
check('handler re-reads the invoice row', strpos($handler, 'select("invoice", "*", "id_invoice", $orderId, "select")') !== false);
check('handler re-reads the service order row', strpos($handler, 'select("service_other", "*", "id", $orderId, "select")') !== false);
check('handler rejects a non-unpaid invoice', strpos($handler, "strcasecmp(trim((string) (\$order['Status'] ?? '')), 'unpaid')") !== false);
check('handler rejects a non-unpaid service order', strpos($handler, "strcasecmp(trim((string) (\$order['status'] ?? '')), 'unpaid')") !== false);
check('handler checks order ownership', substr_count($handler, "(string) (\$order['id_user'] ?? '') === (string) \$from_id") === 2);
check('handler rejects a pending gateway payment', strpos($handler, "in_array(\$pendingStatus, ['unpaid', 'waiting'], true)") !== false);
check('handler rejects when the wallet now covers the order', strpos($handler, '$balance >= $fullPrice') !== false);
check('handler stores the full price on the invoice', strpos($handler, 'update("invoice", "payable_amount", $fullPrice, "id_invoice", $orderId)') !== false);
check('handler stores the full price on the service order', strpos($handler, 'update("service_other", "payable_amount", $fullPrice, "id", $orderId)') !== false);
check('handler stores the full price in Processing_value', strpos($handler, 'update("user", "Processing_value", $fullPrice, "id", $from_id)') !== false);
check('handler performs no wallet deduction', strpos($handler, 'deductBalance(') === false);
check('handler performs no wallet credit', strpos($handler, 'addBalance(') === false);
check('handler shows the gateway picker again', strpos($handler, 'paymentKeyboardWithFullAmount($step_payment, $fullPrice, $fullPrice, $balance)') !== false);

echo "\n== 3. every order payment step offers the choice ==\n";
$buySite = strpos($index, '$orderPaymentKeyboard = paymentKeyboardWithFullAmount($step_payment, $priceproduct, $Balance_prim, $user[\'Balance\']);');
$extendDiscountSite = strpos($index, '$orderPaymentKeyboard = paymentKeyboardWithFullAmount($step_payment, $pricelastextend, $Balance_prim, $user[\'Balance\']);');
$extraVolumeSite = strpos($index, '$orderPaymentKeyboard = paymentKeyboardWithFullAmount($step_payment, $volume, $Balance_prim, $user[\'Balance\']);');
$extraTimeSite = strpos($index, '$orderPaymentKeyboard = paymentKeyboardWithFullAmount($step_payment, $pricelasttime, $Balance_prim, $user[\'Balance\']);');
$extendListSite = strpos($index, '$orderPaymentKeyboard = paymentKeyboardWithFullAmount($step_payment, $prodcut[\'price_product\'], $Balance_prim, $user[\'Balance\']);');
check('buy order uses the enhanced keyboard', $buySite !== false);
check('discounted extend order uses the enhanced keyboard', $extendDiscountSite !== false);
check('extra volume order uses the enhanced keyboard', $extraVolumeSite !== false);
check('extra time order uses the enhanced keyboard', $extraTimeSite !== false);
check('service-list extend order uses the enhanced keyboard', $extendListSite !== false);

echo "\n== 4. normal shortfall and wallet-only paths stay intact ==\n";
check('buy shortfall still stores the shortfall as payable_amount', strpos($index, 'update("invoice", "payable_amount", $Balance_prim, "id_invoice", $randomString);') !== false);
check('buy shortfall still stores the shortfall in Processing_value', strpos($index, 'update("user", "Processing_value", $Balance_prim, "id", $from_id);') !== false);
check('extend shortfall still inserts payable_amount from the shortfall',
    strpos($index, "INSERT INTO service_other (id_user, username, value, type, time, price, status, output, payable_amount)") !== false
    && strpos($index, '$pricelastextend, $Balance_prim]);') !== false
    && strpos($index, '$volume, $Balance_prim]);') !== false
    && strpos($index, '$pricelasttime, $Balance_prim]);') !== false);
check('wallet-only buy still deducts the full price', strpos($index, 'if (!deductBalance($user, $priceproduct)) {') !== false);
check('wallet-only extend still deducts the full price', strpos($index, 'if (!deductBalance($user, $prodcut[\'price_product\'])) {') !== false);

echo "\n== 5. DirectPayment settlement math for a full gateway payment ==\n";
$directPayment = functionBody($functionSrc, 'DirectPayment');
check('settlement computes the wallet portion from order price minus paid amount', strpos($directPayment, '$walletPortion = max(0, $orderPrice - $paidAmount);') !== false);
check('settlement credits only the paid/order difference', strpos($directPayment, 'addBalance($Balance_id[\'id\'], $paidAmount - $orderPrice);') !== false);
check('settlement deducts the wallet portion only when positive', strpos($directPayment, 'if ($walletPortion > 0 && !deductBalance($Balance_id, $walletPortion)) {') !== false);
$orderPrice = 100000;
$paidAmount = 100000;
$walletPortion = max(0, $orderPrice - $paidAmount);
$walletDelta = $paidAmount - $orderPrice;
check('full gateway payment has a zero wallet portion', $walletPortion === 0);
check('full gateway payment has a zero wallet delta', $walletDelta === 0);
check('shortfall payment still leaves a positive wallet portion', max(0, 100000 - 40000) === 60000);

echo "\n== 6. lang keys exist in every language ==\n";
foreach (['fa', 'en', 'ru', 'zh'] as $lang) {
    $texts = @include $repoRoot . '/lang/' . $lang . '.php';
    $sell = is_array($texts) ? ($texts['users']['sell'] ?? []) : [];
    check("{$lang}: payFullWithGateway", isset($sell['payFullWithGateway']) && trim((string) $sell['payFullWithGateway']) !== '');
    check("{$lang}: fullAmountSelected", isset($sell['fullAmountSelected']) && trim((string) $sell['fullAmountSelected']) !== '');
}

echo "\n================ RESULT ================\n";
echo "Passed: {$passed}, Failed: {$failures}\n";
exit($failures === 0 ? 0 : 1);
