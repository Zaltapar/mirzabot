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
check('gateway block routes payments through create_payment_report', substr_count($gateway, 'create_payment_report(') >= 12, 'count=' . substr_count($gateway, 'create_payment_report('));
check('gateway block checks payment_method_enabled', strpos($gateway, 'payment_method_enabled(') !== false);
check('gateway block validates top-up amounts against method limits', strpos($gateway, 'validate_topup_amount(') !== false);
check('gateway block derives an explicit purpose', strpos($gateway, '$purpose') !== false && strpos($gateway, "'order'") !== false && strpos($gateway, "'topup'") !== false);
check('gateway block maps get_step_payment_buy to order purpose', strpos($gateway, "'get_step_payment_buy'") !== false);
check('gateway block maps get_step_payment_service to order purpose', strpos($gateway, "'get_step_payment_service'") !== false);
check('gateway block uses the helper returned id_order', strpos($gateway, "\$payment['id_order']") !== false);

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

check(
    'all five amount checkpoints call validate_topup_amount',
    substr_count($index, 'validate_topup_amount(') >= 5,
    'count=' . substr_count($index, 'validate_topup_amount(')
);

$changeLocation = sliceBetween(
    $index,
    '$Balance_prim = $Pricechange - $user[\'Balance\'];',
    'update("user", "Processing_value", $Balance_prim, "id", $from_id);'
);
check('change-location shortfall validates top-up amount', strpos($changeLocation, 'validate_topup_amount(') !== false);
check('change-location shortfall routes to Add_Balance', strpos($changeLocation, 'Add_Balance') !== false);

$bulkShortfall = sliceBetween(
    $index,
    '$Balance_prims = $user[\'Balance\'] - $priceproduct;',
    'update("user", "Processing_value", $Balance_prim, "id", $from_id);'
);
check('bulk-buy shortfall validates top-up amount', strpos($bulkShortfall, 'validate_topup_amount(') !== false);
check('bulk-buy shortfall routes to Add_Balance', strpos($bulkShortfall, 'Add_Balance') !== false);

$extraVolumeShortfall = sliceBetween(
    $index,
    "} elseif (preg_match('/confirmaextras_(\\w+)/', \$datain, \$dataget)) {",
    'update("user", "Processing_value", $Balance_prim, "id", $from_id);'
);
check('extra-volume shortfall validates top-up amount', strpos($extraVolumeShortfall, 'validate_topup_amount(') !== false);
check('extra-volume shortfall routes to Add_Balance', strpos($extraVolumeShortfall, 'Add_Balance') !== false);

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
$statusPos = strpos($sendresidcart, "payment_Status'] == \"paid\"");
$cooldownPos = strpos($sendresidcart, '$timefivemin = time() - 120;');
check(
    'sendresidcart verifies ownership and status before the cooldown',
    $ownerPos !== false && $statusPos !== false && $cooldownPos !== false && $ownerPos < $cooldownPos && $statusPos < $cooldownPos
);

echo "\n" . ($failures === 0 ? 'PASS' : 'FAIL') . " ({$passed} passed, {$failures} failed)\n";
exit($failures === 0 ? 0 : 1);
