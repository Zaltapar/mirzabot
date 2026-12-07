<?php
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void {
    global $fail;
    echo ($ok ? "[PASS] " : "[FAIL] ") . $name . "\n";
    if (!$ok) { $fail++; }
}
function src(string $path): string {
    $content = @file_get_contents($path);
    return $content === false ? '' : $content;
}
function between(string $source, string $start, string $end): string {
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
function stores_before_echo(string $source): bool {
    $stores = substr_count($source, 'mini_idempotency_store($pdo,');
    $echoes = substr_count($source, 'echo $responseJson;');
    if ($stores === 0 || $stores !== $echoes) {
        return false;
    }
    $lastStore = strrpos($source, 'mini_idempotency_store($pdo,');
    $lastEcho = strrpos($source, 'echo $responseJson;');
    return $lastStore !== false && $lastEcho !== false && $lastStore < $lastEcho;
}
$verify = src($root . '/api/verify.php');
$miniapp = src($root . '/api/miniapp.php');
$rate = src($root . '/lib/rate_limit.php');

$purchaseSrc = between($miniapp, 'function mini_purchase', 'function mini_owns_service');
$renewSrc = between($miniapp, 'function mini_renew', 'function mini_service_toggle');
$toggleSrc = between($miniapp, 'function mini_service_toggle', 'function mini_edit_note');
$channelSrc = between($miniapp, 'function mini_channel_check', 'function mini_terms(');
$usertestSrc = between($miniapp, 'function mini_usertest', 'function mini_logout');
$topupSrc = between($miniapp, 'function mini_wallet_topup', 'function mini_payment_history');

check('verify uses the shared rate limiter', strpos($verify, 'rate_limit_check(') !== false);
check('verify rate-limits by telegram id and ip', strpos($verify, "'verify'") !== false && strpos($verify, "'verify_ip'") !== false);
check('verify rejects future auth_date with skew', strpos($verify, 'auth_date') !== false && strpos($verify, 'time() + 300') !== false);
check('token rotation is conditional', strpos($verify, 'token_expires_at') !== false && strpos($verify, "IS NULL OR") !== false);
$verifyReRead = false;
foreach (explode("\n", $verify) as $verifyLine) {
    if (strpos($verifyLine, "select('user'") !== false && strpos($verifyLine, "'cache' => false") !== false) {
        $verifyReRead = true;
        break;
    }
}
check('token is re-read after rotation', $verifyReRead);
check('rate limiter hashes identifiers', strpos($rate, 'hash(') !== false);
check('rate limiter cleans old windows', strpos($rate, 'DELETE FROM rate_limits') !== false);
check('rate limiter fails open on database errors', strpos($rate, 'try {') !== false && strpos($rate, 'catch (Throwable') !== false && strpos($rate, "'allowed' => true") !== false && strpos($rate, 'error_log(') !== false);
check('miniapp enforces token expiry', strpos($miniapp, 'token_expires_at') !== false);
check('miniapp has a logout action', strpos($miniapp, "'logout'") !== false && strpos($miniapp, 'mini_logout(') !== false);
check('miniapp writes an audit log entry', strpos($miniapp, 'logApiRequest(') !== false);

// --- Idempotency ---
check('purchase uses an idempotency key', strpos($miniapp, 'HTTP_IDEMPOTENCY_KEY') !== false || strpos($miniapp, 'idempotency_key') !== false);
check('idempotency stores responses', strpos($miniapp, 'INSERT INTO idempotency_keys') !== false);
check('idempotency replays stored responses', strpos($miniapp, 'idem_hash') !== false);
$claimSrc = between($miniapp, 'function mini_idempotency_claim', 'function mini_idempotency_store');
check('idempotency claim tolerates a missing table', strpos($claimSrc, 'try {') !== false && strpos($claimSrc, 'catch (Throwable') !== false);
check('only a successful purchase is stored', substr_count($purchaseSrc, 'mini_idempotency_store($pdo,') === 1);
check('idempotent replay returns HTTP 200 with the stored body', strpos($purchaseSrc, "'state'] === 'replay'") !== false && strpos($purchaseSrc, 'http_response_code(200)') !== false && strpos($purchaseSrc, "\$idem['response']") !== false);
check('purchase stores the response before echoing it', stores_before_echo($purchaseSrc));
check('renew claims an idempotency key', strpos($renewSrc, 'mini_idempotency_claim($pdo,') !== false && strpos($renewSrc, "'renew'") !== false);
check('wallet topup claims an idempotency key', strpos($topupSrc, 'mini_idempotency_claim($pdo,') !== false && strpos($topupSrc, "'wallet_topup'") !== false);
check('usertest claims an idempotency key', strpos($usertestSrc, 'mini_idempotency_claim($pdo,') !== false && strpos($usertestSrc, "'usertest'") !== false);
check('renew stores only the successful response, before echoing', substr_count($renewSrc, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($renewSrc));
check('wallet topup stores successful responses before echoing', stores_before_echo($topupSrc));
check('usertest stores only the successful response, before echoing', substr_count($usertestSrc, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($usertestSrc));

// --- Task 5: wallet top-up and payment history ---
check('miniapp exposes wallet_topup', strpos($miniapp, 'mini_wallet_topup(') !== false && strpos($miniapp, "'wallet_topup'") !== false);
check('miniapp exposes payment_history', strpos($miniapp, 'mini_payment_history(') !== false);
check('wallet topup validates amount and method', strpos($miniapp, 'validate_topup_amount(') !== false && strpos($miniapp, 'payment_method_enabled(') !== false);
check('wallet topup reuses gateway creators', strpos($miniapp, 'createPayZarinpal(') !== false && strpos($miniapp, 'createPayaqayepardakht(') !== false);
check('wallet topup rejects non-scalar request fields', strpos($topupSrc, 'is_int(') !== false && strpos($topupSrc, 'is_string(') !== false);
check('wallet topup uses the real gateway response keys', strpos($topupSrc, "['data']") !== false && strpos($topupSrc, "['authority']") !== false && strpos($topupSrc, "['transid']") !== false && strpos($topupSrc, "['pay_url']") !== false);
check('wallet topup stores the zarinpal authority for verification', strpos($topupSrc, 'dec_not_confirmed') !== false);
check('card-to-card returns the card info and bot receipt link', strpos($topupSrc, 'card_number') !== false && strpos($topupSrc, 't.me/') !== false);
check('card-to-card refuses when no card is configured', strpos($topupSrc, 'Card-to-card payment is not available right now') !== false);
check('card-to-card arms the receipt handler with step and order id', strpos($topupSrc, "step('cart_to_cart_user'") !== false && strpos($topupSrc, 'update("user", "Processing_value", $orderId') !== false);
check('payment history is scoped to the authenticated user', strpos(between($miniapp, 'function mini_payment_history', 'match ($action)'), 'id_user = ?') !== false && strpos(between($miniapp, 'function mini_payment_history', 'match ($action)'), '$usercheck') !== false);

// --- Task 6: renew reusing the extend flow ---
check('miniapp exposes renew', strpos($miniapp, 'mini_renew(') !== false && strpos($miniapp, "'renew'") !== false);
check('renew reuses the extend flow', strpos($miniapp, '->extend(') !== false && strpos($miniapp, 'deductBalance(') !== false);
check('renew refunds when the panel fails', strpos($miniapp, 'addBalance(') !== false);
check('renew guards request fields', strpos($renewSrc, 'is_string($data[\'username\'])') !== false && strpos($renewSrc, 'is_numeric($rawCustom[\'volume_gb\'])') !== false);
check('renew refunds on panel exception and failure', substr_count($renewSrc, 'addBalance(') >= 2);
check('renew records the paid extension', strpos($renewSrc, "'extend_user'") !== false && strpos($renewSrc, "'paid'") !== false);
check('renew reuses the shared panel visibility check', strpos($renewSrc, 'mini_panel_visible($panel, $usercheck)') !== false);
check('renew only sells enabled products', strpos($renewSrc, "status_product != 'disable'") !== false);
check('renew persists the new period on the invoice', strpos($renewSrc, 'update("invoice", "Service_time"') !== false && strpos($renewSrc, 'update("invoice", "Volume"') !== false);
$renewExpirePos = strpos($renewSrc, 'is_numeric($fresh[\'expire\']');
$renewServiceTimePos = strpos($renewSrc, 'update("invoice", "Service_time"');
check(
    'renew keeps Service_time at least the live panel expiry',
    strpos($renewSrc, 'ceil(($expire - $timeSell) / 86400)') !== false
    && strpos($renewSrc, 'max($serviceTime,') !== false
);
check('renew does not move time_sell', strpos($renewSrc, 'update("invoice", "time_sell"') === false);
check(
    'renew writes Service_time only after resolving the live expiry',
    $renewExpirePos !== false && $renewServiceTimePos !== false && $renewExpirePos < $renewServiceTimePos
);
check('renew uses a checked service_other insert', strpos($renewSrc, 'INSERT IGNORE INTO service_other') === false && strpos($renewSrc, 'INSERT INTO service_other') !== false && strpos($renewSrc, 'CRITICAL') !== false && strpos($renewSrc, 'bookkeeping') !== false);

// --- Task 7: service toggle guard and purchase gates ---
check('toggle accepts only active/disabled invoice status', strpos($toggleSrc, "in_array(\$invoiceStatus, ['active', 'disabled'], true)") !== false && strpos($toggleSrc, '$terminalStatuses') === false && strpos($toggleSrc, 'service_not_toggleable') !== false);
check('toggle validates its request fields as scalars', strpos($toggleSrc, "mini_scalar_str(\$data, 'username')") !== false && strpos($toggleSrc, "mini_scalar_str(\$data, 'active')") !== false);
check('toggle checks live expiry and remaining traffic', strpos($toggleSrc, "\$live['expire']") !== false && strpos($toggleSrc, '$liveExpire') !== false && strpos($toggleSrc, 'data_limit') !== false && strpos($toggleSrc, 'used_traffic') !== false);
check('purchase reuses the shared panel visibility check', strpos($purchaseSrc, 'mini_panel_visible($panel, $usercheck)') !== false);
check('purchase validates panel and product ids as scalars', strpos($purchaseSrc, "mini_scalar_str(\$data, 'country_id')") !== false && strpos($purchaseSrc, "mini_scalar_str(\$data, 'service_id')") !== false);
check('purchase enforces terms', strpos($miniapp, 'terms_required') !== false);
check('purchase enforces channel membership', strpos($miniapp, 'channel_required') !== false);
check('purchase enforces feature flags', strpos($miniapp, 'feature_disabled') !== false);

// --- Task 8: catalog visibility, scalar validation, language, ownership and usertest ---
check('catalog checks panel visibility', strpos($miniapp, 'mini_panel_visible(') !== false);
check('scalar inputs are validated', strpos($miniapp, 'mini_scalar_str(') !== false && strpos($miniapp, 'mini_scalar_int(') !== false);
check('language is loaded for the caller from the supported whitelist', strpos($miniapp, "\$supportedLanguages = ['fa', 'en', 'ru', 'zh', 'ar']") !== false && strpos($miniapp, 'in_array($userLang, $supportedLanguages, true)') !== false && strpos($miniapp, 'languagechange(null, $userLang)') !== false);
check('ownership ignores removed historical usernames', strpos($miniapp, "Status IS NULL OR LOWER(Status) NOT IN ('removebyadmin', 'removebyuser')") !== false && strpos($miniapp, 'ORDER BY time_sell DESC LIMIT 1') !== false);
check('usertest restores the attempt limit on failure', strpos($usertestSrc, '$attemptLimit - 1') !== false && strpos($usertestSrc, 'update("user", "limit_usertest", $attemptLimit, "id", $user_id)') !== false);

// --- Services list stays fast: cached panel data only ---
$invoicesSrc = between($miniapp, 'function mini_invoices', 'function mini_service');
$serviceSrc = between($miniapp, 'function mini_service', 'function mini_user_info');
check('services list reads only cached panel data', strpos($invoicesSrc, 'panelUserStale(') !== false);
check('services list never fetches from the panel', strpos($invoicesSrc, 'panelUserCached(') === false && strpos($invoicesSrc, '->DataUser(') === false);
check('services list falls back to the invoice status with a cached marker', strpos($invoicesSrc, 'Service_location,Status FROM invoice') !== false && strpos($invoicesSrc, 'mini_invoice_db_status(') !== false && strpos($invoicesSrc, "'cached' => \$hasSnapshot") !== false && strpos(between($miniapp, 'function mini_invoice_db_status', 'function mini_invoices'), "strtolower(trim((string) (\$invoice['Status'] ?? '')))") !== false);
check('service detail still fetches live panel data', strpos($serviceSrc, 'panelUserCached(') !== false);

// --- Channel gate ---
check('channel check writes the joinchannel gate for the purchase flow', strpos($channelSrc, 'update("user", "joinchannel"') !== false && strpos($channelSrc, '"active"') !== false);

echo $fail === 0 ? "\nALL MINIAPP CHECKS PASSED\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
