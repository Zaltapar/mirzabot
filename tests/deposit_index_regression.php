<?php
/**
 * Static regression checks for the deposit hardening wired into index.php.
 * No DB, no network. Run from the repo root:
 *
 *   php tests/deposit_index_regression.php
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

function src(string $relativePath): string
{
    global $repoRoot;
    $content = @file_get_contents($repoRoot . '/' . $relativePath);
    return $content === false ? '' : $content;
}

/**
 * Return the source between $start and $end ($start included). Returns an
 * empty string when either marker is missing so the related check fails.
 */
function sliceBetween(string $source, string $start, string $end): string
{
    $startPos = strpos($source, $start);
    if ($startPos === false) {
        return '';
    }
    $endPos = strpos($source, $end, $startPos + strlen($start));
    if ($endPos === false) {
        return '';
    }
    return substr($source, $startPos, $endPos - $startPos);
}

$index = src('index.php');
check('index.php is readable', $index !== '');

$depositEntry = sliceBetween(
    $index,
    '} elseif ($datain == "Add_Balance") {',
    '} elseif (in_array($user[\'step\'], ["get_step_payment"'
);
check('Add_Balance prompt uses deposit_limits_get', strpos($depositEntry, 'deposit_limits_get(') !== false);
check('Add_Balance area normalizes the entered amount', strpos($depositEntry, 'normalize_amount_input(') !== false);
check('Add_Balance area uses validate_topup_amount', strpos($depositEntry, 'validate_topup_amount(') !== false);
check('getprice no longer uses is_numeric($text)', strpos($depositEntry, 'is_numeric($text)') === false);
check('getprice no longer decodes minbalance/maxbalance JSON directly', strpos($depositEntry, 'json_decode(select("PaySetting"') === false);

$gatewayStart = '} elseif (in_array($user[\'step\'], ["get_step_payment"';
$gatewayEnd = "} elseif (preg_match('/^sendresidcart-(.*)/', \$datain, \$dataget)) {";
$gateway = sliceBetween($index, $gatewayStart, $gatewayEnd);
check('gateway branch block is extractable', $gateway !== '');

check('gateway block has no raw Payment_report insert', strpos($gateway, 'INSERT INTO Payment_report') === false);
check('gateway block never calls linkPaymentToOrder directly', strpos($gateway, 'linkPaymentToOrder') === false);

$purposeTernary = "\$purpose = in_array(\$user['step'], ['get_step_payment_buy', 'get_step_payment_service'], true) ? 'order' : 'topup';";
check('purpose ternary maps order steps to order and get_step_payment to topup', substr_count($gateway, $purposeTernary) === 1);

$createCall = "create_payment_report(\$from_id, \$amount, \$methodLabel, \$user['step'], \$purpose, \$user)";
check('all 12 gateway payments use create_payment_report with normalized amount', substr_count($gateway, $createCall) === 12, 'count=' . substr_count($gateway, $createCall));
check('no gateway payment passes raw Processing_value', strpos($gateway, "create_payment_report(\$from_id, \$user['Processing_value']") === false);

check(
    'gateway top-up validation uses normalized amount and method key',
    substr_count($gateway, 'validate_topup_amount($from_id, $amount, $methodKey)') === 1
);
check(
    'all 12 gateway order paths use deposit_method_limits_get',
    substr_count($gateway, 'deposit_method_limits_get($methodKey, (string) $user[\'agent\'])') === 12,
    'count=' . substr_count($gateway, 'deposit_method_limits_get($methodKey, (string) $user[\'agent\'])')
);
check(
    'gateway block has no raw per-gateway min/max setting reads',
    strpos($gateway, 'select("PaySetting", "ValuePay", "NamePay", "minbalance') === false
    && strpos($gateway, 'select("PaySetting", "ValuePay", "NamePay", "maxbalance') === false
    && strpos($gateway, "getPaySettingValue('minbalanceiranpay4'") === false
    && strpos($gateway, "getPaySettingValue('maxbalanceiranpay4'") === false
);
check('all 12 gateways use the helper returned id_order', substr_count($gateway, "\$randomString = \$payment['id_order'];") === 12, 'count=' . substr_count($gateway, "\$randomString = \$payment['id_order'];"));
check('gateway block checks payment_method_enabled', strpos($gateway, 'payment_method_enabled(') !== false);

$expectedLabels = [
    'cart to cart',
    'aqayepardakht',
    'zarinpal',
    'variza',
    'plisio',
    'nowpayment',
    'Currency Rial 1',
    'Currency Rial 2',
    'Currency Rial 3',
    'AbanGateway',
    'arze digital offline',
    'Star Telegram',
];
foreach ($expectedLabels as $label) {
    check('gateway label preserved: ' . $label, strpos($gateway, '"' . $label . '"') !== false);
}

$gatewayBranches = [
    'aqayepardakht' => ['} elseif ($datain == "aqayepardakht") {', '} elseif ($datain == "zarinpal") {', '$pay[\'status\'] != "success"'],
    'zarinpal' => ['} elseif ($datain == "zarinpal") {', '} elseif ($datain == "variza") {', '$pay[\'data\'][\'code\'] != 100'],
    'variza' => ['} elseif ($datain == "variza") {', '} elseif ($datain == "plisio") {', '!isset($pay[\'pay_url\'])'],
    'plisio' => ['} elseif ($datain == "plisio") {', '} elseif ($datain == "nowpayment") {', 'isset($pay[\'message\'])'],
    'nowpayment' => ['} elseif ($datain == "nowpayment") {', '} elseif ($datain == "iranpay1") {', '!isset($pay[\'id\'])'],
    'iranpay1' => ['} elseif ($datain == "iranpay1") {', '} elseif ($datain == "iranpay2") {', '$pay[\'status\'] != "100"'],
    'iranpay2' => ['} elseif ($datain == "iranpay2") {', '} elseif ($datain == "iranpay4") {', 'empty($cubepay[\'success\'])'],
    'iranpay4' => ['} elseif ($datain == "iranpay4") {', '} elseif ($datain == "iranpay3") {', 'empty($pay[\'success\'])'],
    'iranpay3' => ['} elseif ($datain == "iranpay3") {', '} elseif ($datain == "digitaltron") {', '!$paylink[\'success\']'],
    'startelegrams' => ['} elseif ($datain == "startelegrams") {', "} elseif (preg_match('/^sendresidcart-(.*)/', \$datain, \$dataget)) {", '$straCreateLink[\'ok\'] == false'],
];
$expireUpdate = 'update("Payment_report", "payment_Status", "expire", "id_order", $randomString);';
foreach ($gatewayBranches as $name => [$start, $end, $failureMarker]) {
    $branch = sliceBetween($index, $start, $end);
    check(
        $name . ' failure branch expires its payment',
        $branch !== '' && strpos($branch, $failureMarker) !== false && strpos($branch, $expireUpdate) !== false
    );
}
check(
    'exactly ten gateway failure branches expire their payment',
    substr_count($gateway, $expireUpdate) === 10,
    'count=' . substr_count($gateway, $expireUpdate)
);

check(
    'all five amount checkpoints call validate_topup_amount',
    substr_count($index, 'validate_topup_amount(') >= 5,
    'count=' . substr_count($index, 'validate_topup_amount(')
);

$changeLocation = sliceBetween(
    $index,
    '$gap = (int) round($Pricechange - $user[\'Balance\']);',
    'Editmessagetext($from_id, $message_id, $textbotlang[\'users\'][\'sell\'][\'noCredit\'], $step_payment);'
);
check('change-location shortfall computes an integer gap', strpos($changeLocation, '(int) round(') !== false);
check('change-location shortfall rejects non-positive gaps', strpos($changeLocation, '$gap > 0') !== false);
check('change-location shortfall validates top-up amount with shortfall context', strpos($changeLocation, "validate_topup_amount(\$from_id, \$gap, '', '', 'shortfall')") !== false);
check('change-location shortfall routes to Add_Balance', strpos($changeLocation, 'Add_Balance') !== false);
check('change-location shortfall stores the integer gap', strpos($changeLocation, 'update("user", "Processing_value", $gap, "id", $from_id);') !== false);

$bulkShortfall = sliceBetween(
    $index,
    '$gap = (int) round($priceproduct - $user[\'Balance\']);',
    'sendmessage($from_id, $textbotlang[\'users\'][\'sell\'][\'noCredit\'], $step_payment, \'HTML\');'
);
check('bulk-buy shortfall computes an integer gap', strpos($bulkShortfall, '(int) round(') !== false);
check('bulk-buy shortfall rejects non-positive gaps', strpos($bulkShortfall, '$gap > 0') !== false);
check('bulk-buy shortfall validates top-up amount with shortfall context', strpos($bulkShortfall, "validate_topup_amount(\$from_id, \$gap, '', '', 'shortfall')") !== false);
check('bulk-buy shortfall routes to Add_Balance', strpos($bulkShortfall, 'Add_Balance') !== false);
check('bulk-buy shortfall stores the integer gap', strpos($bulkShortfall, 'update("user", "Processing_value", $gap, "id", $from_id);') !== false);

$extraVolumeShortfall = sliceBetween(
    $index,
    '$gap = (int) round($volume - $user[\'Balance\']);',
    'sendmessage($from_id, $textbotlang[\'users\'][\'sell\'][\'noCredit\'], $step_payment, \'HTML\');'
);
check('extra-volume shortfall computes an integer gap', strpos($extraVolumeShortfall, '(int) round(') !== false);
check('extra-volume shortfall rejects non-positive gaps', strpos($extraVolumeShortfall, '$gap > 0') !== false);
check('extra-volume shortfall validates top-up amount with shortfall context', strpos($extraVolumeShortfall, "validate_topup_amount(\$from_id, \$gap, '', '', 'shortfall')") !== false);
check('extra-volume shortfall routes to Add_Balance', strpos($extraVolumeShortfall, 'Add_Balance') !== false);
check('extra-volume shortfall stores the integer gap', strpos($extraVolumeShortfall, 'update("user", "Processing_value", $gap, "id", $from_id);') !== false);

$getresid = sliceBetween(
    $index,
    '} elseif ($user[\'step\'] == "getresidcurrency") {',
    '} elseif ($user[\'step\'] == "cart_to_cart_user") {'
);
check('getresidcurrency handler is extractable', $getresid !== '');
check('getresidcurrency scopes the payment lookup to id_user', strpos($getresid, 'id_user = ?') !== false && strpos($getresid, 'id_order = ?') !== false);

$cartUser = sliceBetween(
    $index,
    '} elseif ($user[\'step\'] == "cart_to_cart_user") {',
    '} elseif ($datain == "Discount") {'
);
check('cart_to_cart_user handler is extractable', $cartUser !== '');
check('cart_to_cart_user scopes the payment lookup to id_user', strpos($cartUser, 'id_user = ?') !== false && strpos($cartUser, 'id_order = ?') !== false);

$sendresidcart = sliceBetween(
    $index,
    "} elseif (preg_match('/^sendresidcart-(.*)/', \$datain, \$dataget)) {",
    "} elseif (preg_match('/^sendresidarze-(.*)/', \$datain, \$dataget) and \$text_inline != null) {"
);
check('sendresidcart handler is extractable', $sendresidcart !== '');
$ownerPos = strpos($sendresidcart, "id_user'] !== (string) \$from_id");
$statusPos = strpos($sendresidcart, "in_array(\$paymentStatus, ['paid', 'reject', 'rejected', 'expire'], true)");
$cooldownPos = strpos($sendresidcart, '$timefivemin = time() - 120;');
check(
    'sendresidcart verifies ownership and terminal status before the cooldown',
    $ownerPos !== false && $statusPos !== false && $cooldownPos !== false && $ownerPos < $cooldownPos && $statusPos < $cooldownPos
);

echo "\n== direct-buy integer Toman ==\n";
check(
    'direct-buy price is rounded once before storage',
    strpos($index, '$priceproduct = (int) max(0, round((float) $priceproduct));') !== false
);
check(
    'direct-buy payable amount is integer Toman',
    strpos($index, '$Balance_prim = (int) max(0, round($priceproduct - (float) $user[\'Balance\']));') !== false
);
$fractionalPrice = 19999.6;
$roundedPrice = (int) max(0, round((float) $fractionalPrice));
$fractionalBalance = 1000.4;
$payable = (int) max(0, round($roundedPrice - (float) $fractionalBalance));
check(
    'fractional direct-buy price produces an integer payable amount',
    $roundedPrice === 20000 && $payable === 19000,
    "rounded={$roundedPrice} payable={$payable}"
);
check(
    'aqayepardakht/zarinpal/variza no longer hardcode a 5000 order minimum',
    strpos($gateway, "\$user['Processing_value'] < 5000") === false
);

echo "\n" . ($failures === 0 ? 'PASS' : 'FAIL') . " ({$passed} passed, {$failures} failed)\n";
exit($failures === 0 ? 0 : 1);
