<?php
/**
 * Card-to-card checkout regression.
 *
 * Static contracts for the purchase card-payment mode: the wallet is never
 * touched, the invoice is created unpaid with the full payable amount, the
 * payment is linked to it, the bot receipt step is armed and the admin
 * confirmation path (Confirm_pay_ -> DirectPayment) can deliver it without
 * wallet money. Also covers cleanup and the order-status endpoint.
 */
$root = dirname(__DIR__);
$fail = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $fail;
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $name . ($detail !== '' ? ' (' . $detail . ')' : '') . "\n";
    if (!$ok) {
        $fail++;
    }
}

function src(string $path): string
{
    $content = @file_get_contents($path);
    return $content === false ? '' : $content;
}

function between(string $source, string $start, string $end): string
{
    $startPos = strpos($source, $start);
    if ($startPos === false) {
        return '';
    }
    $endPos = strpos($source, $end, $startPos);
    if ($endPos === false || $endPos <= $startPos) {
        return '';
    }
    return substr($source, $startPos, $endPos - $startPos);
}

$miniapp = src($root . '/api/miniapp.php');
$functions = src($root . '/function.php');
$admin = src($root . '/admin.php');

$purchaseSrc = between($miniapp, 'function mini_purchase', 'function mini_owns_service');
$insertPos = strpos($purchaseSrc, 'INSERT IGNORE INTO invoice');
$cardPrepStart = strpos($purchaseSrc, 'if ($isCardPay) {');
$cardBranchStart = $insertPos === false ? false : strpos($purchaseSrc, 'if ($isCardPay) {', $insertPos);
$cardBranchEnd = $cardBranchStart === false ? false : strpos($purchaseSrc, '$datetimestep =', $cardBranchStart);
$cardBranch = ($cardBranchStart === false || $cardBranchEnd === false)
    ? ''
    : substr($purchaseSrc, $cardBranchStart, $cardBranchEnd - $cardBranchStart);
$cardPrep = ($cardPrepStart === false)
    ? ''
    : substr($purchaseSrc, $cardPrepStart, strpos($purchaseSrc, '$charged = false;') - $cardPrepStart);

check('purchase source is extractable', $purchaseSrc !== '');
check('card branch is extractable', $cardBranch !== '');
check('card preparation is extractable', $cardPrep !== '');

// --- Opt-in mode, reusing the wallet purchase validation ---
check('card mode is opt-in through pay_method=card', strpos($purchaseSrc, "\$isCardPay = \$price_product > 0 && mini_scalar_str(\$data, 'pay_method') === 'card';") !== false);
check('card mode only applies to a positive price', strpos($purchaseSrc, '$price_product > 0 && mini_scalar_str') !== false);
check(
    'card mode reuses the same purchase function and validation',
    $cardBranch !== ''
    && strpos($purchaseSrc, 'function mini_purchase') === 0
    && strpos($purchaseSrc, 'mini_resolve_discount(') !== false
    && strpos($purchaseSrc, 'mini_panel_visible($panel, $usercheck)') !== false
);
check('card mode reads the request field through the scalar guard', strpos($purchaseSrc, "mini_scalar_str(\$data, 'pay_method')") !== false);

// --- Card availability is checked before anything is created ---
$cardUnavailablePos = strpos($purchaseSrc, 'Card-to-card payment is not available right now');
$firstPaymentPos = strpos($purchaseSrc, 'create_payment_report(');
check('missing card rows return a clear error', $cardUnavailablePos !== false && strpos($cardPrep, 'card_number') !== false);
check(
    'card availability is checked before the invoice and payment are created',
    $cardUnavailablePos !== false
    && $insertPos !== false
    && $firstPaymentPos !== false
    && $cardUnavailablePos < $insertPos
    && $cardUnavailablePos < $firstPaymentPos
);

// --- The wallet is untouched in the card path ---
check('the wallet debit only runs for a non-card purchase', strpos($purchaseSrc, 'if (!$isCardPay && $price_product > 0) {') !== false);
foreach (['Balance = Balance -', 'deductBalance(', 'addBalance('] as $walletOp) {
    check('card branch never performs wallet op: ' . $walletOp, strpos($cardBranch, $walletOp) === false);
}
check('card branch never creates a panel user', strpos($cardBranch, '->createUser(') === false);

// --- Unpaid invoice with the full payable amount ---
check('card invoice status is unpaid, wallet stays active', strpos($purchaseSrc, '$Status = $isCardPay ? "unpaid" : "active";') !== false);
$payablePos = strpos($cardBranch, '$stmtCardInvoice = $pdo->prepare("UPDATE invoice SET payable_amount = ?, code_product = ? WHERE id_invoice = ? AND id_user = ?");');
check('card invoice stores the full price as payable_amount in one prepared update', $payablePos !== false);
check('card invoice keeps the product code for DirectPayment', strpos($cardBranch, 'code_product = ?') !== false && strpos($cardBranch, "\$product['code_product']") !== false);
check('card invoice insert must have succeeded', strpos($cardBranch, 'if ($stmt->rowCount() !== 1)') !== false);

// --- Payment creation and linking ---
$createPos = strpos($cardBranch, 'create_payment_report(');
check(
    'card payment is created as an order payment for this invoice',
    $createPos !== false
    && strpos($cardBranch, "'cart to cart'") !== false
    && strpos($cardBranch, "'get_step_payment_buy'") !== false
    && strpos($cardBranch, "'order'") !== false
    && strpos($cardBranch, '$cardUser[\'Processing_value_one\'] = $randomString;') !== false
);
check(
    'user Processing_value_one points at the invoice before linking',
    strpos($cardBranch, 'update("user", "Processing_value_one", $randomString, "id", $user_info[\'id\']);') !== false
    && strpos($cardBranch, 'update("user", "Processing_value_one"') < $createPos
);
check(
    'payable_amount is written before the payment is created',
    $payablePos !== false && $createPos !== false && $payablePos < $createPos
);
check('a failed payment removes the card invoice', strpos($cardBranch, 'if (!($payment[\'ok\'] ?? false) || empty($payment[\'id_order\']))') !== false && strpos($cardBranch, '$refundOnFailure();') !== false);
check('a failed payment clears Processing_value_one', strpos($cardBranch, 'update("user", "Processing_value_one", "0", "id", $user_info[\'id\']);') !== false);
check(
    'linkPaymentToOrder links the payment to the invoice',
    strpos($functions, 'UPDATE invoice SET id_payment = ? WHERE id_invoice = ? AND id_user = ?') !== false
);

// --- Receipt step armed exactly like the bot/top-up flow ---
$stepPos = strpos($cardBranch, "step('cart_to_cart_user'");
$processingPos = strpos($cardBranch, 'update("user", "Processing_value", $orderId, "id", $user_info[\'id\']);');
check('card order arms the receipt handler step', $stepPos !== false);
check('card order stores the payment id in Processing_value', $processingPos !== false);
check('step is armed after the payment exists', $createPos !== false && $stepPos !== false && $stepPos > $createPos && $processingPos > $stepPos);
check(
    'a discount code is consumed after delivery, a stale one is cleared',
    strpos($cardBranch, '$discount[\'code\'] !== \'\' ? "dis_" . $discount[\'code\'] : "none"') !== false
    && strpos($cardBranch, 'update(') !== false
);

// --- Guidance message ---
check('card guidance prefers the order-specific template', strpos($cardBranch, 'cartReceiptGuideOrder') !== false);
check('card guidance falls back to the existing receipt guide', strpos($cardBranch, 'cartReceiptGuide') !== false);
check(
    'card guidance interpolates amount, card and holder escaped',
    strpos($cardBranch, "'{price}' => number_format(\$price_product)") !== false
    && strpos($cardBranch, "'{card_number}' => htmlspecialchars(\$obj['card_number']") !== false
    && strpos($cardBranch, "'{name_card}' => htmlspecialchars(\$obj['card_name']") !== false
);
check('card guidance honors the protect-content setting', strpos($cardBranch, 'card_protect_content') !== false && strpos($cardBranch, 'protect_content') !== false);
check('card guidance is sent after arming the step', $stepPos !== false && strpos($cardBranch, 'telegram(\'sendmessage\'') > $stepPos);

// --- Response shape and idempotency ---
foreach (['order_id', 'invoice_id', 'card_number', 'card_name', 'amount', 'receipt_url'] as $key) {
    check('card response exposes ' . $key, strpos($cardBranch, "'" . $key . "' =>") !== false);
}
check('card response is a success envelope', strpos($cardBranch, "json_encode(['status' => true, 'msg' => 'Send the receipt in the bot chat', 'obj' => \$obj])") !== false);
check('card response links the bot receipt chat', strpos($cardBranch, "'receipt_url' => \$botUsername !== '' ? 'https://t.me/' . \$botUsername : ''") !== false && strpos($cardBranch, "ltrim(trim((string) \$usernamebot), '@')") !== false);
check('card response never leaks panel credentials', preg_match('~[\'"](password_panel|username_panel|bot_token)[\'"]\s*=>~', $cardBranch) === 0);
$storePos = strpos($cardBranch, 'mini_idempotency_store($pdo,');
$echoPos = strpos($cardBranch, 'echo $responseJson;');
check(
    'card order is stored once before echoing the response',
    $storePos !== false
    && $echoPos !== false
    && $storePos < $echoPos
    && substr_count($cardBranch, 'mini_idempotency_store($pdo,') === 1
    && substr_count($cardBranch, 'echo $responseJson;') === 1
);
check(
    'card order shares the purchase idempotency action',
    strpos($cardBranch, "mini_idempotency_store(\$pdo, (string) \$data['user_id'], 'purchase', \$idemKey, \$responseJson);") !== false
    && strpos($purchaseSrc, "mini_idempotency_claim(\$pdo, (string) \$data['user_id'], 'purchase', \$idemKey)") !== false
);
check('card branch returns before any panel delivery', strpos($cardBranch, 'return;') !== false);

// --- Admin confirmation path: Confirm_pay_ -> DirectPayment delivers it ---
check('admin Confirm_pay_ calls DirectPayment', strpos($admin, 'DirectPayment($order_id)') !== false);
check(
    'DirectPayment claims only the unpaid invoice',
    strpos($functions, "UPDATE invoice SET Status = 'active' WHERE id_invoice = ? AND Status = 'unpaid'") !== false
);
check(
    'DirectPayment derives the wallet portion from the paid amount',
    strpos($functions, '$paidAmount = intval($Payment_report[\'price\']);') !== false
    && strpos($functions, '$walletPortion = max(0, $orderPrice - $paidAmount);') !== false
);
check(
    'a full-price payment leaves a zero wallet portion',
    strpos($functions, '$orderPrice = intval($get_invoice[\'price_product\']);') !== false
);
check(
    'paymentOrder resolves the invoice by the linked payment id',
    strpos($functions, "'invoice' => select(\"invoice\", \"*\", \"id_payment\", \$order_id, \"select\") ?: false") !== false
);
check('DirectPayment marks a card invoice active after creation', strpos($functions, 'update("invoice", "Status", "active", "id_invoice", $get_invoice[\'id_invoice\']);') !== false);

// --- Cleanup: pending payment keeps the invoice, closed payment does not ---
check(
    'cancelPendingGatewayOrders preserves invoices with a pending payment',
    strpos($functions, "NOT EXISTS (SELECT 1 FROM Payment_report pr WHERE pr.id_order = invoice.id_payment AND pr.payment_Status IN ('Unpaid', 'waiting'))") !== false
);
check('card flow runs the pending-order cleanup first', strpos($cardPrep, 'cancelPendingGatewayOrders($user_info[\'id\']);') !== false && $cardPrep !== '');

// --- Order status endpoint ---
$orderStatusSrc = between($miniapp, 'function mini_order_status', 'function mini_payment_history');
check('order_status action is registered', strpos($miniapp, "'order_status' => mini_order_status(") !== false);
check('order_status requires GET', strpos($orderStatusSrc, "if (\$method !== 'GET')") !== false);
check('order_status validates the order id as a scalar', strpos($orderStatusSrc, "mini_scalar_str(\$data, 'order_id')") !== false && strpos($orderStatusSrc, 'preg_match(') !== false);
check('order_status is scoped to the authenticated user', strpos($orderStatusSrc, 'p.id_user = ?') !== false && strpos($orderStatusSrc, '$usercheck') !== false);
check('order_status uses a prepared statement', substr_count($orderStatusSrc, '$pdo->prepare(') === 1);
check('order_status joins the linked invoice', strpos($orderStatusSrc, 'LEFT JOIN invoice i ON i.id_payment = p.id_order') !== false);
check('order_status reports delivery only for paid + active + username', strpos($orderStatusSrc, "\$paymentStatus === 'paid' && \$invoiceStatus === 'active' && \$username !== ''") !== false);
check('order_status never returns card or bot secrets', preg_match('~[\'"](card_number|cardnumber|bot_token|webhook_secret)[\'"]\s*=>~', $orderStatusSrc) === 0);

// --- Guidance templates exist in every bot language ---
foreach (['fa', 'en', 'ru', 'zh'] as $guideLang) {
    $langSrc = src($root . '/lang/' . $guideLang . '.php');
    $keyPos = strpos($langSrc, "'cartReceiptGuideOrder' =>");
    $guideKeySrc = $keyPos === false ? '' : substr($langSrc, $keyPos, 700);
    check(
        'lang ' . $guideLang . ' has the order receipt guide with placeholders',
        $guideKeySrc !== ''
        && strpos($guideKeySrc, '{price}') !== false
        && strpos($guideKeySrc, '{card_number}') !== false
        && strpos($guideKeySrc, '{name_card}') !== false
    );
}

// --- The wallet purchase itself is unchanged ---
check('wallet purchase still debits atomically', strpos($purchaseSrc, 'UPDATE user SET Balance = Balance - :price') !== false);
check('wallet purchase still creates the panel user', strpos($purchaseSrc, '->createUser(') !== false);
check('wallet purchase response is unchanged', strpos($purchaseSrc, "'success' => true") !== false && strpos($purchaseSrc, '"order_id" => $randomString') !== false);

echo $fail === 0 ? "\nAll checks passed.\n" : "\n{$fail} FAILED\n";
exit($fail === 0 ? 0 : 1);
