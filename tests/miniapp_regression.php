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
$functions = src($root . '/function.php');
$rate = src($root . '/lib/rate_limit.php');

$purchaseSrc = between($miniapp, 'function mini_purchase', 'function mini_owns_service');
// R-06: the auto-renew actions sit between mini_renew and mini_service_toggle,
// so the renew slice ends at the new resolver (the store-count pin at :109
// depends on this anchor).
$renewSrc = between($miniapp, 'function mini_renew', 'function mini_auto_extend_resolve');
$toggleSrc = between($miniapp, 'function mini_service_toggle', 'function mini_edit_note');
$channelSrc = between($miniapp, 'function mini_channel_check', 'function mini_terms(');
$usertestSrc = between($miniapp, 'function mini_usertest', 'function mini_logout');
$topupSrc = between($miniapp, 'function mini_wallet_topup', 'function mini_payment_history');

check('verify uses the shared rate limiter', strpos($verify, 'rate_limit_check(') !== false);
check('verify rate-limits by telegram id and ip', strpos($verify, "'verify'") !== false && strpos($verify, "'verify_ip'") !== false);
check('verify rejects future auth_date with skew', strpos($verify, 'auth_date') !== false && strpos($verify, 'time() + 300') !== false);
// Token issuance was extracted into the shared helper (browser-mode Task 3);
// the conditional rotation and the uncached re-read now live in api/login_widget.php.
$tokenHelper = src($root . '/api/login_widget.php');
check('token rotation is conditional', strpos($tokenHelper, 'token_expires_at') !== false && strpos($tokenHelper, "IS NULL OR") !== false);
$tokenHelperReRead = false;
foreach (explode("\n", $tokenHelper) as $verifyLine) {
    if (strpos($verifyLine, "select('user'") !== false && strpos($verifyLine, "'cache' => false") !== false) {
        $tokenHelperReRead = true;
        break;
    }
}
check('token is re-read after rotation', $tokenHelperReRead);
check('verify issues tokens through the shared helper', strpos($verify, 'issue_miniapp_token(') !== false);
check('rate limiter hashes identifiers', strpos($rate, 'hash(') !== false);
check('rate limiter cleans old windows', strpos($rate, 'DELETE FROM rate_limits') !== false);
check('rate limiter fails open on database errors', strpos($rate, 'try {') !== false && strpos($rate, 'catch (Throwable') !== false && strpos($rate, "'allowed' => true") !== false && strpos($rate, 'error_log(') !== false);

// --- Referral start payloads ---
// Invite links may carry the inviter's codeInvitation (the bot's own account
// page shares it), so index.php must resolve that code to the owning user id
// before the numeric referral guard runs.
$index = src($root . '/index.php');
$startAffiliateSrc = between($index, 'if (strpos($text, "/start ")', "if (intval(\$user['verify']) == 0");
check(
    'start resolves a non-numeric invite payload from codeInvitation',
    strpos($startAffiliateSrc, 'select("user", "id", "codeInvitation", $affiliatesid') !== false
);
check(
    'start only resolves non-empty non-numeric payloads as invite codes',
    strpos($startAffiliateSrc, "if (\$affiliatesid !== '' && !ctype_digit(\$affiliatesid))") !== false
);
$codeResolvePos = strpos($startAffiliateSrc, 'select("user", "id", "codeInvitation"');
$numericGuardPos = strpos($startAffiliateSrc, 'is_numeric($affiliatesid) && rowExists("user", "id", $affiliatesid)');
check(
    'start resolves invite codes before the numeric referral guard',
    $codeResolvePos !== false && $numericGuardPos !== false && $codeResolvePos < $numericGuardPos
);
check(
    'start keeps the numeric referral path and self-referral guard',
    strpos($startAffiliateSrc, 'if ($affiliatesid == $from_id)') !== false
    && strpos($startAffiliateSrc, 'maybeRewardReferrer($affiliatesid, $addcountaffiliates)') !== false
);
check('miniapp enforces token expiry', strpos($miniapp, 'token_expires_at') !== false);
check('miniapp has a logout action', strpos($miniapp, "'logout'") !== false && strpos($miniapp, 'mini_logout(') !== false);
check('miniapp writes an audit log entry', strpos($miniapp, 'logApiRequest(') !== false);

// --- Idempotency ---
check('purchase uses an idempotency key', strpos($miniapp, 'HTTP_IDEMPOTENCY_KEY') !== false || strpos($miniapp, 'idempotency_key') !== false);
check('idempotency stores responses', strpos($miniapp, 'INSERT INTO idempotency_keys') !== false);
check('idempotency replays stored responses', strpos($miniapp, 'idem_hash') !== false);
$claimSrc = between($miniapp, 'function mini_idempotency_claim', 'function mini_idempotency_store');
check('idempotency claim tolerates a missing table', strpos($claimSrc, 'try {') !== false && strpos($claimSrc, 'catch (Throwable') !== false);
// Both purchase modes (wallet and card-to-card) store exactly their own
// successful response; failures return before the store.
check('only a successful purchase is stored', substr_count($purchaseSrc, 'mini_idempotency_store($pdo,') === 2);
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
$cardReceiptSrc = between($topupSrc, "\$obj['card_number']", '$responseJson = json_encode');
$cardStepPos = strpos($cardReceiptSrc, "step('cart_to_cart_user'");
$cardSendPos = strpos($cardReceiptSrc, 'sendmessage(');
$cardGuidePos = strpos($topupSrc, 'cartReceiptGuide');
check('card-to-card sends exactly one receipt guide', $cardReceiptSrc !== '' && substr_count($topupSrc, 'sendmessage(') === 1 && strpos($cardReceiptSrc, 'cartReceiptGuide') !== false);
check('card-to-card receipt guide includes formatted amount, card and holder', strpos($cardReceiptSrc, "'{price}' => number_format(\$amount)") !== false && strpos($cardReceiptSrc, "'{card_number}' => htmlspecialchars(\$obj['card_number']") !== false && strpos($cardReceiptSrc, "'{name_card}' => htmlspecialchars(\$obj['card_name']") !== false);
check('card-to-card sends the guide after arming the receipt step', $cardStepPos !== false && $cardSendPos !== false && $cardStepPos < $cardSendPos);
check('card-to-card honors the card protection setting', strpos($cardReceiptSrc, 'card_protect_content') !== false && strpos($cardReceiptSrc, 'protect_content') !== false);
check('card-to-card never sends the guide on replay or payment failure', $cardGuidePos !== false && $cardGuidePos > strpos($topupSrc, "'state'] === 'replay'") && $cardGuidePos > strpos($topupSrc, 'if (!($payment[\'ok\'] ?? false)'));
foreach (['fa', 'en', 'ru', 'zh'] as $guideLang) {
    $langSrc = src($root . '/lang/' . $guideLang . '.php');
    $keyPos = strpos($langSrc, "'cartReceiptGuide' =>");
    $guideKeySrc = $keyPos === false ? '' : substr($langSrc, $keyPos, 600);
    check(
        'lang ' . $guideLang . ' has the card receipt guide with placeholders',
        $guideKeySrc !== ''
        && strpos($guideKeySrc, '{price}') !== false
        && strpos($guideKeySrc, '{card_number}') !== false
        && strpos($guideKeySrc, '{name_card}') !== false
    );
}

// Behavioral: the card-to-card top-up sends exactly one guide for a newly
// created payment, honors card protection, and stays silent on replay/errors.
$topupFn = extractFunction($miniapp, 'mini_wallet_topup');
if ($topupFn === '') {
    check('wallet topup function is extractable', false);
} else {
    if (!class_exists('MiniTopupFakeStmt')) {
        class MiniTopupFakeStmt
        {
            public function execute() { return true; }
            public function fetch($mode = null)
            {
                return $GLOBALS['topupCard'] ?? ['cardnumber' => '6037-1234-5678', 'namecard' => 'Ali & Co'];
            }
        }
        class MiniTopupFakePdo
        {
            public function prepare($sql) { return new MiniTopupFakeStmt(); }
        }
    }
    if (!function_exists('step')) {
        function step($name, $chatId = null)
        {
            $GLOBALS['topupEvents'][] = 'step';
            return true;
        }
    }
    if (!function_exists('sendmessage')) {
        function sendmessage($chat_id, $text, $keyboard, $parse_mode, $bot_token = null)
        {
            $GLOBALS['topupEvents'][] = 'send';
            $GLOBALS['topupSends'][] = ['text' => $text, 'parse_mode' => $parse_mode];
            return ['ok' => true];
        }
    }
    if (!function_exists('telegram')) {
        function telegram($method, $datas = [], $token = null, $allowEmojiFallback = true)
        {
            $GLOBALS['telegramCalls'][] = ['method' => $method, 'data' => $datas];
            $GLOBALS['topupEvents'][] = 'telegram';
            return $GLOBALS['telegramResponse'] ?? null;
        }
    }
    if (!function_exists('update')) {
        function update($table, $field, $newValue, $whereField = null, $whereValue = null)
        {
            $GLOBALS['channelUpdates'][] = [$table, $field, $newValue, $whereField, $whereValue];
            $GLOBALS['topupEvents'][] = 'update';
            return true;
        }
    }
    if (!function_exists('payment_method_enabled')) {
        function payment_method_enabled($method) { return true; }
    }
    if (!function_exists('validate_topup_amount')) {
        function validate_topup_amount($userId, $amount, $method, $extra = '', $source = '') { return ['ok' => true]; }
    }
    if (!function_exists('create_payment_report')) {
        function create_payment_report($userId, $amount, $label, $step, $purpose, $user) { return $GLOBALS['topupPayment']; }
    }
    if (!function_exists('mini_idempotency_key')) {
        function mini_idempotency_key(array $data): string { return 'topup-key-1'; }
    }
    if (!function_exists('mini_idempotency_claim')) {
        function mini_idempotency_claim($pdo, string $userId, string $action, string $key): array { return $GLOBALS['topupClaim']; }
    }
    if (!function_exists('mini_idempotency_store')) {
        function mini_idempotency_store($pdo, string $userId, string $action, string $key, string $response): void
        {
            $GLOBALS['topupStored'][] = $response;
        }
    }
    eval($topupFn);
    $runTopup = function (array $claim, array $payment, string $protect, ?array $card = null): array {
        $GLOBALS['topupClaim'] = $claim;
        $GLOBALS['topupPayment'] = $payment;
        $GLOBALS['topupCard'] = $card ?? ['cardnumber' => '6037-1234-5678', 'namecard' => 'Ali & Co'];
        $GLOBALS['setting'] = ['card_protect_content' => $protect];
        $GLOBALS['textbotlang'] = ['textbot' => ['cartReceiptGuide' => 'Pay {price} Toman to {card_number} ({name_card}) and send the receipt photo.']];
        $GLOBALS['usercheck'] = ['id' => '42'];
        $GLOBALS['usernamebot'] = '@mirzabot';
        $GLOBALS['pdo'] = new MiniTopupFakePdo();
        $GLOBALS['topupSends'] = [];
        $GLOBALS['topupEvents'] = [];
        $GLOBALS['topupStored'] = [];
        $GLOBALS['telegramCalls'] = [];
        $GLOBALS['channelUpdates'] = [];
        ob_start();
        mini_wallet_topup(['amount' => 50000, 'method' => 'cart_to_offline'], 'POST');
        $raw = (string) ob_get_clean();
        return [
            'raw' => $raw,
            'json' => json_decode($raw, true),
            'sends' => $GLOBALS['topupSends'],
            'events' => $GLOBALS['topupEvents'],
            'telegram' => $GLOBALS['telegramCalls'],
            'stored' => $GLOBALS['topupStored'],
        ];
    };
    $newProtected = $runTopup(['state' => 'new', 'response' => null], ['ok' => true, 'id_order' => 'ORD1'], '1');
    $guideText = (string) ($newProtected['telegram'][0]['data']['text'] ?? '');
    check(
        'topup guide behavior: one protected message for a new payment',
        count($newProtected['telegram']) === 1
        && ($newProtected['telegram'][0]['data']['protect_content'] ?? false) === true
        && $newProtected['sends'] === []
    );
    check(
        'topup guide behavior: formatted amount, card, escaped holder and photo instruction',
        strpos($guideText, '50,000') !== false
        && strpos($guideText, '6037-1234-5678') !== false
        && strpos($guideText, 'Ali &amp; Co') !== false
        && strpos($guideText, 'receipt photo') !== false
    );
    check(
        'topup guide behavior: step and order are armed before sending',
        $newProtected['events'] === ['step', 'update', 'telegram']
        && $newProtected['json']['status'] === true
        && ($newProtected['json']['obj']['order_id'] ?? '') === 'ORD1'
        && strpos($newProtected['raw'], '"receipt_url"') !== false
    );
    check('topup guide behavior: the response is stored unchanged', count($newProtected['stored']) === 1 && $newProtected['stored'][0] === $newProtected['raw']);
    $newUnprotected = $runTopup(['state' => 'new', 'response' => null], ['ok' => true, 'id_order' => 'ORD2'], '0');
    check(
        'topup guide behavior: protection off uses the shared sendmessage helper',
        count($newUnprotected['sends']) === 1
        && $newUnprotected['telegram'] === []
        && strpos((string) $newUnprotected['sends'][0]['text'], '50,000') !== false
    );
    $replay = $runTopup(['state' => 'replay', 'response' => '{"status":true,"msg":"stored"}'], ['ok' => true, 'id_order' => 'ORD3'], '1');
    check(
        'topup guide behavior: replay sends nothing and returns the stored body',
        $replay['sends'] === [] && $replay['telegram'] === [] && $replay['raw'] === '{"status":true,"msg":"stored"}'
    );
    $failed = $runTopup(['state' => 'new', 'response' => null], ['ok' => false, 'message' => 'Payment failed'], '1');
    check('topup guide behavior: payment failure sends nothing', $failed['sends'] === [] && $failed['telegram'] === [] && $failed['json']['status'] === false);
    $noCard = $runTopup(['state' => 'new', 'response' => null], ['ok' => true, 'id_order' => 'ORD4'], '1', ['cardnumber' => '', 'namecard' => '']);
    check('topup guide behavior: missing card sends nothing', $noCard['sends'] === [] && $noCard['telegram'] === []);
}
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

// --- Extra volume/time purchase ---
$extraConfigSrc = between($miniapp, 'function mini_extra_config', 'function mini_extra_service_state');
$extraStateSrc = between($miniapp, 'function mini_extra_service_state', 'function mini_extra_price');
$extraOptionsSrc = between($miniapp, 'function mini_extra_options', 'function mini_extra_purchase');
$extraPurchaseSrc = between($miniapp, 'function mini_extra_purchase', 'function mini_renew');
check('miniapp exposes extra_options and extra_purchase', strpos($miniapp, "'extra_options' => mini_extra_options(") !== false && strpos($miniapp, "'extra_purchase' => mini_extra_purchase(") !== false);
check('extra options check ownership', strpos($extraOptionsSrc, 'mini_owns_service(') !== false);
check('extra purchase checks ownership', strpos($extraPurchaseSrc, 'mini_owns_service(') !== false);
check('extra options read the main bot switches', strpos($extraConfigSrc, 'extravol_status') !== false && strpos($extraConfigSrc, 'extratime_status') !== false && strpos($extraConfigSrc, 'status_extend') !== false);
check('extra options price by role', strpos($extraConfigSrc, "panelAgentValue(\$panel['priceextravolume']") !== false && strpos($extraConfigSrc, "panelAgentValue(\$panel['priceextratime']") !== false);
check('extra options expose the panel limits', strpos($extraConfigSrc, "panelAgentValue(\$panel['maxvolume']") !== false && strpos($extraConfigSrc, "panelAgentValue(\$panel['maxtime']") !== false);
check('extra purchase validates type and amount as scalars', strpos($extraPurchaseSrc, "mini_scalar_str(\$data, 'type')") !== false && strpos($extraPurchaseSrc, "mini_scalar_int(\$data, 'amount')") !== false && strpos($extraPurchaseSrc, "['volume', 'time']") !== false);
check('extra purchase only accepts the bot service states', strpos($extraPurchaseSrc, 'mini_extra_service_state(') !== false && strpos($extraStateSrc, "'send_on_hold'") !== false && strpos($extraStateSrc, "'active'") !== false);
check('extra purchase debits atomically', strpos($extraPurchaseSrc, 'deductBalance(') !== false);
check('extra purchase reports the shortfall', strpos($extraPurchaseSrc, "'insufficient_balance'") !== false && strpos($extraPurchaseSrc, "'shortfall'") !== false);
check('extra purchase refunds panel failures', substr_count($extraPurchaseSrc, 'addBalance(') >= 2);
check('extra purchase calls the panel extra flows', strpos($extraPurchaseSrc, '->extra_volume(') !== false && strpos($extraPurchaseSrc, '->extra_time(') !== false);
check('extra purchase records the purchase like the bot', strpos($extraPurchaseSrc, "'extra_user'") !== false && strpos($extraPurchaseSrc, "'extra_time_user'") !== false && strpos($extraPurchaseSrc, "'volume_value'") !== false && strpos($extraPurchaseSrc, "'priceـper_gig'") !== false && strpos($extraPurchaseSrc, "'priceـper_day'") !== false && strpos($extraPurchaseSrc, "'old_volume'") !== false && strpos($extraPurchaseSrc, "'expire_old'") !== false);
check('extra purchase returns the updated service summary', strpos($extraPurchaseSrc, 'mini_extra_service_summary(') !== false && strpos($extraPurchaseSrc, "'service' =>") !== false && strpos(between($miniapp, 'function mini_extra_service_summary', 'function mini_extra_options'), "'remaining_traffic_gb'") !== false);
check('extra purchase claims and stores idempotency', strpos($extraPurchaseSrc, 'mini_idempotency_claim($pdo,') !== false && strpos($extraPurchaseSrc, "'extra_purchase'") !== false && substr_count($extraPurchaseSrc, 'mini_idempotency_store($pdo,') === 1);
check('extra purchase stores the response before echoing it', stores_before_echo($extraPurchaseSrc));
check('extra purchase does not leak panel credentials', strpos($extraPurchaseSrc, 'password_panel') === false && strpos($extraPurchaseSrc, 'username_panel') === false && strpos($extraOptionsSrc, 'password_panel') === false);

// Behavioral: the extra config/price helpers with a stubbed role lookup.
if (!function_exists('panelAgentValue')) {
    function panelAgentValue($json, $agent, $default = 0)
    {
        $decoded = json_decode((string) $json, true);
        return is_array($decoded) && array_key_exists($agent, $decoded) ? $decoded[$agent] : $default;
    }
}
$extraConfigFn = extractFunction($miniapp, 'mini_extra_config');
$extraPriceFn = extractFunction($miniapp, 'mini_extra_price');
$extraStateFn = extractFunction($miniapp, 'mini_extra_service_state');
if ($extraConfigFn === '' || $extraPriceFn === '' || $extraStateFn === '') {
    check('extra helpers are extractable from miniapp.php', false);
} else {
    eval($extraConfigFn);
    eval($extraPriceFn);
    eval($extraStateFn);
    $extraPanel = [
        'status_extend' => 'on_extend',
        'extravol_status' => 'onextravol',
        'extratime_status' => 'offextratime',
        'priceextravolume' => '{"f":"4000","n":"3000","n2":"2000"}',
        'priceextratime' => '{"f":"5000","n":"4000","n2":"3000"}',
        'maxvolume' => '{"f":"100","n":"50","n2":"25"}',
        'maxtime' => '{"f":"30","n":"20","n2":"10"}',
    ];
    $extraOffer = mini_extra_config($extraPanel, 'f');
    check('extra config: volume uses the role price and panel limit', $extraOffer['volume'] === ['enabled' => true, 'unit_price' => 4000, 'min' => 1, 'max' => 100]);
    check('extra config: a disabled switch hides the time offer', $extraOffer['time']['enabled'] === false && $extraOffer['time']['unit_price'] === 5000 && $extraOffer['time']['max'] === 30);
    check('extra config: another role gets its own price', mini_extra_config($extraPanel, 'n2')['volume']['unit_price'] === 2000);
    check('extra config: a missing role key disables the offer', mini_extra_config($extraPanel, 'unknown')['volume']['enabled'] === false);
    $extraOff = mini_extra_config(array_merge($extraPanel, ['status_extend' => 'off_extend']), 'f');
    check('extra config: off_extend disables both offers', $extraOff['volume']['enabled'] === false && $extraOff['time']['enabled'] === false);
    check('extra config: a zero price disables the offer', mini_extra_config(array_merge($extraPanel, ['priceextravolume' => '{"f":"0"}']), 'f')['volume']['enabled'] === false);
    check('extra config: a zero limit means no configured maximum', mini_extra_config(array_merge($extraPanel, ['maxvolume' => '{"f":"0"}']), 'f')['volume']['max'] === 0);
    check('extra price: no discount is unit price x amount', mini_extra_price(4000, 3, 0) === 12000);
    check('extra price: the account discount is applied', mini_extra_price(4000, 3, 10) === 10800);
    check('extra price: a huge discount never goes negative', mini_extra_price(4000, 3, 150) === 0);
    check('extra state: live states are purchasable', mini_extra_service_state('active') && mini_extra_service_state('send_on_hold'));
    check('extra state: removed and unpaid services are rejected', !mini_extra_service_state('removebyuser') && !mini_extra_service_state('unpaid'));
}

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

// --- Agent console: role fields and overview ---
$agentContextSrc = between($miniapp, 'function mini_agent_context', 'function mini_agent_overview');
$agentOverviewSrc = between($miniapp, 'function mini_agent_overview', 'function mini_invoice_time_ts');
$userInfoSrc = between($miniapp, 'function mini_user_info', 'function mini_countries');
check('agent overview action is registered', strpos($miniapp, "'agent_overview' => mini_agent_overview(") !== false);
check('agent context re-reads the caller uncached', strpos($agentContextSrc, "'cache' => false") !== false);
check('agent context gates on the representative roles', strpos($agentContextSrc, 'in_array(') !== false && strpos($agentContextSrc, "['n', 'n2']") !== false);
check('agent context loads only the caller botsaz row', strpos($agentContextSrc, 'SELECT * FROM botsaz WHERE id_user = ? LIMIT 1') !== false);
check('agent overview rejects non-representatives', strpos($agentOverviewSrc, 'mini_agent_context()') !== false && strpos($agentOverviewSrc, "'not_agent'") !== false);
check('agent overview exposes the sale limits', strpos($agentOverviewSrc, 'agent_sale_limits_get(') !== false && strpos($agentOverviewSrc, "'remaining' =>") !== false);
$botPublicSrc = between($agentOverviewSrc, '$botPublic = [', '];');
check(
    'agent overview exposes only public bot fields',
    strpos($botPublicSrc, "'username' =>") !== false
    && strpos($botPublicSrc, "'exists' =>") !== false
    && strpos($botPublicSrc, "'webhook_configured' =>") !== false
    && strpos($botPublicSrc, "'time' =>") !== false
    && strpos($botPublicSrc, 'bot_token') === false
    && strpos($botPublicSrc, 'webhook_secret') === false
);
check('agent overview never echoes the bot token', strpos($agentOverviewSrc, 'bot_token') === false);
check(
    'agent overview only uses the webhook secret as a boolean',
    substr_count($agentOverviewSrc, 'webhook_secret') === 1
    && strpos($agentOverviewSrc, "(string) (\$botsaz['webhook_secret'] ?? '') !== ''") !== false
    && preg_match('~[\'"]webhook_secret[\'"]\s*=>~', $agentOverviewSrc) === 0
);
check('user_info exposes the raw role and is_agent', strpos($userInfoSrc, "'agent' =>") !== false && strpos($userInfoSrc, "'is_agent' =>") !== false);

// --- Agent console: stats and deposits ---
$invoiceTimeSrc = between($miniapp, 'function mini_invoice_time_ts', 'function mini_agent_sales_series');
$agentSeriesSrc = between($miniapp, 'function mini_agent_sales_series', 'function mini_agent_deposit_totals');
$agentDepositTotalsSrc = between($miniapp, 'function mini_agent_deposit_totals', 'function mini_agent_stats');
$agentStatsSrc = between($miniapp, 'function mini_agent_stats', 'function mini_agent_deposits');
$agentDepositsSrc = between($miniapp, 'function mini_agent_deposits', 'match ($action)');
check('agent stats action is registered', strpos($miniapp, "'agent_stats' => mini_agent_stats(") !== false);
check('agent deposits action is registered', strpos($miniapp, "'agent_deposits' => mini_agent_deposits(") !== false);
check('agent stats rejects non-representatives', strpos($agentStatsSrc, 'mini_agent_context()') !== false && strpos($agentStatsSrc, "'not_agent'") !== false);
check('agent deposits rejects non-representatives', strpos($agentDepositsSrc, 'mini_agent_context()') !== false && strpos($agentDepositsSrc, "'not_agent'") !== false);
check('agent stats reuses the period turnover helper', strpos($agentStatsSrc, 'agent_sale_current_total(') !== false);
check('agent stats scopes every query to the caller bot token', strpos($agentStatsSrc, 'bottype = :bot_token') !== false && substr_count($agentStatsSrc, 'bottype = ?') >= 2);
check('agent stats counts orders inside the period', strpos($agentStatsSrc, 'SELECT COUNT(*) FROM invoice') !== false && strpos($agentStatsSrc, 'sale_period_bounds(') !== false);
check('agent stats counts active services and distinct customers', strpos($agentStatsSrc, 'COUNT(DISTINCT id_user)') !== false);
check('agent stats reports confirmed and pending deposits', strpos($agentStatsSrc, "'confirmed_sum' =>") !== false && strpos($agentStatsSrc, "'pending_count' =>") !== false && strpos($agentStatsSrc, "'pending_sum' =>") !== false);
check('agent deposit totals are scoped to the sales bot', strpos($agentDepositTotalsSrc, 'FROM Payment_report WHERE bottype = ?') !== false);
check('agent stats reuses the shared deposit totals', strpos($agentStatsSrc, 'mini_agent_deposit_totals(') !== false);
check('agent stats normalizes numeric and legacy time_sell', strpos($invoiceTimeSrc, 'ctype_digit(') !== false && strpos($invoiceTimeSrc, 'strtotime(') !== false);
check('agent stats series skips invalid timestamps', strpos($agentSeriesSrc, 'mini_invoice_time_ts(') !== false && strpos($agentSeriesSrc, 'continue;') !== false);
check('agent stats series spans 14 days', strpos($agentSeriesSrc, '$i = 13; $i >= 0; $i--') !== false);
check('agent stats series prefilters both time_sell formats', strpos($agentSeriesSrc, "time_sell REGEXP '^[0-9]+$'") !== false && strpos($agentSeriesSrc, 'CAST(time_sell AS UNSIGNED)') !== false && strpos($agentSeriesSrc, 'time_sell NOT REGEXP') !== false);
check('deposit totals use the same confirmed key in both endpoints', strpos($agentDepositTotalsSrc, 'AS confirmed_sum') !== false && strpos($agentDepositsSrc, "'confirmed_sum' =>") !== false);
check('agent stats never echoes the bot token', preg_match('~[\'"]bot_token[\'"]\s*=>~', $agentStatsSrc) === 0 && preg_match('~[\'"]webhook_secret[\'"]\s*=>~', $agentStatsSrc) === 0);
check('agent deposits clamps the page size', strpos($agentDepositsSrc, 'if ($limit > 10)') !== false);
check('agent deposits selects only public columns', strpos($agentDepositsSrc, 'SELECT id_order, price, payment_Status, time, Payment_Method') !== false);
check('agent deposits is scoped to the caller bot token', strpos($agentDepositsSrc, 'WHERE bottype = :bot_token') !== false && strpos($agentDepositsSrc, 'mini_agent_deposit_totals(') !== false);
check('agent deposits never returns bottype or token', preg_match('~[\'"]bottype[\'"]\s*=>~', $agentDepositsSrc) === 0 && preg_match('~[\'"]bot_token[\'"]\s*=>~', $agentDepositsSrc) === 0);
check('agent deposits binds pagination as integers', strpos($agentDepositsSrc, "bindValue(':limit', \$limit, PDO::PARAM_INT)") !== false && strpos($agentDepositsSrc, "bindValue(':offset', \$offset, PDO::PARAM_INT)") !== false);

// --- Agent console: customers and customer detail ---
$agentCustomerIdSrc = between($miniapp, 'function mini_agent_customer_id', 'function mini_agent_wallet_balance');
$agentWalletSrc = between($miniapp, 'function mini_agent_wallet_balance', 'function mini_agent_customers');
$agentCustomersSrc = between($miniapp, 'function mini_agent_customers', 'function mini_agent_customer(');
$agentCustomerSrc = between($miniapp, 'function mini_agent_customer(', 'function mini_admin_export_kinds');
check('agent customers action is registered', strpos($miniapp, "'agent_customers' => mini_agent_customers(") !== false);
check('agent customer action is registered', strpos($miniapp, "'agent_customer' => mini_agent_customer(") !== false);
check('agent customers rejects non-representatives', strpos($agentCustomersSrc, 'mini_agent_context()') !== false && strpos($agentCustomersSrc, "'not_agent'") !== false);
check('agent customer rejects non-representatives', strpos($agentCustomerSrc, 'mini_agent_context()') !== false && strpos($agentCustomerSrc, "'not_agent'") !== false);
check('agent customers requires GET', strpos($agentCustomersSrc, "if (\$method !== 'GET')") !== false && strpos($agentCustomerSrc, "if (\$method !== 'GET')") !== false);
check('agent customers joins invoices to the caller sales bot', strpos($agentCustomersSrc, 'JOIN botsaz b ON i.bottype = b.bot_token') !== false && strpos($agentCustomersSrc, 'b.id_user = :rep_id') !== false);
check(
    'agent customers aggregates each distinct customer',
    strpos($agentCustomersSrc, 'COUNT(DISTINCT i.id_user)') !== false
    && strpos($agentCustomersSrc, 'GROUP BY i.id_user') !== false
    && strpos($agentCustomersSrc, 'COUNT(*) AS orders') !== false
    && strpos($agentCustomersSrc, 'AS paid_sum') !== false
    && strpos($agentCustomersSrc, 'AS last_activity') !== false
);
check('agent customers supports an id-prefix search', strpos($agentCustomersSrc, "mini_scalar_str(\$data, 'q')") !== false && strpos($agentCustomersSrc, 'i.id_user LIKE :q_prefix') !== false && strpos($agentCustomersSrc, 'str_replace(') !== false);
check('agent customers clamps the page size', strpos($agentCustomersSrc, 'if ($limit > 10)') !== false);
check('agent customers binds pagination as integers', strpos($agentCustomersSrc, "bindValue(':limit', \$limit, PDO::PARAM_INT)") !== false && strpos($agentCustomersSrc, "bindValue(':offset', \$offset, PDO::PARAM_INT)") !== false);
check('agent customers normalizes both time_sell formats', strpos($agentCustomersSrc, "time_sell REGEXP '^[0-9]+$'") !== false && strpos($agentCustomersSrc, 'STR_TO_DATE(') !== false);
check('agent customers pins the caller bot token', strpos($agentCustomersSrc, 'i.bottype = :bot_token') !== false && strpos($agentCustomersSrc, "\$botToken !== ''") !== false && strpos($agentCustomersSrc, "\$botToken = is_array(\$botsaz)") !== false);
check('agent customers casts prices without unsigned wraparound', strpos($agentCustomersSrc, "CAST(NULLIF(i.price_product, '') AS SIGNED)") !== false);
check('agent customers uses prepared statements', substr_count($agentCustomersSrc, '$pdo->prepare(') >= 2);
check('agent customers never echoes the bot token', preg_match('~[\'"]bot_token[\'"]\s*=>~', $agentCustomersSrc) === 0);
check('agent customer validates the id as a numeric basename', strpos($agentCustomerIdSrc, 'preg_match(') !== false && strpos($agentCustomerIdSrc, '^[0-9]{1,20}$') !== false);
$customerIdPos = strpos($agentCustomerSrc, 'mini_agent_customer_id(');
$walletReadPos = strpos($agentCustomerSrc, 'mini_agent_wallet_balance(');
check(
    'agent customer validates before using the wallet path',
    strpos($agentCustomerSrc, "'customer_id_invalid'") !== false
    && $customerIdPos !== false && $walletReadPos !== false
    && $customerIdPos < $walletReadPos
    && strpos($agentCustomerSrc, 'vpnbot') === false
);
check('agent customer scopes invoices to the caller bot and customer', strpos($agentCustomerSrc, 'bottype = :bot_token') !== false && strpos($agentCustomerSrc, 'id_user = :customer_id') !== false);
check('agent customer uses prepared statements', strpos($agentCustomerSrc, '$pdo->prepare(') !== false);
check('agent customer returns only whitelisted invoice fields', strpos($agentCustomerSrc, "'id_invoice' =>") !== false && strpos($agentCustomerSrc, "'status' =>") !== false && strpos($agentCustomerSrc, "'note' =>") !== false);
check('agent customer returns the balance or null', strpos($agentCustomerSrc, '$balance = null') !== false && strpos($agentCustomerSrc, "'balance' => \$balance") !== false);
check('agent customer never returns a path', preg_match('~[\'"]path[\'"]\s*=>~', $agentCustomerSrc) === 0 && strpos($agentCustomerSrc, 'walletPath') === false);
check('agent customer never echoes the bot token', preg_match('~[\'"]bot_token[\'"]\s*=>~', $agentCustomerSrc) === 0);
check('wallet balance is confined with realpath', substr_count($agentWalletSrc, 'realpath(') >= 2 && substr_count($agentWalletSrc, 'strncmp(') >= 2 && strpos($agentWalletSrc, 'DIRECTORY_SEPARATOR') !== false);
check('wallet balance is read-only', strpos($agentWalletSrc, 'file_get_contents(') !== false && strpos($agentWalletSrc, 'file_put_contents') === false && strpos($agentWalletSrc, 'fwrite') === false && strpos($agentWalletSrc, 'unlink') === false);
check('wallet balance tolerates missing or corrupt json', strpos($agentWalletSrc, 'json_decode(') !== false && strpos($agentWalletSrc, 'is_numeric(') !== false && substr_count($agentWalletSrc, 'return null;') >= 4);
check('wallet balance never echoes or returns a path', strpos($agentWalletSrc, 'echo') === false && preg_match('~[\'"]path[\'"]\s*=>~', $agentWalletSrc) === 0);

// --- Agent console: naming settings ---
$agentNamePatternSrc = between($miniapp, 'function mini_agent_namecustom_pattern', 'function mini_agent_namecustom_valid');
$agentNameValidSrc = between($miniapp, 'function mini_agent_namecustom_valid', 'function mini_agent_naming_get');
$agentNamingGetSrc = between($miniapp, 'function mini_agent_naming_get', 'function mini_agent_naming_set');
$agentNamingSetSrc = extractFunction($miniapp, 'mini_agent_naming_set');
check(
    'agent naming actions are registered',
    strpos($miniapp, "'agent_naming_get' => mini_agent_naming_get(") !== false
    && strpos($miniapp, "'agent_naming_set' => mini_agent_naming_set(") !== false
);
check(
    'agent naming reuses the selectname pattern',
    strpos($agentNamePatternSrc, '~(?!_)^[a-z][a-z\d_]{2,32}(?<!_)$~i') !== false
    && strpos(src($root . '/index.php'), '~(?!_)^[a-z][a-z\d_]{2,32}(?<!_)$~i') !== false
);
check('agent naming validator rejects none case-insensitively', strpos($agentNameValidSrc, 'strcasecmp(') !== false && strpos($agentNameValidSrc, "'none'") !== false);
check('agent naming get requires GET', strpos($agentNamingGetSrc, "if (\$method !== 'GET')") !== false);
check('agent naming set requires POST', strpos($agentNamingSetSrc, "if (\$method !== 'POST')") !== false);
check(
    'agent naming rejects non-representatives',
    strpos($agentNamingGetSrc, 'mini_agent_context()') !== false
    && strpos($agentNamingSetSrc, 'mini_agent_context()') !== false
    && strpos($agentNamingGetSrc, "'not_agent'") !== false
    && strpos($agentNamingSetSrc, "'not_agent'") !== false
);
check(
    'agent naming set rejects empty, none and invalid names',
    strpos($agentNamingSetSrc, "'name_required'") !== false
    && strpos($agentNamingSetSrc, "'name_reserved'") !== false
    && strpos($agentNamingSetSrc, "'name_invalid'") !== false
    && strpos($agentNamingSetSrc, 'mini_agent_namecustom_valid(') !== false
);
check(
    'agent naming set saves through update()',
    strpos($agentNamingSetSrc, 'update("user", "namecustom", $name, "id", $context[\'user\'][\'id\'])') !== false
);
check('agent naming returns the saved value', strpos($agentNamingSetSrc, "'name' => \$name") !== false);
check('agent naming is scoped to the authenticated caller', strpos($agentNamingGetSrc . $agentNamingSetSrc, 'user_id') === false);
check(
    'agent naming never returns bot secrets',
    preg_match('~[\'"]bot_token[\'"]\s*=>~', $agentNamingGetSrc . $agentNamingSetSrc) === 0
    && preg_match('~[\'"]webhook_secret[\'"]\s*=>~', $agentNamingGetSrc . $agentNamingSetSrc) === 0
);

// --- Agent console: base price settings ---
$agentPricesGetSrc = extractFunction($miniapp, 'mini_agent_prices_get');
$agentPricesSetSrc = extractFunction($miniapp, 'mini_agent_prices_set');
check(
    'agent prices actions are registered',
    strpos($miniapp, "'agent_prices_get' => mini_agent_prices_get(") !== false
    && strpos($miniapp, "'agent_prices_set' => mini_agent_prices_set(") !== false
);
check(
    'agent prices reject non-representatives',
    strpos($agentPricesGetSrc, 'mini_agent_context()') !== false
    && strpos($agentPricesSetSrc, 'mini_agent_context()') !== false
    && strpos($agentPricesGetSrc, "'not_agent'") !== false
    && strpos($agentPricesSetSrc, "'not_agent'") !== false
);
check('agent prices get requires GET', strpos($agentPricesGetSrc, "if (\$method !== 'GET')") !== false);
check('agent prices set requires POST', strpos($agentPricesSetSrc, "if (\$method !== 'POST')") !== false);
check(
    'agent prices set validates each requested price',
    strpos($agentPricesSetSrc, 'mini_agent_price_value(') !== false
    && strpos($agentPricesSetSrc, "'price_invalid'") !== false
    && strpos($agentPricesSetSrc, "'price_required'") !== false
);
check(
    'agent prices set merges into the stored setting',
    strpos($agentPricesSetSrc, 'mini_agent_setting_decode(') !== false
    && strpos($agentPricesSetSrc, 'mini_agent_prices_merge(') !== false
    && strpos($agentPricesSetSrc, 'json_encode($setting') !== false
);
check(
    'agent prices set enforces min <= price on the merged values',
    strpos($agentPricesSetSrc, 'mini_agent_price_below_min($setting)') !== false
    && strpos($agentPricesSetSrc, "'price_below_min'") !== false
);
check(
    'agent prices set updates only the caller botsaz row',
    strpos($agentPricesSetSrc, 'UPDATE botsaz SET setting = ? WHERE id_user = ?') !== false
    && strpos($agentPricesSetSrc, "\$context['user']['id']") !== false
);
check('agent prices set uses a prepared statement', substr_count($agentPricesSetSrc, '$pdo->prepare(') === 1);
check('agent prices get reads only the caller botsaz row', strpos($agentPricesGetSrc, "\$context['botsaz']") !== false);
check(
    'agent prices return the saved values',
    strpos($agentPricesGetSrc, "'obj' => mini_agent_prices_public(\$setting)") !== false
    && strpos($agentPricesSetSrc, "'obj' => mini_agent_prices_public(\$setting)") !== false
);
check(
    'agent prices never return bot secrets',
    preg_match('~[\'"]bot_token[\'"]\s*=>~', $agentPricesGetSrc . $agentPricesSetSrc) === 0
    && preg_match('~[\'"]webhook_secret[\'"]\s*=>~', $agentPricesGetSrc . $agentPricesSetSrc) === 0
);

// Behavioral: price normalization, merge and bound checks.
$priceHelperNames = [
    'mini_agent_price_keys',
    'mini_agent_setting_decode',
    'mini_agent_price_value',
    'mini_agent_prices_merge',
    'mini_agent_prices_public',
    'mini_agent_price_below_min',
];
$priceHelpers = [];
foreach ($priceHelperNames as $helperName) {
    $priceHelpers[$helperName] = extractFunction($miniapp, $helperName);
}
if (in_array('', $priceHelpers, true)) {
    check('price helpers are extractable', false);
} else {
    foreach ($priceHelpers as $helperSource) {
        eval($helperSource);
    }
    check('price value: zero is accepted', mini_agent_price_value(0) === 0);
    check('price value: integer is accepted', mini_agent_price_value(25000) === 25000);
    check('price value: digit string is accepted', mini_agent_price_value('1500') === 1500);
    check('price value: leading zero string is accepted', mini_agent_price_value('007') === 7);
    $invalidPrices = [
        'negative integer' => -1,
        'negative string' => '-5',
        'float' => 1.5,
        'float string' => '12.5',
        'text' => 'abc',
        'empty' => '',
        'mixed' => '12abc',
        'boolean' => true,
        'null' => null,
        'array' => [1],
    ];
    foreach ($invalidPrices as $label => $invalidPrice) {
        check('price value: rejects ' . $label, mini_agent_price_value($invalidPrice) === null);
    }
    $storedSetting = [
        'support_username' => 'support',
        'Channel_Report' => '-100123',
        'cart_info' => 'card',
        'pricevolume' => '10000',
    ];
    $mergedSetting = mini_agent_prices_merge($storedSetting, ['pricevolume' => 20000, 'minpricevolume' => 5000]);
    check(
        'price merge: keeps unrelated keys',
        $mergedSetting['support_username'] === 'support'
        && $mergedSetting['Channel_Report'] === '-100123'
        && $mergedSetting['cart_info'] === 'card'
    );
    check(
        'price merge: overwrites only the requested keys',
        $mergedSetting['pricevolume'] === 20000 && $mergedSetting['minpricevolume'] === 5000
    );
    check('price merge: does not mutate the input', $storedSetting['pricevolume'] === '10000' && !isset($storedSetting['minpricevolume']));
    check('price public: known values are integers', mini_agent_prices_public(['pricevolume' => '500', 'pricetime' => 70]) === ['pricevolume' => 500, 'pricetime' => 70, 'minpricevolume' => 0, 'minpricetime' => 0]);
    check('price public: unset and invalid values become zero', mini_agent_prices_public(['pricevolume' => 'lots', 'pricetime' => -5]) === ['pricevolume' => 0, 'pricetime' => 0, 'minpricevolume' => 0, 'minpricetime' => 0]);
    check('setting decode: valid json becomes an array', mini_agent_setting_decode('{"channel":"@x","pricevolume":10}') === ['channel' => '@x', 'pricevolume' => 10]);
    check('setting decode: broken json becomes empty', mini_agent_setting_decode('{broken') === []);
    check('setting decode: missing value becomes empty', mini_agent_setting_decode(null) === []);
    check('price bounds: price below minimum is rejected', mini_agent_price_below_min(['minpricevolume' => 100, 'pricevolume' => 99]));
    check('price bounds: price equal to minimum is allowed', !mini_agent_price_below_min(['minpricevolume' => 100, 'pricevolume' => 100]));
    check('price bounds: price above minimum is allowed', !mini_agent_price_below_min(['minpricevolume' => 100, 'pricevolume' => 101]));
    check('price bounds: time pair is checked too', mini_agent_price_below_min(['minpricetime' => 10, 'pricetime' => 9]));
    check('price bounds: a lone minimum is not compared', !mini_agent_price_below_min(['minpricevolume' => 100]));
    check('price bounds: a lone price is not compared', !mini_agent_price_below_min(['pricevolume' => 10]));
}

// --- Channel gate ---
check('channel check writes the joinchannel gate for the purchase flow', strpos($channelSrc, 'update("user", "joinchannel"') !== false && strpos($channelSrc, '"active"') !== false);
check('channel check clears the joinchannel gate when a channel is not joined', strpos($channelSrc, 'update("user", "joinchannel", "", "id", $user_id)') !== false);
check('channel check normalizes the chat id before getChatMember', strpos($channelSrc, 'mini_channel_target(') !== false && strpos($channelSrc, "'chat_id' => \$target['chat_id']") !== false);
check('channel check reports the telegram error per channel', strpos($channelSrc, 'mini_channel_error(') !== false && strpos($channelSrc, "\$result['error'] = \$error") !== false);

// Behavioral: extract the channel helpers and exercise them.
/**
 * Extract a top-level function from a PHP source string with the tokenizer,
 * so braces inside strings or comments cannot end the slice early.
 */
function extractFunction(string $source, string $name): string
{
    $tokens = token_get_all($source);
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
            continue;
        }
        $j = $i + 1;
        while ($j < $count && (
            (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true))
            || (is_array($tokens[$j]) ? $tokens[$j][1] === '&' : $tokens[$j] === '&')
        )) {
            $j++;
        }
        if ($j >= $count || !is_array($tokens[$j]) || $tokens[$j][1] !== $name) {
            continue;
        }
        $out = '';
        $depth = 0;
        $started = false;
        for ($k = $i; $k < $count; $k++) {
            $text = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
            $out .= $text;
            if ($text === '{') {
                $depth++;
                $started = true;
            } elseif ($text === '}') {
                $depth--;
            }
            if ($started && $depth === 0) {
                return $out;
            }
        }
    }
    return '';
}

$targetFn = extractFunction($miniapp, 'mini_channel_target');
$errorFn = extractFunction($miniapp, 'mini_channel_error');
$checkFn = extractFunction($miniapp, 'mini_channel_check');
$normalizeFn = extractFunction($functions, 'normalizeTelegramChatId');
if ($targetFn === '' || $errorFn === '' || $checkFn === '' || $normalizeFn === '') {
    check('channel helpers are extractable from miniapp.php', false);
} else {
    eval($normalizeFn);
    eval($targetFn);
    eval($errorFn);
    eval($checkFn);

    $channelCases = [
        'bare username gets the @ prefix' => ['zaltivpn', '@zaltivpn', true],
        '@handle is kept as-is' => ['@zaltivpn', '@zaltivpn', true],
        't.me URL is unwrapped' => ['https://t.me/zaltivpn', '@zaltivpn', true],
        'scheme-less t.me URL is unwrapped' => ['t.me/zaltivpn', '@zaltivpn', true],
        't.me URL strips query and trailing slash' => ['https://t.me/zaltivpn/?x=1', '@zaltivpn', true],
        't.me URL strips the fragment' => ['https://t.me/zaltivpn#top', '@zaltivpn', true],
        'uppercase t.me URL is unwrapped' => ['HTTP://T.ME/zaltivpn', '@zaltivpn', true],
        'numeric chat id is kept' => ['123456789', '123456789', true],
        '-100 chat id is kept' => ['-1001234567890', '-1001234567890', true],
        'invite hash is not checkable' => ['+AbCdEf', '', false],
        'joinchat URL is not checkable' => ['https://t.me/joinchat/AbCdEf', '', false],
        'uppercase joinchat URL is not checkable' => ['https://t.me/JOINCHAT/AbCdEf', '', false],
        'empty link is not checkable' => ['', '', false],
        'whitespace link is not checkable' => ['   ', '', false],
        'empty t.me path is not checkable' => ['https://t.me/', '', false],
        'query-only t.me URL is not checkable' => ['https://t.me/?x=1', '', false],
    ];
    foreach ($channelCases as $name => $case) {
        $result = mini_channel_target($case[0]);
        check(
            'channel id: ' . $name,
            $result['chat_id'] === $case[1] && $result['checkable'] === $case[2]
        );
    }
    check('channel id: invite link reason explains why it cannot be checked', stripos(mini_channel_target('+AbCdEf')['error'], 'cannot be checked') !== false);
    check('channel error: forbidden maps to not-administrator', mini_channel_error(['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot is not a participant of the channel']) === 'bot is not an administrator of the channel');
    check('channel error: inaccessible member list maps to not-administrator', mini_channel_error(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: member list is inaccessible']) === 'bot is not an administrator of the channel');
    check('channel error: chat not found is explained', stripos(mini_channel_error(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found']), 'not found') !== false);
    check('channel error: token shaped text is redacted', strpos(mini_channel_error(['ok' => false, 'description' => 'failed for 123456:AAHfake-token_value']), 'AAHfake') === false);
    check('channel error: empty response has a fallback reason', mini_channel_error([]) === 'telegram request failed');
    check('channel error: non-scalar description has a fallback reason', mini_channel_error(['description' => ['nested']]) === 'telegram request failed');

    // mini_channel_check behaviour with stubbed Telegram/DB helpers.
    if (!function_exists('select')) {
        function select($table, $field, $whereField = null, $whereValue = null, $type = "select", $options = [])
        {
            if ($table === 'topicid' && isset($GLOBALS['reportTopicRows']) && function_exists('getSelectCacheStore')) {
                $useCache = !(is_array($options) && array_key_exists('cache', $options) && !$options['cache']);
                $cacheKey = hash('sha256', json_encode([$table, $field, $whereField, $whereValue, $type], JSON_UNESCAPED_UNICODE));
                if ($useCache) {
                    $store = &getSelectCacheStore();
                    if (isset($store['results'][$cacheKey])) {
                        return $store['results'][$cacheKey];
                    }
                }
                $report = (string) $whereValue;
                $result = array_key_exists($report, $GLOBALS['reportTopicRows'])
                    ? ['idreport' => $GLOBALS['reportTopicRows'][$report]]
                    : null;
                if ($useCache) {
                    $store = &getSelectCacheStore();
                    $store['results'][$cacheKey] = $result;
                    $store['tableIndex'][$table][$cacheKey] = true;
                }
                return $result;
            }
            return $GLOBALS['channelRows'];
        }
    }
    if (!function_exists('update')) {
        function update($table, $field, $newValue, $whereField = null, $whereValue = null)
        {
            $GLOBALS['channelUpdates'][] = [$table, $field, $newValue, $whereField, $whereValue];
            return true;
        }
    }
    if (!function_exists('telegram')) {
        function telegram($method, $datas = [], $token = null, $allowEmojiFallback = true)
        {
            $GLOBALS['telegramCalls'][] = ['method' => $method, 'data' => $datas];
            return $GLOBALS['telegramResponse'];
        }
    }
    $runChannelCheck = function (array $rows, array $response): array {
        $GLOBALS['channelRows'] = $rows;
        $GLOBALS['telegramResponse'] = $response;
        $GLOBALS['telegramCalls'] = [];
        $GLOBALS['channelUpdates'] = [];
        ob_start();
        mini_channel_check(['user_id' => '42'], 'GET');
        $decoded = json_decode((string) ob_get_clean(), true);
        return [
            'out' => is_array($decoded) ? $decoded : [],
            'calls' => $GLOBALS['telegramCalls'],
            'updates' => $GLOBALS['channelUpdates'],
        ];
    };

    $member = $runChannelCheck(
        [['link' => 'zaltivpn', 'linkjoin' => 'https://t.me/zaltivpn', 'remark' => 'VPN']],
        ['ok' => true, 'result' => ['status' => 'member']]
    );
    check('channel check calls getChatMember with the normalized @username', ($member['calls'][0]['data']['chat_id'] ?? '') === '@zaltivpn');
    check('channel check marks joinchannel active when the only channel is joined', ($member['updates'][0] ?? []) === ['user', 'joinchannel', 'active', 'id', '42']);
    check('channel check reports the overall joined state', ($member['out']['obj']['joined'] ?? null) === true);

    $forbidden = $runChannelCheck(
        [['link' => '@zaltivpn', 'linkjoin' => '', 'remark' => 'VPN']],
        ['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot is not a participant of the channel']
    );
    check('channel check exposes the safe telegram error', ($forbidden['out']['obj']['channels'][0]['error'] ?? '') === 'bot is not an administrator of the channel');
    check('channel check clears joinchannel on failure', ($forbidden['updates'][0][2] ?? null) === '');

    $invite = $runChannelCheck(
        [['link' => '+AbCdEf', 'linkjoin' => 'https://t.me/+AbCdEf', 'remark' => 'Invite']],
        ['ok' => true, 'result' => ['status' => 'member']]
    );
    check('channel check never calls getChatMember for an invite link', $invite['calls'] === []);
    check('channel check reports invite links as not checkable', ($invite['out']['obj']['channels'][0]['checkable'] ?? null) === false && isset($invite['out']['obj']['channels'][0]['error']));
    check('channel check keeps joinchannel closed for unverifiable channels', ($invite['updates'][0][2] ?? null) === '');
}

// Behavioral: invoice time normalization for the agent stats series.
$timeFn = extractFunction($miniapp, 'mini_invoice_time_ts');
if ($timeFn === '') {
    check('invoice time normalization helper is extractable', false);
} else {
    eval($timeFn);
    check('time_sell: numeric timestamp is kept', mini_invoice_time_ts('1700000000') === 1700000000);
    check('time_sell: whitespace around a numeric timestamp is trimmed', mini_invoice_time_ts(' 1700000000 ') === 1700000000);
    check('time_sell: legacy datetime is parsed like ISO', mini_invoice_time_ts('2024/01/15 10:30:00') === strtotime('2024-01-15 10:30:00'));
    check('time_sell: empty value is skipped', mini_invoice_time_ts('') === null);
    check('time_sell: invalid value is skipped', mini_invoice_time_ts('not-a-date') === null);
    check('time_sell: zero is skipped', mini_invoice_time_ts('0') === null);
}

// Behavioral: customer id validation rejects anything that is not a safe basename.
$customerIdFn = extractFunction($miniapp, 'mini_agent_customer_id');
if ($customerIdFn === '') {
    check('customer id validation helper is extractable', false);
} else {
    eval($customerIdFn);
    check('customer id: numeric id is accepted', mini_agent_customer_id('123456789') === '123456789');
    check('customer id: integer input is accepted', mini_agent_customer_id(12345) === '12345');
    check('customer id: 20 digits are accepted', mini_agent_customer_id(str_repeat('9', 20)) === str_repeat('9', 20));
    $invalidCustomerIds = [
        'empty' => '',
        'whitespace' => '   ',
        'padded id' => ' 123 ',
        'traversal' => '../1',
        'nested traversal' => '1/../2',
        'slash separator' => '1/2',
        'backslash separator' => '1\\2',
        'dot' => '.',
        'dotdot' => '..',
        'json suffix' => '123.json',
        'letters' => '123abc',
        'newline suffix' => "123\n",
        'overlong' => str_repeat('1', 21),
        'array' => ['123'],
        'null' => null,
    ];
    foreach ($invalidCustomerIds as $name => $invalidId) {
        check('customer id: rejects ' . $name, mini_agent_customer_id($invalidId) === null);
    }
}

// Behavioral: the naming validator mirrors the bot's selectname rule.
$namePatternFn = extractFunction($miniapp, 'mini_agent_namecustom_pattern');
$nameValidFn = extractFunction($miniapp, 'mini_agent_namecustom_valid');
if ($namePatternFn === '' || $nameValidFn === '') {
    check('naming validation helper is extractable', false);
} else {
    eval($namePatternFn);
    eval($nameValidFn);
    foreach (['zaltivpn', 'agent_12', 'A1b', str_repeat('a', 33)] as $validName) {
        check('naming: accepts ' . $validName, mini_agent_namecustom_valid($validName));
    }
    $invalidNames = [
        'empty' => '',
        'reserved none' => 'none',
        'reserved NONE' => 'NONE',
        'leading underscore' => '_abc',
        'trailing underscore' => 'abc_',
        'too short' => 'ab',
        'too long' => str_repeat('a', 34),
        'leading digit' => '1abc',
        'space' => 'a b',
        'dash' => 'a-b',
        'non-ascii' => 'نام',
        'array' => ['abc'],
        'null' => null,
    ];
    foreach ($invalidNames as $label => $invalidName) {
        check('naming: rejects ' . $label, !mini_agent_namecustom_valid($invalidName));
    }
}

// Behavioral: wallet reads stay inside the instance data dir and are read-only.
$walletFn = extractFunction($miniapp, 'mini_agent_wallet_balance');
if ($walletFn === '' || !function_exists('mini_agent_customer_id')) {
    check('wallet balance helper is extractable', false);
} else {
    eval($walletFn);
    $walletRoot = sys_get_temp_dir() . '/miniapp-wallet-' . bin2hex(random_bytes(4));
    $walletData = $walletRoot . '/vpnbot/42agentbot/data';
    mkdir($walletData . '/123', 0777, true);
    file_put_contents($walletData . '/123/123.json', json_encode(['Balance' => 50000]));
    mkdir($walletData . '/124', 0777, true);
    file_put_contents($walletData . '/124/124.json', '{broken');
    mkdir($walletData . '/125', 0777, true);
    file_put_contents($walletData . '/125/125.json', json_encode(['Balance' => 'lots']));
    mkdir($walletRoot . '/outside/777', 0777, true);
    file_put_contents($walletRoot . '/outside/777/777.json', json_encode(['Balance' => 999]));
    mkdir($walletData . '/777', 0777, true);
    symlink($walletRoot . '/outside/777/777.json', $walletData . '/777/777.json');
    $walletBefore = file_get_contents($walletData . '/123/123.json');
    check('wallet: reads a valid balance', mini_agent_wallet_balance($walletRoot, '42agentbot', '123') === 50000);
    check('wallet: read does not modify the wallet file', file_get_contents($walletData . '/123/123.json') === $walletBefore);
    check('wallet: balance is returned as an integer', is_int(mini_agent_wallet_balance($walletRoot, '42agentbot', '123')));
    check('wallet: missing wallet is null', mini_agent_wallet_balance($walletRoot, '42agentbot', '456') === null);
    check('wallet: corrupt json is null', mini_agent_wallet_balance($walletRoot, '42agentbot', '124') === null);
    check('wallet: non-numeric balance is null', mini_agent_wallet_balance($walletRoot, '42agentbot', '125') === null);
    check('wallet: traversal id is null', mini_agent_wallet_balance($walletRoot, '42agentbot', '../123') === null);
    check('wallet: symlink escaping the data dir is null', mini_agent_wallet_balance($walletRoot, '42agentbot', '777') === null);
    check('wallet: unknown instance is null', mini_agent_wallet_balance($walletRoot, '99nobot', '123') === null);
    $removeWalletTree = function (string $path) use (&$removeWalletTree): void {
        if (!file_exists($path) && !is_link($path)) {
            return;
        }
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $removeWalletTree($path . '/' . $entry);
                }
            }
            rmdir($path);
            return;
        }
        unlink($path);
    };
    $removeWalletTree($walletRoot);
}

// --- Task 1: delete_service flag defaults + seed (fail-closed) ---
check('delete_service default false fail-closed', strpos(between($miniapp,'function mini_feature_defaults','function mini_feature_values'), "'delete_service' => false") !== false);
check('delete_service merge order defaults-base', strpos($miniapp, 'array_merge(mini_feature_defaults(), is_array($stored) ? $stored : [])') !== false);
check('delete_service seed false', strpos(src($root.'/db/tables/setting.php'), "'delete_service' => false") !== false);

// --- Task 2: id_invoice in payloads + types (M3) ---
$task2InvoicesSrc = between($miniapp, 'function mini_invoices', 'function mini_service');
$task2ServiceSrc = between($miniapp, 'function mini_service', 'function mini_user_info');
check('mini_invoices SELECT includes id_invoice', strpos($task2InvoicesSrc, 'SELECT id_invoice') !== false);
check('mini_invoices rows emit id_invoice', strpos($task2InvoicesSrc, "'id_invoice' => \$invoice['id_invoice']") !== false);
check('mini_service payload emits id_invoice', strpos($task2ServiceSrc, "'id_invoice' => \$invoice['id_invoice']") !== false);
$types = src($root . '/app-src/src/lib/types.ts');
check('InvoiceSummary id_invoice', strpos(between($types, 'interface InvoiceSummary', 'export type ServiceConfigType'), 'id_invoice: string') !== false);
check('ServiceDetail id_invoice', strpos(between($types, 'interface ServiceDetail', 'export interface FeatureStatus'), 'id_invoice: string') !== false);
check('FeatureStatus delete_service', strpos(between($types, 'interface FeatureStatus', 'export interface ChannelCheck'), 'delete_service: boolean') !== false);

// --- Task 3: delete_service backend action ---
// Per-driver M4 note: Ibsng/WGDashboard failure msgs are panel passthroughs
// ($UsernameData['msg'] / ['error'] ?? ['body']) so they proceed only if that
// passthrough text contains 'not found'/'404' (including accidentally, as a
// substring of another word) — recorded here; the predicate in
// mini_delete_service, not driver intent, is what is pinned. Manualsale
// remove() has no failure branch (always 'successful').
$deleteServiceSrc = between($miniapp, 'function mini_delete_service', 'function mini_change_link');
$deleteServicePublicSrc = between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];');
$dsMethodPos = strpos($deleteServiceSrc, 'if ($method !== "POST")');
$dsIdemKeyPos = strpos($deleteServiceSrc, 'mini_idempotency_key($data)');
$dsEmptyKeyPos = strpos($deleteServiceSrc, "\$idemKey === ''");
$dsEmptyKeyCodePos = strpos($deleteServiceSrc, 'http_response_code(422)');
$dsClaimPos = strpos($deleteServiceSrc, 'mini_idempotency_claim($pdo,');
$dsFlagPos = strpos($deleteServiceSrc, "\$features['delete_service']");
$dsOwnsPos = strpos($deleteServiceSrc, 'mini_owns_service(');
$dsUnpaidPos = strpos($deleteServiceSrc, "\$norm === 'unpaid'");
$dsLivePos = strpos($deleteServiceSrc, 'SELECT id_invoice FROM invoice WHERE id_invoice = ?');
$dsRemovePos = strpos($deleteServiceSrc, '$ManagePanel->RemoveUser(');
$ds502Pos = strpos($deleteServiceSrc, 'http_response_code(502)');
$dsDeletePos = strpos($deleteServiceSrc, 'DELETE FROM invoice WHERE id_invoice = ? AND id_user = ?');
$dsBustPos = strpos($deleteServiceSrc, 'bustPanelDataCache($panelName, $username)');
$dsStorePos = strpos($deleteServiceSrc, 'mini_idempotency_store($pdo,');
check('delete_service handler exists beside mini_delete_expired', $deleteServiceSrc !== '');
check('delete_service dispatch registered', strpos($miniapp, "'delete_service' => mini_delete_service(\$data, \$method)") !== false);
check('delete_service absent from MINIAPP_PUBLIC_ACTIONS', $deleteServicePublicSrc !== '' && strpos($deleteServicePublicSrc, 'delete_service') === false);
check('delete_service method-first POST check', $dsMethodPos !== false && $dsIdemKeyPos !== false && $dsMethodPos < $dsIdemKeyPos);
check(
    'delete_service empty idempotency key is 422 before claim',
    $dsEmptyKeyPos !== false && $dsEmptyKeyCodePos !== false && $dsClaimPos !== false
    && $dsEmptyKeyPos < $dsEmptyKeyCodePos && $dsEmptyKeyCodePos < $dsClaimPos
);
check(
    'delete_service claims idempotency before panel work and replays stored response',
    strpos($deleteServiceSrc, "mini_idempotency_claim(\$pdo, (string) \$data['user_id'], 'delete_service', \$idemKey)") !== false
    && strpos($deleteServiceSrc, "'state'] === 'replay'") !== false
    && strpos($deleteServiceSrc, "\$idem['response']") !== false
    && $dsClaimPos !== false && $dsRemovePos !== false && $dsClaimPos < $dsRemovePos
);
check(
    'delete_service stores idempotency only on success before final echo',
    substr_count($deleteServiceSrc, 'mini_idempotency_store($pdo,') === 1
    && stores_before_echo($deleteServiceSrc)
    && $dsDeletePos !== false && $dsStorePos !== false && $dsDeletePos < $dsStorePos
);
check(
    'delete_service flag enforcement is 403 feature_disabled with Task 1 defaults merge',
    strpos($deleteServiceSrc, 'mini_feature_values()') !== false
    && strpos($deleteServiceSrc, "\$setting['miniapp_features']") === false
    && strpos($deleteServiceSrc, "'delete_service' => false") === false
    && strpos($deleteServiceSrc, 'array_merge($defaults, $features)') === false
    && strpos($deleteServiceSrc, "(\$features['delete_service'] ?? false) !== true") !== false
    && strpos($deleteServiceSrc, "'feature_disabled'") !== false
    && strpos($deleteServiceSrc, 'http_response_code(403)') !== false
    && $dsClaimPos !== false && $dsFlagPos !== false && $dsOwnsPos !== false
    && $dsClaimPos < $dsFlagPos && $dsFlagPos < $dsOwnsPos
);
check(
    'delete_service ownership is token user + mini_owns_service + id_invoice triple pin',
    strpos($deleteServiceSrc, "mini_scalar_str(\$data, 'username')") !== false
    && strpos($deleteServiceSrc, "trim(mini_scalar_str(\$data, 'id_invoice'))") !== false
    && strpos($deleteServiceSrc, "mini_scalar_int(\$data, 'id_invoice')") === false
    && strpos($deleteServiceSrc, "\$idInvoice === ''") !== false
    && strpos($deleteServiceSrc, "\$idInvoice <= 0") === false
    && strpos($deleteServiceSrc, "mini_owns_service((string) \$data['user_id'], \$username)") !== false
    && strpos($deleteServiceSrc, "(string) (\$invoice['id_invoice'] ?? '') !== \$idInvoice") !== false
    && strpos($deleteServiceSrc, "(int) (\$invoice['id_invoice'] ?? 0) !== \$idInvoice") === false
    && strpos($deleteServiceSrc, "\$liveStmt->execute([\$idInvoice])") !== false
    && strpos($deleteServiceSrc, "\$stmt->execute([\$idInvoice, (string) \$data['user_id']])") !== false
);
check(
    'delete_service never trusts a client user_id scalar',
    strpos($deleteServiceSrc, "mini_scalar_int(\$data, 'user_id')") === false
    && strpos($deleteServiceSrc, "mini_scalar_str(\$data, 'user_id')") === false
    && strpos($deleteServiceSrc, "\$_GET['user_id']") === false
    && strpos($deleteServiceSrc, "\$_POST") === false
);
check(
    'delete_service M1 normalized status rejects only unpaid (422) plus removeby* unreachable',
    strpos($deleteServiceSrc, "strtolower(trim((string) (\$invoice['Status'] ?? '')))") !== false
    && strpos($deleteServiceSrc, "\$norm === 'unpaid'") !== false
    && substr_count($deleteServiceSrc, "\$norm === '") === 1
    && strpos($deleteServiceSrc, "'removebyuser'") !== false
    && strpos($deleteServiceSrc, "'removebyadmin'") !== false
    && strpos($deleteServiceSrc, 'in_array($norm,') !== false
    && strpos($deleteServiceSrc, "'end_of_time'") === false
    && strpos($deleteServiceSrc, "'active'") === false
    && $dsUnpaidPos !== false && $dsRemovePos !== false && $dsUnpaidPos < $dsRemovePos
);
check(
    'delete_service A2 cheap live-row check exists before panel step with no FK branch',
    $dsLivePos !== false && $dsRemovePos !== false && $dsLivePos < $dsRemovePos
    && strpos($deleteServiceSrc, 'FOREIGN KEY') === false
);
check(
    'delete_service M5 RemoveUser unconditional before DELETE with no type skip',
    $dsRemovePos !== false && $dsDeletePos !== false && $dsRemovePos < $dsDeletePos
    && strpos($deleteServiceSrc, 'Manualsale') === false
);
check(
    'delete_service and delete_expired use panelRemovalOutcome (success/not-found/404 proceed)',
    strpos($deleteServiceSrc, 'panelRemovalOutcome(') !== false
    && strpos(between($miniapp, 'function mini_delete_expired', 'function mini_delete_service'), 'panelRemovalOutcome(') !== false
);
eval(between($functions, 'function panelRemovalOutcome', 'function liveSiblingInvoiceCount'));
check('panelRemovalOutcome proceeds on success', panelRemovalOutcome(['status' => true, 'msg' => 'ok'])['proceed'] === true);
check('panelRemovalOutcome proceeds on not found', panelRemovalOutcome(['status' => 'Unsuccessful', 'msg' => 'User not found'])['proceed'] === true);
check('panelRemovalOutcome proceeds on numeric 404 msg', panelRemovalOutcome(['status' => false, 'msg' => '404'])['proceed'] === true);
check('panelRemovalOutcome refuses any other failure', panelRemovalOutcome(['status' => 'Unsuccessful', 'msg' => 'timeout'])['proceed'] === false);
check('panelRemovalOutcome removed only on real success',
    panelRemovalOutcome(['status' => true, 'msg' => 'ok'])['removed'] === true
    && panelRemovalOutcome(['status' => 'Unsuccessful', 'msg' => 'User not found'])['removed'] === false);
check(
    'delete_service panel failure is 502 panel_removed false with no DELETE before it',
    $dsRemovePos !== false && $ds502Pos !== false && $dsDeletePos !== false
    && $dsRemovePos < $ds502Pos && $ds502Pos < $dsDeletePos
    && strpos($deleteServiceSrc, "'panel_removed' => false") !== false
);
check(
    'delete_service conditional DELETE pinned to id_invoice + token id_user with rowCount 409',
    strpos($deleteServiceSrc, 'DELETE FROM invoice WHERE id_invoice = ? AND id_user = ?') !== false
    && strpos($deleteServiceSrc, "\$stmt->rowCount() !== 1") !== false
    && strpos($deleteServiceSrc, 'http_response_code(409)') !== false
);
check(
    'delete_service busts panel cache after delete before idempotency store',
    $dsDeletePos !== false && $dsBustPos !== false && $dsStorePos !== false
    && $dsDeletePos < $dsBustPos && $dsBustPos < $dsStorePos
);
check(
    'delete_service success envelope carries panel_removed',
    strpos($deleteServiceSrc, "'status' => true") !== false
    && strpos($deleteServiceSrc, "'Successful'") !== false
    && strpos($deleteServiceSrc, "'panel_removed' => \$outcome['removed']") !== false
);
$driverMsgShapes = [
    'Hiddify' => 'user not found on panel',
    'Ibsng' => "['msg']",
    'Manualsale' => '',
    'Marzban' => "'msg' => \$UsernameData['status']",
    'Marzneshin' => "'error code : '",
    'Mikrotik' => 'user not found on panel',
    'MirzaAgent' => "'msg' => \$UsernameData['status']",
    'Nexora' => "'error code : '",
    'Rebeca' => "'error code : '",
    'WGDashboard' => "['body']",
    'WGMate' => "'error code : '",
    'XuiSingle' => "'msg' => \$UsernameData['status']",
];
foreach ($driverMsgShapes as $driverName => $driverMsgShape) {
    $driverSrc = src($root . '/panels/Drivers/' . $driverName . '.php');
    $driverRemoveSrc = extractFunction($driverSrc, 'remove');
    $driverHasSuccess = strpos($driverRemoveSrc, "'status' => 'successful'") !== false;
    if ($driverMsgShape === '') {
        $driverShapeOk = $driverHasSuccess && strpos($driverRemoveSrc, "'Unsuccessful'") === false;
    } else {
        $driverShapeOk = $driverHasSuccess && strpos($driverRemoveSrc, $driverMsgShape) !== false;
    }
    check('delete_service driver ' . $driverName . ' remove() success + not-found/404 msg shape', $driverRemoveSrc !== '' && $driverShapeOk);
}
$marzbanRemoveSrc = extractFunction(src($root . '/panels/Drivers/Marzban.php'), 'remove');
check(
    'delete_service Marzban remove() numeric HTTP status as msg covers 404',
    strpos($marzbanRemoveSrc, "\$UsernameData['status'] != 200") !== false
    && strpos($marzbanRemoveSrc, "'msg' => \$UsernameData['status']") !== false
);

// --- Task 4: panel toggle for miniapp_features (T1) ---
$panelSettings = src($root . '/panel/settings.php');
$saveMiniappFeaturesSrc = between($panelSettings, 'save_miniapp_features', 'save_cleanup');
check('T1 panel handler exists beside save_switches', $saveMiniappFeaturesSrc !== '');
check('T1 panel file is guarded by require_auth', strpos($panelSettings, 'require_auth();') !== false);
check('T1 handler checks CSRF', strpos($saveMiniappFeaturesSrc, 'csrf_check_post()') !== false);
foreach (['toggle_service', 'edit_note', 'report_issue', 'delete_expired', 'change_link', 'ticket_status', 'channel_check', 'usertest', 'delete_service', 'auto_renew'] as $t1Key) {
    check('T1 handler allow-lists key ' . $t1Key, strpos($saveMiniappFeaturesSrc, "'" . $t1Key . "'") !== false);
}
check(
    'T1 handler reads current JSON and invalid decode falls back to empty array',
    strpos($saveMiniappFeaturesSrc, 'SELECT miniapp_features FROM setting') !== false
    && strpos($saveMiniappFeaturesSrc, '$features = is_array($decoded) ? $decoded : [];') !== false
);
check(
    'T1 handler sets each allow-listed key from isset POST preserving other keys',
    strpos($saveMiniappFeaturesSrc, 'foreach ($miniappFeatureKeys as $key)') !== false
    && strpos($saveMiniappFeaturesSrc, '$features[$key] = isset($_POST[$key]);') !== false
);
check(
    'T1 handler uses prepared UPDATE for miniapp_features only',
    strpos($saveMiniappFeaturesSrc, 'db_query($pdo, "UPDATE setting SET miniapp_features = ?", [$encoded])') !== false
    && strpos($saveMiniappFeaturesSrc, 'update("setting", "miniapp_features"') === false
    && strpos($saveMiniappFeaturesSrc, "update('setting', 'miniapp_features'") === false
);
check(
    'T1 handler flashes, clears setting cache, and redirects to automation tab',
    strpos($saveMiniappFeaturesSrc, "flash('success'") !== false
    && strpos($saveMiniappFeaturesSrc, "flash('error'") !== false
    && strpos($saveMiniappFeaturesSrc, "clearSelectCache('setting')") !== false
    && strpos($saveMiniappFeaturesSrc, "header('Location: settings.php?tab=automation');") !== false
);
$miniappFeaturesCardSrc = between($panelSettings, 'Turn mini app features on or off', 'Unused subscription cleanup');
check(
    'T1 automation card posts save_miniapp_features with CSRF and checkbox loop',
    $miniappFeaturesCardSrc !== ''
    && strpos($miniappFeaturesCardSrc, 'name="action" value="save_miniapp_features"') !== false
    && strpos($miniappFeaturesCardSrc, 'csrf_token()') !== false
    && strpos($miniappFeaturesCardSrc, 'type="checkbox"') !== false
    && strpos($miniappFeaturesCardSrc, '$miniappFeatureDefinitions') !== false
);
check(
    'T1 card checked state merges defaults base with stored JSON overriding',
    strpos($panelSettings, 'array_merge($miniappFeatureDefaults, $miniappFeaturesStored)') !== false
);

// --- Task 5: frontend delete flow (M2 + deleteService + i18n) ---
// R7 supersedes the brief's literal newIdempotencyKey()/closure-regeneration
// wording: deleteService takes an optional key param and defaults to the
// persistent helper (idempotency.ts, which creates keys via newIdempotencyKey()
// on first use). Same intent (username:id_invoice) reuses one key across
// sheet retries; the server stores only on success, so reuse after a
// 502/409/422 is the intended M7 retry.
$serviceActions = src($root . '/app-src/src/lib/service-actions.ts');
$serviceDetail = src($root . '/app-src/src/screens/service-detail.tsx');
$i18n = src($root . '/app-src/src/lib/i18n.tsx');
$deleteServiceFn = between($serviceActions, 'export async function deleteService', 'export async function reportServiceIssue');
check('Task5 deleteService export exists beside deleteExpiredService', $deleteServiceFn !== '' && strpos($serviceActions, 'export async function deleteExpiredService') !== false);
check(
    'Task5 deleteService posts delete_service with id_invoice + idempotency_key via persistent helper (R7 optional key)',
    strpos($deleteServiceFn, "'delete_service'") !== false
    && strpos($deleteServiceFn, 'idempotency_key') !== false
    && strpos($deleteServiceFn, 'id_invoice') !== false
    && strpos($deleteServiceFn, 'persistentIdempotencyKey(') !== false
    && strpos($deleteServiceFn, 'idempotencyKey?: string') !== false
    && strpos($deleteServiceFn, 'requireUsername') !== false
);
$requireInvoiceIdSrc = between($serviceActions, 'function requireInvoiceId', 'export async function toggleService');
check(
    'Task5 deleteService coerces idInvoice to a scalar-string token before any request',
    strpos($deleteServiceFn, 'requireInvoiceId(idInvoice)') !== false
    && $requireInvoiceIdSrc !== ''
    && strpos($requireInvoiceIdSrc, "throw new ApiError('Invalid invoice id.', 0, 'invalid')") !== false
    && strpos($requireInvoiceIdSrc, 'Number(') === false
    && strpos($requireInvoiceIdSrc, "typeof idInvoice === 'string'") !== false
    && strpos($requireInvoiceIdSrc, 'idInvoice.trim()') !== false
    && strpos($requireInvoiceIdSrc, '.length > 200') !== false
    && strpos($requireInvoiceIdSrc, 'Number.isSafeInteger(idInvoice)') !== false
    && strpos($requireInvoiceIdSrc, 'idInvoice > 0') !== false
    && strpos($requireInvoiceIdSrc, 'String(idInvoice)') !== false
);
check(
    'Task5 M2 canDelete formula verbatim with allowlist on invoiceStatus || panelStatus',
    strpos($serviceDetail, '(features.data?.delete_service === true && allowlist(invoiceStatus || panelStatus)) ||') !== false
    && strpos($serviceDetail, '(features.data?.delete_expired !== false && (invoice ? invoiceAllowsDelete : panelAllowsDelete))') !== false
);
check(
    'Task5 M2 allowlist mirrors M1 (everything except unpaid/removebyuser/removebyadmin, empty allowed)',
    strpos($serviceDetail, "'unpaid'") !== false
    && strpos($serviceDetail, "'removebyuser'") !== false
    && strpos($serviceDetail, "'removebyadmin'") !== false
    && strpos($serviceDetail, 'allowlist') !== false
);
check(
    'Task5 invoiceAllowsDelete/panelAllowsDelete definitions unchanged',
    strpos($serviceDetail, "const invoiceAllowsDelete = invoiceStatus === 'end_of_time' || invoiceStatus === 'end_of_volume'") !== false
    && strpos($serviceDetail, "const panelAllowsDelete = ['expired', 'end_of_time', 'end_of_volume', 'limited'].includes(") !== false
);
check(
    'Task5 new-flag path uses deleteService pinned to invoice.id_invoice ?? data.id_invoice',
    strpos($serviceDetail, 'deleteService(username, invoice?.id_invoice ?? data?.id_invoice)') !== false
);
check(
    'Task5 expired-only path keeps deleteExpiredService',
    strpos($serviceDetail, 'deleteExpiredService(username)') !== false
);
$removeServiceSrc = between($serviceDetail, 'const removeService', 'const report = useMutation');
check(
    'Task5 new-flag mutation mirrors remove success and keeps sheet open on error (no setDeleteOpen in onError)',
    $removeServiceSrc !== ''
    && strpos($removeServiceSrc, "toast.success(t('service.deleteSuccess'))") !== false
    && strpos($removeServiceSrc, 'clearCachedSubscription(username)') !== false
    && strpos($removeServiceSrc, "invalidateQueries({ queryKey: ['invoices'] })") !== false
    && strpos($removeServiceSrc, "navigate('/services'") !== false
    && strpos($removeServiceSrc, 'onError: showError') !== false
    && strpos($removeServiceSrc, 'setDeleteOpen(false)') === false
);
check(
    'Task5 ConfirmSheet active copy variant uses destructive delete_confirm_active keys',
    strpos($serviceDetail, "t('service.deleteTitleActive')") !== false
    && strpos($serviceDetail, "t('service.deleteWarningActive')") !== false
    && strpos($serviceDetail, "t('service.deleteConfirmActive')") !== false
    && strpos($serviceDetail, "t('service.deleteTitle')") !== false
);
check(
    'Task5 i18n active delete keys present in every existing dictionary (fa+en)',
    substr_count($i18n, "'service.deleteTitleActive'") >= 2
    && substr_count($i18n, "'service.deleteWarningActive'") >= 2
    && substr_count($i18n, "'service.deleteConfirmActive'") >= 2
);
check(
    'Task5 i18n en active warning states permanent/lost/no-refund/history and confirm label',
    strpos($i18n, 'permanently deleted') !== false
    && strpos($i18n, 'Remaining days are lost') !== false
    && strpos($i18n, 'No refund is issued') !== false
    && strpos($i18n, 'order history') !== false
    && strpos($i18n, "'Delete permanently'") !== false
);

// --- Task 6: admin foundation — mini_admin_context, user_info flags, M11 GET parser ---
$adminCtxSrc = between($miniapp, 'function mini_admin_context', 'function mini_agent_overview');
$userInfoSrc = between($miniapp, 'function mini_user_info', 'function mini_countries');
$getParserSrc = between($miniapp, 'if ($method == "GET")', '} elseif ($method == "POST")');
$publicActionsSrc = between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];');
$dispatchSrc = between($miniapp, 'match ($action) {', '};');
check('Task6 mini_admin_context exists beside agent context (before mini_agent_overview)', $adminCtxSrc !== '');
check(
    'Task6 mini_admin_context fresh-reads token-owner user row cache=>false keyed by $userId from $usercheck id',
    strpos($adminCtxSrc, "is_scalar(\$usercheck['id'] ?? null) ? (string) \$usercheck['id'] : ''") !== false
    && strpos($adminCtxSrc, "if (\$userId === '')") !== false
    && strpos($adminCtxSrc, "select('user', '*', 'id', \$userId, 'select', ['cache' => false])") !== false
    && strpos($adminCtxSrc, "if (!is_array(\$user))") !== false
);
check(
    'Task6 mini_admin_context fresh-reads admin row by id_admin cache=>false',
    strpos($adminCtxSrc, "select('admin', '*', 'id_admin', \$userId, 'select', ['cache' => false])") !== false
);
check(
    'Task6 mini_admin_context administrator-only gate (string)rule !== administrator -> null',
    strpos($adminCtxSrc, "if (!is_array(\$admin) || (string) (\$admin['rule'] ?? '') !== 'administrator')") !== false
    && strpos($adminCtxSrc, 'return null;') !== false
);
$adminUserPos = strpos($adminCtxSrc, "select('user'");
$adminSelectPos = strpos($adminCtxSrc, "select('admin'");
$adminRulePos = strpos($adminCtxSrc, "(string) (\$admin['rule'] ?? '') !== 'administrator'");
check(
    'Task6 mini_admin_context order fresh user read -> fresh admin read -> rule gate',
    $adminUserPos !== false && $adminSelectPos !== false && $adminRulePos !== false
    && $adminUserPos < $adminSelectPos && $adminSelectPos < $adminRulePos
);
check(
    'Task6 mini_admin_context returns user+admin and never assigns $usercheck',
    strpos($adminCtxSrc, "return ['user' => \$user, 'admin' => \$admin];") !== false
    && preg_match('/\$usercheck\s*(?:\[[^\]]+\]\s*)?=(?!=)/', $adminCtxSrc) === 0
);
check(
    'Task6 mini_user_info own fresh admin select by token user id cache=>false inside slice',
    $userInfoSrc !== ''
    && strpos($userInfoSrc, "select('admin', '*', 'id_admin', (string) \$user_info['id'], 'select', ['cache' => false])") !== false
);
check(
    'Task6 mini_user_info does not call mini_admin_context',
    $userInfoSrc !== '' && strpos($userInfoSrc, 'mini_admin_context(') === false
);
check(
    'Task6 mini_user_info emits is_admin/admin_rule from own admin row (administrator only, null when no row)',
    strpos($userInfoSrc, "\$isAdmin = is_array(\$adminRow) && (string) (\$adminRow['rule'] ?? '') === 'administrator';") !== false
    && strpos($userInfoSrc, "\$adminRule = is_array(\$adminRow) ? (string) (\$adminRow['rule'] ?? '') : null;") !== false
    && strpos($userInfoSrc, "'is_admin' =>") !== false
    && strpos($userInfoSrc, "'admin_rule' =>") !== false
);
$m11IntKeys = ['target_user_id', 'id_admin'];
foreach ($m11IntKeys as $m11Key) {
    check(
        "Task6 M11 GET parser {$m11Key} int guard",
        strpos($getParserSrc, "'{$m11Key}' => isset(\$_GET['{$m11Key}']) && is_numeric(\$_GET['{$m11Key}']) ? (int) \$_GET['{$m11Key}'] : 0") !== false
    );
}
check(
    'Task6 M11 GET parser receipt_id scalar-string guard (like id_invoice)',
    strpos($getParserSrc, "'receipt_id' => isset(\$_GET['receipt_id']) && is_scalar(\$_GET['receipt_id']) ? (string) \$_GET['receipt_id'] : ''") !== false
    && strpos($getParserSrc, "'receipt_id' => isset(\$_GET['receipt_id']) && is_numeric(\$_GET['receipt_id']) ? (int) \$_GET['receipt_id'] : 0") === false
);
$m11StringKeys = ['panel_name', 'gateway_name', 'lang', 'phone', 'uuid'];
foreach ($m11StringKeys as $m11Key) {
    check(
        "Task6 M11 GET parser {$m11Key} string guard",
        strpos($getParserSrc, "'{$m11Key}' => isset(\$_GET['{$m11Key}']) && is_string(\$_GET['{$m11Key}']) ? \$_GET['{$m11Key}'] : ''") !== false
    );
}
check(
    'Task6 MINIAPP_PUBLIC_ACTIONS contains no admin_ substring',
    $publicActionsSrc !== '' && strpos($publicActionsSrc, 'admin_') === false
);
check(
    'Task6 dispatch match contains admin_stats_overview registration (Task7 flipped the foundation-only no-admin_ invariant)',
    $dispatchSrc !== '' && strpos($dispatchSrc, "'admin_stats_overview' => mini_admin_stats_overview(\$data, \$method)") !== false
);

// --- Task 7: admin_stats_overview (first admin action, proves the gate) ---
$adminStatsSrc = between($miniapp, 'function mini_admin_stats_overview', 'function mini_admin_user_summary');
$adminStatsMethodPos = strpos($adminStatsSrc, "if (\$method !== 'GET')");
$adminStatsCtxPos = strpos($adminStatsSrc, '$ctx = mini_admin_context();');
$adminStats403Pos = strpos($adminStatsSrc, 'http_response_code(403)');
$adminStatsBlockedPos = strpos($adminStatsSrc, "\$ctx['user']['User_Status']");
$adminStats402Pos = strpos($adminStatsSrc, 'http_response_code(402)');
$adminStatsCountPos = strpos($adminStatsSrc, 'SELECT COUNT(*) FROM user');
check('Task7 admin_stats_overview handler exists beside mini_admin_context', $adminStatsSrc !== '');
check(
    'Task7 admin_stats_overview method-first GET check precedes mini_admin_context',
    $adminStatsMethodPos !== false && $adminStatsCtxPos !== false && $adminStatsMethodPos < $adminStatsCtxPos
    && strpos($adminStatsSrc, "'Method invalid; must be GET', 'obj' => []") !== false
);
check(
    'Task7 admin_stats_overview 403 not_admin block on null context before blocked/counts',
    strpos($adminStatsSrc, 'if (!$ctx)') !== false
    && $adminStats403Pos !== false
    && strpos($adminStatsSrc, "'not_admin'") !== false
    && strpos($adminStatsSrc, "'obj' => []") !== false
    && $adminStatsCtxPos !== false && $adminStats403Pos !== false && $adminStats402Pos !== false && $adminStatsCountPos !== false
    && $adminStatsCtxPos < $adminStats403Pos && $adminStats403Pos < $adminStats402Pos && $adminStats402Pos < $adminStatsCountPos
);
check(
    'Task7 admin_stats_overview fresh-blocked 402 on $ctx[user] User_Status with user blocked msg',
    $adminStatsBlockedPos !== false
    && $adminStats402Pos !== false
    && strpos($adminStatsSrc, "'user blocked'") !== false
    && $adminStatsBlockedPos < $adminStats402Pos
);
check(
    'Task7 admin_stats_overview counts pinned queries with int casts',
    strpos($adminStatsSrc, "\$pdo->prepare('SELECT COUNT(*) FROM user')") !== false
    && strpos($adminStatsSrc, "\$pdo->prepare('SELECT COUNT(*) FROM invoice')") !== false
    && strpos($adminStatsSrc, "SELECT COALESCE(SUM(price), 0) FROM Payment_report WHERE payment_Status = 'paid'") !== false
    && strpos($adminStatsSrc, "SELECT COUNT(*) FROM Payment_report WHERE Payment_Method = 'cart to cart' AND payment_Status = 'waiting' AND (bottype IS NULL OR bottype = '')") !== false
    && strpos($adminStatsSrc, "SELECT COUNT(*) FROM invoice WHERE Status = 'active'") !== false
    && substr_count($adminStatsSrc, '(int) $stmt->fetchColumn()') === 5
);
check(
    'Task7 admin_stats_overview success envelope carries frozen int fields',
    strpos($adminStatsSrc, "'status' => true") !== false
    && strpos($adminStatsSrc, "'Successful'") !== false
    && strpos($adminStatsSrc, "'users' => \$users") !== false
    && strpos($adminStatsSrc, "'orders' => \$orders") !== false
    && strpos($adminStatsSrc, "'revenue' => \$revenue") !== false
    && strpos($adminStatsSrc, "'pending_receipts' => \$pendingReceipts") !== false
    && strpos($adminStatsSrc, "'services_active' => \$servicesActive") !== false
);
check('Task7 admin_stats_overview dispatch registered', strpos($miniapp, "'admin_stats_overview' => mini_admin_stats_overview(\$data, \$method)") !== false);
check(
    'Task7 admin_stats_overview absent from MINIAPP_PUBLIC_ACTIONS (public list still has no admin_)',
    $publicActionsSrc !== '' && strpos($publicActionsSrc, 'admin_') === false && strpos($publicActionsSrc, 'admin_stats_overview') === false
);

// --- Task 8: admin user reads (list/detail/payments/balance log, M13 DTOs) ---
$userSummarySrc = between($miniapp, 'function mini_admin_user_summary', 'function mini_admin_user_detail_dto');
$userDetailDtoSrc = between($miniapp, 'function mini_admin_user_detail_dto', 'function mini_admin_receipt_summary');
$receiptSummarySrc = between($miniapp, 'function mini_admin_receipt_summary', 'function mini_admin_balance_log_item');
$balanceLogItemSrc = between($miniapp, 'function mini_admin_balance_log_item', 'function mini_admin_users_list');
check('Task8 mini_admin_user_summary builder exists', $userSummarySrc !== '');
check('Task8 mini_admin_user_detail_dto builder exists', $userDetailDtoSrc !== '');
check('Task8 mini_admin_receipt_summary builder exists', $receiptSummarySrc !== '');
check('Task8 mini_admin_balance_log_item builder exists', $balanceLogItemSrc !== '');
check(
    'Task8 user summary DTO maps frozen fields from explicit user columns',
    strpos($userSummarySrc, "'id' => (string) (\$row['id'] ?? '')") !== false
    && strpos($userSummarySrc, "'username' => (string) (\$row['username'] ?? '')") !== false
    && strpos($userSummarySrc, "'balance' => (int) (\$row['Balance'] ?? 0)") !== false
    && strpos($userSummarySrc, "'agent' => (string) (\$row['agent'] ?? '')") !== false
    && strpos($userSummarySrc, "'user_status' => (string) (\$row['User_Status'] ?? '')") !== false
    && strpos($userSummarySrc, "'phone' => (string) (\$row['number'] ?? '')") !== false
    && strpos($userSummarySrc, "'register' => (int) (\$row['register'] ?? 0)") !== false
    && strpos($userSummarySrc, "'affiliatescount'") === false
);
check(
    'Task8 user detail DTO = summary + affiliatescount/limitchangeloc + hide_panel null, no code invitation field',
    strpos($userDetailDtoSrc, 'mini_admin_user_summary($row)') !== false
    && strpos($userDetailDtoSrc, "\$dto['affiliatescount'] = (int) (\$row['affiliatescount'] ?? 0);") !== false
    && strpos($userDetailDtoSrc, "\$dto['limitchangeloc'] = (int) (\$row['limitchangeloc'] ?? 0);") !== false
    && strpos($userDetailDtoSrc, "\$dto['limit_usertest'] = (int) (\$row['limit_usertest'] ?? 0);") !== false
    && strpos($userDetailDtoSrc, "\$dto['hide_panel'] = null;") !== false
    && strpos($userDetailDtoSrc, "\$dto['cardpayment'] = (string) (\$row['cardpayment'] ?? '0') === '1';") !== false
    && strpos($userDetailDtoSrc, "'code_invitation'") === false
    && strpos($userDetailDtoSrc, 'codeInvitation') === false
);
check(
    'Task8 receipt summary DTO maps frozen AdminReceiptSummary fields',
    strpos($receiptSummarySrc, "'id_order' => (string) (\$row['id_order'] ?? '')") !== false
    && strpos($receiptSummarySrc, "'id_user' => (string) (\$row['id_user'] ?? '')") !== false
    && strpos($receiptSummarySrc, "'price' => (int) (\$row['price'] ?? 0)") !== false
    && strpos($receiptSummarySrc, "'status' => (string) (\$row['payment_Status'] ?? '')") !== false
    && strpos($receiptSummarySrc, "'method' => (string) (\$row['Payment_Method'] ?? '')") !== false
    && strpos($receiptSummarySrc, "'time' => (string) (\$row['time'] ?? '')") !== false
    && strpos($receiptSummarySrc, "'id_invoice' =>") !== false
);
check(
    'Task8 balance log item maps frozen fields 1:1 from BalanceLog columns',
    strpos($balanceLogItemSrc, "'time' => (string) (\$row['created_at'] ?? '')") !== false
    && strpos($balanceLogItemSrc, "'amount' => (int) (\$row['amount'] ?? 0)") !== false
    && strpos($balanceLogItemSrc, "'before' => (int) (\$row['balance_before'] ?? 0)") !== false
    && strpos($balanceLogItemSrc, "'after' => (int) (\$row['balance_after'] ?? 0)") !== false
    && strpos($balanceLogItemSrc, "'source' => (string) (\$row['source'] ?? '')") !== false
    && strpos($balanceLogItemSrc, "'reason' =>") !== false
    && strpos($balanceLogItemSrc, "'actor_id' => (string) (\$row['actor_id'] ?? '')") !== false
    && strpos($balanceLogItemSrc, "'ref_id' =>") !== false
);
$task8BuilderSrcs = [
    'mini_admin_user_summary' => $userSummarySrc,
    'mini_admin_user_detail_dto' => $userDetailDtoSrc,
    'mini_admin_receipt_summary' => $receiptSummarySrc,
    'mini_admin_balance_log_item' => $balanceLogItemSrc,
];
foreach ($task8BuilderSrcs as $builderName => $builderSrc) {
    check(
        "Task8 {$builderName} DTO builder carries no secret keys and no SELECT *",
        $builderSrc !== ''
        && strpos($builderSrc, "'token'") === false
        && strpos($builderSrc, 'token_expires_at') === false
        && strpos($builderSrc, 'url_panel') === false
        && strpos($builderSrc, 'password_panel') === false
        && strpos($builderSrc, 'bot_token') === false
        && strpos($builderSrc, 'webhook_secret') === false
        && strpos($builderSrc, 'SELECT *') === false
    );
}
$userTableSrc8 = src($root . '/db/tables/user.php');
check(
    'Task8 frozen user DTO columns exist in db/tables/user.php',
    strpos($userTableSrc8, 'Balance') !== false
    && strpos($userTableSrc8, 'User_Status') !== false
    && strpos($userTableSrc8, 'affiliatescount') !== false
    && strpos($userTableSrc8, 'limitchangeloc') !== false
);
check(
    'Task8 BalanceLog columns exist in db/tables/BalanceLog.php (log_balance_change store)',
    strpos(src($root . '/db/tables/BalanceLog.php'), 'balance_before') !== false
    && strpos(src($root . '/db/tables/BalanceLog.php'), 'created_at') !== false
    && strpos($functions, 'INSERT INTO BalanceLog (id_user, actor_id, amount, balance_before, balance_after, source, reason, ref_id, created_at)') !== false
);
$task8HandlerSrcs = [
    'mini_admin_users_list' => between($miniapp, 'function mini_admin_users_list', 'function mini_admin_user_detail'),
    'mini_admin_user_detail' => between($miniapp, 'function mini_admin_user_detail', 'function mini_admin_user_payments'),
    'mini_admin_user_payments' => between($miniapp, 'function mini_admin_user_payments', 'function mini_admin_user_balance_log'),
    'mini_admin_user_balance_log' => between($miniapp, 'function mini_admin_user_balance_log', 'function mini_admin_user_balance_adjust'),
];
foreach ($task8HandlerSrcs as $handlerName => $handlerSrc) {
    $t8MethodPos = strpos($handlerSrc, "if (\$method !== 'GET')");
    $t8CtxPos = strpos($handlerSrc, '$ctx = mini_admin_context();');
    $t8ForbiddenPos = strpos($handlerSrc, 'http_response_code(403)');
    $t8BlockedPos = strpos($handlerSrc, "\$ctx['user']['User_Status']");
    $t8LimitPos = strpos($handlerSrc, 'http_response_code(402)');
    check(
        "Task8 {$handlerName} method-first GET check with obj precedes mini_admin_context",
        $handlerSrc !== ''
        && $t8MethodPos !== false && $t8CtxPos !== false && $t8MethodPos < $t8CtxPos
        && strpos($handlerSrc, "'Method invalid; must be GET', 'obj' => []") !== false
    );
    check(
        "Task8 {$handlerName} 403 not_admin block precedes fresh-blocked 402",
        strpos($handlerSrc, 'if (!$ctx)') !== false
        && strpos($handlerSrc, "'not_admin'") !== false
        && strpos($handlerSrc, "'obj' => []") !== false
        && $t8CtxPos !== false && $t8ForbiddenPos !== false && $t8LimitPos !== false && $t8BlockedPos !== false
        && $t8CtxPos < $t8ForbiddenPos && $t8ForbiddenPos < $t8LimitPos && $t8BlockedPos < $t8LimitPos
    );
    check(
        "Task8 {$handlerName} fresh-blocked 402 on ctx user User_Status with user blocked msg",
        $t8BlockedPos !== false
        && strpos($handlerSrc, "'user blocked'") !== false
    );
}
$usersListSrc = $task8HandlerSrcs['mini_admin_users_list'];
check(
    'Task8 admin_users_list explicit-column SELECT, q/phone/uuid/target lookups folded in',
    strpos($usersListSrc, 'SELECT id, username, Balance, agent, User_Status, number, register FROM user') !== false
    && strpos($usersListSrc, 'SELECT * FROM user') === false
    && strpos($usersListSrc, 'username LIKE :q_name') !== false
    && strpos($usersListSrc, 'id LIKE :q_id') !== false
    && strpos($usersListSrc, "ESCAPE '!'") !== false
    && strpos($usersListSrc, 'number = :phone') !== false
    && strpos($usersListSrc, 'SELECT DISTINCT id_user FROM invoice WHERE uuid = :uuid') !== false
    && strpos($usersListSrc, 'id = :target_user_id') !== false
);
check(
    'Task8 admin_users_list validates target_user_id positivity server-side (422 invalid on negative)',
    strpos($usersListSrc, "\$targetUserId = mini_scalar_int(\$data, 'target_user_id', 0);") !== false
    && strpos($usersListSrc, 'if ($targetUserId < 0)') !== false
    && strpos($usersListSrc, 'http_response_code(422)') !== false
    && strpos($usersListSrc, "'invalid'") !== false
);
check(
    'Task8 admin_users_list paging clamped via mini_history_pagination 10/50 with total/page/pages obj and summary builder',
    strpos($usersListSrc, 'mini_history_pagination($data, 10, 50)') !== false
    && strpos($usersListSrc, "'items' => \$items") !== false
    && strpos($usersListSrc, "'total' => \$total") !== false
    && strpos($usersListSrc, "'page' => \$page") !== false
    && strpos($usersListSrc, "'pages' => \$pages") !== false
    && strpos($usersListSrc, 'mini_admin_user_summary($row)') !== false
);
$userDetailSrc = $task8HandlerSrcs['mini_admin_user_detail'];
check(
    'Task8 admin_user_detail requires positive target_user_id (422 invalid), explicit detail SELECT, 404 not_found, detail DTO obj',
    strpos($userDetailSrc, "\$targetUserId = mini_scalar_int(\$data, 'target_user_id', 0);") !== false
    && strpos($userDetailSrc, 'if ($targetUserId <= 0)') !== false
    && strpos($userDetailSrc, 'http_response_code(422)') !== false
    && strpos($userDetailSrc, "'invalid'") !== false
    && strpos($userDetailSrc, 'SELECT id, username, Balance, agent, User_Status, number, register, affiliatescount, limitchangeloc, limit_usertest, cardpayment FROM user') !== false
    && strpos($userDetailSrc, 'http_response_code(404)') !== false
    && strpos($userDetailSrc, "'not_found'") !== false
    && strpos($userDetailSrc, "'obj' => mini_admin_user_detail_dto(\$row)") !== false
);
$userPaymentsSrc = $task8HandlerSrcs['mini_admin_user_payments'];
check(
    'Task8 admin_user_payments positive target + 404 existence, main-bot scope, explicit receipt SELECT, paging and receipt builder',
    strpos($userPaymentsSrc, 'if ($targetUserId <= 0)') !== false
    && strpos($userPaymentsSrc, 'SELECT id FROM user WHERE id = :target_user_id LIMIT 1') !== false
    && strpos($userPaymentsSrc, 'http_response_code(404)') !== false
    && strpos($userPaymentsSrc, "'not_found'") !== false
    && strpos($userPaymentsSrc, "(bottype IS NULL OR bottype = '')") !== false
    && strpos($userPaymentsSrc, 'SELECT id_order, id_user, price, payment_Status, Payment_Method, time, id_invoice, (receipt_file_id IS NOT NULL AND receipt_file_id <> \'\') AS has_media FROM Payment_report') !== false
    && strpos($userPaymentsSrc, 'ORDER BY id DESC') !== false
    && strpos($userPaymentsSrc, 'mini_history_pagination($data, 10, 50)') !== false
    && strpos($userPaymentsSrc, "'items' => \$items") !== false
    && strpos($userPaymentsSrc, "'total' => \$total") !== false
    && strpos($userPaymentsSrc, "'pages' => \$pages") !== false
    && strpos($userPaymentsSrc, 'mini_admin_receipt_summary($row)') !== false
);
$balanceLogSrc = $task8HandlerSrcs['mini_admin_user_balance_log'];
check(
    'Task8 admin_user_balance_log positive target + 404 existence, explicit BalanceLog SELECT id DESC, paging and balance item builder',
    strpos($balanceLogSrc, 'if ($targetUserId <= 0)') !== false
    && strpos($balanceLogSrc, 'SELECT id FROM user WHERE id = :target_user_id LIMIT 1') !== false
    && strpos($balanceLogSrc, 'http_response_code(404)') !== false
    && strpos($balanceLogSrc, "'not_found'") !== false
    && strpos($balanceLogSrc, 'SELECT created_at, amount, balance_before, balance_after, source, reason, actor_id, ref_id FROM BalanceLog') !== false
    && strpos($balanceLogSrc, 'ORDER BY id DESC') !== false
    && strpos($balanceLogSrc, 'mini_history_pagination($data, 10, 50)') !== false
    && strpos($balanceLogSrc, "'items' => \$items") !== false
    && strpos($balanceLogSrc, "'total' => \$total") !== false
    && strpos($balanceLogSrc, "'pages' => \$pages") !== false
    && strpos($balanceLogSrc, 'mini_admin_balance_log_item($row)') !== false
);
$task8Dispatch = [
    'admin_users_list' => 'mini_admin_users_list',
    'admin_user_detail' => 'mini_admin_user_detail',
    'admin_user_payments' => 'mini_admin_user_payments',
    'admin_user_balance_log' => 'mini_admin_user_balance_log',
];
foreach ($task8Dispatch as $task8Action => $task8Fn) {
    check(
        "Task8 dispatch {$task8Action} registered",
        strpos($miniapp, "'{$task8Action}' => {$task8Fn}(\$data, \$method)") !== false
    );
}
check(
    'Task8 four admin user actions absent from MINIAPP_PUBLIC_ACTIONS (no admin_ in public list)',
    $publicActionsSrc !== '' && strpos($publicActionsSrc, 'admin_') === false && strpos($publicActionsSrc, 'admin_users_list') === false
);

// --- Task 9: admin balance adjust (add/deduct/zero) + manual credit (M7 money ops) ---
$adminBotSrc = src($root . '/admin.php');
$balanceAdjustSrc = between($miniapp, 'function mini_admin_user_balance_adjust', 'function mini_admin_balance_manual_credit');
$manualCreditSrc = between($miniapp, 'function mini_admin_balance_manual_credit', 'function mini_admin_user_block');
check('Task9 mini_admin_user_balance_adjust handler exists', $balanceAdjustSrc !== '');
check('Task9 mini_admin_balance_manual_credit handler exists', $manualCreditSrc !== '');
$task9HandlerSrcs = [
    'mini_admin_user_balance_adjust' => $balanceAdjustSrc,
    'mini_admin_balance_manual_credit' => $manualCreditSrc,
];
$task9Actions = [
    'mini_admin_user_balance_adjust' => 'admin_user_balance_adjust',
    'mini_admin_balance_manual_credit' => 'admin_balance_manual_credit',
];
foreach ($task9HandlerSrcs as $handlerName => $handlerSrc) {
    $task9Action = $task9Actions[$handlerName];
    $t9MethodPos = strpos($handlerSrc, "if (\$method !== 'POST')");
    $t9CtxPos = strpos($handlerSrc, '$ctx = mini_admin_context();');
    $t9ForbiddenPos = strpos($handlerSrc, 'http_response_code(403)');
    $t9BlockedPos = strpos($handlerSrc, "\$ctx['user']['User_Status']");
    $t9LimitPos = strpos($handlerSrc, 'http_response_code(402)');
    check(
        "Task9 {$handlerName} method-first POST check with obj precedes mini_admin_context",
        $handlerSrc !== ''
        && $t9MethodPos !== false && $t9CtxPos !== false && $t9MethodPos < $t9CtxPos
        && strpos($handlerSrc, "'Method invalid; must be POST', 'obj' => []") !== false
    );
    check(
        "Task9 {$handlerName} 403 not_admin block precedes fresh-blocked 402",
        strpos($handlerSrc, 'if (!$ctx)') !== false
        && strpos($handlerSrc, "'not_admin'") !== false
        && strpos($handlerSrc, "'obj' => []") !== false
        && $t9CtxPos !== false && $t9ForbiddenPos !== false && $t9LimitPos !== false && $t9BlockedPos !== false
        && $t9CtxPos < $t9ForbiddenPos && $t9ForbiddenPos < $t9LimitPos && $t9BlockedPos < $t9LimitPos
        && strpos($handlerSrc, "'user blocked'") !== false
    );
    check(
        "Task9 {$handlerName} M7 empty idempotency key 422s before any balance write, claim replays stored response",
        strpos($handlerSrc, '$idemKey = mini_idempotency_key($data);') !== false
        && strpos($handlerSrc, "if (\$idemKey === '')") !== false
        && strpos($handlerSrc, "'idempotency_key_required'") !== false
        && strpos($handlerSrc, "mini_idempotency_claim(\$pdo, \$actorId, '{$task9Action}', \$idemKey)") !== false
        && strpos($handlerSrc, "if (\$idem['state'] === 'replay')") !== false
        && strpos($handlerSrc, 'echo $idem[\'response\'];') !== false
    );
    $t9Key422Pos = strpos($handlerSrc, "'idempotency_key_required'");
    $t9FirstWritePos = false;
    foreach (['admin_manual_balance_add(', 'admin_manual_balance_deduct(', 'addBalance($targetId, $amount)'] as $t9WriteNeedle) {
        $t9WriteAt = strpos($handlerSrc, $t9WriteNeedle);
        if ($t9WriteAt !== false) {
            $t9FirstWritePos = $t9FirstWritePos === false ? $t9WriteAt : min($t9FirstWritePos, $t9WriteAt);
        }
    }
    check(
        "Task9 {$handlerName} empty-key 422 precedes first balance write call",
        $t9Key422Pos !== false && $t9FirstWritePos !== false && $t9Key422Pos < $t9FirstWritePos
    );
    check(
        "Task9 {$handlerName} idempotency store only on success path (stores_before_echo, single store)",
        substr_count($handlerSrc, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($handlerSrc)
        && strpos($handlerSrc, "mini_idempotency_store(\$pdo, \$actorId, '{$task9Action}', \$idemKey, \$responseJson)") !== false
    );
    check(
        "Task9 {$handlerName} positive target_user_id (422 invalid), fresh existence 404 not_found, supplemental logApiRequest audit with actor and delta only",
        strpos($handlerSrc, "\$targetUserId = mini_scalar_int(\$data, 'target_user_id', 0);") !== false
        && strpos($handlerSrc, 'if ($targetUserId <= 0)') !== false
        && strpos($handlerSrc, 'http_response_code(422)') !== false
        && strpos($handlerSrc, "'invalid'") !== false
        && strpos($handlerSrc, 'SELECT id, Balance FROM user WHERE id = :target_user_id LIMIT 1') !== false
        && strpos($handlerSrc, 'http_response_code(404)') !== false
        && strpos($handlerSrc, "'not_found'") !== false
        && strpos($handlerSrc, "logApiRequest(\$headers, ['target_user_id' => \$targetId, 'delta' =>") !== false
        && strpos($handlerSrc, "'actor_id' => \$actorId") !== false
    );
    check(
        "Task9 dispatch {$task9Action} registered and absent from MINIAPP_PUBLIC_ACTIONS",
        strpos($miniapp, "'{$task9Action}' => {$handlerName}(\$data, \$method)") !== false
        && $publicActionsSrc !== '' && strpos($publicActionsSrc, 'admin_') === false && strpos($publicActionsSrc, $task9Action) === false
    );
}
check(
    'Task9 admin_user_balance_adjust validates direction allow-list and amount>0 for add/deduct (422 invalid), naming settlement comment recorded',
    strpos($balanceAdjustSrc, "\$direction = trim(mini_scalar_str(\$data, 'direction'));") !== false
    && strpos($balanceAdjustSrc, "in_array(\$direction, ['add', 'deduct', 'zero'], true)") !== false
    && strpos($balanceAdjustSrc, "\$amount = mini_scalar_int(\$data, 'amount', 0);") !== false
    && strpos($balanceAdjustSrc, "if (\$direction !== 'zero' && \$amount <= 0)") !== false
    && between($miniapp, 'admin_user_balance_adjust = bot add/withdraw branch', 'function mini_admin_user_balance_adjust') !== ''
);
$balanceAddBranchSrc = between($balanceAdjustSrc, "if (\$direction === 'add')", "elseif (\$direction === 'deduct')");
check(
    'Task9 adjust add branch: reason present uses locked admin_manual_balance_add, absent uses addBalance + log_balance_change',
    $balanceAddBranchSrc !== ''
    && strpos($balanceAddBranchSrc, "if (\$reason !== '')") !== false
    && strpos($balanceAddBranchSrc, 'admin_manual_balance_add($targetId, $amount, $reason, $actorId)') !== false
    && strpos($balanceAddBranchSrc, 'addBalance($targetId, $amount);') !== false
    && strpos($balanceAddBranchSrc, "log_balance_change(\$targetId, \$amount, \$before, \$after, 'manual', \$reason, \$actorId, '')") !== false
);
$balanceDeductBranchSrc = between($balanceAdjustSrc, "elseif (\$direction === 'deduct')", '} else {');
check(
    'Task9 adjust deduct branch calls admin_manual_balance_deduct and never addBalance (no negative addBalance withdraw)',
    $balanceDeductBranchSrc !== ''
    && strpos($balanceDeductBranchSrc, 'admin_manual_balance_deduct($targetId, $amount, $reason, $actorId)') !== false
    && strpos($balanceDeductBranchSrc, 'addBalance(') === false
    && strpos($balanceDeductBranchSrc, "\$result['ok']") !== false
);
$addBalanceFnSrc = between($functions, 'function addBalance', 'function admin_manual_balance_add');
check(
    'Task9 addBalance in function.php remains positive-only (amount<=0 no-op) untouched by withdraw',
    $addBalanceFnSrc !== ''
    && strpos($addBalanceFnSrc, 'if ($amount <= 0)') !== false
    && strpos($addBalanceFnSrc, 'Balance = Balance + ?') !== false
);
check(
    'Task9 adjust helper failure (not_enough/overflow) fails closed to 422 invalid via failureCode',
    strpos($balanceAdjustSrc, '$failureCode') !== false
    && strpos($balanceAdjustSrc, "if (\$failureCode !== '')") !== false
    && strpos($balanceAdjustSrc, "'result' => \$failureCode") !== false
);
check(
    'Task9 adjust zero path computes delta from fresh balance, defaults reason zeroed by admin, deducts exact balance through deduct path (adding back only a negative fresh balance)',
    strpos($balanceAdjustSrc, 'direction \'zero\' deducts the exact fresh balance') !== false
    && strpos($balanceAdjustSrc, '$delta = -$before;') !== false
    && strpos($balanceAdjustSrc, "\$zeroReason = \$reason !== '' ? \$reason : 'zeroed by admin';") !== false
    && strpos($balanceAdjustSrc, 'if ($before === 0)') !== false
    && strpos($balanceAdjustSrc, 'admin_manual_balance_deduct($targetId, $before, $zeroReason, $actorId)') !== false
    && strpos($balanceAdjustSrc, 'admin_manual_balance_add($targetId, -$before, $zeroReason, $actorId)') !== false
    && strpos($balanceAdjustSrc, 'log_balance_change(') !== false
);
check(
    'Task9 adjust success obj is {balance} only, stored before echo',
    strpos($balanceAdjustSrc, "'obj' => ['balance' => \$after]") !== false
);
check(
    'Task9 admin_balance_manual_credit requires amount>0 and non-empty reason (422 invalid) before the helper call, mandatory-reason comment recorded',
    between($miniapp, 'admin_balance_manual_credit = manual credit with mandatory reason', 'function mini_admin_balance_manual_credit') !== ''
    && strpos($manualCreditSrc, "\$amount = mini_scalar_int(\$data, 'amount', 0);") !== false
    && strpos($manualCreditSrc, 'if ($amount <= 0)') !== false
    && strpos($manualCreditSrc, "\$reason = trim(mini_scalar_str(\$data, 'reason'));") !== false
    && strpos($manualCreditSrc, "if (\$reason === '')") !== false
    && strpos($manualCreditSrc, "'invalid'") !== false
    && strpos($manualCreditSrc, "if (\$reason === '')") < strpos($manualCreditSrc, 'admin_manual_balance_add(')
);
check(
    'Task9 manual credit calls admin_manual_balance_add only (no direct addBalance, no payment-claim helper) and returns {balance, ref} from helper result',
    strpos($manualCreditSrc, 'admin_manual_balance_add($targetId, $amount, $reason, $actorId)') !== false
    && strpos($manualCreditSrc, 'addBalance(') === false
    && strpos($manualCreditSrc, 'admin_manual_payment_credit(') === false
    && strpos($manualCreditSrc, "\$ref = (string) (\$result['ref'] ?? '');") !== false
    && strpos($manualCreditSrc, "'obj' => ['balance' => \$balance, 'ref' => \$ref]") !== false
);
$manualAddFnSrc = between($functions, 'function admin_manual_balance_add', 'function admin_manual_balance_deduct');
$manualDeductFnSrc = between($functions, 'function admin_manual_balance_deduct', 'function admin_order_price');
check(
    'Task9/R2 shared helpers live once in function.php (admin_manual_balance_add/deduct moved, admin.php call sites intact, no duplicate definitions)',
    substr_count($functions, 'function admin_manual_balance_add(') === 1
    && substr_count($functions, 'function admin_manual_balance_deduct(') === 1
    && strpos($adminBotSrc, 'function admin_manual_balance_add(') === false
    && strpos($adminBotSrc, 'function admin_manual_balance_deduct(') === false
    && strpos($adminBotSrc, 'admin_manual_balance_add($targetId, $amount, $reason, (string) $from_id)') !== false
    && strpos($adminBotSrc, 'admin_manual_balance_deduct($targetId, $amount, $reason, (string) $from_id)') !== false
    && strpos($miniapp, "require_once __DIR__ . '/../function.php';") !== false
);
check(
    'Task9/R2 moved admin_manual_balance_add keeps overflow guard, Payment_report insert and manual BalanceLog write',
    $manualAddFnSrc !== ''
    && strpos($manualAddFnSrc, '$before + $amount > 2147483647') !== false
    && strpos($manualAddFnSrc, "'add balance by admin'") !== false
    && strpos($manualAddFnSrc, 'addBalance($targetId, $amount)') !== false
    && strpos($manualAddFnSrc, "log_balance_change(\$targetId, \$amount, \$before, \$after, 'manual', \$reason, \$actorId, \$randomString)") !== false
);
check(
    'Task9/R2 moved admin_manual_balance_deduct keeps deductBalance gate, not_enough rollback and manual BalanceLog write',
    $manualDeductFnSrc !== ''
    && strpos($manualDeductFnSrc, 'deductBalance($lockedUser, $amount)') !== false
    && strpos($manualDeductFnSrc, "'code' => 'not_enough'") !== false
    && strpos($manualDeductFnSrc, "'low balance by admin'") !== false
    && strpos($manualDeductFnSrc, "log_balance_change(\$targetId, -\$amount, \$before, \$after, 'manual', \$reason, \$actorId, \$randomString)") !== false
);

// --- Task 10: admin user ops (block/verify/confirm-phone/affiliates/location-limit/hide-panel/send-message) ---
// Per-action writes clone the bot branches recorded in inventory §I.2-§I.6:
// block acceptblock_/unbanuserr_ (admin.php:4482,4537-4538), verify verify_/
// unverify- (4504,4509: user.verify '1'/'0' — NOT number; the plan Step 1
// parenthetical conflated verify with confirmnumber_), confirm-phone
// confirmnumber_ (4544: number='confrim number by admin' verbatim sic),
// affiliates bulk removeaffiliateuser- (4650-4654), location-limit
// getlimitchangenewbyuser (10618: user.limitchangeloc), hide-panel
// getuserhide/getuserhideforremove (9034-9036,9061-9067: marzban_panel.
// hide_user JSON list, panel_name required per inventory amendment (1)),
// send-message sendmessageuser_ (1725-1781: direct DM, no DB row).
$blockSrc = between($miniapp, 'function mini_admin_user_block', 'function mini_admin_user_verify');
$verifySrc = between($miniapp, 'function mini_admin_user_verify', 'function mini_admin_user_confirm_phone');
$confirmPhoneSrc = between($miniapp, 'function mini_admin_user_confirm_phone', 'function mini_admin_user_affiliates_remove');
$affiliatesSrc = between($miniapp, 'function mini_admin_user_affiliates_remove', 'function mini_admin_user_location_limit');
$locationSrc = between($miniapp, 'function mini_admin_user_location_limit', 'function mini_admin_user_hide_panel');
$hidePanelSrc = between($miniapp, 'function mini_admin_user_hide_panel', 'function mini_admin_user_send_message');
$sendMsgSrc = between($miniapp, 'function mini_admin_user_send_message', 'function mini_admin_service_summary');
$task10HandlerSrcs = [
    'mini_admin_user_block' => $blockSrc,
    'mini_admin_user_verify' => $verifySrc,
    'mini_admin_user_confirm_phone' => $confirmPhoneSrc,
    'mini_admin_user_affiliates_remove' => $affiliatesSrc,
    'mini_admin_user_location_limit' => $locationSrc,
    'mini_admin_user_hide_panel' => $hidePanelSrc,
    'mini_admin_user_send_message' => $sendMsgSrc,
];
$task10Actions = [
    'mini_admin_user_block' => 'admin_user_block',
    'mini_admin_user_verify' => 'admin_user_verify',
    'mini_admin_user_confirm_phone' => 'admin_user_confirm_phone',
    'mini_admin_user_affiliates_remove' => 'admin_user_affiliates_remove',
    'mini_admin_user_location_limit' => 'admin_user_location_limit',
    'mini_admin_user_hide_panel' => 'admin_user_hide_panel',
    'mini_admin_user_send_message' => 'admin_user_send_message',
];
$task10WriteNeedles = [
    'mini_admin_user_block' => ['UPDATE user SET User_Status'],
    'mini_admin_user_verify' => ['UPDATE user SET verify'],
    'mini_admin_user_confirm_phone' => ['UPDATE user SET number'],
    'mini_admin_user_affiliates_remove' => ['UPDATE user SET affiliatescount'],
    'mini_admin_user_location_limit' => ['UPDATE user SET limitchangeloc'],
    'mini_admin_user_hide_panel' => ['UPDATE marzban_panel SET hide_user'],
    'mini_admin_user_send_message' => ["sendmessage(\$targetId, \$text, null, 'HTML')"],
];
foreach ($task10HandlerSrcs as $handlerName => $handlerSrc) {
    $task10Action = $task10Actions[$handlerName];
    check("Task10 {$handlerName} handler exists", $handlerSrc !== '');
    $t10MethodPos = strpos($handlerSrc, "if (\$method !== 'POST')");
    $t10CtxPos = strpos($handlerSrc, '$ctx = mini_admin_context();');
    $t10ForbiddenPos = strpos($handlerSrc, 'http_response_code(403)');
    $t10BlockedPos = strpos($handlerSrc, "\$ctx['user']['User_Status']");
    $t10LimitPos = strpos($handlerSrc, 'http_response_code(402)');
    check(
        "Task10 {$handlerName} method-first POST check with obj precedes mini_admin_context",
        $handlerSrc !== ''
        && $t10MethodPos !== false && $t10CtxPos !== false && $t10MethodPos < $t10CtxPos
        && strpos($handlerSrc, "'Method invalid; must be POST', 'obj' => []") !== false
    );
    check(
        "Task10 {$handlerName} 403 not_admin block precedes fresh-blocked 402",
        strpos($handlerSrc, 'if (!$ctx)') !== false
        && strpos($handlerSrc, "'not_admin'") !== false
        && strpos($handlerSrc, "'obj' => []") !== false
        && $t10CtxPos !== false && $t10ForbiddenPos !== false && $t10LimitPos !== false && $t10BlockedPos !== false
        && $t10CtxPos < $t10ForbiddenPos && $t10ForbiddenPos < $t10LimitPos && $t10BlockedPos < $t10LimitPos
        && strpos($handlerSrc, "'user blocked'") !== false
    );
    check(
        "Task10 {$handlerName} M7 empty idempotency key 422s before any write, claim replays stored response (uniform, all seven)",
        strpos($handlerSrc, '$idemKey = mini_idempotency_key($data);') !== false
        && strpos($handlerSrc, "if (\$idemKey === '')") !== false
        && strpos($handlerSrc, "'idempotency_key_required'") !== false
        && strpos($handlerSrc, "mini_idempotency_claim(\$pdo, \$actorId, '{$task10Action}', \$idemKey)") !== false
        && strpos($handlerSrc, "if (\$idem['state'] === 'replay')") !== false
        && strpos($handlerSrc, 'echo $idem[\'response\'];') !== false
    );
    $t10Key422Pos = strpos($handlerSrc, "'idempotency_key_required'");
    $t10FirstWritePos = false;
    foreach ($task10WriteNeedles[$handlerName] as $t10WriteNeedle) {
        $t10WriteAt = strpos($handlerSrc, $t10WriteNeedle);
        if ($t10WriteAt !== false) {
            $t10FirstWritePos = $t10FirstWritePos === false ? $t10WriteAt : min($t10FirstWritePos, $t10WriteAt);
        }
    }
    check(
        "Task10 {$handlerName} empty-key 422 precedes first write call",
        $t10Key422Pos !== false && $t10FirstWritePos !== false && $t10Key422Pos < $t10FirstWritePos
    );
    check(
        "Task10 {$handlerName} idempotency store only on success path (stores_before_echo, single store)",
        substr_count($handlerSrc, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($handlerSrc)
        && strpos($handlerSrc, "mini_idempotency_store(\$pdo, \$actorId, '{$task10Action}', \$idemKey, \$responseJson)") !== false
    );
    check(
        "Task10 {$handlerName} positive target_user_id (422 invalid), fresh existence 404 not_found",
        strpos($handlerSrc, "\$targetUserId = mini_scalar_int(\$data, 'target_user_id', 0);") !== false
        && strpos($handlerSrc, 'if ($targetUserId <= 0)') !== false
        && strpos($handlerSrc, 'http_response_code(422)') !== false
        && strpos($handlerSrc, "'invalid'") !== false
        && strpos($handlerSrc, 'http_response_code(404)') !== false
        && strpos($handlerSrc, "'not_found'") !== false
    );
    check(
        "Task10 {$handlerName} dispatch {$task10Action} registered and absent from MINIAPP_PUBLIC_ACTIONS",
        strpos($miniapp, "'{$task10Action}' => {$handlerName}(\$data, \$method)") !== false
        && $publicActionsSrc !== '' && strpos($publicActionsSrc, 'admin_') === false && strpos($publicActionsSrc, $task10Action) === false
    );
}
check(
    'Task10 bot source pins: acceptblock_ block, unbanuserr_ Active + single-space description_blocking, verify_/unverify- 1/0, confirmnumber_ sentinel',
    strpos($adminBotSrc, 'update("user", "User_Status", "block", "id", $iduser)') !== false
    && strpos($adminBotSrc, 'update("user", "User_Status", "Active", "id", $iduser)') !== false
    && strpos($adminBotSrc, 'update("user", "description_blocking", " ", "id", $iduser)') !== false
    && strpos($adminBotSrc, 'update("user", "verify", "1", "id", $iduser)') !== false
    && strpos($adminBotSrc, 'update("user", "verify", "0", "id", $iduser)') !== false
    && strpos($adminBotSrc, 'update("user", "number", "confrim number by admin", "id", $iduser)') !== false
);
check(
    'Task10 bot source pins: removeaffiliateuser- bulk writes, limitchangeloc write, getuserhide hide_user append, sendmessageuser_ direct sendmessage',
    strpos($adminBotSrc, 'update("user", "affiliatescount", "0", "id", $iduser)') !== false
    && strpos($adminBotSrc, 'update("user", "affiliates", "0", "affiliates", $iduser)') !== false
    && strpos($adminBotSrc, 'update("user", "limitchangeloc", $text, "id", $userdate[\'id_user\'])') !== false
    && strpos($adminBotSrc, 'update("marzban_panel", "hide_user", $hideuserid, "name_panel", $user[\'Processing_value\'])') !== false
    && strpos($adminBotSrc, "sendmessage(\$userdata['iduser'], \$textsendadmin, null, 'HTML')") !== false
);
$userTableSrc10 = src($root . '/db/tables/user.php');
check(
    'Task10 user columns verified in db/tables/user.php (User_Status, verify, number, affiliates, affiliatescount, limitchangeloc, description_blocking)',
    strpos($userTableSrc10, 'User_Status') !== false
    && strpos($userTableSrc10, 'verify') !== false
    && strpos($userTableSrc10, 'description_blocking') !== false
    && strpos($userTableSrc10, 'limitchangeloc') !== false
    && strpos($userTableSrc10, 'affiliatescount') !== false
    && strpos(src($root . '/db/tables/marzban_panel.php'), 'hide_user') !== false
);
check(
    'Task10 block: scalar-presence + FILTER_VALIDATE_BOOLEAN parse, block/Active values, unblock resets description_blocking to single space, prepared UPDATEs, rowCount race guard, clearSelectCache user, {user_status} obj',
    strpos($blockSrc, "is_scalar(\$data['block'] ?? null)") !== false
    && strpos($blockSrc, "filter_var(mini_scalar_str(\$data, 'block'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)") !== false
    && strpos($blockSrc, 'if ($block === null)') !== false
    && strpos($blockSrc, "\$userStatus = \$block ? 'block' : 'Active';") !== false
    && strpos($blockSrc, "UPDATE user SET User_Status = :user_status WHERE id = :target_user_id") !== false
    && strpos($blockSrc, "UPDATE user SET User_Status = :user_status, description_blocking = ' ' WHERE id = :target_user_id") !== false
    && strpos($blockSrc, 'if ($stmt->rowCount() !== 1)') !== false
    && strpos($blockSrc, "clearSelectCache('user')") !== false
    && strpos($blockSrc, "'obj' => ['user_status' => \$userStatus]") !== false
    && between($miniapp, 'acceptblock_', 'function mini_admin_user_block') !== ''
);
check(
    'Task10 verify: writes user.verify 1/0 only (never number), returns frozen {number} as the unchanged current number',
    strpos($verifySrc, "is_scalar(\$data['verified'] ?? null)") !== false
    && strpos($verifySrc, "filter_var(mini_scalar_str(\$data, 'verified'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)") !== false
    && strpos($verifySrc, 'if ($verified === null)') !== false
    && strpos($verifySrc, "\$verifyValue = \$verified ? '1' : '0';") !== false
    && strpos($verifySrc, "UPDATE user SET verify = :verify WHERE id = :target_user_id") !== false
    && strpos($verifySrc, 'SET number') === false
    && strpos($verifySrc, "'obj' => ['number' => \$number]") !== false
    && strpos($verifySrc, "clearSelectCache('user')") !== false
);
check(
    'Task10 confirm-phone: writes verbatim sentinel number=confrim number by admin via prepared UPDATE, returns {number} sentinel',
    strpos($confirmPhoneSrc, "\$confirmedNumber = 'confrim number by admin';") !== false
    && strpos($confirmPhoneSrc, "UPDATE user SET number = :number WHERE id = :target_user_id") !== false
    && strpos($confirmPhoneSrc, "'obj' => ['number' => \$confirmedNumber]") !== false
    && strpos($confirmPhoneSrc, "clearSelectCache('user')") !== false
);
check(
    'Task10 affiliates-remove: bulk semantics only (count=0 by id, detach by affiliates=id), no single-detach decrement, supplemental audit without payload, {affiliatescount:0}',
    strpos($affiliatesSrc, "UPDATE user SET affiliatescount = '0' WHERE id = :target_user_id") !== false
    && strpos($affiliatesSrc, "UPDATE user SET affiliates = '0' WHERE affiliates = :target_user_id") !== false
    && strpos($affiliatesSrc, 'affiliatescount - 1') === false
    && strpos($affiliatesSrc, '$pdo->beginTransaction();') !== false
    && strpos($affiliatesSrc, '$pdo->commit();') !== false
    && strpos($affiliatesSrc, "logApiRequest(\$headers, ['target_user_id' => \$targetId, 'actor_id' => \$actorId], 'admin_user_affiliates_remove')") !== false
    && strpos($affiliatesSrc, "'obj' => ['affiliatescount' => 0]") !== false
    && strpos($affiliatesSrc, "clearSelectCache('user')") !== false
);
check(
    'Task10 location-limit: presence-checked limit>=0 (422 invalid), writes user.limitchangeloc verbatim, {limit} obj',
    strpos($locationSrc, "is_scalar(\$data['limit'] ?? null)") !== false
    && strpos($locationSrc, "\$limit = mini_scalar_int(\$data, 'limit', 0);") !== false
    && strpos($locationSrc, 'if ($limit < 0)') !== false
    && strpos($locationSrc, "UPDATE user SET limitchangeloc = :limit WHERE id = :target_user_id") !== false
    && strpos($locationSrc, "'obj' => ['limit' => \$limit]") !== false
    && strpos($locationSrc, "clearSelectCache('user')") !== false
);
check(
    'Task10 hide-panel: panel_name required (422 when empty), marzban_panel.hide_user JSON dedupe-append/remove, prepared UPDATE by name_panel, {hidden} obj, cache clear marzban_panel',
    strpos($hidePanelSrc, "\$panelName = trim(mini_scalar_str(\$data, 'panel_name'));") !== false
    && strpos($hidePanelSrc, "if (\$panelName === '')") !== false
    && strpos($hidePanelSrc, 'SELECT name_panel, hide_user FROM marzban_panel WHERE name_panel = :panel_name LIMIT 1') !== false
    && strpos($hidePanelSrc, "filter_var(mini_scalar_str(\$data, 'hidden'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)") !== false
    && strpos($hidePanelSrc, 'if ($hidden === null)') !== false
    && strpos($hidePanelSrc, 'in_array($targetIdStr, $hiddenListNormalized, true)') !== false
    && strpos($hidePanelSrc, 'if ($hiddenListNormalized !== $originalList)') !== false
    && strpos($hidePanelSrc, "UPDATE marzban_panel SET hide_user = :hide_user WHERE name_panel = :panel_name") !== false
    && strpos($hidePanelSrc, "'obj' => ['hidden' => \$hidden]") !== false
    && strpos($hidePanelSrc, "clearSelectCache('marzban_panel')") !== false
);
check(
    'Task10 send-message: text<=4096 (422 over/empty), bot sendmessage helper call, 502 send_failed without store on failure, body never logged (no logApiRequest in handler), {sent:true}',
    strpos($sendMsgSrc, "\$text = mini_scalar_str(\$data, 'text');") !== false
    && strpos($sendMsgSrc, '4096') !== false
    && strpos($sendMsgSrc, "if (\$textLength > 4096)") !== false
    && strpos($sendMsgSrc, "sendmessage(\$targetId, \$text, null, 'HTML')") !== false
    && strpos($sendMsgSrc, "'send_failed'") !== false
    && strpos($sendMsgSrc, 'http_response_code(502)') !== false
    && strpos($sendMsgSrc, 'logApiRequest') === false
    && strpos($sendMsgSrc, "'obj' => ['sent' => true]") !== false
    && strpos($sendMsgSrc, 'mini_idempotency_store($pdo,') > strpos($sendMsgSrc, "sendmessage(\$targetId, \$text, null, 'HTML')")
);

// --- Task 11: admin services reads + extend/disable ---
// Extend clones the bot R4 flow (admin.php extendadmin_ :9359, step handlers
// :9386/:9398 intermediates name_product/price_product=0/Volume/Service_time,
// confirmserivceadmin- :9432: status allowlist + ManagePanel->extend exact
// shape + service_other extend_user_by_admin with acting admin id + Status
// active) under controller amendment (6): PANEL-FIRST — the panel extend call
// runs BEFORE any local Volume/Service_time/Status/service_other write, and a
// panel failure returns 502 with no local change. Data-flow evidence for
// panel-first: panels.php ManagePanel::extend() (panels.php:195) consumes its
// scalar args $new_limit/$time_day directly (data_limit_new_add/time_new_add
// arithmetic at :233/:236) and reads the invoice only for the notifctions
// reset + success mark (its own pre-existing panel-lib behaviour, also in the
// bot path); it never reads invoice.Volume/Service_time, so no pre-write is
// required to feed it. Disable clones the single-invoice bot toggle
// (changestatusadmin_ :10816 prompt guards, confirmaccountdisableadmin_
// :10853: Change_status panel-first, then invoice.Status derived from the
// re-read DataUser status) keyed by the frozen `disabled` bool; the queued
// per-user activeconfig-/disableconfig- branches stay Phase 2 OUT.
$serviceSummarySrc = between($miniapp, 'function mini_admin_service_summary', 'function mini_admin_service_detail_dto');
$serviceDetailDtoSrc = between($miniapp, 'function mini_admin_service_detail_dto', 'function mini_admin_services_list');
$servicesListSrc = between($miniapp, 'function mini_admin_services_list', 'function mini_admin_service_detail');
$serviceDetailSrc = between($miniapp, 'function mini_admin_service_detail', 'function mini_admin_service_extend');
$serviceExtendSrc = between($miniapp, 'function mini_admin_service_extend', 'function mini_admin_service_disable');
$serviceDisableSrc = between($miniapp, 'function mini_admin_service_disable', 'function mini_admin_service_remove');
check(
    'Task11 service DTO builders exist (summary + detail = summary + volume/service_time)',
    $serviceSummarySrc !== '' && $serviceDetailDtoSrc !== ''
    && strpos($serviceDetailDtoSrc, 'mini_admin_service_summary($row)') !== false
    && strpos($serviceDetailDtoSrc, "\$dto['volume'] = (string) (\$row['Volume'] ?? '');") !== false
    && strpos($serviceDetailDtoSrc, "\$dto['service_time'] = (string) (\$row['Service_time'] ?? '');") !== false
);
check(
    'Task11 AdminServiceSummary frozen DTO maps explicit invoice columns 1:1',
    strpos($serviceSummarySrc, "'id_invoice' => (string) (\$row['id_invoice'] ?? '')") !== false
    && strpos($serviceSummarySrc, "'username' => (string) (\$row['username'] ?? '')") !== false
    && strpos($serviceSummarySrc, "'id_user' => (string) (\$row['id_user'] ?? '')") !== false
    && strpos($serviceSummarySrc, "'status' => (string) (\$row['Status'] ?? '')") !== false
    && strpos($serviceSummarySrc, "'location' => (string) (\$row['Service_location'] ?? '')") !== false
    && strpos($serviceSummarySrc, "'product' => (string) (\$row['name_product'] ?? '')") !== false
    && strpos($serviceSummarySrc, "'price' => (int) (\$row['price_product'] ?? 0)") !== false
    && strpos($serviceSummarySrc, "'time_sell' => (string) (\$row['time_sell'] ?? '')") !== false
    && strpos($serviceSummarySrc, "'note' => (string) (\$row['note'] ?? '')") !== false
);
foreach (['mini_admin_service_summary' => $serviceSummarySrc, 'mini_admin_service_detail_dto' => $serviceDetailDtoSrc] as $task11BuilderName => $task11BuilderSrc) {
    check(
        "Task11 {$task11BuilderName} DTO allow-list: no bottype/panel credential keys, no SELECT * passthrough",
        $task11BuilderSrc !== ''
        && strpos($task11BuilderSrc, 'bottype') === false
        && strpos($task11BuilderSrc, 'url_panel') === false
        && strpos($task11BuilderSrc, 'password_panel') === false
        && strpos($task11BuilderSrc, 'bot_token') === false
        && strpos($task11BuilderSrc, 'webhook_secret') === false
        && strpos($task11BuilderSrc, 'SELECT *') === false
    );
}
check(
    'Task11 frozen service DTO columns exist in db/tables/invoice.php',
    strpos(src($root . '/db/tables/invoice.php'), "'create' => <<<SQL") !== false
    && strpos(src($root . '/db/tables/invoice.php'), 'id_invoice varchar(200)') !== false
    && strpos(src($root . '/db/tables/invoice.php'), 'Volume varchar(200)') !== false
    && strpos(src($root . '/db/tables/invoice.php'), 'Service_time varchar(200)') !== false
    && strpos(src($root . '/db/tables/service_other.php'), 'id_user varchar(500)') !== false
    && strpos(src($root . '/db/tables/marzban_panel.php'), 'Methodextend') !== false
);
$task11GetHandlers = [
    'mini_admin_services_list' => $servicesListSrc,
    'mini_admin_service_detail' => $serviceDetailSrc,
];
foreach ($task11GetHandlers as $task11HandlerName => $task11HandlerSrc) {
    $t11MethodPos = strpos($task11HandlerSrc, "if (\$method !== 'GET')");
    $t11CtxPos = strpos($task11HandlerSrc, '$ctx = mini_admin_context();');
    $t11ForbiddenPos = strpos($task11HandlerSrc, 'http_response_code(403)');
    $t11BlockedPos = strpos($task11HandlerSrc, "\$ctx['user']['User_Status']");
    $t11LimitPos = strpos($task11HandlerSrc, 'http_response_code(402)');
    check(
        "Task11 {$task11HandlerName} method-first GET check with obj precedes mini_admin_context",
        $task11HandlerSrc !== ''
        && $t11MethodPos !== false && $t11CtxPos !== false && $t11MethodPos < $t11CtxPos
        && strpos($task11HandlerSrc, "'Method invalid; must be GET', 'obj' => []") !== false
    );
    check(
        "Task11 {$task11HandlerName} 403 not_admin block precedes fresh-blocked 402",
        strpos($task11HandlerSrc, 'if (!$ctx)') !== false
        && strpos($task11HandlerSrc, "'not_admin'") !== false
        && strpos($task11HandlerSrc, "'obj' => []") !== false
        && $t11CtxPos !== false && $t11ForbiddenPos !== false && $t11LimitPos !== false && $t11BlockedPos !== false
        && $t11CtxPos < $t11ForbiddenPos && $t11ForbiddenPos < $t11LimitPos && $t11BlockedPos < $t11LimitPos
        && strpos($task11HandlerSrc, "'user blocked'") !== false
    );
}
check(
    'Task11 dispatch admin_services_list/admin_service_detail registered and absent from MINIAPP_PUBLIC_ACTIONS',
    strpos($miniapp, "'admin_services_list' => mini_admin_services_list(\$data, \$method)") !== false
    && strpos($miniapp, "'admin_service_detail' => mini_admin_service_detail(\$data, \$method)") !== false
    && $publicActionsSrc !== '' && strpos($publicActionsSrc, 'admin_') === false
);
check(
    'Task11 admin_services_list explicit-column SELECT (no *), q LIKE search, status filter, paging clamp 10/50 with total/page/pages + summary builder',
    strpos($servicesListSrc, 'SELECT id_invoice, username, id_user, Status, Service_location, name_product, price_product, time_sell, note FROM invoice') !== false
    && strpos($servicesListSrc, 'SELECT * FROM invoice') === false
    && strpos($servicesListSrc, 'username LIKE :q_name') !== false
    && strpos($servicesListSrc, 'note LIKE :q_note') !== false
    && strpos($servicesListSrc, 'id_invoice LIKE :q_id') !== false
    && strpos($servicesListSrc, "ESCAPE '!'") !== false
    && strpos($servicesListSrc, 'Status = :status') !== false
    && strpos($servicesListSrc, 'mini_history_pagination($data, 10, 50)') !== false
    && strpos($servicesListSrc, "'items' => \$items") !== false
    && strpos($servicesListSrc, "'total' => \$total") !== false
    && strpos($servicesListSrc, "'page' => \$page") !== false
    && strpos($servicesListSrc, "'pages' => \$pages") !== false
    && strpos($servicesListSrc, 'mini_admin_service_summary($row)') !== false
);
check(
    'Task11 GET parser carries id_invoice as scalar string (varchar token id; int cast would zero hex-token invoices)',
    strpos($getParserSrc, "'id_invoice' => isset(\$_GET['id_invoice']) && is_scalar(\$_GET['id_invoice']) ? (string) \$_GET['id_invoice'] : ''") !== false
);
check(
    'Task11 admin_service_detail explicit columns incl Volume/Service_time, scalar non-empty id_invoice 422 (varchar token id, not int), 404 not_found, detail DTO builder',
    strpos($serviceDetailSrc, 'SELECT id_invoice, username, id_user, Status, Service_location, name_product, price_product, time_sell, note, Volume, Service_time, auto_extend, auto_extend_spec, auto_extend_retries, auto_extend_attempts, auto_extend_last_attempt FROM invoice WHERE id_invoice = :id_invoice LIMIT 1') !== false
    && strpos($serviceDetailSrc, 'SELECT * FROM invoice') === false
    && strpos($serviceDetailSrc, "\$idInvoice = trim(mini_scalar_str(\$data, 'id_invoice'));") !== false
    && strpos($serviceDetailSrc, "if (\$idInvoice === '')") !== false
    && strpos($serviceDetailSrc, 'http_response_code(422)') !== false
    && strpos($serviceDetailSrc, "'invalid'") !== false
    && strpos($serviceDetailSrc, 'http_response_code(404)') !== false
    && strpos($serviceDetailSrc, "'not_found'") !== false
    && strpos($serviceDetailSrc, 'mini_admin_service_detail_dto($row)') !== false
    && strpos($serviceDetailSrc, 'bottype') === false
);
$task11PostHandlers = [
    'mini_admin_service_extend' => [$serviceExtendSrc, 'admin_service_extend'],
    'mini_admin_service_disable' => [$serviceDisableSrc, 'admin_service_disable'],
];
foreach ($task11PostHandlers as $task11HandlerName => [$task11HandlerSrc, $task11Action]) {
    $t11MethodPos = strpos($task11HandlerSrc, "if (\$method !== 'POST')");
    $t11CtxPos = strpos($task11HandlerSrc, '$ctx = mini_admin_context();');
    $t11ForbiddenPos = strpos($task11HandlerSrc, 'http_response_code(403)');
    $t11BlockedPos = strpos($task11HandlerSrc, "\$ctx['user']['User_Status']");
    $t11LimitPos = strpos($task11HandlerSrc, 'http_response_code(402)');
    check(
        "Task11 {$task11HandlerName} method-first POST check with obj precedes mini_admin_context",
        $task11HandlerSrc !== ''
        && $t11MethodPos !== false && $t11CtxPos !== false && $t11MethodPos < $t11CtxPos
        && strpos($task11HandlerSrc, "'Method invalid; must be POST', 'obj' => []") !== false
    );
    check(
        "Task11 {$task11HandlerName} 403 not_admin block precedes fresh-blocked 402",
        strpos($task11HandlerSrc, 'if (!$ctx)') !== false
        && strpos($task11HandlerSrc, "'not_admin'") !== false
        && strpos($task11HandlerSrc, "'obj' => []") !== false
        && $t11CtxPos !== false && $t11ForbiddenPos !== false && $t11LimitPos !== false && $t11BlockedPos !== false
        && $t11CtxPos < $t11ForbiddenPos && $t11ForbiddenPos < $t11LimitPos && $t11BlockedPos < $t11LimitPos
        && strpos($task11HandlerSrc, "'user blocked'") !== false
    );
    check(
        "Task11 {$task11HandlerName} M7 empty idempotency key 422 (idempotency-required), claim replays stored response",
        strpos($task11HandlerSrc, '$idemKey = mini_idempotency_key($data);') !== false
        && strpos($task11HandlerSrc, "if (\$idemKey === '')") !== false
        && strpos($task11HandlerSrc, "'idempotency_key_required'") !== false
        && strpos($task11HandlerSrc, "mini_idempotency_claim(\$pdo, \$actorId, '{$task11Action}', \$idemKey)") !== false
        && strpos($task11HandlerSrc, "if (\$idem['state'] === 'replay')") !== false
        && strpos($task11HandlerSrc, 'echo $idem[\'response\'];') !== false
    );
    check(
        "Task11 {$task11HandlerName} idempotency store only on success path (stores_before_echo, single store), supplemental logApiRequest audit (R10)",
        substr_count($task11HandlerSrc, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($task11HandlerSrc)
        && strpos($task11HandlerSrc, "mini_idempotency_store(\$pdo, \$actorId, '{$task11Action}', \$idemKey, \$responseJson)") !== false
        && strpos($task11HandlerSrc, "logApiRequest(\$headers,") !== false
        && strpos($task11HandlerSrc, "'{$task11Action}')") !== false
    );
    check(
        "Task11 {$task11HandlerName} dispatch {$task11Action} registered and absent from MINIAPP_PUBLIC_ACTIONS",
        strpos($miniapp, "'{$task11Action}' => {$task11HandlerName}(\$data, \$method)") !== false
        && $publicActionsSrc !== '' && strpos($publicActionsSrc, 'admin_') === false && strpos($publicActionsSrc, $task11Action) === false
    );
    check(
        "Task11 {$task11HandlerName} fresh invoice load by id_invoice with 404 not_found on unknown id",
        strpos($task11HandlerSrc, 'FROM invoice WHERE id_invoice = :id_invoice LIMIT 1') !== false
        && strpos($task11HandlerSrc, 'http_response_code(404)') !== false
        && strpos($task11HandlerSrc, "'not_found'") !== false
    );
}
check(
    'Task11 bot source pins: extend intermediates, confirm allowlist + ManagePanel->extend exact shape, service_other extend_user_by_admin + Status active',
    strpos($adminBotSrc, 'update("invoice", "Volume", $prodcut[\'Volume_constraint\'], "id_invoice", $userdate[\'id_invoice\'])') !== false
    && strpos($adminBotSrc, '$prodcut[\'code_product\'] = "custom_volume";') !== false
    && strpos($adminBotSrc, "in_array(\$nameloc['Status'], ['active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold'])") !== false
    && strpos($adminBotSrc, "\$ManagePanel->extend(\$marzban_list_get['Methodextend'], \$prodcut['Volume_constraint'], \$prodcut['Service_time'], \$nameloc['username'], \$prodcut['code_product'], \$marzban_list_get['code_panel'])") !== false
    && strpos($adminBotSrc, 'INSERT IGNORE INTO service_other (id_user, username, value, type, time, price, output, status)') !== false
    && strpos($adminBotSrc, '$type = "extend_user_by_admin";') !== false
    && strpos($adminBotSrc, 'update("invoice", "Status", "active", "id_invoice", $id_invoice)') !== false
);
check(
    'Task11 bot source pins: confirmaccountdisableadmin_ Change_status panel-first then DataUser-derived active/disablebyadmin',
    strpos($adminBotSrc, "\$ManagePanel->Change_status(\$nameloc['username'], \$nameloc['Service_location'])") !== false
    && strpos($adminBotSrc, 'update("invoice", "Status", "active", "id_invoice", $nameloc[\'id_invoice\'])') !== false
    && strpos($adminBotSrc, 'update("invoice", "Status", "disablebyadmin", "id_invoice", $nameloc[\'id_invoice\'])') !== false
);
$panelsSrc11 = src($root . '/panels.php');
$panelExtendSrc = between($panelsSrc11, 'function extend(', 'function extra_volume(');
check(
    'Task11 panel-first data-flow evidence: ManagePanel::extend consumes scalar $new_limit/$time_day args directly and never reads invoice Volume/Service_time (no DB pre-write required)',
    $panelExtendSrc !== ''
    && strpos($panelExtendSrc, 'function extend($Method_extend, $new_limit, $time_day, $username, $code_product, $name_panel') !== false
    && strpos($panelExtendSrc, '$data_limit_new_add = $new_limit == 0 ? 0 : $data_limit_old + ($new_limit * pow(1024, 3));') !== false
    && strpos($panelExtendSrc, '$time_new_add = $time_day == 0 ? 0 : $time_old + ($time_day * 86400);') !== false
    && strpos($panelExtendSrc, "\$invoice['Volume']") === false
    && strpos($panelExtendSrc, "\$invoice['Service_time']") === false
);
$t11ExtendPanelPos = strpos($serviceExtendSrc, "\$ManagePanel->extend(\$panelRow['Methodextend'] ?? '', \$volumeGb, \$days, \$invoiceUsername, 'custom_volume', \$panelRow['code_panel'] ?? '')");
$t11ExtendUpdatePos = strpos($serviceExtendSrc, 'UPDATE invoice SET name_product = :name_product, price_product = :price_product, Volume = :volume, Service_time = :service_time, Status = :status WHERE id_invoice = :id_invoice');
$t11ExtendInsertPos = strpos($serviceExtendSrc, 'INSERT IGNORE INTO service_other (id_user, username, value, type, time, price, output, status)');
$t11ExtendFailPos = strpos($serviceExtendSrc, "if (!is_array(\$extend) || (\$extend['status'] ?? false) == false)");
check(
    'Task11 extend: scalars volume_gb/days >=0 with both-zero 422, removeby* 404 before R4 allowlist 422, unknown id 404',
    $serviceExtendSrc !== ''
    && strpos($serviceExtendSrc, "\$volumeGb = mini_scalar_int(\$data, 'volume_gb', 0);") !== false
    && strpos($serviceExtendSrc, "\$days = mini_scalar_int(\$data, 'days', 0);") !== false
    && strpos($serviceExtendSrc, 'if ($volumeGb < 0 || $days < 0)') !== false
    && strpos($serviceExtendSrc, 'if ($volumeGb === 0 && $days === 0)') !== false
    && strpos($serviceExtendSrc, "strpos(\$normalizedStatus, 'removeby') === 0") !== false
    && strpos($serviceExtendSrc, "in_array((string) (\$invoiceRow['Status'] ?? ''), ['active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold'], true)") !== false
    && strpos($serviceExtendSrc, '$removedPos') === false
);
check(
    'Task11 extend PANEL-FIRST (amendment 6): ManagePanel->extend exact bot call shape precedes every local invoice/service_other write; failure branch 502 before writes, Throwable caught to 502',
    $t11ExtendPanelPos !== false && $t11ExtendUpdatePos !== false && $t11ExtendInsertPos !== false && $t11ExtendFailPos !== false
    && $t11ExtendPanelPos < $t11ExtendUpdatePos && $t11ExtendPanelPos < $t11ExtendInsertPos
    && $t11ExtendFailPos > $t11ExtendPanelPos && $t11ExtendFailPos < $t11ExtendUpdatePos
    && strpos($serviceExtendSrc, 'catch (Throwable $e)') !== false
    && strpos(substr($serviceExtendSrc, $t11ExtendFailPos, $t11ExtendUpdatePos - $t11ExtendFailPos), 'http_response_code(502)') !== false
);
check(
    'Task11 extend success writes: invoice name/price=0/Volume/Service_time absolute set + Status active, service_other extend_user_by_admin paid with acting admin id_user, bustPanelDataCache, frozen {id_invoice,status} obj',
    strpos($serviceExtendSrc, "':price_product' => '0'") !== false
    && strpos($serviceExtendSrc, "':status' => 'active'") !== false
    && strpos($serviceExtendSrc, '$value = $volumeGb . "_" . $days;') !== false
    && strpos($serviceExtendSrc, "':id_user' => \$actorId") !== false
    && strpos($serviceExtendSrc, "':type' => 'extend_user_by_admin'") !== false
    && strpos($serviceExtendSrc, "':price' => '0'") !== false
    && strpos($serviceExtendSrc, "':status' => 'paid'") !== false
    && strpos($serviceExtendSrc, "':output' => json_encode(\$extend)") !== false
    && strpos($serviceExtendSrc, 'bustPanelDataCache($panelName, $invoiceUsername)') !== false
    && strpos($serviceExtendSrc, "clearSelectCache('invoice')") !== false
    && strpos($serviceExtendSrc, "'obj' => ['id_invoice' => \$idInvoice, 'status' => 'active']") !== false
);
$t11RemovebyPos = strpos($serviceExtendSrc, "strpos(\$normalizedStatus, 'removeby') === 0");
$t11AllowlistPos = strpos($serviceExtendSrc, "['active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold'], true");
check(
    'Task11 extend removeby* 404 branch precedes the R4 status allowlist',
    $t11RemovebyPos !== false && $t11AllowlistPos !== false && $t11RemovebyPos < $t11AllowlistPos
    && strpos($serviceExtendSrc, 'http_response_code(404)') !== false
);
$t11DisableFirstChangePos = strpos($serviceDisableSrc, '$ManagePanel->Change_status($invoiceUsername, $panelName)');
$t11DisableUpdatePos = strpos($serviceDisableSrc, 'UPDATE invoice SET Status = :status WHERE id_invoice = :id_invoice');
$t11DisablePreReadPos = strpos($serviceDisableSrc, '$ManagePanel->DataUser($panelName, $invoiceUsername)');
check(
    'Task11 disable: disabled bool scalar-presence + FILTER_VALIDATE_BOOLEAN parse (422 on garbage), DataUser pre-read guards on_hold/Unsuccessful before panel-first Change_status, removeby* 404',
    strpos($serviceDisableSrc, "is_scalar(\$data['disabled'] ?? null)") !== false
    && strpos($serviceDisableSrc, "filter_var(mini_scalar_str(\$data, 'disabled'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)") !== false
    && strpos($serviceDisableSrc, 'if ($disabled === null)') !== false
    && strpos($serviceDisableSrc, "strpos(\$normalizedStatus, 'removeby') === 0") !== false
    && $t11DisablePreReadPos !== false && $t11DisableFirstChangePos !== false && $t11DisablePreReadPos < $t11DisableFirstChangePos
    && strpos($serviceDisableSrc, "\$panelStatus === 'on_hold'") !== false
    && strpos($serviceDisableSrc, "\$panelStatus === 'Unsuccessful'") !== false
);
check(
    'Task11 disable PANEL-FIRST keyed by disabled bool: two distinct Change_status branches (disable/enable), Unsuccessful 502 before local write, status derived from re-read DataUser (active/disablebyadmin), bust+cache clear, frozen {status} obj',
    $serviceDisableSrc !== ''
    && strpos($serviceDisableSrc, 'if ($disabled) {') !== false
    && substr_count($serviceDisableSrc, '$ManagePanel->Change_status($invoiceUsername, $panelName)') === 2
    && strpos($serviceDisableSrc, "empty(\$changeOut['status']) || \$changeOut['status'] === 'Unsuccessful'") !== false
    && substr_count($serviceDisableSrc, "empty(\$changeOut['status'])") === 2
    && $t11DisableFirstChangePos !== false && $t11DisableUpdatePos !== false && $t11DisableFirstChangePos < $t11DisableUpdatePos
    && strpos($serviceDisableSrc, "\$invoiceStatus = (\$panelStatus === 'active') ? 'active' : 'disablebyadmin';") !== false
    && strpos($serviceDisableSrc, 'bustPanelDataCache($panelName, $invoiceUsername)') !== false
    && strpos($serviceDisableSrc, "clearSelectCache('invoice')") !== false
    && strpos($serviceDisableSrc, "'obj' => ['status' => \$invoiceStatus]") !== false
    && strpos(substr($serviceDisableSrc, $t11DisableFirstChangePos, $t11DisableUpdatePos - $t11DisableFirstChangePos), 'http_response_code(502)') !== false
);
check(
    'FinalFix disable Throwable wrap: pre-read DataUser and both Change_status+post-read panel calls are try/catch Throwable -> 502 panel_failed before any local write',
    substr_count($serviceDisableSrc, 'catch (Throwable $e)') === 3
    && substr_count($serviceDisableSrc, "'panel_failed'") >= 3
    && strpos($serviceDisableSrc, '$preRead = $ManagePanel->DataUser($panelName, $invoiceUsername);') !== false
    && strpos($serviceDisableSrc, 'catch (Throwable $e)') < $t11DisableUpdatePos
    && strpos(substr($serviceDisableSrc, strpos($serviceDisableSrc, 'catch (Throwable $e)'), 260), 'http_response_code(502)') !== false
);

// --- Task 12: admin service remove family ---
// Soft remove clones bot removeservice- (admin.php:4655) but per R5 keeps the
// safer Task-3 M4 gate + refundable-set conditional UPDATE (documented
// deviation from the bot unconditional write). Remove+refund clones
// removeserviceandback- (admin.php:4664-4750): DataUser prechecks first,
// normalize_non_negative_amount(price_product) null -> 422 pre-transaction,
// atomic claim inside the transaction, RemoveUser Unsuccessful-only rollback,
// addBalance + log_balance_change 'refund'. The claim adds the main-bot
// bottype predicate the bot claim lacks (spec §B.4/R5 deviation; bot claim at
// admin.php:4696 has no bottype). Hard delete is panel-first per spec §B.4,
// never the bot confirmremovefulls- orphaning DELETE (admin.php:10893).
$serviceRemoveSrc = between($miniapp, 'function mini_admin_service_remove', 'function mini_admin_service_remove_refund');
$serviceRemoveRefundSrc = between($miniapp, 'function mini_admin_service_remove_refund', 'function mini_admin_service_hard_delete');
$serviceHardDeleteSrc = between($miniapp, 'function mini_admin_service_hard_delete', 'function mini_admin_remove_request_summary');
$task12PostHandlers = [
    'mini_admin_service_remove' => [$serviceRemoveSrc, 'admin_service_remove'],
    'mini_admin_service_remove_refund' => [$serviceRemoveRefundSrc, 'admin_service_remove_refund'],
    'mini_admin_service_hard_delete' => [$serviceHardDeleteSrc, 'admin_service_hard_delete'],
];
foreach ($task12PostHandlers as $t12HandlerName => [$t12HandlerSrc, $t12Action]) {
    $t12MethodPos = strpos($t12HandlerSrc, "if (\$method !== 'POST')");
    $t12CtxPos = strpos($t12HandlerSrc, '$ctx = mini_admin_context();');
    $t12ForbiddenPos = strpos($t12HandlerSrc, 'http_response_code(403)');
    $t12BlockedPos = strpos($t12HandlerSrc, "\$ctx['user']['User_Status']");
    $t12LimitPos = strpos($t12HandlerSrc, 'http_response_code(402)');
    check(
        "Task12 {$t12HandlerName} method-first POST check with obj precedes mini_admin_context",
        $t12HandlerSrc !== ''
        && $t12MethodPos !== false && $t12CtxPos !== false && $t12MethodPos < $t12CtxPos
        && strpos($t12HandlerSrc, "'Method invalid; must be POST', 'obj' => []") !== false
    );
    check(
        "Task12 {$t12HandlerName} 403 not_admin block precedes fresh-blocked 402",
        strpos($t12HandlerSrc, 'if (!$ctx)') !== false
        && strpos($t12HandlerSrc, "'not_admin'") !== false
        && strpos($t12HandlerSrc, "'obj' => []") !== false
        && $t12CtxPos !== false && $t12ForbiddenPos !== false && $t12LimitPos !== false && $t12BlockedPos !== false
        && $t12CtxPos < $t12ForbiddenPos && $t12ForbiddenPos < $t12LimitPos && $t12BlockedPos < $t12LimitPos
        && strpos($t12HandlerSrc, "'user blocked'") !== false
    );
    check(
        "Task12 {$t12HandlerName} M7 empty idempotency key 422 (idempotency-required), claim replays stored response",
        strpos($t12HandlerSrc, '$idemKey = mini_idempotency_key($data);') !== false
        && strpos($t12HandlerSrc, "if (\$idemKey === '')") !== false
        && strpos($t12HandlerSrc, "'idempotency_key_required'") !== false
        && strpos($t12HandlerSrc, "mini_idempotency_claim(\$pdo, \$actorId, '{$t12Action}', \$idemKey)") !== false
        && strpos($t12HandlerSrc, "if (\$idem['state'] === 'replay')") !== false
        && strpos($t12HandlerSrc, 'echo $idem[\'response\'];') !== false
    );
    check(
        "Task12 {$t12HandlerName} idempotency store only on success path (stores_before_echo, single store), supplemental logApiRequest audit (R10)",
        substr_count($t12HandlerSrc, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($t12HandlerSrc)
        && strpos($t12HandlerSrc, "mini_idempotency_store(\$pdo, \$actorId, '{$t12Action}', \$idemKey, \$responseJson)") !== false
        && strpos($t12HandlerSrc, "logApiRequest(\$headers,") !== false
        && strpos($t12HandlerSrc, "'{$t12Action}')") !== false
    );
    check(
        "Task12 {$t12HandlerName} dispatch {$t12Action} registered and absent from MINIAPP_PUBLIC_ACTIONS",
        strpos($miniapp, "'{$t12Action}' => {$t12HandlerName}(\$data, \$method)") !== false
        && $publicActionsSrc !== '' && strpos($publicActionsSrc, 'admin_') === false && strpos($publicActionsSrc, $t12Action) === false
    );
    check(
        "Task12 {$t12HandlerName} id_invoice is trim(mini_scalar_str) token with '' -> 422 invalid and PARAM_STR pin (never int cast)",
        strpos($t12HandlerSrc, "\$idInvoice = trim(mini_scalar_str(\$data, 'id_invoice'));") !== false
        && strpos($t12HandlerSrc, "if (\$idInvoice === '')") !== false
        && strpos(substr($t12HandlerSrc, strpos($t12HandlerSrc, "if (\$idInvoice === '')"), 220), 'http_response_code(422)') !== false
        && strpos($t12HandlerSrc, "mini_scalar_int(\$data, 'id_invoice'") === false
        && strpos($t12HandlerSrc, 'PDO::PARAM_STR') !== false
        && strpos($t12HandlerSrc, 'FROM invoice WHERE id_invoice = :id_invoice LIMIT 1') !== false
        && strpos($t12HandlerSrc, 'http_response_code(404)') !== false
        && strpos($t12HandlerSrc, "'not_found'") !== false
    );
}
$t12M4Success = "\$removedPanel = is_array(\$res) && !empty(\$res['status']) && \$res['status'] !== 'Unsuccessful' && \$res['status'] !== false;";
$t12M4NotFound = "stripos((string) (\$res['msg'] ?? ''), 'not found') !== false";
$t12M4Status404 = "stripos((string) (\$res['msg'] ?? ''), '404') !== false";
$t12RefundableSet = "['active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold', 'disablebyadmin']";
check(
    'FinalFix soft remove claim-first: M4 predicate (success/not-found/404) still gates panel RemoveUser, but the conditional refundable-set UPDATE + rowCount!==1 -> 409 now run FIRST inside a transaction, no addBalance/log_balance_change, frozen {status:removebyadmin}',
    $serviceRemoveSrc !== ''
    && strpos($serviceRemoveSrc, '$ManagePanel->RemoveUser($panelName, $invoiceUsername)') !== false
    && strpos($serviceRemoveSrc, $t12M4Success) !== false
    && strpos($serviceRemoveSrc, $t12M4NotFound) !== false
    && strpos($serviceRemoveSrc, $t12M4Status404) !== false
    && strpos($serviceRemoveSrc, "UPDATE invoice SET Status = 'removebyadmin' WHERE id_invoice = ? AND Status IN ('active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold', 'disablebyadmin')") !== false
    && strpos($serviceRemoveSrc, '$claim->rowCount() !== 1') !== false
    && strpos($serviceRemoveSrc, 'addBalance(') === false
    && strpos($serviceRemoveSrc, 'log_balance_change(') === false
    && strpos($serviceRemoveSrc, "'obj' => ['status' => 'removebyadmin']") !== false
);
$t12SoftRemovePos = strpos($serviceRemoveSrc, '$ManagePanel->RemoveUser($panelName, $invoiceUsername)');
$t12SoftUpdatePos = strpos($serviceRemoveSrc, "UPDATE invoice SET Status = 'removebyadmin'");
$t12SoftRowCountPos = strpos($serviceRemoveSrc, '$claim->rowCount() !== 1');
$t12SoftBeginPos = strpos($serviceRemoveSrc, '$pdo->beginTransaction();');
$t12SoftCommitPos = strpos($serviceRemoveSrc, '$pdo->commit();');
check(
    'FinalFix soft remove tx order: beginTransaction < conditional UPDATE < rowCount gate < RemoveUser < commit, panel non-proceed/Throwable rolls back with 502 panel_failed {panel_removed:false} and no panel side effect on claim-loss 409',
    $t12SoftBeginPos !== false && $t12SoftRemovePos !== false && $t12SoftUpdatePos !== false && $t12SoftRowCountPos !== false && $t12SoftCommitPos !== false
    && $t12SoftBeginPos < $t12SoftUpdatePos && $t12SoftUpdatePos < $t12SoftRowCountPos && $t12SoftRowCountPos < $t12SoftRemovePos && $t12SoftRemovePos < $t12SoftCommitPos
    && strpos(substr($serviceRemoveSrc, $t12SoftRowCountPos, 400), 'http_response_code(409)') !== false
    && strpos(substr($serviceRemoveSrc, $t12SoftRowCountPos, 400), "'already_removed'") !== false
    && strpos(substr($serviceRemoveSrc, $t12SoftRowCountPos, 400), '$pdo->rollBack();') !== false
    && strpos($serviceRemoveSrc, "'obj' => ['panel_removed' => false]") !== false
    && strpos($serviceRemoveSrc, '$pdo->rollBack();') !== false
);
$t12RefundBeginPos = strpos($serviceRemoveRefundSrc, '$pdo->beginTransaction();');
$t12RefundClaimPos = strpos($serviceRemoveRefundSrc, "UPDATE invoice SET Status = 'removebyadmin'");
$t12RefundRemovePos = strpos($serviceRemoveRefundSrc, '$removeResult = $ManagePanel->RemoveUser($panelName, $invoiceUsername)');
$t12RefundAddBalancePos = strpos($serviceRemoveRefundSrc, 'addBalance($payerId, $refundAmount);');
$t12RefundDataUserPos = strpos($serviceRemoveRefundSrc, '$dataUserOut = $ManagePanel->DataUser($panelName, $invoiceUsername)');
$t12RefundAmountPos = strpos($serviceRemoveRefundSrc, "normalize_non_negative_amount(\$invoiceRow['price_product'] ?? null)");
check(
    'Task12 remove+refund RF4 order: beginTransaction < claim UPDATE < RemoveUser < addBalance; bottype-scoped claim (R5 deviation from bot claim)',
    $serviceRemoveRefundSrc !== ''
    && $t12RefundBeginPos !== false && $t12RefundClaimPos !== false && $t12RefundRemovePos !== false && $t12RefundAddBalancePos !== false
    && $t12RefundBeginPos < $t12RefundClaimPos && $t12RefundClaimPos < $t12RefundRemovePos && $t12RefundRemovePos < $t12RefundAddBalancePos
    && strpos(substr($serviceRemoveRefundSrc, $t12RefundClaimPos, 500), "AND (bottype IS NULL OR bottype = '')") !== false
    && strpos($serviceRemoveRefundSrc, "Status IN ('active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold', 'disablebyadmin')") !== false
);
check(
    'Task12 remove+refund prechecks pre-transaction: normalized refundable set, DataUser User-not-found -> 404 and Unsuccessful -> 502 before beginTransaction, normalize_non_negative_amount null -> 422 pre-transaction',
    strpos($serviceRemoveRefundSrc, "\$refundableInvoiceStatuses = {$t12RefundableSet};") !== false
    && strpos($serviceRemoveRefundSrc, "\$invoiceStatus = strtolower(trim((string) (\$invoiceRow['Status'] ?? '')));") !== false
    && strpos($serviceRemoveRefundSrc, '!in_array($invoiceStatus, $refundableInvoiceStatuses, true)') !== false
    && $t12RefundDataUserPos !== false && $t12RefundBeginPos !== false && $t12RefundDataUserPos < $t12RefundBeginPos
    && strpos($serviceRemoveRefundSrc, "\$dataUserOut['msg'] ?? ''") !== false
    && strpos($serviceRemoveRefundSrc, "'User not found'") !== false
    && strpos(substr($serviceRemoveRefundSrc, $t12RefundDataUserPos, 700), 'http_response_code(404)') !== false
    && strpos($serviceRemoveRefundSrc, '($dataUserOut[\'status\'] ?? \'\') == "Unsuccessful"') !== false
    && strpos(substr($serviceRemoveRefundSrc, $t12RefundDataUserPos, 1200), 'http_response_code(502)') !== false
    && $t12RefundAmountPos !== false && $t12RefundAmountPos < $t12RefundBeginPos
    && strpos($serviceRemoveRefundSrc, 'if ($refundAmount === null)') !== false
    && strpos(substr($serviceRemoveRefundSrc, $t12RefundAmountPos, 300), 'http_response_code(422)') !== false
);
$t12RefundClaimRowCountPos = strpos($serviceRemoveRefundSrc, '$claim->rowCount() !== 1');
$t12RefundRemoveUnsuccessfulPos = strpos($serviceRemoveRefundSrc, '($removeResult[\'status\'] ?? \'\') == "Unsuccessful"');
$t12RefundCatchPos = strpos($serviceRemoveRefundSrc, 'catch (Throwable $refundError)');
check(
    'Task12 remove+refund claim rowCount!==1 -> rollback + 409; RemoveUser Unsuccessful -> rollBack before 502 return; throwable catch -> rollBack + 502; commit on success',
    $t12RefundClaimRowCountPos !== false
    && strpos(substr($serviceRemoveRefundSrc, $t12RefundClaimRowCountPos, 500), '$pdo->rollBack();') !== false
    && strpos(substr($serviceRemoveRefundSrc, $t12RefundClaimRowCountPos, 500), 'http_response_code(409)') !== false
    && $t12RefundRemoveUnsuccessfulPos !== false
    && strpos(substr($serviceRemoveRefundSrc, $t12RefundRemoveUnsuccessfulPos, 500), '$pdo->rollBack();') !== false
    && strpos(substr($serviceRemoveRefundSrc, $t12RefundRemoveUnsuccessfulPos, 500), 'http_response_code(502)') !== false
    && $t12RefundCatchPos !== false
    && strpos(substr($serviceRemoveRefundSrc, $t12RefundCatchPos, 700), '$pdo->rollBack();') !== false
    && strpos(substr($serviceRemoveRefundSrc, $t12RefundCatchPos, 700), 'http_response_code(502)') !== false
    && strpos($serviceRemoveRefundSrc, '$pdo->commit();') !== false
);
check(
    'Task12 remove+refund credit path: locked payer FOR UPDATE + overflow guard, addBalance then log_balance_change refund with actor+id_invoice ref, frozen {status,refunded}',
    strpos($serviceRemoveRefundSrc, 'SELECT Balance FROM user WHERE id = ? FOR UPDATE') !== false
    && strpos($serviceRemoveRefundSrc, 'if ($balanceBefore + $refundAmount > 2147483647)') !== false
    && strpos($serviceRemoveRefundSrc, "log_balance_change((string) \$payerId, \$refundAmount, \$balanceBefore, \$balanceBefore + \$refundAmount, 'refund', 'Service removed and refunded by administrator', \$actorId, \$idInvoice)") !== false
    && strpos($serviceRemoveRefundSrc, "'obj' => ['status' => 'removebyadmin', 'refunded' => \$refundAmount]") !== false
    && strpos($serviceRemoveRefundSrc, "'refunded' => \$refundAmount") !== false
    && strpos($serviceRemoveRefundSrc, "'actor_id' => \$actorId") !== false
);
$t12HardRemovePos = strpos($serviceHardDeleteSrc, '$ManagePanel->RemoveUser($panelName, $invoiceUsername)');
$t12HardDeletePos = strpos($serviceHardDeleteSrc, 'DELETE FROM invoice WHERE id_invoice = ?');
check(
    'Task12 hard delete panel-first (never bot orphaning variant): unconditional RemoveUser + M4 before DELETE FROM invoice WHERE id_invoice = ?, 502 row kept between, rowCount!==1 -> 409, bust cache, frozen {deleted:true}',
    $serviceHardDeleteSrc !== ''
    && $t12HardRemovePos !== false && $t12HardDeletePos !== false && $t12HardRemovePos < $t12HardDeletePos
    && strpos($serviceHardDeleteSrc, $t12M4Success) !== false
    && strpos($serviceHardDeleteSrc, $t12M4NotFound) !== false
    && strpos($serviceHardDeleteSrc, $t12M4Status404) !== false
    && strpos(substr($serviceHardDeleteSrc, $t12HardRemovePos, $t12HardDeletePos - $t12HardRemovePos), 'http_response_code(502)') !== false
    && strpos(substr($serviceHardDeleteSrc, $t12HardRemovePos, $t12HardDeletePos - $t12HardRemovePos), "'panel_failed'") !== false
    && strpos($serviceHardDeleteSrc, '$stmt->rowCount() !== 1') !== false
    && strpos($serviceHardDeleteSrc, 'bustPanelDataCache($panelName, $invoiceUsername)') !== false
    && strpos($serviceHardDeleteSrc, "'obj' => ['deleted' => true]") !== false
    && strpos($serviceHardDeleteSrc, 'addBalance(') === false
    && strpos($serviceHardDeleteSrc, "UPDATE invoice SET Status = 'removebyadmin'") === false
);

// --- Task 13: admin remove-requests list + decide (R3 bot semantics) ---
// R3 supersedes the brief's Task 12 claim-reuse wording: cancel_service is
// keyed by username (resolved server-side from the addressed invoice),
// approve credits the bot pro-rata remainder or the admin-entered manual
// amount (never the Task 12 full price_product), and reject only closes the
// request. Bot sources: rejectremoceserviceadmin- + descriptionsrequsts
// step, remoceserviceadmin- pro-rata with extras sum, and
// remoceserviceadminmanual- + getpricebackremove manual-amount step
// (admin.php:6346-6494 in the current tree).
$removeRequestSummarySrc = between($miniapp, 'function mini_admin_remove_request_summary', 'function mini_admin_remove_requests');
$removeRequestsSrc = between($miniapp, 'function mini_admin_remove_requests', 'function mini_admin_remove_request_decide');
$removeRequestDecideSrc = between($miniapp, 'function mini_admin_remove_request_decide', 'function mini_admin_receipts_list');
$removeRequestRejectSrc = between($removeRequestDecideSrc, "if (\$decision === 'reject')", '// approve path begins');
$t13GetMethodPos = strpos($removeRequestsSrc, "if (\$method !== 'GET')");
$t13GetCtxPos = strpos($removeRequestsSrc, '$ctx = mini_admin_context();');
$t13GetForbiddenPos = strpos($removeRequestsSrc, 'http_response_code(403)');
$t13GetBlockedPos = strpos($removeRequestsSrc, "\$ctx['user']['User_Status']");
$t13GetLimitPos = strpos($removeRequestsSrc, 'http_response_code(402)');
check(
    'Task13 mini_admin_remove_requests GET-first gate (method -> 403 not_admin -> 402 fresh-blocked, obj envelopes), dispatch registered, not public',
    $removeRequestsSrc !== ''
    && $t13GetMethodPos !== false && $t13GetCtxPos !== false && $t13GetMethodPos < $t13GetCtxPos
    && strpos($removeRequestsSrc, "'Method invalid; must be GET', 'obj' => []") !== false
    && strpos($removeRequestsSrc, 'if (!$ctx)') !== false
    && strpos($removeRequestsSrc, "'not_admin'") !== false
    && $t13GetCtxPos < $t13GetForbiddenPos && $t13GetForbiddenPos < $t13GetLimitPos && $t13GetBlockedPos !== false && $t13GetBlockedPos < $t13GetLimitPos
    && strpos($removeRequestsSrc, "'user blocked'") !== false
    && strpos($miniapp, "'admin_remove_requests' => mini_admin_remove_requests(\$data, \$method)") !== false
    && $publicActionsSrc !== '' && strpos($publicActionsSrc, 'admin_') === false && strpos($publicActionsSrc, 'admin_remove_requests') === false
);
check(
    'Task13 remove-requests list: waiting-only count+select, latest invoice by username correlated subquery, frozen paging envelope via DTO builder',
    strpos($removeRequestsSrc, "SELECT COUNT(*) FROM cancel_service WHERE status = 'waiting'") !== false
    && strpos($removeRequestsSrc, '(SELECT i.id_invoice FROM invoice i WHERE i.username = c.username ORDER BY i.time_sell DESC, i.id_invoice DESC LIMIT 1) AS id_invoice') !== false
    && strpos($removeRequestsSrc, "FROM cancel_service c WHERE c.status = 'waiting' ORDER BY c.id DESC") !== false
    && strpos($removeRequestsSrc, 'SELECT *') === false
    && strpos($removeRequestsSrc, 'mini_history_pagination($data, 10, 50)') !== false
    && strpos($removeRequestsSrc, 'mini_admin_remove_request_summary($row)') !== false
    && strpos($removeRequestsSrc, "'items' => \$items") !== false
    && strpos($removeRequestsSrc, "'total' => \$total") !== false
    && strpos($removeRequestsSrc, "'page' => \$page") !== false
    && strpos($removeRequestsSrc, "'pages' => \$pages") !== false
);
// cancel_service schema (db/tables/cancel_service.php) has no time column:
// the DTO exposes time as null instead of inventing a request timestamp.
check(
    'Task13 remove-request DTO allow-list (id_invoice, username, id_user, description, status, time null), no secret/banned keys',
    $removeRequestSummarySrc !== ''
    && strpos($removeRequestSummarySrc, "'id_invoice' => (string) (\$row['id_invoice'] ?? '')") !== false
    && strpos($removeRequestSummarySrc, "'username' => (string) (\$row['username'] ?? '')") !== false
    && strpos($removeRequestSummarySrc, "'id_user' => (string) (\$row['id_user'] ?? '')") !== false
    && strpos($removeRequestSummarySrc, "'description' => (string) (\$row['description'] ?? '')") !== false
    && strpos($removeRequestSummarySrc, "'status' => (string) (\$row['status'] ?? '')") !== false
    && strpos($removeRequestSummarySrc, "'time' => null") !== false
    && strpos($removeRequestSummarySrc, "'token'") === false
    && strpos($removeRequestSummarySrc, "'token_expires_at'") === false
    && strpos($removeRequestSummarySrc, "'password_panel'") === false
    && strpos($removeRequestSummarySrc, "'url_panel'") === false
    && strpos($removeRequestSummarySrc, "'bot_token'") === false
    && strpos($removeRequestSummarySrc, "'webhook_secret'") === false
    && strpos($removeRequestSummarySrc, "'bottype'") === false
    && strpos($removeRequestSummarySrc, "'Balance'") === false
);
$t13MethodPos = strpos($removeRequestDecideSrc, "if (\$method !== 'POST')");
$t13CtxPos = strpos($removeRequestDecideSrc, '$ctx = mini_admin_context();');
$t13ForbiddenPos = strpos($removeRequestDecideSrc, 'http_response_code(403)');
$t13BlockedPos = strpos($removeRequestDecideSrc, "\$ctx['user']['User_Status']");
$t13LimitPos = strpos($removeRequestDecideSrc, 'http_response_code(402)');
check(
    'Task13 mini_admin_remove_request_decide POST-first gate (method -> 403 not_admin -> 402 fresh-blocked, obj envelopes)',
    $removeRequestDecideSrc !== ''
    && $t13MethodPos !== false && $t13CtxPos !== false && $t13MethodPos < $t13CtxPos
    && strpos($removeRequestDecideSrc, "'Method invalid; must be POST', 'obj' => []") !== false
    && strpos($removeRequestDecideSrc, 'if (!$ctx)') !== false
    && strpos($removeRequestDecideSrc, "'not_admin'") !== false
    && $t13CtxPos < $t13ForbiddenPos && $t13ForbiddenPos < $t13LimitPos && $t13BlockedPos !== false && $t13BlockedPos < $t13LimitPos
    && strpos($removeRequestDecideSrc, "'user blocked'") !== false
);
check(
    'Task13 decide M7 empty idempotency key 422 (idempotency-required, R10), claim replays stored response, dispatch registered, not public',
    strpos($removeRequestDecideSrc, '$idemKey = mini_idempotency_key($data);') !== false
    && strpos($removeRequestDecideSrc, "if (\$idemKey === '')") !== false
    && strpos($removeRequestDecideSrc, "'idempotency_key_required'") !== false
    && strpos($removeRequestDecideSrc, "mini_idempotency_claim(\$pdo, \$actorId, 'admin_remove_request_decide', \$idemKey)") !== false
    && strpos($removeRequestDecideSrc, "if (\$idem['state'] === 'replay')") !== false
    && strpos($removeRequestDecideSrc, 'echo $idem[\'response\'];') !== false
    && strpos($miniapp, "'admin_remove_request_decide' => mini_admin_remove_request_decide(\$data, \$method)") !== false
    && $publicActionsSrc !== '' && strpos($publicActionsSrc, 'admin_') === false && strpos($publicActionsSrc, 'admin_remove_request_decide') === false
);
check(
    'Task13 decide idempotency store only on success paths (reject+approve stores before their echoes), supplemental logApiRequest audit with actor/target/amount on both branches (R10)',
    substr_count($removeRequestDecideSrc, 'mini_idempotency_store($pdo,') === 2 && stores_before_echo($removeRequestDecideSrc)
    && substr_count($removeRequestDecideSrc, "mini_idempotency_store(\$pdo, \$actorId, 'admin_remove_request_decide', \$idemKey, \$responseJson)") === 2
    && strpos($removeRequestDecideSrc, "logApiRequest(\$headers, ['id_invoice' => \$idInvoice, 'username' => \$invoiceUsername, 'refunded' => \$refundAmount, 'target_user_id' => \$payerId, 'actor_id' => \$actorId], 'admin_remove_request_decide')") !== false
    && strpos($removeRequestDecideSrc, "logApiRequest(\$headers, ['id_invoice' => \$idInvoice, 'username' => \$invoiceUsername, 'decision' => 'reject', 'target_user_id' => (string) (\$cancelRow['id_user'] ?? ''), 'actor_id' => \$actorId], 'admin_remove_request_decide')") !== false
);
$t13IdInvoicePos = strpos($removeRequestDecideSrc, "if (\$idInvoice === '')");
check(
    'Task13 decide addressing R3: id_invoice trim(mini_scalar_str) token with empty -> 422 and PARAM_STR pin (never int cast), invoice 404, username resolved server-side, cancel_service by username with waiting guard 409 already_reviewed',
    strpos($removeRequestDecideSrc, "\$idInvoice = trim(mini_scalar_str(\$data, 'id_invoice'));") !== false
    && $t13IdInvoicePos !== false
    && strpos(substr($removeRequestDecideSrc, $t13IdInvoicePos, 220), 'http_response_code(422)') !== false
    && strpos($removeRequestDecideSrc, "mini_scalar_int(\$data, 'id_invoice'") === false
    && strpos($removeRequestDecideSrc, 'PDO::PARAM_STR') !== false
    && strpos($removeRequestDecideSrc, 'FROM invoice WHERE id_invoice = :id_invoice LIMIT 1') !== false
    && strpos($removeRequestDecideSrc, 'http_response_code(404)') !== false
    && strpos($removeRequestDecideSrc, "'not_found'") !== false
    && strpos($removeRequestDecideSrc, "\$invoiceUsername = (string) (\$invoiceRow['username'] ?? '');") !== false
    && strpos($removeRequestDecideSrc, 'FROM cancel_service WHERE username = :username ORDER BY id DESC LIMIT 1') !== false
    && strpos($removeRequestDecideSrc, "bindValue(':username', \$invoiceUsername, PDO::PARAM_STR)") !== false
    && strpos($removeRequestDecideSrc, "(\$cancelRow['status'] ?? '') !== 'waiting'") !== false
    && strpos($removeRequestDecideSrc, 'http_response_code(409)') !== false
    && strpos($removeRequestDecideSrc, "'already_reviewed'") !== false
);
$t13DecisionPos = strpos($removeRequestDecideSrc, "if (!in_array(\$decision, ['approve', 'reject'], true))");
check(
    'Task13 decide validation: decision allow-list approve/reject else 422; refund bool scalar-presence + FILTER_VALIDATE_BOOLEAN (garbage 422); manual amount present only when scalar non-empty',
    strpos($removeRequestDecideSrc, "\$decision = trim(mini_scalar_str(\$data, 'decision'));") !== false
    && $t13DecisionPos !== false
    && strpos(substr($removeRequestDecideSrc, $t13DecisionPos, 300), 'http_response_code(422)') !== false
    && strpos($removeRequestDecideSrc, "is_scalar(\$data['refund'] ?? null)") !== false
    && strpos($removeRequestDecideSrc, "filter_var(mini_scalar_str(\$data, 'refund'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)") !== false
    && strpos($removeRequestDecideSrc, 'if ($refund === null)') !== false
    && strpos($removeRequestDecideSrc, "\$manualAmountPresent = \$decision === 'approve' && array_key_exists('amount', \$data) && is_scalar(\$data['amount'] ?? null) && trim(mini_scalar_str(\$data, 'amount')) !== '';") !== false
);
$t13ManualConflictPos = strpos($removeRequestDecideSrc, 'if ($refund !== true)');
$t13ManualAmountPos = strpos($removeRequestDecideSrc, "\$manualAmount = normalize_non_negative_amount(mini_scalar_str(\$data, 'amount'));");
$t13BeginPos = strpos($removeRequestDecideSrc, '$pdo->beginTransaction();');
check(
    'Task13 decide payload mapping: amount without refund===true -> 422 conflict; manual amount normalized (null -> 422) validated before beginTransaction/RemoveUser (bot manual credits after entry, miniapp validates first)',
    $t13ManualConflictPos !== false
    && strpos(substr($removeRequestDecideSrc, $t13ManualConflictPos, 300), 'http_response_code(422)') !== false
    && $t13ManualAmountPos !== false
    && strpos($removeRequestDecideSrc, 'if ($manualAmount === null)') !== false
    && $t13BeginPos !== false && $t13ManualAmountPos < $t13BeginPos
    && strpos($removeRequestDecideSrc, '$refundAmount = $manualAmount;') !== false
);
check(
    'Task13 bot source pins: reject status+description by username, pro-rata extras/on_hold/time/volume/both formulae, manual step ctype_digit, accept writes, direct Balance credit',
    strpos($adminBotSrc, 'update("cancel_service", "status", "reject", "username", $user[\'Processing_value\'])') !== false
    && strpos($adminBotSrc, 'update("cancel_service", "description", $text, "username", $user[\'Processing_value\'])') !== false
    && strpos($adminBotSrc, "SELECT  SUM(price) FROM service_other WHERE username = :username AND type != 'change_location' AND type != 'extend_user' AND COALESCE(status, '') NOT IN ('unpaid', 'failed') LIMIT 1") !== false
    && strpos($adminBotSrc, '$pricelast = $invoice[\'price_product\'];') !== false
    && strpos($adminBotSrc, "\$pricetime = (\$nameloc['price_product'] / \$serviceTime) + intval(\$sumproduct['SUM(price)']);") !== false
    && strpos($adminBotSrc, "\$pricelast = round(\$volumeleft * (\$nameloc['price_product'] + intval(\$sumproduct['SUM(price)'])), 2);") !== false
    && strpos($adminBotSrc, "\$pricelast = round(\$timeleft * \$volumeleft * (\$nameloc['price_product'] + intval(\$sumproduct['SUM(price)'])), 2);") !== false
    && strpos($adminBotSrc, '$user[\'step\'] == "getpricebackremove"') !== false
    && strpos($adminBotSrc, 'update("cancel_service", "status", "accept", "username", $requestcheck[\'username\'])') !== false
    && strpos($adminBotSrc, 'update("user", "Balance", $Balance_id_cancel_fee, "id", $nameloc[\'id_user\'])') !== false
);
$t13DataUserPos = strpos($removeRequestDecideSrc, '$dataUserOut = $ManagePanel->DataUser($panelName, $invoiceUsername);');
check(
    'Task13 pro-rata prechecks: DataUser try -> 502, User not found -> 404, Unsuccessful -> 502, unlimited (data_limit+expire null) -> 422, extras SUM query ported verbatim from bot',
    $t13DataUserPos !== false
    && strpos($removeRequestDecideSrc, 'catch (Throwable $e)') !== false
    && strpos(substr($removeRequestDecideSrc, $t13DataUserPos, 500), 'http_response_code(404)') !== false
    && strpos($removeRequestDecideSrc, "'User not found'") !== false
    && strpos(substr($removeRequestDecideSrc, $t13DataUserPos, 900), 'http_response_code(502)') !== false
    && strpos($removeRequestDecideSrc, '($dataUserOut[\'status\'] ?? \'\') == "Unsuccessful"') !== false
    && strpos($removeRequestDecideSrc, "(\$dataUserOut['data_limit'] ?? null) == null && (\$dataUserOut['expire'] ?? null) == null") !== false
    && strpos($removeRequestDecideSrc, "SELECT SUM(price) FROM service_other WHERE username = :username AND type != 'change_location' AND type != 'extend_user' AND COALESCE(status, '') NOT IN ('unpaid', 'failed') LIMIT 1") !== false
);
check(
    'Task13 pro-rata formulae ported: on_hold full price, time-only ((expire-now)/86400)*(price/Service_time+extras), volume-only and both round(...) with intval(extras) placement, negative remainder clamped via max(0,intval(...))',
    strpos($removeRequestDecideSrc, '($dataUserOut[\'status\'] ?? \'\') == "on_hold"') !== false
    && strpos($removeRequestDecideSrc, '$pricelast = $invoicePrice;') !== false
    && strpos($removeRequestDecideSrc, "(\$dataUserOut['data_limit'] ?? null) == null") !== false
    && strpos($removeRequestDecideSrc, '$pricetime = ($invoicePrice / $serviceTime) + intval($extrasSum);') !== false
    && strpos($removeRequestDecideSrc, '$pricelast = (($dataUserOut[\'expire\'] - time()) / 86400) * $pricetime;') !== false
    && strpos($removeRequestDecideSrc, '$pricelast = round($volumeleft * ($invoicePrice + intval($extrasSum)), 2);') !== false
    && strpos($removeRequestDecideSrc, '$timeleft = (round(($dataUserOut[\'expire\'] - time()) / 86400, 0)) / $serviceTime;') !== false
    && strpos($removeRequestDecideSrc, '$pricelast = round($timeleft * $volumeleft * ($invoicePrice + intval($extrasSum)), 2);') !== false
    && strpos($removeRequestDecideSrc, '$refundAmount = max(0, intval($pricelast));') !== false
);
$t13BeginTxPos = strpos($removeRequestDecideSrc, '$pdo->beginTransaction();');
$t13ClaimPos = strpos($removeRequestDecideSrc, "UPDATE cancel_service SET status = 'accept' WHERE username = ? AND status = 'waiting'");
$t13RemoveUserPos = strpos($removeRequestDecideSrc, '$removeResult = $ManagePanel->RemoveUser($panelName, $invoiceUsername);');
$t13InvoiceUpdatePos = strpos($removeRequestDecideSrc, "UPDATE invoice SET Status = 'removebyadmin' WHERE id_invoice = ?");
$t13AddBalancePos = strpos($removeRequestDecideSrc, 'addBalance($payerId, $refundAmount);');
$t13ClaimRowCountPos = strpos($removeRequestDecideSrc, '$claim->rowCount() !== 1', $t13ClaimPos === false ? 0 : $t13ClaimPos);
$t13RemoveUnsuccessfulPos = strpos($removeRequestDecideSrc, '($removeResult[\'status\'] ?? \'\') == "Unsuccessful"');
$t13CatchPos = strpos($removeRequestDecideSrc, 'catch (Throwable $decideError)');
check(
    'Task13 approve atomic order: beginTransaction < waiting->accept claim by username < locked credit addBalance (bot pro-rata credits before panel removal; overflow/missing-payer abort before any panel side effect) < RemoveUser < invoice removebyadmin pinned by id_invoice; claim rowCount!==1 rollback+409, RemoveUser Unsuccessful rollback+502 (credit undone), throwable catch rollback+502, commit',
    $t13BeginTxPos !== false && $t13ClaimPos !== false && $t13RemoveUserPos !== false && $t13InvoiceUpdatePos !== false && $t13AddBalancePos !== false
    && $t13BeginTxPos < $t13ClaimPos && $t13ClaimPos < $t13AddBalancePos && $t13AddBalancePos < $t13RemoveUserPos && $t13RemoveUserPos < $t13InvoiceUpdatePos
    && $t13ClaimRowCountPos !== false
    && strpos(substr($removeRequestDecideSrc, $t13ClaimRowCountPos, 500), '$pdo->rollBack();') !== false
    && strpos(substr($removeRequestDecideSrc, $t13ClaimRowCountPos, 500), 'http_response_code(409)') !== false
    && $t13RemoveUnsuccessfulPos !== false
    && strpos(substr($removeRequestDecideSrc, $t13RemoveUnsuccessfulPos, 500), '$pdo->rollBack();') !== false
    && strpos(substr($removeRequestDecideSrc, $t13RemoveUnsuccessfulPos, 500), 'http_response_code(502)') !== false
    && $t13CatchPos !== false
    && strpos(substr($removeRequestDecideSrc, $t13CatchPos, 700), '$pdo->rollBack();') !== false
    && strpos(substr($removeRequestDecideSrc, $t13CatchPos, 700), 'http_response_code(502)') !== false
    && strpos($removeRequestDecideSrc, '$pdo->commit();') !== false
);
$t13RefundGuardPos = strpos($removeRequestDecideSrc, 'if ($refundAmount > 0) {');
$t13CommitPos = strpos($removeRequestDecideSrc, '$pdo->commit();');
$t13BustPos = strpos($removeRequestDecideSrc, 'bustPanelDataCache($panelName, $invoiceUsername)');
check(
    'Task13 approve credit path (bot direct Balance amount via addBalance+log per money rules): locked payer FOR UPDATE + overflow guard, log_balance_change refund with actor+id_invoice ref only when >0, bust cache after commit, frozen {status:accept, refunded, amount}',
    $t13RefundGuardPos !== false
    && strpos(substr($removeRequestDecideSrc, $t13RefundGuardPos, 900), 'SELECT Balance FROM user WHERE id = ? FOR UPDATE') !== false
    && strpos(substr($removeRequestDecideSrc, $t13RefundGuardPos, 900), 'if ($balanceBefore + $refundAmount > 2147483647)') !== false
    && strpos($removeRequestDecideSrc, "log_balance_change((string) \$payerId, \$refundAmount, \$balanceBefore, \$balanceBefore + \$refundAmount, 'refund', 'Remove request approved and refunded by administrator', \$actorId, \$idInvoice)") !== false
    && $t13CommitPos !== false && $t13BustPos !== false && $t13CommitPos < $t13BustPos
    && strpos($removeRequestDecideSrc, "'obj' => ['status' => 'accept', 'refunded' => \$refundAmount, 'amount' => \$refundAmount]") !== false
);
check(
    'Task13 reject branch slice: conditional waiting->reject status+description write by username (optional reason, <=4096), rowCount!==1 -> 409, frozen {status:reject, refunded:0, amount:0}, and no RemoveUser/DELETE/addBalance/DataUser/log_balance_change in the slice (service untouched)',
    $removeRequestRejectSrc !== ''
    && strpos($removeRequestRejectSrc, "UPDATE cancel_service SET status = 'reject', description = ? WHERE username = ? AND status = 'waiting'") !== false
    && strpos($removeRequestRejectSrc, "'reject'") !== false
    && strpos($removeRequestRejectSrc, '$claim->rowCount() !== 1') !== false
    && strpos(substr($removeRequestRejectSrc, strpos($removeRequestRejectSrc, '$claim->rowCount() !== 1'), 300), 'http_response_code(409)') !== false
    && strpos($removeRequestRejectSrc, "'obj' => ['status' => 'reject', 'refunded' => 0, 'amount' => 0]") !== false
    && strpos($removeRequestRejectSrc, "array_key_exists('reason', \$data)") !== false
    && strpos($removeRequestRejectSrc, '> 4096') !== false
    && strpos($removeRequestRejectSrc, 'RemoveUser') === false
    && strpos($removeRequestRejectSrc, 'DELETE') === false
    && strpos($removeRequestRejectSrc, 'addBalance') === false
    && strpos($removeRequestRejectSrc, 'DataUser') === false
    && strpos($removeRequestRejectSrc, 'log_balance_change') === false
);
check(
    'Task13 no Task 12 full-price claim reuse (R3 genuinely different semantics): no normalize(price_product) full-price refund and no refundable-set invoice claim in decide slice',
    $removeRequestDecideSrc !== ''
    && strpos($removeRequestDecideSrc, "normalize_non_negative_amount(\$invoiceRow['price_product']") === false
    && strpos($removeRequestDecideSrc, "UPDATE invoice SET Status = 'removebyadmin' WHERE id_invoice = ? AND Status IN") === false
    && strpos($removeRequestDecideSrc, "'Service removed and refunded by administrator'") === false
);

// --- Task 14: admin receipts list/confirm/reject/override (root clone) ---
// Amendment 7: override is the DEPOSIT variant only, frozen
// {receipt_id, amount>0} -> manual balance credit to the payer via
// admin_manual_balance_add with override_deposit semantics (reason /
// manual_override BalanceLog / actor); the deliver-duplicate variant
// (dup_override_ DirectPayment) is Phase 2 deferred and not implemented.
$receiptSummarySrc = between($miniapp, 'function mini_admin_receipt_summary', 'function mini_admin_balance_log_item');
$receiptsListSrc = between($miniapp, 'function mini_admin_receipts_list', 'function mini_admin_receipt_confirm');
$receiptConfirmSrc = between($miniapp, 'function mini_admin_receipt_confirm', 'function mini_admin_receipt_reject');
$receiptRejectSrc = between($miniapp, 'function mini_admin_receipt_reject', 'function mini_admin_receipt_override');
$receiptOverrideSrc = between($miniapp, 'function mini_admin_receipt_override', 'function mini_admin_receipt_refund_held');
$receiptRefundHeldSrc = between($miniapp, 'function mini_admin_receipt_refund_held', 'function mini_agent_overview');
$t14MethodPos = strpos($receiptsListSrc, "if (\$method !== 'GET')");
$t14CtxPos = strpos($receiptsListSrc, '$ctx = mini_admin_context();');
$t14ForbiddenPos = strpos($receiptsListSrc, 'http_response_code(403)');
$t14BlockedPos = strpos($receiptsListSrc, "\$ctx['user']['User_Status']");
$t14LimitPos = strpos($receiptsListSrc, 'http_response_code(402)');
check(
    'Task14 mini_admin_receipts_list GET-first gate (method -> 403 not_admin -> 402 fresh-blocked, obj envelopes), dispatch registered, not public',
    $receiptsListSrc !== ''
    && $t14MethodPos !== false && $t14MethodPos < $t14CtxPos
    && strpos($receiptsListSrc, "'Method invalid; must be GET', 'obj' => []") !== false
    && strpos($receiptsListSrc, 'if (!$ctx)') !== false
    && strpos($receiptsListSrc, "'not_admin'") !== false
    && $t14CtxPos < $t14ForbiddenPos && $t14ForbiddenPos < $t14LimitPos && $t14BlockedPos !== false && $t14BlockedPos < $t14LimitPos
    && strpos($receiptsListSrc, "'user blocked'") !== false
    && strpos($miniapp, "'admin_receipts_list' => mini_admin_receipts_list(\$data, \$method)") !== false
    && $publicActionsSrc !== '' && strpos($publicActionsSrc, 'admin_') === false && strpos($publicActionsSrc, 'admin_receipts_list') === false
);
check(
    'Task14 receipts list: waiting cart-to-cart main-bot predicate (bot pending list), optional receipt_id scalar-string filter PARAM_STR, paging via DTO builder, explicit columns (no SELECT *)',
    strpos($receiptsListSrc, "Payment_Method = 'cart to cart' AND payment_Status = 'waiting' AND (bottype IS NULL OR bottype = '')") !== false
    && strpos($receiptsListSrc, "\$receiptIdFilter = trim(mini_scalar_str(\$data, 'receipt_id'));") !== false
    && strpos($receiptsListSrc, "mini_scalar_int(\$data, 'receipt_id'") === false
    && strpos($receiptsListSrc, "AND id_order = :receipt_id") !== false
    && strpos($receiptsListSrc, "bindValue(':receipt_id', \$receiptIdFilter, PDO::PARAM_STR)") !== false
    && strpos($receiptsListSrc, 'mini_history_pagination($data, 10, 50)') !== false
    && strpos($receiptsListSrc, 'mini_admin_receipt_summary($row)') !== false
    && strpos($receiptsListSrc, 'SELECT *') === false
    && strpos($receiptsListSrc, "'items' => \$items") !== false
    && strpos($receiptsListSrc, "'total' => \$total") !== false
    && strpos($receiptsListSrc, "'pages' => \$pages") !== false
);
check(
    'FinalFix receipts list held filter: optional scalar status param reuses GET status, default (absent) keeps waiting cart-to-cart predicate unchanged, held lists paid held_limit main-bot rows, unknown status -> 422, receipt_id filter composes',
    strpos($receiptsListSrc, "\$statusFilter = trim(mini_scalar_str(\$data, 'status'));") !== false
    && strpos($receiptsListSrc, "\$statusFilter === 'held'") !== false
    && strpos($receiptsListSrc, "payment_Status = 'paid' AND reconciled = 'held_limit' AND (bottype IS NULL OR bottype = '')") !== false
    && strpos($receiptsListSrc, "!in_array(\$statusFilter, ['', 'held'], true)") !== false
);
check(
    'Task14 AdminReceiptSummary DTO allow-list (id_order, id_user, price, status, method, time, id_invoice), no banned keys',
    $receiptSummarySrc !== ''
    && strpos($receiptSummarySrc, "'id_order' => (string) (\$row['id_order'] ?? '')") !== false
    && strpos($receiptSummarySrc, "'id_user' => (string) (\$row['id_user'] ?? '')") !== false
    && strpos($receiptSummarySrc, "'price' => (int) (\$row['price'] ?? 0)") !== false
    && strpos($receiptSummarySrc, "'status' => (string) (\$row['payment_Status'] ?? '')") !== false
    && strpos($receiptSummarySrc, "'method' => (string) (\$row['Payment_Method'] ?? '')") !== false
    && strpos($receiptSummarySrc, "'time' => (string) (\$row['time'] ?? '')") !== false
    && strpos($receiptSummarySrc, "'id_invoice' =>") !== false
    && strpos($receiptSummarySrc, "'token'") === false
    && strpos($receiptSummarySrc, "'token_expires_at'") === false
    && strpos($receiptSummarySrc, "'password_panel'") === false
    && strpos($receiptSummarySrc, "'url_panel'") === false
    && strpos($receiptSummarySrc, "'bot_token'") === false
    && strpos($receiptSummarySrc, "'webhook_secret'") === false
    && strpos($receiptSummarySrc, "'bottype'") === false
);
foreach ([
    ['mini_admin_receipt_confirm', 'admin_receipt_confirm', $receiptConfirmSrc],
    ['mini_admin_receipt_reject', 'admin_receipt_reject', $receiptRejectSrc],
    ['mini_admin_receipt_override', 'admin_receipt_override', $receiptOverrideSrc],
    ['mini_admin_receipt_refund_held', 'admin_receipt_refund_held', $receiptRefundHeldSrc],
] as [$t14Handler, $t14Action, $t14Src]) {
    $t14M = strpos($t14Src, "if (\$method !== 'POST')");
    $t14C = strpos($t14Src, '$ctx = mini_admin_context();');
    $t14F = strpos($t14Src, 'http_response_code(403)');
    $t14B = strpos($t14Src, "(\$ctx['user']['User_Status'] ?? '') == 'block'");
    $t14L = strpos($t14Src, 'http_response_code(402)');
    check(
        "Task14 {$t14Handler} POST-first gate (method -> 403 not_admin -> 402 fresh-blocked, obj envelopes)",
        $t14Src !== ''
        && $t14M !== false && $t14C !== false && $t14M < $t14C
        && strpos($t14Src, "'Method invalid; must be POST', 'obj' => []") !== false
        && strpos($t14Src, 'if (!$ctx)') !== false
        && strpos($t14Src, "'not_admin'") !== false
        && $t14F !== false && $t14L !== false && $t14C < $t14F && $t14F < $t14L && $t14B !== false && $t14B < $t14L
        && strpos($t14Src, "'user blocked'") !== false
    );
    check(
        "Task14 {$t14Handler} M7 empty idempotency key 422 (idempotency-required, R10), claim replays stored response, dispatch registered, not public",
        strpos($t14Src, '$idemKey = mini_idempotency_key($data);') !== false
        && strpos($t14Src, "if (\$idemKey === '')") !== false
        && strpos($t14Src, "'idempotency_key_required'") !== false
        && strpos($t14Src, "mini_idempotency_claim(\$pdo, \$actorId, '{$t14Action}', \$idemKey)") !== false
        && strpos($t14Src, "if (\$idem['state'] === 'replay')") !== false
        && strpos($t14Src, 'echo $idem[\'response\'];') !== false
        && strpos($miniapp, "'{$t14Action}' => {$t14Handler}(\$data, \$method)") !== false
        && $publicActionsSrc !== '' && strpos($publicActionsSrc, 'admin_') === false && strpos($publicActionsSrc, $t14Action) === false
    );
    check(
        "Task14 {$t14Handler} idempotency store only on success envelope (single store before echo; 502-hold/409/422 paths store nothing), supplemental logApiRequest audit with actor/target/amount (R10)",
        substr_count($t14Src, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($t14Src)
        && strpos($t14Src, "mini_idempotency_store(\$pdo, \$actorId, '{$t14Action}', \$idemKey, \$responseJson)") !== false
        && strpos($t14Src, "logApiRequest(\$headers,") !== false
        && strpos($t14Src, "'{$t14Action}')") !== false
        && strpos($t14Src, "'actor_id' => \$actorId") !== false
        && strpos($t14Src, "'receipt_id' => \$receiptId") !== false
    );
    $t14AddrPos = strpos($t14Src, "if (\$receiptId === '')");
    check(
        "Task14 {$t14Handler} addressing: receipt_id trim(mini_scalar_str) 32-hex token, '' -> 422 invalid, never mini_scalar_int cast, fresh load cache=>false by id_order, absent -> 404 not_found",
        strpos($t14Src, "\$receiptId = trim(mini_scalar_str(\$data, 'receipt_id'));") !== false
        && $t14AddrPos !== false
        && strpos(substr($t14Src, $t14AddrPos, 260), 'http_response_code(422)') !== false
        && strpos($t14Src, "mini_scalar_int(\$data, 'receipt_id'") === false
        && strpos($t14Src, 'select("Payment_report", "*", "id_order", $receiptId, "select", [\'cache\' => false])') !== false
        && strpos($t14Src, 'http_response_code(404)') !== false
        && strpos($t14Src, "'not_found'") !== false
    );
    $t14MainBotPos = strpos($t14Src, 'if (!admin_payment_is_main_bot($payment))');
    $t14LockPos = strpos($t14Src, "receipt_lock_acquire('mirza_receipt_gate', 5)");
    check(
        "Task14 {$t14Handler} main-bot predicate admin_payment_is_main_bot present and fails -> 422 invalid before the receipt lock",
        $t14MainBotPos !== false
        && strpos(substr($t14Src, $t14MainBotPos, 320), 'http_response_code(422)') !== false
        && strpos(substr($t14Src, $t14MainBotPos, 320), "'invalid'") !== false
        && ($t14LockPos === false || $t14MainBotPos < $t14LockPos)
    );
}
$t14LockPos = strpos($receiptConfirmSrc, "receipt_lock_acquire('mirza_receipt_gate', 5)");
$t14GatePos = strpos($receiptConfirmSrc, "receipt_paid_gate(\$receiptId, false, '')");
$t14ClaimPos = strpos($receiptConfirmSrc, 'claimPaymentPaid($receiptId)');
$t14DirectPos = strpos($receiptConfirmSrc, 'DirectPayment($receiptId)');
check(
    'Task14 confirm root-clone order: lock mirza_receipt_gate(5) < receipt_paid_gate(false) < claimPaymentPaid < DirectPayment',
    $t14LockPos !== false && $t14GatePos !== false && $t14ClaimPos !== false && $t14DirectPos !== false
    && $t14LockPos < $t14GatePos && $t14GatePos < $t14ClaimPos && $t14ClaimPos < $t14DirectPos
);
check(
    'Task14 confirm pending-order + terminal guards (bot Confirm_pay_): paymentOrder reviewReceiptsFirst open-linked-payment block and paid/reject/rejected/expire-or-refunded abort before the lock',
    strpos($receiptConfirmSrc, 'paymentOrder($receiptId)') !== false
    && strpos($receiptConfirmSrc, "p.payment_Status NOT IN ('paid', 'Unpaid', 'expire', 'reject')") !== false
    && strpos($receiptConfirmSrc, "['paid', 'reject', 'rejected', 'expire']") !== false
    && strpos($receiptConfirmSrc, "trim((string) (\$payment['refunded_at'] ?? '')) !== ''") !== false
    && strpos($receiptConfirmSrc, "paymentOrder(\$receiptId)") < strpos($receiptConfirmSrc, "receipt_lock_acquire('mirza_receipt_gate', 5)")
);
$t14GateBlockSrc = between($receiptConfirmSrc, "receipt_paid_gate(\$receiptId, false, '')", 'claimPaymentPaid($receiptId)');
check(
    'Task14 confirm duplicate-gate-blocked (allowed===false) -> 422 duplicate with return before any claim/DirectPayment calls',
    $t14GateBlockSrc !== ''
    && strpos($t14GateBlockSrc, "if (!(\$receiptGate['allowed'] ?? false))") !== false
    && strpos($t14GateBlockSrc, 'http_response_code(422)') !== false
    && strpos($t14GateBlockSrc, "'duplicate'") !== false
    && strpos($t14GateBlockSrc, 'return;') !== false
    && strpos($t14GateBlockSrc, 'claimPaymentPaid(') === false
    && strpos($t14GateBlockSrc, 'DirectPayment(') === false
);
$t14ClaimFalsePos = strpos($receiptConfirmSrc, 'if (!claimPaymentPaid($receiptId))');
check(
    'Task14 confirm claim false -> 409 (already claimed/held; retry with same key re-enters, no second credit); lock released in finally only when held (bot proceed-anyway, no invented lock 409)',
    $t14ClaimFalsePos !== false
    && strpos(substr($receiptConfirmSrc, $t14ClaimFalsePos, 340), 'http_response_code(409)') !== false
    && strpos($receiptConfirmSrc, '} finally {') !== false
    && strpos($receiptConfirmSrc, "if (\$receiptGateLockHeld) {") !== false
    && strpos($receiptConfirmSrc, "receipt_lock_release('mirza_receipt_gate')") !== false
    && strpos($receiptConfirmSrc, 'http_response_code(409)') !== false
);
$t14DirectCatchPos = strpos($receiptConfirmSrc, 'catch (Throwable $directPaymentError)');
check(
    'Task14 confirm DirectPayment try/catch: exception -> hold_payment_for_review (unless refunded) + 502, stores nothing',
    $t14DirectCatchPos !== false && $t14DirectCatchPos > $t14DirectPos
    && strpos(substr($receiptConfirmSrc, $t14DirectCatchPos, 700), 'mirzaPaymentWasRefunded($receiptId)') !== false
    && strpos(substr($receiptConfirmSrc, $t14DirectCatchPos, 700), 'hold_payment_for_review($receiptId,') !== false
    && strpos(substr($receiptConfirmSrc, $t14DirectCatchPos, 700), 'http_response_code(502)') !== false
);
$t14DeliveredPos = strpos($receiptConfirmSrc, '$deliveredOk =');
$t14CashbackPos = strpos($receiptConfirmSrc, 'if ($deliveredOk && $pricecashback != "0"');
$t14CashbackAddPos = strpos($receiptConfirmSrc, 'addBalance($payerId, $cashbackResult);');
check(
    'Task14 confirm deliveredOk (result.ok && fresh reconciled!==held_limit), hold-for-review on undelivered + 502 no-store, cashback addBalance only inside deliveredOk branch (PaySetting chashbackcart, not refunded)',
    $t14DeliveredPos !== false
    && strpos($receiptConfirmSrc, "select(\"Payment_report\", \"reconciled\", \"id_order\", \$receiptId, \"select\", ['cache' => false])") !== false
    && strpos($receiptConfirmSrc, "\$reconciledState !== 'held_limit'") !== false
    && strpos($receiptConfirmSrc, 'hold_payment_for_review($receiptId,') !== false
    && $t14CashbackPos !== false && $t14CashbackAddPos !== false && $t14DeliveredPos < $t14CashbackPos && $t14CashbackPos < $t14CashbackAddPos
    && strpos($receiptConfirmSrc, "select(\"PaySetting\", \"ValuePay\", \"NamePay\", \"chashbackcart\"") !== false
    && strpos($receiptConfirmSrc, '!mirzaPaymentWasRefunded($receiptId)') !== false
);
check(
    'Task14 confirm post-success (delivered only): redundant payment_Status=paid write pinned id_order, user Processing_value_one/tow/four=none, frozen {delivered:true}',
    strpos($receiptConfirmSrc, "UPDATE Payment_report SET payment_Status = 'paid' WHERE id_order = ?") !== false
    && strpos($receiptConfirmSrc, "Processing_value_one = 'none'") !== false
    && strpos($receiptConfirmSrc, "Processing_value_tow = 'none'") !== false
    && strpos($receiptConfirmSrc, "Processing_value_four = 'none'") !== false
    && strpos($receiptConfirmSrc, "'obj' => ['delivered' => true]") !== false
    && strpos($receiptConfirmSrc, 'DirectPayment($receiptId,') === false
);
check(
    'Task14 reject: bot dec_not_confirmed write in same request, conditional UPDATE pinned id_order + waiting status, rowCount!==1 -> 409, frozen {status:reject}, no DirectPayment/admin_manual_balance_add in slice',
    strpos($receiptRejectSrc, "UPDATE Payment_report SET payment_Status = 'reject', dec_not_confirmed = ? WHERE id_order = :receipt_id AND payment_Status = 'waiting' AND (bottype IS NULL OR bottype = '')") !== false
    && strpos($receiptRejectSrc, '$claim->rowCount() !== 1') !== false
    && strpos(substr($receiptRejectSrc, strpos($receiptRejectSrc, '$claim->rowCount() !== 1'), 340), 'http_response_code(409)') !== false
    && strpos($receiptRejectSrc, "'obj' => ['status' => 'reject']") !== false
    && strpos($receiptRejectSrc, 'DirectPayment(') === false
    && strpos($receiptRejectSrc, 'admin_manual_balance_add(') === false
    && strpos($receiptRejectSrc, 'claimPaymentPaid(') === false
);
check(
    'Task14 reject reason handling (bot reject-dec): optional reason scalar trimmed, absent reason writes empty dec, bot source pins status/dec writes',
    strpos($receiptRejectSrc, "\$reason = trim(mini_scalar_str(\$data, 'reason'));") !== false
    && strpos($adminBotSrc, 'update("Payment_report", "payment_Status", "reject", "id_order", $id_order)') !== false
    && strpos($adminBotSrc, 'update("Payment_report", "dec_not_confirmed", $text, "id_order", $user[\'Processing_value_one\'])') !== false
);
$t14OvGatePos = strpos($receiptOverrideSrc, "receipt_paid_gate(\$receiptId, true, '')");
$t14OvCreditPos = strpos($receiptOverrideSrc, 'admin_manual_payment_credit($receiptId, $receiptAmount, $reason, $actorId, true)');
check(
    'FinalFix override single-row (reverses amendment 7): receipt_paid_gate(true) < admin_manual_payment_credit(receiptId, receiptAmount, reason, actor, true) existing-row claim path; slice no longer calls admin_manual_balance_add (no second paid Payment_report row), no DirectPayment/credit_topup deliver variant',
    $t14OvGatePos !== false && $t14OvCreditPos !== false && $t14OvGatePos < $t14OvCreditPos
    && strpos($receiptOverrideSrc, 'admin_manual_balance_add(') === false
    && strpos($receiptOverrideSrc, 'DirectPayment(') === false
    && strpos($receiptOverrideSrc, 'credit_topup(') === false
    && strpos($receiptOverrideSrc, "normalize_non_negative_amount(\$payment['price'] ?? null)") !== false
    && strpos($adminBotSrc, 'credit_topup($id_order, true)') !== false
);
$t14OvAmountPos = strpos($receiptOverrideSrc, 'if ($amount <= 0)');
$t14OvReasonPos = strpos($receiptOverrideSrc, "if (\$reason === '')");
check(
    'Task14 override validation: amount>0 (422) and reason required (422, <=255 clamp) before lock/credit; bot override_deposit_reason required+255 pin',
    $t14OvAmountPos !== false && strpos(substr($receiptOverrideSrc, $t14OvAmountPos, 300), 'http_response_code(422)') !== false
    && $t14OvReasonPos !== false && strpos(substr($receiptOverrideSrc, $t14OvReasonPos, 300), 'http_response_code(422)') !== false
    && strpos($receiptOverrideSrc, 'mb_substr($reason, 0, 255)') !== false
    && strpos($adminBotSrc, "'override_deposit_reason'") !== false
);
check(
    'Task14 override deposit guards (bot override_deposit recoverable+topup, inlined): manual-method, fingerprint, flagged/receipt_type, refunded/terminal/reconciled, purpose!==topup -> 422 before lock',
    strpos($receiptOverrideSrc, "'add balance by admin'") !== false
    && strpos($receiptOverrideSrc, 'receipt_row_has_fingerprint($payment)') !== false
    && strpos($receiptOverrideSrc, 'receipt_row_is_flagged($payment)') !== false
    && strpos($receiptOverrideSrc, "['delivered', 'manual', 'refunded', 'orphan']") !== false
    && strpos($receiptOverrideSrc, "\$purpose !== 'topup'") !== false
    && strpos($receiptOverrideSrc, "in_array(\$status, ['reject', 'rejected', 'expire'], true)") !== false
);
check(
    'FinalFix override duplicate handling via helper: outer receipt_paid_gate(true) blocked -> 422 duplicate before credit; helper (allowDuplicateOverride=true) owns gate/claim/receipt_record_override internally, handler maps helper duplicate -> 422 duplicate and already -> 409 already_reviewed',
    strpos($receiptOverrideSrc, "if (!(\$receiptGate['allowed'] ?? false))") !== false
    && strpos($receiptOverrideSrc, "'duplicate'") !== false
    && strpos($receiptOverrideSrc, "\$overrideCode = (string) (\$overrideResult['code'] ?? 'error')") !== false
    && strpos($receiptOverrideSrc, "=== 'duplicate'") !== false
    && strpos($receiptOverrideSrc, "=== 'already'") !== false
    && strpos($receiptOverrideSrc, 'receipt_record_override($receiptId') === false
);
check(
    'FinalFix override deposit log semantics (bot rewrite): BalanceLog latest by ref_id=receipt -> source=manual_override, actor_id, reason (bot UPDATE without ref repoint, helper ref already receipt), 0-amount manual_override fallback, frozen {delivered:true}',
    strpos($receiptOverrideSrc, "SELECT id FROM BalanceLog WHERE ref_id = ? ORDER BY id DESC LIMIT 1") !== false
    && strpos($receiptOverrideSrc, "UPDATE BalanceLog SET source = 'manual_override', actor_id = ?, reason = ? WHERE id = ?") !== false
    && strpos($receiptOverrideSrc, "'manual_override'") !== false
    && strpos($receiptOverrideSrc, "'obj' => ['delivered' => true]") !== false
    && strpos($adminBotSrc, "UPDATE BalanceLog SET source = 'manual_override', actor_id = ?, reason = ? WHERE id = ?") !== false
);
$t14OvFailPos = strpos($receiptOverrideSrc, "if (!(\$overrideResult['ok'] ?? false))");
check(
    'Task14 override credit failure: tx rollback (claim undone) + hold_payment_for_review unless refunded + 502, stores nothing; lock released in finally when held',
    $t14OvFailPos !== false
    && strpos(substr($receiptOverrideSrc, $t14OvFailPos, 900), '$pdo->rollBack();') !== false
    && strpos(substr($receiptOverrideSrc, $t14OvFailPos, 1800), 'hold_payment_for_review($receiptId,') !== false
    && strpos(substr($receiptOverrideSrc, $t14OvFailPos, 1800), 'http_response_code(502)') !== false
    && strpos($receiptOverrideSrc, '} finally {') !== false
    && strpos($receiptOverrideSrc, "receipt_lock_release('mirza_receipt_gate')") !== false
);
check(
    'FinalFix refund_held bot clone (admin.php refund_held_order_): load 404, main-bot 422, inlined admin_payment_refundable guards (order purpose, held_limit, paid, not refunded/terminal, linked invoice not active / service not paid) -> 409 refund_unavailable, amount = normalize_amount_input(price) with null -> 422 before tx',
    $receiptRefundHeldSrc !== ''
    && strpos($receiptRefundHeldSrc, "paymentOrder(\$receiptId)") !== false
    && strpos($receiptRefundHeldSrc, "\$purpose !== 'order'") !== false
    && strpos($receiptRefundHeldSrc, "\$reconciled !== 'held_limit'") !== false
    && strpos($receiptRefundHeldSrc, "\$status !== 'paid'") !== false
    && strpos($receiptRefundHeldSrc, "=== 'active'") !== false
    && strpos($receiptRefundHeldSrc, "=== 'paid'") !== false
    && strpos($receiptRefundHeldSrc, "'refund_unavailable'") !== false
    && strpos($receiptRefundHeldSrc, "normalize_amount_input(\$payment['price'] ?? null)") !== false
    && strpos($receiptRefundHeldSrc, 'receipt_lock_acquire(') === false
    && strpos($adminBotSrc, "'refund_held_order_'") !== false
);
$t14RefundClaimPos = strpos($receiptRefundHeldSrc, "UPDATE Payment_report SET reconciled = 'refunded', refunded_at = ?");
$t14RefundCreditPos = strpos($receiptRefundHeldSrc, 'addBalance($payerId, $amount);');
check(
    'FinalFix refund_held claim+credit: atomic held_limit->refunded claim (main-bot bottype, refunded_at empty, payment_Status paid) rowCount===1 gate before FOR UPDATE payer lock, overflow rollback 422, addBalance price + log_balance_change refund/Held order payment refunded by administrator/actor/ref=receipt, commit, frozen {receipt_id, refunded:amount}',
    $t14RefundClaimPos !== false && $t14RefundCreditPos !== false && $t14RefundClaimPos < $t14RefundCreditPos
    && strpos($receiptRefundHeldSrc, "AND (bottype IS NULL OR bottype = '')") !== false
    && strpos($receiptRefundHeldSrc, "AND reconciled = 'held_limit'") !== false
    && strpos($receiptRefundHeldSrc, "AND (refunded_at IS NULL OR refunded_at = '')") !== false
    && strpos($receiptRefundHeldSrc, "AND payment_Status = 'paid'") !== false
    && strpos($receiptRefundHeldSrc, '$claim->rowCount() !== 1') !== false
    && strpos($receiptRefundHeldSrc, 'SELECT Balance FROM user WHERE id = ? FOR UPDATE') !== false
    && strpos($receiptRefundHeldSrc, '$before + $amount > 2147483647') !== false
    && strpos($receiptRefundHeldSrc, "log_balance_change(\$payerId, \$amount, \$before, \$before + \$amount, 'refund', 'Held order payment refunded by administrator', \$actorId, \$receiptId)") !== false
    && strpos($receiptRefundHeldSrc, "'obj' => ['receipt_id' => \$receiptId, 'refunded' => \$amount]") !== false
    && strpos($receiptRefundHeldSrc, "new DateTimeZone('Asia/Tehran')") !== false
);
$t14MovedMainBotSrc = between($functions, 'function admin_payment_is_main_bot', 'function admin_manual_payment_credit');
$t14MovedCreditSrc = between($functions, 'function admin_manual_payment_credit', 'function admin_order_price');
check(
    'Task14/R2 single-copy extraction: admin_payment_is_main_bot + admin_manual_payment_credit defined once in function.php, definitions absent from admin.php, bot call sites intact',
    substr_count($functions, 'function admin_payment_is_main_bot(') === 1
    && substr_count($functions, 'function admin_manual_payment_credit(') === 1
    && strpos($adminBotSrc, 'function admin_payment_is_main_bot(') === false
    && strpos($adminBotSrc, 'function admin_manual_payment_credit(') === false
    && strpos($adminBotSrc, 'admin_manual_payment_credit($paymentId, $amount, $logReason, (string) $from_id, $allowDup)') !== false
    && strpos($adminBotSrc, 'admin_payment_is_main_bot($Payment_report)') !== false
    && $t14MovedMainBotSrc !== '' && strpos($t14MovedMainBotSrc, "trim((string) (\$payment['bottype'] ?? '')) === ''") !== false
);
check(
    'Task14/R2 moved admin_manual_payment_credit keeps gate->claim->record->lock/overflow/addBalance/log manual semantics verbatim',
    $t14MovedCreditSrc !== ''
    && strpos($t14MovedCreditSrc, 'receipt_paid_gate($paymentId, $allowDuplicateOverride, \'\')') !== false
    && strpos($t14MovedCreditSrc, "SET payment_Status='paid', reconciled='manual'") !== false
    && strpos($t14MovedCreditSrc, "AND (bottype IS NULL OR bottype = '')") !== false
    && strpos($t14MovedCreditSrc, "receipt_record_override(\$paymentId, \$actorId, '', true)") !== false
    && strpos($t14MovedCreditSrc, "log_balance_change(\$userId, \$amount, \$before, \$after, 'manual', \$reason, \$actorId, \$paymentId)") !== false
    && strpos($t14MovedCreditSrc, '$before + $amount > 2147483647') !== false
);
check(
    'Task14 bot source pins (root clone): Confirm_pay_ lock/gate/claim/DirectPayment/deliveredOk/cashback/post-success writes present in admin.php',
    strpos($adminBotSrc, "preg_match('/Confirm_pay_(\\w+)/'") !== false
    && strpos($adminBotSrc, "receipt_lock_acquire('mirza_receipt_gate', 5)") !== false
    && strpos($adminBotSrc, "receipt_paid_gate(\$order_id, false, '')") !== false
    && strpos($adminBotSrc, 'claimPaymentPaid($order_id)') !== false
    && strpos($adminBotSrc, 'DirectPayment($order_id)') !== false
    && strpos($adminBotSrc, "\$deliveredOk = (\$directPaymentResult['ok'] ?? false) && \$reconciledState !== 'held_limit';") !== false
);

// --- Task 15: frontend admin DTO types + read hooks (source-shape mirrors) ---
$types15 = src($root . '/app-src/src/lib/types.ts');
$queries15 = src($root . '/app-src/src/lib/queries.ts');
$t15UserInfoSrc = between($types15, 'export interface UserInfo', 'export interface Country');
check('Task15 UserInfo adds is_admin?: boolean and admin_rule?: string | null beside is_agent',
    strpos($t15UserInfoSrc, 'is_agent?: boolean') !== false
    && strpos($t15UserInfoSrc, 'is_admin?: boolean') !== false
    && strpos($t15UserInfoSrc, 'admin_rule?: string | null') !== false
);
foreach (['AdminStatsOverview', 'AdminUserSummary', 'AdminUserDetail', 'AdminUserPaymentsPage', 'AdminBalanceLogPage', 'AdminBalanceLogItem', 'AdminServiceSummary', 'AdminServiceDetail', 'AdminReceiptSummary', 'AdminRemoveRequestSummary', 'AdminRemoveRequestDecideResult'] as $t15Dto) {
    check("Task15 types.ts defines {$t15Dto}", strpos($types15, "interface {$t15Dto}") !== false || strpos($types15, "type {$t15Dto} =") !== false || strpos($types15, "type {$t15Dto}=") !== false);
}
check('Task15 types.ts defines AdminPage<T> envelope', strpos($types15, 'interface AdminPage<T>') !== false);
$t15PageSrc = between($types15, 'interface AdminPage<T>', 'interface AdminStatsOverview');
check('Task15 AdminPage fields items/total/page/pages as numbers (pages can be 0 on empty)',
    strpos($t15PageSrc, 'items: T[]') !== false
    && strpos($t15PageSrc, 'total: number') !== false
    && strpos($t15PageSrc, 'page: number') !== false
    && strpos($t15PageSrc, 'pages: number') !== false
);
$t15StatsSrc = between($types15, 'interface AdminStatsOverview', 'interface AdminUserSummary');
check('Task15 AdminStatsOverview frozen int fields mirror mini_admin_stats_overview obj',
    strpos($t15StatsSrc, 'users: number') !== false
    && strpos($t15StatsSrc, 'orders: number') !== false
    && strpos($t15StatsSrc, 'revenue: number') !== false
    && strpos($t15StatsSrc, 'pending_receipts: number') !== false
    && strpos($t15StatsSrc, 'services_active: number') !== false
);
$t15UserSummarySrc = between($types15, 'interface AdminUserSummary', 'interface AdminUserDetail');
check('Task15 AdminUserSummary field-for-field from mini_admin_user_summary (id string, balance/register number)',
    strpos($t15UserSummarySrc, 'id: string') !== false
    && strpos($t15UserSummarySrc, 'username: string') !== false
    && strpos($t15UserSummarySrc, 'balance: number') !== false
    && strpos($t15UserSummarySrc, 'agent: string') !== false
    && strpos($t15UserSummarySrc, 'user_status: string') !== false
    && strpos($t15UserSummarySrc, 'phone: string') !== false
    && strpos($t15UserSummarySrc, 'register: number') !== false
    && strpos($t15UserSummarySrc, 'token') === false
);
$t15UserDetailSrc = between($types15, 'interface AdminUserDetail', 'interface AdminReceiptSummary');
check('Task15 AdminUserDetail extends summary + affiliatescount/limitchangeloc numbers, hide_panel is null NOT boolean',
    strpos($t15UserDetailSrc, 'extends AdminUserSummary') !== false
    && strpos($t15UserDetailSrc, 'affiliatescount: number') !== false
    && strpos($t15UserDetailSrc, 'limitchangeloc: number') !== false
    && strpos($t15UserDetailSrc, 'limit_usertest: number') !== false
    && strpos($t15UserDetailSrc, 'hide_panel: null') !== false
    && strpos($t15UserDetailSrc, 'hide_panel: boolean') === false
    && strpos($t15UserDetailSrc, 'cardpayment: boolean') !== false
);
$t15ReceiptSrc = between($types15, 'interface AdminReceiptSummary', 'interface AdminBalanceLogItem');
check('Task15 AdminReceiptSummary from mini_admin_receipt_summary (id_order/id_invoice strings never number, id_invoice string|null)',
    strpos($t15ReceiptSrc, 'id_order: string') !== false
    && strpos($t15ReceiptSrc, 'id_user: string') !== false
    && strpos($t15ReceiptSrc, 'price: number') !== false
    && strpos($t15ReceiptSrc, 'status: string') !== false
    && strpos($t15ReceiptSrc, 'method: string') !== false
    && strpos($t15ReceiptSrc, 'time: string') !== false
    && strpos($t15ReceiptSrc, 'id_invoice: string | null') !== false
    && strpos($t15ReceiptSrc, 'id_invoice: number') === false
    && strpos($t15ReceiptSrc, 'id_order: number') === false
);
$t15BalanceItemSrc = between($types15, 'interface AdminBalanceLogItem', 'type AdminUserPaymentsPage');
check('Task15 AdminBalanceLogItem from mini_admin_balance_log_item (reason/ref_id string|null)',
    strpos($t15BalanceItemSrc, 'time: string') !== false
    && strpos($t15BalanceItemSrc, 'amount: number') !== false
    && strpos($t15BalanceItemSrc, 'before: number') !== false
    && strpos($t15BalanceItemSrc, 'after: number') !== false
    && strpos($t15BalanceItemSrc, 'source: string') !== false
    && strpos($t15BalanceItemSrc, 'reason: string | null') !== false
    && strpos($t15BalanceItemSrc, 'actor_id: string') !== false
    && strpos($t15BalanceItemSrc, 'ref_id: string | null') !== false
);
check('Task15 AdminUserPaymentsPage/AdminBalanceLogPage aliases over AdminPage',
    strpos($types15, 'type AdminUserPaymentsPage = AdminPage<AdminReceiptSummary>') !== false
    && strpos($types15, 'type AdminBalanceLogPage = AdminPage<AdminBalanceLogItem>') !== false
);
$t15ServiceSummarySrc = between($types15, 'interface AdminServiceSummary', 'interface AdminServiceDetail');
check('Task15 AdminServiceSummary from mini_admin_service_summary (id_invoice/id_user strings, price number, no bottype)',
    strpos($t15ServiceSummarySrc, 'id_invoice: string') !== false
    && strpos($t15ServiceSummarySrc, 'username: string') !== false
    && strpos($t15ServiceSummarySrc, 'id_user: string') !== false
    && strpos($t15ServiceSummarySrc, 'status: string') !== false
    && strpos($t15ServiceSummarySrc, 'location: string') !== false
    && strpos($t15ServiceSummarySrc, 'product: string') !== false
    && strpos($t15ServiceSummarySrc, 'price: number') !== false
    && strpos($t15ServiceSummarySrc, 'time_sell: string') !== false
    && strpos($t15ServiceSummarySrc, 'note: string') !== false
    && strpos($t15ServiceSummarySrc, 'bottype') === false
    && strpos($t15ServiceSummarySrc, 'id_invoice: number') === false
);
$t15ServiceDetailSrc = between($types15, 'interface AdminServiceDetail', 'interface AdminRemoveRequestSummary');
check('Task15 AdminServiceDetail extends summary + volume/service_time strings',
    strpos($t15ServiceDetailSrc, 'extends AdminServiceSummary') !== false
    && strpos($t15ServiceDetailSrc, 'volume: string') !== false
    && strpos($t15ServiceDetailSrc, 'service_time: string') !== false
);
$t15RemoveReqSrc = between($types15, 'interface AdminRemoveRequestSummary', 'interface AdminRemoveRequestDecideResult');
check('Task15 AdminRemoveRequestSummary from mini_admin_remove_request_summary (id_invoice string, time is null)',
    strpos($t15RemoveReqSrc, 'id_invoice: string') !== false
    && strpos($t15RemoveReqSrc, 'username: string') !== false
    && strpos($t15RemoveReqSrc, 'id_user: string') !== false
    && strpos($t15RemoveReqSrc, 'description: string') !== false
    && strpos($t15RemoveReqSrc, 'status: string') !== false
    && strpos($t15RemoveReqSrc, 'time: null') !== false
);
check('Task15 AdminRemoveRequestDecideResult carries status + refunded/amount numbers (decide response, reason is an optional call input not a DTO field)',
    strpos($types15, 'interface AdminRemoveRequestDecideResult') !== false
    && strpos($types15, 'refunded: number') !== false
    && strpos($types15, 'amount: number') !== false
);
$t15AdminTypesSrc = between($types15, '// Administrator console', 'interface AdminStatsOverview');
// Phase 3C mirrors panel credentials as masked {configured, hint} fields, so the
// raw-secret sweep stops before the credential DTOs (end-marker rebinding).
$t15AdminTypesAllSrc = between($types15, '// Administrator console', 'export interface AdminCredentialField {');
check('Task15 admin DTO section carries no secret fields (no token/password_panel/url_panel/bot_token/webhook_secret)',
    strpos($types15, '// Administrator console') !== false && $t15AdminTypesAllSrc !== ''
    && strpos($t15AdminTypesAllSrc, 'password_panel') === false
    && strpos($t15AdminTypesAllSrc, 'url_panel') === false
    && strpos($t15AdminTypesAllSrc, 'bot_token') === false
    && strpos($t15AdminTypesAllSrc, 'webhook_secret') === false
);
foreach (['useAdminStats', 'useAdminUsers', 'useAdminUserDetail', 'useAdminUserPayments', 'useAdminUserBalanceLog', 'useAdminServices', 'useAdminServiceDetail', 'useAdminReceipts', 'useAdminRemoveRequests'] as $t15Hook) {
    check("Task15 queries.ts defines {$t15Hook}", strpos($queries15, "function {$t15Hook}(") !== false);
}
$t15AdminQueriesSrc = substr($queries15, strpos($queries15, '// Administrator console'));
foreach (['admin_stats_overview', 'admin_users_list', 'admin_user_detail', 'admin_user_payments', 'admin_user_balance_log', 'admin_services_list', 'admin_service_detail', 'admin_receipts_list', 'admin_remove_requests'] as $t15ActionName) {
    check("Task15 queries.ts admin hook calls {$t15ActionName} via action()", strpos($t15AdminQueriesSrc, "'{$t15ActionName}'") !== false);
}
check('Task15 admin query keys live under [\'admin\', ...]',
    strpos($queries15, "['admin', 'stats']") !== false
    && strpos($queries15, "['admin', 'users'") !== false
    && strpos($queries15, "['admin', 'user'") !== false
    && strpos($queries15, "['admin', 'services'") !== false
    && strpos($queries15, "['admin', 'service'") !== false
    && strpos($queries15, "['admin', 'receipts'") !== false
    && strpos($queries15, "['admin', 'remove-requests'") !== false
);
check('Task15 admin read hooks are GET via action() with M11 param names and no mutations',
    substr_count($t15AdminQueriesSrc, "{ method: 'GET' }") >= 9
    && strpos($t15AdminQueriesSrc, 'target_user_id:') !== false
    && strpos($t15AdminQueriesSrc, 'id_invoice:') !== false
    && strpos($t15AdminQueriesSrc, "'POST'") === false
    && strpos($t15AdminQueriesSrc, 'useMutation') === false
    && strpos($t15AdminQueriesSrc, 'admin_user_balance_adjust') === false
    && strpos($t15AdminQueriesSrc, 'admin_receipt_confirm') === false
);
check('FinalFix useAdminReceipts carries optional status filter into query key and GET params (held view), default omits status',
    strpos($queries15, "adminReceipts: (page: number, limit: number, status: string = '') => ['admin', 'receipts', status, page, limit]") !== false
    && strpos($queries15, 'export function useAdminReceipts(enabled: boolean, page = 1, limit = 10, status: string = \'\')') !== false
    && strpos($queries15, "queryKeys.adminReceipts(page, limit, status)") !== false
    && strpos($queries15, 'status: status || undefined') !== false
);
check('Task15 useAdminUsers params include q/page/limit/phone/uuid/targetUserId and useAdminServices q/status/page/limit',
    strpos($t15AdminQueriesSrc, 'phone?: string') !== false
    && strpos($t15AdminQueriesSrc, 'uuid?: string') !== false
    && strpos($t15AdminQueriesSrc, 'targetUserId?: string') !== false
    && strpos($t15AdminQueriesSrc, 'status?: string') !== false
    && strpos($t15AdminQueriesSrc, 'target_user_id: targetUserId') !== false
);

// --- Task 16: admin-actions.ts mutations (source-shape mirrors) ---
$adminActions16 = src($root . '/app-src/src/lib/admin-actions.ts');
check('Task16 admin-actions.ts exists', $adminActions16 !== '');
foreach (['adminUserBalanceAdjust', 'adminBalanceManualCredit', 'adminUserBlock', 'adminUserVerify', 'adminUserConfirmPhone', 'adminUserAffiliatesRemove', 'adminUserLocationLimit', 'adminUserHidePanel', 'adminUserSendMessage', 'adminServiceExtend', 'adminServiceDisable', 'adminServiceRemove', 'adminServiceRemoveRefund', 'adminServiceHardDelete', 'adminRemoveRequestDecide', 'adminReceiptConfirm', 'adminReceiptReject', 'adminReceiptOverride', 'adminReceiptRefundHeld'] as $t16Fn) {
    check("Task16 admin-actions.ts defines {$t16Fn}", strpos($adminActions16, "export async function {$t16Fn}(") !== false);
}
foreach (['admin_user_balance_adjust', 'admin_balance_manual_credit', 'admin_user_block', 'admin_user_verify', 'admin_user_confirm_phone', 'admin_user_affiliates_remove', 'admin_user_location_limit', 'admin_user_hide_panel', 'admin_user_send_message', 'admin_service_extend', 'admin_service_disable', 'admin_service_remove', 'admin_service_remove_refund', 'admin_service_hard_delete', 'admin_remove_request_decide', 'admin_receipt_confirm', 'admin_receipt_reject', 'admin_receipt_override', 'admin_receipt_refund_held'] as $t16Action) {
    check("Task16 admin-actions.ts dispatch literal {$t16Action} present exactly once", substr_count($adminActions16, "'{$t16Action}'") === 1);
}
check('Task16 admin-actions.ts imports newIdempotencyKey from ./buying and never calls crypto.randomUUID directly',
    strpos($adminActions16, "import { newIdempotencyKey } from './buying'") !== false
    && strpos($adminActions16, 'crypto.randomUUID') === false
);
check('Task16 admin-actions.ts sends idempotency_key in Phase 1 mutations + Phase 2A keyed five and returns response.obj',
    substr_count($adminActions16, 'idempotency_key:') === 58
    && substr_count($adminActions16, 'return response.obj') === 103
);
check('Task16 admin-actions.ts maps hide-panel panel_name and decide result type from Task 15 types',
    strpos($adminActions16, 'panel_name') !== false
    && strpos($adminActions16, 'AdminRemoveRequestDecideResult') !== false
    && strpos($adminActions16, "from './types'") !== false
);
check('Task16 admin-actions.ts keeps id_invoice/receipt_id as string tokens (never numeric-cast) with safe-int guards',
    strpos($adminActions16, 'id_invoice: invoiceId') !== false
    && strpos($adminActions16, 'receipt_id: receiptId') !== false
    && strpos($adminActions16, 'Number.isSafeInteger') !== false
);

// --- Task 17: /admin route + gated admin screen shell (agent-pattern gating) ---
$adminScreen17 = src($root . '/app-src/src/screens/admin.tsx');
$app17 = src($root . '/app-src/src/app.tsx');
$i18n17 = src($root . '/app-src/src/lib/i18n.tsx');
check('Task17 admin.tsx exists and exports named AdminScreen', $adminScreen17 !== '' && strpos($adminScreen17, 'export function AdminScreen(') !== false);
check('Task17 admin.tsx gates on is_admin === true (never truthy-only) with ShieldAlert not-admin state',
    strpos($adminScreen17, 'userInfo.data?.is_admin === true') !== false
    && strpos($adminScreen17, 'ShieldAlert') !== false
    && strpos($adminScreen17, "t('admin.notAdminTitle')") !== false
    && strpos($adminScreen17, "t('admin.notAdminDesc')") !== false
);
check('Task17 admin.tsx gating branches mirror agent.tsx (SessionNotice/ListSkeleton/ErrorState+retry/EmptyState)',
    strpos($adminScreen17, 'SessionNotice') !== false
    && strpos($adminScreen17, 'userInfo.isPending') !== false
    && strpos($adminScreen17, 'ListSkeleton') !== false
    && strpos($adminScreen17, 'userInfo.isError') !== false
    && strpos($adminScreen17, 'ErrorState') !== false
    && strpos($adminScreen17, 'userInfo.refetch()') !== false
    && strpos($adminScreen17, 'EmptyState') !== false
);
// Non-admin must be evaluated before any tab/section UI renders.
$t17GatePos = strpos($adminScreen17, '!isAdmin');
$t17TablistPos = strpos($adminScreen17, 'role="tablist"');
check('Task17 not-admin branch precedes tablist so direct navigation never renders admin sections or their data',
    $t17GatePos !== false && $t17TablistPos !== false && $t17GatePos < $t17TablistPos
);
check('Task17 admin.tsx tabs include notifications with admin.* label keys and per-tab mount points',
    strpos($adminScreen17, "type AdminTab = 'overview' | 'notifications' | 'users' | 'orders' | 'payments'") !== false
    && strpos($adminScreen17, "'admin.tabOverview'") !== false
    && strpos($adminScreen17, "'admin.tabUsers'") !== false
    && strpos($adminScreen17, "'admin.tabOrders'") !== false
    && strpos($adminScreen17, "'admin.tabPayments'") !== false
    && strpos($adminScreen17, "tab === 'overview'") !== false
    && strpos($adminScreen17, "tab === 'users'") !== false
    && strpos($adminScreen17, "tab === 'orders'") !== false
    && strpos($adminScreen17, "tab === 'payments'") !== false
    && strpos($adminScreen17, "t('admin.title')") !== false
    && strpos($adminScreen17, "t('admin.subtitle')") !== false
);
check('Task17 app.tsx lazy-loads screens/admin as AdminScreen beside agent and registers path="admin"',
    strpos($app17, "import('./screens/admin')") !== false
    && strpos($app17, 'module.AdminScreen') !== false
    && strpos($app17, 'path="admin"') !== false
    && strpos($app17, '<AdminScreen />') !== false
);
foreach (['admin.title', 'admin.subtitle', 'admin.notAdminTitle', 'admin.notAdminDesc', 'admin.tabOverview', 'admin.tabUsers', 'admin.tabOrders', 'admin.tabPayments'] as $t17Key) {
    // fa+en are the dictionaries this codebase ships (Lang='fa'|'en'); Task 5 set the >=2 precedent.
    check("Task17 i18n defines {$t17Key} in every shipped dictionary", substr_count($i18n17, "'{$t17Key}'") >= 2);
}

// --- Task 18: admin section components (Phase 1 domains) ---
$adminOverview18 = src($root . '/app-src/src/components/admin/admin-overview.tsx');
$adminUsers18 = src($root . '/app-src/src/components/admin/admin-users.tsx');
$adminUserDetail18 = src($root . '/app-src/src/components/admin/admin-user-detail.tsx');
$adminServices18 = src($root . '/app-src/src/components/admin/admin-services.tsx');
$adminServiceDetail18 = src($root . '/app-src/src/components/admin/admin-service-detail.tsx');
$adminReceipts18 = src($root . '/app-src/src/components/admin/admin-receipts.tsx');
$adminRemoveRequests18 = src($root . '/app-src/src/components/admin/admin-remove-requests.tsx');
$adminScreen18 = src($root . '/app-src/src/screens/admin.tsx');
$i18n18 = src($root . '/app-src/src/lib/i18n.tsx');
foreach (['admin-overview.tsx' => $adminOverview18, 'admin-users.tsx' => $adminUsers18, 'admin-user-detail.tsx' => $adminUserDetail18, 'admin-services.tsx' => $adminServices18, 'admin-service-detail.tsx' => $adminServiceDetail18, 'admin-receipts.tsx' => $adminReceipts18, 'admin-remove-requests.tsx' => $adminRemoveRequests18] as $t18File => $t18Src) {
    check("Task18 component {$t18File} exists", $t18Src !== '');
}
check('Task18 admin-overview uses useAdminStats with pending_receipts card linking to Payments tab',
    strpos($adminOverview18, 'useAdminStats') !== false
    && strpos($adminOverview18, 'pending_receipts') !== false
    && strpos($adminOverview18, 'onOpenPayments') !== false
    && strpos($adminOverview18, 'export function AdminOverview') !== false
);
check('Task18 admin-users searches q/phone/uuid via useAdminUsers, pages handle pages === 0, opens detail sheet',
    strpos($adminUsers18, 'useAdminUsers') !== false
    && strpos($adminUsers18, 'phone') !== false
    && strpos($adminUsers18, 'uuid') !== false
    && strpos($adminUsers18, 'pages === 0') !== false
    && strpos($adminUsers18, 'AdminUserDetailSheet') !== false
    && strpos($adminUsers18, 'export function AdminUsers') !== false
);
foreach (['adminUserBalanceAdjust', 'adminBalanceManualCredit', 'adminUserBlock', 'adminUserVerify', 'adminUserConfirmPhone', 'adminUserAffiliatesRemove', 'adminUserLocationLimit', 'adminUserHidePanel', 'adminUserSendMessage'] as $t18UserFn) {
    check("Task18 admin-user-detail imports {$t18UserFn}", strpos($adminUserDetail18, $t18UserFn) !== false);
}
check('Task18 admin-user-detail gates ops behind ConfirmSheet, displays hide_panel null without a boolean toggle, collects panel_name',
    strpos($adminUserDetail18, 'ConfirmSheet') !== false
    && strpos($adminUserDetail18, 'hide_panel ??') !== false
    && strpos($adminUserDetail18, '!!detail.data.hide_panel') === false
    && strpos($adminUserDetail18, 'Boolean(detail.data.hide_panel)') === false
    && strpos($adminUserDetail18, 'admin-hide-panel-name') !== false
    && strpos($adminUserDetail18, 'export function AdminUserDetailSheet') !== false
);
check('Task18 admin-user-detail passes positional placeholders plus the stored attempt key to balance adjust',
    strpos($adminUserDetail18, 'adminUserBalanceAdjust(v.targetUserId, v.direction, v.amount, v.reason, keys.attemptKey(') !== false
);
foreach (['adminServiceExtend', 'adminServiceDisable', 'adminServiceRemove', 'adminServiceRemoveRefund', 'adminServiceHardDelete'] as $t18SvcFn) {
    check("Task18 admin-service-detail imports {$t18SvcFn}", strpos($adminServiceDetail18, $t18SvcFn) !== false);
}
check('Task18 admin-service-detail destructive ops use ConfirmSheet destructive with refund amount from detail price',
    substr_count($adminServiceDetail18, 'destructive') >= 3
    && strpos($adminServiceDetail18, 'admin.removeRefundDesc') !== false
    && strpos($adminServiceDetail18, 'detail.data.price') !== false
    && strpos($adminServiceDetail18, 'export function AdminServiceDetailSheet') !== false
);
check('Task18 admin-services searches via useAdminServices, handles pages === 0, mounts remove-requests sub-section',
    strpos($adminServices18, 'useAdminServices') !== false
    && strpos($adminServices18, 'pages === 0') !== false
    && strpos($adminServices18, 'AdminRemoveRequestsSection') !== false
    && strpos($adminServices18, 'export function AdminServices') !== false
);
check('Task18 admin-receipts uses confirm/reject/override mutations with positional reject reason plus attempt key',
    strpos($adminReceipts18, 'adminReceiptConfirm') !== false
    && strpos($adminReceipts18, 'adminReceiptReject(v.receiptId, v.reason, keys.attemptKey(') !== false
    && strpos($adminReceipts18, 'adminReceiptOverride') !== false
    && strpos($adminReceipts18, 'ConfirmSheet') !== false
    && strpos($adminReceipts18, 'pages === 0') !== false
    && strpos($adminReceipts18, 'export function AdminReceipts') !== false
);
check('FinalFix admin-receipts held view: status toggle fetches held list, held rows offer destructive refund-held ConfirmSheet (amount shown) via adminReceiptRefundHeld with stored attempt key',
    strpos($adminReceipts18, "useState<'waiting' | 'held'>('waiting')") !== false
    && strpos($adminReceipts18, "useAdminReceipts(true, page, PAGE_LIMIT, view === 'held' ? 'held' : '')") !== false
    && strpos($adminReceipts18, 'adminReceiptRefundHeld') !== false
    && strpos($adminReceipts18, "keys.attemptKey('receipt-refund-held'") !== false
    && strpos($adminReceipts18, "t('admin.refundHeldReceipt')") !== false
    && strpos($adminReceipts18, 'refundHeldReceiptDesc') !== false
    && substr_count($adminReceipts18, 'destructive') >= 2
);
check('Task18 admin-remove-requests decides via adminRemoveRequestDecide with options placeholder plus attempt key and refund-amount copy',
    strpos($adminRemoveRequests18, 'adminRemoveRequestDecide(v.idInvoice, v.decision, v.options, keys.attemptKey(') !== false
    && strpos($adminRemoveRequests18, 'ConfirmSheet') !== false
    && strpos($adminRemoveRequests18, 'admin.decideDescApproveRefund') !== false
    && strpos($adminRemoveRequests18, 'pages === 0') !== false
    && strpos($adminRemoveRequests18, 'export function AdminRemoveRequestsSection') !== false
);
foreach (['user-detail' => $adminUserDetail18, 'service-detail' => $adminServiceDetail18, 'receipts' => $adminReceipts18, 'remove-requests' => $adminRemoveRequests18] as $t18Name => $t18Src) {
    check("Task18 {$t18Name} stores one attempt key via persistentIdempotencyKey (never newIdempotencyKey in components) and invalidates admin + userInfo",
        strpos($t18Src, 'persistentIdempotencyKey(') !== false
        && strpos($t18Src, 'clearIdempotencyKey(') !== false
        && strpos($t18Src, 'beginAttempt(') !== false
        && strpos($t18Src, 'attemptKey(') !== false
        && strpos($t18Src, 'newIdempotencyKey') === false
        && strpos($t18Src, "queryKey: ['admin']") !== false
        && strpos($t18Src, 'queryKeys.userInfo') !== false
    );
}
check('Task18 admin.tsx mounts the four real sections per tab with overview pending-receipts link to payments',
    strpos($adminScreen18, '<AdminOverview') !== false
    && strpos($adminScreen18, '<AdminUsers') !== false
    && strpos($adminScreen18, '<AdminServices') !== false
    && strpos($adminScreen18, '<AdminReceipts') !== false
    && strpos($adminScreen18, "onOpenPayments={() => setTab('payments')}") !== false
);
foreach (['admin.revenue', 'admin.servicesActive', 'admin.pendingReceipts', 'admin.searchUsers', 'admin.searchPhone', 'admin.searchUuid', 'admin.usersEmpty', 'admin.usersEmptyDesc', 'admin.userTitle', 'admin.affiliatesCount', 'admin.locationLimit', 'admin.hidePanel', 'admin.panelName', 'admin.hideAction', 'admin.showAction', 'admin.balanceAdjust', 'admin.directionAdd', 'admin.directionDeduct', 'admin.directionZero', 'admin.amount', 'admin.reason', 'admin.reasonOptional', 'admin.manualCredit', 'admin.blockUser', 'admin.unblockUser', 'admin.verifyUser', 'admin.unverifyUser', 'admin.confirmPhone', 'admin.removeAffiliates', 'admin.sendMessage', 'admin.messageText', 'admin.messagePlaceholder', 'admin.operationDone', 'admin.balanceAdjustDesc', 'admin.manualCreditDesc', 'admin.blockDesc', 'admin.unblockDesc', 'admin.verifyDesc', 'admin.unverifyDesc', 'admin.confirmPhoneDesc', 'admin.removeAffiliatesDesc', 'admin.hidePanelDesc', 'admin.serviceExtend', 'admin.days', 'admin.extendInvalid', 'admin.disableService', 'admin.enableService', 'admin.disableDesc', 'admin.enableDesc', 'admin.removeService', 'admin.removeDesc', 'admin.removeRefund', 'admin.removeRefundDesc', 'admin.hardDelete', 'admin.hardDeleteDesc', 'admin.serviceTitle', 'admin.searchServices', 'admin.statusFilter', 'admin.servicesEmpty', 'admin.servicesEmptyDesc', 'admin.removeRequests', 'admin.removeRequestsEmpty', 'admin.removeRequestsEmptyDesc', 'admin.decide', 'admin.decideApprove', 'admin.decideReject', 'admin.refundWithCredit', 'admin.manualRefundAmount', 'admin.decideDescApproveRefund', 'admin.decideDescApprove', 'admin.decideDescApproveRefundGeneric', 'admin.decideDescReject', 'admin.receiptsEmpty', 'admin.receiptsEmptyDesc', 'admin.confirmReceipt', 'admin.rejectReceipt', 'admin.overrideReceipt', 'admin.confirmReceiptDesc', 'admin.rejectReceiptDesc', 'admin.overrideReceiptDesc', 'admin.reasonRequired', 'admin.panelNameRequired', 'admin.userPayments', 'admin.balanceLog', 'admin.paymentsEmpty', 'admin.balanceLogEmpty', 'admin.soldAt', 'admin.location', 'admin.pendingReceiptsView', 'admin.heldReceipts', 'admin.refundHeldReceipt', 'admin.refundHeldReceiptDesc', 'admin.heldReceiptsEmpty', 'admin.heldReceiptsEmptyDesc'] as $t18Key) {
    check("Task18 i18n defines {$t18Key} in every shipped dictionary", substr_count($i18n18, "'{$t18Key}'") >= 2);
}

// --- Task 18 fix round 1: scoped decide validity, extend either-field, decide destructive, receipts delivered branch ---
check('Task18R1 decide amountValid scoped to approve+refund only, strict parse preserved',
    strpos($adminRemoveRequests18, "!(decision === 'approve' && refund)") !== false
    && strpos($adminRemoveRequests18, 'parseIntegerInput(amountInput)') !== false
);
check('Task18R1 decide ConfirmSheet destructive on both poles (approve also removes the service)',
    strpos($adminRemoveRequests18, "destructive={confirm.decision === 'reject' || (confirm.decision === 'approve')}") !== false
);
check('Task18R1 extend either-field: empty counts as 0, garbage text still invalid, at least one > 0',
    strpos($adminServiceDetail18, "extendVolume.trim() === '' ? 0 : parseIntegerInput(extendVolume)") !== false
    && strpos($adminServiceDetail18, "extendDays.trim() === '' ? 0 : parseIntegerInput(extendDays)") !== false
    && strpos($adminServiceDetail18, 'parsedVolume > 0 || parsedDays > 0') !== false
);
check('Task18R1 receipt confirm branches on delivered === true; hold keeps sheet+key with existing held copy',
    strpos($adminReceipts18, 'data?.delivered === true') !== false
    && strpos($adminReceipts18, "t('checkout.cardHeldDesc')") !== false
);

// --- Task 19: admin entry points on home/account (is_admin strictly gated) ---
$home19 = src($root . '/app-src/src/screens/home.tsx');
$account19 = src($root . '/app-src/src/screens/account.tsx');
$adminEntry19 = src($root . '/app-src/src/components/admin/admin-entry.tsx');
$bottomNav19 = src($root . '/app-src/src/components/layout/bottom-nav.tsx');
$i18n19 = src($root . '/app-src/src/lib/i18n.tsx');
check('Task19 admin-entry.tsx exists, exports AdminEntry mirroring AgentEntry className prop, and carries data-testid="admin-entry"',
    $adminEntry19 !== ''
    && strpos($adminEntry19, 'export function AdminEntry({ className }: { className?: string })') !== false
    && strpos($adminEntry19, 'data-testid="admin-entry"') !== false
);
check('Task19 admin-entry.tsx links to="/admin" with admin.entry/admin.entryHint copy',
    strpos($adminEntry19, 'to="/admin"') !== false
    && strpos($adminEntry19, "t('admin.entry')") !== false
    && strpos($adminEntry19, "t('admin.entryHint')") !== false
);
check('Task19 admin-entry.tsx fires no admin queries (presentational only: no queries import, no useAdmin hook, no admin_* action)',
    strpos($adminEntry19, 'lib/queries') === false
    && strpos($adminEntry19, 'useAdmin') === false
    && strpos($adminEntry19, 'admin_') === false
    && strpos($adminEntry19, 'useQuery') === false
);
check('Task19 home.tsx gates AdminEntry on userInfo.data?.is_admin === true after the AgentEntry JSX, never on admin_rule',
    strpos($home19, "userInfo.data?.is_admin === true ? <AdminEntry") !== false
    && strpos($home19, '<AgentEntry') !== false
    && strpos($home19, '<AdminEntry') !== false
    && strpos($home19, '<AgentEntry') < strpos($home19, '<AdminEntry')
    && strpos($home19, 'from \'../components/admin/admin-entry\'') !== false
    && strpos($home19, 'admin_rule') === false
);
check('Task19 account.tsx gates AdminEntry on userInfo.data?.is_admin === true inside data-testid="account-section-admin" wrapper beside the agent section, never on admin_rule',
    strpos($account19, 'userInfo.data?.is_admin === true') !== false
    && strpos($account19, 'data-testid="account-section-admin"') !== false
    && strpos($account19, '<AdminEntry />') !== false
    && strpos($account19, 'userInfo.data?.is_admin === true') < strpos($account19, '<AdminEntry')
    && strpos($account19, 'data-testid="account-section-agent"') < strpos($account19, 'data-testid="account-section-admin"')
    && strpos($account19, 'from \'../components/admin/admin-entry\'') !== false
    && strpos($account19, 'admin_rule') === false
);
check('Task19 bottom nav is unchanged: no /admin entry added to bottom-nav.tsx',
    strpos($bottomNav19, '/admin') === false
    && strpos($bottomNav19, 'admin.entry') === false
    && strpos($bottomNav19, "to: '/account'") !== false
);
foreach (['admin.entry', 'admin.entryHint'] as $t19Key) {
    // fa+en are the dictionaries this codebase ships (Lang='fa'|'en'); Task 17/18 precedent.
    check("Task19 i18n defines {$t19Key} in every shipped dictionary", substr_count($i18n19, "'{$t19Key}'") >= 2);
}

// --- Plan 2 Task 1: shared deletion helpers ---
$panelRemovalFnSrc = between($functions, 'function panelRemovalOutcome', 'function liveSiblingInvoiceCount');
$liveSiblingFnSrc = between($functions, 'function liveSiblingInvoiceCount', 'function cubepayFeeValue');
check('P2T1 panelRemovalOutcome defined once', substr_count($functions, 'function panelRemovalOutcome(') === 1);
check('P2T1 liveSiblingInvoiceCount defined once', substr_count($functions, 'function liveSiblingInvoiceCount(') === 1);
check('P2T1 sibling SQL normalizes Status with TRIM', strpos($liveSiblingFnSrc, "LOWER(TRIM(COALESCE(Status, ''))) NOT IN (\$placeholders)") !== false);
foreach (['removebyuser', 'removebyadmin', 'removetime', 'removevolume', 'failed', 'unsuccessful'] as $p2TerminalStatus) {
    check('P2T1 sibling terminal status ' . $p2TerminalStatus, strpos($liveSiblingFnSrc, "'" . $p2TerminalStatus . "'") !== false);
}
check('P2T1 sibling scopes username + panel and excludes self',
    strpos($liveSiblingFnSrc, 'username = ? AND Service_location = ? AND id_invoice != ?') !== false);
check('P2T1 sibling fresh-claim predicate',
    strpos($liveSiblingFnSrc, 'migrate_state IS NOT NULL AND migrate_claimed_at IS NOT NULL AND migrate_claimed_at >= ?') !== false);
check('P2T1 sibling claim ttl default is 600', strpos($liveSiblingFnSrc, 'int $claimTtl = 600') !== false);
check('P2T1 sibling returns null on query error',
    strpos($liveSiblingFnSrc, 'catch (Throwable $e)') !== false && strpos($liveSiblingFnSrc, 'return null;') !== false);
require_once $root . '/panels/PanelMigrator.php';
check('P2T1 sibling default matches PanelMigrator::CLAIM_TTL', 600 === PanelMigrator::CLAIM_TTL);

// --- Plan 2 Task 2: delete_expired hardening + shared-panel refusal ---
$deleteExpiredSrc = between($miniapp, 'function mini_delete_expired', 'function mini_delete_service');
$featureStatusSrc = between($miniapp, 'function mini_feature_status', 'function mini_ticket_status');
$deMethodPos = strpos($deleteExpiredSrc, 'if ($method !== "POST")');
$deOwnsPos = strpos($deleteExpiredSrc, 'mini_owns_service(');
$deFlagPos = strpos($deleteExpiredSrc, 'mini_feature_values()');
$deStatusPos = strpos($deleteExpiredSrc, 'strtolower(trim(');
$deSiblingPos = strpos($deleteExpiredSrc, 'liveSiblingInvoiceCount(');
$deRemovePos = strpos($deleteExpiredSrc, '$ManagePanel->RemoveUser(');
$deDeletePos = strpos($deleteExpiredSrc, 'DELETE FROM invoice');
$deBustPos = strpos($deleteExpiredSrc, 'bustPanelDataCache(');
$deSuccessEchoPos = strpos($deleteExpiredSrc, "'status' => true");
check(
    'P2T2 delete_expired check order method -> ownership -> flag -> status -> sibling -> panel -> local delete',
    $deMethodPos !== false && $deOwnsPos !== false && $deFlagPos !== false && $deStatusPos !== false
    && $deSiblingPos !== false && $deRemovePos !== false && $deDeletePos !== false
    && $deMethodPos < $deOwnsPos && $deOwnsPos < $deFlagPos && $deFlagPos < $deStatusPos
    && $deStatusPos < $deSiblingPos && $deSiblingPos < $deRemovePos && $deRemovePos < $deDeletePos
);
$deFlagSlice = between($deleteExpiredSrc, 'mini_feature_values()', '$norm = strtolower');
check(
    'P2T2 delete_expired flag gate uses merged values, only literal true enabled, 403 feature_disabled',
    $deFlagSlice !== ''
    && strpos($deFlagSlice, "(\$features['delete_expired'] ?? false) !== true") !== false
    && strpos($deFlagSlice, "'feature_disabled'") !== false
    && strpos($deFlagSlice, 'http_response_code(403)') !== false
);
check(
    'P2T2 delete_expired normalizes status before the expired-only check',
    $deStatusPos !== false && strpos($deleteExpiredSrc, "['end_of_time', 'end_of_volume']") !== false
    && $deStatusPos < strpos($deleteExpiredSrc, "['end_of_time', 'end_of_volume']")
);
check(
    'P2T2 delete_expired sibling refusal 409 service_shared / 503 service_check_failed before RemoveUser',
    $deSiblingPos !== false && $deRemovePos !== false && $deSiblingPos < $deRemovePos
    && strpos($deleteExpiredSrc, "'service_shared'") !== false
    && strpos($deleteExpiredSrc, "'service_check_failed'") !== false
    && strpos($deleteExpiredSrc, 'http_response_code(409)') !== false
    && strpos($deleteExpiredSrc, 'http_response_code(503)') !== false
);
check(
    'P2T2 delete_expired owner-pinned DELETE id_invoice + id_user, rowCount 409, no bare id-only DELETE',
    strpos($deleteExpiredSrc, 'DELETE FROM invoice WHERE id_invoice = ? AND id_user = ?') !== false
    && strpos($deleteExpiredSrc, "\$stmt->rowCount() !== 1") !== false
    && strpos($deleteExpiredSrc, 'http_response_code(409)') !== false
    && strpos($deleteExpiredSrc, 'DELETE FROM invoice WHERE id_invoice = ?"') === false
);
check(
    'P2T2 delete_expired BC20 delete < cache-bust < success echo',
    $deDeletePos !== false && $deBustPos !== false && $deSuccessEchoPos !== false
    && $deDeletePos < $deBustPos && $deBustPos < $deSuccessEchoPos
);
check(
    'P2T2 delete_service sibling refusal before RemoveUser with 409/503 envelopes',
    strpos($deleteServiceSrc, 'liveSiblingInvoiceCount(') !== false
    && strpos($deleteServiceSrc, 'liveSiblingInvoiceCount(') < $dsRemovePos
    && strpos($deleteServiceSrc, "'service_shared'") !== false
    && strpos($deleteServiceSrc, "'service_check_failed'") !== false
);
check(
    'P2T2 delete_service resolves panel name before the sibling check (R-01)',
    strpos($deleteServiceSrc, "\$panelName = (string) \$invoice['Service_location'];") !== false
    && strpos($deleteServiceSrc, "\$panelName = (string) \$invoice['Service_location'];") < strpos($deleteServiceSrc, 'liveSiblingInvoiceCount(')
);
check(
    'P2T2 feature defaults shared by status and both delete handlers',
    substr_count($miniapp, 'function mini_feature_defaults(') === 1
    && strpos($featureStatusSrc, 'mini_feature_values()') !== false
    && strpos($deleteExpiredSrc, 'mini_feature_values()') !== false
    && strpos($deleteServiceSrc, 'mini_feature_values()') !== false
);
$i18nT2 = src($root . '/app-src/src/lib/i18n.tsx');
$errorMessageT2 = src($root . '/app-src/src/lib/error-message.ts');
check(
    'P2T2 frontend copy for shared-panel and check-failed in fa+en',
    substr_count($i18nT2, "'service.deleteShared'") === 2
    && substr_count($i18nT2, "'service.deleteCheckFailed'") === 2
);
check(
    'P2T2 frontend maps service_shared / service_check_failed API messages',
    strpos($errorMessageT2, "error.message === 'service_shared'") !== false
    && strpos($errorMessageT2, "t('service.deleteShared')") !== false
    && strpos($errorMessageT2, "error.message === 'service_check_failed'") !== false
    && strpos($errorMessageT2, "t('service.deleteCheckFailed')") !== false
);

// --- Task 20: cross-cutting regression sweep over Tasks 1-19 ---
// Frozen Phase 1 sets (plan action table). R10 ruled idempotency set = every
// POST mutation (Tasks 3, 9, 10, 11, 12, 13, 14 frozen payloads all carry
// idempotency_key) and no GET read; R10 supplemental-audit set = the 12
// money/destructive admin handlers below (Task 10 report: affiliates-remove
// only among its seven; Task 11 extend/disable, Task 12 all three, Task 13
// decide, Task 14 all three receipts, Task 9 both balance ops).
$t20AdminActions = ['admin_stats_overview', 'admin_users_list', 'admin_user_detail', 'admin_user_payments', 'admin_user_balance_log', 'admin_user_balance_adjust', 'admin_balance_manual_credit', 'admin_user_block', 'admin_user_verify', 'admin_user_confirm_phone', 'admin_user_affiliates_remove', 'admin_user_location_limit', 'admin_user_hide_panel', 'admin_user_send_message', 'admin_services_list', 'admin_service_detail', 'admin_service_extend', 'admin_service_disable', 'admin_service_remove', 'admin_service_remove_refund', 'admin_service_hard_delete', 'admin_remove_requests', 'admin_remove_request_decide', 'admin_receipts_list', 'admin_receipt_confirm', 'admin_receipt_reject', 'admin_receipt_override', 'admin_receipt_refund_held'];
$t20ReadActions = ['admin_stats_overview', 'admin_users_list', 'admin_user_detail', 'admin_user_payments', 'admin_user_balance_log', 'admin_services_list', 'admin_service_detail', 'admin_remove_requests', 'admin_receipts_list'];
$t20MutationActions = array_values(array_diff($t20AdminActions, $t20ReadActions));
$t20AllPhase1Actions = array_merge($t20AdminActions, ['delete_service']);
$t20IdempotencyRequired = array_merge($t20MutationActions, ['delete_service']);
$t20SupplementalAudit = ['admin_user_balance_adjust', 'admin_balance_manual_credit', 'admin_user_affiliates_remove', 'admin_service_extend', 'admin_service_disable', 'admin_service_remove', 'admin_service_remove_refund', 'admin_service_hard_delete', 'admin_remove_request_decide', 'admin_receipt_confirm', 'admin_receipt_reject', 'admin_receipt_override', 'admin_receipt_refund_held'];
$t20SliceFor = static function (string $functionName) use ($miniapp): string {
    $start = strpos($miniapp, 'function ' . $functionName . '(');
    if ($start === false) {
        return '';
    }
    $next = strpos($miniapp, "\nfunction ", $start + 1);
    return $next === false ? substr($miniapp, $start) : substr($miniapp, $start, $next - $start);
};
$t20PublicSrc = between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];');
$t20DispatchSrc = between($miniapp, 'match ($action) {', 'default =>');
$t20DispatchAdmin = [];
if (preg_match_all("/'(admin_[a-z_]+)'\\s*=>/", $t20DispatchSrc, $t20DispatchMatches)) {
    $t20DispatchAdmin = $t20DispatchMatches[1];
}
$t20Sorted = static function (array $values): array {
    sort($values);
    return $values;
};
// Phase 2A/2B/2C append their own admin_* actions; keep the Phase 1 freeze scoped
// to Phase 1 and pin the current Phase 2A/2B/2C deltas explicitly so stray entries fail.
$t20Phase2aAdmin = ['admin_products_list', 'admin_product_detail', 'admin_product_create', 'admin_product_update', 'admin_product_delete', 'admin_product_toggle', 'admin_products_group_price', 'admin_categories_list', 'admin_category_create', 'admin_category_update', 'admin_category_delete', 'admin_giftcodes_list', 'admin_giftcodes_detail', 'admin_giftcodes_create', 'admin_giftcodes_delete', 'admin_discounts_list', 'admin_discounts_detail', 'admin_discounts_create', 'admin_discounts_update', 'admin_discounts_delete', 'admin_tickets_list', 'admin_ticket_detail', 'admin_ticket_reply', 'admin_ticket_close'];
$t20Phase2bAdmin = ['admin_settings_get', 'admin_settings_set', 'admin_bot_texts_get', 'admin_bot_texts_set', 'admin_articles_list', 'admin_article_detail', 'admin_article_create', 'admin_article_update', 'admin_article_delete', 'admin_app_buttons_list', 'admin_app_button_create', 'admin_app_button_update', 'admin_app_button_delete', 'admin_channels_list', 'admin_channel_create', 'admin_channel_delete', 'admin_report_channel_set'];
$t20Phase2cAdmin = ['admin_accounts_list', 'admin_account_create', 'admin_account_update', 'admin_account_delete', 'admin_shop_settings_get', 'admin_shop_settings_set', 'admin_deposit_settings_get', 'admin_deposit_settings_set'];
$t20Phase2c2Admin = ['admin_card_settings_get', 'admin_card_add', 'admin_card_delete', 'admin_card_settings_set', 'admin_card_showcard_set', 'admin_user_card_visibility', 'admin_user_card_visibility_batch'];
$t20Phase2c3Admin = ['admin_test_limits_get', 'admin_test_limits_set', 'admin_user_test_limit', 'admin_change_location_limits_get', 'admin_change_location_limits_set', 'admin_user_location_limit_reset', 'admin_rewards_settings_get', 'admin_rewards_settings_set'];
$t20Phase2d1Admin = ['admin_smart_rules_list', 'admin_smart_rule_detail', 'admin_smart_rule_create', 'admin_smart_rule_toggle', 'admin_smart_rule_run', 'admin_smart_rule_delete', 'admin_departments_list', 'admin_department_create', 'admin_department_delete'];
$t20Phase2d2Admin = ['admin_broadcast_meta', 'admin_broadcast_status', 'admin_broadcast_preview', 'admin_broadcast_send', 'admin_broadcast_cancel', 'admin_smart_cancel'];
$t20Phase2d3Admin = ['admin_user_channel_exempt', 'admin_users_mass_balance_meta', 'admin_users_mass_balance', 'admin_receipt_delete'];
$t20Phase2d4Admin = ['admin_import_requests', 'admin_import_decide'];
$t20Phase2d4bAdmin = ['admin_manual_configs_list', 'admin_manual_config_add', 'admin_manual_config_delete', 'admin_manual_config_update'];
$t20Phase2d4cAdmin = ['admin_manual_order_meta', 'admin_manual_order_create'];
$t20Phase2d5Admin = ['admin_user_transfer_preview', 'admin_user_transfer'];
$t20Phase2e1Admin = ['admin_panels_list', 'admin_panel_username_method_set'];
$t20Phase3aAdmin = ['admin_export_create'];
$t20Phase3bAdmin = ['admin_cron_status', 'admin_cron_fix', 'admin_cron_times_set'];
$t20Phase3cAdmin = ['admin_panel_credentials_get', 'admin_panel_credentials_set'];
$t20Phase3dAdmin = ['admin_gateway_credentials_get', 'admin_gateway_credentials_set'];
$t20Phase3eAdmin = ['admin_agent_credentials_get', 'admin_agent_credentials_set'];
$t20Phase3fAdmin = ['admin_keyboard_get', 'admin_keyboard_set'];
$t20Phase3gAdmin = ['admin_panel_migrate_status', 'admin_panel_migrate_single', 'admin_panel_migrate_bulk_dry_run', 'admin_panel_migrate_bulk_run', 'admin_panel_migrate_bulk_retry'];
$t20Phase3hAdmin = ['admin_nodes_list', 'admin_node_detail', 'admin_node_update', 'admin_node_delete', 'admin_node_reconnect'];
$t20PhaseP2aAdmin = ['admin_advanced_settings_get', 'admin_advanced_settings_set'];
$t20PhaseP2cAdmin = ['admin_receipt_media'];
$t20PhaseP3aAdmin = ['admin_agents_list', 'admin_agent_detail', 'admin_agent_update', 'admin_agent_sale_limits_set', 'admin_agent_role_set', 'admin_agent_requests_list', 'admin_agent_request_decide'];
$t20PhaseP3bAdmin = ['admin_panel_create', 'admin_panel_update', 'admin_panel_detail', 'admin_panel_delete', 'admin_panel_inbounds_get', 'admin_panel_inbounds_clear'];
$t20PhasePDAdmin = ['admin_panel_delete_options', 'admin_panel_backup_delete', 'admin_panel_migrate_live'];
// P3a representative reads sit before mini_admin_export_kinds; the older phase
// sweep regions below ban credential column names, so exclude that block from them.
$p3aRegion = between($miniapp, 'function mini_admin_agent_bot_public', 'function mini_admin_export_kinds');
$t20DispatchPhase1 = array_values(array_intersect($t20DispatchAdmin, $t20AdminActions));
$t20DispatchPhase2a = array_values(array_diff($t20DispatchAdmin, $t20AdminActions, $t20Phase2bAdmin, $t20Phase2cAdmin, $t20Phase2c2Admin, $t20Phase2c3Admin, $t20Phase2d1Admin, $t20Phase2d2Admin, $t20Phase2d3Admin, $t20Phase2d4Admin, $t20Phase2d4bAdmin, $t20Phase2d4cAdmin, $t20Phase2d5Admin, $t20Phase2e1Admin, $t20Phase3aAdmin, $t20Phase3bAdmin, $t20Phase3cAdmin, $t20Phase3dAdmin, $t20Phase3eAdmin, $t20Phase3fAdmin, $t20Phase3gAdmin, $t20Phase3hAdmin, $t20PhaseP2aAdmin, $t20PhaseP2cAdmin, $t20PhaseP3aAdmin, $t20PhaseP3bAdmin, $t20PhasePDAdmin));
$t20DispatchPhase2b = array_values(array_diff($t20DispatchAdmin, $t20AdminActions, $t20Phase2aAdmin, $t20Phase2cAdmin, $t20Phase2c2Admin, $t20Phase2c3Admin, $t20Phase2d1Admin, $t20Phase2d2Admin, $t20Phase2d3Admin, $t20Phase2d4Admin, $t20Phase2d4bAdmin, $t20Phase2d4cAdmin, $t20Phase2d5Admin, $t20Phase2e1Admin, $t20Phase3aAdmin, $t20Phase3bAdmin, $t20Phase3cAdmin, $t20Phase3dAdmin, $t20Phase3eAdmin, $t20Phase3fAdmin, $t20Phase3gAdmin, $t20Phase3hAdmin, $t20PhaseP2aAdmin, $t20PhaseP2cAdmin, $t20PhaseP3aAdmin, $t20PhaseP3bAdmin, $t20PhasePDAdmin));
$t20DispatchPhase2c = array_values(array_diff($t20DispatchAdmin, $t20AdminActions, $t20Phase2aAdmin, $t20Phase2bAdmin, $t20Phase2c2Admin, $t20Phase2c3Admin, $t20Phase2d1Admin, $t20Phase2d2Admin, $t20Phase2d3Admin, $t20Phase2d4Admin, $t20Phase2d4bAdmin, $t20Phase2d4cAdmin, $t20Phase2d5Admin, $t20Phase2e1Admin, $t20Phase3aAdmin, $t20Phase3bAdmin, $t20Phase3cAdmin, $t20Phase3dAdmin, $t20Phase3eAdmin, $t20Phase3fAdmin, $t20Phase3gAdmin, $t20Phase3hAdmin, $t20PhaseP2aAdmin, $t20PhaseP2cAdmin, $t20PhaseP3aAdmin, $t20PhaseP3bAdmin, $t20PhasePDAdmin));
$t20DispatchPhase2c2 = array_values(array_diff($t20DispatchAdmin, $t20AdminActions, $t20Phase2aAdmin, $t20Phase2bAdmin, $t20Phase2cAdmin, $t20Phase2c3Admin, $t20Phase2d1Admin, $t20Phase2d2Admin, $t20Phase2d3Admin, $t20Phase2d4Admin, $t20Phase2d4bAdmin, $t20Phase2d4cAdmin, $t20Phase2d5Admin, $t20Phase2e1Admin, $t20Phase3aAdmin, $t20Phase3bAdmin, $t20Phase3cAdmin, $t20Phase3dAdmin, $t20Phase3eAdmin, $t20Phase3fAdmin, $t20Phase3gAdmin, $t20Phase3hAdmin, $t20PhaseP2aAdmin, $t20PhaseP2cAdmin, $t20PhaseP3aAdmin, $t20PhaseP3bAdmin, $t20PhasePDAdmin));
$t20DispatchPhase2c3 = array_values(array_diff($t20DispatchAdmin, $t20AdminActions, $t20Phase2aAdmin, $t20Phase2bAdmin, $t20Phase2cAdmin, $t20Phase2c2Admin, $t20Phase2d1Admin, $t20Phase2d2Admin, $t20Phase2d3Admin, $t20Phase2d4Admin, $t20Phase2d4bAdmin, $t20Phase2d4cAdmin, $t20Phase2d5Admin, $t20Phase2e1Admin, $t20Phase3aAdmin, $t20Phase3bAdmin, $t20Phase3cAdmin, $t20Phase3dAdmin, $t20Phase3eAdmin, $t20Phase3fAdmin, $t20Phase3gAdmin, $t20Phase3hAdmin, $t20PhaseP2aAdmin, $t20PhaseP2cAdmin, $t20PhaseP3aAdmin, $t20PhaseP3bAdmin, $t20PhasePDAdmin));
$t20DispatchPhase2d1 = array_values(array_diff($t20DispatchAdmin, $t20AdminActions, $t20Phase2aAdmin, $t20Phase2bAdmin, $t20Phase2cAdmin, $t20Phase2c2Admin, $t20Phase2c3Admin, $t20Phase2d2Admin, $t20Phase2d3Admin, $t20Phase2d4Admin, $t20Phase2d4bAdmin, $t20Phase2d4cAdmin, $t20Phase2d5Admin, $t20Phase2e1Admin, $t20Phase3aAdmin, $t20Phase3bAdmin, $t20Phase3cAdmin, $t20Phase3dAdmin, $t20Phase3eAdmin, $t20Phase3fAdmin, $t20Phase3gAdmin, $t20Phase3hAdmin, $t20PhaseP2aAdmin, $t20PhaseP2cAdmin, $t20PhaseP3aAdmin, $t20PhaseP3bAdmin, $t20PhasePDAdmin));
$t20DispatchPhase2d2 = array_values(array_diff($t20DispatchAdmin, $t20AdminActions, $t20Phase2aAdmin, $t20Phase2bAdmin, $t20Phase2cAdmin, $t20Phase2c2Admin, $t20Phase2c3Admin, $t20Phase2d1Admin, $t20Phase2d3Admin, $t20Phase2d4Admin, $t20Phase2d4bAdmin, $t20Phase2d4cAdmin, $t20Phase2d5Admin, $t20Phase2e1Admin, $t20Phase3aAdmin, $t20Phase3bAdmin, $t20Phase3cAdmin, $t20Phase3dAdmin, $t20Phase3eAdmin, $t20Phase3fAdmin, $t20Phase3gAdmin, $t20Phase3hAdmin, $t20PhaseP2aAdmin, $t20PhaseP2cAdmin, $t20PhaseP3aAdmin, $t20PhaseP3bAdmin, $t20PhasePDAdmin));
$t20DispatchPhase2d3 = array_values(array_diff($t20DispatchAdmin, $t20AdminActions, $t20Phase2aAdmin, $t20Phase2bAdmin, $t20Phase2cAdmin, $t20Phase2c2Admin, $t20Phase2c3Admin, $t20Phase2d1Admin, $t20Phase2d2Admin, $t20Phase2d4Admin, $t20Phase2d4bAdmin, $t20Phase2d4cAdmin, $t20Phase2d5Admin, $t20Phase2e1Admin, $t20Phase3aAdmin, $t20Phase3bAdmin, $t20Phase3cAdmin, $t20Phase3dAdmin, $t20Phase3eAdmin, $t20Phase3fAdmin, $t20Phase3gAdmin, $t20Phase3hAdmin, $t20PhaseP2aAdmin, $t20PhaseP2cAdmin, $t20PhaseP3aAdmin, $t20PhaseP3bAdmin, $t20PhasePDAdmin));
$t20DispatchPhase2d4 = array_values(array_diff($t20DispatchAdmin, $t20AdminActions, $t20Phase2aAdmin, $t20Phase2bAdmin, $t20Phase2cAdmin, $t20Phase2c2Admin, $t20Phase2c3Admin, $t20Phase2d1Admin, $t20Phase2d2Admin, $t20Phase2d3Admin, $t20Phase2d4bAdmin, $t20Phase2d4cAdmin, $t20Phase2d5Admin, $t20Phase2e1Admin, $t20Phase3aAdmin, $t20Phase3bAdmin, $t20Phase3cAdmin, $t20Phase3dAdmin, $t20Phase3eAdmin, $t20Phase3fAdmin, $t20Phase3gAdmin, $t20Phase3hAdmin, $t20PhaseP2aAdmin, $t20PhaseP2cAdmin, $t20PhaseP3aAdmin, $t20PhaseP3bAdmin, $t20PhasePDAdmin));
$t20DispatchPhase2d4b = array_values(array_diff($t20DispatchAdmin, $t20AdminActions, $t20Phase2aAdmin, $t20Phase2bAdmin, $t20Phase2cAdmin, $t20Phase2c2Admin, $t20Phase2c3Admin, $t20Phase2d1Admin, $t20Phase2d2Admin, $t20Phase2d3Admin, $t20Phase2d4Admin, $t20Phase2d4cAdmin, $t20Phase2d5Admin, $t20Phase2e1Admin, $t20Phase3aAdmin, $t20Phase3bAdmin, $t20Phase3cAdmin, $t20Phase3dAdmin, $t20Phase3eAdmin, $t20Phase3fAdmin, $t20Phase3gAdmin, $t20Phase3hAdmin, $t20PhaseP2aAdmin, $t20PhaseP2cAdmin, $t20PhaseP3aAdmin, $t20PhaseP3bAdmin, $t20PhasePDAdmin));
$t20DispatchPhase2d4c = array_values(array_diff($t20DispatchAdmin, $t20AdminActions, $t20Phase2aAdmin, $t20Phase2bAdmin, $t20Phase2cAdmin, $t20Phase2c2Admin, $t20Phase2c3Admin, $t20Phase2d1Admin, $t20Phase2d2Admin, $t20Phase2d3Admin, $t20Phase2d4Admin, $t20Phase2d4bAdmin, $t20Phase2d5Admin, $t20Phase2e1Admin, $t20Phase3aAdmin, $t20Phase3bAdmin, $t20Phase3cAdmin, $t20Phase3dAdmin, $t20Phase3eAdmin, $t20Phase3fAdmin, $t20Phase3gAdmin, $t20Phase3hAdmin, $t20PhaseP2aAdmin, $t20PhaseP2cAdmin, $t20PhaseP3aAdmin, $t20PhaseP3bAdmin, $t20PhasePDAdmin));
$t20DispatchPhase2d5 = array_values(array_diff($t20DispatchAdmin, $t20AdminActions, $t20Phase2aAdmin, $t20Phase2bAdmin, $t20Phase2cAdmin, $t20Phase2c2Admin, $t20Phase2c3Admin, $t20Phase2d1Admin, $t20Phase2d2Admin, $t20Phase2d3Admin, $t20Phase2d4Admin, $t20Phase2d4bAdmin, $t20Phase2d4cAdmin, $t20Phase2e1Admin, $t20Phase3aAdmin, $t20Phase3bAdmin, $t20Phase3cAdmin, $t20Phase3dAdmin, $t20Phase3eAdmin, $t20Phase3fAdmin, $t20Phase3gAdmin, $t20Phase3hAdmin, $t20PhaseP2aAdmin, $t20PhaseP2cAdmin, $t20PhaseP3aAdmin, $t20PhaseP3bAdmin, $t20PhasePDAdmin));
$t20DispatchPhase2e1 = array_values(array_diff($t20DispatchAdmin, $t20AdminActions, $t20Phase2aAdmin, $t20Phase2bAdmin, $t20Phase2cAdmin, $t20Phase2c2Admin, $t20Phase2c3Admin, $t20Phase2d1Admin, $t20Phase2d2Admin, $t20Phase2d3Admin, $t20Phase2d4Admin, $t20Phase2d4bAdmin, $t20Phase2d4cAdmin, $t20Phase2d5Admin, $t20Phase3aAdmin, $t20Phase3bAdmin, $t20Phase3cAdmin, $t20Phase3dAdmin, $t20Phase3eAdmin, $t20Phase3fAdmin, $t20Phase3gAdmin, $t20Phase3hAdmin, $t20PhaseP2aAdmin, $t20PhaseP2cAdmin, $t20PhaseP3aAdmin, $t20PhaseP3bAdmin, $t20PhasePDAdmin));
$t20DispatchPhase3a = array_values(array_diff($t20DispatchAdmin, $t20AdminActions, $t20Phase2aAdmin, $t20Phase2bAdmin, $t20Phase2cAdmin, $t20Phase2c2Admin, $t20Phase2c3Admin, $t20Phase2d1Admin, $t20Phase2d2Admin, $t20Phase2d3Admin, $t20Phase2d4Admin, $t20Phase2d4bAdmin, $t20Phase2d4cAdmin, $t20Phase2d5Admin, $t20Phase2e1Admin, $t20Phase3bAdmin, $t20Phase3cAdmin, $t20Phase3dAdmin, $t20Phase3eAdmin, $t20Phase3fAdmin, $t20Phase3gAdmin, $t20Phase3hAdmin, $t20PhaseP2aAdmin, $t20PhaseP2cAdmin, $t20PhaseP3aAdmin, $t20PhaseP3bAdmin, $t20PhasePDAdmin));
check('Task20 dispatch admin set equals frozen Phase 1 admin list exactly (28, +FinalFix admin_receipt_refund_held)',
    $t20Sorted($t20DispatchPhase1) === $t20Sorted($t20AdminActions));
check('Task20 dispatch Phase 2A delta matches allow-list exactly',
    $t20Sorted($t20DispatchPhase2a) === $t20Sorted($t20Phase2aAdmin));
check('Task20 dispatch Phase 2B delta matches allow-list exactly',
    $t20Sorted($t20DispatchPhase2b) === $t20Sorted($t20Phase2bAdmin));
check('Task20 dispatch Phase 2C delta matches allow-list exactly',
    $t20Sorted($t20DispatchPhase2c) === $t20Sorted($t20Phase2cAdmin));
check('Task20 dispatch Phase 2C2 delta matches allow-list exactly',
    $t20Sorted($t20DispatchPhase2c2) === $t20Sorted($t20Phase2c2Admin));
check('Task20 dispatch Phase 2C3 delta matches allow-list exactly',
    $t20Sorted($t20DispatchPhase2c3) === $t20Sorted($t20Phase2c3Admin));
check('Task20 dispatch Phase 2D1 delta matches allow-list exactly',
    $t20Sorted($t20DispatchPhase2d1) === $t20Sorted($t20Phase2d1Admin));
check('Task20 dispatch Phase 2D2 delta matches allow-list exactly',
    $t20Sorted($t20DispatchPhase2d2) === $t20Sorted($t20Phase2d2Admin));
check('Task20 dispatch Phase 2D3 delta matches allow-list exactly',
    $t20Sorted($t20DispatchPhase2d3) === $t20Sorted($t20Phase2d3Admin));
check('Task20 dispatch Phase 2D4 delta matches allow-list exactly',
    $t20Sorted($t20DispatchPhase2d4) === $t20Sorted($t20Phase2d4Admin));
check('Task20 dispatch Phase 2D4b delta matches allow-list exactly',
    $t20Sorted($t20DispatchPhase2d4b) === $t20Sorted($t20Phase2d4bAdmin));
check('Task20 dispatch Phase 2D4c delta matches allow-list exactly',
    $t20Sorted($t20DispatchPhase2d4c) === $t20Sorted($t20Phase2d4cAdmin));
check('Task20 dispatch Phase 2D5 delta matches allow-list exactly',
    $t20Sorted($t20DispatchPhase2d5) === $t20Sorted($t20Phase2d5Admin));
check('Task20 dispatch Phase 2E1 delta matches allow-list exactly',
    $t20Sorted($t20DispatchPhase2e1) === $t20Sorted($t20Phase2e1Admin));
check('Task20 dispatch Phase 3A delta matches allow-list exactly',
    $t20Sorted($t20DispatchPhase3a) === $t20Sorted($t20Phase3aAdmin));
$t20DispatchPhase3b = array_values(array_diff($t20DispatchAdmin, $t20AdminActions, $t20Phase2aAdmin, $t20Phase2bAdmin, $t20Phase2cAdmin, $t20Phase2c2Admin, $t20Phase2c3Admin, $t20Phase2d1Admin, $t20Phase2d2Admin, $t20Phase2d3Admin, $t20Phase2d4Admin, $t20Phase2d4bAdmin, $t20Phase2d4cAdmin, $t20Phase2d5Admin, $t20Phase2e1Admin, $t20Phase3aAdmin, $t20Phase3cAdmin, $t20Phase3dAdmin, $t20Phase3eAdmin, $t20Phase3fAdmin, $t20Phase3gAdmin, $t20Phase3hAdmin, $t20PhaseP2aAdmin, $t20PhaseP2cAdmin, $t20PhaseP3aAdmin, $t20PhaseP3bAdmin, $t20PhasePDAdmin));
check('Task20 dispatch Phase 3B delta matches allow-list exactly',
    $t20Sorted($t20DispatchPhase3b) === $t20Sorted($t20Phase3bAdmin));
$t20DispatchPhase3c = array_values(array_diff($t20DispatchAdmin, $t20AdminActions, $t20Phase2aAdmin, $t20Phase2bAdmin, $t20Phase2cAdmin, $t20Phase2c2Admin, $t20Phase2c3Admin, $t20Phase2d1Admin, $t20Phase2d2Admin, $t20Phase2d3Admin, $t20Phase2d4Admin, $t20Phase2d4bAdmin, $t20Phase2d4cAdmin, $t20Phase2d5Admin, $t20Phase2e1Admin, $t20Phase3aAdmin, $t20Phase3bAdmin, $t20Phase3dAdmin, $t20Phase3eAdmin, $t20Phase3fAdmin, $t20Phase3gAdmin, $t20Phase3hAdmin, $t20PhaseP2aAdmin, $t20PhaseP2cAdmin, $t20PhaseP3aAdmin, $t20PhaseP3bAdmin, $t20PhasePDAdmin));
check('Task20 dispatch Phase 3C delta matches allow-list exactly', $t20Sorted($t20DispatchPhase3c) === $t20Sorted($t20Phase3cAdmin));
$t20DispatchPhase3d = array_values(array_diff($t20DispatchAdmin, $t20AdminActions, $t20Phase2aAdmin, $t20Phase2bAdmin, $t20Phase2cAdmin, $t20Phase2c2Admin, $t20Phase2c3Admin, $t20Phase2d1Admin, $t20Phase2d2Admin, $t20Phase2d3Admin, $t20Phase2d4Admin, $t20Phase2d4bAdmin, $t20Phase2d4cAdmin, $t20Phase2d5Admin, $t20Phase2e1Admin, $t20Phase3aAdmin, $t20Phase3bAdmin, $t20Phase3cAdmin, $t20Phase3eAdmin, $t20Phase3fAdmin, $t20Phase3gAdmin, $t20Phase3hAdmin, $t20PhaseP2aAdmin, $t20PhaseP2cAdmin, $t20PhaseP3aAdmin, $t20PhaseP3bAdmin, $t20PhasePDAdmin));
check('Task20 dispatch Phase 3D delta matches allow-list exactly', $t20Sorted($t20DispatchPhase3d) === $t20Sorted($t20Phase3dAdmin));
$t20DispatchPhase3e = array_values(array_diff($t20DispatchAdmin, $t20AdminActions, $t20Phase2aAdmin, $t20Phase2bAdmin, $t20Phase2cAdmin, $t20Phase2c2Admin, $t20Phase2c3Admin, $t20Phase2d1Admin, $t20Phase2d2Admin, $t20Phase2d3Admin, $t20Phase2d4Admin, $t20Phase2d4bAdmin, $t20Phase2d4cAdmin, $t20Phase2d5Admin, $t20Phase2e1Admin, $t20Phase3aAdmin, $t20Phase3bAdmin, $t20Phase3cAdmin, $t20Phase3dAdmin, $t20Phase3fAdmin, $t20Phase3gAdmin, $t20Phase3hAdmin, $t20PhaseP2aAdmin, $t20PhaseP2cAdmin, $t20PhaseP3aAdmin, $t20PhaseP3bAdmin, $t20PhasePDAdmin));
check('Task20 dispatch Phase 3E delta matches allow-list exactly', $t20Sorted($t20DispatchPhase3e) === $t20Sorted($t20Phase3eAdmin));
$t20DispatchPhase3f = array_values(array_diff($t20DispatchAdmin, $t20AdminActions, $t20Phase2aAdmin, $t20Phase2bAdmin, $t20Phase2cAdmin, $t20Phase2c2Admin, $t20Phase2c3Admin, $t20Phase2d1Admin, $t20Phase2d2Admin, $t20Phase2d3Admin, $t20Phase2d4Admin, $t20Phase2d4bAdmin, $t20Phase2d4cAdmin, $t20Phase2d5Admin, $t20Phase2e1Admin, $t20Phase3aAdmin, $t20Phase3bAdmin, $t20Phase3cAdmin, $t20Phase3dAdmin, $t20Phase3eAdmin, $t20Phase3gAdmin, $t20Phase3hAdmin, $t20PhaseP2aAdmin, $t20PhaseP2cAdmin, $t20PhaseP3aAdmin, $t20PhaseP3bAdmin, $t20PhasePDAdmin));
check('Task20 dispatch Phase 3F delta matches allow-list exactly', isset($t20DispatchPhase3f, $t20Phase3fAdmin) && $t20Sorted($t20DispatchPhase3f) === $t20Sorted($t20Phase3fAdmin));
$t20DispatchPhase3g = array_values(array_diff($t20DispatchAdmin, $t20AdminActions, $t20Phase2aAdmin, $t20Phase2bAdmin, $t20Phase2cAdmin, $t20Phase2c2Admin, $t20Phase2c3Admin, $t20Phase2d1Admin, $t20Phase2d2Admin, $t20Phase2d3Admin, $t20Phase2d4Admin, $t20Phase2d4bAdmin, $t20Phase2d4cAdmin, $t20Phase2d5Admin, $t20Phase2e1Admin, $t20Phase3aAdmin, $t20Phase3bAdmin, $t20Phase3cAdmin, $t20Phase3dAdmin, $t20Phase3eAdmin, $t20Phase3fAdmin, $t20Phase3hAdmin, $t20PhaseP2aAdmin, $t20PhaseP2cAdmin, $t20PhaseP3aAdmin, $t20PhaseP3bAdmin, $t20PhasePDAdmin));
check('Task20 dispatch Phase 3G delta matches allow-list exactly', isset($t20DispatchPhase3g, $t20Phase3gAdmin) && $t20Sorted($t20DispatchPhase3g) === $t20Sorted($t20Phase3gAdmin));
check('Task20 MINIAPP_PUBLIC_ACTIONS contains no Phase 1 action',
    $t20PublicSrc !== '' && strpos($t20PublicSrc, 'admin_') === false && strpos($t20PublicSrc, 'delete_service') === false);
foreach ($t20AllPhase1Actions as $t20Action) {
    $t20Handler = 'mini_' . $t20Action;
    check("Task20 {$t20Action} dispatch-registered and absent from MINIAPP_PUBLIC_ACTIONS",
        strpos($t20DispatchSrc, "'{$t20Action}' => {$t20Handler}(\$data, \$method)") !== false
        && strpos($t20PublicSrc, "'{$t20Action}'") === false);
}
$t20IdempotencyActual = [];
$t20SupplementalActual = [];
foreach ($t20AllPhase1Actions as $t20Action) {
    $t20HandlerSrc = $t20SliceFor('mini_' . $t20Action);
    if (strpos($t20HandlerSrc, 'mini_idempotency_claim($pdo,') !== false && strpos($t20HandlerSrc, "'idempotency_key_required'") !== false) {
        $t20IdempotencyActual[] = $t20Action;
    }
    if (strpos($t20HandlerSrc, 'logApiRequest($headers,') !== false) {
        $t20SupplementalActual[] = $t20Action;
    }
    if ($t20Action === 'delete_service') {
        // Round 1: probe the verbatim POST-check string, not bare '$method'
        // (whose first hit is the signature param and would always pass).
        $t20DeletePostPos = strpos($t20HandlerSrc, 'if ($method !== "POST")');
        $t20DeleteKeyPos = strpos($t20HandlerSrc, 'mini_idempotency_key($data)');
        check('Task20 delete_service POST-first, empty-key 422 before claim',
            $t20HandlerSrc !== ''
            && $t20DeletePostPos !== false && $t20DeleteKeyPos !== false && $t20DeletePostPos < $t20DeleteKeyPos
            && strpos($t20HandlerSrc, "'idempotency_key_required'") !== false
            && strpos($t20HandlerSrc, "'idempotency_key_required'") < strpos($t20HandlerSrc, 'mini_idempotency_claim'));
        continue;
    }
    $t20IsRead = in_array($t20Action, $t20ReadActions, true);
    $t20MethodOk = $t20IsRead
        ? (strpos($t20HandlerSrc, '$method !== "GET"') !== false || strpos($t20HandlerSrc, "\$method !== 'GET'") !== false)
        : (strpos($t20HandlerSrc, "\$method !== 'POST'") !== false || strpos($t20HandlerSrc, '$method !== "POST"') !== false);
    // Round 1: position the verbatim method-check string (body), not bare
    // '$method' (signature param at offset ~51-63, always < ctx — vacuous).
    $t20MethodPos = strpos($t20HandlerSrc, $t20IsRead ? "if (\$method !== 'GET')" : "if (\$method !== 'POST')");
    if ($t20MethodPos === false) {
        $t20MethodPos = strpos($t20HandlerSrc, $t20IsRead ? 'if ($method !== "GET")' : 'if ($method !== "POST")');
    }
    $t20CtxPos = strpos($t20HandlerSrc, 'mini_admin_context()');
    $t20NotAdminPos = strpos($t20HandlerSrc, "'not_admin'");
    $t20Code402Pos = strpos($t20HandlerSrc, '402');
    $t20BlockedPos = strpos($t20HandlerSrc, "'user blocked'");
    check("Task20 {$t20Action} RF1/RF2 gate order method -> mini_admin_context 403 not_admin -> fresh-blocked 402",
        $t20HandlerSrc !== '' && $t20MethodOk
        && $t20MethodPos !== false && $t20CtxPos !== false && $t20NotAdminPos !== false && $t20Code402Pos !== false && $t20BlockedPos !== false
        && $t20MethodPos < $t20CtxPos && $t20CtxPos < $t20NotAdminPos && $t20NotAdminPos < $t20Code402Pos && $t20Code402Pos < $t20BlockedPos
        && strpos($t20HandlerSrc, 'http_response_code(403)') !== false);
    if (!$t20IsRead) {
        $t20StorePositions = [];
        $t20StoreOffset = 0;
        while (($t20StoreAt = strpos($t20HandlerSrc, 'mini_idempotency_store($pdo,', $t20StoreOffset)) !== false) {
            $t20StorePositions[] = $t20StoreAt;
            $t20StoreOffset = $t20StoreAt + 1;
        }
        $t20EchoPositions = [];
        $t20EchoOffset = 0;
        while (($t20EchoAt = strpos($t20HandlerSrc, 'echo $responseJson;', $t20EchoOffset)) !== false) {
            $t20EchoPositions[] = $t20EchoAt;
            $t20EchoOffset = $t20EchoAt + 1;
        }
        $t20Paired = count($t20StorePositions) > 0 && count($t20StorePositions) === count($t20EchoPositions);
        if ($t20Paired) {
            foreach ($t20StorePositions as $t20Index => $t20StoreAt) {
                if ($t20StoreAt >= $t20EchoPositions[$t20Index]) {
                    $t20Paired = false;
                }
            }
        }
        check("Task20 {$t20Action} M7 empty-key 422 before claim, store paired before each success echo",
            $t20BlockedPos !== false && strpos($t20HandlerSrc, 'mini_idempotency_key($data)') !== false && $t20BlockedPos < strpos($t20HandlerSrc, 'mini_idempotency_key($data)')
            && strpos($t20HandlerSrc, "'idempotency_key_required'") !== false && strpos($t20HandlerSrc, "'idempotency_key_required'") < strpos($t20HandlerSrc, 'mini_idempotency_claim')
            && strpos($t20HandlerSrc, "'{$t20Action}', \$idemKey") !== false
            && $t20Paired);
    }
}
check('Task20 idempotency-required set equals R10 ruled POST set exactly (18 admin mutations + delete_service, no reads)',
    $t20Sorted($t20IdempotencyActual) === $t20Sorted($t20IdempotencyRequired));
check('Task20 supplemental logApiRequest audit set equals R10 ruled list exactly (12 admin handlers)',
    $t20Sorted($t20SupplementalActual) === $t20Sorted($t20SupplementalAudit));
foreach (['mini_admin_user_summary', 'mini_admin_user_detail_dto', 'mini_admin_receipt_summary', 'mini_admin_balance_log_item', 'mini_admin_service_summary', 'mini_admin_service_detail_dto', 'mini_admin_remove_request_summary'] as $t20Builder) {
    $t20BuilderSrc = $t20SliceFor($t20Builder);
    $t20BannedPresent = false;
    foreach (["'token'", "'token_expires_at'", "'url_panel'", "'password_panel'", "'bot_token'", "'webhook_secret'", "'bottype'", "'password'"] as $t20BannedKey) {
        if (strpos($t20BuilderSrc, $t20BannedKey) !== false) {
            $t20BannedPresent = true;
        }
    }
    check("Task20 {$t20Builder} DTO banned-key absence (RF5)",
        $t20BuilderSrc !== '' && !$t20BannedPresent && strpos($t20BuilderSrc, 'SELECT *') === false);
}
$t20PanelSettings20 = src($root . '/panel/settings.php');
$t20T1DefsSrc = between($t20PanelSettings20, '$miniappFeatureDefinitions = [', '];');
$t20T1Keys = [];
if (preg_match_all("/'([a-z_]+)'\\s*=>\\s*\\['default'/", $t20T1DefsSrc, $t20T1Matches)) {
    $t20T1Keys = $t20T1Matches[1];
}
$t20DefaultsInner20 = between($t20SliceFor('mini_feature_defaults'), 'return [', '];');
$t20DefaultKeys = [];
if (preg_match_all("/'([a-z_]+)'\\s*=>/", $t20DefaultsInner20, $t20DefaultMatches)) {
    $t20DefaultKeys = $t20DefaultMatches[1];
}
$t20SettingsHandler20 = between($t20PanelSettings20, "'save_miniapp_features'", "'save_cleanup'");
check('Task20 T1 allow-list keys are a subset of mini_feature_status defaults keys',
    $t20T1Keys !== [] && $t20DefaultKeys !== [] && array_diff($t20T1Keys, $t20DefaultKeys) === []
    && in_array('delete_service', $t20T1Keys, true));
check('Task20 settings writer uses prepared UPDATE setting SET miniapp_features and per-key isset loop, never generic update()',
    $t20SettingsHandler20 !== ''
    && strpos($t20SettingsHandler20, '$features[$key] = isset($_POST[$key]);') !== false
    && strpos($t20SettingsHandler20, 'UPDATE setting SET miniapp_features = ?') !== false
    && strpos($t20PanelSettings20, 'update("setting", "miniapp_features"') === false
    && strpos($t20PanelSettings20, "update('setting', 'miniapp_features'") === false);
$t20AdminSettingWriter = false;
foreach ($t20AdminActions as $t20Action) {
    $t20HandlerSrc = $t20SliceFor('mini_' . $t20Action);
    if (strpos($t20HandlerSrc, 'update("setting"') !== false || strpos($t20HandlerSrc, "update('setting'") !== false) {
        $t20AdminSettingWriter = true;
    }
}
check('Task20 admin_* handlers contain no generic update("setting" writer', !$t20AdminSettingWriter);
$t20AdminActionsTs20 = src($root . '/app-src/src/lib/admin-actions.ts');
$t20QueriesTs20 = src($root . '/app-src/src/lib/queries.ts');
$t20ServiceActionsTs20 = src($root . '/app-src/src/lib/service-actions.ts');
$t20FrontendMutations = [];
if (preg_match_all("/'(admin_[a-z_]+)'/", $t20AdminActionsTs20, $t20FrontendMutationMatches)) {
    $t20FrontendMutations = $t20FrontendMutationMatches[1];
}
$t20FrontendReads = [];
if (preg_match_all("/'(admin_[a-z_]+)'/", $t20QueriesTs20, $t20FrontendReadMatches)) {
    $t20FrontendReads = $t20FrontendReadMatches[1];
}
// Phase 2A/2B/2C frontend literals land in later tasks; split the parity checks
// into explicit Phase 1, Phase 2A, Phase 2B, and Phase 2C lists so no set can
// drift or hide stray literals.
$t20Phase2aFrontendReads = ['admin_products_list', 'admin_product_detail', 'admin_categories_list', 'admin_giftcodes_list', 'admin_giftcodes_detail', 'admin_discounts_list', 'admin_discounts_detail', 'admin_tickets_list', 'admin_ticket_detail'];
$t20Phase2aFrontendMutations = ['admin_product_create', 'admin_product_update', 'admin_product_delete', 'admin_product_toggle', 'admin_products_group_price', 'admin_category_create', 'admin_category_update', 'admin_category_delete', 'admin_giftcodes_create', 'admin_giftcodes_delete', 'admin_discounts_create', 'admin_discounts_update', 'admin_discounts_delete', 'admin_ticket_reply', 'admin_ticket_close'];
$t20Phase2bFrontendReads = ['admin_settings_get', 'admin_bot_texts_get', 'admin_articles_list', 'admin_article_detail', 'admin_app_buttons_list', 'admin_channels_list'];
$t20Phase2bFrontendMutations = ['admin_settings_set', 'admin_bot_texts_set', 'admin_article_create', 'admin_article_update', 'admin_article_delete', 'admin_app_button_create', 'admin_app_button_update', 'admin_app_button_delete', 'admin_channel_create', 'admin_channel_delete', 'admin_report_channel_set'];
$t20Phase2cFrontendReads = ['admin_accounts_list', 'admin_shop_settings_get', 'admin_deposit_settings_get'];
$t20Phase2cFrontendMutations = ['admin_account_create', 'admin_account_update', 'admin_account_delete', 'admin_shop_settings_set', 'admin_deposit_settings_set'];
$t20Phase2c2FrontendReads = ['admin_card_settings_get'];
$t20Phase2c2FrontendMutations = ['admin_card_add', 'admin_card_delete', 'admin_card_settings_set', 'admin_card_showcard_set', 'admin_user_card_visibility', 'admin_user_card_visibility_batch'];
$t20Phase2c3FrontendReads = ['admin_test_limits_get', 'admin_change_location_limits_get', 'admin_rewards_settings_get'];
$t20Phase2c3FrontendMutations = ['admin_test_limits_set', 'admin_user_test_limit', 'admin_change_location_limits_set', 'admin_user_location_limit_reset', 'admin_rewards_settings_set'];
$t20Phase2d1FrontendReads = ['admin_smart_rules_list', 'admin_smart_rule_detail', 'admin_departments_list'];
$t20Phase2d1FrontendMutations = ['admin_smart_rule_create', 'admin_smart_rule_toggle', 'admin_smart_rule_run', 'admin_smart_rule_delete', 'admin_department_create', 'admin_department_delete'];
$t20Phase2d2FrontendReads = ['admin_broadcast_meta', 'admin_broadcast_status'];
$t20Phase2d2FrontendMutations = ['admin_broadcast_preview', 'admin_broadcast_send', 'admin_broadcast_cancel', 'admin_smart_cancel'];
$t20Phase2d3FrontendReads = ['admin_users_mass_balance_meta'];
$t20Phase2d3FrontendMutations = ['admin_user_channel_exempt', 'admin_users_mass_balance', 'admin_receipt_delete'];
$t20Phase2d4FrontendReads = ['admin_import_requests'];
$t20Phase2d4FrontendMutations = ['admin_import_decide'];
$t20Phase2d4bFrontendReads = ['admin_manual_configs_list'];
$t20Phase2d4bFrontendMutations = ['admin_manual_config_add', 'admin_manual_config_delete', 'admin_manual_config_update'];
$t20Phase2d4cFrontendReads = ['admin_manual_order_meta'];
$t20Phase2d4cFrontendMutations = ['admin_manual_order_create'];
$t20Phase2d5FrontendReads = ['admin_user_transfer_preview'];
$t20Phase2d5FrontendMutations = ['admin_user_transfer'];
$t20Phase2e1FrontendReads = ['admin_panels_list'];
$t20Phase2e1FrontendMutations = ['admin_panel_username_method_set'];
$t20Phase3aFrontendMutations = ['admin_export_create'];
$t20Phase3bFrontendReads = ['admin_cron_status'];
$t20Phase3bFrontendMutations = ['admin_cron_fix', 'admin_cron_times_set'];
$t20Phase3cFrontendReads = ['admin_panel_credentials_get'];
$t20Phase3cFrontendMutations = ['admin_panel_credentials_set'];
$t20Phase3dFrontendReads = ['admin_gateway_credentials_get'];
$t20Phase3dFrontendMutations = ['admin_gateway_credentials_set'];
$t20Phase3eFrontendReads = ['admin_agent_credentials_get'];
$t20Phase3eFrontendMutations = ['admin_agent_credentials_set'];
$t20Phase3fFrontendReads = ['admin_keyboard_get'];
$t20Phase3fFrontendMutations = ['admin_keyboard_set'];
$t20Phase3gFrontendReads = ['admin_panel_migrate_status'];
$t20Phase3gFrontendMutations = ['admin_panel_migrate_single', 'admin_panel_migrate_bulk_dry_run', 'admin_panel_migrate_bulk_run', 'admin_panel_migrate_bulk_retry'];
$t20PhaseP2aFrontendReads = ['admin_advanced_settings_get'];
$t20PhaseP2aFrontendMutations = ['admin_advanced_settings_set'];
$t20PhaseP2cFrontendReads = ['admin_receipt_media'];
$t20PhaseP3aAdmin = ['admin_agents_list', 'admin_agent_detail', 'admin_agent_update', 'admin_agent_sale_limits_set', 'admin_agent_role_set', 'admin_agent_requests_list', 'admin_agent_request_decide'];
$t20PhaseP3aFrontendReads = ['admin_agents_list', 'admin_agent_detail', 'admin_agent_requests_list'];
$t20PhaseP3aFrontendMutations = ['admin_agent_update', 'admin_agent_sale_limits_set', 'admin_agent_role_set', 'admin_agent_request_decide'];
// The panel detail sheet reads admin_panel_detail by id and the inbound
// catalogue by name; both are real GET literals in queries.ts.
$t20PhaseP3bFrontendReads = ['admin_panel_detail', 'admin_panel_inbounds_get'];
$t20PhaseP3bFrontendMutations = ['admin_panel_create', 'admin_panel_update', 'admin_panel_delete', 'admin_panel_inbounds_clear'];
// Task 7 adds the delete-options preflight read and the two keyed delete paths.
$t20PhasePDFrontendReads = ['admin_panel_delete_options'];
$t20PhasePDFrontendMutations = ['admin_panel_backup_delete', 'admin_panel_migrate_live'];
$t20FrontendPhase1Mutations = array_values(array_diff($t20FrontendMutations, $t20Phase2aFrontendMutations, $t20Phase2bFrontendMutations, $t20Phase2cFrontendMutations, $t20Phase2c2FrontendMutations, $t20Phase2c3FrontendMutations, $t20Phase2d1FrontendMutations, $t20Phase2d2FrontendMutations, $t20Phase2d3FrontendMutations, $t20Phase2d4FrontendMutations, $t20Phase2d4bFrontendMutations, $t20Phase2d4cFrontendMutations, $t20Phase2d5FrontendMutations, $t20Phase2e1FrontendMutations, $t20Phase3aFrontendMutations, $t20Phase3bFrontendMutations, $t20Phase3cFrontendMutations, $t20Phase3dFrontendMutations, $t20Phase3eFrontendMutations, $t20Phase3fFrontendMutations, $t20Phase3gFrontendMutations, $t20PhaseP2aFrontendMutations, $t20PhaseP3aFrontendMutations, $t20PhaseP3bFrontendMutations, $t20PhasePDFrontendMutations));
$t20FrontendPhase1Reads = array_values(array_diff($t20FrontendReads, $t20Phase2aFrontendReads, $t20Phase2bFrontendReads, $t20Phase2cFrontendReads, $t20Phase2c2FrontendReads, $t20Phase2c3FrontendReads, $t20Phase2d1FrontendReads, $t20Phase2d2FrontendReads, $t20Phase2d3FrontendReads, $t20Phase2d4FrontendReads, $t20Phase2d4bFrontendReads, $t20Phase2d4cFrontendReads, $t20Phase2d5FrontendReads, $t20Phase2e1FrontendReads, $t20Phase3bFrontendReads, $t20Phase3cFrontendReads, $t20Phase3dFrontendReads, $t20Phase3eFrontendReads, $t20Phase3fFrontendReads, $t20Phase3gFrontendReads, $t20PhaseP2aFrontendReads, $t20PhaseP2cFrontendReads, $t20PhaseP3aFrontendReads, $t20PhaseP3bFrontendReads, $t20PhasePDFrontendReads));
check('Task20 frontend parity: admin-actions.ts Phase 1 literals equal dispatch POST mutation set exactly',
    $t20Sorted($t20FrontendPhase1Mutations) === $t20Sorted($t20MutationActions)
    && $t20Sorted(array_values(array_intersect($t20FrontendMutations, $t20Phase2aAdmin))) === $t20Sorted($t20Phase2aFrontendMutations));
check('Task20 frontend parity: queries.ts Phase 1 literals equal dispatch GET read set exactly',
    $t20Sorted($t20FrontendPhase1Reads) === $t20Sorted($t20ReadActions)
    && $t20Sorted(array_values(array_intersect($t20FrontendReads, $t20Phase2aAdmin))) === $t20Sorted($t20Phase2aFrontendReads));
check('Task20 frontend parity: admin-actions.ts Phase 2B literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendMutations, $t20Phase2bAdmin))) === $t20Sorted($t20Phase2bFrontendMutations));
check('Task20 frontend parity: queries.ts Phase 2B literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendReads, $t20Phase2bAdmin))) === $t20Sorted($t20Phase2bFrontendReads));
check('Task20 frontend parity: admin-actions.ts Phase 2C literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendMutations, $t20Phase2cAdmin))) === $t20Sorted($t20Phase2cFrontendMutations));
check('Task20 frontend parity: queries.ts Phase 2C literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendReads, $t20Phase2cAdmin))) === $t20Sorted($t20Phase2cFrontendReads));
check('Task20 frontend parity: admin-actions.ts Phase 2C2 literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendMutations, $t20Phase2c2Admin))) === $t20Sorted($t20Phase2c2FrontendMutations));
check('Task20 frontend parity: queries.ts Phase 2C2 literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendReads, $t20Phase2c2Admin))) === $t20Sorted($t20Phase2c2FrontendReads));
check('Task20 frontend parity: admin-actions.ts Phase 2C3 literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendMutations, $t20Phase2c3Admin))) === $t20Sorted($t20Phase2c3FrontendMutations));
check('Task20 frontend parity: queries.ts Phase 2C3 literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendReads, $t20Phase2c3Admin))) === $t20Sorted($t20Phase2c3FrontendReads));
check('Task20 frontend parity Phase P2c reads',
    $t20Sorted(array_values(array_intersect($t20FrontendReads, $t20PhaseP2cAdmin))) === $t20Sorted($t20PhaseP2cFrontendReads));
check('Task20 frontend parity: queries.ts Phase 2D1 literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendReads, $t20Phase2d1Admin))) === $t20Sorted($t20Phase2d1FrontendReads));
check('Task20 frontend parity: queries.ts Phase 2D2 literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendReads, $t20Phase2d2Admin))) === $t20Sorted($t20Phase2d2FrontendReads));
check('Task20 frontend parity: queries.ts Phase 2D3 literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendReads, $t20Phase2d3Admin))) === $t20Sorted($t20Phase2d3FrontendReads));
check('Task20 frontend parity: queries.ts Phase 2D4 literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendReads, $t20Phase2d4Admin))) === $t20Sorted($t20Phase2d4FrontendReads));
check('Task20 frontend parity: queries.ts Phase 2D4b literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendReads, $t20Phase2d4bAdmin))) === $t20Sorted($t20Phase2d4bFrontendReads));
check('Task20 frontend parity: queries.ts Phase 2D4c literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendReads, $t20Phase2d4cAdmin))) === $t20Sorted($t20Phase2d4cFrontendReads));
check('Task20 frontend parity: queries.ts Phase 2D5 literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendReads, $t20Phase2d5Admin))) === $t20Sorted($t20Phase2d5FrontendReads));
check('Task20 frontend parity: queries.ts Phase 2E1 literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendReads, $t20Phase2e1Admin))) === $t20Sorted($t20Phase2e1FrontendReads));
check('Task20 frontend parity: admin-actions.ts Phase 2E1 literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendMutations, $t20Phase2e1Admin))) === $t20Sorted($t20Phase2e1FrontendMutations));
check('Task20 frontend parity: admin-actions.ts Phase 3A literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendMutations, $t20Phase3aAdmin))) === $t20Sorted($t20Phase3aFrontendMutations));
check('Task20 frontend parity: admin-actions.ts Phase 3B literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendMutations, $t20Phase3bAdmin))) === $t20Sorted($t20Phase3bFrontendMutations));
check('Task20 frontend parity: queries.ts Phase 3B literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendReads, $t20Phase3bAdmin))) === $t20Sorted($t20Phase3bFrontendReads));
check('Task20 frontend parity: admin-actions.ts Phase 3C literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendMutations, $t20Phase3cAdmin))) === $t20Sorted($t20Phase3cFrontendMutations));
check('Task20 frontend parity: queries.ts Phase 3C literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendReads, $t20Phase3cAdmin))) === $t20Sorted($t20Phase3cFrontendReads));
check('Task20 frontend parity: admin-actions.ts Phase 3D literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendMutations, $t20Phase3dAdmin))) === $t20Sorted($t20Phase3dFrontendMutations));
check('Task20 frontend parity: queries.ts Phase 3D literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendReads, $t20Phase3dAdmin))) === $t20Sorted($t20Phase3dFrontendReads));
check('Task20 frontend parity: admin-actions.ts Phase 3E literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendMutations, $t20Phase3eAdmin))) === $t20Sorted($t20Phase3eFrontendMutations));
check('Task20 frontend parity: queries.ts Phase 3E literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendReads, $t20Phase3eAdmin))) === $t20Sorted($t20Phase3eFrontendReads));
check('Task20 frontend parity: admin-actions.ts Phase 3F literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendMutations, $t20Phase3fAdmin))) === $t20Sorted($t20Phase3fFrontendMutations));
check('Task20 frontend parity: queries.ts Phase 3F literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendReads, $t20Phase3fAdmin))) === $t20Sorted($t20Phase3fFrontendReads));
check('Task20 frontend parity: admin-actions.ts Phase 2D5 literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendMutations, $t20Phase2d5Admin))) === $t20Sorted($t20Phase2d5FrontendMutations));
check('Task20 frontend parity: admin-actions.ts Phase 2D4c literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendMutations, $t20Phase2d4cAdmin))) === $t20Sorted($t20Phase2d4cFrontendMutations));
check('Task20 frontend parity: admin-actions.ts Phase 2D4b literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendMutations, $t20Phase2d4bAdmin))) === $t20Sorted($t20Phase2d4bFrontendMutations));
check('Task20 frontend parity: admin-actions.ts Phase 2D4 literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendMutations, $t20Phase2d4Admin))) === $t20Sorted($t20Phase2d4FrontendMutations));
check('Task20 frontend parity: admin-actions.ts Phase 2D3 literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendMutations, $t20Phase2d3Admin))) === $t20Sorted($t20Phase2d3FrontendMutations));
check('Task20 frontend parity: admin-actions.ts Phase 2D2 literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendMutations, $t20Phase2d2Admin))) === $t20Sorted($t20Phase2d2FrontendMutations));
check('Task20 frontend parity: admin-actions.ts Phase 2D1 literals match allow-list exactly',
    $t20Sorted(array_values(array_intersect($t20FrontendMutations, $t20Phase2d1Admin))) === $t20Sorted($t20Phase2d1FrontendMutations));
$t20FrontendPhase1Union = array_values(array_intersect(array_merge($t20FrontendMutations, $t20FrontendReads), $t20AdminActions));
$t20FrontendPhase2aUnion = array_values(array_intersect(array_merge($t20FrontendMutations, $t20FrontendReads), $t20Phase2aAdmin));
check('Task20 frontend parity: admin-actions + queries union equals frozen Phase 1 admin set, delete_service once in service-actions.ts',
    $t20Sorted($t20FrontendPhase1Union) === $t20Sorted($t20AdminActions)
    && $t20Sorted($t20FrontendPhase2aUnion) === $t20Sorted(array_merge($t20Phase2aFrontendMutations, $t20Phase2aFrontendReads))
    && substr_count($t20ServiceActionsTs20, "'delete_service'") === 1);

// --- Plan 2 Task 3: bot delete confirm + hardened removal ---
$botConfirmSrc = between($index, "preg_match('/rmvconf-(\\w+)/'", "preg_match('/removeauto-(\\w+)/'");
$botRemoveEntrySrc = between($index, "} elseif (preg_match('/removeauto-(\\w+)/'", "} elseif (preg_match('/config_(\\w+)/'");
check('P2T3 removeauto entry only shows the confirm', $botRemoveEntrySrc !== '' && strpos($botRemoveEntrySrc, 'RemoveUser(') === false);
check('P2T3 removeauto entry builds rmvconf callback', strpos($botRemoveEntrySrc, "'rmvconf-' . \$id_invoice") !== false);
check('P2T3 removeauto entry answers the callback', strpos($botRemoveEntrySrc, "telegram('answerCallbackQuery'") !== false);
check('P2T3 rmvconf answers every alert exit', substr_count($botConfirmSrc, "telegram('answerCallbackQuery'") >= 8);
foreach (['deleteServiceAlready', 'deleteServicePanelFailed', 'deleteServiceShared', 'deleteServiceCheckFailed', 'deleteServicePendingRequest', 'deleteServiceUnpaid'] as $p2BotKey) {
    check('P2T3 rmvconf uses ' . $p2BotKey, strpos($botConfirmSrc, $p2BotKey) !== false);
}
check('P2T3 rmvconf re-checks normalized invoice status',
    strpos($botConfirmSrc, 'strtolower(trim((string) ($nameloc[\'Status\'] ?? \'\')))') !== false);
check('P2T3 rmvconf refuses while a cancel request waits',
    strpos($botConfirmSrc, "cancel_service") !== false && strpos($botConfirmSrc, "status = 'waiting'") !== false);
check('P2T3 rmvconf checks siblings before the panel', ($p2SibPos = strpos($botConfirmSrc, 'liveSiblingInvoiceCount(')) !== false && $p2SibPos < strpos($botConfirmSrc, 'RemoveUser('));
check('P2T3 rmvconf uses the shared panel outcome', strpos($botConfirmSrc, 'panelRemovalOutcome(') !== false);
check('P2T3 rmvconf CAS update excludes removed statuses',
    strpos($botConfirmSrc, "UPDATE invoice SET Status='removebyuser' WHERE id_invoice=? AND id_user=? AND (Status IS NULL OR LOWER(Status) NOT IN ('removebyuser','removebyadmin'))") !== false);
check('P2T3 rmvconf CAS rowCount decides the report', strpos($botConfirmSrc, 'rowCount()') !== false);
check('P2T3 rmvconf is panel-first and reports only after the CAS',
    ($p2BotRemovePos = strpos($botConfirmSrc, 'RemoveUser(')) !== false
    && ($p2BotCasPos = strpos($botConfirmSrc, "UPDATE invoice SET Status='removebyuser'")) !== false
    && ($p2BotReportPos = strpos($botConfirmSrc, 'Channel_Report')) !== false
    && $p2BotRemovePos < $p2BotCasPos && $p2BotCasPos < $p2BotReportPos);
check('P2T3 rmvconf keeps the channel report', strpos($botConfirmSrc, 'Channel_Report') !== false && strpos($botConfirmSrc, 'userDeletedService') !== false);
check('P2T3 old unconditional status write is gone', strpos($botConfirmSrc, "update('invoice', 'status', 'removebyuser'") === false);
foreach (['fa', 'en', 'ru', 'zh'] as $p2LangFile) {
    $p2LangSrc = src($root . '/lang/' . $p2LangFile . '.php');
    foreach (['deleteServiceConfirm', 'deleteServiceYes', 'deleteServiceAlready', 'deleteServicePanelFailed', 'deleteServiceShared', 'deleteServiceCheckFailed', 'deleteServicePendingRequest', 'deleteServiceUnpaid'] as $p2LangKey) {
        check('P2T3 ' . $p2LangFile . ' defines ' . $p2LangKey, strpos($p2LangSrc, "'" . $p2LangKey . "' =>") !== false);
    }
}

// --- Plan 2 Task 4: bot delete entry on the active keyboard ---
$activeKeyboardSrc = between($index, '$pendingCancelRequest = select(', '        $keyboardsetting = json_encode($keyboardsetting);');
check('P2T4 active keyboard has the delete row', strpos($activeKeyboardSrc, "'deleteservice' => array(") !== false);
check('P2T4 delete row callback is exactly removeauto-', strpos($activeKeyboardSrc, "'callback_data' => 'removeauto-'") !== false && strpos($activeKeyboardSrc, "'removeauto-' . \$username") === false);
check('P2T4 delete row is hidden while a cancel request waits',
    strpos($activeKeyboardSrc, 'cancel_service') !== false
    && strpos($activeKeyboardSrc, "unset(\$keyboarddate['deleteservice'])") !== false);
check('P2T4 hide rule only counts a waiting request', strpos($activeKeyboardSrc, "status = 'waiting'") !== false);
$testServiceUnsetSrc = between($index, "if (\$nameloc['name_product'] == \$textbotlang['common']['labels']['testService1']) {", "if (\$marzban['type'] == \"ibsng\"");
check('P2T4 test services keep direct delete', strpos($testServiceUnsetSrc, 'deleteservice') === false);
check('P2T4 backserviecstatus off does not hide direct delete', strpos(between($index, 'if ($statusremoveserveice == "off")', 'if ($statusshowconfig'), 'deleteservice') === false);

// --- Plan 2 Task 5: lib/autoextend extraction ---
$libAutoextend = src($root . '/lib/autoextend.php');
$cronAutoextendSrc = src($root . '/cronbot/autoextend.php');
check('P2T5 lib/autoextend defines the retry constants', strpos($libAutoextend, 'const AUTOEXTEND_MAX_RETRIES = 2;') !== false && strpos($libAutoextend, 'const AUTOEXTEND_DEFAULT_RETRIES = 1;') !== false);
check('P2T5 retry constants are not duplicated', substr_count($libAutoextend, 'const AUTOEXTEND_MAX_RETRIES') === 1 && strpos($cronAutoextendSrc, 'const AUTOEXTEND_MAX_RETRIES') === false && strpos($functions, 'const AUTOEXTEND_MAX_RETRIES') === false);
check('P2T5 retry limit lives only in lib', strpos($libAutoextend, 'function autoExtendRetryLimit(') !== false && strpos($cronAutoextendSrc, 'function autoExtendRetryLimit(') === false);
check('P2T5 function.php requires lib', preg_match('~require_once __DIR__ \. \'/lib/autoextend\.php\';~', $functions) === 1);
check('P2T5 cron requires lib before the test-mode return', ($p2CronReq = strpos($cronAutoextendSrc, "lib/autoextend.php")) !== false && $p2CronReq < strpos($cronAutoextendSrc, "if (defined('AUTOEXTEND_TEST_MODE'))"));
check('P2T5 custom price moved out of cron', strpos($cronAutoextendSrc, 'function autoExtendCustomPrice(') === false && strpos($libAutoextend, 'function autoExtendCustomPriceFromPanel(') !== false);

// --- Plan 2 Task 6: single-source auto-renew helpers + bot refactor ---
check('P2T6 saveAutoExtendSpec defined once', substr_count($functions, 'function saveAutoExtendSpec(') === 1);
check('P2T6 unsupported reason defined once', substr_count($functions, 'function autoExtendUnsupportedReason(') === 1);
check('P2T6 custom-volume detector defined once', substr_count($functions, 'function autoExtendCustomVolumeService(') === 1);
check('P2T6 forced-removal guard defined once', substr_count($functions, 'function autoRenewBlocksForcedRemoval(') === 1);
// R-04: narrowed to the wizard slices; the autoextoff branch (out of Task 6
// scope) keeps its direct auto_extend_spec writes.
$p2t6WizardHandlerSrc = between($index, "preg_match('/^autoextend_(\\w+)/'", "preg_match('/^autoextoff_(\\w+)/'");
$p2t6WizardFlowSrc = between($index, '} elseif ($user[\'step\'] == "autoext_volume") {', '} elseif ($user[\'step\'] == "gettimecustomvolomforextend") {');
check('P2T6 spec is written only through saveAutoExtendSpec in the bot wizard',
    $p2t6WizardHandlerSrc !== '' && $p2t6WizardFlowSrc !== ''
    && strpos($p2t6WizardHandlerSrc . $p2t6WizardFlowSrc, "update(\"invoice\", \"auto_extend_spec\"") === false
    && strpos($p2t6WizardHandlerSrc . $p2t6WizardFlowSrc, "update('invoice', 'auto_extend_spec'") === false);
check('P2T6 finalize uses the shared writer', strpos(between($functions, 'function finalizeAutoExtendSpec', 'function resetAutoExtendRetryBudget'), 'saveAutoExtendSpec(') !== false);
check('P2T6 bot unsupported check uses the shared reason', strpos(between($index, '} elseif (preg_match(\'/^autoextend_(\\w+)/\'', '} elseif (preg_match(\'/^autoexttime_'), 'autoExtendUnsupportedReason(') !== false);
check('P2T6 bot plan price uses the shared formula', substr_count($index, 'autoExtendEffectivePrice(') >= 3);
check('P2T6 bot inline discount blocks are gone from the wizard',
    strpos(between($index, "preg_match('/^autoexttime_(\\d+)_(\\w+)/'", "preg_match('/^autoextprice_([01])_(\\w+)/'"), '($planPriceValue * intval($user[\'pricediscount\'])) / 100') === false
    && strpos(between($index, "preg_match('/^autoextprod_(\\w+)_(\\w+)/'", "preg_match('/^autoextprice_([01])_(\\w+)/'"), '($specPrice * intval($user[\'pricediscount\'])) / 100') === false);

// --- Plan 2 Task 7: auto_renew feature flag ---
check('P2T7 auto_renew default false', strpos(between($miniapp, 'function mini_feature_defaults', 'function mini_feature_values'), "'auto_renew' => false") !== false);
check('P2T7 auto_renew seed false', strpos(src($root . '/db/tables/setting.php'), "'auto_renew' => false") !== false);
check('P2T7 panel defines auto_renew', strpos(src($root . '/panel/settings.php'), "'auto_renew' => ['default' => false") !== false);

// --- Plan 2 Task 8: mini_service auto-renew DTO ---
$autoRenewDtoSrc = between($miniapp, 'function mini_auto_renew_dto', 'function mini_service');
$serviceFnSrc = between($miniapp, 'function mini_service', 'function mini_user_info');
$servicePayloadSrc = between($serviceFnSrc, "'obj' => array(", "'service_output' => \$config");
check('P2T8 DTO signature is explicit', strpos($miniapp, 'function mini_auto_renew_dto(array $invoice, ?array $panel, array $usercheck, string $userId, array $features, array $labels = []): array') !== false);
check('P2T8 DTO never reads the user id from globals or $data', strpos($autoRenewDtoSrc, 'global $usercheck') === false && strpos($autoRenewDtoSrc, "\$data['user_id']") === false);
foreach (['flag', 'eligible', 'reason', 'enabled', 'mode', 'custom_volume', 'volume_gb', 'days', 'product_id', 'product_name', 'price', 'renew_at_any_price', 'retries', 'attempts', 'last_attempt_at', 'max_retries', 'default_retries'] as $p2DtoKey) {
    check('P2T8 DTO emits ' . $p2DtoKey, strpos($autoRenewDtoSrc, "'" . $p2DtoKey . "' =>") !== false);
}
check('P2T8 DTO has no secret fields', strpos($autoRenewDtoSrc, "'token'") === false && strpos($autoRenewDtoSrc, "'url_panel'") === false && strpos($autoRenewDtoSrc, "'password_panel'") === false);
check('P2T8 DTO reason enum excludes panel_missing/status',
    strpos($autoRenewDtoSrc, "in_array(\$reason, ['unsupported_type', 'extend_off', 'test_service'], true)") !== false);
check('P2T8 DTO mode follows the cron resolution order',
    strpos($autoRenewDtoSrc, 'code_product') !== false
    && strpos($autoRenewDtoSrc, "isset(\$spec['volume'])") !== false
    && strpos($autoRenewDtoSrc, '$mode = ') !== false);
check('P2T8 DTO custom_volume uses the shared detector', strpos($autoRenewDtoSrc, 'autoExtendCustomVolumeService(') !== false);
check('P2T8 DTO retries use the shared limit', strpos($autoRenewDtoSrc, 'autoExtendRetryLimit($invoice)') !== false);
check('P2T8 service payload exposes panel_id and auto_renew', strpos($servicePayloadSrc, "'panel_id' =>") !== false && strpos($servicePayloadSrc, "'auto_renew' => mini_auto_renew_dto(") !== false);

// --- Plan 2 Task 9: auto-renew actions ---
$previewSrc = between($miniapp, 'function mini_auto_extend_preview', 'function mini_auto_extend_set');
$setSrc = between($miniapp, 'function mini_auto_extend_set', 'function mini_auto_extend_off');
$offSrc = between($miniapp, 'function mini_auto_extend_off', 'function mini_service_toggle');
$resolveSrc = between($miniapp, 'function mini_auto_extend_resolve', 'function mini_auto_extend_preview');
foreach (['auto_extend_preview' => 'mini_auto_extend_preview', 'auto_extend_set' => 'mini_auto_extend_set', 'auto_extend_off' => 'mini_auto_extend_off'] as $p2Action => $p2Fn) {
    check('P2T9 ' . $p2Action . ' dispatch registered', strpos($miniapp, "'" . $p2Action . "' => " . $p2Fn . '($data, $method)') !== false);
    check('P2T9 ' . $p2Action . ' absent from MINIAPP_PUBLIC_ACTIONS', strpos(between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];'), $p2Action) === false);
}
check('P2T9 preview is GET-only', strpos($previewSrc, '$method !== "GET"') !== false);
check('P2T9 set and off are POST-only', strpos($setSrc, '$method !== "POST"') !== false && strpos($offSrc, '$method !== "POST"') !== false);
check('P2T9 preview/set require the flag', strpos($previewSrc, 'feature_disabled') !== false && strpos($setSrc, 'feature_disabled') !== false);
// R-05: off builds the returned DTO, so mini_feature_values() is allowed;
// only the flag gate (and the panel 404) must be absent.
check('P2T9 off has no flag gate', strpos($offSrc, 'feature_disabled') === false);
check('P2T9 off has no panel check', strpos($offSrc, 'Panel Not Found') === false);
check('P2T9 off writes the five bot-parity/technical columns',
    substr_count($offSrc, 'update("invoice"') === 5
    && strpos($offSrc, '"auto_extend"') !== false
    && strpos($offSrc, '"auto_extend_spec"') !== false
    && strpos($offSrc, '"auto_extend_attempts"') !== false
    && strpos($offSrc, '"auto_extend_tech_started_at"') !== false
    && strpos($offSrc, '"auto_extend_next_retry_at"') !== false
    && strpos($offSrc, "clearSelectCache('invoice')") !== false);
check('P2T9 off pins id_invoice and ownership', strpos($offSrc, 'mini_owns_service(') !== false && strpos($offSrc, "['id_invoice']") !== false);
check('P2T9 off supports the optional idempotency replay', strpos($offSrc, 'mini_idempotency_claim(') !== false && strpos($offSrc, 'mini_idempotency_store(') !== false);
check('P2T9 preview writes nothing', strpos($previewSrc, 'saveAutoExtendSpec(') === false && strpos($previewSrc, 'mini_idempotency_store(') === false && strpos($previewSrc, 'update(') === false);
check('P2T9 preview ignores policy fields', strpos($previewSrc, "\$data['renew_at_any_price']") === false && strpos($previewSrc, "\$data['retries']") === false);
check('P2T9 resolver normalizes status and uses the renew allow-list', strpos($resolveSrc, 'strtolower(trim(') !== false && strpos($resolveSrc, "['active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold']") !== false);
check('P2T9 resolver checks panel visibility', strpos($resolveSrc, 'mini_panel_visible(') !== false);
check('P2T9 resolver uses the shared unsupported reason', strpos($resolveSrc, 'autoExtendUnsupportedReason(') !== false);
check('P2T9 resolver product filters match the cron', strpos($resolveSrc, "one_buy_status != '1'") !== false && strpos($resolveSrc, "status_product != 'disable'") !== false && strpos($resolveSrc, "Location = '/all'") !== false && strpos($resolveSrc, "agent = 'all'") !== false);
check('P2T9 resolver months is a filter only', strpos($resolveSrc, "Service_time") !== false && strpos($resolveSrc, "mini_scalar_int(\$data, 'months')") !== false && strpos($resolveSrc, "'months' =>") === false);
check('P2T9 set writes the spec through saveAutoExtendSpec only',
    strpos($setSrc, 'saveAutoExtendSpec(') !== false
    && substr_count($miniapp, 'update("invoice", "auto_extend_spec"') === 1
    && strpos($offSrc, 'update("invoice", "auto_extend_spec"') !== false);
check('P2T9 resolver prices via the shared helper', strpos($resolveSrc, 'autoExtendEffectivePrice(') !== false && strpos($resolveSrc, 'autoExtendCustomPriceFromPanel(') !== false);
check('P2T9 set requires a boolean price policy', strpos($setSrc, 'is_bool(') !== false && strpos($setSrc, 'renew_at_any_price') !== false);
// sanitize_recursive() (function.php:5177-5178) turns JSON integers into
// strings, so the old is_int($retries) gate could never pass. The handler must
// accept the canonical digit strings {0,1,2} (or real ints) and cast to int.
check('P2T9 sanitizer stringifies JSON integers', filter_var(1, FILTER_SANITIZE_NUMBER_INT) === '1' && is_int(filter_var(1, FILTER_SANITIZE_NUMBER_INT)) === false);
check('P2T9 set retries accepts canonical strings and casts them',
    strpos($setSrc, 'ctype_digit($retriesRaw)') !== false
    && strpos($setSrc, "['0', '1', '2']") !== false
    && strpos($setSrc, 'in_array($retriesRaw, [0, 1, 2], true)') !== false
    && strpos($setSrc, '(int) $retriesRaw') !== false
    && strpos($setSrc, 'is_int($retries)') === false);
check('P2T9 set sufficient uses the same rounded price', strpos($setSrc, "\$price = (int) round(\$resolved['price']);") !== false && strpos($setSrc, '$balance >= $price') !== false && strpos($setSrc, "\$balance >= \$resolved['price']") === false);
check('P2T9 set re-read failure falls back to the saved spec', strpos($setSrc, '$fresh === []') !== false && strpos($setSrc, "'auto_extend' => '1'") !== false && strpos($setSrc, "'auto_extend_spec' => json_encode(") !== false);
check('P2T9 both plan branches build one spec shape', substr_count($resolveSrc, "'code_product' =>") === 1 && strpos($resolveSrc, "'volume' => (int) \$row['Volume_constraint']") !== false && strpos($resolveSrc, "'days' => (int) \$row['Service_time']") !== false);
check('P2T9 set writes through saveAutoExtendSpec and returns the set envelope', strpos($setSrc, 'saveAutoExtendSpec(') !== false && strpos($setSrc, "'sufficient' =>") !== false);
check('P2T9 set claims an optional idempotency key', strpos($setSrc, 'mini_idempotency_claim(') !== false && strpos($setSrc, 'mini_idempotency_store(') !== false);

// --- Plan 2 Task 10: frontend auto-renew lib (types, queries, actions, i18n) ---
$p2t10Types = src($root . '/app-src/src/lib/types.ts');
$p2t10Queries = src($root . '/app-src/src/lib/queries.ts');
$p2t10Actions = src($root . '/app-src/src/lib/service-actions.ts');
$p2t10I18n = src($root . '/app-src/src/lib/i18n.tsx');
// Each TS name must exist: the DTO, its enums and the spec/preview/set shapes.
foreach (['AutoRenewMode', 'AutoRenewReason', 'AutoRenewState', 'AutoRenewSpec', 'AutoRenewPreview', 'AutoRenewSetResult'] as $p2t10TypeName) {
    check('P2T10 types.ts declares ' . $p2t10TypeName, strpos($p2t10Types, $p2t10TypeName) !== false);
}
// The service detail carries the panel id and the 17-field DTO; the flag is
// on FeatureStatus so screens can gate the setup controls.
$p2t10ServiceDetail = between($p2t10Types, 'export interface ServiceDetail', 'export interface FeatureStatus');
$p2t10FeatureStatus = between($p2t10Types, 'export interface FeatureStatus', 'export interface ChannelCheck');
check('P2T10 ServiceDetail carries auto_renew', strpos($p2t10ServiceDetail, 'auto_renew: AutoRenewState') !== false);
check('P2T10 ServiceDetail carries panel_id', strpos($p2t10ServiceDetail, 'panel_id: string') !== false);
check('P2T10 FeatureStatus carries auto_renew', strpos($p2t10FeatureStatus, 'auto_renew: boolean') !== false);
// One call site per action in service-actions.ts (no duplicated literals).
foreach (['auto_extend_preview', 'auto_extend_set', 'auto_extend_off'] as $p2t10ActionName) {
    check(
        'P2T10 service-actions.ts calls ' . $p2t10ActionName . ' exactly once',
        substr_count($p2t10Actions, "'" . $p2t10ActionName . "'") === 1
    );
}
check('P2T10 set uses a persistent idempotency key', strpos($p2t10Actions, "persistentIdempotencyKey('auto-renew-set'") !== false);
check('P2T10 off uses a persistent idempotency key', strpos($p2t10Actions, "persistentIdempotencyKey('auto-renew-off'") !== false);
check('P2T10 queries.ts exposes useAutoRenewPreview', strpos($p2t10Queries, 'useAutoRenewPreview') !== false);
check('P2T10 queries.ts has the auto_renew_preview query key', strpos($p2t10Queries, "'auto_renew_preview'") !== false);
// The shipped dictionaries are exactly {fa, en} (R-10: Task 12 adds none), so
// every key must appear exactly twice: once per dictionary.
check(
    'P2T10 i18n ships exactly the fa and en dictionaries',
    strpos($p2t10I18n, 'const dictionaries: Record<Lang, Record<TranslationKey, string>> = { fa, en }') !== false
);
$p2t10I18nKeys = [
    'service.autoRenewTitle',
    'service.autoRenewCurrentSpec',
    'service.autoRenewRetries',
    'service.autoRenewWallet',
    'service.autoRenewShortWallet',
    'service.autoRenewOff',
    'service.autoRenewOnToast',
    'service.autoRenewOffToast',
    'service.autoRenewSheetTitle',
    'service.autoRenewStepSpec',
    'service.autoRenewStepPolicy',
    'service.autoRenewStepConfirm',
    'service.autoRenewTabVolume',
    'service.autoRenewTabPlans',
    'service.autoRenewVolume',
    'service.autoRenewDays',
    'service.autoRenewBounds',
    'service.autoRenewMonths',
    'service.autoRenewPriceNow',
    'service.autoRenewAnyPrice',
    'service.autoRenewAnyPriceHint',
    'service.autoRenewRetryBudget',
    'service.autoRenewBack',
    'service.autoRenewNext',
    'service.autoRenewCancel',
    'service.autoRenewEnable',
    'service.autoRenewConfirmLine',
    'service.autoRenewPolicyLine',
    'service.autoRenewRetriesLine',
    'service.autoRenewChargeNote',
];
foreach ($p2t10I18nKeys as $p2t10I18nKey) {
    check(
        'P2T10 i18n key ' . $p2t10I18nKey . ' appears in fa and en only',
        substr_count($p2t10I18n, "'" . $p2t10I18nKey . "'") === 2
    );
}

// --- Plan 2 Task 11: auto-renew setup sheet (3 steps) ---
$p2t11SheetPath = $root . '/app-src/src/components/service/auto-renew-sheet.tsx';
$p2t11Sheet = src($p2t11SheetPath);
check('P2T11 sheet file exists', file_exists($p2t11SheetPath));
check(
    'P2T11 sheet exports AutoRenewSheet with the brief props',
    strpos($p2t11Sheet, 'export function AutoRenewSheet(') !== false
    && strpos($p2t11Sheet, 'initial: AutoRenewState') !== false
    && strpos($p2t11Sheet, 'onSaved: (state: AutoRenewState) => void') !== false
);
check('P2T11 sheet wires the Task 10 preview hook', strpos($p2t11Sheet, 'useAutoRenewPreview(') !== false);
// BC16: preview runs when step 2 is entered (and refetches on spec edits via
// the spec key), so the hook is gated on the step.
check('P2T11 preview is enabled by entering step 2', strpos($p2t11Sheet, 'useAutoRenewPreview(username, idInvoice, spec, step === 2)') !== false);
check('P2T11 sheet models the three steps', strpos($p2t11Sheet, 'useState<1 | 2 | 3>(1)') !== false);
// BC3/BC16: a non-custom-volume service hides the volume tab; it can only be
// selected when the DTO says custom_volume.
check(
    'P2T11 volume tab is gated by custom_volume',
    substr_count($p2t11Sheet, 'initial.custom_volume') >= 2
);
check(
    'P2T11 sheet reuses the plans and custom-price reads',
    strpos($p2t11Sheet, 'usePlans(panelId') !== false
    && strpos($p2t11Sheet, 'useCustomPrice(panelId') !== false
);
check(
    'P2T11 custom bounds render the panel limits',
    strpos($p2t11Sheet, "t('service.autoRenewBounds'") !== false
    && strpos($p2t11Sheet, 'traffic_min') !== false
    && strpos($p2t11Sheet, 'traffic_max') !== false
    && strpos($p2t11Sheet, 'time_min') !== false
    && strpos($p2t11Sheet, 'time_max') !== false
);
// A plan row is a filter + product id: the request is always months mode,
// never the product mode (§B.5, BC10).
check(
    'P2T11 plan rows produce the months spec',
    strpos($p2t11Sheet, "mode: 'months'") !== false
    && strpos($p2t11Sheet, 'plan.time_days') !== false
    && strpos($p2t11Sheet, 'plan.id') !== false
    && strpos($p2t11Sheet, "mode: 'product'") === false
);
check(
    'P2T11 header names the sheet and each step',
    strpos($p2t11Sheet, "t('service.autoRenewSheetTitle')") !== false
    && strpos($p2t11Sheet, "t('service.autoRenewStepSpec')") !== false
    && strpos($p2t11Sheet, "t('service.autoRenewStepPolicy')") !== false
    && strpos($p2t11Sheet, "t('service.autoRenewStepConfirm')") !== false
);
// BC16: a preview failure is inline text; the only imperative close is the
// saved handler, so an error can never dismiss the sheet.
check(
    'P2T11 preview errors render inline',
    strpos($p2t11Sheet, 'apiErrorMessage(preview.error, t)') !== false
);
check(
    'P2T11 only the saved handler closes the sheet',
    substr_count($p2t11Sheet, 'onClose()') === 1
    && strpos($p2t11Sheet, 'onClose()') > strpos($p2t11Sheet, 'onSuccess:')
);
check(
    'P2T11 setAutoRenew is triggered from the confirm step only',
    substr_count($p2t11Sheet, 'setAutoRenew(') === 1
    && substr_count($p2t11Sheet, 'enable.mutate(') === 1
    && strpos($p2t11Sheet, 'enable.mutate(') > strpos($p2t11Sheet, 'step === 3')
);
check(
    'P2T11 retries prefill from the DTO and offer 0/1/2',
    strpos($p2t11Sheet, 'initial.default_retries') !== false
    && strpos($p2t11Sheet, 'initial.retries') !== false
    && strpos($p2t11Sheet, '[0, 1, 2]') !== false
);
// R-14: the policy defaults to "renew at any price" only when no stored spec
// exists; an enabled service is prefilled with its saved choice.
check(
    'P2T11 price policy prefill reconciles default true with the DTO',
    strpos($p2t11Sheet, 'initial.enabled ? initial.renew_at_any_price : true') !== false
);
// The wallet warning is informational: sufficiency must never disable Next or
// Enable (spec §B.4 wallet policy, bot parity).
check(
    'P2T11 short wallet warns without disabling Next/Enable',
    strpos($p2t11Sheet, 'sufficient === false') !== false
    && strpos($p2t11Sheet, "t('service.autoRenewShortWallet')") !== false
    && preg_match('/disabled=\{[^}]*sufficient/', $p2t11Sheet) === 0
);

// --- Plan 2 Task 12: service-detail auto-renew card + switch/summary/off flow ---
$p2t12CardPath = $root . '/app-src/src/components/service/auto-renew-card.tsx';
$p2t12Card = src($p2t12CardPath);
$p2t12Detail = src($root . '/app-src/src/screens/service-detail.tsx');
check('P2T12 card file exists', file_exists($p2t12CardPath));
check(
    'P2T12 card exports AutoRenewCard with the brief props',
    strpos($p2t12Card, 'export function AutoRenewCard(') !== false
    && strpos($p2t12Card, 'state: AutoRenewState') !== false
    && strpos($p2t12Card, 'balance: number') !== false
    && strpos($p2t12Card, 'offPending: boolean') !== false
    && strpos($p2t12Card, 'onEnable: () => void') !== false
    && strpos($p2t12Card, 'onEdit: () => void') !== false
    && strpos($p2t12Card, 'onDisable: () => void') !== false
);
// BC8: the card renders whenever the DTO says enabled (even with the flag
// off) or when setup is allowed; Off stays reachable for an enabled service.
check(
    'P2T12 screen gate renders enabled-any-flag or flag-and-eligible',
    strpos($p2t12Detail, 'data.auto_renew?.enabled || (data.auto_renew?.flag && data.auto_renew?.eligible)') !== false
);
check('P2T12 screen loads the wallet for the card', strpos($p2t12Detail, 'useUserInfo(ready)') !== false);
// BC16: the switch never writes the on direction - it opens the setup sheet;
// the off direction calls the off mutation immediately (bot parity).
check(
    'P2T12 switch opens the sheet when checked and disables when unchecked',
    preg_match('/onCheckedChange=\{\(next\) => \{.*?if \(next\) onEnable\(\).*?else onDisable\(\)/s', $p2t12Card) === 1
);
// BC16/BC8: the summary row is the only edit entry and exists only when the
// flag is on and the service is eligible.
check(
    'P2T12 summary row opens the sheet only when flag and eligible',
    strpos($p2t12Card, 'const canSetup = state.flag && state.eligible') !== false
    && preg_match('/\{canSetup \? \(\s*<button\b[^>]*onClick=\{onEdit\}/s', $p2t12Card) === 1
);
// BC8: with the flag off (or an ineligible service) the card exposes only an
// Off control and no setup entry.
check(
    'P2T12 card exposes only Off without setup',
    preg_match("/\\) : \\(\\s*<Button\\b[^>]*onClick=\\{onDisable\\}[^>]*>\\s*\\{t\\('service\\.autoRenewOff'\\)\\}/s", $p2t12Card) === 1
);
$p2t12Off = between($p2t12Detail, 'const autoRenewOff = useMutation({', 'const report = useMutation({');
check(
    'P2T12 off mutation calls disableAutoRenew with the invoice fallback',
    strpos($p2t12Off, 'disableAutoRenew(username, autoRenewInvoiceId)') !== false
);
check(
    'P2T12 off mutation toasts and invalidates service + user info',
    strpos($p2t12Off, "t('service.autoRenewOffToast')") !== false
    && strpos($p2t12Off, 'queryKeys.service(username)') !== false
    && strpos($p2t12Off, 'queryKeys.userInfo') !== false
    && strpos($p2t12Off, 'showError') !== false
);
// Ruling (Task 12 hand-off): the sheet initializes state once, so it is
// conditionally mounted (unmounted while closed): every reopen starts at step 1
// from the fresh DTO and a closed sheet runs no queries.
check(
    'P2T12 sheet is mounted only while open with panel id and DTO prefill',
    substr_count($p2t12Detail, '<AutoRenewSheet') === 1
    && preg_match('/autoRenewOpen && data \? \(\s*<AutoRenewSheet\b.*?panelId=\{data\.panel_id\}.*?initial=\{data\.auto_renew\}/s', $p2t12Detail) === 1
);
check(
    'P2T12 saved state updates the service query, toasts and invalidates the wallet',
    strpos($p2t12Detail, "t('service.autoRenewOnToast')") !== false
    && strpos($p2t12Detail, 'auto_renew: state') !== false
    && strpos($p2t12Detail, 'queryKeys.userInfo') !== false
);

// --- Fix batch E: auto-renew key lifecycle, month filter, owner pins ---
check('E1 set intent is shared by key creation and clearing',
    strpos($p2t10Actions, 'autoRenewSetIntent(') !== false
    && strpos($p2t10Actions, "persistentIdempotencyKey('auto-renew-set', autoRenewSetIntent(") !== false);
check('E1 off intent is shared by key creation and clearing',
    strpos($p2t10Actions, 'autoRenewOffIntent(') !== false
    && strpos($p2t10Actions, "persistentIdempotencyKey('auto-renew-off', autoRenewOffIntent(") !== false);
check('E1 set success clears its persistent key',
    strpos($p2t11Sheet, "clearIdempotencyKey('auto-renew-set', autoRenewSetIntent(") !== false);
check('E1 off success clears its persistent key',
    strpos($p2t12Off, "clearIdempotencyKey('auto-renew-off', autoRenewOffIntent(") !== false);
$p2t12Saved = between($p2t12Detail, 'onSaved={(state) => {', 'void queryClient.invalidateQueries({ queryKey: queryKeys.userInfo })');
check('E1 set success invalidates the service query (B.5)',
    $p2t12Saved !== ''
    && strpos($p2t12Saved, 'invalidateQueries({ queryKey: queryKeys.service(username) })') !== false);
check('E3 month chips label plan duration as days, not months',
    strpos($p2t11Sheet, "{formatNumber(month, lang)} {t('plans.daysUnit')}") !== false
    && strpos($p2t11Sheet, "{formatNumber(month, lang)} {t('service.autoRenewMonths')}") === false);
check('E3 stored month filter only applies while a chip matches',
    strpos($p2t11Sheet, 'const activeMonthFilter = monthFilter > 0 && monthOptions.includes(monthFilter) ? monthFilter : 0') !== false
    && strpos($p2t11Sheet, 'aria-pressed={activeMonthFilter === month}') !== false
    && strpos($p2t11Sheet, 'plan.time_days === activeMonthFilter') !== false);
check('E3 off with a missing panel row is ineligible with a filtered reason',
    strpos($offSrc, "if (!is_array(\$panelRow) || \$panelRow === []) {") !== false
    && strpos($offSrc, "\$dto['eligible'] = false;") !== false);
check('E3 off writes are owner-pinned', substr_count($offSrc, '"id_user", $userId') === 5);
$saveSpecSrc = between($functions, 'function saveAutoExtendSpec', 'function autoExtendUnsupportedReason');
check('E3 saveAutoExtendSpec writes are owner-pinned (six incl. technical)',
    $saveSpecSrc !== '' && substr_count($saveSpecSrc, '"id_user", $ownerId') === 6);
check('E3 shared update() appends the owner predicate',
    strpos($functions, 'function update($table, $field, $newValue, $whereField = null, $whereValue = null, $ownerField = null, $ownerValue = null)') !== false
    && strpos($functions, 'WHERE $whereField = ? AND $ownerField = ?') !== false);
$p2ExtStatusKeyboard = between($index, '$textinfo = sprintf($textbotlang[\'users\'][\'status\'][\'infoDetailed\']', '$keyboardsetting = json_encode($keyboardsetting);');
check('E3 expired-status keyboard hides delete while a waiting cancel request exists',
    $p2ExtStatusKeyboard !== ''
    && strpos($p2ExtStatusKeyboard, "status = 'waiting'") !== false
    && strpos($p2ExtStatusKeyboard, "unset(\$keyboardsetting['inline_keyboard'][1][0])") !== false);

// --- Plan 2 Task 13: admin service detail read-only auto-renew section ---
// The admin DTO is a separate allow-list from the user-facing one: it must
// expose the stored auto-renew state without any panel secret.
$p2t13AdminDto = between($miniapp, 'function mini_admin_service_detail_dto', 'function mini_admin_services_list');
$p2t13AdminDetailSrc = between($miniapp, 'function mini_admin_service_detail(', 'function mini_admin_service_extend');
check('P2T13 admin detail DTO builds the auto_extend allow-list', strpos($p2t13AdminDto, "\$dto['auto_extend'] = [") !== false);
foreach (['enabled', 'volume_gb', 'days', 'product_id', 'product_name', 'price', 'renew_at_any_price', 'retries', 'attempts', 'last_attempt_at'] as $p2t13Field) {
    check('P2T13 DTO emits ' . $p2t13Field, strpos($p2t13AdminDto, "'" . $p2t13Field . "' =>") !== false);
}
check('P2T13 DTO retries use the shared limit', strpos($p2t13AdminDto, 'autoExtendRetryLimit(') !== false);
check('P2T13 DTO has no secret fields', strpos($p2t13AdminDto, "'token'") === false && strpos($p2t13AdminDto, "'url_panel'") === false && strpos($p2t13AdminDto, "'password_panel'") === false);
// R-08: the detail SELECT must carry the auto-extend columns or the DTO
// would always read defaults and the section would be disabled/empty.
$p2t13Select = between($p2t13AdminDetailSrc, 'SELECT ', ' FROM invoice');
foreach (['auto_extend,', 'auto_extend_spec', 'auto_extend_retries', 'auto_extend_attempts', 'auto_extend_last_attempt'] as $p2t13Column) {
    check('P2T13 admin detail SELECT reads ' . rtrim($p2t13Column, ','), $p2t13Select !== '' && strpos($p2t13Select, $p2t13Column) !== false);
}
$p2t13Types = src($root . '/app-src/src/lib/types.ts');
$p2t13DetailType = between($p2t13Types, 'export interface AdminServiceDetail', 'export interface AdminRemoveRequestSummary');
check('P2T13 AdminServiceDetail carries auto_extend', strpos($p2t13DetailType, 'auto_extend:') !== false);
$p2t13Component = src($root . '/app-src/src/components/admin/admin-service-detail.tsx');
check('P2T13 admin detail renders the auto_extend section', strpos($p2t13Component, 'detail.data.auto_extend') !== false && strpos($p2t13Component, 'Badge') !== false);
// The shipped dictionaries are exactly {fa, en}: every admin key appears
// exactly twice, once per dictionary.
$p2t13I18n = src($root . '/app-src/src/lib/i18n.tsx');
$p2t13I18nKeys = [
    'admin.autoRenewTitle',
    'admin.autoRenewEnabled',
    'admin.autoRenewDisabled',
    'admin.autoRenewSpec',
    'admin.autoRenewVolume',
    'admin.autoRenewDays',
    'admin.autoRenewProduct',
    'admin.autoRenewPrice',
    'admin.autoRenewPricePolicy',
    'admin.autoRenewAnyPrice',
    'admin.autoRenewCurrentPriceOnly',
    'admin.autoRenewRetries',
    'admin.autoRenewAttempts',
    'admin.autoRenewLastAttempt',
];
foreach ($p2t13I18nKeys as $p2t13I18nKey) {
    check(
        'P2T13 i18n key ' . $p2t13I18nKey . ' appears in fa and en only',
        substr_count($p2t13I18n, "'" . $p2t13I18nKey . "'") === 2
    );
}

// --- Card checkout: close the miniapp and land in the receipt chat ---
// The backend already arms the receipt step and sends the guide before it
// answers a card order, so the frontend must notify the user and then close
// the mini app. The close helper is feature-detected and never uses
// return_back (Telegram 7.6+ only) or auto-opens a browser window; the caller
// decides the fallback.
$telegramSrc = src($root . '/app-src/src/lib/telegram.ts');
$closeAppSrc = between($telegramSrc, 'export function closeApp', 'export function onResume');
check('card close helper is exported', $closeAppSrc !== '');
check(
    'card close helper feature-detects WebApp.close',
    strpos($closeAppSrc, 'typeof') !== false
    && strpos($closeAppSrc, "'function'") !== false
    && strpos($closeAppSrc, 'close()') !== false
);
check('card close helper never requests return_back', strpos($telegramSrc, 'return_back') === false);
check('card close helper opens no browser window', strpos($closeAppSrc, 'window.open') === false);

$cardSheetSrc = src($root . '/app-src/src/components/buy/card-checkout-sheet.tsx');
$cardSuccessSrc = between($cardSheetSrc, 'onSuccess: (data) =>', 'onError: () =>');
$cardToastPos = strpos($cardSuccessSrc, 'toast.success(');
$cardClosePos = strpos($cardSuccessSrc, 'closeApp()');
check(
    'card sheet imports the close helper',
    strpos($cardSheetSrc, 'closeApp') !== false
    && strpos($cardSheetSrc, "from '../../lib/telegram'") !== false
);
check(
    'card success toasts the next step before closing',
    $cardToastPos !== false && $cardClosePos !== false && $cardToastPos < $cardClosePos
);
check(
    'card success closes only the card-details branch',
    $cardClosePos !== false
    && substr_count($cardSuccessSrc, 'closeApp()') === 1
    && strpos($cardSuccessSrc, "data.kind === 'wallet'") !== false
    && $cardClosePos > strpos($cardSuccessSrc, "data.kind === 'wallet'")
);
check('card success keeps the reopened sheet state', strpos($cardSuccessSrc, 'setResult(data.card)') !== false);
check(
    'card success falls back to the bot receipt link when close is unavailable',
    $cardClosePos !== false
    && strpos($cardSuccessSrc, 'openTelegramLink(') !== false
    && strpos($cardSuccessSrc, 'data.card.receipt_url') !== false
    && strpos($cardSuccessSrc, 'openTelegramLink(') > $cardClosePos
);

$i18nCard = src($root . '/app-src/src/lib/i18n.tsx');
check(
    'card order-created toast key is translated in fa and en',
    substr_count($i18nCard, "'checkout.cardOrderCreated'") === 2
);

// The receipt link must stay a bare t.me URL: a ?start deep link would reset
// the receipt step the backend just armed.
$receiptLinkLine = '';
foreach (explode("\n", $purchaseSrc) as $purchaseLine) {
    if (strpos($purchaseLine, "'receipt_url'") !== false) {
        $receiptLinkLine = $purchaseLine;
        break;
    }
}
check(
    'card receipt link stays a bare t.me URL',
    $receiptLinkLine !== ''
    && strpos($receiptLinkLine, 'https://t.me/') !== false
    && strpos($receiptLinkLine, '?start') === false
);

// --- Wallet top-up: the receipt button must also leave the mini app ---
// Same contract as the card checkout: the backend armed the receipt step and
// sent the guide, so tapping "send receipt" toasts, closes the mini app and
// falls back to the bot chat link (never a ?start deep link).
$topUpSheetSrc = src($root . '/app-src/src/components/buy/top-up-sheet.tsx');
$topUpReceiptSrc = between($topUpSheetSrc, 'const sendReceipt', 'return (');
check(
    'top-up sheet imports the close helper',
    strpos($topUpSheetSrc, 'closeApp') !== false
    && strpos($topUpSheetSrc, "from '../../lib/telegram'") !== false
);
$topUpToastPos = strpos($topUpReceiptSrc, 'toast.success(');
$topUpClosePos = strpos($topUpReceiptSrc, 'closeApp()');
check(
    'top-up receipt toasts the next step before closing',
    $topUpToastPos !== false && $topUpClosePos !== false && $topUpToastPos < $topUpClosePos
);
check(
    'top-up receipt falls back to the bot receipt link when close is unavailable',
    $topUpClosePos !== false
    && strpos($topUpReceiptSrc, 'openTelegramLink(') !== false
    && strpos($topUpReceiptSrc, 'receipt_url') !== false
    && strpos($topUpReceiptSrc, 'openTelegramLink(') > $topUpClosePos
    && strpos($topUpReceiptSrc, '?start') === false
);
check(
    'top-up receipt button uses the closing handler',
    strpos($topUpSheetSrc, 'onClick={sendReceipt}') !== false
    && strpos($topUpSheetSrc, 'onClick={() => openTelegramLink(result.receipt_url!)}') === false
);
check(
    'top-up receipt toast key is translated in fa and en',
    substr_count($i18nCard, "'topup.receiptToast'") === 2
);

// --- Plan 2 Task 14: cron safety ---
$notifSrc = src($root . '/cronbot/NoticationsService.php');
$cronAutoextendSrc = src($root . '/cronbot/autoextend.php');
$finishSrc = between($cronAutoextendSrc, 'function autoExtendFinishRenewal', 'function autoExtendResolveProduct');
$chargeSrc = between($cronAutoextendSrc, '$product = autoExtendResolveProduct', 'autoExtendMaybeRechargeHint');
check('P2T14 time removal guards auto-renew first',
    preg_match('/private function shouldRemoveService\([^)]*\)\s*\{\s*if \(autoRenewBlocksForcedRemoval\(\$invoice\)\) \{\s*return;/', $notifSrc) === 1);
check('P2T14 volume removal guards auto-renew first',
    preg_match('/private function shouldRemoveServiceـvolume\([^)]*\)\s*\{\s*if \(autoRenewBlocksForcedRemoval\(\$invoice\)\) \{\s*return;/', $notifSrc) === 1);
check('P2T14 finish renewal writes the guarded active status',
    strpos($finishSrc, "UPDATE invoice SET Status='active' WHERE id_invoice=? AND (Status IS NULL OR LOWER(Status) NOT IN ('removebyuser','removebyadmin'))") !== false
    && strpos($finishSrc, "clearSelectCache('invoice')") !== false);
check('P2T14 charge uses the shared effective price',
    strpos($chargeSrc, 'autoExtendEffectivePrice(') !== false && strpos($chargeSrc, 'applyGlobalSale($price)') === false);

// --- Fix batch A/B: orphaned-service delete, pending cancel guard, stable panel errors ---
$fixFunctions = src($root . '/function.php');
$fixMiniapp = src($root . '/api/miniapp.php');
$fixPendingHelper = between($fixFunctions, 'function livePendingCancelRequestCount', 'function cubepayFeeValue');
check('FIXAB pending helper defined once', substr_count($fixFunctions, 'function livePendingCancelRequestCount(') === 1);
check(
    'FIXAB pending helper signature is PDO + username -> ?int',
    strpos($fixFunctions, 'function livePendingCancelRequestCount(PDO $pdo, string $username): ?int') !== false
);
check(
    'FIXAB pending helper counts waiting cancel_service rows for the username',
    $fixPendingHelper !== ''
    && strpos($fixPendingHelper, "SELECT COUNT(*) FROM cancel_service WHERE username = ? AND status = 'waiting'") !== false
    && strpos($fixPendingHelper, '$stmt = $pdo->prepare(') !== false
    && strpos($fixPendingHelper, '$stmt->execute([$username])') !== false
);
check(
    'FIXAB pending helper catches Throwable, logs and returns null',
    strpos($fixPendingHelper, 'catch (Throwable $e)') !== false
    && strpos($fixPendingHelper, 'error_log(') !== false
    && strpos($fixPendingHelper, 'return null;') !== false
);

$fixDeleteExpired = between($fixMiniapp, 'function mini_delete_expired', 'function mini_delete_service');
$fixDeleteService = between($fixMiniapp, 'function mini_delete_service', 'function mini_change_link');
foreach (['delete_expired' => $fixDeleteExpired, 'delete_service' => $fixDeleteService] as $fixHandlerName => $fixHandlerSrc) {
    $fixSiblingPos = strpos($fixHandlerSrc, 'liveSiblingInvoiceCount(');
    $fixPendingPos = strpos($fixHandlerSrc, 'livePendingCancelRequestCount(');
    $fixRemovePos = strpos($fixHandlerSrc, '$ManagePanel->RemoveUser(');
    check(
        "FIXAB {$fixHandlerName} guard order sibling -> pending -> RemoveUser",
        $fixSiblingPos !== false && $fixPendingPos !== false && $fixRemovePos !== false
        && $fixSiblingPos < $fixPendingPos && $fixPendingPos < $fixRemovePos
    );
    $fixGuardSrc = between($fixHandlerSrc, 'livePendingCancelRequestCount(', '$ManagePanel->RemoveUser(');
    $fixNullPos = strpos($fixGuardSrc, '$pendingCancel === null');
    $fix503Pos = strpos($fixGuardSrc, 'http_response_code(503)');
    $fixCheckFailedPos = strpos($fixGuardSrc, "'service_check_failed'");
    $fixCountPos = strpos($fixGuardSrc, '$pendingCancel > 0');
    $fix409Pos = strpos($fixGuardSrc, 'http_response_code(409)');
    $fixPendingMsgPos = strpos($fixGuardSrc, "'msg' => 'pending_request', 'obj' => []");
    check(
        "FIXAB {$fixHandlerName} pending null is 503 service_check_failed before the 409 pending_request branch",
        $fixNullPos !== false && $fix503Pos !== false && $fixCheckFailedPos !== false
        && $fixCountPos !== false && $fix409Pos !== false && $fixPendingMsgPos !== false
        && $fixNullPos < $fix503Pos && $fix503Pos < $fixCountPos && $fixCountPos < $fix409Pos
        && $fix409Pos < $fixPendingMsgPos
    );
    $fix502Src = between($fixHandlerSrc, 'http_response_code(502)', 'return;');
    check(
        "FIXAB {$fixHandlerName} 502 returns stable panel_failed with the unchanged obj shape",
        $fix502Src !== ''
        && strpos($fix502Src, "'msg' => 'panel_failed'") !== false
        && strpos($fix502Src, "'obj' => ['panel_removed' => false]") !== false
    );
    check(
        "FIXAB {$fixHandlerName} 502 logs panel msg/username/id_invoice and never echoes the raw panel msg",
        $fix502Src !== ''
        && strpos($fix502Src, 'error_log(') !== false
        && strpos($fix502Src, '$panelMsg') !== false
        && strpos($fix502Src, 'username=') !== false
        && strpos($fix502Src, 'id_invoice=') !== false
        && strpos($fix502Src, "'msg' => \$panelMsg") === false
    );
}

$fixServiceFn = between($fixMiniapp, 'function mini_service', 'function mini_user_info');
$fixServicePayload = between($fixServiceFn, "'obj' => array(", "'service_output' => \$config");
check(
    'FIXAB mini_service builds pending_remove_request from the shared helper with a false fallback',
    strpos($fixServiceFn, "livePendingCancelRequestCount(\$pdo, (string) \$invoice['username'])") !== false
    && strpos($fixServiceFn, "'pending_remove_request' => (\$pendingRemoveRequest ?? 0) > 0") !== false
);
check(
    'FIXAB mini_service payload emits pending_remove_request',
    $fixServicePayload !== '' && strpos($fixServicePayload, "'pending_remove_request' =>") !== false
);
$fixTypes = src($root . '/app-src/src/lib/types.ts');
check(
    'FIXAB ServiceDetail type carries pending_remove_request',
    strpos(between($fixTypes, 'interface ServiceDetail', 'export interface FeatureStatus'), 'pending_remove_request: boolean') !== false
);

$fixDetail = src($root . '/app-src/src/screens/service-detail.tsx');
$fixFallbackCard = between($fixDetail, 'function UnavailableServiceCard', 'export function ServiceDetailScreen');
check('FIXAB fallback delete card is a local component above the screen', $fixFallbackCard !== '');
check(
    'FIXAB fallback card renders a notice line, retry, delete and its own ConfirmSheet',
    strpos($fixFallbackCard, "t('common.retry')") !== false
    && strpos($fixFallbackCard, 'Trash2') !== false
    && strpos($fixFallbackCard, '<ConfirmSheet') !== false
);
check(
    'FIXAB fallback card is rendered in both the error and offline-cached branches',
    substr_count($fixDetail, '<UnavailableServiceCard') >= 2
);
check(
    'FIXAB fallback card is gated by canDelete + an invoice row + a resolvable id_invoice',
    strpos($fixDetail, 'const fallbackDeleteReady = canDelete && Boolean(invoice?.id_invoice)') !== false
);
check(
    'FIXAB canDelete excludes a pending remove request before the M2 clauses',
    strpos($fixDetail, 'const pendingRemoveRequest = data?.pending_remove_request === true') !== false
    && strpos($fixDetail, '!pendingRemoveRequest &&') !== false
    && strpos($fixDetail, '!pendingRemoveRequest &&') < strpos($fixDetail, '(features.data?.delete_service === true && allowlist(invoiceStatus || panelStatus)) ||')
);
check(
    'FIXAB danger zone swaps the delete button for the pending notice',
    strpos($fixDetail, "t('service.pendingRequestNotice')") !== false
);
$fixErrorMessage = src($root . '/app-src/src/lib/error-message.ts');
check(
    'FIXAB error-message maps panel_failed, pending_request and exact Panel Not Found',
    strpos($fixErrorMessage, "error.message === 'panel_failed'") !== false
    && strpos($fixErrorMessage, "t('service.deletePanelFailed')") !== false
    && strpos($fixErrorMessage, "error.message === 'pending_request'") !== false
    && strpos($fixErrorMessage, "t('service.deletePending')") !== false
    && strpos($fixErrorMessage, "error.message === 'Panel Not Found'") !== false
    && strpos($fixErrorMessage, "t('service.panelUnavailable')") !== false
);
check(
    'FIXAB Panel Not Found mapping is an exact match, not a substring probe',
    strpos($fixErrorMessage, "includes('Panel Not Found')") === false
    && strpos($fixErrorMessage, "includes('panel_failed')") === false
);
$fixI18n = src($root . '/app-src/src/lib/i18n.tsx');
foreach (['service.panelUnavailable', 'service.deletePending', 'service.deletePanelFailed', 'service.pendingRequestNotice'] as $fixKey) {
    check("FIXAB i18n {$fixKey} in fa+en", substr_count($fixI18n, "'" . $fixKey . "'") === 2);
}

// --- Phase 2A: catalog + support ---
function fnSlice(string $source, string $fn): string {
    $start = strpos($source, 'function ' . $fn . '(');
    if ($start === false) { return ''; }
    $end = strlen($source);
    foreach (["\nfunction mini_", "\nmatch (\$action)"] as $marker) {
        $pos = strpos($source, $marker, $start + 1);
        if ($pos !== false && $pos < $end) { $end = $pos; }
    }
    return substr($source, $start, $end - $start);
}
function checkAdminGate(string $source, string $fn, string $method): void {
    $slice = fnSlice($source, $fn);
    $m = strpos($slice, "if (\$method !== '{$method}')");
    $c = strpos($slice, 'mini_admin_context()');
    check("2A {$fn} method-first {$method} + 403 not_admin + fresh blocked 402", $slice !== '' && $m !== false && $c !== false && $m < $c && strpos($slice, 'http_response_code(403)') !== false && strpos($slice, "'msg' => 'not_admin'") !== false && strpos($slice, "\$ctx['user']['User_Status']") !== false && strpos($slice, 'http_response_code(402)') !== false);
}
$getParser = between($miniapp, '$data = array(', '} elseif ($method == "POST")');
$productsList = fnSlice($miniapp, 'mini_admin_products_list');
checkAdminGate($miniapp, 'mini_admin_products_list', 'GET');
checkAdminGate($miniapp, 'mini_admin_product_detail', 'GET');
check('2A products list: method-first GET', strpos($productsList, "if (\$method !== 'GET')") !== false && strpos($productsList, "if (\$method !== 'GET')") < strpos($productsList, 'mini_admin_context()'));
check('2A products list: 403 not_admin then fresh blocked 402', strpos($productsList, "'msg' => 'not_admin'") !== false && strpos($productsList, "\$ctx['user']['User_Status']") !== false && strpos($productsList, 'http_response_code(402)') !== false);
check('2A products list: registered in dispatch', strpos($miniapp, "'admin_products_list' => mini_admin_products_list") !== false);
check('2A products list: never public', strpos(between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];'), 'admin_products_list') === false);
check('2A products list: explicit columns, no SELECT *', $productsList !== '' && strpos($productsList, 'SELECT *') === false && strpos($productsList, 'display_order') !== false);
check('2A products list: escapes LIKE input', strpos($productsList, "ESCAPE '!'") !== false);
check('2A products list: panel rows carry no credentials', strpos($productsList, 'url_panel') === false && strpos($productsList, 'password_panel') === false && strpos($productsList, 'secret_code') === false);
check('2A products list: options mapped through DTO builders', $productsList !== '' && strpos($productsList, 'mini_admin_panel_option(') !== false && strpos($productsList, 'mini_admin_category_summary(') !== false);
$productDto = fnSlice($miniapp, 'mini_admin_product_summary');
check('2A product DTO: explicit allow-list without secrets', $productDto !== '' && strpos($productDto, "'one_buy' =>") !== false && strpos($productDto, 'token') === false && strpos($productDto, 'password') === false && strpos($productDto, 'bot_token') === false);
$panelDto = fnSlice($miniapp, 'mini_admin_panel_option');
check('2A panel option DTO: name/code/status only', $panelDto !== '' && strpos($panelDto, "'name' =>") !== false && strpos($panelDto, "'code' =>") !== false && strpos($panelDto, 'url_panel') === false && strpos($panelDto, 'password_panel') === false && strpos($panelDto, 'secret_code') === false);
check('2A GET parser: agent/category keys', strpos($getParser, "'agent' =>") !== false && strpos($getParser, "'category' =>") !== false);

$productCreate = fnSlice($miniapp, 'mini_admin_product_create');
checkAdminGate($miniapp, 'mini_admin_product_create', 'POST');
checkAdminGate($miniapp, 'mini_admin_product_update', 'POST');
checkAdminGate($miniapp, 'mini_admin_product_delete', 'POST');
check('2A product create: POST first, then context', strpos($productCreate, "if (\$method !== 'POST')") !== false && strpos($productCreate, "if (\$method !== 'POST')") < strpos($productCreate, 'mini_admin_context()'));
check('2A product create: prepared explicit INSERT', strpos($productCreate, 'INSERT INTO product (code_product, name_product, price_product') !== false && strpos($productCreate, '$pdo->prepare(') !== false);
check('2A product create: generated code and display_order', strpos($productCreate, 'bin2hex(random_bytes(3))') !== false && strpos($productCreate, 'UPDATE product SET display_order = id WHERE id = :product_id') !== false);
check('2A product create: unique name 409', strpos($productCreate, 'SELECT COUNT(*) FROM product WHERE name_product = :name') !== false && strpos($productCreate, "'name_exists'") !== false);
check('2A product create: location and category validated', strpos($productCreate, 'FROM marzban_panel WHERE name_panel = :location') !== false && strpos($productCreate, 'FROM category WHERE remark = :category') !== false);
check('2A product create: rejects HTML and over-long names', strpos($productCreate, 'containsHtmlMarkup(') !== false && strpos($productCreate, '150') !== false);
$productUpdate = fnSlice($miniapp, 'mini_admin_product_update');
foreach (['name_product = :name_product', 'price_product = :price_product', 'Volume_constraint = :Volume_constraint', 'Service_time = :Service_time', 'Location = :Location', 'agent = :agent', 'note = :note', 'data_limit_reset = :data_limit_reset', 'category = :category', 'limit_ip = :limit_ip'] as $columnFragment) {
    check("2A product update allow-list: {$columnFragment}", strpos($productUpdate, $columnFragment) !== false);
}
check('2A product update: at least one field required', strpos($productUpdate, '$setParts === []') !== false);
check('2A product update: rename fans out to invoices in a transaction', strpos($productUpdate, 'UPDATE invoice SET name_product = :new_name WHERE name_product = :old_name') !== false && strpos($productUpdate, 'beginTransaction()') !== false && strpos($productUpdate, 'commit()') !== false);
check('2A product update: unique name excluding self 409', strpos($productUpdate, 'AND id <> :product_id') !== false && strpos($productUpdate, "'name_exists'") !== false);
$productDelete = fnSlice($miniapp, 'mini_admin_product_delete');
check('2A product delete: pinned prepared DELETE', strpos($productDelete, 'DELETE FROM product WHERE id = :product_id') !== false);
check('2A product delete: referenced discount code 409', strpos($productDelete, 'SELECT COUNT(*) FROM DiscountSell WHERE code_product = :code_product') !== false && strpos($productDelete, "'product_in_use'") !== false);
check('2A product delete: idempotency required + store-on-success', strpos($productDelete, 'idempotency_key_required') !== false && stores_before_echo($productDelete));
check('2A product delete: supplemental audit with non-secret ids only', strpos($productDelete, 'logApiRequest($headers,') !== false && strpos($productDelete, "'admin_product_delete'") !== false);

$productToggle = fnSlice($miniapp, 'mini_admin_product_toggle');
checkAdminGate($miniapp, 'mini_admin_product_toggle', 'POST');
checkAdminGate($miniapp, 'mini_admin_products_group_price', 'POST');
check('2A product toggle: field allow-list maps to the two columns', strpos($productToggle, "'sale'") !== false && strpos($productToggle, "'first_purchase'") !== false && strpos($productToggle, "'status_product'") !== false && strpos($productToggle, "'one_buy_status'") !== false);
check('2A product toggle: boolean parsing + prepared updates', strpos($productToggle, 'FILTER_VALIDATE_BOOLEAN') !== false && strpos($productToggle, 'UPDATE product SET status_product = :status WHERE id = :product_id') !== false && strpos($productToggle, 'UPDATE product SET one_buy_status = :one_buy WHERE id = :product_id') !== false);
check('2A product toggle: boolean filter uses options argument, not filter ID', strpos($productToggle, 'filter_var($enabledRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)') !== false && strpos($productToggle, 'FILTER_VALIDATE_BOOLEAN | FILTER_NULL_ON_FAILURE') === false);
check('2A product toggle: missing, null, non-scalar or empty enabled rejected', strpos($productToggle, "array_key_exists('enabled', \$data)") !== false && strpos($productToggle, "is_scalar(\$data['enabled'])") !== false && strpos($productToggle, "trim(\$enabledRaw) === ''") !== false && strpos($productToggle, '$enabled === null') !== false);
$toggleBooleanParse = static function ($raw) {
    if (!is_scalar($raw)) { return null; }
    if (is_string($raw) && trim($raw) === '') { return null; }
    return filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
};
check('2A product toggle: boolean semantics accept true/false/1/0 and reject missing or invalid',
    $toggleBooleanParse(true) === true
    && $toggleBooleanParse(false) === false
    && $toggleBooleanParse('true') === true
    && $toggleBooleanParse('false') === false
    && $toggleBooleanParse(1) === true
    && $toggleBooleanParse(0) === false
    && $toggleBooleanParse('1') === true
    && $toggleBooleanParse('0') === false
    && $toggleBooleanParse('maybe') === null
    && $toggleBooleanParse('') === null
    && $toggleBooleanParse(null) === null
    && $toggleBooleanParse([]) === null);
$groupPrice = fnSlice($miniapp, 'mini_admin_products_group_price');
check('2A group price: increase static', strpos($groupPrice, 'UPDATE product SET price_product = price_product + :amount WHERE Location = :location AND agent = :agent') !== false);
check('2A group price: increase percent', strpos($groupPrice, 'UPDATE product SET price_product = price_product + (price_product * :amount / 100) WHERE Location = :location AND agent = :agent') !== false);
check('2A group price: decrease matches bot ROUND subtraction', strpos($groupPrice, 'UPDATE product SET price_product = ROUND(price_product - :amount) WHERE Location = :location AND agent = :agent') !== false && strpos($groupPrice, 'GREATEST') === false);
check('2A group price: panel and agent validated', strpos($groupPrice, 'FROM marzban_panel WHERE name_panel = :location') !== false && strpos($groupPrice, "['f', 'n', 'n2']") !== false);
check('2A group price: percent rejected on decrease', strpos($groupPrice, "\$direction === 'decrease' && \$mode === 'percent'") !== false);
check('2A group price: empty group 404 before update', strpos($groupPrice, 'SELECT COUNT(*) FROM product WHERE Location = :location AND agent = :agent') !== false);
check('2A group price: cache cleared + idempotent', strpos($groupPrice, "clearSelectCache('product')") !== false && strpos($groupPrice, 'idempotency_key_required') !== false && stores_before_echo($groupPrice));
check('2A group price: supplemental audit with non-secret ids only', strpos($groupPrice, 'logApiRequest($headers,') !== false && strpos($groupPrice, "'admin_products_group_price'") !== false);

$categoriesList = fnSlice($miniapp, 'mini_admin_categories_list');
checkAdminGate($miniapp, 'mini_admin_categories_list', 'GET');
checkAdminGate($miniapp, 'mini_admin_category_create', 'POST');
checkAdminGate($miniapp, 'mini_admin_category_update', 'POST');
checkAdminGate($miniapp, 'mini_admin_category_delete', 'POST');
check('2A categories list: method-first + paged explicit read', strpos($categoriesList, "if (\$method !== 'GET')") !== false && strpos($categoriesList, 'mini_history_pagination(') !== false && strpos($categoriesList, 'SELECT id, remark, display_order FROM category') !== false);
$categoryCreate = fnSlice($miniapp, 'mini_admin_category_create');
check('2A category create: duplicate 409 and display_order', strpos($categoryCreate, "'name_exists'") !== false && strpos($categoryCreate, 'UPDATE category SET display_order = id WHERE id = :category_id') !== false);
$categoryUpdate = fnSlice($miniapp, 'mini_admin_category_update');
check('2A category update: transactional product fan-out with BINARY match', strpos($categoryUpdate, 'UPDATE product SET category = :new_category WHERE BINARY category = :old_category') !== false && strpos($categoryUpdate, 'beginTransaction()') !== false);
check('2A category update: duplicate excluding self 409', strpos($categoryUpdate, 'AND id <> :category_id') !== false && strpos($categoryUpdate, "'name_exists'") !== false);
$categoryDelete = fnSlice($miniapp, 'mini_admin_category_delete');
check('2A category delete: refuses while products use it', strpos($categoryDelete, 'SELECT COUNT(*) FROM product WHERE BINARY category = :remark') !== false && strpos($categoryDelete, "'category_in_use'") !== false);
check('2A category delete: pinned prepared DELETE + idempotent', strpos($categoryDelete, 'DELETE FROM category WHERE id = :category_id') !== false && strpos($categoryDelete, 'idempotency_key_required') !== false && stores_before_echo($categoryDelete));
check('2A category delete: supplemental audit with non-secret ids only', strpos($categoryDelete, 'logApiRequest($headers,') !== false && strpos($categoryDelete, "'admin_category_delete'") !== false);

$giftcodesList = fnSlice($miniapp, 'mini_admin_giftcodes_list');
checkAdminGate($miniapp, 'mini_admin_giftcodes_list', 'GET');
checkAdminGate($miniapp, 'mini_admin_giftcodes_detail', 'GET');
checkAdminGate($miniapp, 'mini_admin_giftcodes_create', 'POST');
checkAdminGate($miniapp, 'mini_admin_giftcodes_delete', 'POST');
check('2A giftcodes list: paged explicit Discount read', strpos($giftcodesList, 'SELECT id, code, price, limituse, limitused FROM Discount') !== false && strpos($giftcodesList, 'mini_history_pagination(') !== false);
$giftcodesDetail = fnSlice($miniapp, 'mini_admin_giftcodes_detail');
check('2A giftcodes detail: 404 when absent and DTO obj', strpos($giftcodesDetail, 'http_response_code(404)') !== false && strpos($giftcodesDetail, 'mini_admin_giftcode_dto(') !== false);
$giftcodesCreate = fnSlice($miniapp, 'mini_admin_giftcodes_create');
check('2A giftcodes create: code shape', strpos($giftcodesCreate, '/^[A-Za-z0-9]{1,64}$/') !== false);
check('2A giftcodes create: cross-table duplicate 409', strpos($giftcodesCreate, 'FROM DiscountSell WHERE codeDiscount = :code') !== false && strpos($giftcodesCreate, 'FROM Discount WHERE code = :code') !== false && strpos($giftcodesCreate, "'code_exists'") !== false);
check('2A giftcodes create: prepared INSERT with zero used', strpos($giftcodesCreate, 'INSERT INTO Discount (code, price, limituse, limitused) VALUES (:code, :price, :limituse, 0)') !== false);
$giftcodesDelete = fnSlice($miniapp, 'mini_admin_giftcodes_delete');
check('2A giftcodes delete: pinned + idempotent', strpos($giftcodesDelete, 'DELETE FROM Discount WHERE id = :giftcode_id') !== false && strpos($giftcodesDelete, 'idempotency_key_required') !== false && stores_before_echo($giftcodesDelete));
check('2A giftcodes delete: supplemental audit with non-secret ids only', strpos($giftcodesDelete, 'logApiRequest($headers,') !== false && strpos($giftcodesDelete, "'admin_giftcodes_delete'") !== false);
check('2A GET parser: giftcode_id key', strpos($getParser, "'giftcode_id' =>") !== false);

$discountsList = fnSlice($miniapp, 'mini_admin_discounts_list');
checkAdminGate($miniapp, 'mini_admin_discounts_list', 'GET');
checkAdminGate($miniapp, 'mini_admin_discounts_detail', 'GET');
checkAdminGate($miniapp, 'mini_admin_discounts_create', 'POST');
checkAdminGate($miniapp, 'mini_admin_discounts_update', 'POST');
checkAdminGate($miniapp, 'mini_admin_discounts_delete', 'POST');
check('2A discounts list: explicit DiscountSell read + options', strpos($discountsList, 'SELECT id, codeDiscount, price, limitDiscount, usedDiscount, agent, usefirst, useuser, code_product, code_panel, time, type FROM DiscountSell') !== false && strpos($discountsList, 'SELECT code_product, name_product FROM product') !== false && strpos($discountsList, 'SELECT name_panel, code_panel, status FROM marzban_panel') !== false);
check('2A discounts list: options mapped to contract shapes', $discountsList !== '' && strpos($discountsList, 'mini_admin_panel_option(') !== false && (strpos($discountsList, "'code' =>") !== false || strpos($discountsList, 'AS code') !== false));
$discountsDetail = fnSlice($miniapp, 'mini_admin_discounts_detail');
check('2A discounts detail: 404 when absent and DTO obj', strpos($discountsDetail, 'http_response_code(404)') !== false && strpos($discountsDetail, 'mini_admin_discount_dto(') !== false);
$discountsCreate = fnSlice($miniapp, 'mini_admin_discounts_create');
check('2A discounts create: percent 1-100', strpos($discountsCreate, '$percent < 1 || $percent > 100') !== false);
check('2A discounts create: cross-table duplicate 409', strpos($discountsCreate, 'FROM Discount WHERE code = :code') !== false && strpos($discountsCreate, 'FROM DiscountSell WHERE codeDiscount = :code') !== false && strpos($discountsCreate, "'code_exists'") !== false);
check('2A discounts create: hours -> absolute time', strpos($discountsCreate, "time() + (\$hours * 3600)") !== false);
check('2A discounts create: prepared INSERT', strpos($discountsCreate, 'INSERT INTO DiscountSell (codeDiscount, price, limitDiscount, usedDiscount, agent, usefirst, useuser, code_product, code_panel, time, type)') !== false);
$discountsUpdate = fnSlice($miniapp, 'mini_admin_discounts_update');
check('2A discounts update: only time/limit columns', strpos($discountsUpdate, 'UPDATE DiscountSell SET time = :time, limitDiscount = :limit WHERE id = :discount_id') !== false && strpos($discountsUpdate, 'price = :percent') === false);
$discountsDelete = fnSlice($miniapp, 'mini_admin_discounts_delete');
check('2A discounts delete: consumed rows + sell row in one transaction', strpos($discountsDelete, 'DELETE FROM Giftcodeconsumed WHERE code = :code') !== false && strpos($discountsDelete, 'DELETE FROM DiscountSell WHERE id = :discount_id') !== false && strpos($discountsDelete, 'beginTransaction()') !== false);
check('2A discounts delete: idempotency required + store-on-success + audit', strpos($discountsDelete, 'idempotency_key_required') !== false && stores_before_echo($discountsDelete) && strpos($discountsDelete, 'logApiRequest($headers,') !== false && strpos($discountsDelete, "'admin_discounts_delete'") !== false);
check('2A GET parser: discount_id key', strpos($getParser, "'discount_id' =>") !== false);

$ticketsList = fnSlice($miniapp, 'mini_admin_tickets_list');
checkAdminGate($miniapp, 'mini_admin_tickets_list', 'GET');
checkAdminGate($miniapp, 'mini_admin_ticket_detail', 'GET');
checkAdminGate($miniapp, 'mini_admin_ticket_reply', 'POST');
checkAdminGate($miniapp, 'mini_admin_ticket_close', 'POST');
check('2A tickets list: join user + status allow-list', strpos($ticketsList, 'LEFT JOIN user u ON u.id = m.iduser') !== false && strpos($ticketsList, "['Unseen', 'Answered', 'Pending', 'Customerresponse', 'close']") !== false);
check('2A tickets list: escaped q covers tracking/user/text', strpos($ticketsList, 'm.Tracking LIKE :q_tracking') !== false && strpos($ticketsList, 'm.text LIKE :q_text') !== false && strpos($ticketsList, "ESCAPE '!'") !== false);
$ticketDetail = fnSlice($miniapp, 'mini_admin_ticket_detail');
check('2A ticket detail: explicit joined select, 404 and DTO obj', strpos($ticketDetail, 'LEFT JOIN user u ON u.id = m.iduser') !== false && strpos($ticketDetail, 'WHERE m.Tracking = :tracking LIMIT 1') !== false && strpos($ticketDetail, 'http_response_code(404)') !== false && strpos($ticketDetail, 'mini_admin_ticket_dto(') !== false);
$ticketReply = fnSlice($miniapp, 'mini_admin_ticket_reply');
check('2A ticket reply: guarded states', strpos($ticketReply, "'already_answered'") !== false && strpos($ticketReply, "'ticket_closed'") !== false);
check('2A ticket reply: single status/result/time write', strpos($ticketReply, "UPDATE support_message SET status = 'Answered', result = :result, time = :time WHERE Tracking = :tracking") !== false);
check('2A ticket reply: notifies the ticket owner with the reply keyboard', strpos($ticketReply, "sendmessage(\$ticket['iduser']") !== false && strpos($ticketReply, "'Responsesusera_'") !== false);
$ticketClose = fnSlice($miniapp, 'mini_admin_ticket_close');
check('2A ticket close: pinned status write', strpos($ticketClose, "UPDATE support_message SET status = 'close' WHERE Tracking = :tracking") !== false);
check('2A GET parser: tracking key', strpos($getParser, "'tracking' =>") !== false);

// --- Phase 2A Task 8: frontend admin DTO types + read hooks ---
$adminTypes = src($root . '/app-src/src/lib/types.ts');
foreach (['AdminPanelOption', 'AdminProductSummary', 'AdminProductsPage', 'AdminProductDetail', 'AdminCategorySummary', 'AdminCategoryPage', 'AdminGiftCode', 'AdminGiftCodePage', 'AdminDiscount', 'AdminDiscountPage', 'AdminTicketSummary', 'AdminTicketPage'] as $typeName) {
    check("2A types: {$typeName}", strpos($adminTypes, "export interface {$typeName}") !== false || strpos($adminTypes, "export type {$typeName}") !== false);
}
$adminQueries = src($root . '/app-src/src/lib/queries.ts');
foreach (['useAdminProducts', 'useAdminProductDetail', 'useAdminCategories', 'useAdminGiftCodes', 'useAdminGiftCodeDetail', 'useAdminDiscounts', 'useAdminDiscountDetail', 'useAdminTickets', 'useAdminTicketDetail'] as $hookName) {
    check("2A queries: {$hookName}", strpos($adminQueries, "export function {$hookName}") !== false);
}
foreach (['adminProducts', 'adminProductDetail', 'adminCategories', 'adminGiftCodes', 'adminGiftCodeDetail', 'adminDiscounts', 'adminDiscountDetail', 'adminTickets', 'adminTicketDetail'] as $keyName) {
    check("2A queries: {$keyName} key namespaced under admin", strpos($adminQueries, "{$keyName}:") !== false);
}
foreach (['adminProducts', 'adminProductDetail', 'adminCategories', 'adminGiftCodes', 'adminGiftCodeDetail', 'adminDiscounts', 'adminDiscountDetail', 'adminTickets', 'adminTicketDetail'] as $keyName) {
    check("2A queries: {$keyName} key array is admin-namespaced",
        preg_match('/' . preg_quote($keyName, '/') . ':\s*(?:\([^)]*\)\s*=>\s*)?\[\'admin\',/', $adminQueries) === 1);
}
$adminHookSlice = static function (string $source, string $fn): string {
    $start = strpos($source, 'export function ' . $fn . '(');
    if ($start === false) { return ''; }
    $next = strpos($source, "\nexport function ", $start + 1);
    return $next === false ? substr($source, $start) : substr($source, $start, $next - $start);
};
$adminHookSpecs = [
    'useAdminProducts' => ['admin_products_list', ['panel_name: panelName', 'agent: agent', 'q: q', 'category: category', 'page', 'limit']],
    'useAdminProductDetail' => ['admin_product_detail', ['product_id: productId']],
    'useAdminCategories' => ['admin_categories_list', ['q: q', 'page', 'limit']],
    'useAdminGiftCodes' => ['admin_giftcodes_list', ['q: q', 'page', 'limit']],
    'useAdminGiftCodeDetail' => ['admin_giftcodes_detail', ['giftcode_id: giftcodeId']],
    'useAdminDiscounts' => ['admin_discounts_list', ['q: q', 'page', 'limit']],
    'useAdminDiscountDetail' => ['admin_discounts_detail', ['discount_id: discountId']],
    'useAdminTickets' => ['admin_tickets_list', ['q: q', 'status: status', 'page', 'limit']],
    'useAdminTicketDetail' => ['admin_ticket_detail', ['{ tracking }']],
];
foreach ($adminHookSpecs as $adminHookName => [$adminActionName, $adminPayloadTokens]) {
    $adminHookSrc = $adminHookSlice($adminQueries, $adminHookName);
    $adminPayloadOk = true;
    foreach ($adminPayloadTokens as $adminPayloadToken) {
        if (strpos($adminHookSrc, $adminPayloadToken) === false) { $adminPayloadOk = false; }
    }
    check("2A queries: {$adminHookName} GET payload + staleTime/retry",
        $adminHookSrc !== ''
        && strpos($adminHookSrc, "'{$adminActionName}'") !== false
        && strpos($adminHookSrc, "{ method: 'GET' }") !== false
        && strpos($adminHookSrc, 'staleTime: 30_000') !== false
        && strpos($adminHookSrc, 'retry: false') !== false
        && $adminPayloadOk);
}
check('2A queries: detail hooks enabled only for positive id or non-empty tracking',
    strpos($adminHookSlice($adminQueries, 'useAdminProductDetail'), 'enabled: enabled && productId > 0') !== false
    && strpos($adminHookSlice($adminQueries, 'useAdminGiftCodeDetail'), 'enabled: enabled && giftcodeId > 0') !== false
    && strpos($adminHookSlice($adminQueries, 'useAdminDiscountDetail'), 'enabled: enabled && discountId > 0') !== false
    && strpos($adminHookSlice($adminQueries, 'useAdminTicketDetail'), 'enabled: enabled && tracking.length > 0') !== false);

// --- Phase 2A Task 9: admin-actions.ts catalog/support mutations ---
$adminActionsSrc = src($root . '/app-src/src/lib/admin-actions.ts');
foreach (['adminProductCreate', 'adminProductUpdate', 'adminProductDelete', 'adminProductToggle', 'adminProductsGroupPrice', 'adminCategoryCreate', 'adminCategoryUpdate', 'adminCategoryDelete', 'adminGiftCodeCreate', 'adminGiftCodeDelete', 'adminDiscountCreate', 'adminDiscountUpdate', 'adminDiscountDelete', 'adminTicketReply', 'adminTicketClose'] as $fnName) {
    check("2A admin-actions: {$fnName}", strpos($adminActionsSrc, "export async function {$fnName}") !== false);
}
check('2A admin-actions: no raw crypto.randomUUID', strpos($adminActionsSrc, 'crypto.randomUUID') === false);
check('2A admin-actions: one dispatch literal per new action', substr_count($adminActionsSrc, "'admin_products_group_price'") === 1 && substr_count($adminActionsSrc, "'admin_ticket_reply'") === 1);
$adminProductUpdateStart = strpos($adminActionsSrc, 'export async function adminProductUpdate(');
$adminProductUpdateEnd = $adminProductUpdateStart === false ? false : strpos($adminActionsSrc, 'export interface AdminProductDeleteResult', $adminProductUpdateStart);
$adminProductUpdateSrc = ($adminProductUpdateStart !== false && $adminProductUpdateEnd !== false) ? substr($adminActionsSrc, $adminProductUpdateStart, $adminProductUpdateEnd - $adminProductUpdateStart) : '';
check('2A admin-actions: product update clears blank data_limit_reset like note/category',
    $adminProductUpdateSrc !== ''
    && strpos($adminProductUpdateSrc, 'updates.data_limit_reset = guardText(input.data_limit_reset, 100)') !== false
    && strpos($adminProductUpdateSrc, 'optionalAdminText(input.data_limit_reset') === false);
check('2A admin-actions: product update normalizes blank agent to f',
    $adminProductUpdateSrc !== ''
    && strpos($adminProductUpdateSrc, "updates.agent = optionalChoice(input.agent, ['f', 'n', 'n2'], 'Invalid agent.') ?? 'f'") !== false);

// --- Phase 2A Task 10: catalog + support admin screens ---
$adminRootTestIds = [
    'admin-products.tsx' => 'admin-products',
    'admin-categories.tsx' => 'admin-categories',
    'admin-giftcodes.tsx' => 'admin-giftcodes',
    'admin-discounts.tsx' => 'admin-discounts',
    'admin-tickets.tsx' => 'admin-tickets',
];
foreach ($adminRootTestIds as $componentFile => $testId) {
    $componentSrc = src($root . '/app-src/src/components/admin/' . $componentFile);
    check("2A component: {$componentFile} exists with root testid", $componentSrc !== '' && strpos($componentSrc, 'data-testid="' . $testId . '"') !== false);
}
foreach (['admin-products.tsx', 'admin-categories.tsx', 'admin-giftcodes.tsx', 'admin-discounts.tsx'] as $keyedFile) {
    $keyedSrc = src($root . '/app-src/src/components/admin/' . $keyedFile);
    check("2A keyed component: {$keyedFile} reuses persistent attempt keys", $keyedSrc !== '' && strpos($keyedSrc, 'persistentIdempotencyKey') !== false && strpos($keyedSrc, 'clearIdempotencyKey') !== false);
}
$adminScreenSrc = src($root . '/app-src/src/screens/admin.tsx');
check('2A admin screen: catalog and support tabs wired', strpos($adminScreenSrc, "id: 'catalog'") !== false && strpos($adminScreenSrc, "id: 'support'") !== false && strpos($adminScreenSrc, '<AdminProducts') !== false && strpos($adminScreenSrc, '<AdminTickets') !== false);
$i18nSrc = src($root . '/app-src/src/lib/i18n.tsx');
foreach (['admin.tabCatalog', 'admin.tabSupport', 'admin.productsTitle', 'admin.giftCodesTitle', 'admin.discountsTitle', 'admin.ticketsTitle', 'admin.categoryInUse', 'admin.codeExists', 'admin.ticketAlreadyAnswered', 'admin.ticketClosed'] as $i18nKey) {
    check("2A i18n {$i18nKey} fa+en", substr_count($i18nSrc, "'{$i18nKey}'") === 2);
}
foreach (['<AdminCategories', '<AdminGiftCodes', '<AdminDiscounts'] as $catalogTag) {
    check("2A admin screen: catalog mounts {$catalogTag}", strpos($adminScreenSrc, $catalogTag) !== false);
}
check('2A admin screen: catalog/support tab icons imported', strpos($adminScreenSrc, 'Store') !== false && strpos($adminScreenSrc, 'LifeBuoy') !== false);
$phase2aKeyedDestructive = [
    'admin-products.tsx' => ['adminProductDelete', 'adminProductsGroupPrice'],
    'admin-categories.tsx' => ['adminCategoryDelete'],
    'admin-giftcodes.tsx' => ['adminGiftCodeDelete'],
    'admin-discounts.tsx' => ['adminDiscountDelete'],
];
foreach ($phase2aKeyedDestructive as $keyedFile => $destructiveActions) {
    $keyedDestructiveSrc = src($root . '/app-src/src/components/admin/' . $keyedFile);
    $keyedActionOk = $keyedDestructiveSrc !== ''
        && strpos($keyedDestructiveSrc, 'beginAttempt(') !== false
        && strpos($keyedDestructiveSrc, 'attemptKey(') !== false
        && strpos($keyedDestructiveSrc, 'clearAttempt(') !== false;
    foreach ($destructiveActions as $destructiveAction) {
        if (strpos($keyedDestructiveSrc, $destructiveAction) === false) { $keyedActionOk = false; }
    }
    check("2A keyed component: {$keyedFile} routes destructive confirmation through attempt keys", $keyedActionOk);
}
$phase2aErrorChecks = [
    'admin-categories.tsx' => [['category_in_use', 'admin.categoryInUse']],
    'admin-giftcodes.tsx' => [['code_exists', 'admin.codeExists']],
    'admin-discounts.tsx' => [['code_exists', 'admin.codeExists']],
    'admin-tickets.tsx' => [['already_answered', 'admin.ticketAlreadyAnswered'], ['ticket_closed', 'admin.ticketClosed']],
];
foreach ($phase2aErrorChecks as $errorFile => $errorMappings) {
    $errorSrc = src($root . '/app-src/src/components/admin/' . $errorFile);
    foreach ($errorMappings as [$errorCode, $errorKey]) {
        check("2A error key: {$errorFile} maps {$errorCode} to {$errorKey}", $errorSrc !== '' && strpos($errorSrc, "'{$errorCode}'") !== false && strpos($errorSrc, "'{$errorKey}'") !== false);
    }
}
$adminProducts2a = src($root . '/app-src/src/components/admin/admin-products.tsx');
check('2A products: panel and category selects submit name/remark values, never panel code', $adminProducts2a !== '' && strpos($adminProducts2a, 'value={panel.name}') !== false && strpos($adminProducts2a, 'value={category.remark}') !== false && strpos($adminProducts2a, 'panel.code') === false);
check('2A products: testids on create, row and group-price controls', strpos($adminProducts2a, 'data-testid="admin-products-create"') !== false && strpos($adminProducts2a, 'data-testid="admin-product-row"') !== false && strpos($adminProducts2a, 'data-testid="admin-products-group-price"') !== false);
$phase2aUiSources = $adminScreenSrc;
foreach (array_keys($adminRootTestIds) as $componentFile) {
    $phase2aUiSources .= "\n" . src($root . '/app-src/src/components/admin/' . $componentFile);
}
$phase2aUsedAdminKeys = [];
if (preg_match_all("/'(admin\\.[A-Za-z0-9._]+)'/", $phase2aUiSources, $phase2aUsedMatches)) {
    $phase2aUsedAdminKeys = array_values(array_unique($phase2aUsedMatches[1]));
}
$phase2aMissingKeys = [];
foreach ($phase2aUsedAdminKeys as $usedAdminKey) {
    if (substr_count($i18nSrc, "'{$usedAdminKey}'") !== 2) { $phase2aMissingKeys[] = $usedAdminKey; }
}
check('2A i18n: every admin.* key referenced by catalog/support UI exists in fa and en', $phase2aUsedAdminKeys !== [] && $phase2aMissingKeys === []);

// --- Phase 2A Task 10 fix round 1: edit numeric requirements + group price mode ---
check('2A products fix: edit mode rejects blank price/volume/service_time before update',
    $adminProducts2a !== ''
    && strpos($adminProducts2a, 'editNumbersRequired') !== false
    && strpos($adminProducts2a, 'formPrice !== undefined && formVolume !== undefined && formServiceTime !== undefined') !== false
    && strpos($adminProducts2a, "'admin.productNumbersRequired'") !== false);
check('2A i18n admin.productNumbersRequired fa+en', substr_count($i18nSrc, "'admin.productNumbersRequired'") === 2);
check('2A products fix: group price ConfirmSheet description includes mode',
    $adminProducts2a !== ''
    && strpos($adminProducts2a, "'admin.groupPriceDesc'") !== false
    && strpos($adminProducts2a, "mode:") !== false
    && strpos($adminProducts2a, "groupConfirm.mode === 'percent' ? t('admin.modePercent') : t('admin.modeStatic')") !== false);
check('2A i18n admin.groupPriceDesc states mode in fa+en',
    preg_match_all("/'admin\\.groupPriceDesc': '[^']*\\{mode\\}/", $i18nSrc) === 2);

// --- Phase 2A final fix round 1: group price requires a concrete panel ---
$groupPricePanelStart = strpos($adminProducts2a, 'id="admin-group-panel"');
$groupPricePanelEnd = $groupPricePanelStart === false ? false : strpos($adminProducts2a, '</select>', $groupPricePanelStart);
$groupPricePanelSrc = ($groupPricePanelStart !== false && $groupPricePanelEnd !== false)
    ? substr($adminProducts2a, $groupPricePanelStart, $groupPricePanelEnd - $groupPricePanelStart)
    : '';
check('2A products final fix: group-price panel selector offers only concrete panels (no /all)',
    $groupPricePanelSrc !== ''
    && strpos($groupPricePanelSrc, '/all') === false
    && strpos($groupPricePanelSrc, 'allLocations') === false
    && strpos($groupPricePanelSrc, 'panels.map') !== false);
check('2A products final fix: group-price action requires a concrete panel',
    $adminProducts2a !== ''
    && strpos($adminProducts2a, "panel_name: panels[0]?.name ?? ''") !== false
    && strpos($adminProducts2a, 'disabled={panels.length === 0}') !== false
    && strpos($adminProducts2a, "'admin.groupPriceNoPanels'") !== false
    && substr_count($i18nSrc, "'admin.groupPriceNoPanels'") === 2);

// --- Phase 2A Task 12: cross-cutting regression sweep ---
$phase2aHandlers = [
    'admin_products_list' => ['mini_admin_products_list', 'GET'], 'admin_product_detail' => ['mini_admin_product_detail', 'GET'],
    'admin_product_create' => ['mini_admin_product_create', 'POST'], 'admin_product_update' => ['mini_admin_product_update', 'POST'],
    'admin_product_delete' => ['mini_admin_product_delete', 'POST'], 'admin_product_toggle' => ['mini_admin_product_toggle', 'POST'],
    'admin_products_group_price' => ['mini_admin_products_group_price', 'POST'], 'admin_categories_list' => ['mini_admin_categories_list', 'GET'],
    'admin_category_create' => ['mini_admin_category_create', 'POST'], 'admin_category_update' => ['mini_admin_category_update', 'POST'],
    'admin_category_delete' => ['mini_admin_category_delete', 'POST'], 'admin_giftcodes_list' => ['mini_admin_giftcodes_list', 'GET'],
    'admin_giftcodes_detail' => ['mini_admin_giftcodes_detail', 'GET'], 'admin_giftcodes_create' => ['mini_admin_giftcodes_create', 'POST'],
    'admin_giftcodes_delete' => ['mini_admin_giftcodes_delete', 'POST'], 'admin_discounts_list' => ['mini_admin_discounts_list', 'GET'],
    'admin_discounts_detail' => ['mini_admin_discounts_detail', 'GET'], 'admin_discounts_create' => ['mini_admin_discounts_create', 'POST'],
    'admin_discounts_update' => ['mini_admin_discounts_update', 'POST'], 'admin_discounts_delete' => ['mini_admin_discounts_delete', 'POST'],
    'admin_tickets_list' => ['mini_admin_tickets_list', 'GET'], 'admin_ticket_detail' => ['mini_admin_ticket_detail', 'GET'],
    'admin_ticket_reply' => ['mini_admin_ticket_reply', 'POST'], 'admin_ticket_close' => ['mini_admin_ticket_close', 'POST'],
];
$phase2aPublic = between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];');
$phase2aDispatch = between($miniapp, 'match ($action) {', '};');
foreach ($phase2aHandlers as $phase2aAction => [$phase2aFn, $phase2aMethod]) {
    $phase2aSlice = fnSlice($miniapp, $phase2aFn);
    check("2A sweep: {$phase2aAction} dispatched once", substr_count($phase2aDispatch, "'{$phase2aAction}' =>") === 1);
    check("2A sweep: {$phase2aAction} not public", strpos($phase2aPublic, $phase2aAction) === false);
    check("2A sweep: {$phase2aAction} method-first {$phase2aMethod}", strpos($phase2aSlice, "if (\$method !== '{$phase2aMethod}')") !== false && strpos($phase2aSlice, "if (\$method !== '{$phase2aMethod}')") < strpos($phase2aSlice, 'mini_admin_context()'));
    check("2A sweep: {$phase2aAction} 403 then 402", strpos($phase2aSlice, "'msg' => 'not_admin'") !== false && strpos($phase2aSlice, 'http_response_code(402)') !== false);
}
foreach (['admin_product_delete', 'admin_products_group_price', 'admin_category_delete', 'admin_giftcodes_delete', 'admin_discounts_delete'] as $phase2aKeyedAction) {
    $phase2aFn = $phase2aHandlers[$phase2aKeyedAction][0];
    $phase2aKeyedSlice = fnSlice($miniapp, $phase2aFn);
    $phase2aKeyPos = strpos($phase2aKeyedSlice, 'idempotency_key_required');
    $phase2aClaimPos = strpos($phase2aKeyedSlice, 'mini_idempotency_claim');
    check("2A sweep: {$phase2aKeyedAction} idempotent single-store + key-before-claim + supplemental audit", $phase2aKeyedSlice !== '' && $phase2aKeyPos !== false && $phase2aClaimPos !== false && $phase2aKeyPos < $phase2aClaimPos && substr_count($phase2aKeyedSlice, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($phase2aKeyedSlice) && strpos($phase2aKeyedSlice, 'logApiRequest($headers,') !== false && strpos($phase2aKeyedSlice, "'{$phase2aKeyedAction}'") !== false);
}
$phase2aRegion = between($miniapp, 'function mini_admin_product_summary', 'function mini_admin_panel_credential_fields');
check('2A sweep: no legacy update() writer in Phase 2A handlers', strpos($phase2aRegion, 'update("') === false);
check('2A sweep: no SELECT * in Phase 2A handlers', strpos($phase2aRegion, 'SELECT *') === false);
foreach (['mini_admin_product_summary', 'mini_admin_panel_option', 'mini_admin_category_summary', 'mini_admin_giftcode_dto', 'mini_admin_discount_dto', 'mini_admin_ticket_dto'] as $phase2aDtoFn) {
    $phase2aDto = fnSlice($miniapp, $phase2aDtoFn);
    check("2A sweep: {$phase2aDtoFn} hides secrets", strpos($phase2aDto, 'token') === false && strpos($phase2aDto, 'password') === false && strpos($phase2aDto, 'url_panel') === false && strpos($phase2aDto, 'bot_token') === false && strpos($phase2aDto, 'webhook_secret') === false);
}
$browserSrc2 = src($root . '/tests/browser_mode_regression.php');
$authedLine = between($browserSrc2, '$authedActions = [', '];');
foreach (['admin_products_list', 'admin_product_detail', 'admin_categories_list', 'admin_giftcodes_list', 'admin_giftcodes_detail', 'admin_discounts_list', 'admin_discounts_detail', 'admin_tickets_list', 'admin_ticket_detail'] as $phase2aReadAction) {
    check("2A browser authed: {$phase2aReadAction}", strpos($authedLine, "'{$phase2aReadAction}'") !== false);
}
check('2A browser count labels refreshed to 103 authed / 110 token-less', strpos($browserSrc2, 'all 145 authed actions') !== false && strpos($browserSrc2, 'all 152 actions') !== false);

// --- Phase 2B: settings & content ---
$settingsGet = fnSlice($miniapp, 'mini_admin_settings_get');
$settingsSet = fnSlice($miniapp, 'mini_admin_settings_set');
$switchMap = fnSlice($miniapp, 'mini_admin_feature_switch_map');
$settingsDto = fnSlice($miniapp, 'mini_admin_settings_dto');
checkAdminGate($miniapp, 'mini_admin_settings_get', 'GET');
checkAdminGate($miniapp, 'mini_admin_settings_set', 'POST');
check('2B settings get: explicit-row DTO + mini_feature_defaults reuse', $settingsGet !== '' && strpos($settingsGet, 'mini_admin_settings_dto(') !== false && strpos($settingsGet, 'SELECT ') !== false && strpos($settingsGet, 'SELECT *') === false);
check('2B settings DTO: three allow-listed groups only and no secrets', $settingsDto !== '' && strpos($settingsDto, "'miniapp_features' =>") !== false && strpos($settingsDto, "'feature_switches' =>") !== false && strpos($settingsDto, "'cron_features' =>") !== false && strpos($settingsDto, 'mini_feature_defaults()') !== false && strpos($settingsDto, 'SELECT *') === false && strpos($settingsDto, 'token') === false && strpos($settingsDto, 'password') === false && strpos($settingsDto, 'secret') === false);
check('2B settings switch map: 25 explicit column/on/off entries', $switchMap !== '' && substr_count($switchMap, "['column' =>") === 25 && strpos($switchMap, "'statusbot' => ['column' => 'Bot_Status', 'on' => 'botstatuson', 'off' => 'botstatusoff']") !== false && strpos($switchMap, "'customtime_zero_approval' => ['column' => 'customtime_zero_approval', 'on' => '1', 'off' => '0']") !== false);
$settingSchema2b = src($root . '/db/tables/setting.php');
check('2B settings schema has miniapp_features/cron_status columns', strpos($settingSchema2b, "'miniapp_features'") !== false && strpos($settingSchema2b, "'cron_status'") !== false);
$switchColumns2b = ['Bot_Status','roll_Status','statusnewuser','NotUser','inlinebtnmain','modern_buttons','rich_messages','status_keyboard_config','statussupportpv','categoryhelp','linkappstatus','get_number','iran_number','verifystart','verifybucodeuser','bulkbuy','statuscopycart','cardprotect','Debtsettlement','alert_balance','statuslimitchangeloc','statusnamecustom','statusnoteforf','customtime_zero_approval','ocr_enabled'];
foreach ($switchColumns2b as $switchColumn2b) {
    check("2B settings switch column is a setting schema subset: {$switchColumn2b}", strpos($settingSchema2b, $switchColumn2b) !== false && strpos($switchMap, "'{$switchColumn2b}'") !== false);
}
foreach (['webhook_secret','oidc_client_id','oidc_client_secret','browser_login_enabled','browser_login_bot_username','owner_inactive_days','panel_allowed_ips','panel_migrate_status','keyboardmain','text_edit','password_panel','url_panel','secret_code'] as $bannedSetting2b) {
    check("2B settings map excludes credential column: {$bannedSetting2b}", strpos($switchMap, "'{$bannedSetting2b}'") === false && strpos($settingsDto, "'{$bannedSetting2b}'") === false);
}
check('2B settings set: per-group allow-lists and prepared UPDATEs (no generic writer)', $settingsSet !== '' && strpos($settingsSet, "in_array(\$group, ['miniapp_features', 'feature_switch', 'cron_feature'], true)") !== false && strpos($settingsSet, 'UPDATE setting SET miniapp_features = :value') !== false && strpos($settingsSet, 'UPDATE setting SET cron_status = :value') !== false && strpos($settingsSet, 'UPDATE setting SET {$column} = :value') !== false && strpos($settingsSet, 'information_schema') === false && strpos($settingsSet, 'update("setting"') === false && strpos($settingsSet, '$data[\'column\']') === false);
check('2B settings set: booleans via product-toggle filter pattern', strpos($settingsSet, "!array_key_exists('enabled', \$data) || !is_scalar(\$data['enabled'])") !== false && strpos($settingsSet, 'filter_var($enabledRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)') !== false && strpos($settingsSet, 'FILTER_VALIDATE_BOOLEAN |') === false);
check('2B settings set: preserves unknown JSON keys, clears cache, logs metadata', strpos($settingsSet, '$map[$key] = $enabled') !== false && strpos($settingsSet, 'clearSelectCache(\'setting\')') !== false && strpos($settingsSet, 'logApiRequest($headers,') !== false && strpos($settingsSet, "'admin_settings_set'") !== false && strpos($settingsSet, "'actor_id' => \$actorId") !== false);

$botTextsGet = fnSlice($miniapp, 'mini_admin_bot_texts_get');
$botTextsSet = fnSlice($miniapp, 'mini_admin_bot_texts_set');
checkAdminGate($miniapp, 'mini_admin_bot_texts_get', 'GET');
checkAdminGate($miniapp, 'mini_admin_bot_texts_set', 'POST');
check('2B bot texts get: explicit text_edit read, 4-language allow-list, lang catalog path', $botTextsGet !== '' && strpos($botTextsGet, 'SELECT text_edit FROM setting LIMIT 1') !== false && strpos($botTextsGet, "['fa', 'en', 'ru', 'zh']") !== false && strpos($botTextsGet, "'/../lang/' . \$lang . '.php'") !== false && strpos($botTextsGet, 'bottext') !== false && strpos($botTextsGet, 'SELECT *') === false);
check('2B bot texts get: enumerates catalog items, resolves nested overrides, filters q', $botTextsGet !== '' && strpos($botTextsGet, "\$item['key']") !== false && strpos($botTextsGet, 'json_decode(') !== false && strpos($botTextsGet, "'default' =>") !== false && strpos($botTextsGet, "'value' =>") !== false && strpos($botTextsGet, "'overridden' =>") !== false && strpos($botTextsGet, 'mb_stripos(') !== false);
check('2B bot texts set: validates lang/key/text, resets on 0 and prunes empty nodes', $botTextsSet !== '' && strpos($botTextsSet, "['fa', 'en', 'ru', 'zh']") !== false && strpos($botTextsSet, "\$newText === '0'") !== false && strpos($botTextsSet, 'unset($map[$lang][$p0][$p1])') !== false && strpos($botTextsSet, 'unset($map[$lang][$p0])') !== false && strpos($botTextsSet, 'unset($map[$lang])') !== false && strpos($botTextsSet, 'mb_strlen($newText) > 4096') !== false);
check('2B bot texts set: catalog key membership required per language', $botTextsSet !== '' && strpos($botTextsSet, "(\$item['key'] ?? '') === \$key") !== false && strpos($botTextsSet, '422') !== false);
check('2B bot texts set: prepared text_edit update, null when empty, cache clear', $botTextsSet !== '' && strpos($botTextsSet, 'UPDATE setting SET text_edit = :text_edit') !== false && strpos($botTextsSet, 'json_encode($map, JSON_UNESCAPED_UNICODE)') !== false && strpos($botTextsSet, 'PDO::PARAM_NULL') !== false && strpos($botTextsSet, "clearSelectCache('setting')") !== false && strpos($botTextsSet, 'SELECT *') === false && strpos($botTextsSet, 'update("setting"') === false);
$botTextsAudit = between($botTextsSet, 'logApiRequest($headers,', "'admin_bot_texts_set'");
check('2B bot texts set: audit logs lang/key/reset only, never text body', $botTextsAudit !== '' && strpos($botTextsAudit, '$newText') === false && strpos($botTextsAudit, '$text') === false && strpos($botTextsAudit, "'lang' => \$lang") !== false && strpos($botTextsAudit, "'key' => \$key") !== false && strpos($botTextsAudit, "'reset' => \$reset") !== false && strpos($botTextsSet, "'actor_id' => \$actorId") !== false);

$articlesList = fnSlice($miniapp, 'mini_admin_articles_list');
$articleDetail = fnSlice($miniapp, 'mini_admin_article_detail');
$articleCreate = fnSlice($miniapp, 'mini_admin_article_create');
$articleUpdate = fnSlice($miniapp, 'mini_admin_article_update');
$articleDelete = fnSlice($miniapp, 'mini_admin_article_delete');
$articleDto = fnSlice($miniapp, 'mini_admin_article_dto');
foreach (['mini_admin_articles_list' => 'GET', 'mini_admin_article_detail' => 'GET', 'mini_admin_article_create' => 'POST', 'mini_admin_article_update' => 'POST', 'mini_admin_article_delete' => 'POST'] as $articleFn2b => $articleMethod2b) {
    checkAdminGate($miniapp, $articleFn2b, $articleMethod2b);
}
check('2B articles list: explicit help columns, paging and escaped q/category', $articlesList !== '' && strpos($articlesList, 'SELECT id, name_os, Media_os, type_Media_os, category, Description_os FROM help') !== false && strpos($articlesList, 'mini_history_pagination(') !== false && strpos($articlesList, "ESCAPE '!'") !== false && strpos($articlesList, 'category = :category') !== false && strpos($articlesList, 'mini_admin_article_dto(') !== false && strpos($articlesList, 'SELECT *') === false);
check('2B article detail: explicit select, 404 absent, DTO obj', $articleDetail !== '' && strpos($articleDetail, 'SELECT id, name_os, Media_os, type_Media_os, category, Description_os FROM help WHERE id = :article_id LIMIT 1') !== false && strpos($articleDetail, 'http_response_code(404)') !== false && strpos($articleDetail, 'mini_admin_article_dto($row)') !== false);
check('2B article create: unique name 409, media/type allow-list, explicit INSERT', $articleCreate !== '' && strpos($articleCreate, 'SELECT COUNT(*) FROM help WHERE name_os = :name') !== false && strpos($articleCreate, "'name_exists'") !== false && strpos($articleCreate, "['text', 'photo', 'video', 'document']") !== false && strpos($articleCreate, 'INSERT INTO help (name_os, Media_os, type_Media_os, category, Description_os) VALUES (:name_os, :Media_os, :type_Media_os, :category, :Description_os)') !== false && strpos($articleCreate, "clearSelectCache('help')") !== false && strpos($articleCreate, 'mb_strlen($name) > 150') !== false);
check('2B article update: partial fields, unique excluding self, explicit UPDATE', $articleUpdate !== '' && strpos($articleUpdate, "array_key_exists('name', \$data)") !== false && strpos($articleUpdate, 'AND id <> :article_id') !== false && strpos($articleUpdate, 'UPDATE help SET name_os = :name_os, Media_os = :Media_os, type_Media_os = :type_Media_os, category = :category, Description_os = :Description_os WHERE id = :article_id') !== false && strpos($articleUpdate, "clearSelectCache('help')") !== false);
check('2B article delete: keyed single-store, pinned DELETE, cache clear + non-secret audit', $articleDelete !== '' && strpos($articleDelete, 'idempotency_key_required') !== false && strpos($articleDelete, 'mini_idempotency_claim($pdo,') !== false && strpos($articleDelete, 'DELETE FROM help WHERE id = :article_id') !== false && strpos($articleDelete, 'rowCount() !== 1') !== false && strpos($articleDelete, "'already_deleted'") !== false && strpos($articleDelete, "clearSelectCache('help')") !== false && strpos($articleDelete, 'logApiRequest($headers,') !== false && strpos($articleDelete, "'admin_article_delete'") !== false && stores_before_echo($articleDelete));
check('2B article DTO: explicit allow-list, no secrets, legacy empty type reads text', $articleDto !== '' && strpos($articleDto, "'type_media' =>") !== false && strpos($articleDto, ": 'text'") !== false && strpos($articleDto, 'token') === false && strpos($articleDto, 'password') === false && strpos($articleDto, 'secret') === false);
$getParser2b = between($miniapp, '$data = array(', '} elseif ($method == "POST")');
check('2B GET parser: article_id key', strpos($getParser2b, "'article_id' => isset(\$_GET['article_id']) && is_numeric(\$_GET['article_id']) ? (int) \$_GET['article_id'] : 0") !== false);

$appButtonsList = fnSlice($miniapp, 'mini_admin_app_buttons_list');
$appButtonCreate = fnSlice($miniapp, 'mini_admin_app_button_create');
$appButtonUpdate = fnSlice($miniapp, 'mini_admin_app_button_update');
$appButtonDelete = fnSlice($miniapp, 'mini_admin_app_button_delete');
$appButtonDto = fnSlice($miniapp, 'mini_admin_app_button_dto');
foreach (['mini_admin_app_buttons_list' => 'GET', 'mini_admin_app_button_create' => 'POST', 'mini_admin_app_button_update' => 'POST', 'mini_admin_app_button_delete' => 'POST'] as $appBtnFn2b => $appBtnMethod2b) {
    checkAdminGate($miniapp, $appBtnFn2b, $appBtnMethod2b);
}
check('2B app buttons list: explicit app columns, paging, escaped q, DTO', $appButtonsList !== '' && strpos($appButtonsList, 'SELECT id, name, link FROM app') !== false && strpos($appButtonsList, 'mini_history_pagination(') !== false && strpos($appButtonsList, "ESCAPE '!'") !== false && strpos($appButtonsList, 'mini_admin_app_button_dto(') !== false && strpos($appButtonsList, 'SELECT *') === false);
check('2B app button create: unique name 409, URL validation http/https, explicit INSERT', $appButtonCreate !== '' && strpos($appButtonCreate, 'SELECT COUNT(*) FROM app WHERE name = :name') !== false && strpos($appButtonCreate, "'name_exists'") !== false && strpos($appButtonCreate, 'FILTER_VALIDATE_URL') !== false && strpos($appButtonCreate, "['http', 'https']") !== false && strpos($appButtonCreate, 'INSERT INTO app (name, link) VALUES (:name, :link)') !== false && strpos($appButtonCreate, "clearSelectCache('app')") !== false);
check('2B app button update: partial fields, unique excluding self, explicit UPDATE', $appButtonUpdate !== '' && strpos($appButtonUpdate, "array_key_exists('link', \$data)") !== false && strpos($appButtonUpdate, 'AND id <> :button_id') !== false && strpos($appButtonUpdate, 'UPDATE app SET name = :name, link = :link WHERE id = :button_id') !== false && strpos($appButtonUpdate, "clearSelectCache('app')") !== false);
check('2B app button delete: keyed single-store, pinned DELETE + non-secret audit', $appButtonDelete !== '' && strpos($appButtonDelete, 'idempotency_key_required') !== false && strpos($appButtonDelete, 'mini_idempotency_claim($pdo,') !== false && strpos($appButtonDelete, 'DELETE FROM app WHERE id = :button_id') !== false && strpos($appButtonDelete, "'already_deleted'") !== false && strpos($appButtonDelete, 'logApiRequest($headers,') !== false && strpos($appButtonDelete, "'admin_app_button_delete'") !== false && stores_before_echo($appButtonDelete));
check('2B app button DTO: id/name/link only, no secrets', $appButtonDto !== '' && strpos($appButtonDto, "'name' =>") !== false && strpos($appButtonDto, "'link' =>") !== false && strpos($appButtonDto, 'token') === false && strpos($appButtonDto, 'password') === false && strpos($appButtonDto, 'secret') === false);

$channelsList = fnSlice($miniapp, 'mini_admin_channels_list');
$channelCreate = fnSlice($miniapp, 'mini_admin_channel_create');
$channelDelete = fnSlice($miniapp, 'mini_admin_channel_delete');
$reportSet = fnSlice($miniapp, 'mini_admin_report_channel_set');
$channelDto = fnSlice($miniapp, 'mini_admin_channel_dto');
foreach (['mini_admin_channels_list' => 'GET', 'mini_admin_channel_create' => 'POST', 'mini_admin_channel_delete' => 'POST', 'mini_admin_report_channel_set' => 'POST'] as $channelFn2b => $channelMethod2b) {
    checkAdminGate($miniapp, $channelFn2b, $channelMethod2b);
}
check('2B channels list: explicit channels columns + report channel setting', $channelsList !== '' && strpos($channelsList, 'SELECT remark, link, linkjoin FROM channels ORDER BY remark, link') !== false && strpos($channelsList, 'SELECT Channel_Report FROM setting LIMIT 1') !== false && strpos($channelsList, 'mini_admin_channel_dto(') !== false && strpos($channelsList, "'report_channel' =>") !== false && strpos($channelsList, 'SELECT *') === false);
check('2B channel create: duplicate link 409, URL linkjoin, explicit INSERT', $channelCreate !== '' && strpos($channelCreate, 'SELECT COUNT(*) FROM channels WHERE link = :link') !== false && strpos($channelCreate, "'channel_exists'") !== false && strpos($channelCreate, 'FILTER_VALIDATE_URL') !== false && strpos($channelCreate, "['http', 'https']") !== false && strpos($channelCreate, 'INSERT INTO channels (link, remark, linkjoin) VALUES (:link, :remark, :linkjoin)') !== false && strpos($channelCreate, "clearSelectCache('channels')") !== false);
check('2B channel delete: keyed single-store, DELETE by link, non-secret audit', $channelDelete !== '' && strpos($channelDelete, 'idempotency_key_required') !== false && strpos($channelDelete, 'mini_idempotency_claim($pdo,') !== false && strpos($channelDelete, 'DELETE FROM channels WHERE link = :link') !== false && strpos($channelDelete, 'rowCount() < 1') !== false && strpos($channelDelete, "'already_deleted'") !== false && strpos($channelDelete, "clearSelectCache('channels')") !== false && strpos($channelDelete, 'logApiRequest($headers,') !== false && strpos($channelDelete, "'admin_channel_delete'") !== false && stores_before_echo($channelDelete));
check('2B report channel set: gate before Telegram sync, sync before persist, validates id/toggles topicid', $reportSet !== '' && strpos($reportSet, 'mini_admin_context()') !== false && strpos($reportSet, 'syncReportTopics(') !== false && strpos($reportSet, 'mini_admin_context()') < strpos($reportSet, 'syncReportTopics(') && strpos($reportSet, "/^-?\\d{1,20}$/") !== false && strpos($reportSet, "UPDATE topicid SET idreport = '0'") !== false && strpos($reportSet, "'report_channel_failed'") !== false && strpos($reportSet, 'http_response_code(502)') !== false && strpos($reportSet, 'UPDATE setting SET Channel_Report = :channel_report') !== false && strpos($reportSet, 'syncReportTopics(') < strpos($reportSet, 'UPDATE setting SET Channel_Report = :channel_report') && strpos($reportSet, "clearSelectCache('setting')") !== false && strpos($reportSet, "clearSelectCache('topicid')") !== false && strpos($reportSet, 'logApiRequest($headers,') !== false && strpos($reportSet, "'admin_report_channel_set'") !== false);
$reportChangeSrc = between($reportSet, 'if ($channelId !== $current)', 'if (!syncReportTopics(');
$reportResetPos = strpos($reportChangeSrc, "UPDATE topicid SET idreport = '0'");
$reportClearPos = strpos($reportChangeSrc, "clearSelectCache('topicid')");
check(
    '2B report channel set: clears topicid cache after reset and before sync',
    $reportChangeSrc !== ''
    && $reportResetPos !== false
    && $reportClearPos !== false
    && $reportResetPos < $reportClearPos
);
check('2B report channel set: loads lang file/overrides without raw update()', $reportSet !== '' && strpos($reportSet, "'/../lang/' . \$adminLang . '.php'") !== false && strpos($reportSet, 'bottext_apply_overrides(') !== false && strpos($reportSet, 'update("setting"') === false && strpos($reportSet, 'SELECT *') === false);
check('2B channel DTO: remark/link/linkjoin only, no secrets', $channelDto !== '' && strpos($channelDto, "'remark' =>") !== false && strpos($channelDto, "'link' =>") !== false && strpos($channelDto, "'linkjoin' =>") !== false && strpos($channelDto, 'token') === false && strpos($channelDto, 'password') === false && strpos($channelDto, 'secret') === false);

// Behavioral: a channel change must clear the topicid select cache that
// api/miniapp.php preloads (errorreport/porsantreport/buyreport) before
// syncReportTopics() reads the just-reset rows; otherwise stale thread ids
// are edited on the new channel and topic recreation is skipped.
$reportTopicHelpers = [
    'getSelectCacheStore' => extractFunction($functions, 'getSelectCacheStore'),
    'clearSelectCache' => extractFunction($functions, 'clearSelectCache'),
    'syncReportTopics' => extractFunction($functions, 'syncReportTopics'),
];
$miniScalarHelper = extractFunction($miniapp, 'mini_scalar_str');
$reportSetFn = extractFunction($miniapp, 'mini_admin_report_channel_set');
if (in_array('', $reportTopicHelpers, true) || $miniScalarHelper === '' || $reportSetFn === '') {
    check('2B report channel cache behavior: helpers extractable', false);
} else {
    foreach ($reportTopicHelpers as $reportHelperName => $reportHelperSrc) {
        if (!function_exists($reportHelperName)) {
            eval($reportHelperSrc);
        }
    }
    if (!function_exists('mini_scalar_str')) {
        eval($miniScalarHelper);
    }
    if (!function_exists('mini_admin_context')) {
        function mini_admin_context(): ?array
        {
            return [
                'user' => ['id' => '7', 'lang' => 'en', 'User_Status' => 'active'],
                'admin' => ['rule' => 'administrator'],
            ];
        }
    }
    if (!function_exists('bottext_apply_overrides')) {
        function bottext_apply_overrides(array &$base, $lang): void {}
    }
    if (!function_exists('logApiRequest')) {
        function logApiRequest($headers, $data, $action): void
        {
            $GLOBALS['reportChannelAudit'][] = [$data, $action];
        }
    }
    if (!function_exists('update')) {
        function update($table, $field, $newValue, $whereField = null, $whereValue = null)
        {
            $GLOBALS['channelUpdates'][] = [$table, $field, $newValue, $whereField, $whereValue];
            return true;
        }
    }
    if (!function_exists('telegram')) {
        function telegram($method, $datas = [], $token = null, $allowEmojiFallback = true)
        {
            $GLOBALS['telegramCalls'][] = ['method' => $method, 'data' => $datas];
            return $GLOBALS['telegramResponse'] ?? null;
        }
    }
    if (!class_exists('MiniReportTopicFakePdo')) {
        class MiniReportTopicFakeStmt
        {
            private $sql;
            private $pdo;
            private $bound = null;

            public function __construct($sql, $pdo)
            {
                $this->sql = (string) $sql;
                $this->pdo = $pdo;
            }

            public function bindParam($param, &$value, $type = null): bool
            {
                $this->bound = &$value;
                return true;
            }

            public function bindValue($param, $value, $type = null): bool
            {
                $this->pdo->boundValue = $value;
                return true;
            }

            public function execute($params = null): bool
            {
                if (strpos($this->sql, "UPDATE topicid SET idreport = '0'") !== false) {
                    foreach (array_keys($GLOBALS['reportTopicRows']) as $report) {
                        $GLOBALS['reportTopicRows'][$report] = '0';
                    }
                } elseif (strpos($this->sql, 'UPDATE setting SET Channel_Report') !== false) {
                    $GLOBALS['reportChannelCurrent'] = (string) $this->pdo->boundValue;
                }
                return true;
            }

            public function fetch($mode = null)
            {
                if (strpos($this->sql, 'SELECT Channel_Report FROM setting') !== false) {
                    return ['Channel_Report' => $GLOBALS['reportChannelCurrent']];
                }
                if (strpos($this->sql, 'SELECT idreport FROM topicid') !== false) {
                    $report = (string) $this->bound;
                    return array_key_exists($report, $GLOBALS['reportTopicRows'])
                        ? ['idreport' => $GLOBALS['reportTopicRows'][$report]]
                        : false;
                }
                return false;
            }
        }
        class MiniReportTopicFakePdo
        {
            public $boundValue = null;

            public function prepare($sql)
            {
                return new MiniReportTopicFakeStmt($sql, $this);
            }
        }
    }
    if (!function_exists('mini_admin_report_channel_set')) {
        eval($reportSetFn);
    }
    $GLOBALS['reportTopicRows'] = [
        'buyreport' => '555',
        'otherservice' => '0',
        'reporttest' => '0',
        'otherreport' => '0',
        'errorreport' => '556',
        'paymentreport' => '0',
        'ticketreport' => '0',
        'porsantreport' => '557',
        'reportnight' => '0',
        'reportcron' => '0',
        'backupfile' => '0',
        'importreport' => '0',
    ];
    $GLOBALS['reportChannelCurrent'] = '-100111';
    $GLOBALS['pdo'] = new MiniReportTopicFakePdo();
    // Preload the per-request cache exactly like api/miniapp.php:155-157.
    select('topicid', 'idreport', 'report', 'errorreport', 'select');
    select('topicid', 'idreport', 'report', 'porsantreport', 'select');
    select('topicid', 'idreport', 'report', 'buyreport', 'select');
    $GLOBALS['telegramCalls'] = [];
    $GLOBALS['channelUpdates'] = [];
    $GLOBALS['telegramResponse'] = ['ok' => true, 'result' => ['message_thread_id' => 888]];
    ob_start();
    mini_admin_report_channel_set(['channel_id' => '-100222'], 'POST');
    $reportRaw = (string) ob_get_clean();
    $reportJson = json_decode($reportRaw, true);
    $reportCreates = 0;
    $reportEdits = 0;
    foreach ($GLOBALS['telegramCalls'] as $reportCall) {
        if (($reportCall['method'] ?? '') === 'createForumTopic') {
            $reportCreates++;
        } elseif (($reportCall['method'] ?? '') === 'editForumTopic') {
            $reportEdits++;
        }
    }
    check(
        '2B report channel cache behavior: recreates every topic instead of editing stale cached ids',
        $reportJson['status'] === true
        && $reportCreates === 12
        && $reportEdits === 0
        && ($GLOBALS['reportChannelCurrent'] ?? '') === '-100222'
        && count($GLOBALS['channelUpdates']) === 12
    );
}

// --- Phase 2B Task 6: frontend admin DTO types + read hooks ---
$adminTypes2b = src($root . '/app-src/src/lib/types.ts');
foreach (['AdminMiniappFeatureKey', 'AdminFeatureSwitchKey', 'AdminCronFeatureKey', 'AdminSettingsGroup', 'AdminSettings', 'AdminBotTextLang', 'AdminBotTextLanguage', 'AdminBotTextItem', 'AdminBotTextsData', 'AdminArticle', 'AdminArticlePage', 'AdminAppButton', 'AdminAppButtonPage', 'AdminChannel', 'AdminChannelsData'] as $typeName2b) {
    check("2B types: {$typeName2b}", strpos($adminTypes2b, "export interface {$typeName2b}") !== false || strpos($adminTypes2b, "export type {$typeName2b}") !== false);
}
$adminQueries2b = src($root . '/app-src/src/lib/queries.ts');
foreach (['useAdminSettings', 'useAdminBotTexts', 'useAdminArticles', 'useAdminArticleDetail', 'useAdminAppButtons', 'useAdminChannels'] as $hookName2b) {
    check("2B queries: {$hookName2b}", strpos($adminQueries2b, "export function {$hookName2b}") !== false);
}
foreach (['adminSettings', 'adminBotTexts', 'adminArticles', 'adminArticleDetail', 'adminAppButtons', 'adminChannels'] as $keyName2b) {
    check("2B queries: {$keyName2b} key array is admin-namespaced", preg_match('/' . preg_quote($keyName2b, '/') . ':\s*(?:\([^)]*\)\s*=>\s*)?\[\'admin\',/', $adminQueries2b) === 1);
}
$adminHook2b = static function (string $source, string $fn): string {
    $start = strpos($source, 'export function ' . $fn . '(');
    if ($start === false) { return ''; }
    $next = strpos($source, "\nexport function ", $start + 1);
    return $next === false ? substr($source, $start) : substr($source, $start, $next - $start);
};
$adminHookSpecs2b = [
    'useAdminSettings' => ['admin_settings_get', []],
    'useAdminBotTexts' => ['admin_bot_texts_get', ['lang: lang || undefined', 'q: q || undefined']],
    'useAdminArticles' => ['admin_articles_list', ['q: q || undefined', 'category: category || undefined', 'page', 'limit']],
    'useAdminArticleDetail' => ['admin_article_detail', ['article_id: articleId']],
    'useAdminAppButtons' => ['admin_app_buttons_list', ['q: q || undefined', 'page', 'limit']],
    'useAdminChannels' => ['admin_channels_list', []],
];
foreach ($adminHookSpecs2b as $adminHookName2b => [$adminActionName2b, $adminPayloadTokens2b]) {
    $adminHookSrc2b = $adminHook2b($adminQueries2b, $adminHookName2b);
    $adminPayloadOk2b = true;
    foreach ($adminPayloadTokens2b as $adminPayloadToken2b) {
        if (strpos($adminHookSrc2b, $adminPayloadToken2b) === false) { $adminPayloadOk2b = false; }
    }
    check("2B queries: {$adminHookName2b} GET payload + staleTime/retry",
        $adminHookSrc2b !== '' && strpos($adminHookSrc2b, "'{$adminActionName2b}'") !== false
        && strpos($adminHookSrc2b, "{ method: 'GET' }") !== false
        && strpos($adminHookSrc2b, 'staleTime: 30_000') !== false
        && strpos($adminHookSrc2b, 'retry: false') !== false && $adminPayloadOk2b);
}
check('2B queries: article detail enabled only for positive id', strpos($adminHook2b($adminQueries2b, 'useAdminArticleDetail'), 'enabled: enabled && articleId > 0') !== false);

// --- Phase 2B Task 7: admin-actions.ts settings/content mutations ---
$adminActions2b = src($root . '/app-src/src/lib/admin-actions.ts');
foreach (['adminSettingsSet', 'adminBotTextSet', 'adminArticleCreate', 'adminArticleUpdate', 'adminArticleDelete', 'adminAppButtonCreate', 'adminAppButtonUpdate', 'adminAppButtonDelete', 'adminChannelCreate', 'adminChannelDelete', 'adminReportChannelSet'] as $fn2b) {
    check("2B admin-actions: {$fn2b}", strpos($adminActions2b, "export async function {$fn2b}(") !== false);
}
foreach (['admin_settings_set', 'admin_bot_texts_set', 'admin_article_create', 'admin_article_update', 'admin_article_delete', 'admin_app_button_create', 'admin_app_button_update', 'admin_app_button_delete', 'admin_channel_create', 'admin_channel_delete', 'admin_report_channel_set'] as $actionLiteral2b) {
    check("2B admin-actions: literal {$actionLiteral2b} once", substr_count($adminActions2b, "'{$actionLiteral2b}'") === 1);
}
check('2B admin-actions: keyed deletes send idempotency_key', substr_count($adminActions2b, 'idempotency_key: resolveIdempotencyKey(idempotencyKey)') === 58 && strpos($adminActions2b, 'function adminArticleDelete(') !== false && strpos($adminActions2b, 'function adminAppButtonDelete(') !== false && strpos($adminActions2b, 'function adminChannelDelete(') !== false);
check('2B admin-actions: no raw crypto.randomUUID', strpos($adminActions2b, 'crypto.randomUUID') === false);
check('2B admin-actions: channel id validation regex', strpos($adminActions2b, '/^-?\\d{1,20}$/') !== false);

// --- Phase 2B Task 8: settings + content admin screens ---
$componentRootMap2b = [
    'admin-settings.tsx' => 'admin-settings',
    'admin-bot-texts.tsx' => 'admin-bot-texts',
    'admin-articles.tsx' => 'admin-articles',
    'admin-app-buttons.tsx' => 'admin-app-buttons',
    'admin-channels.tsx' => 'admin-channels',
];
$componentSources2b = [];
foreach ($componentRootMap2b as $componentFile2b => $testId2b) {
    $componentSrc2b = src($root . '/app-src/src/components/admin/' . $componentFile2b);
    $componentSources2b[$componentFile2b] = $componentSrc2b;
    check("2B component: {$componentFile2b} exists with root testid", $componentSrc2b !== '' && strpos($componentSrc2b, 'data-testid="' . $testId2b . '"') !== false);
}
foreach (['admin-articles.tsx', 'admin-app-buttons.tsx', 'admin-channels.tsx'] as $keyedFile2b) {
    $keyedSrc2b = $componentSources2b[$keyedFile2b];
    check("2B keyed component: {$keyedFile2b} reuses persistent attempt keys", $keyedSrc2b !== '' && strpos($keyedSrc2b, 'persistentIdempotencyKey') !== false && strpos($keyedSrc2b, 'clearIdempotencyKey') !== false && strpos($keyedSrc2b, 'newIdempotencyKey') === false);
}
$adminScreen2b = src($root . '/app-src/src/screens/admin.tsx');
check('2B admin screen: settings and content tabs wired', strpos($adminScreen2b, "id: 'settings'") !== false && strpos($adminScreen2b, "id: 'content'") !== false && strpos($adminScreen2b, '<AdminSettings') !== false && strpos($adminScreen2b, '<AdminBotTexts') !== false && strpos($adminScreen2b, '<AdminArticles') !== false && strpos($adminScreen2b, '<AdminAppButtons') !== false && strpos($adminScreen2b, '<AdminChannels') !== false && strpos($adminScreen2b, "'admin.tabSettings'") !== false && strpos($adminScreen2b, "'admin.tabContent'") !== false);
$i18nSrc2b = src($root . '/app-src/src/lib/i18n.tsx');
foreach (['admin.tabSettings', 'admin.tabContent', 'admin.settingsTitle', 'admin.botTextsTitle', 'admin.articlesTitle', 'admin.appButtonsTitle', 'admin.channelsTitle', 'admin.reportChannelTitle', 'admin.nameExists', 'admin.channelExists', 'admin.alreadyDeleted', 'admin.reportChannelFailed', 'admin.botTextsOverridden', 'admin.botTextsReset'] as $i18nKey2b) {
    check("2B i18n {$i18nKey2b} fa+en", substr_count($i18nSrc2b, "'{$i18nKey2b}'") === 2);
}
$uiSources2b = $adminScreen2b;
foreach ($componentSources2b as $componentSrc2b) { $uiSources2b .= "\n" . $componentSrc2b; }
$usedAdminKeys2b = [];
if (preg_match_all("/'(admin\\.[A-Za-z0-9._]+)'/", $uiSources2b, $usedMatches2b)) { $usedAdminKeys2b = array_values(array_unique($usedMatches2b[1])); }
$missingAdminKeys2b = [];
foreach ($usedAdminKeys2b as $usedKey2b) { if (substr_count($i18nSrc2b, "'{$usedKey2b}'") !== 2) { $missingAdminKeys2b[] = $usedKey2b; } }
check('2B i18n: every admin.* key referenced by settings/content UI exists in fa and en', $usedAdminKeys2b !== [] && $missingAdminKeys2b === []);

// --- Phase 2B Task 8 fix round 1: per-key settings state, pagination clamp, report channel input ---
$adminSettingsFix = src($root . '/app-src/src/components/admin/admin-settings.tsx');
$settingRowStart = strpos($adminSettingsFix, 'function SettingToggle(');
$settingRowEnd = $settingRowStart === false ? false : strpos($adminSettingsFix, 'export function AdminSettings(', $settingRowStart);
$settingRowSrc = ($settingRowStart !== false && $settingRowEnd !== false) ? substr($adminSettingsFix, $settingRowStart, $settingRowEnd - $settingRowStart) : '';
check('2B fix: settings toggles own per-key useMutation state with inline error',
    $settingRowSrc !== ''
    && strpos($settingRowSrc, 'useMutation(') !== false
    && strpos($settingRowSrc, 'adminSettingsSet(') !== false
    && strpos($settingRowSrc, 'role="alert"') !== false
    && strpos($settingRowSrc, 'apiErrorMessage(error, t)') !== false
    && strpos($adminSettingsFix, 'toggleSetting') === false
    && substr_count($adminSettingsFix, 'useMutation(') === 1);
$articlesFix = src($root . '/app-src/src/components/admin/admin-articles.tsx');
$appButtonsFix = src($root . '/app-src/src/components/admin/admin-app-buttons.tsx');
foreach (['admin-articles.tsx' => $articlesFix, 'admin-app-buttons.tsx' => $appButtonsFix] as $pagedFileFix => $pagedSrcFix) {
    check("2B fix: {$pagedFileFix} clamps stale page when server pages shrink",
        $pagedSrcFix !== ''
        && strpos($pagedSrcFix, 'data.pages === 0') !== false
        && strpos($pagedSrcFix, 'data.pages > 0 && page > data.pages') !== false
        && strpos($pagedSrcFix, 'setPage(data.pages)') !== false
        && strpos($pagedSrcFix, 'rows.length === 0 && total === 0') !== false);
}
$channelsFix = src($root . '/app-src/src/components/admin/admin-channels.tsx');
$reportInputStart = strpos($channelsFix, 'id="admin-report-channel-id"');
$reportInputSlice = '';
if ($reportInputStart !== false) {
    $reportInputOpen = strrpos(substr($channelsFix, 0, $reportInputStart), '<Input');
    $reportInputEnd = strpos($channelsFix, '/>', $reportInputStart);
    if ($reportInputOpen !== false && $reportInputEnd !== false) {
        $reportInputSlice = substr($channelsFix, $reportInputOpen, $reportInputEnd - $reportInputOpen);
    }
}
check('2B fix: report channel id input accepts negative IDs (no numeric-only keyboard)',
    $reportInputSlice !== ''
    && strpos($reportInputSlice, 'inputMode="numeric"') === false
    && strpos($reportInputSlice, 'id="admin-report-channel-id"') !== false
    && strpos($reportInputSlice, 'dir="ltr"') !== false);

// --- Phase 2B Task 10: cross-cutting regression sweep ---
$phase2bHandlers = [
    'admin_settings_get' => ['mini_admin_settings_get', 'GET'],
    'admin_settings_set' => ['mini_admin_settings_set', 'POST'],
    'admin_bot_texts_get' => ['mini_admin_bot_texts_get', 'GET'],
    'admin_bot_texts_set' => ['mini_admin_bot_texts_set', 'POST'],
    'admin_articles_list' => ['mini_admin_articles_list', 'GET'],
    'admin_article_detail' => ['mini_admin_article_detail', 'GET'],
    'admin_article_create' => ['mini_admin_article_create', 'POST'],
    'admin_article_update' => ['mini_admin_article_update', 'POST'],
    'admin_article_delete' => ['mini_admin_article_delete', 'POST'],
    'admin_app_buttons_list' => ['mini_admin_app_buttons_list', 'GET'],
    'admin_app_button_create' => ['mini_admin_app_button_create', 'POST'],
    'admin_app_button_update' => ['mini_admin_app_button_update', 'POST'],
    'admin_app_button_delete' => ['mini_admin_app_button_delete', 'POST'],
    'admin_channels_list' => ['mini_admin_channels_list', 'GET'],
    'admin_channel_create' => ['mini_admin_channel_create', 'POST'],
    'admin_channel_delete' => ['mini_admin_channel_delete', 'POST'],
    'admin_report_channel_set' => ['mini_admin_report_channel_set', 'POST'],
];
$phase2bPublic = between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];');
$phase2bDispatch = between($miniapp, 'match ($action) {', '};');
foreach ($phase2bHandlers as $phase2bAction => [$phase2bFn, $phase2bMethod]) {
    $phase2bSlice = fnSlice($miniapp, $phase2bFn);
    check("2B sweep: {$phase2bAction} dispatched once", substr_count($phase2bDispatch, "'{$phase2bAction}' =>") === 1);
    check("2B sweep: {$phase2bAction} not public", strpos($phase2bPublic, $phase2bAction) === false);
    check("2B sweep: {$phase2bAction} method-first {$phase2bMethod}", $phase2bSlice !== '' && strpos($phase2bSlice, "if (\$method !== '{$phase2bMethod}')") !== false && strpos($phase2bSlice, "if (\$method !== '{$phase2bMethod}')") < strpos($phase2bSlice, 'mini_admin_context()'));
    check("2B sweep: {$phase2bAction} 403 not_admin then 402 fresh blocked", $phase2bSlice !== '' && strpos($phase2bSlice, "'msg' => 'not_admin'") !== false && strpos($phase2bSlice, "\$ctx['user']['User_Status']") !== false && strpos($phase2bSlice, 'http_response_code(402)') !== false);
    check("2B sweep: {$phase2bAction} never reads client-supplied user_id", $phase2bSlice !== '' && strpos($phase2bSlice, "\$data['user_id']") === false);
}
foreach (['admin_article_delete', 'admin_app_button_delete', 'admin_channel_delete'] as $phase2bKeyedAction) {
    $phase2bSlice = fnSlice($miniapp, $phase2bHandlers[$phase2bKeyedAction][0]);
    $phase2bKeyPos = strpos($phase2bSlice, 'idempotency_key_required');
    $phase2bClaimPos = strpos($phase2bSlice, 'mini_idempotency_claim');
    check("2B sweep: {$phase2bKeyedAction} empty-key 422 before claim, single store, store before echo, audit", $phase2bSlice !== '' && $phase2bKeyPos !== false && $phase2bClaimPos !== false && $phase2bKeyPos < $phase2bClaimPos && substr_count($phase2bSlice, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($phase2bSlice) && strpos($phase2bSlice, 'logApiRequest($headers,') !== false && strpos($phase2bSlice, "'{$phase2bKeyedAction}'") !== false && strpos($phase2bSlice, "'actor_id' => \$actorId") !== false);
}
foreach (['admin_settings_set', 'admin_bot_texts_set', 'admin_article_delete', 'admin_app_button_delete', 'admin_channel_delete', 'admin_report_channel_set'] as $phase2bActorAction) {
    $phase2bActorSlice = fnSlice($miniapp, $phase2bHandlers[$phase2bActorAction][0]);
    check("2B sweep: {$phase2bActorAction} actor id from fresh context only", $phase2bActorSlice !== '' && strpos($phase2bActorSlice, "\$actorId = (string) (\$ctx['user']['id'] ?? '')") !== false);
}
$phase2bRegion = between($miniapp, 'function mini_admin_feature_switch_map', 'function mini_admin_panel_credential_fields');
$phase2bRegion = str_replace($p3aRegion, '', $phase2bRegion);
// P2a's advanced-settings block legitimately names the OIDC credential columns
// and has its own §B.3 sweep (P2a pin); exclude that block from the Phase 2B
// region so this sweep keeps covering every actual Phase 2B handler.
$phase2bRegion = str_replace(between($miniapp, 'function mini_advanced_setting_groups', 'function mini_admin_bot_texts_get'), '', $phase2bRegion);
check('2B sweep: no legacy update() writer in Phase 2B handlers', $phase2bRegion !== '' && strpos($phase2bRegion, 'update("') === false);
check('2B sweep: no SELECT * in Phase 2B handlers', $phase2bRegion !== '' && strpos($phase2bRegion, 'SELECT *') === false);
check('2B sweep: no generic settings/column discovery or credential columns in Phase 2B handlers', $phase2bRegion !== '' && strpos($phase2bRegion, 'information_schema') === false && strpos($phase2bRegion, 'webhook_secret') === false && strpos($phase2bRegion, 'oidc_client_secret') === false && strpos($phase2bRegion, 'oidc_client_id') === false && strpos($phase2bRegion, 'password_panel') === false && strpos($phase2bRegion, 'url_panel') === false && strpos($phase2bRegion, 'bot_token') === false);
foreach (['mini_admin_settings_dto', 'mini_admin_article_dto', 'mini_admin_app_button_dto', 'mini_admin_channel_dto'] as $phase2bDtoFn) {
    $phase2bDto = fnSlice($miniapp, $phase2bDtoFn);
    check("2B sweep: {$phase2bDtoFn} hides secrets", $phase2bDto !== '' && strpos($phase2bDto, 'token') === false && strpos($phase2bDto, 'password') === false && strpos($phase2bDto, 'secret') === false && strpos($phase2bDto, 'url_panel') === false);
}
$browserSrc2b = src($root . '/tests/browser_mode_regression.php');
$authedLine2b = between($browserSrc2b, '$authedActions = [', '];');
foreach (['admin_settings_get', 'admin_bot_texts_get', 'admin_articles_list', 'admin_article_detail', 'admin_app_buttons_list', 'admin_channels_list'] as $phase2bReadAction) {
    check("2B browser authed: {$phase2bReadAction}", strpos($authedLine2b, "'{$phase2bReadAction}'") !== false);
}
check('2B browser count labels refreshed to 103 authed / 110 token-less', strpos($browserSrc2b, 'all 145 authed actions') !== false && strpos($browserSrc2b, 'all 152 actions') !== false);

// --- Auto-renew technical retry: manual clear paths + DTO allow-list pins ---
$techRenewStatusPos = strpos($renewSrc, 'update("invoice", "Status", "active", "id_invoice", $invoice[\'id_invoice\']);');
$techRenewResetPos = strpos($renewSrc, 'resetAutoExtendRetryBudget($invoice[\'id_invoice\'], $invoice);');
check('auto-renew retry: mini_renew resets the retry episode after success', $techRenewStatusPos !== false && $techRenewResetPos !== false && $techRenewStatusPos < $techRenewResetPos);
$techServiceExtendSrc = between($miniapp, 'function mini_admin_service_extend', 'function mini_admin_service_disable');
$techServiceExtendSelect = between($techServiceExtendSrc, 'SELECT ', ' FROM invoice');
foreach (['auto_extend_attempts', 'auto_extend_last_attempt', 'auto_extend_tech_started_at', 'auto_extend_next_retry_at'] as $techExtendColumn) {
    check('auto-renew retry: admin extend SELECT carries ' . $techExtendColumn, $techServiceExtendSelect !== '' && strpos($techServiceExtendSelect, $techExtendColumn) !== false);
}
$techExtendUpdatePos = strpos($techServiceExtendSrc, 'UPDATE invoice SET name_product = :name_product, price_product = :price_product, Volume = :volume, Service_time = :service_time, Status = :status WHERE id_invoice = :id_invoice');
$techExtendResetPos = strpos($techServiceExtendSrc, 'resetAutoExtendRetryBudget($idInvoice, $invoiceRow);');
$techExtendInsertPos = strpos($techServiceExtendSrc, 'INSERT IGNORE INTO service_other (id_user, username, value, type, time, price, output, status)');
check('auto-renew retry: admin extend resets retry state after successful UPDATE', $techExtendUpdatePos !== false && $techExtendResetPos !== false && $techExtendInsertPos !== false && $techExtendUpdatePos < $techExtendResetPos && $techExtendResetPos < $techExtendInsertPos);
check('auto-renew retry: user DTO keeps its allow-list without tech columns', strpos($autoRenewDtoSrc, 'auto_extend_tech_started_at') === false && strpos($autoRenewDtoSrc, 'auto_extend_next_retry_at') === false);
check('auto-renew retry: admin detail DTO keeps its allow-list without tech columns', strpos($p2t13AdminDto, 'auto_extend_tech_started_at') === false && strpos($p2t13AdminDto, 'auto_extend_next_retry_at') === false);

// --- Phase 2C: accounts, shop settings, deposit settings ---
$accountDto2c = fnSlice($miniapp, 'mini_admin_account_dto');
$accountsList2c = fnSlice($miniapp, 'mini_admin_accounts_list');
$accountCreate2c = fnSlice($miniapp, 'mini_admin_account_create');
$accountUpdate2c = fnSlice($miniapp, 'mini_admin_account_update');
foreach (['mini_admin_accounts_list' => 'GET', 'mini_admin_account_create' => 'POST', 'mini_admin_account_update' => 'POST'] as $accountFn2c => $accountMethod2c) {
    checkAdminGate($miniapp, $accountFn2c, $accountMethod2c);
}
check('2C accounts list: explicit admin columns + DTO, no secret columns', $accountsList2c !== '' && strpos($accountsList2c, 'SELECT id_admin, rule FROM admin') !== false && strpos($accountsList2c, 'mini_admin_account_dto(') !== false && strpos($accountsList2c, 'SELECT *') === false && strpos($accountsList2c, 'username') === false && strpos($accountsList2c, 'password') === false);
check('2C account DTO: id_admin/rule/is_self only, no username/password/secret', $accountDto2c !== '' && strpos($accountDto2c, "'id_admin' =>") !== false && strpos($accountDto2c, "'rule' =>") !== false && strpos($accountDto2c, "'is_self' =>") !== false && strpos($accountDto2c, 'username') === false && strpos($accountDto2c, 'password') === false && strpos($accountDto2c, 'secret') === false && strpos($accountDto2c, 'SELECT *') === false);
check('2C account create: id/rule validation, existing user check, duplicate 409, unusable bcrypt hash', $accountCreate2c !== '' && strpos($accountCreate2c, '/^[1-9]\d{0,19}$/') !== false && strpos($accountCreate2c, "['administrator', 'Seller', 'support']") !== false && strpos($accountCreate2c, 'SELECT id FROM user WHERE id = :id_admin LIMIT 1') !== false && strpos($accountCreate2c, 'SELECT id_admin FROM admin FOR UPDATE') !== false && strpos($accountCreate2c, "'already_exists'") !== false && strpos($accountCreate2c, 'password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT)') !== false && strpos($accountCreate2c, 'INSERT INTO admin (id_admin, username, password, rule) VALUES (:id_admin, :username, :password, :rule)') !== false && strpos($accountCreate2c, "bindValue(':username', \$idAdmin") !== false && strpos($accountCreate2c, 'beginTransaction()') !== false && strpos($accountCreate2c, 'commit()') !== false && strpos($accountCreate2c, 'rollBack()') !== false && strpos($accountCreate2c, "clearSelectCache('admin')") !== false && strpos($accountCreate2c, 'logApiRequest($headers,') !== false && strpos($accountCreate2c, "'admin_account_create'") !== false && strpos($accountCreate2c, 'SELECT *') === false && strpos($accountCreate2c, "\$data['password']") === false && strpos($accountCreate2c, "\$data['username']") === false);
$accountCreateAudit2c = between($accountCreate2c, 'logApiRequest($headers,', "'admin_account_create'");
check('2C account create: audit/meta carries no password/username', $accountCreateAudit2c !== '' && strpos($accountCreateAudit2c, 'password') === false && strpos($accountCreateAudit2c, 'username') === false && strpos($accountCreateAudit2c, "'id_admin' => \$idAdmin") !== false && strpos($accountCreateAudit2c, "'rule' => \$rule") !== false && strpos($accountCreateAudit2c, "'actor_id' => \$actorId") !== false);
check('2C account update: rule-only UPDATE, atomic self-demote + last-admin guards, no password/username writes', $accountUpdate2c !== '' && strpos($accountUpdate2c, 'SELECT id_admin, rule FROM admin FOR UPDATE') !== false && strpos($accountUpdate2c, 'UPDATE admin SET rule = :rule WHERE TRIM(id_admin) = :id_admin') !== false && strpos($accountUpdate2c, '$idAdmin === trim($actorId)') !== false && strpos($accountUpdate2c, "'cannot_demote_self'") !== false && strpos($accountUpdate2c, "'last_administrator'") !== false && strpos($accountUpdate2c, "'not_found'") !== false && strpos($accountUpdate2c, 'beginTransaction()') !== false && strpos($accountUpdate2c, 'commit()') !== false && strpos($accountUpdate2c, 'rollBack()') !== false && strpos($accountUpdate2c, "clearSelectCache('admin')") !== false && strpos($accountUpdate2c, 'logApiRequest($headers,') !== false && strpos($accountUpdate2c, "'admin_account_update'") !== false && strpos($accountUpdate2c, 'UPDATE admin SET password') === false && strpos($accountUpdate2c, 'UPDATE admin SET username') === false && strpos($accountUpdate2c, 'SELECT *') === false);
check('2C account actor ids come from fresh context', strpos($accountCreate2c, "\$actorId = (string) (\$ctx['user']['id'] ?? '')") !== false && strpos($accountUpdate2c, "\$actorId = (string) (\$ctx['user']['id'] ?? '')") !== false);
$accountDelete2c = fnSlice($miniapp, 'mini_admin_account_delete');
checkAdminGate($miniapp, 'mini_admin_account_delete', 'POST');
check('2C account delete: keyed 422-before-claim, single store, store-before-echo, non-secret audit', $accountDelete2c !== '' && strpos($accountDelete2c, 'mini_idempotency_key($data)') !== false && strpos($accountDelete2c, 'mini_idempotency_key($data)') < strpos($accountDelete2c, 'mini_idempotency_claim') && strpos($accountDelete2c, 'idempotency_key_required') !== false && strpos($accountDelete2c, 'idempotency_key_required') < strpos($accountDelete2c, 'mini_idempotency_claim') && strpos($accountDelete2c, "mini_idempotency_claim(\$pdo, \$actorId, 'admin_account_delete', \$idemKey)") !== false && substr_count($accountDelete2c, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($accountDelete2c) && strpos($accountDelete2c, 'logApiRequest($headers,') !== false && strpos($accountDelete2c, "'admin_account_delete'") !== false && strpos($accountDelete2c, "\$actorId = (string) (\$ctx['user']['id'] ?? '')") !== false && strpos($accountDelete2c, "'id_admin' => \$idAdmin") !== false);
check('2C account delete: no username/password read or returned, deleted DTO', $accountDelete2c !== '' && strpos($accountDelete2c, 'SELECT *') === false && strpos($accountDelete2c, 'username') === false && strpos($accountDelete2c, 'password') === false && strpos($accountDelete2c, "['deleted' => true]") !== false);
check('2C account delete: atomic self + last-administrator guardrails, rowCount conflict', $accountDelete2c !== '' && strpos($accountDelete2c, 'SELECT id_admin, rule FROM admin FOR UPDATE') !== false && strpos($accountDelete2c, 'beginTransaction()') !== false && strpos($accountDelete2c, '$idAdmin === trim($actorId)') !== false && strpos($accountDelete2c, "'cannot_delete_self'") !== false && strpos($accountDelete2c, "'last_administrator'") !== false && strpos($accountDelete2c, 'DELETE FROM admin WHERE TRIM(id_admin) = :id_admin') !== false && strpos($accountDelete2c, 'rowCount() !== 1') !== false && strpos($accountDelete2c, "'already_deleted'") !== false && strpos($accountDelete2c, 'rollBack()') !== false && strpos($accountDelete2c, "clearSelectCache('admin')") !== false);

$shopMap2c = fnSlice($miniapp, 'mini_admin_shop_switch_map');
$shopWrite2c = fnSlice($miniapp, 'mini_admin_shop_setting_write');
$shopDto2c = fnSlice($miniapp, 'mini_admin_shop_settings_dto');
$shopRead2c = fnSlice($miniapp, 'mini_admin_shop_settings_read');
$shopGet2c = fnSlice($miniapp, 'mini_admin_shop_settings_get');
$shopSet2c = fnSlice($miniapp, 'mini_admin_shop_settings_set');
checkAdminGate($miniapp, 'mini_admin_shop_settings_get', 'GET');
checkAdminGate($miniapp, 'mini_admin_shop_settings_set', 'POST');
check('2C shop map: 12 explicit shop/setting switches with defaults', $shopMap2c !== '' && substr_count($shopMap2c, "['store' =>") === 12 && strpos($shopMap2c, "'globalsale' => ['store' => 'shopSetting', 'name' => 'statusglobalsale', 'on' => 'onglobalsale', 'off' => 'offglobalsale', 'default_on' => false]") !== false && strpos($shopMap2c, "'discount_code_entry' => ['store' => 'shopSetting', 'name' => 'statusdiscountcode', 'on' => 'ondiscountcode', 'off' => 'offdiscountcode', 'default_on' => true]") !== false && strpos($shopMap2c, "'general_category' => ['store' => 'setting', 'name' => 'statuscategorygenral', 'on' => 'oncategorys', 'off' => 'offcategorys', 'default_on' => false]") !== false && strpos($shopMap2c, "'category_time' => ['store' => 'setting', 'name' => 'statuscategory', 'on' => 'oncategory', 'off' => 'offcategory', 'default_on' => false]") !== false);
check('2C shop read: explicit columns, fixed IN list, no SELECT *', $shopRead2c !== '' && strpos($shopRead2c, 'SELECT statuscategorygenral, statuscategory FROM setting LIMIT 1') !== false && strpos($shopRead2c, "SELECT Namevalue, value FROM shopSetting WHERE Namevalue IN ('statusglobalsale', 'globalsalepercent', 'statusdiscountcode', 'statusextra', 'statusdirectpabuy', 'statustimeextra', 'statusdisorder', 'statuschangeservice', 'statusshowprice', 'configshow', 'backserviecstatus')") !== false && strpos($shopRead2c, 'mini_admin_shop_settings_dto(') !== false && strpos($shopRead2c, 'SELECT *') === false);
check('2C shop DTO: 13 allow-listed keys, defaults aware, no secrets', $shopDto2c !== '' && strpos($shopDto2c, "\$result = ['globalsale_percent' => \$percent]") !== false && strpos($shopDto2c, 'mini_admin_shop_switch_map()') !== false && strpos($shopDto2c, "'default_on'") !== false && strpos($shopDto2c, 'normalize_non_negative_amount(') !== false && strpos($shopDto2c, 'token') === false && strpos($shopDto2c, 'password') === false && strpos($shopDto2c, 'secret') === false && strpos($shopDto2c, 'SELECT *') === false);
check('2C shop get: gate + read helper + 404', $shopGet2c !== '' && strpos($shopGet2c, 'mini_admin_shop_settings_read($pdo)') !== false && strpos($shopGet2c, 'http_response_code(404)') !== false && strpos($shopGet2c, "'obj' => \$snapshot") !== false);
check('2C shop set: explicit key/value allow-lists, no request column/name SQL', $shopSet2c !== '' && strpos($shopSet2c, "\$key === 'globalsale_percent'") !== false && strpos($shopSet2c, 'mini_admin_shop_switch_map()') !== false && strpos($shopSet2c, "!array_key_exists('value', \$data) || !is_scalar(\$data['value'])") !== false && strpos($shopSet2c, 'filter_var($valueRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)') !== false && strpos($shopSet2c, 'UPDATE setting SET {$column} = :value') !== false && strpos($shopSet2c, 'mini_admin_shop_setting_write($pdo,') !== false && strpos($shopSet2c, "'admin_shop_settings_set'") !== false && strpos($shopSet2c, "'actor_id' => \$actorId") !== false && strpos($shopSet2c, 'information_schema') === false && strpos($shopSet2c, 'update("setting') === false && strpos($shopSet2c, 'update("shopSetting') === false && strpos($shopSet2c, '$data[\'column\']') === false && strpos($shopSet2c, 'setShopSettingValue(') === false);
check('2C shop write helper: prepared select/update/insert for missing lazy rows, no generic writer', $shopWrite2c !== '' && strpos($shopWrite2c, 'SELECT value FROM shopSetting WHERE Namevalue = :namevalue LIMIT 1') !== false && strpos($shopWrite2c, 'UPDATE shopSetting SET value = :value WHERE Namevalue = :namevalue') !== false && strpos($shopWrite2c, 'INSERT INTO shopSetting (Namevalue, value) VALUES (:namevalue, :value)') !== false && strpos($shopWrite2c, "clearSelectCache('shopSetting')") !== false && strpos($shopWrite2c, 'update("') === false && strpos($shopWrite2c, 'SELECT *') === false);

$depositMap2c = fnSlice($miniapp, 'mini_admin_deposit_limit_map');
$depositGroup2c = fnSlice($miniapp, 'mini_admin_deposit_group_values');
$depositWrite2c = fnSlice($miniapp, 'mini_admin_deposit_paysetting_write');
$depositDto2c = fnSlice($miniapp, 'mini_admin_deposit_settings_dto');
$depositRead2c = fnSlice($miniapp, 'mini_admin_deposit_settings_read');
$depositGet2c = fnSlice($miniapp, 'mini_admin_deposit_settings_get');
$depositSet2c = fnSlice($miniapp, 'mini_admin_deposit_settings_set');
checkAdminGate($miniapp, 'mini_admin_deposit_settings_get', 'GET');
checkAdminGate($miniapp, 'mini_admin_deposit_settings_set', 'POST');
check('2C deposit limit map: 4 explicit PaySetting rows', $depositMap2c !== '' && strpos($depositMap2c, "'daily_limit' => 'dailydepositlimit'") !== false && strpos($depositMap2c, "'wallet_limit' => 'maxwalletbalance'") !== false && strpos($depositMap2c, "'balance_min' => 'minbalance'") !== false && strpos($depositMap2c, "'balance_max' => 'maxbalance'") !== false && substr_count($depositMap2c, "=> '") === 4);
check('2C deposit group decoder: array/JSON/scalar allusers fallback', $depositGroup2c !== '' && strpos($depositGroup2c, 'is_array($rawValue)') !== false && strpos($depositGroup2c, 'json_decode(') !== false && strpos($depositGroup2c, 'normalize_non_negative_amount($rawValue)') !== false && strpos($depositGroup2c, "['allusers' => \$scalar]") !== false && strpos($depositGroup2c, 'SELECT') === false);
check('2C deposit read: explicit columns + fixed IN list, no SELECT *', $depositRead2c !== '' && strpos($depositRead2c, 'SELECT timeauto_not_verify FROM setting LIMIT 1') !== false && strpos($depositRead2c, "SELECT NamePay, ValuePay FROM PaySetting WHERE NamePay IN ('autoconfirmcart', 'autoconfirmmax', 'Exception_auto_cart', 'dailydepositlimit', 'maxwalletbalance', 'minbalance', 'maxbalance')") !== false && strpos($depositRead2c, 'mini_admin_deposit_settings_dto(') !== false && strpos($depositRead2c, 'SELECT *') === false && strpos($depositRead2c, 'password') === false && strpos($depositRead2c, 'token') === false && strpos($depositRead2c, 'secret') === false);
$depositDtoMissing2c = [];
foreach (['autoconfirm_cart', 'autoconfirm_max', 'autoconfirm_minutes', 'excluded_user_ids', 'daily_limit', 'wallet_limit', 'balance_min', 'balance_max'] as $depositDtoKey2c) {
    if (strpos($depositDto2c, "'{$depositDtoKey2c}' =>") === false) { $depositDtoMissing2c[] = $depositDtoKey2c; }
}
check('2C deposit DTO: 8 allow-listed keys + role maps, no secrets', $depositDto2c !== '' && $depositDtoMissing2c === [] && strpos($depositDto2c, 'resolve_group_limit(') !== false && strpos($depositDto2c, 'token') === false && strpos($depositDto2c, 'password') === false && strpos($depositDto2c, 'secret') === false && strpos($depositDto2c, 'url_panel') === false && strpos($depositDto2c, 'bot_token') === false && strpos($depositDto2c, 'SELECT *') === false);
check('2C deposit get: gate + read helper + 404', $depositGet2c !== '' && strpos($depositGet2c, 'mini_admin_deposit_settings_read($pdo)') !== false && strpos($depositGet2c, 'http_response_code(404)') !== false && strpos($depositGet2c, "'obj' => \$snapshot") !== false);
check('2C deposit set: explicit key allow-list, validation, no request column', $depositSet2c !== '' && strpos($depositSet2c, "['autoconfirm_cart', 'autoconfirm_max', 'autoconfirm_minutes', 'exclusion_add', 'exclusion_remove', 'daily_limit', 'wallet_limit', 'balance_min', 'balance_max']") !== false && strpos($depositSet2c, "!array_key_exists('value', \$data) || !is_scalar(\$data['value'])") !== false && strpos($depositSet2c, 'filter_var($valueRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)') !== false && strpos($depositSet2c, "? 'onauto' : 'offauto'") !== false && strpos($depositSet2c, 'normalize_non_negative_amount($amountRaw)') !== false && strpos($depositSet2c, '$amount > 2147483647') !== false && strpos($depositSet2c, "['f', 'n', 'n2', 'allusers']") !== false && strpos($depositSet2c, 'mini_admin_deposit_limit_map()') !== false && strpos($depositSet2c, 'mini_admin_deposit_group_values(') !== false && strpos($depositSet2c, "foreach (['f', 'n', 'n2'] as \$allRole)") !== false && strpos($depositSet2c, "\$values['allusers'] = \$amount") !== false && strpos($depositSet2c, '$values[$role] = $amount') !== false && strpos($depositSet2c, 'json_encode($values)') !== false && strpos($depositSet2c, 'UPDATE setting SET timeauto_not_verify = :value') !== false && strpos($depositSet2c, "clearSelectCache('setting')") !== false && strpos($depositSet2c, "'admin_deposit_settings_set'") !== false && strpos($depositSet2c, "\$logMeta['actor_id'] = \$actorId") !== false && strpos($depositSet2c, 'information_schema') === false && strpos($depositSet2c, 'update("setting') === false && strpos($depositSet2c, 'update("PaySetting') === false && strpos($depositSet2c, 'admin_deposit_group_save(') === false && strpos($depositSet2c, '$data[\'column\']') === false);
check('2C deposit set: exclusions validate existing user and idempotent add/remove', $depositSet2c !== '' && strpos($depositSet2c, 'SELECT id FROM user WHERE id = :target_user_id LIMIT 1') !== false && strpos($depositSet2c, "'Exception_auto_cart'") !== false && strpos($depositSet2c, "'exclusion_add'") !== false && strpos($depositSet2c, "'exclusion_remove'") !== false && strpos($depositSet2c, "mini_admin_deposit_paysetting_write(\$pdo, 'Exception_auto_cart'") !== false && strpos($depositSet2c, 'array_values(array_unique(') !== false && strpos($depositSet2c, "\$logMeta['target_user_id'] = \$targetUserId") !== false);
check('2C deposit write helper: prepared single-row update + cache clear, no generic writer', $depositWrite2c !== '' && strpos($depositWrite2c, 'UPDATE PaySetting SET ValuePay = :value WHERE NamePay = :namepay') !== false && strpos($depositWrite2c, "clearSelectCache('PaySetting')") !== false && strpos($depositWrite2c, 'update("') === false && strpos($depositWrite2c, 'SELECT *') === false);

// --- Phase 2C Task 5: frontend admin DTO types + read hooks ---
$adminTypes2c = src($root . '/app-src/src/lib/types.ts');
foreach (['AdminAccountRule', 'AdminAccount', 'AdminAccountsData', 'AdminShopSettingKey', 'AdminShopSettings', 'AdminDepositRole', 'AdminDepositLimitGroup', 'AdminDepositLimitKey', 'AdminDepositSettings'] as $typeName2c) {
    check("2C types: {$typeName2c}", strpos($adminTypes2c, "export interface {$typeName2c}") !== false || strpos($adminTypes2c, "export type {$typeName2c}") !== false);
}
check('2C types: AdminShopSettings carries globalsale_percent number and 12 bools', strpos($adminTypes2c, 'globalsale_percent: number') !== false && strpos($adminTypes2c, 'discount_code_entry: boolean') !== false && strpos($adminTypes2c, 'refund_button: boolean') !== false);
check('2C types: AdminDepositSettings carries all 8 keys and role maps', strpos($adminTypes2c, 'autoconfirm_cart: boolean') !== false && strpos($adminTypes2c, 'excluded_user_ids: string[]') !== false && strpos($adminTypes2c, 'daily_limit: AdminDepositLimitGroup') !== false && strpos($adminTypes2c, 'balance_max: AdminDepositLimitGroup') !== false);
$adminQueries2c = src($root . '/app-src/src/lib/queries.ts');
foreach (['useAdminAccounts', 'useAdminShopSettings', 'useAdminDepositSettings'] as $hookName2c) {
    check("2C queries: {$hookName2c}", strpos($adminQueries2c, "export function {$hookName2c}(") !== false);
}
foreach (['adminAccounts', 'adminShopSettings', 'adminDepositSettings'] as $keyName2c) {
    check("2C queries: {$keyName2c} key array is admin-namespaced", preg_match('/' . preg_quote($keyName2c, '/') . ':\s*\(\)\s*=>\s*\[\'admin\',/', $adminQueries2c) === 1);
}
$adminHook2c = static function (string $source, string $fn): string {
    $start = strpos($source, 'export function ' . $fn . '(');
    if ($start === false) { return ''; }
    $next = strpos($source, "\nexport function ", $start + 1);
    return $next === false ? substr($source, $start) : substr($source, $start, $next - $start);
};
$adminHookSpecs2c = ['useAdminAccounts' => 'admin_accounts_list', 'useAdminShopSettings' => 'admin_shop_settings_get', 'useAdminDepositSettings' => 'admin_deposit_settings_get'];
foreach ($adminHookSpecs2c as $adminHookName2c => $adminActionName2c) {
    $adminHookSrc2c = $adminHook2c($adminQueries2c, $adminHookName2c);
    check("2C queries: {$adminHookName2c} GET payload + staleTime/retry",
        $adminHookSrc2c !== '' && strpos($adminHookSrc2c, "'{$adminActionName2c}'") !== false
        && strpos($adminHookSrc2c, "{ method: 'GET' }") !== false
        && strpos($adminHookSrc2c, 'staleTime: 30_000') !== false
        && strpos($adminHookSrc2c, 'retry: false') !== false
        && strpos($adminHookSrc2c, '{}') !== false);
}

// --- Phase 2C Task 6: admin-actions.ts account/shop/deposit mutations ---
$adminActions2c = src($root . '/app-src/src/lib/admin-actions.ts');
foreach (['adminAccountCreate', 'adminAccountUpdate', 'adminAccountDelete', 'adminShopSettingsSet', 'adminDepositSettingsSet'] as $fn2c) {
    check("2C admin-actions: {$fn2c}", strpos($adminActions2c, "export async function {$fn2c}(") !== false);
}
foreach (['admin_account_create', 'admin_account_update', 'admin_account_delete', 'admin_shop_settings_set', 'admin_deposit_settings_set'] as $actionLiteral2c) {
    check("2C admin-actions: literal {$actionLiteral2c} once", substr_count($adminActions2c, "'{$actionLiteral2c}'") === 1);
}
check('2C admin-actions: account id regex and rule allow-list', strpos($adminActions2c, '/^[1-9]\\d{0,19}$/') !== false && strpos($adminActions2c, "['administrator', 'Seller', 'support']") !== false);
check('2C admin-actions: keyed account delete uses resolveIdempotencyKey', substr_count($adminActions2c, 'idempotency_key: resolveIdempotencyKey(idempotencyKey)') === 58 && strpos($adminActions2c, 'function adminAccountDelete(') !== false);
check('2C admin-actions: shop/deposit guards and returns, no raw crypto.randomUUID', strpos($adminActions2c, 'crypto.randomUUID') === false && strpos($adminActions2c, 'return response.obj') !== false && strpos($adminActions2c, 'adminDepositSettingsSet') !== false);

// --- Phase 2C Task 7: account/shop/deposit admin screens ---
$componentRootMap2c = [
    'admin-accounts.tsx' => 'admin-accounts',
    'admin-shop-settings.tsx' => 'admin-shop-settings',
    'admin-deposit-settings.tsx' => 'admin-deposit-settings',
];
$componentSources2c = [];
foreach ($componentRootMap2c as $componentFile2c => $testId2c) {
    $componentSrc2c = src($root . '/app-src/src/components/admin/' . $componentFile2c);
    $componentSources2c[$componentFile2c] = $componentSrc2c;
    check("2C component: {$componentFile2c} exists with root testid", $componentSrc2c !== '' && strpos($componentSrc2c, 'data-testid="' . $testId2c . '"') !== false);
}
$accountsSrc2c = $componentSources2c['admin-accounts.tsx'];
check('2C accounts component: create/edit/keyed delete with persistent attempt keys and self guard', $accountsSrc2c !== '' && strpos($accountsSrc2c, 'useAdminAccounts(true)') !== false && strpos($accountsSrc2c, 'adminAccountCreate(') !== false && strpos($accountsSrc2c, 'adminAccountUpdate(') !== false && strpos($accountsSrc2c, 'adminAccountDelete(') !== false && strpos($accountsSrc2c, 'persistentIdempotencyKey(') !== false && strpos($accountsSrc2c, 'clearIdempotencyKey(') !== false && strpos($accountsSrc2c, 'newIdempotencyKey') === false && strpos($accountsSrc2c, 'is_self') !== false && strpos($accountsSrc2c, 'data-testid="admin-account-create"') !== false && strpos($accountsSrc2c, 'id="admin-account-id"') !== false && strpos($accountsSrc2c, 'id="admin-account-rule"') !== false && strpos($accountsSrc2c, 'id="admin-account-edit-rule"') !== false && strpos($accountsSrc2c, 'data-testid="admin-account-save-rule"') !== false);
$shopSrc2c = $componentSources2c['admin-shop-settings.tsx'];
check('2C shop component: explicit key list, per-row mutation state, percent save', $shopSrc2c !== '' && strpos($shopSrc2c, 'useAdminShopSettings(true)') !== false && strpos($shopSrc2c, 'adminShopSettingsSet(') !== false && substr_count($shopSrc2c, "'admin.shopSetting.") >= 13 && strpos($shopSrc2c, 'data-testid={`admin-shop-setting-${item.key}`}') !== false && strpos($shopSrc2c, 'id="admin-shop-sale-percent"') !== false && strpos($shopSrc2c, 'data-testid="admin-shop-sale-percent-save"') !== false && strpos($shopSrc2c, 'useMutation(') !== false);
$depositSrc2c = $componentSources2c['admin-deposit-settings.tsx'];
check('2C deposit component: toggle/scalar/exclusion/limit controls wired', $depositSrc2c !== '' && strpos($depositSrc2c, 'useAdminDepositSettings(true)') !== false && strpos($depositSrc2c, 'adminDepositSettingsSet(') !== false && strpos($depositSrc2c, 'data-testid="admin-deposit-setting-autoconfirm_cart"') !== false && strpos($depositSrc2c, 'id="admin-deposit-autoconfirm-max"') !== false && strpos($depositSrc2c, 'id="admin-deposit-minutes"') !== false && strpos($depositSrc2c, 'id="admin-deposit-exclusion-id"') !== false && strpos($depositSrc2c, 'id="admin-deposit-limit-key"') !== false && strpos($depositSrc2c, 'id="admin-deposit-limit-role"') !== false && strpos($depositSrc2c, 'id="admin-deposit-limit-value"') !== false && strpos($depositSrc2c, 'data-testid="admin-deposit-limit-save"') !== false);
$adminScreen2c = src($root . '/app-src/src/screens/admin.tsx');
check('2C admin screen: Settings composes shop/deposit; Accounts tab wired', $adminScreen2c !== '' && strpos($adminScreen2c, "id: 'accounts'") !== false && strpos($adminScreen2c, '<AdminAccounts') !== false && strpos($adminScreen2c, '<AdminShopSettings') !== false && strpos($adminScreen2c, '<AdminDepositSettings') !== false && strpos($adminScreen2c, "'admin.tabAccounts'") !== false && strpos($adminScreen2c, "tab === 'accounts'") !== false && strpos($adminScreen2c, "type AdminTab = 'overview' | 'notifications' | 'users' | 'orders' | 'payments'") !== false);
$i18nSrc2c = src($root . '/app-src/src/lib/i18n.tsx');
$i18nRequired2c = [
    'admin.tabAccounts', 'admin.accountsTitle', 'admin.shopSettingsTitle', 'admin.depositSettingsTitle',
    'admin.accountId', 'admin.accountRule', 'admin.accountSelf', 'admin.accountAdd', 'admin.accountEdit',
    'admin.accountSaveRole', 'admin.accountDelete', 'admin.accountDeleteTitle', 'admin.accountDeleteDesc',
    'admin.accountExists', 'admin.accountCannotModifySelf', 'admin.accountLastAdministrator', 'admin.accountNotFound',
    'admin.accountEmpty', 'admin.accountEmptyDesc', 'admin.accountRole.administrator', 'admin.accountRole.Seller', 'admin.accountRole.support',
    'admin.shopSalePercentSave',
    'admin.shopSetting.globalsale', 'admin.shopSetting.globalsale_percent', 'admin.shopSetting.discount_code_entry',
    'admin.shopSetting.extra_volume', 'admin.shopSetting.direct_buy', 'admin.shopSetting.time_extra',
    'admin.shopSetting.disorder_report', 'admin.shopSetting.general_category', 'admin.shopSetting.category_time',
    'admin.shopSetting.change_service_status', 'admin.shopSetting.show_price', 'admin.shopSetting.show_config', 'admin.shopSetting.refund_button',
    'admin.depositSetting.autoconfirm_cart', 'admin.depositSetting.autoconfirm_max', 'admin.depositSetting.autoconfirm_minutes',
    'admin.depositExclusionsTitle', 'admin.depositExclusionPlaceholder', 'admin.depositExclusionAdd', 'admin.depositExclusionsEmpty', 'admin.depositExclusionRemove',
    'admin.depositLimitsTitle', 'admin.depositLimitKey', 'admin.depositLimitRole', 'admin.depositLimitValue',
    'admin.depositLimit.daily_limit', 'admin.depositLimit.wallet_limit', 'admin.depositLimit.balance_min', 'admin.depositLimit.balance_max',
    'admin.depositRole.f', 'admin.depositRole.n', 'admin.depositRole.n2', 'admin.depositRole.allusers',
];
foreach ($i18nRequired2c as $i18nKey2c) {
    check("2C i18n {$i18nKey2c} fa+en", substr_count($i18nSrc2c, "'{$i18nKey2c}'") === 2);
}
$usedAdminKeys2c = [];
if (preg_match_all("/'(admin\\.[A-Za-z0-9._]+)'/", $adminScreen2c . "\n" . implode("\n", $componentSources2c), $usedMatches2c)) { $usedAdminKeys2c = array_values(array_unique($usedMatches2c[1])); }
$missingAdminKeys2c = [];
foreach ($usedAdminKeys2c as $usedKey2c) { if (substr_count($i18nSrc2c, "'{$usedKey2c}'") !== 2) { $missingAdminKeys2c[] = $usedKey2c; } }
check('2C i18n: every admin.* key referenced by Settings/Accounts UI exists in fa and en', $usedAdminKeys2c !== [] && $missingAdminKeys2c === []);

// --- Phase 2C Task 9: cross-cutting regression sweep ---
$phase2cHandlers = [
    'admin_accounts_list' => ['mini_admin_accounts_list', 'GET'],
    'admin_account_create' => ['mini_admin_account_create', 'POST'],
    'admin_account_update' => ['mini_admin_account_update', 'POST'],
    'admin_account_delete' => ['mini_admin_account_delete', 'POST'],
    'admin_shop_settings_get' => ['mini_admin_shop_settings_get', 'GET'],
    'admin_shop_settings_set' => ['mini_admin_shop_settings_set', 'POST'],
    'admin_deposit_settings_get' => ['mini_admin_deposit_settings_get', 'GET'],
    'admin_deposit_settings_set' => ['mini_admin_deposit_settings_set', 'POST'],
];
$phase2cPublic = between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];');
$phase2cDispatch = between($miniapp, 'match ($action) {', '};');
foreach ($phase2cHandlers as $phase2cAction => [$phase2cFn, $phase2cMethod]) {
    $phase2cSlice = fnSlice($miniapp, $phase2cFn);
    check("2C sweep: {$phase2cAction} dispatched once", substr_count($phase2cDispatch, "'{$phase2cAction}' =>") === 1);
    check("2C sweep: {$phase2cAction} not public", strpos($phase2cPublic, $phase2cAction) === false);
    check("2C sweep: {$phase2cAction} method-first {$phase2cMethod}", $phase2cSlice !== '' && strpos($phase2cSlice, "if (\$method !== '{$phase2cMethod}')") !== false && strpos($phase2cSlice, "if (\$method !== '{$phase2cMethod}')") < strpos($phase2cSlice, 'mini_admin_context()'));
    check("2C sweep: {$phase2cAction} 403 not_admin then 402 fresh blocked", $phase2cSlice !== '' && strpos($phase2cSlice, "'msg' => 'not_admin'") !== false && strpos($phase2cSlice, "\$ctx['user']['User_Status']") !== false && strpos($phase2cSlice, 'http_response_code(402)') !== false);
    check("2C sweep: {$phase2cAction} never reads client-supplied user_id", $phase2cSlice !== '' && strpos($phase2cSlice, "\$data['user_id']") === false);
}
$phase2cDeleteSlice = fnSlice($miniapp, 'mini_admin_account_delete');
$phase2cKeyPos = strpos($phase2cDeleteSlice, 'idempotency_key_required');
$phase2cClaimPos = strpos($phase2cDeleteSlice, 'mini_idempotency_claim');
check('2C sweep: admin_account_delete empty-key 422 before claim, single store, store before echo, audit', $phase2cDeleteSlice !== '' && strpos($phase2cDeleteSlice, 'mini_idempotency_key($data)') !== false && $phase2cKeyPos !== false && $phase2cClaimPos !== false && $phase2cKeyPos < $phase2cClaimPos && substr_count($phase2cDeleteSlice, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($phase2cDeleteSlice) && strpos($phase2cDeleteSlice, 'logApiRequest($headers,') !== false && strpos($phase2cDeleteSlice, "'admin_account_delete'") !== false && strpos($phase2cDeleteSlice, "'actor_id' => \$actorId") !== false);
foreach (['admin_account_create', 'admin_account_update', 'admin_account_delete', 'admin_shop_settings_set', 'admin_deposit_settings_set'] as $phase2cActorAction) {
    $phase2cActorSlice = fnSlice($miniapp, $phase2cHandlers[$phase2cActorAction][0]);
    check("2C sweep: {$phase2cActorAction} actor id from fresh context only", $phase2cActorSlice !== '' && strpos($phase2cActorSlice, "\$actorId = (string) (\$ctx['user']['id'] ?? '')") !== false);
}
$phase2cRegion = between($miniapp, 'function mini_admin_account_dto', 'function mini_admin_panel_credential_fields');
$phase2cRegion = str_replace($p3aRegion, '', $phase2cRegion);
check('2C sweep: no legacy update() writer in Phase 2C handlers', $phase2cRegion !== '' && strpos($phase2cRegion, 'update("') === false);
check('2C sweep: no SELECT * in Phase 2C handlers', $phase2cRegion !== '' && strpos($phase2cRegion, 'SELECT *') === false);
check('2C sweep: no generic settings/shop/deposit writers or column discovery', $phase2cRegion !== '' && strpos($phase2cRegion, 'information_schema') === false && strpos($phase2cRegion, 'setShopSettingValue(') === false && strpos($phase2cRegion, 'admin_deposit_group_save(') === false);
check('2C sweep: no credential columns referenced in Phase 2C handlers', $phase2cRegion !== '' && strpos($phase2cRegion, 'webhook_secret') === false && strpos($phase2cRegion, 'oidc_client_secret') === false && strpos($phase2cRegion, 'oidc_client_id') === false && strpos($phase2cRegion, 'password_panel') === false && strpos($phase2cRegion, 'url_panel') === false && strpos($phase2cRegion, 'bot_token') === false);
foreach (['mini_admin_account_dto', 'mini_admin_shop_settings_dto', 'mini_admin_deposit_settings_dto'] as $phase2cDtoFn) {
    $phase2cDto = fnSlice($miniapp, $phase2cDtoFn);
    check("2C sweep: {$phase2cDtoFn} hides secrets", $phase2cDto !== '' && strpos($phase2cDto, 'password') === false && strpos($phase2cDto, 'secret') === false && strpos($phase2cDto, 'token') === false && strpos($phase2cDto, 'url_panel') === false);
}
$phase2cAccountCreate = fnSlice($miniapp, 'mini_admin_account_create');
$phase2cAccountUpdate = fnSlice($miniapp, 'mini_admin_account_update');
check('2C sweep: account create/update never read username/password input and update is rule-only', $phase2cAccountCreate !== '' && strpos($phase2cAccountCreate, "\$data['password']") === false && strpos($phase2cAccountCreate, "\$data['username']") === false && strpos($phase2cAccountCreate, 'password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT)') !== false && $phase2cAccountUpdate !== '' && strpos($phase2cAccountUpdate, 'UPDATE admin SET rule = :rule WHERE TRIM(id_admin) = :id_admin') !== false && strpos($phase2cAccountUpdate, 'UPDATE admin SET password') === false && strpos($phase2cAccountUpdate, 'UPDATE admin SET username') === false);
$phase2cSettingSchema = src($root . '/db/tables/setting.php');
$phase2cPaySettingSchema = src($root . '/db/tables/PaySetting.php');
$phase2cShopSettingSchema = src($root . '/db/tables/shopSetting.php');
$phase2cFunction = src($root . '/function.php');
foreach (['statuscategorygenral', 'statuscategory', 'timeauto_not_verify'] as $phase2cSettingColumn) {
    check("2C sweep: setting column exists in schema: {$phase2cSettingColumn}", strpos($phase2cSettingSchema, "'{$phase2cSettingColumn}'") !== false);
}
foreach (['statusglobalsale', 'statusdiscountcode', 'globalsalepercent'] as $phase2cLazyShopKey) {
    check("2C sweep: lazy shop default referenced by function.php: {$phase2cLazyShopKey}", strpos($phase2cFunction, "'{$phase2cLazyShopKey}'") !== false);
}
foreach (['statusextra', 'statusdirectpabuy', 'statustimeextra', 'statusdisorder', 'statuschangeservice', 'statusshowprice', 'configshow', 'backserviecstatus'] as $phase2cShopKey) {
    check("2C sweep: shopSetting seed contains: {$phase2cShopKey}", strpos($phase2cShopSettingSchema, "'{$phase2cShopKey}'") !== false);
}
foreach (['dailydepositlimit', 'maxwalletbalance', 'minbalance', 'maxbalance', 'autoconfirmcart', 'Exception_auto_cart', 'autoconfirmmax'] as $phase2cPayKey) {
    check("2C sweep: PaySetting seed contains: {$phase2cPayKey}", strpos($phase2cPaySettingSchema, "'{$phase2cPayKey}'") !== false);
}
$browserSrc2c = src($root . '/tests/browser_mode_regression.php');
$authedLine2c = between($browserSrc2c, '$authedActions = [', '];');
foreach (['admin_accounts_list', 'admin_shop_settings_get', 'admin_deposit_settings_get'] as $phase2cReadAction) {
    check("2C browser authed: {$phase2cReadAction}", strpos($authedLine2c, "'{$phase2cReadAction}'") !== false);
}
check('2C browser count labels refreshed to 103 authed / 110 token-less', strpos($browserSrc2c, 'all 145 authed actions') !== false && strpos($browserSrc2c, 'all 152 actions') !== false);

// --- Phase 2C2: card settings and visibility ---
$cardItem2c2 = fnSlice($miniapp, 'mini_admin_card_item');
$cardDto2c2 = fnSlice($miniapp, 'mini_admin_card_settings_dto');
$cardRead2c2 = fnSlice($miniapp, 'mini_admin_card_settings_read');
$cardGet2c2 = fnSlice($miniapp, 'mini_admin_card_settings_get');
$cardAdd2c2 = fnSlice($miniapp, 'mini_admin_card_add');
checkAdminGate($miniapp, 'mini_admin_card_settings_get', 'GET');
checkAdminGate($miniapp, 'mini_admin_card_add', 'POST');
check('2C2 card item: opaque sha256 ref + last-4 hint only, no cardnumber output key', $cardItem2c2 !== '' && strpos($cardItem2c2, "hash('sha256', \$digits)") !== false && strpos($cardItem2c2, "'••••'") !== false && strpos($cardItem2c2, "'ref' =>") !== false && strpos($cardItem2c2, "'hint' =>") !== false && strpos($cardItem2c2, "'namecard' =>") !== false && strpos($cardItem2c2, "'cardnumber' =>") === false && strpos($cardItem2c2, "'card_number' =>") === false && strpos($cardItem2c2, 'SELECT') === false);
check('2C2 card item: ≤4-digit legacy numbers are fully masked, never round-tripped', $cardItem2c2 !== '' && strpos($cardItem2c2, "\$last4 = strlen(\$digits) > 4 ? substr(\$digits, -4) : '';") !== false && strpos($cardItem2c2, "'hint' => '••••' . \$last4") !== false);
check('2C2 card DTO: 7 allow-listed keys, defaults, role group, no raw cardnumber/secret', $cardDto2c2 !== '' && strpos($cardDto2c2, "'cards' => \$cards") !== false && strpos($cardDto2c2, "'support_username' => \$supportUsername") !== false && strpos($cardDto2c2, "'support_id' => \$supportId") !== false && strpos($cardDto2c2, "'offline_pv' => \$offlinePv") !== false && strpos($cardDto2c2, "'showcard' => \$showcard") !== false && strpos($cardDto2c2, "'card_min' => \$cardMin") !== false && strpos($cardDto2c2, "'card_max' => \$cardMax") !== false && strpos($cardDto2c2, "=== 'oncardpv'") !== false && strpos($cardDto2c2, "resolve_group_limit(\$minRaw, \$role, 0)") !== false && strpos($cardDto2c2, "normalize_non_negative_amount(\$maxRaw)") !== false && strpos($cardDto2c2, '$cardMin = [];') !== false && strpos($cardDto2c2, "'cardnumber' =>") === false && strpos($cardDto2c2, "'card_number' =>") === false && strpos($cardDto2c2, 'password') === false && strpos($cardDto2c2, 'secret') === false && strpos($cardDto2c2, 'token') === false && strpos($cardDto2c2, 'SELECT *') === false);
check('2C2 card read: explicit setting/PaySetting/card_number columns and fixed IN list, no SELECT *', $cardRead2c2 !== '' && strpos($cardRead2c2, 'SELECT id_support, showcard FROM setting LIMIT 1') !== false && strpos($cardRead2c2, "SELECT NamePay, ValuePay FROM PaySetting WHERE NamePay IN ('CartDirect', 'Cartstatuspv', 'minbalancecart', 'maxbalancecart')") !== false && strpos($cardRead2c2, 'SELECT cardnumber, namecard FROM card_number ORDER BY namecard ASC, cardnumber ASC') !== false && strpos($cardRead2c2, '$payRows = [];') !== false && strpos($cardRead2c2, '$cards = [];') !== false && strpos($cardRead2c2, 'mini_admin_card_item(') !== false && strpos($cardRead2c2, 'SELECT *') === false);
check('2C2 card get: gate + read helper + 404 + snapshot obj', $cardGet2c2 !== '' && strpos($cardGet2c2, 'mini_admin_card_settings_read($pdo)') !== false && strpos($cardGet2c2, 'http_response_code(404)') !== false && strpos($cardGet2c2, "'not_found'") !== false && strpos($cardGet2c2, "'obj' => \$snapshot") !== false);
check('2C2 card add: digits/namecard validation, duplicate 409, prepared insert, actor from context', $cardAdd2c2 !== '' && strpos($cardAdd2c2, "\$actorId = (string) (\$ctx['user']['id'] ?? '')") !== false && strpos($cardAdd2c2, '/^\d{6,32}$/') !== false && strpos($cardAdd2c2, "if (\$namecard === '' || strlen(\$namecard) > 1000)") !== false && strpos($cardAdd2c2, 'SELECT cardnumber FROM card_number WHERE cardnumber = :cardnumber LIMIT 1') !== false && strpos($cardAdd2c2, "'card_exists'") !== false && strpos($cardAdd2c2, 'INSERT INTO card_number (cardnumber, namecard) VALUES (:cardnumber, :namecard)') !== false && strpos($cardAdd2c2, 'mini_admin_card_item($cardNumber, $namecard)') !== false && strpos($cardAdd2c2, "clearSelectCache('card_number')") !== false && strpos($cardAdd2c2, 'SELECT *') === false && strpos($cardAdd2c2, "\$data['user_id']") === false);
$cardAddAudit2c2 = between($cardAdd2c2, 'logApiRequest($headers,', "'admin_card_add'");
check('2C2 card add audit: card_ref only, never raw card number/name', $cardAddAudit2c2 !== '' && strpos($cardAddAudit2c2, "'card_ref' => \$card['ref']") !== false && strpos($cardAddAudit2c2, "'actor_id' => \$actorId") !== false && strpos($cardAddAudit2c2, 'card_number') === false && strpos($cardAddAudit2c2, 'cardNumber') === false && strpos($cardAddAudit2c2, 'namecard') === false);

$cardDelete2c2 = fnSlice($miniapp, 'mini_admin_card_delete');
checkAdminGate($miniapp, 'mini_admin_card_delete', 'POST');
check('2C2 card delete: keyed 422-before-claim, single store/echo, actor from context, audit ref only', $cardDelete2c2 !== '' && strpos($cardDelete2c2, 'mini_idempotency_key($data)') !== false && strpos($cardDelete2c2, 'mini_idempotency_key($data)') < strpos($cardDelete2c2, 'mini_idempotency_claim') && strpos($cardDelete2c2, 'idempotency_key_required') !== false && strpos($cardDelete2c2, 'idempotency_key_required') < strpos($cardDelete2c2, 'mini_idempotency_claim') && strpos($cardDelete2c2, "mini_idempotency_claim(\$pdo, \$actorId, 'admin_card_delete', \$idemKey)") !== false && substr_count($cardDelete2c2, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($cardDelete2c2) && strpos($cardDelete2c2, "\$actorId = (string) (\$ctx['user']['id'] ?? '')") !== false && strpos($cardDelete2c2, "'card_ref' => \$cardRef") !== false);
check('2C2 card delete: sha256 ref validation, locked lookup, delete rowCount conflict, no raw output', $cardDelete2c2 !== '' && strpos($cardDelete2c2, '/^[a-f0-9]{64}$/') !== false && strpos($cardDelete2c2, 'SELECT cardnumber FROM card_number FOR UPDATE') !== false && strpos($cardDelete2c2, '$target = null;') !== false && strpos($cardDelete2c2, "hash_equals(hash('sha256', trim(\$storedNumber)), \$cardRef)") !== false && strpos($cardDelete2c2, 'DELETE FROM card_number WHERE cardnumber = :cardnumber') !== false && strpos($cardDelete2c2, 'rowCount() !== 1') !== false && strpos($cardDelete2c2, "'already_deleted'") !== false && strpos($cardDelete2c2, "'not_found'") !== false && strpos($cardDelete2c2, 'beginTransaction()') !== false && strpos($cardDelete2c2, 'commit()') !== false && strpos($cardDelete2c2, 'rollBack()') !== false && strpos($cardDelete2c2, "['deleted' => true]") !== false && strpos($cardDelete2c2, "'cardnumber' =>") === false && strpos($cardDelete2c2, 'SELECT *') === false && strpos($cardDelete2c2, "\$data['user_id']") === false);
$cardDeleteAudit2c2 = between($cardDelete2c2, 'logApiRequest($headers,', "'admin_card_delete'");
check('2C2 card delete audit: no raw card number', $cardDeleteAudit2c2 !== '' && strpos($cardDeleteAudit2c2, "'card_ref' => \$cardRef") !== false && strpos($cardDeleteAudit2c2, 'cardnumber') === false && strpos($cardDeleteAudit2c2, 'cardNumber') === false);

$cardSet2c2 = fnSlice($miniapp, 'mini_admin_card_settings_set');
checkAdminGate($miniapp, 'mini_admin_card_settings_set', 'POST');
check('2C2 card settings set: 5-key allow-list, support handle regex, fixed setting/PaySetting writes', $cardSet2c2 !== '' && strpos($cardSet2c2, "['support_username', 'support_id', 'offline_pv', 'card_min', 'card_max']") !== false && strpos($cardSet2c2, '/^@?[A-Za-z0-9_]{1,64}$/') !== false && strpos($cardSet2c2, 'UPDATE setting SET id_support = :value') !== false && strpos($cardSet2c2, "clearSelectCache('setting')") !== false && strpos($cardSet2c2, "mini_admin_deposit_paysetting_write(\$pdo, 'CartDirect', \$supportUsername)") !== false && strpos($cardSet2c2, "mini_admin_deposit_paysetting_write(\$pdo, 'Cartstatuspv', \$storedValue)") !== false && strpos($cardSet2c2, "mini_admin_deposit_paysetting_write(\$pdo, 'minbalancecart', (string) json_encode(\$values))") !== false && strpos($cardSet2c2, "mini_admin_deposit_paysetting_write(\$pdo, 'maxbalancecart', (string) \$amount)") !== false && strpos($cardSet2c2, 'information_schema') === false && strpos($cardSet2c2, 'SELECT *') === false && strpos($cardSet2c2, 'update("') === false && strpos($cardSet2c2, "update('") === false && strpos($cardSet2c2, 'setShopSettingValue(') === false && strpos($cardSet2c2, 'admin_deposit_group_save(') === false && strpos($cardSet2c2, "\$data['column']") === false && strpos($cardSet2c2, "\$data['NamePay']") === false);
check('2C2 card settings set: offline_pv bool read-side semantics, card_min role fanout + preserve keys, bounds', $cardSet2c2 !== '' && strpos($cardSet2c2, "!array_key_exists('value', \$data) || !is_scalar(\$data['value'])") !== false && strpos($cardSet2c2, 'filter_var($valueRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)') !== false && strpos($cardSet2c2, "? 'oncardpv' : 'offcardpv'") !== false && strpos($cardSet2c2, 'SELECT ValuePay FROM PaySetting WHERE NamePay = :namepay LIMIT 1') !== false && strpos($cardSet2c2, "bindValue(':namepay', 'minbalancecart', PDO::PARAM_STR)") !== false && strpos($cardSet2c2, 'mini_admin_deposit_group_values($rawCurrent === false ? \'\' : (string) $rawCurrent)') !== false && strpos($cardSet2c2, "foreach (['f', 'n', 'n2'] as \$allRole)") !== false && strpos($cardSet2c2, "\$values['allusers'] = \$amount") !== false && strpos($cardSet2c2, '$values[$role] = $amount') !== false && strpos($cardSet2c2, 'normalize_non_negative_amount($amountRaw)') !== false && strpos($cardSet2c2, '$amount > 2147483647') !== false && strpos($cardSet2c2, "\$logMeta['role'] = \$role") !== false && strpos($cardSet2c2, "\$logMeta['value'] = \$amount") !== false && strpos($cardSet2c2, "\$logMeta['actor_id'] = \$actorId") !== false && strpos($cardSet2c2, 'mini_admin_card_settings_read($pdo)') !== false && strpos($cardSet2c2, "'admin_card_settings_set'") !== false && strpos($cardSet2c2, 'SELECT *') === false && strpos($cardSet2c2, "\$data['user_id']") === false);

$showcardSet2c2 = fnSlice($miniapp, 'mini_admin_card_showcard_set');
checkAdminGate($miniapp, 'mini_admin_card_showcard_set', 'POST');
check('2C2 showcard set: keyed 422-before-claim, scope allow-list, transaction, locked setting, mass scope SQL', $showcardSet2c2 !== '' && strpos($showcardSet2c2, 'mini_idempotency_key($data)') !== false && strpos($showcardSet2c2, 'mini_idempotency_key($data)') < strpos($showcardSet2c2, 'mini_idempotency_claim') && strpos($showcardSet2c2, 'idempotency_key_required') !== false && strpos($showcardSet2c2, 'idempotency_key_required') < strpos($showcardSet2c2, 'mini_idempotency_claim') && strpos($showcardSet2c2, "mini_idempotency_claim(\$pdo, \$actorId, 'admin_card_showcard_set', \$idemKey)") !== false && substr_count($showcardSet2c2, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($showcardSet2c2) && strpos($showcardSet2c2, "['all', 'non_agents', 'setting_only']") !== false && strpos($showcardSet2c2, "!array_key_exists('enabled', \$data) || !is_scalar(\$data['enabled'])") !== false && strpos($showcardSet2c2, 'filter_var($enabledRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)') !== false && strpos($showcardSet2c2, 'SELECT showcard FROM setting LIMIT 1 FOR UPDATE') !== false && strpos($showcardSet2c2, 'UPDATE user SET cardpayment = :cardpayment') !== false && strpos($showcardSet2c2, "WHERE agent = 'f'") !== false && strpos($showcardSet2c2, 'UPDATE setting SET showcard = :value') !== false && strpos($showcardSet2c2, 'beginTransaction()') !== false && strpos($showcardSet2c2, 'commit()') !== false && strpos($showcardSet2c2, 'rollBack()') !== false && strpos($showcardSet2c2, "'not_found'") !== false && strpos($showcardSet2c2, "clearSelectCache('setting')") !== false && strpos($showcardSet2c2, "clearSelectCache('user')") !== false && strpos($showcardSet2c2, "'showcard' => \$enabled") !== false && strpos($showcardSet2c2, "'scope' => \$scope") !== false && strpos($showcardSet2c2, "'enabled' => \$enabled") !== false && strpos($showcardSet2c2, "'scope' => \$scope, 'actor_id'") !== false && strpos($showcardSet2c2, 'SELECT *') === false && strpos($showcardSet2c2, 'update("') === false && strpos($showcardSet2c2, "\$data['user_id']") === false);

$cardVis2c2 = fnSlice($miniapp, 'mini_admin_user_card_visibility');
$userDetailDto2c2 = fnSlice($miniapp, 'mini_admin_user_detail_dto');
$userDetailHandler2c2 = fnSlice($miniapp, 'mini_admin_user_detail');
checkAdminGate($miniapp, 'mini_admin_user_card_visibility', 'POST');
check('2C2/2C3 user detail DTO adds limit_usertest and cardpayment; SELECT includes both', $userDetailDto2c2 !== '' && strpos($userDetailDto2c2, "\$dto['cardpayment'] = (string) (\$row['cardpayment'] ?? '0') === '1';") !== false && strpos($userDetailHandler2c2, 'SELECT id, username, Balance, agent, User_Status, number, register, affiliatescount, limitchangeloc, limit_usertest, cardpayment FROM user WHERE id = :target_user_id LIMIT 1') !== false && strpos($userDetailHandler2c2, 'SELECT *') === false);
check('2C2 user card visibility: keyed shape, target-id/enabled validation, existence + race guard, pinned update, audit', $cardVis2c2 !== '' && strpos($cardVis2c2, 'mini_idempotency_key($data)') !== false && strpos($cardVis2c2, 'mini_idempotency_key($data)') < strpos($cardVis2c2, 'mini_idempotency_claim') && strpos($cardVis2c2, 'idempotency_key_required') !== false && strpos($cardVis2c2, 'idempotency_key_required') < strpos($cardVis2c2, 'mini_idempotency_claim') && strpos($cardVis2c2, "mini_idempotency_claim(\$pdo, \$actorId, 'admin_user_card_visibility', \$idemKey)") !== false && substr_count($cardVis2c2, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($cardVis2c2) && strpos($cardVis2c2, "\$actorId = (string) (\$ctx['user']['id'] ?? '')") !== false && strpos($cardVis2c2, "mini_scalar_int(\$data, 'target_user_id', 0)") !== false && strpos($cardVis2c2, 'if ($targetUserId <= 0)') !== false && strpos($cardVis2c2, "!array_key_exists('enabled', \$data) || !is_scalar(\$data['enabled'])") !== false && strpos($cardVis2c2, 'filter_var($enabledRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)') !== false && strpos($cardVis2c2, 'SELECT id FROM user WHERE id = :target_user_id LIMIT 1') !== false && strpos($cardVis2c2, 'UPDATE user SET cardpayment = :cardpayment WHERE id = :target_user_id') !== false && strpos($cardVis2c2, 'rowCount() !== 1') !== false && strpos($cardVis2c2, "clearSelectCache('user')") !== false && strpos($cardVis2c2, "'target_user_id' => \$targetId") !== false && strpos($cardVis2c2, "'enabled' => \$enabled") !== false && strpos($cardVis2c2, "'admin_user_card_visibility'") !== false && strpos($cardVis2c2, "'cardpayment' => \$enabled") !== false && strpos($cardVis2c2, 'SELECT *') === false && strpos($cardVis2c2, "\$data['user_id']") === false && strpos($cardVis2c2, 'update("') === false);

$cardBatch2c2 = fnSlice($miniapp, 'mini_admin_user_card_visibility_batch');
checkAdminGate($miniapp, 'mini_admin_user_card_visibility_batch', 'POST');
check('2C2 batch visibility: keyed 422-before-claim, scalar list validation/dedupe, locked loop, updated/skipped lists, audit counts', $cardBatch2c2 !== '' && strpos($cardBatch2c2, 'mini_idempotency_key($data)') !== false && strpos($cardBatch2c2, 'mini_idempotency_key($data)') < strpos($cardBatch2c2, 'mini_idempotency_claim') && strpos($cardBatch2c2, 'idempotency_key_required') !== false && strpos($cardBatch2c2, 'idempotency_key_required') < strpos($cardBatch2c2, 'mini_idempotency_claim') && strpos($cardBatch2c2, "mini_idempotency_claim(\$pdo, \$actorId, 'admin_user_card_visibility_batch', \$idemKey)") !== false && substr_count($cardBatch2c2, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($cardBatch2c2) && strpos($cardBatch2c2, "\$actorId = (string) (\$ctx['user']['id'] ?? '')") !== false && strpos($cardBatch2c2, "mini_scalar_str(\$data, 'user_ids')") !== false && strpos($cardBatch2c2, "strlen(\$raw) > 4000") !== false && strpos($cardBatch2c2, '$ids = [];') !== false && strpos($cardBatch2c2, 'preg_split(') !== false && strpos($cardBatch2c2, '/^[1-9]\\d{0,19}$/') !== false && strpos($cardBatch2c2, 'count($ids) > 200') !== false && strpos($cardBatch2c2, 'array_values(array_unique($ids))') !== false && strpos($cardBatch2c2, 'SELECT id FROM user WHERE id = :target_user_id FOR UPDATE') !== false && strpos($cardBatch2c2, 'UPDATE user SET cardpayment = :cardpayment WHERE id = :target_user_id') !== false && strpos($cardBatch2c2, '$skipped[] = $targetId') !== false && strpos($cardBatch2c2, '$updated[] = $targetId') !== false && strpos($cardBatch2c2, 'beginTransaction()') !== false && strpos($cardBatch2c2, 'commit()') !== false && strpos($cardBatch2c2, 'rollBack()') !== false && strpos($cardBatch2c2, "clearSelectCache('user')") !== false && strpos($cardBatch2c2, "'updated_count' => count(\$updated)") !== false && strpos($cardBatch2c2, "'skipped_count' => count(\$skipped)") !== false && strpos($cardBatch2c2, "'updated' => \$updated") !== false && strpos($cardBatch2c2, "'skipped' => \$skipped") !== false && strpos($cardBatch2c2, "'admin_user_card_visibility_batch'") !== false && strpos($cardBatch2c2, 'SELECT *') === false && strpos($cardBatch2c2, "\$data['user_id']") === false && strpos($cardBatch2c2, 'update("') === false);

// --- Phase 2C2 Task 7: frontend card types + read hook ---
$adminTypes2c2 = src($root . '/app-src/src/lib/types.ts');
foreach ([['AdminCard', 'interface'], ['AdminCardRole', 'type'], ['AdminCardLimitGroup', 'interface'], ['AdminCardSettingKey', 'type'], ['AdminCardSettings', 'interface'], ['AdminCardVisibilityScope', 'type'], ['AdminCardShowcardResult', 'interface'], ['AdminUserCardVisibilityResult', 'interface'], ['AdminUserCardBatchResult', 'interface']] as $typeSpec2c2) {
    check("2C2 types: {$typeSpec2c2[0]}", strpos($adminTypes2c2, "export {$typeSpec2c2[1]} {$typeSpec2c2[0]}") !== false);
}
check('2C2 types: AdminCardSettings carries masked cards + 7 keys and AdminUserDetail cardpayment boolean', $adminTypes2c2 !== '' && strpos($adminTypes2c2, 'hint: string') !== false && strpos($adminTypes2c2, 'support_username: string') !== false && strpos($adminTypes2c2, 'card_min: AdminCardLimitGroup') !== false && strpos($adminTypes2c2, 'card_max: number') !== false && strpos($adminTypes2c2, 'cardpayment: boolean') !== false && strpos($adminTypes2c2, 'cardmin:') === false);
$adminQueries2c2 = src($root . '/app-src/src/lib/queries.ts');
check('2C2 queries: adminCardSettings key is admin-namespaced', preg_match('/adminCardSettings:\s*\(\)\s*=>\s*\[\'admin\',/', $adminQueries2c2) === 1);
$adminHook2c2 = static function (string $source, string $fn): string {
    $start = strpos($source, 'export function ' . $fn . '(');
    if ($start === false) { return ''; }
    $next = strpos($source, "\nexport function ", $start + 1);
    return $next === false ? substr($source, $start) : substr($source, $start, $next - $start);
};
$cardHook2c2 = $adminHook2c2($adminQueries2c2, 'useAdminCardSettings');
check('2C2 queries: useAdminCardSettings GET payload + staleTime/retry', $cardHook2c2 !== '' && strpos($cardHook2c2, "'admin_card_settings_get'") !== false && strpos($cardHook2c2, "{ method: 'GET' }") !== false && strpos($cardHook2c2, 'staleTime: 30_000') !== false && strpos($cardHook2c2, 'retry: false') !== false && strpos($cardHook2c2, '{}') !== false && strpos($cardHook2c2, 'AdminCardSettings') !== false);

// --- Phase 2C2 Task 8: admin-actions.ts card mutations ---
$adminActions2c2 = src($root . '/app-src/src/lib/admin-actions.ts');
foreach (['adminCardAdd', 'adminCardDelete', 'adminCardSettingsSet', 'adminCardShowcardSet', 'adminUserCardVisibility', 'adminUserCardVisibilityBatch'] as $fn2c2) {
    check("2C2 admin-actions: {$fn2c2}", strpos($adminActions2c2, "export async function {$fn2c2}(") !== false);
}
foreach (['admin_card_add', 'admin_card_delete', 'admin_card_settings_set', 'admin_card_showcard_set', 'admin_user_card_visibility', 'admin_user_card_visibility_batch'] as $actionLiteral2c2) {
    check("2C2 admin-actions: literal {$actionLiteral2c2} once", substr_count($adminActions2c2, "'{$actionLiteral2c2}'") === 1);
}
check('2C2 admin-actions: card number/ref/role/scope guards and no raw crypto.randomUUID', $adminActions2c2 !== '' && strpos($adminActions2c2, '/^\\d{6,32}$/') !== false && strpos($adminActions2c2, '/^[a-f0-9]{64}$/') !== false && strpos($adminActions2c2, "['all', 'non_agents', 'setting_only']") !== false && strpos($adminActions2c2, "['f', 'n', 'n2', 'allusers']") !== false && strpos($adminActions2c2, 'crypto.randomUUID') === false);
check('2C2 admin-actions: keyed card mutations use resolveIdempotencyKey', substr_count($adminActions2c2, 'idempotency_key: resolveIdempotencyKey(idempotencyKey)') === 58 && strpos($adminActions2c2, 'function adminCardDelete(') !== false && strpos($adminActions2c2, 'function adminCardShowcardSet(') !== false && strpos($adminActions2c2, 'function adminUserCardVisibility(') !== false && strpos($adminActions2c2, 'function adminUserCardVisibilityBatch(') !== false);

// --- Phase 2C2 Task 9: card settings admin screen + i18n ---
$cardComponentSrc2c2 = src($root . '/app-src/src/components/admin/admin-card-settings.tsx');
check('2C2 card component: exists with root testid and uses card hook/mutations', $cardComponentSrc2c2 !== '' && strpos($cardComponentSrc2c2, 'data-testid="admin-card-settings"') !== false && strpos($cardComponentSrc2c2, 'useAdminCardSettings(true)') !== false && strpos($cardComponentSrc2c2, 'adminCardAdd(') !== false && strpos($cardComponentSrc2c2, 'adminCardDelete(') !== false && strpos($cardComponentSrc2c2, 'adminCardSettingsSet(') !== false && strpos($cardComponentSrc2c2, 'adminCardShowcardSet(') !== false && strpos($cardComponentSrc2c2, 'adminUserCardVisibilityBatch(') !== false && strpos($cardComponentSrc2c2, 'useMutation(') !== false && strpos($cardComponentSrc2c2, 'ConfirmSheet') !== false);
check('2C2 card component: persistent attempt keys only, never raw key minting, masked display only', $cardComponentSrc2c2 !== '' && strpos($cardComponentSrc2c2, 'persistentIdempotencyKey(') !== false && strpos($cardComponentSrc2c2, 'clearIdempotencyKey(') !== false && strpos($cardComponentSrc2c2, 'newIdempotencyKey') === false && strpos($cardComponentSrc2c2, 'crypto.randomUUID') === false && strpos($cardComponentSrc2c2, 'card.cardnumber') === false && strpos($cardComponentSrc2c2, 'card.card_number') === false);
check('2C2 card component: exact controls/testids for cards/settings/showcard/limits/batch', $cardComponentSrc2c2 !== '' && strpos($cardComponentSrc2c2, 'data-testid="admin-card-row"') !== false && strpos($cardComponentSrc2c2, 'data-testid={`admin-card-delete-${card.ref}`}') !== false && strpos($cardComponentSrc2c2, 'id="admin-card-number"') !== false && strpos($cardComponentSrc2c2, 'id="admin-card-name"') !== false && strpos($cardComponentSrc2c2, 'data-testid="admin-card-add"') !== false && strpos($cardComponentSrc2c2, 'id="admin-card-support-username"') !== false && strpos($cardComponentSrc2c2, 'data-testid="admin-card-support-username-save"') !== false && strpos($cardComponentSrc2c2, 'id="admin-card-support-id"') !== false && strpos($cardComponentSrc2c2, 'data-testid="admin-card-support-id-save"') !== false && strpos($cardComponentSrc2c2, 'data-testid="admin-card-offline-pv"') !== false && strpos($cardComponentSrc2c2, 'id="admin-card-showcard-scope"') !== false && strpos($cardComponentSrc2c2, 'data-testid="admin-card-showcard"') !== false && strpos($cardComponentSrc2c2, 'id="admin-card-min-role"') !== false && strpos($cardComponentSrc2c2, 'id="admin-card-min-value"') !== false && strpos($cardComponentSrc2c2, 'data-testid="admin-card-min-save"') !== false && strpos($cardComponentSrc2c2, 'id="admin-card-max"') !== false && strpos($cardComponentSrc2c2, 'data-testid="admin-card-max-save"') !== false && strpos($cardComponentSrc2c2, 'id="admin-card-batch-user-ids"') !== false && strpos($cardComponentSrc2c2, 'data-testid="admin-card-batch-enable"') !== false);
$adminScreen2c2 = src($root . '/app-src/src/screens/admin.tsx');
check('2C2 admin screen: Settings tab composes AdminCardSettings', $adminScreen2c2 !== '' && strpos($adminScreen2c2, "import { AdminCardSettings } from '../components/admin/admin-card-settings'") !== false && strpos($adminScreen2c2, '<AdminShopSettings') !== false && strpos($adminScreen2c2, '<AdminDepositSettings') !== false && strpos($adminScreen2c2, '<AdminCardSettings') !== false);
$i18nSrc2c2 = src($root . '/app-src/src/lib/i18n.tsx');
$i18nRequired2c2 = [
    'admin.cardSettingsTitle', 'admin.cardsTitle', 'admin.cardsEmpty', 'admin.cardNumber', 'admin.cardName',
    'admin.cardAdd', 'admin.cardDelete', 'admin.cardDeleteTitle', 'admin.cardDeleteDesc', 'admin.cardExists',
    'admin.cardSupportUsername', 'admin.cardSupportId', 'admin.cardOfflinePv', 'admin.cardHandleInvalid',
    'admin.cardShowcardTitle', 'admin.cardShowcardDesc', 'admin.cardShowcardEnable', 'admin.cardShowcardDisable',
    'admin.cardShowcardScopeLabel', 'admin.cardShowcardScope.all', 'admin.cardShowcardScope.non_agents', 'admin.cardShowcardScope.setting_only',
    'admin.cardMinTitle', 'admin.cardMinValue', 'admin.cardMax',
    'admin.cardBatchTitle', 'admin.cardBatchPlaceholder', 'admin.cardBatchEnable',
];
foreach ($i18nRequired2c2 as $i18nKey2c2) {
    check("2C2 i18n {$i18nKey2c2} fa+en", substr_count($i18nSrc2c2, "'{$i18nKey2c2}'") === 2);
}
$usedAdminKeys2c2 = [];
if (preg_match_all("/'(admin\\.[A-Za-z0-9._]+)'/", $adminScreen2c2 . "\n" . $cardComponentSrc2c2, $usedMatches2c2)) { $usedAdminKeys2c2 = array_values(array_unique($usedMatches2c2[1])); }
$missingAdminKeys2c2 = [];
foreach ($usedAdminKeys2c2 as $usedKey2c2) { if (substr_count($i18nSrc2c2, "'{$usedKey2c2}'") !== 2) { $missingAdminKeys2c2[] = $usedKey2c2; } }
check('2C2 i18n: every admin.* key referenced by Settings/Card UI exists in fa and en', $usedAdminKeys2c2 !== [] && $missingAdminKeys2c2 === []);

// --- Phase 2C2 Task 10: user detail card payment toggle + i18n ---
$adminUserDetail2c2 = src($root . '/app-src/src/components/admin/admin-user-detail.tsx');
check('2C2 user detail: cardpayment status, keyed visibility mutation, confirm state and action button', $adminUserDetail2c2 !== '' && strpos($adminUserDetail2c2, 'adminUserCardVisibility') !== false && strpos($adminUserDetail2c2, 'detail.data.cardpayment') !== false && strpos($adminUserDetail2c2, 'data-testid="admin-user-card-visibility"') !== false && strpos($adminUserDetail2c2, "kind: 'cardVisibility'") !== false && strpos($adminUserDetail2c2, "'user-card-visibility'") !== false && strpos($adminUserDetail2c2, 'ConfirmSheet') !== false && strpos($adminUserDetail2c2, 'admin.cardPaymentStatus') !== false && strpos($adminUserDetail2c2, 'admin.cardVisible') !== false && strpos($adminUserDetail2c2, 'admin.cardHidden') !== false && strpos($adminUserDetail2c2, 'admin.enableCardPayment') !== false && strpos($adminUserDetail2c2, 'admin.disableCardPayment') !== false);
$i18nSrc2c2b = src($root . '/app-src/src/lib/i18n.tsx');
foreach (['admin.cardPaymentStatus', 'admin.cardVisible', 'admin.cardHidden', 'admin.enableCardPayment', 'admin.disableCardPayment', 'admin.cardVisibilityDesc'] as $i18nKey2c2b) {
    check("2C2 user-detail i18n {$i18nKey2c2b} fa+en", substr_count($i18nSrc2c2b, "'{$i18nKey2c2b}'") === 2);
}
$usedUserDetailKeys2c2 = [];
if (preg_match_all("/'(admin\\.[A-Za-z0-9._]+)'/", $adminUserDetail2c2, $usedUserDetailMatches2c2)) { $usedUserDetailKeys2c2 = array_values(array_unique($usedUserDetailMatches2c2[1])); }
$missingUserDetailKeys2c2 = [];
foreach ($usedUserDetailKeys2c2 as $usedUserKey2c2) { if (substr_count($i18nSrc2c2b, "'{$usedUserKey2c2}'") !== 2) { $missingUserDetailKeys2c2[] = $usedUserKey2c2; } }
check('2C2 i18n: every admin.* key referenced by user detail exists in fa and en', $usedUserDetailKeys2c2 !== [] && $missingUserDetailKeys2c2 === []);

// --- Phase 2C2 Task 12: cross-cutting regression sweep ---
$phase2c2Handlers = [
    'admin_card_settings_get' => ['mini_admin_card_settings_get', 'GET'],
    'admin_card_add' => ['mini_admin_card_add', 'POST'],
    'admin_card_delete' => ['mini_admin_card_delete', 'POST'],
    'admin_card_settings_set' => ['mini_admin_card_settings_set', 'POST'],
    'admin_card_showcard_set' => ['mini_admin_card_showcard_set', 'POST'],
    'admin_user_card_visibility' => ['mini_admin_user_card_visibility', 'POST'],
    'admin_user_card_visibility_batch' => ['mini_admin_user_card_visibility_batch', 'POST'],
];
$phase2c2Public = between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];');
$phase2c2Dispatch = between($miniapp, 'match ($action) {', '};');
foreach ($phase2c2Handlers as $phase2c2Action => [$phase2c2Fn, $phase2c2Method]) {
    $phase2c2Slice = fnSlice($miniapp, $phase2c2Fn);
    check("2C2 sweep: {$phase2c2Action} dispatched once", substr_count($phase2c2Dispatch, "'{$phase2c2Action}' =>") === 1);
    check("2C2 sweep: {$phase2c2Action} not public", strpos($phase2c2Public, $phase2c2Action) === false);
    check("2C2 sweep: {$phase2c2Action} method-first {$phase2c2Method}", $phase2c2Slice !== '' && strpos($phase2c2Slice, "if (\$method !== '{$phase2c2Method}')") !== false && strpos($phase2c2Slice, "if (\$method !== '{$phase2c2Method}')") < strpos($phase2c2Slice, 'mini_admin_context()'));
    check("2C2 sweep: {$phase2c2Action} 403 not_admin then 402 fresh blocked", $phase2c2Slice !== '' && strpos($phase2c2Slice, "'msg' => 'not_admin'") !== false && strpos($phase2c2Slice, "\$ctx['user']['User_Status']") !== false && strpos($phase2c2Slice, 'http_response_code(402)') !== false);
    check("2C2 sweep: {$phase2c2Action} never reads client-supplied user_id", $phase2c2Slice !== '' && strpos($phase2c2Slice, "\$data['user_id']") === false);
}
foreach (['admin_card_delete', 'admin_card_showcard_set', 'admin_user_card_visibility', 'admin_user_card_visibility_batch'] as $phase2c2KeyedAction) {
    $phase2c2KeyedSlice = fnSlice($miniapp, $phase2c2Handlers[$phase2c2KeyedAction][0]);
    $phase2c2KeyPos = strpos($phase2c2KeyedSlice, 'idempotency_key_required');
    $phase2c2ClaimPos = strpos($phase2c2KeyedSlice, 'mini_idempotency_claim');
    check("2C2 sweep: {$phase2c2KeyedAction} keyed 422-before-claim, single store, store-before-echo", $phase2c2KeyedSlice !== '' && strpos($phase2c2KeyedSlice, 'mini_idempotency_key($data)') !== false && $phase2c2KeyPos !== false && $phase2c2ClaimPos !== false && $phase2c2KeyPos < $phase2c2ClaimPos && substr_count($phase2c2KeyedSlice, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($phase2c2KeyedSlice) && strpos($phase2c2KeyedSlice, "mini_idempotency_claim(\$pdo, \$actorId, '{$phase2c2KeyedAction}', \$idemKey)") !== false);
}
foreach (['admin_card_add', 'admin_card_delete', 'admin_card_settings_set', 'admin_card_showcard_set', 'admin_user_card_visibility', 'admin_user_card_visibility_batch'] as $phase2c2ActorAction) {
    $phase2c2ActorSlice = fnSlice($miniapp, $phase2c2Handlers[$phase2c2ActorAction][0]);
    check("2C2 sweep: {$phase2c2ActorAction} actor id from fresh context only", $phase2c2ActorSlice !== '' && strpos($phase2c2ActorSlice, "\$actorId = (string) (\$ctx['user']['id'] ?? '')") !== false);
}
$phase2c2Region = between($miniapp, 'function mini_admin_card_item', 'function mini_admin_panel_credential_fields');
$phase2c2Region = str_replace($p3aRegion, '', $phase2c2Region);
check('2C2 sweep: no legacy update() writer in Phase 2C2 handlers', $phase2c2Region !== '' && strpos($phase2c2Region, 'update("') === false && strpos($phase2c2Region, "update('") === false);
check('2C2 sweep: no SELECT * in Phase 2C2 handlers', $phase2c2Region !== '' && strpos($phase2c2Region, 'SELECT *') === false);
check('2C2 sweep: no generic settings/deposit writers or column discovery', $phase2c2Region !== '' && strpos($phase2c2Region, 'information_schema') === false && strpos($phase2c2Region, 'setShopSettingValue(') === false && strpos($phase2c2Region, 'admin_deposit_group_save(') === false);
check('2C2 sweep: no credential columns referenced in Phase 2C2 handlers', $phase2c2Region !== '' && strpos($phase2c2Region, 'webhook_secret') === false && strpos($phase2c2Region, 'oidc_client_secret') === false && strpos($phase2c2Region, 'oidc_client_id') === false && strpos($phase2c2Region, 'password_panel') === false && strpos($phase2c2Region, 'url_panel') === false && strpos($phase2c2Region, 'bot_token') === false && strpos($phase2c2Region, 'walletaddress') === false);
foreach (['mini_admin_card_item', 'mini_admin_card_settings_dto', 'mini_admin_user_detail_dto'] as $phase2c2DtoFn) {
    $phase2c2Dto = fnSlice($miniapp, $phase2c2DtoFn);
    check("2C2 sweep: {$phase2c2DtoFn} hides raw card numbers and secrets", $phase2c2Dto !== '' && strpos($phase2c2Dto, "'cardnumber' =>") === false && strpos($phase2c2Dto, "'card_number' =>") === false && strpos($phase2c2Dto, 'password') === false && strpos($phase2c2Dto, 'secret') === false && strpos($phase2c2Dto, 'token') === false && strpos($phase2c2Dto, 'url_panel') === false);
}
foreach (['admin_card_add' => 'mini_admin_card_add', 'admin_card_delete' => 'mini_admin_card_delete'] as $phase2c2AuditAction => $phase2c2AuditFn) {
    $phase2c2AuditSlice = between(fnSlice($miniapp, $phase2c2AuditFn), 'logApiRequest($headers,', "'{$phase2c2AuditAction}'");
    check("2C2 sweep: {$phase2c2AuditAction} audit never logs raw card number", $phase2c2AuditSlice !== '' && strpos($phase2c2AuditSlice, 'cardnumber') === false && strpos($phase2c2AuditSlice, 'cardNumber') === false && strpos($phase2c2AuditSlice, 'card_number') === false && strpos($phase2c2AuditSlice, 'namecard') === false);
}
$phase2c2CardSchema = src($root . '/db/tables/card_number.php');
$phase2c2SettingSchema = src($root . '/db/tables/setting.php');
$phase2c2PaySchema = src($root . '/db/tables/PaySetting.php');
$phase2c2UserSchema = src($root . '/db/tables/user.php');
check('2C2 sweep: card_number schema is cardnumber PK + namecard only, no id column', strpos($phase2c2CardSchema, 'cardnumber varchar(500) PRIMARY KEY') !== false && strpos($phase2c2CardSchema, 'namecard varchar(1000) NOT NULL') !== false && strpos($phase2c2CardSchema, ' id ') === false);
foreach (['id_support', 'showcard'] as $phase2c2SettingColumn) {
    check("2C2 sweep: setting column exists in schema: {$phase2c2SettingColumn}", strpos($phase2c2SettingSchema, "'{$phase2c2SettingColumn}'") !== false);
}
foreach (['CartDirect', 'Cartstatuspv', 'minbalancecart', 'maxbalancecart'] as $phase2c2PayKey) {
    check("2C2 sweep: PaySetting seed contains: {$phase2c2PayKey}", strpos($phase2c2PaySchema, "'{$phase2c2PayKey}'") !== false);
}
check('2C2 sweep: user.cardpayment column exists with default 1', strpos($phase2c2UserSchema, 'cardpayment VARCHAR(100) NOT NULL') !== false && strpos($phase2c2UserSchema, "['cardpayment', '1']") !== false);
$browserSrc2c2 = src($root . '/tests/browser_mode_regression.php');
$authedLine2c2 = between($browserSrc2c2, '$authedActions = [', '];');
check('2C2 browser authed: admin_card_settings_get', strpos($authedLine2c2, "'admin_card_settings_get'") !== false);
check('2C2 browser count labels refreshed to 103 authed / 110 token-less', strpos($browserSrc2c2, 'all 145 authed actions') !== false && strpos($browserSrc2c2, 'all 152 actions') !== false);

// --- Phase 2C3 Task 1: global test-account limits ---
$testLimitsDto2c3 = fnSlice($miniapp, 'mini_admin_test_limits_dto');
$testLimitsGet2c3 = fnSlice($miniapp, 'mini_admin_test_limits_get');
$testLimitsSet2c3 = fnSlice($miniapp, 'mini_admin_test_limits_set');
checkAdminGate($miniapp, 'mini_admin_test_limits_get', 'GET');
checkAdminGate($miniapp, 'mini_admin_test_limits_set', 'POST');
check('2C3 test limits DTO: normalized default_limit only, missing/blank -> 0, clamp max', $testLimitsDto2c3 !== '' && strpos($testLimitsDto2c3, "normalize_non_negative_amount(\$row['limit_usertest_all'] ?? '')") !== false && strpos($testLimitsDto2c3, "['default_limit' => \$defaultLimit]") !== false && strpos($testLimitsDto2c3, '$defaultLimit === null') !== false && strpos($testLimitsDto2c3, '$defaultLimit > 2147483647') !== false && strpos($testLimitsDto2c3, 'SELECT') === false);
check('2C3 test limits get: explicit column, 404 missing setting, snapshot obj, no SELECT *', $testLimitsGet2c3 !== '' && strpos($testLimitsGet2c3, 'SELECT limit_usertest_all FROM setting LIMIT 1') !== false && strpos($testLimitsGet2c3, "'not_found'") !== false && strpos($testLimitsGet2c3, "'obj' => \$snapshot") !== false && strpos($testLimitsGet2c3, 'SELECT *') === false);
check('2C3 test limits set: keyed 422-before-claim + replay + single store/echo, actor context', $testLimitsSet2c3 !== '' && strpos($testLimitsSet2c3, "\$actorId = (string) (\$ctx['user']['id'] ?? '')") !== false && strpos($testLimitsSet2c3, 'mini_idempotency_key($data)') !== false && strpos($testLimitsSet2c3, 'mini_idempotency_key($data)') < strpos($testLimitsSet2c3, 'mini_idempotency_claim') && strpos($testLimitsSet2c3, 'idempotency_key_required') !== false && strpos($testLimitsSet2c3, 'idempotency_key_required') < strpos($testLimitsSet2c3, 'mini_idempotency_claim') && strpos($testLimitsSet2c3, "mini_idempotency_claim(\$pdo, \$actorId, 'admin_test_limits_set', \$idemKey)") !== false && substr_count($testLimitsSet2c3, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($testLimitsSet2c3));
check('2C3 test limits set: default_limit allow-list, bounds, locked setting, mass user + setting writes in transaction', $testLimitsSet2c3 !== '' && strpos($testLimitsSet2c3, "\$key = trim(mini_scalar_str(\$data, 'key'));") !== false && strpos($testLimitsSet2c3, "if (\$key !== 'default_limit')") !== false && strpos($testLimitsSet2c3, "normalize_non_negative_amount(\$data['value'] ?? null)") !== false && strpos($testLimitsSet2c3, '$value > 2147483647') !== false && strpos($testLimitsSet2c3, 'SELECT limit_usertest_all FROM setting LIMIT 1 FOR UPDATE') !== false && strpos($testLimitsSet2c3, 'UPDATE user SET limit_usertest = :value') !== false && strpos($testLimitsSet2c3, 'UPDATE setting SET limit_usertest_all = :value') !== false && strpos($testLimitsSet2c3, 'beginTransaction()') !== false && strpos($testLimitsSet2c3, 'commit()') !== false && strpos($testLimitsSet2c3, 'rollBack()') !== false && strpos($testLimitsSet2c3, "clearSelectCache('setting')") !== false && strpos($testLimitsSet2c3, "clearSelectCache('user')") !== false && strpos($testLimitsSet2c3, 'SELECT *') === false && strpos($testLimitsSet2c3, 'update("') === false && strpos($testLimitsSet2c3, "\$data['user_id']") === false);
$testLimitsAudit2c3 = between($testLimitsSet2c3, 'logApiRequest($headers,', "'admin_test_limits_set'");
check('2C3 test limits set audit: value + actor_id only, no secrets', $testLimitsAudit2c3 !== '' && strpos($testLimitsAudit2c3, "'value' => \$value") !== false && strpos($testLimitsAudit2c3, "'actor_id' => \$actorId") !== false && strpos($testLimitsAudit2c3, 'password') === false && strpos($testLimitsAudit2c3, 'secret') === false && strpos($testLimitsAudit2c3, 'token') === false);

// --- Phase 2C3 Task 2: per-user test limit + user detail field ---
$userTestLimit2c3 = fnSlice($miniapp, 'mini_admin_user_test_limit');
$userDetailDto2c3 = fnSlice($miniapp, 'mini_admin_user_detail_dto');
$userDetailHandler2c3 = fnSlice($miniapp, 'mini_admin_user_detail');
checkAdminGate($miniapp, 'mini_admin_user_test_limit', 'POST');
check('2C3 user detail DTO/SELECT adds limit_usertest integer alongside existing columns', $userDetailDto2c3 !== '' && strpos($userDetailDto2c3, "\$dto['limit_usertest'] = (int) (\$row['limit_usertest'] ?? 0);") !== false && $userDetailHandler2c3 !== '' && strpos($userDetailHandler2c3, 'SELECT id, username, Balance, agent, User_Status, number, register, affiliatescount, limitchangeloc, limit_usertest, cardpayment FROM user WHERE id = :target_user_id LIMIT 1') !== false && strpos($userDetailHandler2c3, 'SELECT *') === false);
check('2C3 user test limit: keyed 422-before-claim + replay + single store/echo, actor context', $userTestLimit2c3 !== '' && strpos($userTestLimit2c3, "\$actorId = (string) (\$ctx['user']['id'] ?? '')") !== false && strpos($userTestLimit2c3, 'mini_idempotency_key($data)') !== false && strpos($userTestLimit2c3, 'mini_idempotency_key($data)') < strpos($userTestLimit2c3, 'mini_idempotency_claim') && strpos($userTestLimit2c3, 'idempotency_key_required') !== false && strpos($userTestLimit2c3, 'idempotency_key_required') < strpos($userTestLimit2c3, 'mini_idempotency_claim') && strpos($userTestLimit2c3, "mini_idempotency_claim(\$pdo, \$actorId, 'admin_user_test_limit', \$idemKey)") !== false && substr_count($userTestLimit2c3, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($userTestLimit2c3));
check('2C3 user test limit: positive target, bounded limit, existence + pinned update + race recheck, {limit} obj', $userTestLimit2c3 !== '' && strpos($userTestLimit2c3, "mini_scalar_int(\$data, 'target_user_id', 0)") !== false && strpos($userTestLimit2c3, 'if ($targetUserId <= 0)') !== false && strpos($userTestLimit2c3, "normalize_non_negative_amount(\$data['limit'] ?? null)") !== false && strpos($userTestLimit2c3, '$limit > 2147483647') !== false && strpos($userTestLimit2c3, 'SELECT id FROM user WHERE id = :target_user_id LIMIT 1') !== false && strpos($userTestLimit2c3, "UPDATE user SET limit_usertest = :limit WHERE id = :target_user_id") !== false && strpos($userTestLimit2c3, 'rowCount() !== 1') !== false && strpos($userTestLimit2c3, "clearSelectCache('user')") !== false && strpos($userTestLimit2c3, "'target_user_id' => \$targetId") !== false && strpos($userTestLimit2c3, "'limit' => \$limit") !== false && strpos($userTestLimit2c3, "'actor_id' => \$actorId") !== false && strpos($userTestLimit2c3, "'admin_user_test_limit'") !== false && strpos($userTestLimit2c3, "'obj' => ['limit' => \$limit]") !== false && strpos($userTestLimit2c3, 'SELECT *') === false && strpos($userTestLimit2c3, "\$data['user_id']") === false && strpos($userTestLimit2c3, 'update("') === false);

// --- Phase 2C3 Task 3: change-location caps + reset-all ---
$changelocDto2c3 = fnSlice($miniapp, 'mini_admin_change_location_limits_dto');
$changelocRead2c3 = fnSlice($miniapp, 'mini_admin_change_location_limits_read');
$changelocGet2c3 = fnSlice($miniapp, 'mini_admin_change_location_limits_get');
$changelocSet2c3 = fnSlice($miniapp, 'mini_admin_change_location_limits_set');
$changelocReset2c3 = fnSlice($miniapp, 'mini_admin_user_location_limit_reset');
checkAdminGate($miniapp, 'mini_admin_change_location_limits_get', 'GET');
checkAdminGate($miniapp, 'mini_admin_change_location_limits_set', 'POST');
checkAdminGate($miniapp, 'mini_admin_user_location_limit_reset', 'POST');
check('2C3 change-location DTO: JSON decode with 100/100 fallback, clamp max, {free,all} only', $changelocDto2c3 !== '' && strpos($changelocDto2c3, "json_decode((string) (\$row['limitnumber'] ?? ''), true)") !== false && strpos($changelocDto2c3, "normalize_non_negative_amount(\$decoded['free'] ?? null)") !== false && strpos($changelocDto2c3, "normalize_non_negative_amount(\$decoded['all'] ?? null)") !== false && strpos($changelocDto2c3, '$free = 100') !== false && strpos($changelocDto2c3, '$all = 100') !== false && strpos($changelocDto2c3, '$free > 2147483647') !== false && strpos($changelocDto2c3, '$all > 2147483647') !== false && strpos($changelocDto2c3, "['free' => \$free, 'all' => \$all]") !== false && strpos($changelocDto2c3, 'SELECT') === false);
check('2C3 change-location read: explicit limitnumber column, null missing row, no SELECT *', $changelocRead2c3 !== '' && strpos($changelocRead2c3, 'SELECT limitnumber FROM setting LIMIT 1') !== false && strpos($changelocRead2c3, 'return is_array($row) ? mini_admin_change_location_limits_dto($row) : null;') !== false && strpos($changelocRead2c3, 'SELECT *') === false);
check('2C3 change-location get: gate + read helper + 404 + snapshot obj', $changelocGet2c3 !== '' && strpos($changelocGet2c3, 'mini_admin_change_location_limits_read($pdo)') !== false && strpos($changelocGet2c3, "'not_found'") !== false && strpos($changelocGet2c3, "'obj' => \$snapshot") !== false);
check('2C3 change-location set: free/all allow-list, bounded int, locked JSON preserve, literal update, audit', $changelocSet2c3 !== '' && strpos($changelocSet2c3, "['free', 'all']") !== false && strpos($changelocSet2c3, "normalize_non_negative_amount(\$data['value'] ?? null)") !== false && strpos($changelocSet2c3, '$value > 2147483647') !== false && strpos($changelocSet2c3, 'SELECT limitnumber FROM setting LIMIT 1 FOR UPDATE') !== false && strpos($changelocSet2c3, "json_decode((string) (\$row['limitnumber'] ?? ''), true)") !== false && strpos($changelocSet2c3, '$decoded[$key] = $value;') !== false && strpos($changelocSet2c3, 'json_encode($decoded)') !== false && strpos($changelocSet2c3, 'UPDATE setting SET limitnumber = :value') !== false && strpos($changelocSet2c3, 'beginTransaction()') !== false && strpos($changelocSet2c3, 'commit()') !== false && strpos($changelocSet2c3, 'rollBack()') !== false && strpos($changelocSet2c3, "clearSelectCache('setting')") !== false && strpos($changelocSet2c3, "'key' => \$key") !== false && strpos($changelocSet2c3, "'value' => \$value") !== false && strpos($changelocSet2c3, "'actor_id' => \$actorId") !== false && strpos($changelocSet2c3, "'admin_change_location_limits_set'") !== false && strpos($changelocSet2c3, 'mini_admin_change_location_limits_read($pdo)') !== false && strpos($changelocSet2c3, 'SELECT *') === false && strpos($changelocSet2c3, "\$data['user_id']") === false && strpos($changelocSet2c3, 'update("') === false);
check('2C3 change-location reset: keyed 422-before-claim, literal mass reset transaction, cache + audit, {reset:true}', $changelocReset2c3 !== '' && strpos($changelocReset2c3, "\$actorId = (string) (\$ctx['user']['id'] ?? '')") !== false && strpos($changelocReset2c3, 'mini_idempotency_key($data)') !== false && strpos($changelocReset2c3, 'mini_idempotency_key($data)') < strpos($changelocReset2c3, 'mini_idempotency_claim') && strpos($changelocReset2c3, 'idempotency_key_required') !== false && strpos($changelocReset2c3, 'idempotency_key_required') < strpos($changelocReset2c3, 'mini_idempotency_claim') && strpos($changelocReset2c3, "mini_idempotency_claim(\$pdo, \$actorId, 'admin_user_location_limit_reset', \$idemKey)") !== false && strpos($changelocReset2c3, "UPDATE user SET limitchangeloc = '0'") !== false && strpos($changelocReset2c3, 'beginTransaction()') !== false && strpos($changelocReset2c3, 'commit()') !== false && strpos($changelocReset2c3, 'rollBack()') !== false && strpos($changelocReset2c3, "clearSelectCache('user')") !== false && strpos($changelocReset2c3, "logApiRequest(\$headers, ['actor_id' => \$actorId], 'admin_user_location_limit_reset')") !== false && strpos($changelocReset2c3, "['reset' => true]") !== false && substr_count($changelocReset2c3, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($changelocReset2c3) && strpos($changelocReset2c3, 'SELECT *') === false && strpos($changelocReset2c3, "\$data['user_id']") === false && strpos($changelocReset2c3, 'update("') === false);

// --- Phase 2C3 Task 4: rewards settings read DTO + GET ---
$rewardsInt2c3 = fnSlice($miniapp, 'mini_admin_rewards_int');
$rewardsDto2c3 = fnSlice($miniapp, 'mini_admin_rewards_settings_dto');
$rewardsRead2c3 = fnSlice($miniapp, 'mini_admin_rewards_settings_read');
$rewardsGet2c3 = fnSlice($miniapp, 'mini_admin_rewards_settings_get');
checkAdminGate($miniapp, 'mini_admin_rewards_settings_get', 'GET');
check('2C3 rewards int helper: normalize, null -> 0, clamp 2147483647', $rewardsInt2c3 !== '' && strpos($rewardsInt2c3, 'normalize_non_negative_amount($value)') !== false && strpos($rewardsInt2c3, '$amount === null') !== false && strpos($rewardsInt2c3, '$amount > 2147483647') !== false);
check('2C3 rewards DTO: exact 20 allow-listed keys and frozen interpretations', $rewardsDto2c3 !== '' && strpos($rewardsDto2c3, "'lottery_enabled' =>") !== false && strpos($rewardsDto2c3, "'lottery_agent_enabled' =>") !== false && strpos($rewardsDto2c3, "'lottery_prize_one' =>") !== false && strpos($rewardsDto2c3, "'lottery_prize_two' =>") !== false && strpos($rewardsDto2c3, "'lottery_prize_three' =>") !== false && strpos($rewardsDto2c3, "'wheel_first_purchase_enabled' =>") !== false && strpos($rewardsDto2c3, "'wheel_agent_enabled' =>") !== false && strpos($rewardsDto2c3, "'wheel_dice_enabled' =>") !== false && strpos($rewardsDto2c3, "'wheel_prize' =>") !== false && strpos($rewardsDto2c3, "'affiliate_commission_enabled' =>") !== false && strpos($rewardsDto2c3, "'affiliate_first_buy_enabled' =>") !== false && strpos($rewardsDto2c3, "'affiliate_start_gift_enabled' =>") !== false && strpos($rewardsDto2c3, "'affiliate_commission_percent' =>") !== false && strpos($rewardsDto2c3, "'affiliate_start_gift_amount' =>") !== false && strpos($rewardsDto2c3, "'affiliate_referral_enabled' =>") !== false && strpos($rewardsDto2c3, "'affiliate_referral_threshold' =>") !== false && strpos($rewardsDto2c3, "'affiliate_referral_volume' =>") !== false && strpos($rewardsDto2c3, "'affiliate_referral_time' =>") !== false && strpos($rewardsDto2c3, "'affiliate_banner_media' =>") !== false && strpos($rewardsDto2c3, "'affiliate_banner_text' =>") !== false && stripos($rewardsDto2c3, 'SELECT') === false && strpos($rewardsDto2c3, 'password') === false && strpos($rewardsDto2c3, 'secret') === false && strpos($rewardsDto2c3, 'token') === false);
check('2C3 rewards DTO: exact source mappings/defaults and JSON preservation keys', $rewardsDto2c3 !== '' && strpos($rewardsDto2c3, "\$settingRow['scorestatus'] ?? '0'") !== false && strpos($rewardsDto2c3, "\$settingRow['Lotteryagent'] ?? '0'") !== false && strpos($rewardsDto2c3, "\$settingRow['Lottery_prize'] ?? ''") !== false && strpos($rewardsDto2c3, "\$settingRow['statusfirstwheel'] ?? '0'") !== false && strpos($rewardsDto2c3, "\$settingRow['wheelagent'] ?? '0'") !== false && strpos($rewardsDto2c3, "\$settingRow['Dice'] ?? '0'") !== false && strpos($rewardsDto2c3, "\$settingRow['wheelـluck_price'] ?? '0'") !== false && strpos($rewardsDto2c3, "\$settingRow['affiliatespercentage'] ?? '0'") !== false && strpos($rewardsDto2c3, "\$settingRow['referral_rewards'] ?? ''") !== false && strpos($rewardsDto2c3, "\$affiliateRow['status_commission'] ?? ''") !== false && strpos($rewardsDto2c3, "\$affiliateRow['porsant_one_buy'] ?? ''") !== false && strpos($rewardsDto2c3, "\$affiliateRow['Discount'] ?? ''") !== false && strpos($rewardsDto2c3, "\$affiliateRow['price_Discount'] ?? '0'") !== false && strpos($rewardsDto2c3, "\$affiliateRow['id_media'] ?? ''") !== false && strpos($rewardsDto2c3, "\$affiliateRow['description'] ?? ''") !== false && strpos($rewardsDto2c3, "=== 'oncommission'") !== false && strpos($rewardsDto2c3, "=== 'on_buy_porsant'") !== false && strpos($rewardsDto2c3, "=== 'onDiscountaffiliates'") !== false && strpos($rewardsDto2c3, "=== 'on'") !== false && strpos($rewardsDto2c3, "['one'] ?? 0") !== false && strpos($rewardsDto2c3, "['tow'] ?? 0") !== false && strpos($rewardsDto2c3, "['theree'] ?? 0") !== false && strpos($rewardsDto2c3, "['threshold'] ?? 0") !== false && strpos($rewardsDto2c3, "['volume'] ?? 0") !== false && strpos($rewardsDto2c3, "['time'] ?? 0") !== false);
check('2C3 rewards read: exact explicit columns for setting + affiliates, LIMIT 1, null if either missing', $rewardsRead2c3 !== '' && strpos($rewardsRead2c3, 'SELECT scorestatus, Lotteryagent, Lottery_prize, statusfirstwheel, wheelagent, Dice, wheelـluck_price, affiliatespercentage, referral_rewards FROM setting LIMIT 1') !== false && strpos($rewardsRead2c3, 'SELECT status_commission, porsant_one_buy, Discount, price_Discount, id_media, description FROM affiliates LIMIT 1') !== false && strpos($rewardsRead2c3, 'if (!is_array($settingRow) || !is_array($affiliateRow)) { return null; }') !== false && strpos($rewardsRead2c3, 'mini_admin_rewards_settings_dto($settingRow, $affiliateRow)') !== false && strpos($rewardsRead2c3, 'SELECT *') === false);
check('2C3 rewards get: gate + read helper + 404 + snapshot obj', $rewardsGet2c3 !== '' && strpos($rewardsGet2c3, 'mini_admin_rewards_settings_read($pdo)') !== false && strpos($rewardsGet2c3, "'not_found'") !== false && strpos($rewardsGet2c3, "'obj' => \$snapshot") !== false);

// --- Phase 2C3 Task 5: rewards settings write ---
$rewardsSet2c3 = fnSlice($miniapp, 'mini_admin_rewards_settings_set');
checkAdminGate($miniapp, 'mini_admin_rewards_settings_set', 'POST');
$rewardsKeys2c3 = ['lottery_enabled', 'lottery_agent_enabled', 'lottery_prize_one', 'lottery_prize_two', 'lottery_prize_three', 'wheel_first_purchase_enabled', 'wheel_agent_enabled', 'wheel_dice_enabled', 'wheel_prize', 'affiliate_commission_enabled', 'affiliate_first_buy_enabled', 'affiliate_start_gift_enabled', 'affiliate_commission_percent', 'affiliate_start_gift_amount', 'affiliate_referral_enabled', 'affiliate_referral_threshold', 'affiliate_referral_volume', 'affiliate_referral_time', 'affiliate_banner_media', 'affiliate_banner_text'];
$rewardsKeyList2c3 = "['" . implode("', '", $rewardsKeys2c3) . "']";
check('2C3 rewards set: exact 20-key allow-list, actor context, no key/idempotency requirement', $rewardsSet2c3 !== '' && strpos($rewardsSet2c3, "\$actorId = (string) (\$ctx['user']['id'] ?? '')") !== false && strpos($rewardsSet2c3, $rewardsKeyList2c3) !== false && strpos($rewardsSet2c3, 'mini_idempotency_key') === false && strpos($rewardsSet2c3, 'mini_idempotency_claim') === false && strpos($rewardsSet2c3, 'mini_idempotency_store') === false);
check('2C3 rewards set: fixed maps cover all mappings, JSON keys mapped exactly, banner scalar guards', $rewardsSet2c3 !== '' && strpos($rewardsSet2c3, "'lottery_enabled' => ['table' => 'setting', 'column' => 'scorestatus', 'on' => '1', 'off' => '0']") !== false && strpos($rewardsSet2c3, "'lottery_agent_enabled' => ['table' => 'setting', 'column' => 'Lotteryagent', 'on' => '1', 'off' => '0']") !== false && strpos($rewardsSet2c3, "'wheel_first_purchase_enabled' => ['table' => 'setting', 'column' => 'statusfirstwheel', 'on' => '1', 'off' => '0']") !== false && strpos($rewardsSet2c3, "'wheel_agent_enabled' => ['table' => 'setting', 'column' => 'wheelagent', 'on' => '1', 'off' => '0']") !== false && strpos($rewardsSet2c3, "'wheel_dice_enabled' => ['table' => 'setting', 'column' => 'Dice', 'on' => '1', 'off' => '0']") !== false && strpos($rewardsSet2c3, "'affiliate_commission_enabled' => ['table' => 'affiliates', 'column' => 'status_commission', 'on' => 'oncommission', 'off' => 'offcommission']") !== false && strpos($rewardsSet2c3, "'affiliate_first_buy_enabled' => ['table' => 'affiliates', 'column' => 'porsant_one_buy', 'on' => 'on_buy_porsant', 'off' => 'off_buy_porsant']") !== false && strpos($rewardsSet2c3, "'affiliate_start_gift_enabled' => ['table' => 'affiliates', 'column' => 'Discount', 'on' => 'onDiscountaffiliates', 'off' => 'offDiscountaffiliates']") !== false && strpos($rewardsSet2c3, "'wheel_prize' => ['table' => 'setting', 'column' => 'wheelـluck_price', 'max' => 2147483647]") !== false && strpos($rewardsSet2c3, "'affiliate_commission_percent' => ['table' => 'setting', 'column' => 'affiliatespercentage', 'max' => 100]") !== false && strpos($rewardsSet2c3, "'affiliate_start_gift_amount' => ['table' => 'affiliates', 'column' => 'price_Discount', 'max' => 2147483647]") !== false && strpos($rewardsSet2c3, "'lottery_prize_one' => 'one'") !== false && strpos($rewardsSet2c3, "'lottery_prize_two' => 'tow'") !== false && strpos($rewardsSet2c3, "'lottery_prize_three' => 'theree'") !== false && strpos($rewardsSet2c3, "'affiliate_referral_threshold' => 'threshold'") !== false && strpos($rewardsSet2c3, "'affiliate_referral_volume' => 'volume'") !== false && strpos($rewardsSet2c3, "'affiliate_referral_time' => 'time'") !== false && strpos($rewardsSet2c3, 'mb_strlen($text) > 300') !== false && strpos($rewardsSet2c3, 'mb_strlen($text) > 1024') !== false && strpos($rewardsSet2c3, "UPDATE affiliates SET id_media = :value") !== false && strpos($rewardsSet2c3, "UPDATE affiliates SET description = :value") !== false);
check('2C3 rewards set: locks both rows before write, 404 on missing, JSON preserve + fixed updates, transaction, cache, audit, snapshot', $rewardsSet2c3 !== '' && strpos($rewardsSet2c3, 'SELECT scorestatus, Lotteryagent, Lottery_prize, statusfirstwheel, wheelagent, Dice, wheelـluck_price, affiliatespercentage, referral_rewards FROM setting LIMIT 1 FOR UPDATE') !== false && strpos($rewardsSet2c3, 'SELECT status_commission, porsant_one_buy, Discount, price_Discount, id_media, description FROM affiliates LIMIT 1 FOR UPDATE') !== false && strpos($rewardsSet2c3, 'if (!is_array($settingRow) || !is_array($affiliateRow))') !== false && strpos($rewardsSet2c3, 'beginTransaction()') !== false && strpos($rewardsSet2c3, 'commit()') !== false && strpos($rewardsSet2c3, 'rollBack()') !== false && strpos($rewardsSet2c3, 'UPDATE setting SET Lottery_prize = :value') !== false && strpos($rewardsSet2c3, 'UPDATE setting SET referral_rewards = :value') !== false && strpos($rewardsSet2c3, "UPDATE {\$def['table']} SET {\$def['column']} = :value") !== false && strpos($rewardsSet2c3, "\$decoded[\$member] = \$amount;") !== false && strpos($rewardsSet2c3, "clearSelectCache('setting')") !== false && strpos($rewardsSet2c3, "clearSelectCache('affiliates')") !== false && strpos($rewardsSet2c3, "['key' => \$key, 'value' => \$logValue, 'actor_id' => \$actorId]") !== false && strpos($rewardsSet2c3, "'admin_rewards_settings_set'") !== false && strpos($rewardsSet2c3, 'mini_admin_rewards_settings_read($pdo)') !== false && strpos($rewardsSet2c3, 'SELECT *') === false && strpos($rewardsSet2c3, 'information_schema') === false && strpos($rewardsSet2c3, 'update("') === false && strpos($rewardsSet2c3, "\$data['column']") === false && strpos($rewardsSet2c3, "\$data['user_id']") === false);

// --- Phase 2C3 Task 6: frontend types + read hooks ---
$adminTypes2c3 = src($root . '/app-src/src/lib/types.ts');
foreach ([['AdminTestLimits', 'interface'], ['AdminChangeLocationLimits', 'interface'], ['AdminUserTestLimitResult', 'interface'], ['AdminLocationResetResult', 'interface'], ['AdminRewardsSettingKey', 'type'], ['AdminRewardsSettings', 'interface']] as $typeSpec2c3) {
    check("2C3 types: {$typeSpec2c3[0]}", strpos($adminTypes2c3, "export {$typeSpec2c3[1]} {$typeSpec2c3[0]}") !== false);
}
check('2C3 types: AdminUserDetail adds limit_usertest and rewards DTO has exact 20 keys', $adminTypes2c3 !== '' && strpos($adminTypes2c3, 'limit_usertest: number') !== false && strpos($adminTypes2c3, 'default_limit: number') !== false && strpos($adminTypes2c3, 'free: number') !== false && strpos($adminTypes2c3, 'all: number') !== false && strpos($adminTypes2c3, 'lottery_enabled: boolean') !== false && strpos($adminTypes2c3, 'affiliate_banner_media: string') !== false && strpos($adminTypes2c3, 'affiliate_banner_text: string') !== false && strpos($adminTypes2c3, 'cardpayment: boolean') !== false);
$adminQueries2c3 = src($root . '/app-src/src/lib/queries.ts');
$adminHook2c3 = static function (string $source, string $fn): string {
    $start = strpos($source, 'export function ' . $fn . '(');
    if ($start === false) { return ''; }
    $next = strpos($source, "\nexport function ", $start + 1);
    return $next === false ? substr($source, $start) : substr($source, $start, $next - $start);
};
$hookSpecs2c3 = ['useAdminTestLimits' => ['admin_test_limits_get', 'AdminTestLimits'], 'useAdminChangeLocationLimits' => ['admin_change_location_limits_get', 'AdminChangeLocationLimits'], 'useAdminRewardsSettings' => ['admin_rewards_settings_get', 'AdminRewardsSettings']];
foreach ($hookSpecs2c3 as $hookFn2c3 => [$hookAction2c3, $hookType2c3]) {
    $hookSrc2c3 = $adminHook2c3($adminQueries2c3, $hookFn2c3);
    check("2C3 queries: {$hookFn2c3} GET payload + staleTime/retry", $hookSrc2c3 !== '' && strpos($hookSrc2c3, "'{$hookAction2c3}'") !== false && strpos($hookSrc2c3, "{ method: 'GET' }") !== false && strpos($hookSrc2c3, 'staleTime: 30_000') !== false && strpos($hookSrc2c3, 'retry: false') !== false && strpos($hookSrc2c3, '{}') !== false && strpos($hookSrc2c3, $hookType2c3) !== false);
}
foreach (['adminTestLimits', 'adminChangeLocationLimits', 'adminRewardsSettings'] as $keyName2c3) {
    check("2C3 queries: {$keyName2c3} key is admin-namespaced", preg_match('/' . $keyName2c3 . ':\s*\(\)\s*=>\s*\[\'admin\',/', $adminQueries2c3) === 1);
}

// --- Phase 2C3 Task 7: admin-actions.ts limits/rewards mutations ---
$adminActions2c3 = src($root . '/app-src/src/lib/admin-actions.ts');
foreach (['adminTestLimitsSet', 'adminUserTestLimit', 'adminChangeLocationLimitsSet', 'adminUserLocationLimitReset', 'adminRewardsSettingsSet'] as $fn2c3) {
    check("2C3 admin-actions: {$fn2c3}", strpos($adminActions2c3, "export async function {$fn2c3}(") !== false);
}
foreach (['admin_test_limits_set', 'admin_user_test_limit', 'admin_change_location_limits_set', 'admin_user_location_limit_reset', 'admin_rewards_settings_set'] as $actionLiteral2c3) {
    check("2C3 admin-actions: literal {$actionLiteral2c3} once", substr_count($adminActions2c3, "'{$actionLiteral2c3}'") === 1);
}
check('2C3 admin-actions: keyed mutations resolve idempotency and limits/reward guards enforce bounds', $adminActions2c3 !== '' && substr_count($adminActions2c3, 'idempotency_key: resolveIdempotencyKey(idempotencyKey)') === 58 && strpos($adminActions2c3, 'REWARD_SETTING_KEYS') !== false && strpos($adminActions2c3, "'lottery_enabled'") !== false && strpos($adminActions2c3, "'affiliate_banner_text'") !== false && strpos($adminActions2c3, 'requireSettingInt') !== false && strpos($adminActions2c3, 'MAX_SETTING_INT') !== false && strpos($adminActions2c3, 'clean.length >') !== false && strpos($adminActions2c3, '300') !== false && strpos($adminActions2c3, '1024') !== false && strpos($adminActions2c3, 'crypto.randomUUID') === false);

// --- Phase 2C3 Task 8: limits settings admin screen + i18n ---
$limitComponentSrc2c3 = src($root . '/app-src/src/components/admin/admin-limit-settings.tsx');
check('2C3 limit component: exists with root testid and uses hooks/mutations', $limitComponentSrc2c3 !== '' && strpos($limitComponentSrc2c3, 'data-testid="admin-limit-settings"') !== false && strpos($limitComponentSrc2c3, 'useAdminTestLimits(true)') !== false && strpos($limitComponentSrc2c3, 'useAdminChangeLocationLimits(true)') !== false && strpos($limitComponentSrc2c3, 'adminTestLimitsSet(') !== false && strpos($limitComponentSrc2c3, 'adminChangeLocationLimitsSet(') !== false && strpos($limitComponentSrc2c3, 'adminUserLocationLimitReset(') !== false && strpos($limitComponentSrc2c3, 'useMutation(') !== false && strpos($limitComponentSrc2c3, 'ConfirmSheet') !== false);
check('2C3 limit component: persistent attempt keys only, never raw key minting', $limitComponentSrc2c3 !== '' && strpos($limitComponentSrc2c3, 'persistentIdempotencyKey(') !== false && strpos($limitComponentSrc2c3, 'clearIdempotencyKey(') !== false && strpos($limitComponentSrc2c3, 'newIdempotencyKey') === false && strpos($limitComponentSrc2c3, 'crypto.randomUUID') === false);
check('2C3 limit component: exact controls/testids for default/free/all/reset', $limitComponentSrc2c3 !== '' && strpos($limitComponentSrc2c3, 'id="admin-test-default-limit"') !== false && strpos($limitComponentSrc2c3, 'data-testid="admin-test-default-save"') !== false && strpos($limitComponentSrc2c3, 'id="admin-change-location-free"') !== false && strpos($limitComponentSrc2c3, 'data-testid="admin-change-location-free-save"') !== false && strpos($limitComponentSrc2c3, 'id="admin-change-location-all"') !== false && strpos($limitComponentSrc2c3, 'data-testid="admin-change-location-all-save"') !== false && strpos($limitComponentSrc2c3, 'data-testid="admin-change-location-reset"') !== false);
$adminScreen2c3 = src($root . '/app-src/src/screens/admin.tsx');
check('2C3 admin screen: Settings tab composes AdminLimitSettings', $adminScreen2c3 !== '' && strpos($adminScreen2c3, "import { AdminLimitSettings } from '../components/admin/admin-limit-settings'") !== false && strpos($adminScreen2c3, '<AdminCardSettings') !== false && strpos($adminScreen2c3, '<AdminLimitSettings') !== false);
$i18nSrc2c3 = src($root . '/app-src/src/lib/i18n.tsx');
$i18nRequired2c3 = ['admin.limitSettingsTitle', 'admin.testLimitTitle', 'admin.testLimitDesc', 'admin.testLimitValue', 'admin.testLimitConfirmTitle', 'admin.changeLocationLimitsTitle', 'admin.changeLocationFree', 'admin.changeLocationAll', 'admin.locationResetButton', 'admin.locationResetTitle', 'admin.locationResetDesc'];
foreach ($i18nRequired2c3 as $i18nKey2c3) {
    check("2C3 limits i18n {$i18nKey2c3} fa+en", substr_count($i18nSrc2c3, "'{$i18nKey2c3}'") === 2);
}
$usedLimitKeys2c3 = [];
if (preg_match_all("/'(admin\\.[A-Za-z0-9._]+)'/", $limitComponentSrc2c3, $usedLimitMatches2c3)) { $usedLimitKeys2c3 = array_values(array_unique($usedLimitMatches2c3[1])); }
$missingLimitKeys2c3 = [];
foreach ($usedLimitKeys2c3 as $usedLimitKey2c3) { if (substr_count($i18nSrc2c3, "'{$usedLimitKey2c3}'") !== 2) { $missingLimitKeys2c3[] = $usedLimitKey2c3; } }
check('2C3 limits i18n: every admin.* key referenced by limit UI exists in fa and en', $usedLimitKeys2c3 !== [] && $missingLimitKeys2c3 === []);

// --- Phase 2C3 Task 9: rewards settings admin screen + i18n ---
$rewardsComponentSrc2c3 = src($root . '/app-src/src/components/admin/admin-rewards-settings.tsx');
check('2C3 rewards component: exists, hook + mutation usage, root testid', $rewardsComponentSrc2c3 !== '' && strpos($rewardsComponentSrc2c3, 'data-testid="admin-rewards-settings"') !== false && strpos($rewardsComponentSrc2c3, 'useAdminRewardsSettings(true)') !== false && strpos($rewardsComponentSrc2c3, 'adminRewardsSettingsSet(') !== false && strpos($rewardsComponentSrc2c3, 'useMutation(') !== false);
check('2C3 rewards component: all 20 keys wired to generic toggle/number/text controls', $rewardsComponentSrc2c3 !== '' && strpos($rewardsComponentSrc2c3, 'data-testid={`admin-rewards-toggle-${itemKey}`}') !== false && strpos($rewardsComponentSrc2c3, 'id={`admin-rewards-${itemKey}`}') !== false && strpos($rewardsComponentSrc2c3, 'data-testid={`admin-rewards-save-${itemKey}`}') !== false && strpos($rewardsComponentSrc2c3, "'lottery_enabled'") !== false && strpos($rewardsComponentSrc2c3, "'affiliate_banner_text'") !== false && strpos($rewardsComponentSrc2c3, 'ConfirmSheet') === false && strpos($rewardsComponentSrc2c3, 'newIdempotencyKey') === false && strpos($rewardsComponentSrc2c3, 'crypto.randomUUID') === false);
$adminScreen2c3b = src($root . '/app-src/src/screens/admin.tsx');
check('2C3 admin screen: Settings tab composes AdminRewardsSettings', $adminScreen2c3b !== '' && strpos($adminScreen2c3b, "import { AdminRewardsSettings } from '../components/admin/admin-rewards-settings'") !== false && strpos($adminScreen2c3b, '<AdminLimitSettings') !== false && strpos($adminScreen2c3b, '<AdminRewardsSettings') !== false);
$i18nSrc2c3b = src($root . '/app-src/src/lib/i18n.tsx');
$rewardsKeysUi2c3 = ['lottery_enabled', 'lottery_agent_enabled', 'lottery_prize_one', 'lottery_prize_two', 'lottery_prize_three', 'wheel_first_purchase_enabled', 'wheel_agent_enabled', 'wheel_dice_enabled', 'wheel_prize', 'affiliate_commission_enabled', 'affiliate_first_buy_enabled', 'affiliate_start_gift_enabled', 'affiliate_commission_percent', 'affiliate_start_gift_amount', 'affiliate_referral_enabled', 'affiliate_referral_threshold', 'affiliate_referral_volume', 'affiliate_referral_time', 'affiliate_banner_media', 'affiliate_banner_text'];
$rewardsI18n2c3 = array_merge(['admin.rewardsSettingsTitle', 'admin.rewardsLotteryTitle', 'admin.rewardsWheelTitle', 'admin.rewardsAffiliateTitle'], array_map(static fn (string $key): string => 'admin.rewards.' . $key, $rewardsKeysUi2c3));
foreach ($rewardsI18n2c3 as $i18nKey2c3b) {
    check("2C3 rewards i18n {$i18nKey2c3b} fa+en", substr_count($i18nSrc2c3b, "'{$i18nKey2c3b}'") === 2);
}
$usedRewardsKeys2c3 = [];
if (preg_match_all("/'(admin\\.[A-Za-z0-9._]+)'/", $rewardsComponentSrc2c3, $usedRewardsMatches2c3)) { $usedRewardsKeys2c3 = array_values(array_unique($usedRewardsMatches2c3[1])); }
$missingRewardsKeys2c3 = [];
foreach ($usedRewardsKeys2c3 as $usedRewardsKey2c3) { if (substr_count($i18nSrc2c3b, "'{$usedRewardsKey2c3}'") !== 2) { $missingRewardsKeys2c3[] = $usedRewardsKey2c3; } }
check('2C3 rewards i18n: every admin.* key referenced by rewards UI exists in fa and en', $usedRewardsKeys2c3 !== [] && $missingRewardsKeys2c3 === []);

// --- Phase 2C3 Task 10: user detail test-limit form + i18n ---
$adminUserDetail2c3 = src($root . '/app-src/src/components/admin/admin-user-detail.tsx');
check('2C3 user detail: limit_usertest status, testLimit form/mutation, keyed attempt, action button', $adminUserDetail2c3 !== '' && strpos($adminUserDetail2c3, 'adminUserTestLimit') !== false && strpos($adminUserDetail2c3, 'detail.data.limit_usertest') !== false && strpos($adminUserDetail2c3, "'testLimit'") !== false && strpos($adminUserDetail2c3, "testLimit: 'user-test-limit'") !== false && strpos($adminUserDetail2c3, "keys.attemptKey('user-test-limit'") !== false && strpos($adminUserDetail2c3, "finishSuccess('user-test-limit'") !== false && strpos($adminUserDetail2c3, 'data-testid="admin-user-test-limit"') !== false && strpos($adminUserDetail2c3, 'id="admin-user-test-limit-input"') !== false && strpos($adminUserDetail2c3, "t('admin.testAccountLimit')") !== false && strpos($adminUserDetail2c3, 'ConfirmSheet') !== false);
$i18nSrc2c3c = src($root . '/app-src/src/lib/i18n.tsx');
check('2C3 user-detail i18n admin.testAccountLimit fa+en', substr_count($i18nSrc2c3c, "'admin.testAccountLimit'") === 2);
$usedUserDetailKeys2c3 = [];
if (preg_match_all("/'(admin\\.[A-Za-z0-9._]+)'/", $adminUserDetail2c3, $usedUserDetailMatches2c3)) { $usedUserDetailKeys2c3 = array_values(array_unique($usedUserDetailMatches2c3[1])); }
$missingUserDetailKeys2c3 = [];
foreach ($usedUserDetailKeys2c3 as $usedUserDetailKey2c3) { if (substr_count($i18nSrc2c3c, "'{$usedUserDetailKey2c3}'") !== 2) { $missingUserDetailKeys2c3[] = $usedUserDetailKey2c3; } }
check('2C3 user-detail i18n: every admin.* key referenced by user detail exists in fa and en', $usedUserDetailKeys2c3 !== [] && $missingUserDetailKeys2c3 === []);

// --- Phase 2C3 Task 12: cross-cutting regression sweep ---
$phase2c3Handlers = [
    'admin_test_limits_get' => ['mini_admin_test_limits_get', 'GET'],
    'admin_test_limits_set' => ['mini_admin_test_limits_set', 'POST'],
    'admin_user_test_limit' => ['mini_admin_user_test_limit', 'POST'],
    'admin_change_location_limits_get' => ['mini_admin_change_location_limits_get', 'GET'],
    'admin_change_location_limits_set' => ['mini_admin_change_location_limits_set', 'POST'],
    'admin_user_location_limit_reset' => ['mini_admin_user_location_limit_reset', 'POST'],
    'admin_rewards_settings_get' => ['mini_admin_rewards_settings_get', 'GET'],
    'admin_rewards_settings_set' => ['mini_admin_rewards_settings_set', 'POST'],
];
$phase2c3Public = between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];');
$phase2c3Dispatch = between($miniapp, 'match ($action) {', '};');
foreach ($phase2c3Handlers as $phase2c3Action => [$phase2c3Fn, $phase2c3Method]) {
    $phase2c3Slice = fnSlice($miniapp, $phase2c3Fn);
    check("2C3 sweep: {$phase2c3Action} dispatched once", substr_count($phase2c3Dispatch, "'{$phase2c3Action}' =>") === 1);
    check("2C3 sweep: {$phase2c3Action} not public", strpos($phase2c3Public, $phase2c3Action) === false);
    check("2C3 sweep: {$phase2c3Action} method-first {$phase2c3Method}", $phase2c3Slice !== '' && strpos($phase2c3Slice, "if (\$method !== '{$phase2c3Method}')") !== false && strpos($phase2c3Slice, "if (\$method !== '{$phase2c3Method}')") < strpos($phase2c3Slice, 'mini_admin_context()'));
    check("2C3 sweep: {$phase2c3Action} 403 not_admin then 402 fresh blocked", $phase2c3Slice !== '' && strpos($phase2c3Slice, "'msg' => 'not_admin'") !== false && strpos($phase2c3Slice, "\$ctx['user']['User_Status']") !== false && strpos($phase2c3Slice, 'http_response_code(402)') !== false);
    check("2C3 sweep: {$phase2c3Action} never reads client-supplied user_id", $phase2c3Slice !== '' && strpos($phase2c3Slice, "\$data['user_id']") === false);
}
foreach (['admin_test_limits_set', 'admin_user_test_limit', 'admin_user_location_limit_reset'] as $phase2c3KeyedAction) {
    $phase2c3KeyedSlice = fnSlice($miniapp, $phase2c3Handlers[$phase2c3KeyedAction][0]);
    $phase2c3KeyPos = strpos($phase2c3KeyedSlice, 'idempotency_key_required');
    $phase2c3ClaimPos = strpos($phase2c3KeyedSlice, 'mini_idempotency_claim');
    check("2C3 sweep: {$phase2c3KeyedAction} keyed 422-before-claim, single store, store-before-echo", $phase2c3KeyedSlice !== '' && strpos($phase2c3KeyedSlice, 'mini_idempotency_key($data)') !== false && $phase2c3KeyPos !== false && $phase2c3ClaimPos !== false && $phase2c3KeyPos < $phase2c3ClaimPos && substr_count($phase2c3KeyedSlice, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($phase2c3KeyedSlice) && strpos($phase2c3KeyedSlice, "mini_idempotency_claim(\$pdo, \$actorId, '{$phase2c3KeyedAction}', \$idemKey)") !== false);
}
foreach (['admin_test_limits_set', 'admin_user_test_limit', 'admin_change_location_limits_set', 'admin_user_location_limit_reset', 'admin_rewards_settings_set'] as $phase2c3ActorAction) {
    $phase2c3ActorSlice = fnSlice($miniapp, $phase2c3Handlers[$phase2c3ActorAction][0]);
    check("2C3 sweep: {$phase2c3ActorAction} actor id from fresh context only", $phase2c3ActorSlice !== '' && strpos($phase2c3ActorSlice, "\$actorId = (string) (\$ctx['user']['id'] ?? '')") !== false);
}
$phase2c3Region = between($miniapp, 'function mini_admin_test_limits_dto', 'function mini_admin_panel_credential_fields');
$phase2c3Region = str_replace($p3aRegion, '', $phase2c3Region);
check('2C3 sweep: no legacy update() writer in Phase 2C3 handlers', $phase2c3Region !== '' && strpos($phase2c3Region, 'update("') === false && strpos($phase2c3Region, "update('") === false);
check('2C3 sweep: no SELECT * in Phase 2C3 handlers', $phase2c3Region !== '' && strpos($phase2c3Region, 'SELECT *') === false);
check('2C3 sweep: no generic settings/deposit writers or column discovery', $phase2c3Region !== '' && strpos($phase2c3Region, 'information_schema') === false && strpos($phase2c3Region, 'setShopSettingValue(') === false && strpos($phase2c3Region, 'admin_deposit_group_save(') === false);
check('2C3 sweep: no credential columns referenced in Phase 2C3 handlers', $phase2c3Region !== '' && strpos($phase2c3Region, 'webhook_secret') === false && strpos($phase2c3Region, 'oidc_client_secret') === false && strpos($phase2c3Region, 'oidc_client_id') === false && strpos($phase2c3Region, 'password_panel') === false && strpos($phase2c3Region, 'url_panel') === false && strpos($phase2c3Region, 'bot_token') === false && strpos($phase2c3Region, 'walletaddress') === false);
foreach (['mini_admin_test_limits_dto', 'mini_admin_change_location_limits_dto', 'mini_admin_rewards_settings_dto', 'mini_admin_user_detail_dto'] as $phase2c3DtoFn) {
    $phase2c3Dto = fnSlice($miniapp, $phase2c3DtoFn);
    check("2C3 sweep: {$phase2c3DtoFn} hides secrets", $phase2c3Dto !== '' && strpos($phase2c3Dto, 'password') === false && strpos($phase2c3Dto, 'secret') === false && strpos($phase2c3Dto, 'token') === false && strpos($phase2c3Dto, 'url_panel') === false && strpos($phase2c3Dto, 'SELECT *') === false);
}
$phase2c3SettingSchema = src($root . '/db/tables/setting.php');
$phase2c3AffiliateSchema = src($root . '/db/tables/affiliates.php');
$phase2c3UserSchema = src($root . '/db/tables/user.php');
foreach (['limit_usertest_all', 'limitnumber', 'scorestatus', 'Lottery_prize', 'Lotteryagent', 'statusfirstwheel', 'wheelagent', 'Dice', 'wheelـluck_price', 'affiliatespercentage', 'referral_rewards'] as $phase2c3SettingColumn) {
    check("2C3 sweep: setting schema contains {$phase2c3SettingColumn}", strpos($phase2c3SettingSchema, $phase2c3SettingColumn) !== false);
}
foreach (['status_commission', 'porsant_one_buy', 'Discount', 'price_Discount', 'id_media', 'description'] as $phase2c3AffiliateColumn) {
    check("2C3 sweep: affiliates schema contains {$phase2c3AffiliateColumn}", strpos($phase2c3AffiliateSchema, $phase2c3AffiliateColumn) !== false);
}
check('2C3 sweep: user schema contains limit_usertest and limitchangeloc', strpos($phase2c3UserSchema, 'limit_usertest') !== false && strpos($phase2c3UserSchema, 'limitchangeloc') !== false);
$browserSrc2c3 = src($root . '/tests/browser_mode_regression.php');
$authedLine2c3 = between($browserSrc2c3, '$authedActions = [', '];');
foreach (['admin_test_limits_get', 'admin_change_location_limits_get', 'admin_rewards_settings_get'] as $phase2c3BrowserGet) {
    check("2C3 browser authed: {$phase2c3BrowserGet}", strpos($authedLine2c3, "'{$phase2c3BrowserGet}'") !== false);
}
check('2C3 browser count labels refreshed to 103 authed / 110 token-less', strpos($browserSrc2c3, 'all 145 authed actions') !== false && strpos($browserSrc2c3, 'all 152 actions') !== false);

// --- Phase 2D1 Task 1: smart-rule read surface ---
$smartRuleSummary2d1 = fnSlice($miniapp, 'mini_admin_smart_rule_summary');
$smartRuleDto2d1 = fnSlice($miniapp, 'mini_admin_smart_rule_dto');
$smartRuleFetch2d1 = fnSlice($miniapp, 'mini_admin_smart_rule_fetch');
$smartRulesList2d1 = fnSlice($miniapp, 'mini_admin_smart_rules_list');
$smartRuleDetail2d1 = fnSlice($miniapp, 'mini_admin_smart_rule_detail');
checkAdminGate($miniapp, 'mini_admin_smart_rules_list', 'GET');
checkAdminGate($miniapp, 'mini_admin_smart_rule_detail', 'GET');
check('2D1 GET parser: rule_id scalar int key', strpos($miniapp, "'rule_id' => isset(\$_GET['rule_id']) && is_numeric(\$_GET['rule_id']) ? (int) \$_GET['rule_id'] : 0,") !== false);
check('2D1 smart rule summary: 8 allow-listed keys, bool active, no message/secret', $smartRuleSummary2d1 !== '' && strpos($smartRuleSummary2d1, "'id' => (int) (\$row['id'] ?? 0)") !== false && strpos($smartRuleSummary2d1, "'segment_param' => (int) (\$row['segment_param'] ?? 0)") !== false && strpos($smartRuleSummary2d1, "'active' => ((int) (\$row['active'] ?? 0)) === 1") !== false && strpos($smartRuleSummary2d1, "'message' =>") === false && strpos($smartRuleSummary2d1, 'SELECT') === false);
check('2D1 smart rule DTO: summary merge + message/button/targets/sent counts', $smartRuleDto2d1 !== '' && strpos($smartRuleDto2d1, 'array_merge(mini_admin_smart_rule_summary($row), [') !== false && strpos($smartRuleDto2d1, "'targets' => \$targets") !== false && strpos($smartRuleDto2d1, "'sent_recent' => \$sentRecent") !== false && strpos($smartRuleDto2d1, "'sent_total' => \$sentTotal") !== false);
check('2D1 smart rule fetch: explicit columns by id, no SELECT *', $smartRuleFetch2d1 !== '' && strpos($smartRuleFetch2d1, 'SELECT id, title, segment, segment_param, message, button, frequency, active, last_run, last_count FROM message_rules WHERE id = :rule_id LIMIT 1') !== false && strpos($smartRuleFetch2d1, 'SELECT *') === false);
check('2D1 smart rules list: explicit columns, DTO map, items envelope, no secrets', $smartRulesList2d1 !== '' && strpos($smartRulesList2d1, 'SELECT id, title, segment, segment_param, frequency, active, last_run, last_count FROM message_rules ORDER BY id DESC') !== false && strpos($smartRulesList2d1, 'mini_admin_smart_rule_summary($row)') !== false && strpos($smartRulesList2d1, "'items' => \$items") !== false && strpos($smartRulesList2d1, 'SELECT *') === false && strpos($smartRulesList2d1, "'message' =>") === false);
check('2D1 smart rule detail: 422 id, 404 missing, segment preview + sent window, DTO obj', $smartRuleDetail2d1 !== '' && strpos($smartRuleDetail2d1, "mini_scalar_int(\$data, 'rule_id', 0)") !== false && strpos($smartRuleDetail2d1, 'if ($ruleId <= 0)') !== false && strpos($smartRuleDetail2d1, 'http_response_code(404)') !== false && strpos($smartRuleDetail2d1, 'smart_segment_query($segment, $segmentParam, $params)') !== false && strpos($smartRuleDetail2d1, "'SELECT COUNT(*) FROM message_rule_sent WHERE rule_id = ? AND (? = 0 OR sent_at > ?)'") !== false && strpos($smartRuleDetail2d1, 'mini_admin_smart_rule_dto($row, $targets, $sentRecent, $sentTotal)') !== false && strpos($smartRuleDetail2d1, 'SELECT *') === false);

// --- Phase 2D1 Task 2: smart-rule create and toggle ---
$smartRuleCreate2d1 = fnSlice($miniapp, 'mini_admin_smart_rule_create');
$smartRuleToggle2d1 = fnSlice($miniapp, 'mini_admin_smart_rule_toggle');
checkAdminGate($miniapp, 'mini_admin_smart_rule_create', 'POST');
checkAdminGate($miniapp, 'mini_admin_smart_rule_toggle', 'POST');
check('2D1 smart rule create: code allow-lists for segment/button/frequency', $smartRuleCreate2d1 !== '' && strpos($smartRuleCreate2d1, "if (!in_array(\$segment, smart_rule_segments(), true))") !== false && strpos($smartRuleCreate2d1, "['none', 'buy', 'start', 'usertestbtn', 'helpbtn', 'affiliatesbtn', 'addbalance']") !== false && strpos($smartRuleCreate2d1, "['once', 'daily', 'weekly', 'monthly']") !== false);
check('2D1 smart rule create: bounded message, param only for param segments, derived title', $smartRuleCreate2d1 !== '' && strpos($smartRuleCreate2d1, "mb_strlen(\$message) > 4096") !== false && strpos($smartRuleCreate2d1, "if (!in_array(\$segment, ['away', 'active', 'power'], true)) { \$segmentParam = 0; }") !== false && strpos($smartRuleCreate2d1, "mb_substr(\$segment . (\$segmentParam > 0 ? ' (' . \$segmentParam . ')' : ''), 0, 200)") !== false);
check('2D1 smart rule create: ensure tables, prepared fixed-column insert, cache clear, non-secret audit', $smartRuleCreate2d1 !== '' && strpos($smartRuleCreate2d1, 'smart_msg_ensure_tables();') !== false && strpos($smartRuleCreate2d1, "'INSERT INTO message_rules (title, segment, segment_param, message, button, frequency, active, last_run, last_count, created_at, updated_at) VALUES (:title, :segment, :segment_param, :message, :button, :frequency, 1, 0, 0, :created_at, :updated_at)'") !== false && strpos($smartRuleCreate2d1, "clearSelectCache('message_rules')") !== false && strpos($smartRuleCreate2d1, "logApiRequest(\$headers, ['rule_id' => \$ruleId, 'segment' => \$segment, 'segment_param' => \$segmentParam, 'frequency' => \$frequency, 'actor_id' => \$actorId], 'admin_smart_rule_create')") !== false && strpos($smartRuleCreate2d1, 'SELECT *') === false && strpos($smartRuleCreate2d1, "\$data['user_id']") === false);
check('2D1 smart rule toggle: explicit boolean, 404 before update, pinned update, cache clear, audit', $smartRuleToggle2d1 !== '' && strpos($smartRuleToggle2d1, "!array_key_exists('active', \$data) || !is_scalar(\$data['active'])") !== false && strpos($smartRuleToggle2d1, 'filter_var($activeRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)') !== false && strpos($smartRuleToggle2d1, 'mini_admin_smart_rule_fetch($pdo, $ruleId)') !== false && strpos($smartRuleToggle2d1, 'http_response_code(404)') !== false && strpos($smartRuleToggle2d1, 'UPDATE message_rules SET active = :active, updated_at = :updated_at WHERE id = :rule_id') !== false && strpos($smartRuleToggle2d1, 'http_response_code(404)') < strpos($smartRuleToggle2d1, 'UPDATE message_rules SET active = :active') && strpos($smartRuleToggle2d1, "clearSelectCache('message_rules')") !== false && strpos($smartRuleToggle2d1, "'admin_smart_rule_toggle'") !== false && strpos($smartRuleToggle2d1, 'SELECT *') === false && strpos($smartRuleToggle2d1, "\$data['user_id']") === false);

// --- Phase 2D1 Task 3: smart-rule run now ---
$smartRuleRun2d1 = fnSlice($miniapp, 'mini_admin_smart_rule_run');
checkAdminGate($miniapp, 'mini_admin_smart_rule_run', 'POST');
check('2D1 smart rule run: keyed 422-before-claim, single store, store-before-echo, actor from context', $smartRuleRun2d1 !== '' && strpos($smartRuleRun2d1, 'mini_idempotency_key($data)') !== false && strpos($smartRuleRun2d1, 'idempotency_key_required') !== false && strpos($smartRuleRun2d1, 'idempotency_key_required') < strpos($smartRuleRun2d1, 'mini_idempotency_claim($pdo,') && strpos($smartRuleRun2d1, "mini_idempotency_claim(\$pdo, \$actorId, 'admin_smart_rule_run', \$idemKey)") !== false && substr_count($smartRuleRun2d1, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($smartRuleRun2d1) && strpos($smartRuleRun2d1, "\$actorId = (string) (\$ctx['user']['id'] ?? '')") !== false);
check('2D1 smart rule run: queue paths from __DIR__, busy guard for manual + smart queues', $smartRuleRun2d1 !== '' && strpos($smartRuleRun2d1, "\$manualQueuePath = __DIR__ . '/../cronbot/users.json';") !== false && strpos($smartRuleRun2d1, "\$queuePath = __DIR__ . '/../cronbot/smart_queue.json';") !== false && strpos($smartRuleRun2d1, "\$infoPath = __DIR__ . '/../cronbot/smart_info';") !== false && substr_count($smartRuleRun2d1, "'queue_busy'") === 2 && strpos($smartRuleRun2d1, 'http_response_code(409)') !== false);
check('2D1 smart rule run: bot parity candidates/window/batch and queue payload', $smartRuleRun2d1 !== '' && strpos($smartRuleRun2d1, 'smart_segment_users($segment, $segmentParam, 500)') !== false && strpos($smartRuleRun2d1, 'smart_rule_frequency_seconds((string) ($row[\'frequency\'] ?? \'once\'))') !== false && strpos($smartRuleRun2d1, "'SELECT id_user FROM message_rule_sent WHERE rule_id = ? AND (? = 0 OR sent_at > ?)'") !== false && strpos($smartRuleRun2d1, 'array_slice($batch, 0, 200)') !== false && strpos($smartRuleRun2d1, "json_encode(['rule_id' => \$ruleId, 'message' => (string) (\$row['message'] ?? ''), 'button' => (string) (\$row['button'] ?? 'none')])") !== false);
check('2D1 smart rule run: last_run only when queued, file failure 500 queue_failed, non-secret audit', $smartRuleRun2d1 !== '' && strpos($smartRuleRun2d1, 'if ($queued > 0)') !== false && strpos($smartRuleRun2d1, 'UPDATE message_rules SET last_run = :last_run, last_count = 0 WHERE id = :rule_id') !== false && strpos($smartRuleRun2d1, "'queue_failed'") !== false && strpos($smartRuleRun2d1, "logApiRequest(\$headers, ['rule_id' => \$ruleId, 'queued' => \$queued, 'actor_id' => \$actorId], 'admin_smart_rule_run')") !== false && strpos($smartRuleRun2d1, "'obj' => ['queued' => \$queued]") !== false && strpos($smartRuleRun2d1, 'SELECT *') === false && strpos($smartRuleRun2d1, "\$data['user_id']") === false && strpos($smartRuleRun2d1, 'update("') === false);

// --- Phase 2D1 Task 4: smart-rule delete ---
$smartRuleDelete2d1 = fnSlice($miniapp, 'mini_admin_smart_rule_delete');
checkAdminGate($miniapp, 'mini_admin_smart_rule_delete', 'POST');
check('2D1 smart rule delete: keyed 422-before-claim, single store, store-before-echo', $smartRuleDelete2d1 !== '' && strpos($smartRuleDelete2d1, 'mini_idempotency_key($data)') !== false && strpos($smartRuleDelete2d1, 'idempotency_key_required') !== false && strpos($smartRuleDelete2d1, 'idempotency_key_required') < strpos($smartRuleDelete2d1, 'mini_idempotency_claim($pdo,') && strpos($smartRuleDelete2d1, "mini_idempotency_claim(\$pdo, \$actorId, 'admin_smart_rule_delete', \$idemKey)") !== false && substr_count($smartRuleDelete2d1, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($smartRuleDelete2d1));
check('2D1 smart rule delete: 404 before transaction, atomic sent + rule delete, lost-race 409', $smartRuleDelete2d1 !== '' && strpos($smartRuleDelete2d1, 'mini_admin_smart_rule_fetch($pdo, $ruleId)') !== false && strpos($smartRuleDelete2d1, 'http_response_code(404)') !== false && strpos($smartRuleDelete2d1, 'beginTransaction()') !== false && strpos($smartRuleDelete2d1, 'http_response_code(404)') < strpos($smartRuleDelete2d1, 'beginTransaction()') && strpos($smartRuleDelete2d1, 'DELETE FROM message_rule_sent WHERE rule_id = :rule_id') !== false && strpos($smartRuleDelete2d1, 'DELETE FROM message_rules WHERE id = :rule_id') !== false && strpos($smartRuleDelete2d1, 'rowCount() < 1') !== false && strpos($smartRuleDelete2d1, "'already_deleted'") !== false && strpos($smartRuleDelete2d1, 'rollBack()') !== false);
check('2D1 smart rule delete: matching in-flight queue cleared, caches cleared, audit, {deleted:true}', $smartRuleDelete2d1 !== '' && strpos($smartRuleDelete2d1, "\$infoPath = __DIR__ . '/../cronbot/smart_info';") !== false && strpos($smartRuleDelete2d1, "\$infoNow['rule_id']") !== false && strpos($smartRuleDelete2d1, 'smart_queue.json') !== false && strpos($smartRuleDelete2d1, "@unlink(\$queuePath);") !== false && strpos($smartRuleDelete2d1, "@unlink(\$infoPath);") !== false && strpos($smartRuleDelete2d1, "clearSelectCache('message_rules')") !== false && strpos($smartRuleDelete2d1, "clearSelectCache('message_rule_sent')") !== false && strpos($smartRuleDelete2d1, "logApiRequest(\$headers, ['rule_id' => \$ruleId, 'actor_id' => \$actorId], 'admin_smart_rule_delete')") !== false && strpos($smartRuleDelete2d1, "'obj' => ['deleted' => true]") !== false && strpos($smartRuleDelete2d1, 'SELECT *') === false && strpos($smartRuleDelete2d1, "\$data['user_id']") === false);

// --- Phase 2D1 Task 5: support departments ---
$departmentDto2d1 = fnSlice($miniapp, 'mini_admin_department_dto');
$departmentsList2d1 = fnSlice($miniapp, 'mini_admin_departments_list');
$departmentCreate2d1 = fnSlice($miniapp, 'mini_admin_department_create');
$departmentDelete2d1 = fnSlice($miniapp, 'mini_admin_department_delete');
checkAdminGate($miniapp, 'mini_admin_departments_list', 'GET');
checkAdminGate($miniapp, 'mini_admin_department_create', 'POST');
checkAdminGate($miniapp, 'mini_admin_department_delete', 'POST');
check('2D1 department DTO: id/idsupport/name only from name_departman', $departmentDto2d1 !== '' && strpos($departmentDto2d1, "'id' => (int) (\$row['id'] ?? 0)") !== false && strpos($departmentDto2d1, "'idsupport' => (string) (\$row['idsupport'] ?? '')") !== false && strpos($departmentDto2d1, "'name' => (string) (\$row['name_departman'] ?? '')") !== false && strpos($departmentDto2d1, 'SELECT') === false);
check('2D1 departments list: explicit columns ordered, DTO map, items envelope', $departmentsList2d1 !== '' && strpos($departmentsList2d1, 'SELECT id, idsupport, name_departman FROM departman ORDER BY id ASC') !== false && strpos($departmentsList2d1, 'mini_admin_department_dto($row)') !== false && strpos($departmentsList2d1, "'items' => \$items") !== false && strpos($departmentsList2d1, 'SELECT *') === false);
check('2D1 department create: digits support id, bounded name, duplicate 409, prepared insert, cache clear', $departmentCreate2d1 !== '' && strpos($departmentCreate2d1, "preg_match('/^\\d{1,20}$/', \$idsupport) !== 1") !== false && strpos($departmentCreate2d1, "mb_strlen(\$name) > 600") !== false && strpos($departmentCreate2d1, 'SELECT id FROM departman WHERE name_departman = :name LIMIT 1') !== false && strpos($departmentCreate2d1, "'department_exists'") !== false && strpos($departmentCreate2d1, 'INSERT INTO departman (idsupport, name_departman) VALUES (:idsupport, :name)') !== false && strpos($departmentCreate2d1, "clearSelectCache('departman')") !== false && strpos($departmentCreate2d1, 'SELECT *') === false && strpos($departmentCreate2d1, "\$data['user_id']") === false);
check('2D1 department delete: keyed, PK pin, 404 then 409 lost race, store-before-echo', $departmentDelete2d1 !== '' && strpos($departmentDelete2d1, "mini_idempotency_claim(\$pdo, \$actorId, 'admin_department_delete', \$idemKey)") !== false && stores_before_echo($departmentDelete2d1) && strpos($departmentDelete2d1, 'SELECT id FROM departman WHERE id = :department_id LIMIT 1') !== false && strpos($departmentDelete2d1, 'DELETE FROM departman WHERE id = :department_id') !== false && strpos($departmentDelete2d1, 'SELECT id FROM departman WHERE id = :department_id LIMIT 1') < strpos($departmentDelete2d1, 'DELETE FROM departman WHERE id = :department_id') && strpos($departmentDelete2d1, 'rowCount() < 1') !== false && strpos($departmentDelete2d1, "'already_deleted'") !== false && strpos($departmentDelete2d1, "clearSelectCache('departman')") !== false && strpos($departmentDelete2d1, "'obj' => ['deleted' => true]") !== false && strpos($departmentDelete2d1, 'SELECT *') === false);

// --- Phase 2D1 Task 6: frontend types + read hooks ---
$types2d1 = src($root . '/app-src/src/lib/types.ts');
$queries2d1 = src($root . '/app-src/src/lib/queries.ts');
check('2D1 types: smart rule summary/detail and department DTOs', strpos($types2d1, 'export interface AdminSmartRuleSummary {') !== false && strpos($types2d1, 'export interface AdminSmartRuleDetail extends AdminSmartRuleSummary {') !== false && strpos($types2d1, 'export interface AdminSmartRulesData { items: AdminSmartRuleSummary[] }') !== false && strpos($types2d1, 'export interface AdminDepartment {') !== false && strpos($types2d1, 'export interface AdminDepartmentsData { items: AdminDepartment[] }') !== false && strpos($types2d1, 'export interface AdminSmartRuleRunResult { queued: number }') !== false);
check('2D1 queries: keys and hooks for the three reads', strpos($queries2d1, "adminSmartRules: () => ['admin', 'smart-rules'] as const") !== false && strpos($queries2d1, 'adminSmartRuleDetail: (ruleId: number) =>') !== false && strpos($queries2d1, "adminDepartments: () => ['admin', 'departments'] as const") !== false && strpos($queries2d1, 'export function useAdminSmartRules(') !== false && strpos($queries2d1, 'export function useAdminSmartRuleDetail(') !== false && strpos($queries2d1, 'export function useAdminDepartments(') !== false);
check('2D1 queries: GET methods, empty list payloads, rule id payload, enabled gating', substr_count($queries2d1, "'admin_smart_rules_list'") === 1 && substr_count($queries2d1, "'admin_smart_rule_detail'") === 1 && substr_count($queries2d1, "'admin_departments_list'") === 1 && strpos($queries2d1, "enabled: enabled && ruleId > 0") !== false && strpos($queries2d1, "{ rule_id: ruleId }") !== false);

// --- Phase 2D1 Task 7: frontend mutations ---
$actions2d1 = src($root . '/app-src/src/lib/admin-actions.ts');
foreach (['adminSmartRuleCreate', 'adminSmartRuleToggle', 'adminSmartRuleRun', 'adminSmartRuleDelete', 'adminDepartmentCreate', 'adminDepartmentDelete'] as $mutation2d1) {
    check("2D1 admin-actions: {$mutation2d1} exported once", substr_count($actions2d1, "export async function {$mutation2d1}(") === 1);
}
check('2D1 admin-actions: smart allow-lists and guards, no raw uuid', $actions2d1 !== '' && strpos($actions2d1, 'SMART_SEGMENTS') !== false && strpos($actions2d1, 'SMART_BUTTONS') !== false && strpos($actions2d1, 'SMART_FREQUENCIES') !== false && strpos($actions2d1, 'crypto.randomUUID') === false);
check('2D1 admin-actions: three new keyed mutations resolve stored keys', substr_count($actions2d1, 'idempotency_key: resolveIdempotencyKey(idempotencyKey)') === 58 && substr_count($actions2d1, 'return response.obj') === 103);

// --- Phase 2D1 Task 8: smart messaging settings UI ---
$smartUi2d1 = src($root . '/app-src/src/components/admin/admin-smart-messaging.tsx');
$adminScreen2d1 = src($root . '/app-src/src/screens/admin.tsx');
$i18n2d1 = src($root . '/app-src/src/lib/i18n.tsx');
check('2D1 smart messaging UI: list/detail/create/toggle/run/delete controls', $smartUi2d1 !== '' && strpos($smartUi2d1, 'data-testid="admin-smart-messaging"') !== false && strpos($smartUi2d1, 'data-testid="admin-smart-create"') !== false && strpos($smartUi2d1, 'id="admin-smart-segment"') !== false && strpos($smartUi2d1, 'id="admin-smart-param"') !== false && strpos($smartUi2d1, 'id="admin-smart-message"') !== false && strpos($smartUi2d1, 'id="admin-smart-button"') !== false && strpos($smartUi2d1, 'id="admin-smart-frequency"') !== false && strpos($smartUi2d1, 'admin-smart-toggle-') !== false && strpos($smartUi2d1, 'admin-smart-run-') !== false && strpos($smartUi2d1, 'admin-smart-delete-') !== false && strpos($smartUi2d1, 'ConfirmSheet') !== false);
check('2D1 smart messaging UI: persistent keyed attempts, no raw uuid/key minting', $smartUi2d1 !== '' && strpos($smartUi2d1, 'persistentIdempotencyKey(') !== false && strpos($smartUi2d1, 'clearIdempotencyKey(') !== false && strpos($smartUi2d1, 'crypto.randomUUID') === false && strpos($smartUi2d1, 'newIdempotencyKey(') === false);
check('2D1 smart messaging UI: server allow-lists mirrored in selects', $smartUi2d1 !== '' && strpos($smartUi2d1, 'newuser') !== false && strpos($smartUi2d1, 'nonecustomer') !== false && strpos($smartUi2d1, 'usertestbtn') !== false && strpos($smartUi2d1, 'monthly') !== false);
check('2D1 smart messaging mounted under Settings', strpos($adminScreen2d1, "import { AdminSmartMessaging } from '../components/admin/admin-smart-messaging'") !== false && strpos($adminScreen2d1, '<AdminSmartMessaging />') !== false);
$usedKeys2d1 = [];
if (preg_match_all("/'(admin\\.[A-Za-z0-9._]+)'/", $smartUi2d1, $used2d1)) { $usedKeys2d1 = array_values(array_unique($used2d1[1])); }
$missingKeys2d1 = [];
foreach ($usedKeys2d1 as $usedKey2d1) { if (substr_count($i18n2d1, "'{$usedKey2d1}'") !== 2) { $missingKeys2d1[] = $usedKey2d1; } }
check('2D1 smart messaging i18n: every admin.* key exists in fa and en', $usedKeys2d1 !== [] && $missingKeys2d1 === []);
$smartRemove2d1 = between($smartUi2d1, 'const remove = useMutation', 'const openCreate');
check('2D1 smart messaging UI: delete success closes detail, detail error hides footer', $smartRemove2d1 !== '' && strpos($smartRemove2d1, 'closeDetail()') !== false && strpos($smartUi2d1, 'selectedRule && !detail.isError') !== false);

// --- Phase 2D1 Task 9: departments UI ---
$departmentsUi2d1 = src($root . '/app-src/src/components/admin/admin-departments.tsx');
check('2D1 departments UI: list/create/delete controls and confirm', $departmentsUi2d1 !== '' && strpos($departmentsUi2d1, 'data-testid="admin-departments"') !== false && strpos($departmentsUi2d1, 'id="admin-department-support"') !== false && strpos($departmentsUi2d1, 'id="admin-department-name"') !== false && strpos($departmentsUi2d1, 'data-testid="admin-department-create"') !== false && strpos($departmentsUi2d1, 'admin-department-delete-') !== false && strpos($departmentsUi2d1, 'ConfirmSheet') !== false && strpos($departmentsUi2d1, 'adminDepartmentCreate') !== false && strpos($departmentsUi2d1, 'adminDepartmentDelete') !== false);
check('2D1 departments UI: persistent keyed delete, no raw uuid', $departmentsUi2d1 !== '' && strpos($departmentsUi2d1, 'persistentIdempotencyKey(') !== false && strpos($departmentsUi2d1, 'clearIdempotencyKey(') !== false && strpos($departmentsUi2d1, 'crypto.randomUUID') === false && strpos($departmentsUi2d1, 'newIdempotencyKey(') === false);
check('2D1 departments mounted under Support', strpos($adminScreen2d1, "import { AdminDepartments } from '../components/admin/admin-departments'") !== false && strpos($adminScreen2d1, '<AdminDepartments />') !== false);
$usedDeptKeys2d1 = [];
if (preg_match_all("/'(admin\\.[A-Za-z0-9._]+)'/", $departmentsUi2d1, $usedDept2d1)) { $usedDeptKeys2d1 = array_values(array_unique($usedDept2d1[1])); }
$missingDeptKeys2d1 = [];
foreach ($usedDeptKeys2d1 as $usedDeptKey2d1) { if (substr_count($i18n2d1, "'{$usedDeptKey2d1}'") !== 2) { $missingDeptKeys2d1[] = $usedDeptKey2d1; } }
check('2D1 departments i18n: every admin.* key exists in fa and en', $usedDeptKeys2d1 !== [] && $missingDeptKeys2d1 === []);

// --- Phase 2D1 Task 11: cross-cutting regression sweep ---
$phase2d1Handlers = [
    'admin_smart_rules_list' => ['mini_admin_smart_rules_list', 'GET'],
    'admin_smart_rule_detail' => ['mini_admin_smart_rule_detail', 'GET'],
    'admin_smart_rule_create' => ['mini_admin_smart_rule_create', 'POST'],
    'admin_smart_rule_toggle' => ['mini_admin_smart_rule_toggle', 'POST'],
    'admin_smart_rule_run' => ['mini_admin_smart_rule_run', 'POST'],
    'admin_smart_rule_delete' => ['mini_admin_smart_rule_delete', 'POST'],
    'admin_departments_list' => ['mini_admin_departments_list', 'GET'],
    'admin_department_create' => ['mini_admin_department_create', 'POST'],
    'admin_department_delete' => ['mini_admin_department_delete', 'POST'],
];
$phase2d1Public = between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];');
$phase2d1Dispatch = between($miniapp, 'match ($action) {', '};');
foreach ($phase2d1Handlers as $phase2d1Action => [$phase2d1Fn, $phase2d1Method]) {
    $phase2d1Slice = fnSlice($miniapp, $phase2d1Fn);
    check("2D1 sweep: {$phase2d1Action} dispatched once", substr_count($phase2d1Dispatch, "'{$phase2d1Action}' =>") === 1);
    check("2D1 sweep: {$phase2d1Action} not public", strpos($phase2d1Public, $phase2d1Action) === false);
    check("2D1 sweep: {$phase2d1Action} method-first {$phase2d1Method}", $phase2d1Slice !== '' && strpos($phase2d1Slice, "if (\$method !== '{$phase2d1Method}')") !== false && strpos($phase2d1Slice, "if (\$method !== '{$phase2d1Method}')") < strpos($phase2d1Slice, 'mini_admin_context()'));
    check("2D1 sweep: {$phase2d1Action} 403 not_admin then 402 fresh blocked", $phase2d1Slice !== '' && strpos($phase2d1Slice, "'msg' => 'not_admin'") !== false && strpos($phase2d1Slice, "\$ctx['user']['User_Status']") !== false && strpos($phase2d1Slice, 'http_response_code(402)') !== false);
    check("2D1 sweep: {$phase2d1Action} never reads client-supplied user_id", $phase2d1Slice !== '' && strpos($phase2d1Slice, "\$data['user_id']") === false);
}
foreach (['admin_smart_rule_run', 'admin_smart_rule_delete', 'admin_department_delete'] as $phase2d1KeyedAction) {
    $phase2d1KeyedSlice = fnSlice($miniapp, $phase2d1Handlers[$phase2d1KeyedAction][0]);
    $phase2d1KeyPos = strpos($phase2d1KeyedSlice, 'idempotency_key_required');
    $phase2d1ClaimPos = strpos($phase2d1KeyedSlice, 'mini_idempotency_claim');
    check("2D1 sweep: {$phase2d1KeyedAction} keyed 422-before-claim, single store, store-before-echo", $phase2d1KeyedSlice !== '' && strpos($phase2d1KeyedSlice, 'mini_idempotency_key($data)') !== false && $phase2d1KeyPos !== false && $phase2d1ClaimPos !== false && $phase2d1KeyPos < $phase2d1ClaimPos && substr_count($phase2d1KeyedSlice, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($phase2d1KeyedSlice) && strpos($phase2d1KeyedSlice, "mini_idempotency_claim(\$pdo, \$actorId, '{$phase2d1KeyedAction}', \$idemKey)") !== false);
}
foreach (['admin_smart_rule_create', 'admin_smart_rule_toggle', 'admin_smart_rule_run', 'admin_smart_rule_delete', 'admin_department_create', 'admin_department_delete'] as $phase2d1ActorAction) {
    $phase2d1ActorSlice = fnSlice($miniapp, $phase2d1Handlers[$phase2d1ActorAction][0]);
    check("2D1 sweep: {$phase2d1ActorAction} actor id from fresh context only", $phase2d1ActorSlice !== '' && strpos($phase2d1ActorSlice, "\$actorId = (string) (\$ctx['user']['id'] ?? '')") !== false);
}
$phase2d1Region = between($miniapp, 'function mini_admin_smart_rule_summary', 'function mini_admin_panel_credential_fields');
$phase2d1Region = str_replace($p3aRegion, '', $phase2d1Region);
check('2D1 sweep: no legacy update() writer in Phase 2D1 handlers', $phase2d1Region !== '' && strpos($phase2d1Region, 'update("') === false && strpos($phase2d1Region, "update('") === false);
check('2D1 sweep: no SELECT * in Phase 2D1 handlers', $phase2d1Region !== '' && strpos($phase2d1Region, 'SELECT *') === false);
check('2D1 sweep: no generic settings/deposit writers or column discovery', $phase2d1Region !== '' && strpos($phase2d1Region, 'information_schema') === false && strpos($phase2d1Region, 'setShopSettingValue(') === false && strpos($phase2d1Region, 'admin_deposit_group_save(') === false);
check('2D1 sweep: no credential columns referenced in Phase 2D1 handlers', $phase2d1Region !== '' && strpos($phase2d1Region, 'webhook_secret') === false && strpos($phase2d1Region, 'oidc_client_secret') === false && strpos($phase2d1Region, 'oidc_client_id') === false && strpos($phase2d1Region, 'password_panel') === false && strpos($phase2d1Region, 'url_panel') === false && strpos($phase2d1Region, 'bot_token') === false && strpos($phase2d1Region, 'walletaddress') === false);
foreach (['mini_admin_smart_rule_summary', 'mini_admin_smart_rule_dto', 'mini_admin_department_dto'] as $phase2d1DtoFn) {
    $phase2d1Dto = fnSlice($miniapp, $phase2d1DtoFn);
    check("2D1 sweep: {$phase2d1DtoFn} hides secrets", $phase2d1Dto !== '' && strpos($phase2d1Dto, 'password') === false && strpos($phase2d1Dto, 'secret') === false && strpos($phase2d1Dto, 'token') === false && strpos($phase2d1Dto, 'url_panel') === false && strpos($phase2d1Dto, 'SELECT *') === false);
}
$phase2d1RulesSchema = src($root . '/db/tables/message_rules.php');
$phase2d1SentSchema = src($root . '/db/tables/message_rule_sent.php');
$phase2d1DeptSchema = src($root . '/db/tables/departman.php');
foreach (['title', 'segment', 'segment_param', 'message', 'button', 'frequency', 'active', 'last_run', 'last_count', 'created_at', 'updated_at'] as $phase2d1RuleColumn) {
    check("2D1 sweep: message_rules schema contains {$phase2d1RuleColumn}", strpos($phase2d1RulesSchema, $phase2d1RuleColumn) !== false);
}
check('2D1 sweep: message_rule_sent schema contains rule_id/id_user/sent_at', strpos($phase2d1SentSchema, 'rule_id') !== false && strpos($phase2d1SentSchema, 'id_user') !== false && strpos($phase2d1SentSchema, 'sent_at') !== false);
check('2D1 sweep: departman schema contains id/idsupport/name_departman', strpos($phase2d1DeptSchema, 'id INT') !== false && strpos($phase2d1DeptSchema, 'idsupport') !== false && strpos($phase2d1DeptSchema, 'name_departman') !== false);
$browserSrc2d1 = src($root . '/tests/browser_mode_regression.php');
$authedLine2d1 = between($browserSrc2d1, '$authedActions = [', '];');
foreach (['admin_smart_rules_list', 'admin_smart_rule_detail', 'admin_departments_list'] as $phase2d1BrowserGet) {
    check("2D1 browser authed: {$phase2d1BrowserGet}", strpos($authedLine2d1, "'{$phase2d1BrowserGet}'") !== false);
}
check('2D1 browser count labels refreshed to 103 authed / 110 token-less', strpos($browserSrc2d1, 'all 145 authed actions') !== false && strpos($browserSrc2d1, 'all 152 actions') !== false);

// --- Phase 2D2 Task 1: broadcast meta + status ---
$broadcastPaths2d2 = fnSlice($miniapp, 'mini_admin_broadcast_paths');
$broadcastMeta2d2 = fnSlice($miniapp, 'mini_admin_broadcast_meta');
$broadcastStatus2d2 = fnSlice($miniapp, 'mini_admin_broadcast_status');
checkAdminGate($miniapp, 'mini_admin_broadcast_meta', 'GET');
checkAdminGate($miniapp, 'mini_admin_broadcast_status', 'GET');
check('2D2 broadcast paths: four queue files resolved from __DIR__', $broadcastPaths2d2 !== '' && strpos($broadcastPaths2d2, "'manual_queue' => __DIR__ . '/../cronbot/users.json'") !== false && strpos($broadcastPaths2d2, "'manual_info' => __DIR__ . '/../cronbot/info'") !== false && strpos($broadcastPaths2d2, "'smart_queue' => __DIR__ . '/../cronbot/smart_queue.json'") !== false && strpos($broadcastPaths2d2, "'smart_info' => __DIR__ . '/../cronbot/smart_info'") !== false);
check('2D2 broadcast meta: code allow-lists and explicit panel columns', $broadcastMeta2d2 !== '' && strpos($broadcastMeta2d2, "'types' => ['sendmessage', 'xdaynotmessage', 'unpinmessage']") !== false && strpos($broadcastMeta2d2, "'audiences' => ['all', 'customer', 'nonecustomer']") !== false && strpos($broadcastMeta2d2, "'agents' => ['all', 'f', 'n', 'n2']") !== false && strpos($broadcastMeta2d2, "'max_message_length' => 4096") !== false && strpos($broadcastMeta2d2, "'max_days' => 3650") !== false && strpos($broadcastMeta2d2, 'SELECT code_panel, name_panel FROM marzban_panel ORDER BY display_order, id') !== false && strpos($broadcastMeta2d2, 'SELECT *') === false && strpos($broadcastMeta2d2, 'password') === false && strpos($broadcastMeta2d2, 'secret') === false);
check('2D2 broadcast status: queue DTO allow-list, no message body or admin ids', $broadcastStatus2d2 !== '' && strpos($broadcastStatus2d2, "'manual_active' => \$manualCount > 0") !== false && strpos($broadcastStatus2d2, "'manual_type' => \$manualType") !== false && strpos($broadcastStatus2d2, "'manual_remaining' => \$manualCount") !== false && strpos($broadcastStatus2d2, "'smart_active' => \$smartCount > 0") !== false && strpos($broadcastStatus2d2, "'smart_rule_id' => \$smartRuleId") !== false && strpos($broadcastStatus2d2, "'smart_remaining' => \$smartCount") !== false && strpos($broadcastStatus2d2, "'message' =>") === false && strpos($broadcastStatus2d2, "'id_admin' =>") === false && strpos($broadcastStatus2d2, "'id_message' =>") === false && strpos($broadcastStatus2d2, 'SELECT') === false);

// --- Phase 2D2 Task 2: targeting and preview ---
$broadcastNormalize2d2 = fnSlice($miniapp, 'mini_admin_broadcast_normalize');
$broadcastRecipients2d2 = fnSlice($miniapp, 'mini_admin_broadcast_recipients');
$broadcastPreview2d2 = fnSlice($miniapp, 'mini_admin_broadcast_preview');
checkAdminGate($miniapp, 'mini_admin_broadcast_preview', 'POST');
check('2D2 broadcast normalize: code allow-lists, unpin defaults, days bounded', $broadcastNormalize2d2 !== '' && strpos($broadcastNormalize2d2, "['sendmessage', 'xdaynotmessage', 'unpinmessage']") !== false && strpos($broadcastNormalize2d2, "['all', 'customer', 'nonecustomer']") !== false && strpos($broadcastNormalize2d2, "['all', 'f', 'n', 'n2']") !== false && strpos($broadcastNormalize2d2, "if (\$type === 'unpinmessage')") !== false && strpos($broadcastNormalize2d2, '$days < 1 || $days > 3650') !== false && strpos($broadcastNormalize2d2, "array_key_exists(\$targetKey, \$data) && !is_scalar(\$data[\$targetKey])") !== false);
check('2D2 broadcast recipients: active-only base, panel by code, parameterized filters', $broadcastRecipients2d2 !== '' && strpos($broadcastRecipients2d2, "\$conditions = [\"u.User_Status = 'Active'\"];") !== false && strpos($broadcastRecipients2d2, 'SELECT name_panel FROM marzban_panel WHERE code_panel = :code LIMIT 1') !== false && strpos($broadcastRecipients2d2, "\$conditions[] = 'u.agent = :agent';") !== false && strpos($broadcastRecipients2d2, "\$conditions[] = 'EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = u.id)';") !== false && strpos($broadcastRecipients2d2, "\$conditions[] = 'NOT EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = u.id)';") !== false && strpos($broadcastRecipients2d2, "\$conditions[] = 'u.last_message_time < :time';") !== false && strpos($broadcastRecipients2d2, "'SELECT u.id FROM user u WHERE ' . implode(' AND ', \$conditions) . ' ORDER BY u.id ASC'") !== false && strpos($broadcastRecipients2d2, "trim((string) \$panelNameValue) === ''") !== false && strpos($broadcastRecipients2d2, 'SELECT *') === false);
check('2D2 broadcast preview: POST dry-run, shared helpers, no idempotency or writes', $broadcastPreview2d2 !== '' && strpos($broadcastPreview2d2, 'mini_admin_broadcast_normalize($data)') !== false && strpos($broadcastPreview2d2, 'mini_admin_broadcast_recipients($pdo, $filters)') !== false && strpos($broadcastPreview2d2, "'count' => count(\$rows)") !== false && strpos($broadcastPreview2d2, 'mini_idempotency') === false && strpos($broadcastPreview2d2, 'file_put_contents') === false && strpos($broadcastPreview2d2, 'INSERT') === false && strpos($broadcastPreview2d2, "\$data['user_id']") === false);

// --- Phase 2D2 Task 3: keyed broadcast send + consumer guard ---
$broadcastSend2d2 = fnSlice($miniapp, 'mini_admin_broadcast_send');
$sendmessageCron2d2 = src($root . '/cronbot/sendmessage.php');
checkAdminGate($miniapp, 'mini_admin_broadcast_send', 'POST');
check('2D2 broadcast send: keyed 422-before-claim, single store, store-before-echo, actor from context', $broadcastSend2d2 !== '' && strpos($broadcastSend2d2, 'mini_idempotency_key($data)') !== false && strpos($broadcastSend2d2, 'idempotency_key_required') !== false && strpos($broadcastSend2d2, 'idempotency_key_required') < strpos($broadcastSend2d2, 'mini_idempotency_claim($pdo,') && strpos($broadcastSend2d2, "mini_idempotency_claim(\$pdo, \$actorId, 'admin_broadcast_send', \$idemKey)") !== false && substr_count($broadcastSend2d2, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($broadcastSend2d2) && strpos($broadcastSend2d2, "\$actorId = (string) (\$ctx['user']['id'] ?? '')") !== false);
check('2D2 broadcast send: bounded message, button allow-list, explicit pin parse', $broadcastSend2d2 !== '' && strpos($broadcastSend2d2, 'mb_strlen($message)') !== false && strpos($broadcastSend2d2, '> 4096') !== false && strpos($broadcastSend2d2, "preg_match('//u', \$message) !== 1") !== false && strpos($broadcastSend2d2, "['none', 'buy', 'start', 'usertestbtn', 'helpbtn', 'affiliatesbtn', 'addbalance']") !== false && strpos($broadcastSend2d2, 'FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE') !== false);
check('2D2 broadcast send: busy guard both queues, no recipients 422, queue + info written', $broadcastSend2d2 !== '' && substr_count($broadcastSend2d2, "'queue_busy'") === 2 && strpos($broadcastSend2d2, "'no_recipients'") !== false && strpos($broadcastSend2d2, "\$info['pingmessage'] = \$pin ? 'yes' : 'no';") !== false && strpos($broadcastSend2d2, "\$info['btnmessage'] = \$button;") !== false && strpos($broadcastSend2d2, "@file_put_contents(\$queueTmp, \$queuePayload)") !== false && strpos($broadcastSend2d2, "@file_put_contents(\$infoTmp, \$infoJson)") !== false && strpos($broadcastSend2d2, "\$queueWritten !== strlen(\$queuePayload)") !== false && strpos($broadcastSend2d2, "\$infoWritten !== strlen(\$infoJson)") !== false && strpos($broadcastSend2d2, "!is_string(\$queuePayload) || \$queuePayload === ''") !== false && strpos($broadcastSend2d2, "!is_string(\$infoJson) || \$infoJson === ''") !== false && strpos($broadcastSend2d2, "'queue_failed'") !== false);
check('2D2 broadcast send: locked handoff, fail-closed busy, info-aware, queue committed first', $broadcastSend2d2 !== '' && strpos($broadcastSend2d2, 'flock($lockHandle, LOCK_EX)') !== false && strpos($broadcastSend2d2, 'flock($lockHandle, LOCK_UN)') !== false && strpos($broadcastSend2d2, "if (is_file(\$paths['manual_info']) || !is_array(\$manualQueue) || count(\$manualQueue) > 0)") !== false && strpos($broadcastSend2d2, "if (is_file(\$paths['smart_info']) || !is_array(\$smartQueue) || count(\$smartQueue) > 0)") !== false && strpos($broadcastSend2d2, '!is_array($manualQueue)') !== false && strpos($broadcastSend2d2, '!is_array($smartQueue)') !== false && ($qRename2d2 = strpos($broadcastSend2d2, "@rename(\$queueTmp, \$paths['manual_queue'])")) !== false && ($iRename2d2 = strpos($broadcastSend2d2, "@rename(\$infoTmp, \$paths['manual_info'])")) !== false && $qRename2d2 < $iRename2d2);
check('2D2 broadcast send: personalization reuses smart_render_messages_for', $broadcastSend2d2 !== '' && strpos($broadcastSend2d2, "strpos(\$message, '{') !== false") !== false && strpos($broadcastSend2d2, 'smart_render_messages_for($ids, $message)') !== false);
$broadcastSendAudit2d2 = between($broadcastSend2d2, 'logApiRequest(', 'admin_broadcast_send');
check('2D2 broadcast send: audit carries no message body or user ids', $broadcastSendAudit2d2 !== '' && strpos($broadcastSendAudit2d2, 'message') === false && strpos($broadcastSendAudit2d2, 'id_user') === false && strpos($broadcastSendAudit2d2, 'actor_id') !== false);
check('2D2 broadcast consumer: progress edit/delete guarded without a Telegram message id', substr_count($sendmessageCron2d2, "if (!empty(\$info['id_message'])) {") === 2 && strpos($sendmessageCron2d2, "(\$info['message'] ?? '')") !== false);
check('2D2 broadcast consumer: aborts on unknown type and reads info through guarded locals', substr_count($sendmessageCron2d2, "\$info['type']") === 1 && substr_count($sendmessageCron2d2, "\$info['btnmessage']") === 1 && substr_count($sendmessageCron2d2, "\$info['pingmessage']") === 1 && strpos($sendmessageCron2d2, "\$infoType = (string) (\$info['type'] ?? '');") !== false && strpos($sendmessageCron2d2, "in_array(\$infoType, ['sendmessage', 'xdaynotmessage', 'unpinmessage', 'forwardmessage'], true)") !== false && strpos($sendmessageCron2d2, "\$infoBtn = (string) (\$info['btnmessage'] ?? 'none');") !== false && strpos($sendmessageCron2d2, "\$infoPing = (string) (\$info['pingmessage'] ?? 'no');") !== false);

// --- Phase 2D2 Task 4: queue cancels ---
$broadcastCancel2d2 = fnSlice($miniapp, 'mini_admin_broadcast_cancel');
$smartCancel2d2 = fnSlice($miniapp, 'mini_admin_smart_cancel');
checkAdminGate($miniapp, 'mini_admin_broadcast_cancel', 'POST');
checkAdminGate($miniapp, 'mini_admin_smart_cancel', 'POST');
check('2D2 broadcast cancel: unlinks both manual queue files, reports bool, audited', $broadcastCancel2d2 !== '' && strpos($broadcastCancel2d2, "\$paths['manual_queue']") !== false && strpos($broadcastCancel2d2, "\$paths['manual_info']") !== false && substr_count($broadcastCancel2d2, '@unlink(') === 2 && strpos($broadcastCancel2d2, "'cancelled' => \$cancelled") !== false && strpos($broadcastCancel2d2, 'admin_broadcast_cancel') !== false && strpos($broadcastCancel2d2, 'mini_idempotency') === false && strpos($broadcastCancel2d2, "\$data['user_id']") === false);
check('2D2 smart cancel: unlinks both smart queue files, reports bool, audited', $smartCancel2d2 !== '' && strpos($smartCancel2d2, "\$paths['smart_queue']") !== false && strpos($smartCancel2d2, "\$paths['smart_info']") !== false && substr_count($smartCancel2d2, '@unlink(') === 2 && strpos($smartCancel2d2, "'cancelled' => \$cancelled") !== false && strpos($smartCancel2d2, 'admin_smart_cancel') !== false && strpos($smartCancel2d2, 'mini_idempotency') === false);

// --- Phase 2D2 Task 5: frontend types + read hooks ---
$types2d2 = src($root . '/app-src/src/lib/types.ts');
$queries2d2 = src($root . '/app-src/src/lib/queries.ts');
check('2D2 types: broadcast meta/status/preview/send/cancel DTOs', strpos($types2d2, 'export interface AdminBroadcastPanel { code: string; name: string }') !== false && strpos($types2d2, 'export interface AdminBroadcastMeta {') !== false && strpos($types2d2, 'export interface AdminBroadcastStatus {') !== false && strpos($types2d2, 'export interface AdminBroadcastPreview { count: number }') !== false && strpos($types2d2, 'export interface AdminBroadcastSendResult { queued: number }') !== false && strpos($types2d2, 'export interface AdminBroadcastCancelResult { cancelled: boolean }') !== false && strpos($types2d2, 'export interface AdminSmartCancelResult { cancelled: boolean }') !== false);
check('2D2 queries: meta/status keys and hooks, status polls', strpos($queries2d2, "adminBroadcastMeta: () => ['admin', 'broadcast-meta'] as const") !== false && strpos($queries2d2, "adminBroadcastStatus: () => ['admin', 'broadcast-status'] as const") !== false && strpos($queries2d2, 'export function useAdminBroadcastMeta(') !== false && strpos($queries2d2, 'export function useAdminBroadcastStatus(') !== false && strpos($queries2d2, "action<AdminBroadcastMeta>('admin_broadcast_meta'") !== false && strpos($queries2d2, "action<AdminBroadcastStatus>('admin_broadcast_status'") !== false && strpos($queries2d2, 'refetchInterval: 15_000') !== false);

// --- Phase 2D2 Task 6: frontend mutations ---
$actions2d2 = src($root . '/app-src/src/lib/admin-actions.ts');
foreach (['adminBroadcastPreview', 'adminBroadcastSend', 'adminBroadcastCancel', 'adminSmartCancel'] as $mutation2d2) {
    check("2D2 admin-actions: {$mutation2d2} exported once", substr_count($actions2d2, "export async function {$mutation2d2}(") === 1);
}
check('2D2 admin-actions: broadcast allow-lists reuse smart guards, no raw uuid', $actions2d2 !== '' && strpos($actions2d2, 'BROADCAST_TYPES') !== false && strpos($actions2d2, 'BROADCAST_AUDIENCES') !== false && strpos($actions2d2, 'BROADCAST_AGENTS') !== false && strpos($actions2d2, 'requireSmartButton(') !== false && strpos($actions2d2, 'crypto.randomUUID') === false);
check('2D2 admin-actions: one new keyed mutation resolves stored keys', substr_count($actions2d2, 'idempotency_key: resolveIdempotencyKey(idempotencyKey)') === 58 && substr_count($actions2d2, 'return response.obj') === 103);

// --- Phase 2D2 Task 7: broadcast composer UI ---
$broadcastUi2d2 = src($root . '/app-src/src/components/admin/admin-broadcast.tsx');
$adminScreen2d2 = src($root . '/app-src/src/screens/admin.tsx');
$i18n2d2 = src($root . '/app-src/src/lib/i18n.tsx');
check('2D2 broadcast UI: form controls, preview, queue card and cancels', $broadcastUi2d2 !== '' && strpos($broadcastUi2d2, 'data-testid="admin-broadcast"') !== false && strpos($broadcastUi2d2, 'id="admin-broadcast-type"') !== false && strpos($broadcastUi2d2, 'id="admin-broadcast-audience"') !== false && strpos($broadcastUi2d2, 'id="admin-broadcast-agent"') !== false && strpos($broadcastUi2d2, 'id="admin-broadcast-panel"') !== false && strpos($broadcastUi2d2, 'id="admin-broadcast-days"') !== false && strpos($broadcastUi2d2, 'id="admin-broadcast-message"') !== false && strpos($broadcastUi2d2, 'id="admin-broadcast-button"') !== false && strpos($broadcastUi2d2, 'id="admin-broadcast-pin"') !== false && strpos($broadcastUi2d2, 'data-testid="admin-broadcast-preview"') !== false && strpos($broadcastUi2d2, 'data-testid="admin-broadcast-status"') !== false && strpos($broadcastUi2d2, 'data-testid="admin-broadcast-cancel"') !== false && strpos($broadcastUi2d2, 'data-testid="admin-broadcast-smart-cancel"') !== false && strpos($broadcastUi2d2, 'ConfirmSheet') !== false);
check('2D2 broadcast UI: persistent keyed send attempts, no raw uuid/key minting', $broadcastUi2d2 !== '' && strpos($broadcastUi2d2, 'persistentIdempotencyKey(') !== false && strpos($broadcastUi2d2, 'clearIdempotencyKey(') !== false && strpos($broadcastUi2d2, 'crypto.randomUUID') === false && strpos($broadcastUi2d2, 'newIdempotencyKey(') === false);
check('2D2 broadcast UI: queue card renders only status counts, not admin ids', $broadcastUi2d2 !== '' && strpos($broadcastUi2d2, 'manual_type') !== false && strpos($broadcastUi2d2, 'manual_remaining') !== false && strpos($broadcastUi2d2, 'id_admin') === false);
check('2D2 broadcast mounted under Settings', strpos($adminScreen2d2, "import { AdminBroadcast } from '../components/admin/admin-broadcast'") !== false && strpos($adminScreen2d2, '<AdminBroadcast />') !== false);
$usedKeys2d2 = [];
if (preg_match_all("/'(admin\\.[A-Za-z0-9._]+)'/", $broadcastUi2d2, $used2d2)) { $usedKeys2d2 = array_values(array_unique($used2d2[1])); }
$missingKeys2d2 = [];
foreach ($usedKeys2d2 as $usedKey2d2) { if (substr_count($i18n2d2, "'{$usedKey2d2}'") !== 2) { $missingKeys2d2[] = $usedKey2d2; } }
check('2D2 broadcast i18n: every admin.* key exists in fa and en', $usedKeys2d2 !== [] && $missingKeys2d2 === []);

// --- Phase 2D2 Task 9: cross-cutting regression sweep ---
$phase2d2Handlers = [
    'admin_broadcast_meta' => ['mini_admin_broadcast_meta', 'GET'],
    'admin_broadcast_status' => ['mini_admin_broadcast_status', 'GET'],
    'admin_broadcast_preview' => ['mini_admin_broadcast_preview', 'POST'],
    'admin_broadcast_send' => ['mini_admin_broadcast_send', 'POST'],
    'admin_broadcast_cancel' => ['mini_admin_broadcast_cancel', 'POST'],
    'admin_smart_cancel' => ['mini_admin_smart_cancel', 'POST'],
];
$phase2d2Public = between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];');
$phase2d2Dispatch = between($miniapp, 'match ($action) {', '};');
foreach ($phase2d2Handlers as $phase2d2Action => [$phase2d2Fn, $phase2d2Method]) {
    $phase2d2Slice = fnSlice($miniapp, $phase2d2Fn);
    check("2D2 sweep: {$phase2d2Action} dispatched once", substr_count($phase2d2Dispatch, "'{$phase2d2Action}' =>") === 1);
    check("2D2 sweep: {$phase2d2Action} not public", strpos($phase2d2Public, $phase2d2Action) === false);
    check("2D2 sweep: {$phase2d2Action} method-first {$phase2d2Method}", $phase2d2Slice !== '' && strpos($phase2d2Slice, "if (\$method !== '{$phase2d2Method}')") !== false && strpos($phase2d2Slice, "if (\$method !== '{$phase2d2Method}')") < strpos($phase2d2Slice, 'mini_admin_context()'));
    check("2D2 sweep: {$phase2d2Action} 403 not_admin then 402 fresh blocked", $phase2d2Slice !== '' && strpos($phase2d2Slice, "'msg' => 'not_admin'") !== false && strpos($phase2d2Slice, "\$ctx['user']['User_Status']") !== false && strpos($phase2d2Slice, 'http_response_code(402)') !== false);
    check("2D2 sweep: {$phase2d2Action} never reads client-supplied user_id", $phase2d2Slice !== '' && strpos($phase2d2Slice, "\$data['user_id']") === false);
}
foreach (['admin_broadcast_send'] as $phase2d2KeyedAction) {
    $phase2d2KeyedSlice = fnSlice($miniapp, $phase2d2Handlers[$phase2d2KeyedAction][0]);
    $phase2d2KeyPos = strpos($phase2d2KeyedSlice, 'idempotency_key_required');
    $phase2d2ClaimPos = strpos($phase2d2KeyedSlice, 'mini_idempotency_claim');
    check("2D2 sweep: {$phase2d2KeyedAction} keyed 422-before-claim, single store, store-before-echo", $phase2d2KeyedSlice !== '' && strpos($phase2d2KeyedSlice, 'mini_idempotency_key($data)') !== false && $phase2d2KeyPos !== false && $phase2d2ClaimPos !== false && $phase2d2KeyPos < $phase2d2ClaimPos && substr_count($phase2d2KeyedSlice, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($phase2d2KeyedSlice) && strpos($phase2d2KeyedSlice, "mini_idempotency_claim(\$pdo, \$actorId, '{$phase2d2KeyedAction}', \$idemKey)") !== false);
}
foreach (['admin_broadcast_preview', 'admin_broadcast_cancel', 'admin_smart_cancel'] as $phase2d2UnkeyedAction) {
    $phase2d2UnkeyedSlice = fnSlice($miniapp, $phase2d2Handlers[$phase2d2UnkeyedAction][0]);
    check("2D2 sweep: {$phase2d2UnkeyedAction} unkeyed (no idempotency claim/store)", $phase2d2UnkeyedSlice !== '' && strpos($phase2d2UnkeyedSlice, 'mini_idempotency') === false);
}
foreach (['admin_broadcast_send', 'admin_broadcast_cancel', 'admin_smart_cancel'] as $phase2d2ActorAction) {
    $phase2d2ActorSlice = fnSlice($miniapp, $phase2d2Handlers[$phase2d2ActorAction][0]);
    check("2D2 sweep: {$phase2d2ActorAction} actor id from fresh context only", $phase2d2ActorSlice !== '' && strpos($phase2d2ActorSlice, "\$actorId = (string) (\$ctx['user']['id'] ?? '')") !== false);
}
$phase2d2Region = between($miniapp, 'function mini_admin_broadcast_paths', 'function mini_admin_panel_credential_fields');
$phase2d2Region = str_replace($p3aRegion, '', $phase2d2Region);
check('2D2 sweep: no legacy update() writer in Phase 2D2 handlers', $phase2d2Region !== '' && strpos($phase2d2Region, 'update("') === false && strpos($phase2d2Region, "update('") === false);
check('2D2 sweep: no SELECT * in Phase 2D2 handlers', $phase2d2Region !== '' && strpos($phase2d2Region, 'SELECT *') === false);
check('2D2 sweep: no generic settings/deposit writers or column discovery', $phase2d2Region !== '' && strpos($phase2d2Region, 'information_schema') === false && strpos($phase2d2Region, 'setShopSettingValue(') === false && strpos($phase2d2Region, 'admin_deposit_group_save(') === false);
check('2D2 sweep: no credential columns referenced in Phase 2D2 handlers', $phase2d2Region !== '' && strpos($phase2d2Region, 'webhook_secret') === false && strpos($phase2d2Region, 'oidc_client_secret') === false && strpos($phase2d2Region, 'oidc_client_id') === false && strpos($phase2d2Region, 'password_panel') === false && strpos($phase2d2Region, 'url_panel') === false && strpos($phase2d2Region, 'bot_token') === false && strpos($phase2d2Region, 'walletaddress') === false);
check('2D2 sweep: API never sends Telegram messages itself', $phase2d2Region !== '' && strpos($phase2d2Region, 'sendmessage(') === false && strpos($phase2d2Region, 'telegram(') === false);
check('2D2 sweep: no raw $_GET in handlers', $phase2d2Region !== '' && strpos($phase2d2Region, '$_GET') === false);
$phase2d2StatusDto = fnSlice($miniapp, 'mini_admin_broadcast_status');
check('2D2 sweep: status DTO hides message body and admin/message ids', $phase2d2StatusDto !== '' && strpos($phase2d2StatusDto, "'message' =>") === false && strpos($phase2d2StatusDto, "'id_admin' =>") === false && strpos($phase2d2StatusDto, "'id_message' =>") === false && strpos($phase2d2StatusDto, 'password') === false && strpos($phase2d2StatusDto, 'secret') === false && strpos($phase2d2StatusDto, 'token') === false);
$phase2d2MetaDto = fnSlice($miniapp, 'mini_admin_broadcast_meta');
check('2D2 sweep: meta DTO reads only non-secret panel columns', $phase2d2MetaDto !== '' && strpos($phase2d2MetaDto, 'code_panel') !== false && strpos($phase2d2MetaDto, 'name_panel') !== false && strpos($phase2d2MetaDto, 'password') === false && strpos($phase2d2MetaDto, 'secret') === false && strpos($phase2d2MetaDto, 'url_panel') === false && strpos($phase2d2MetaDto, 'SELECT *') === false);
$phase2d2Cron = src($root . '/cronbot/sendmessage.php');
check('2D2 sweep: consumer drains 20 per tick unchanged', strpos($phase2d2Cron, 'for ($i = 0; $i < 20; $i++)') !== false);
$browserSrc2d2 = src($root . '/tests/browser_mode_regression.php');
$authedLine2d2 = between($browserSrc2d2, '$authedActions = [', '];');
foreach (['admin_broadcast_meta', 'admin_broadcast_status'] as $phase2d2BrowserGet) {
    check("2D2 browser authed: {$phase2d2BrowserGet}", strpos($authedLine2d2, "'{$phase2d2BrowserGet}'") !== false);
}
check('2D2 browser count labels refreshed to 103 authed / 110 token-less', strpos($browserSrc2d2, 'all 145 authed actions') !== false && strpos($browserSrc2d2, 'all 152 actions') !== false);

// --- Phase 2D3 Task 1: user channel exemption ---
$channelExempt2d3 = fnSlice($miniapp, 'mini_admin_user_channel_exempt');
checkAdminGate($miniapp, 'mini_admin_user_channel_exempt', 'POST');
check('2D3 channel exempt: keyed 422-before-claim, single store, store-before-echo', $channelExempt2d3 !== '' && strpos($channelExempt2d3, 'mini_idempotency_key($data)') !== false && strpos($channelExempt2d3, 'idempotency_key_required') !== false && strpos($channelExempt2d3, 'idempotency_key_required') < strpos($channelExempt2d3, 'mini_idempotency_claim($pdo,') && strpos($channelExempt2d3, "mini_idempotency_claim(\$pdo, \$actorId, 'admin_user_channel_exempt', \$idemKey)") !== false && substr_count($channelExempt2d3, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($channelExempt2d3) && strpos($channelExempt2d3, "\$actorId = (string) (\$ctx['user']['id'] ?? '')") !== false);
check('2D3 channel exempt: validated target, NULL-safe conditional active update, monotonic no-op', $channelExempt2d3 !== '' && strpos($channelExempt2d3, "mini_scalar_int(\$data, 'target_user_id', 0)") !== false && strpos($channelExempt2d3, "'SELECT id, joinchannel FROM user WHERE id = :target_user_id LIMIT 1'") !== false && strpos($channelExempt2d3, "UPDATE user SET joinchannel = 'active' WHERE id = :target_user_id AND (joinchannel IS NULL OR joinchannel <> 'active')") !== false && strpos($channelExempt2d3, "'changed' => \$changed") !== false && strpos($channelExempt2d3, "clearSelectCache('user')") !== false && strpos($channelExempt2d3, "'not_found'") !== false && strpos($channelExempt2d3, 'verify =') === false && strpos($channelExempt2d3, 'update("') === false);
check('2D3 channel exempt: supplemental audit carries target id and actor before store', $channelExempt2d3 !== '' && strpos($channelExempt2d3, "logApiRequest(\$headers, ['target_user_id' => \$targetId, 'actor_id' => \$actorId], 'admin_user_channel_exempt')") !== false && strpos($channelExempt2d3, 'logApiRequest(') < strpos($channelExempt2d3, 'mini_idempotency_store($pdo,'));
check('2D3 channel exempt: cache cleared only after a real write', $channelExempt2d3 !== '' && preg_match('/if \(\$changed\) \{\s*clearSelectCache\(\'user\'\);/', $channelExempt2d3) === 1);

// --- Phase 2D3 Task 2: mass balance read surface ---
$massBalanceMeta2d3 = fnSlice($miniapp, 'mini_admin_users_mass_balance_meta');
$massBalanceCounts2d3 = fnSlice($miniapp, 'mini_admin_mass_balance_counts');
checkAdminGate($miniapp, 'mini_admin_users_mass_balance_meta', 'GET');
check('2D3 mass balance meta: code allow-lists and counts helper', $massBalanceMeta2d3 !== '' && strpos($massBalanceMeta2d3, "'agents' => ['all', 'f', 'n', 'n2']") !== false && strpos($massBalanceMeta2d3, "'customer_types' => ['all', 'customer', 'notcustomer']") !== false && strpos($massBalanceMeta2d3, "'counts' => mini_admin_mass_balance_counts(\$pdo)") !== false && strpos($massBalanceMeta2d3, 'SELECT *') === false);
check('2D3 mass balance counts: active-only grouped query, explicit buckets', $massBalanceCounts2d3 !== '' && strpos($massBalanceCounts2d3, "FROM user u WHERE u.User_Status = 'Active'") !== false && strpos($massBalanceCounts2d3, 'EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = u.id)') !== false && strpos($massBalanceCounts2d3, 'GROUP BY t.agent, t.has_invoice') !== false && strpos($massBalanceCounts2d3, "foreach (['all', 'f', 'n', 'n2'] as \$agentKey)") !== false && strpos($massBalanceCounts2d3, "\$counts['all']['all'] += \$c;") !== false && strpos($massBalanceCounts2d3, 'SELECT *') === false);

// --- Phase 2D3 Task 3: mass balance apply ---
$massBalanceNormalize2d3 = fnSlice($miniapp, 'mini_admin_mass_balance_normalize');
$massBalanceConditions2d3 = fnSlice($miniapp, 'mini_admin_mass_balance_conditions');
$massBalanceQueue2d3 = fnSlice($miniapp, 'mini_admin_mass_balance_queue');
$massBalance2d3 = fnSlice($miniapp, 'mini_admin_users_mass_balance');
checkAdminGate($miniapp, 'mini_admin_users_mass_balance', 'POST');
check('2D3 mass balance normalize: required allow-lists, positive bounded amount, explicit bool parse', $massBalanceNormalize2d3 !== '' && strpos($massBalanceNormalize2d3, "['all', 'f', 'n', 'n2']") !== false && strpos($massBalanceNormalize2d3, "['all', 'customer', 'notcustomer']") !== false && strpos($massBalanceNormalize2d3, 'if ($amount <= 0 || $amount > 2147483647)') !== false && strpos($massBalanceNormalize2d3, 'FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE') !== false && strpos($massBalanceNormalize2d3, 'array_key_exists') !== false);
check('2D3 mass balance conditions: one active-only target builder shared by count/select/update', $massBalanceConditions2d3 !== '' && strpos($massBalanceConditions2d3, "\$conditions = [\"u.User_Status = 'Active'\"];") !== false && strpos($massBalanceConditions2d3, "\$conditions[] = 'u.agent = :agent';") !== false && strpos($massBalanceConditions2d3, "\$conditions[] = 'EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = u.id)';") !== false && strpos($massBalanceConditions2d3, "\$conditions[] = 'NOT EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = u.id)';") !== false && strpos($massBalanceConditions2d3, "return ['sql' => implode(' AND ', \$conditions), 'params' => \$params];") !== false);
check('2D3 mass balance apply: keyed 422-before-claim, single store, store-before-echo, actor from context', $massBalance2d3 !== '' && strpos($massBalance2d3, 'mini_idempotency_key($data)') !== false && strpos($massBalance2d3, 'idempotency_key_required') !== false && strpos($massBalance2d3, 'idempotency_key_required') < strpos($massBalance2d3, 'mini_idempotency_claim($pdo,') && strpos($massBalance2d3, "mini_idempotency_claim(\$pdo, \$actorId, 'admin_users_mass_balance', \$idemKey)") !== false && substr_count($massBalance2d3, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($massBalance2d3) && strpos($massBalance2d3, "\$actorId = (string) (\$ctx['user']['id'] ?? '')") !== false);
check('2D3 mass balance apply: transactional overflow and row-count guards', $massBalance2d3 !== '' && strpos($massBalance2d3, '$pdo->beginTransaction();') !== false && strpos($massBalance2d3, '$pdo->commit();') !== false && strpos($massBalance2d3, '$pdo->rollBack();') !== false && strpos($massBalance2d3, '2147483647 - $amount') !== false && strpos($massBalance2d3, 'u.Balance > :max_after') !== false && strpos($massBalance2d3, 'if ($updated !== count($idList))') !== false && strpos($massBalance2d3, "'overflow'") !== false && strpos($massBalance2d3, "'no_recipients'") !== false && strpos($massBalance2d3, "'conflict'") !== false && strpos($massBalance2d3, "'UPDATE user u SET Balance = Balance + :amount WHERE ' . \$target['sql']") !== false);
check('2D3 mass balance apply: queue lock and busy guard only when notifying, audited without message body', $massBalance2d3 !== '' && strpos($massBalance2d3, "if (is_file(\$paths['manual_queue']) || is_file(\$paths['manual_info']))") !== false && strpos($massBalance2d3, "'queue_busy'") !== false && strpos($massBalance2d3, 'flock($lockHandle, LOCK_EX)') !== false && strpos($massBalance2d3, 'flock($lockHandle, LOCK_UN)') !== false && strpos($massBalance2d3, 'catch (Throwable $e)') !== false && strpos($massBalance2d3, "mini_admin_mass_balance_queue(\$idList, \$amount, \$actorId)") !== false && ($massAudit2d3 = between($massBalance2d3, 'logApiRequest(', 'admin_users_mass_balance')) !== '' && strpos($massAudit2d3, 'message') === false && strpos($massAudit2d3, 'actor_id') !== false);
check('2D3 mass balance queue: reuses 2D2 paths, atomic handoff, start button, no message DTO leak', $massBalanceQueue2d3 !== '' && strpos($massBalanceQueue2d3, 'mini_admin_broadcast_paths()') !== false && strpos($massBalanceQueue2d3, "@rename(\$queueTmp, \$paths['manual_queue'])") !== false && strpos($massBalanceQueue2d3, "@rename(\$infoTmp, \$paths['manual_info'])") !== false && strpos($massBalanceQueue2d3, "'btnmessage' => 'start'") !== false && strpos($massBalanceQueue2d3, "'pingmessage' => 'no'") !== false && strpos($massBalanceQueue2d3, "'id_message' => 0") !== false && strpos($massBalanceQueue2d3, 'giftFromManagement') !== false && strpos($massBalanceQueue2d3, 'SELECT *') === false);

// --- Phase 2D3 Task 4: receipt hard delete ---
$receiptDelete2d3 = fnSlice($miniapp, 'mini_admin_receipt_delete');
checkAdminGate($miniapp, 'mini_admin_receipt_delete', 'POST');
check('2D3 receipt delete: keyed 422-before-claim, single store, store-before-echo, actor from context', $receiptDelete2d3 !== '' && strpos($receiptDelete2d3, 'mini_idempotency_key($data)') !== false && strpos($receiptDelete2d3, 'idempotency_key_required') !== false && strpos($receiptDelete2d3, 'idempotency_key_required') < strpos($receiptDelete2d3, 'mini_idempotency_claim($pdo,') && strpos($receiptDelete2d3, "mini_idempotency_claim(\$pdo, \$actorId, 'admin_receipt_delete', \$idemKey)") !== false && substr_count($receiptDelete2d3, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($receiptDelete2d3) && strpos($receiptDelete2d3, "\$actorId = (string) (\$ctx['user']['id'] ?? '')") !== false);
check('2D3 receipt delete: token id shape, fresh explicit read, main-bot 422, settled 409', $receiptDelete2d3 !== '' && strpos($receiptDelete2d3, "mini_scalar_str(\$data, 'receipt_id')") !== false && strpos($receiptDelete2d3, "preg_match('/^[A-Za-z0-9_]{1,80}$/', \$receiptId)") !== false && strpos($receiptDelete2d3, "'SELECT id_order, id_user, price, payment_Status, bottype FROM Payment_report WHERE id_order = :receipt_id LIMIT 1'") !== false && strpos($receiptDelete2d3, 'admin_payment_is_main_bot($payment)') !== false && strpos($receiptDelete2d3, "'settled'") !== false && strpos($receiptDelete2d3, "'not_found'") !== false);
check('2D3 receipt delete: conditional main-bot waiting DELETE, race re-read, audited, no receipt file ids', $receiptDelete2d3 !== '' && strpos($receiptDelete2d3, "DELETE FROM Payment_report WHERE id_order = :receipt_id AND (bottype IS NULL OR bottype = '') AND payment_Status = 'waiting'") !== false && strpos($receiptDelete2d3, "\$statusLower !== 'waiting'") !== false && strpos($receiptDelete2d3, "clearSelectCache('Payment_report')") !== false && strpos($receiptDelete2d3, "'deleted' => true") !== false && ($receiptDeleteAudit2d3 = between($receiptDelete2d3, 'logApiRequest(', 'admin_receipt_delete')) !== '' && strpos($receiptDeleteAudit2d3, 'receipt_file_id') === false && strpos($receiptDeleteAudit2d3, 'receipt_id') !== false && strpos($receiptDeleteAudit2d3, 'actor_id') !== false);

// --- Phase 2D3 Task 5: frontend types + mass balance read hook ---
$types2d3 = src($root . '/app-src/src/lib/types.ts');
$queries2d3 = src($root . '/app-src/src/lib/queries.ts');
check('2D3 types: mass balance, channel exempt and receipt delete DTOs', strpos($types2d3, 'export interface AdminMassBalanceCounts {') !== false && strpos($types2d3, 'export interface AdminMassBalanceMeta {') !== false && strpos($types2d3, 'export interface AdminMassBalanceResult {') !== false && strpos($types2d3, 'export interface AdminChannelExemptResult {') !== false && strpos($types2d3, 'export interface AdminReceiptDeleteResult {') !== false);
check('2D3 queries: mass balance key and hook', strpos($queries2d3, "adminMassBalanceMeta: () => ['admin', 'mass-balance-meta'] as const") !== false && strpos($queries2d3, 'export function useAdminMassBalanceMeta(') !== false && strpos($queries2d3, "action<AdminMassBalanceMeta>('admin_users_mass_balance_meta'") !== false && strpos($queries2d3, 'crypto.randomUUID') === false);

// --- Phase 2D3 Task 6: frontend user-ops mutations ---
$actions2d3 = src($root . '/app-src/src/lib/admin-actions.ts');
foreach (['adminUserChannelExempt', 'adminUsersMassBalance', 'adminReceiptDelete'] as $mutation2d3) {
    check("2D3 admin-actions: {$mutation2d3} exported once", substr_count($actions2d3, "export async function {$mutation2d3}(") === 1);
}
check('2D3 admin-actions: mass-balance allow-list guards, receipt token passthrough, no raw uuid', $actions2d3 !== '' && strpos($actions2d3, 'MASS_BALANCE_AGENTS') !== false && strpos($actions2d3, 'MASS_BALANCE_CUSTOMER_TYPES') !== false && strpos($actions2d3, 'requireTokenId(receiptIdValue') !== false && strpos($actions2d3, 'crypto.randomUUID') === false);
check('2D3 admin-actions: three new keyed mutations resolve stored keys', substr_count($actions2d3, 'idempotency_key: resolveIdempotencyKey(idempotencyKey)') === 58 && substr_count($actions2d3, 'return response.obj') === 103);

// --- Phase 2D3 Task 7: mass balance section ---
$massBalanceUi2d3 = src($root . '/app-src/src/components/admin/admin-mass-balance.tsx');
$adminScreen2d3 = src($root . '/app-src/src/screens/admin.tsx');
$i18n2d3 = src($root . '/app-src/src/lib/i18n.tsx');
check('2D3 mass balance UI: controls, live target count, confirm and error mapping', $massBalanceUi2d3 !== '' && strpos($massBalanceUi2d3, 'data-testid="admin-mass-balance"') !== false && strpos($massBalanceUi2d3, 'id="admin-mass-balance-agent"') !== false && strpos($massBalanceUi2d3, 'id="admin-mass-balance-customer-type"') !== false && strpos($massBalanceUi2d3, 'id="admin-mass-balance-amount"') !== false && strpos($massBalanceUi2d3, 'id="admin-mass-balance-notify"') !== false && strpos($massBalanceUi2d3, 'data-testid="admin-mass-balance-targets"') !== false && strpos($massBalanceUi2d3, 'data-testid="admin-mass-balance-apply"') !== false && strpos($massBalanceUi2d3, 'ConfirmSheet') !== false && strpos($massBalanceUi2d3, "'queue_busy'") !== false && strpos($massBalanceUi2d3, "'overflow'") !== false && strpos($massBalanceUi2d3, "'no_recipients'") !== false);
check('2D3 mass balance UI: options come from meta, persistent keyed attempt, no raw key minting', $massBalanceUi2d3 !== '' && strpos($massBalanceUi2d3, 'meta.data.agents') !== false && strpos($massBalanceUi2d3, 'meta.data.customer_types') !== false && strpos($massBalanceUi2d3, 'meta.data.counts') !== false && strpos($massBalanceUi2d3, 'persistentIdempotencyKey(') !== false && strpos($massBalanceUi2d3, 'clearIdempotencyKey(') !== false && strpos($massBalanceUi2d3, 'crypto.randomUUID') === false && strpos($massBalanceUi2d3, 'newIdempotencyKey(') === false);
check('2D3 mass balance mounted under Users', strpos($adminScreen2d3, "import { AdminMassBalance } from '../components/admin/admin-mass-balance'") !== false && strpos($adminScreen2d3, '<AdminMassBalance />') !== false && strpos($adminScreen2d3, '<AdminMassBalance />') < strpos($adminScreen2d3, '<AdminUsers />'));
$usedKeys2d3 = [];
if (preg_match_all("/'(admin\\.[A-Za-z0-9._]+)'/", $massBalanceUi2d3, $used2d3)) { $usedKeys2d3 = array_values(array_unique($used2d3[1])); }
$missingKeys2d3 = [];
foreach ($usedKeys2d3 as $usedKey2d3) { if (substr_count($i18n2d3, "'{$usedKey2d3}'") !== 2) { $missingKeys2d3[] = $usedKey2d3; } }
check('2D3 mass balance i18n: every admin.* key exists in fa and en', $usedKeys2d3 !== [] && $missingKeys2d3 === []);

// --- Phase 2D3 Task 8: user-detail exemption + receipt delete actions ---
$userDetail2d3 = src($root . '/app-src/src/components/admin/admin-user-detail.tsx');
$receipts2d3 = src($root . '/app-src/src/components/admin/admin-receipts.tsx');
$i18n2d3b = src($root . '/app-src/src/lib/i18n.tsx');
check('2D3 user detail: channel exempt confirm wired to keyed mutation', $userDetail2d3 !== '' && strpos($userDetail2d3, 'data-testid="admin-user-channel-exempt"') !== false && strpos($userDetail2d3, 'adminUserChannelExempt(') !== false && strpos($userDetail2d3, "kind: 'channelExempt'") !== false && ($exemptSheet2d3 = between($userDetail2d3, "confirm?.kind === 'channelExempt'", 'onClose={() => setConfirm(null)}')) !== '' && strpos($exemptSheet2d3, 'admin.channelExemptDesc') !== false && strpos($userDetail2d3, 'crypto.randomUUID') === false);
check('2D3 receipts: delete confirm wired to keyed mutation', $receipts2d3 !== '' && strpos($receipts2d3, 'data-testid="admin-receipt-delete"') !== false && strpos($receipts2d3, 'adminReceiptDelete(') !== false && strpos($receipts2d3, "kind: 'deleteReceipt'") !== false && ($deleteSheet2d3 = between($receipts2d3, "confirm?.kind === 'deleteReceipt'", 'onClose={() => setConfirm(null)}')) !== '' && strpos($deleteSheet2d3, 'destructive') !== false && strpos($deleteSheet2d3, 'admin.receiptDeleteTitle') !== false && strpos($receipts2d3, 'crypto.randomUUID') === false);
foreach (['admin.channelExempt', 'admin.channelExemptDesc', 'admin.channelAlreadyExempt', 'admin.receiptDelete', 'admin.receiptDeleteTitle', 'admin.receiptDeleteDesc', 'admin.receiptSettled'] as $newKey2d3) {
    check("2D3 i18n key {$newKey2d3} exists once in fa and en", substr_count($i18n2d3b, "'{$newKey2d3}'") === 2);
}

// --- Phase 2D3 Task 10: cross-cutting regression sweep ---
$phase2d3Handlers = [
    'admin_user_channel_exempt' => ['mini_admin_user_channel_exempt', 'POST'],
    'admin_users_mass_balance_meta' => ['mini_admin_users_mass_balance_meta', 'GET'],
    'admin_users_mass_balance' => ['mini_admin_users_mass_balance', 'POST'],
    'admin_receipt_delete' => ['mini_admin_receipt_delete', 'POST'],
];
$phase2d3Public = between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];');
$phase2d3Dispatch = between($miniapp, 'match ($action) {', '};');
foreach ($phase2d3Handlers as $phase2d3Action => [$phase2d3Fn, $phase2d3Method]) {
    $phase2d3Slice = fnSlice($miniapp, $phase2d3Fn);
    check("2D3 sweep: {$phase2d3Action} dispatched once", substr_count($phase2d3Dispatch, "'{$phase2d3Action}' =>") === 1);
    check("2D3 sweep: {$phase2d3Action} not public", $phase2d3Public !== '' && strpos($phase2d3Public, $phase2d3Action) === false);
    check("2D3 sweep: {$phase2d3Action} method-first {$phase2d3Method}", $phase2d3Slice !== '' && strpos($phase2d3Slice, "if (\$method !== '{$phase2d3Method}')") !== false && strpos($phase2d3Slice, "if (\$method !== '{$phase2d3Method}')") < strpos($phase2d3Slice, 'mini_admin_context()'));
    check("2D3 sweep: {$phase2d3Action} 403 not_admin then 402 fresh blocked", $phase2d3Slice !== '' && strpos($phase2d3Slice, "'msg' => 'not_admin'") !== false && strpos($phase2d3Slice, "\$ctx['user']['User_Status']") !== false && strpos($phase2d3Slice, 'http_response_code(403)') !== false && strpos($phase2d3Slice, 'http_response_code(402)') !== false && strpos($phase2d3Slice, 'http_response_code(403)') < strpos($phase2d3Slice, 'http_response_code(402)'));
    check("2D3 sweep: {$phase2d3Action} never reads client-supplied user_id", $phase2d3Slice !== '' && strpos($phase2d3Slice, "\$data['user_id']") === false);
}
foreach (['admin_user_channel_exempt', 'admin_users_mass_balance', 'admin_receipt_delete'] as $phase2d3KeyedAction) {
    $phase2d3KeyedSlice = fnSlice($miniapp, $phase2d3Handlers[$phase2d3KeyedAction][0]);
    $phase2d3KeyPos = strpos($phase2d3KeyedSlice, 'idempotency_key_required');
    $phase2d3ClaimPos = strpos($phase2d3KeyedSlice, 'mini_idempotency_claim');
    check("2D3 sweep: {$phase2d3KeyedAction} keyed 422-before-claim, single store, store-before-echo", $phase2d3KeyedSlice !== '' && strpos($phase2d3KeyedSlice, 'mini_idempotency_key($data)') !== false && $phase2d3KeyPos !== false && $phase2d3ClaimPos !== false && $phase2d3KeyPos < $phase2d3ClaimPos && strpos($phase2d3KeyedSlice, 'http_response_code(422)') !== false && strpos($phase2d3KeyedSlice, 'http_response_code(422)') < $phase2d3ClaimPos && substr_count($phase2d3KeyedSlice, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($phase2d3KeyedSlice) && strpos($phase2d3KeyedSlice, "mini_idempotency_claim(\$pdo, \$actorId, '{$phase2d3KeyedAction}', \$idemKey)") !== false);
}
$phase2d3MetaSlice = fnSlice($miniapp, 'mini_admin_users_mass_balance_meta');
check('2D3 sweep: meta read unkeyed (no idempotency claim/store)', $phase2d3MetaSlice !== '' && strpos($phase2d3MetaSlice, 'mini_idempotency') === false);
$phase2d3Region = between($miniapp, 'function mini_admin_user_channel_exempt', 'function mini_admin_panel_credential_fields');
$phase2d3Region = str_replace($p3aRegion, '', $phase2d3Region);
check('2D3 sweep: no legacy update() writer in Phase 2D3 handlers', $phase2d3Region !== '' && strpos($phase2d3Region, 'update("') === false && strpos($phase2d3Region, "update('") === false);
check('2D3 sweep: no SELECT * in Phase 2D3 handlers', $phase2d3Region !== '' && strpos($phase2d3Region, 'SELECT *') === false);
check('2D3 sweep: no generic settings/deposit writers or column discovery', $phase2d3Region !== '' && strpos($phase2d3Region, 'information_schema') === false && strpos($phase2d3Region, 'setShopSettingValue(') === false && strpos($phase2d3Region, 'admin_deposit_group_save(') === false);
check('2D3 sweep: no credential columns referenced in Phase 2D3 handlers', $phase2d3Region !== '' && strpos($phase2d3Region, 'webhook_secret') === false && strpos($phase2d3Region, 'oidc_client_secret') === false && strpos($phase2d3Region, 'oidc_client_id') === false && strpos($phase2d3Region, 'password_panel') === false && strpos($phase2d3Region, 'url_panel') === false && strpos($phase2d3Region, 'bot_token') === false && strpos($phase2d3Region, 'walletaddress') === false);
check('2D3 sweep: API never sends Telegram messages itself', $phase2d3Region !== '' && strpos($phase2d3Region, 'sendmessage(') === false && strpos($phase2d3Region, 'telegram(') === false);
check('2D3 sweep: no raw $_GET in handlers', $phase2d3Region !== '' && strpos($phase2d3Region, '$_GET') === false);
$phase2d3ReceiptAudit = between(fnSlice($miniapp, 'mini_admin_receipt_delete'), 'logApiRequest(', 'admin_receipt_delete');
check('2D3 sweep: receipt delete audit has no receipt file ids or invoice secrets', $phase2d3ReceiptAudit !== '' && strpos($phase2d3ReceiptAudit, 'receipt_file_id') === false && strpos($phase2d3ReceiptAudit, 'receipt_fp_status') === false && strpos($phase2d3ReceiptAudit, 'id_invoice') === false);
$phase2d3MassAudit = between(fnSlice($miniapp, 'mini_admin_users_mass_balance'), 'logApiRequest(', 'admin_users_mass_balance');
check('2D3 sweep: mass balance audit has no message body or user ids', $phase2d3MassAudit !== '' && strpos($phase2d3MassAudit, 'message') === false && strpos($phase2d3MassAudit, 'id_user') === false && strpos($phase2d3MassAudit, 'actor_id') !== false);
$browserSrc2d3 = src($root . '/tests/browser_mode_regression.php');
$authedLine2d3 = between($browserSrc2d3, '$authedActions = [', '];');
foreach (['admin_user_channel_exempt', 'admin_users_mass_balance_meta', 'admin_users_mass_balance', 'admin_receipt_delete'] as $phase2d3BrowserAction) {
    check("2D3 browser authed: {$phase2d3BrowserAction}", strpos($authedLine2d3, "'{$phase2d3BrowserAction}'") !== false);
}
check('2D3 browser count labels refreshed to 103 authed / 110 token-less', strpos($browserSrc2d3, 'all 145 authed actions') !== false && strpos($browserSrc2d3, 'all 152 actions') !== false);

// --- Phase 2D4 Task 1: import requests read surface ---
$importRequests2d4 = fnSlice($miniapp, 'mini_admin_import_requests');
checkAdminGate($miniapp, 'mini_admin_import_requests', 'GET');
check('2D4 import requests: pending-only explicit read, newest first, capped', $importRequests2d4 !== '' && strpos($importRequests2d4, 'SELECT id, id_user, username, panel_name, sub_username, sub_url, remaining_traffic, remaining_days, created_at FROM import_request WHERE status = :status ORDER BY id DESC LIMIT 50') !== false && strpos($importRequests2d4, "bindValue(':status', 'pending', PDO::PARAM_STR)") !== false && strpos($importRequests2d4, 'SELECT *') === false);
check('2D4 import requests: DTO allow-list only, no decision columns', $importRequests2d4 !== '' && strpos($importRequests2d4, "'sub_url' => (string) (\$row['sub_url'] ?? '')") !== false && strpos($importRequests2d4, "'remaining_traffic' => (string) (\$row['remaining_traffic'] ?? '')") !== false && strpos($importRequests2d4, "'created_at' => (int) (\$row['created_at'] ?? 0)") !== false && strpos($importRequests2d4, "'count' => count(\$items)") !== false && strpos($importRequests2d4, 'decided_by') === false && strpos($importRequests2d4, "'note'") === false);
check('2D4 import requests: unkeyed read', $importRequests2d4 !== '' && strpos($importRequests2d4, 'mini_idempotency') === false);

// --- Phase 2D4 Task 2: import decision ---
$importDecide2d4 = fnSlice($miniapp, 'mini_admin_import_decide');
checkAdminGate($miniapp, 'mini_admin_import_decide', 'POST');
check('2D4 import decide: keyed 422-before-claim, single store, store-before-echo, actor from context', $importDecide2d4 !== '' && strpos($importDecide2d4, 'mini_idempotency_key($data)') !== false && strpos($importDecide2d4, 'idempotency_key_required') !== false && strpos($importDecide2d4, 'idempotency_key_required') < strpos($importDecide2d4, 'mini_idempotency_claim($pdo,') && strpos($importDecide2d4, "mini_idempotency_claim(\$pdo, \$actorId, 'admin_import_decide', \$idemKey)") !== false && substr_count($importDecide2d4, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($importDecide2d4) && strpos($importDecide2d4, "\$actorId = (string) (\$ctx['user']['id'] ?? '')") !== false);
check('2D4 import decide: allow-listed decision, positive id, locked pending row', $importDecide2d4 !== '' && strpos($importDecide2d4, "mini_scalar_int(\$data, 'import_id', 0)") !== false && strpos($importDecide2d4, "in_array(\$decision, ['approve', 'deny'], true)") !== false && strpos($importDecide2d4, 'FOR UPDATE') !== false && strpos($importDecide2d4, "'not_found'") !== false && strpos($importDecide2d4, "'conflict'") !== false && strpos($importDecide2d4, 'beginTransaction()') !== false && strpos($importDecide2d4, 'commit()') !== false && strpos($importDecide2d4, 'rollBack()') !== false && strpos($importDecide2d4, 'SELECT status FROM import_request') !== false && strpos($importDecide2d4, 'SELECT status FROM import_request') < strpos($importDecide2d4, '$pdo->commit();') && strpos($importDecide2d4, 'decision left the row undecided') !== false && strpos($importDecide2d4, 'importSubApprove($importId, (int) $actorId)') < strpos($importDecide2d4, 'SELECT status FROM import_request'));
check('2D4 import decide: delegates to shared helpers, no duplicated side effects', $importDecide2d4 !== '' && strpos($importDecide2d4, 'importSubApprove($importId, (int) $actorId)') !== false && strpos($importDecide2d4, 'importSubDeny($importId, (int) $actorId)') !== false && strpos($importDecide2d4, 'sendmessage(') === false && strpos($importDecide2d4, 'telegram(') === false && strpos($importDecide2d4, 'INSERT INTO invoice') === false && strpos($importDecide2d4, 'UPDATE import_request') === false);
check('2D4 import decide: result DTO and non-secret audit', $importDecide2d4 !== '' && strpos($importDecide2d4, "'status' => \$resultStatus") !== false && ($importDecideAudit2d4 = between($importDecide2d4, 'logApiRequest(', 'admin_import_decide')) !== '' && strpos($importDecideAudit2d4, 'sub_url') === false && strpos($importDecideAudit2d4, 'username') === false && strpos($importDecideAudit2d4, 'actor_id') !== false && strpos($importDecideAudit2d4, 'import_id') !== false && strpos($importDecideAudit2d4, 'decision') !== false && strpos($importDecideAudit2d4, 'result_status') !== false);

// --- Phase 2D4 Task 3: frontend types + import requests hook ---
$types2d4 = src($root . '/app-src/src/lib/types.ts');
$queries2d4 = src($root . '/app-src/src/lib/queries.ts');
check('2D4 types: import request, list and decision DTOs', strpos($types2d4, 'export interface AdminImportRequest {') !== false && strpos($types2d4, 'export interface AdminImportRequestsData {') !== false && strpos($types2d4, 'export interface AdminImportDecideResult {') !== false && strpos($types2d4, 'sub_url: string') !== false && strpos($types2d4, "decision: 'approve' | 'deny'") !== false && strpos($types2d4, "status: 'approved' | 'denied'") !== false);
check('2D4 queries: import requests key and hook', strpos($queries2d4, "adminImportRequests: () => ['admin', 'import-requests'] as const") !== false && strpos($queries2d4, 'export function useAdminImportRequests(') !== false && strpos($queries2d4, "action<AdminImportRequestsData>('admin_import_requests'") !== false && strpos($queries2d4, 'crypto.randomUUID') === false);

// --- Phase 2D4 Task 4: import decision mutation ---
$actions2d4 = src($root . '/app-src/src/lib/admin-actions.ts');
check('2D4 admin-actions: decision allow-list, positive id, stored key, no raw uuid', $actions2d4 !== '' && substr_count($actions2d4, 'export async function adminImportDecide(') === 1 && strpos($actions2d4, 'IMPORT_DECISIONS') !== false && strpos($actions2d4, 'requirePositiveInt(importId') !== false && strpos($actions2d4, "'admin_import_decide'") !== false && strpos($actions2d4, 'crypto.randomUUID') === false);
check('2D4 admin-actions: keyed mutation resolves stored keys', substr_count($actions2d4, 'idempotency_key: resolveIdempotencyKey(idempotencyKey)') === 58 && substr_count($actions2d4, 'return response.obj') === 103);

// --- Phase 2D4 Task 5: import approvals section ---
$importsUi2d4 = src($root . '/app-src/src/components/admin/admin-imports.tsx');
$adminScreen2d4 = src($root . '/app-src/src/screens/admin.tsx');
$i18n2d4 = src($root . '/app-src/src/lib/i18n.tsx');
check('2D4 imports UI: list rows, decision buttons and confirm sheet', $importsUi2d4 !== '' && strpos($importsUi2d4, 'data-testid="admin-imports"') !== false && strpos($importsUi2d4, 'data-testid="admin-import-row"') !== false && strpos($importsUi2d4, 'data-testid="admin-import-approve"') !== false && strpos($importsUi2d4, 'data-testid="admin-import-deny"') !== false && strpos($importsUi2d4, 'ConfirmSheet') !== false && strpos($importsUi2d4, 'formatUnixDate(item.created_at, lang)') !== false && strpos($importsUi2d4, 'break-all') !== false && strpos($importsUi2d4, 'href=') === false);
check('2D4 imports UI: read hook, persistent keyed attempt, error mapping, no raw key minting', $importsUi2d4 !== '' && strpos($importsUi2d4, 'useAdminImportRequests(true)') !== false && strpos($importsUi2d4, 'persistentIdempotencyKey(') !== false && strpos($importsUi2d4, 'clearIdempotencyKey(') !== false && strpos($importsUi2d4, "'conflict'") !== false && strpos($importsUi2d4, "'not_found'") !== false && strpos($importsUi2d4, 'crypto.randomUUID') === false && strpos($importsUi2d4, 'newIdempotencyKey(') === false);
$adminNotifications2d4 = src($root . '/app-src/src/components/admin/admin-notifications.tsx');
check('2D4 imports mounted in the notifications surface', strpos($adminNotifications2d4, "AdminImports") !== false && strpos($adminScreen2d4, "import { AdminNotifications } from '../components/admin/admin-notifications'") !== false && strpos($adminScreen2d4, '<AdminNotifications') !== false);
$usedKeys2d4 = [];
if (preg_match_all("/'(admin\\.[A-Za-z0-9._]+)'/", $importsUi2d4, $used2d4)) { $usedKeys2d4 = array_values(array_unique($used2d4[1])); }
$missingKeys2d4 = [];
foreach ($usedKeys2d4 as $usedKey2d4) { if (substr_count($i18n2d4, "'{$usedKey2d4}'") !== 2) { $missingKeys2d4[] = $usedKey2d4; } }
check('2D4 imports i18n: every admin.* key exists in fa and en', $usedKeys2d4 !== [] && $missingKeys2d4 === []);

// --- Phase 2D4 Task 7: cross-cutting regression sweep ---
$phase2d4Handlers = [
    'admin_import_requests' => ['mini_admin_import_requests', 'GET'],
    'admin_import_decide' => ['mini_admin_import_decide', 'POST'],
];
$phase2d4Public = between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];');
$phase2d4Dispatch = between($miniapp, 'match ($action) {', '};');
foreach ($phase2d4Handlers as $phase2d4Action => [$phase2d4Fn, $phase2d4Method]) {
    $phase2d4Slice = fnSlice($miniapp, $phase2d4Fn);
    check("2D4 sweep: {$phase2d4Action} dispatched once", substr_count($phase2d4Dispatch, "'{$phase2d4Action}' =>") === 1);
    check("2D4 sweep: {$phase2d4Action} not public", $phase2d4Public !== '' && strpos($phase2d4Public, $phase2d4Action) === false);
    check("2D4 sweep: {$phase2d4Action} method-first {$phase2d4Method}", $phase2d4Slice !== '' && strpos($phase2d4Slice, "if (\$method !== '{$phase2d4Method}')") !== false && strpos($phase2d4Slice, "if (\$method !== '{$phase2d4Method}')") < strpos($phase2d4Slice, 'mini_admin_context()'));
    check("2D4 sweep: {$phase2d4Action} 403 not_admin then 402 fresh blocked", $phase2d4Slice !== '' && strpos($phase2d4Slice, "'msg' => 'not_admin'") !== false && strpos($phase2d4Slice, "\$ctx['user']['User_Status']") !== false && strpos($phase2d4Slice, 'http_response_code(403)') !== false && strpos($phase2d4Slice, 'http_response_code(402)') !== false && strpos($phase2d4Slice, 'http_response_code(403)') < strpos($phase2d4Slice, 'http_response_code(402)'));
    check("2D4 sweep: {$phase2d4Action} never reads client-supplied user_id", $phase2d4Slice !== '' && strpos($phase2d4Slice, "\$data['user_id']") === false);
}
$phase2d4KeyedSlice = fnSlice($miniapp, 'mini_admin_import_decide');
$phase2d4KeyPos = strpos($phase2d4KeyedSlice, 'idempotency_key_required');
$phase2d4ClaimPos = strpos($phase2d4KeyedSlice, 'mini_idempotency_claim');
check('2D4 sweep: admin_import_decide keyed 422-before-claim, single store, store-before-echo', $phase2d4KeyedSlice !== '' && strpos($phase2d4KeyedSlice, 'mini_idempotency_key($data)') !== false && $phase2d4KeyPos !== false && $phase2d4ClaimPos !== false && $phase2d4KeyPos < $phase2d4ClaimPos && strpos($phase2d4KeyedSlice, 'http_response_code(422)') !== false && strpos($phase2d4KeyedSlice, 'http_response_code(422)') < $phase2d4ClaimPos && substr_count($phase2d4KeyedSlice, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($phase2d4KeyedSlice) && strpos($phase2d4KeyedSlice, "mini_idempotency_claim(\$pdo, \$actorId, 'admin_import_decide', \$idemKey)") !== false);
$phase2d4Region = between($miniapp, 'function mini_admin_import_requests', 'function mini_admin_panel_credential_fields');
$phase2d4Region = str_replace($p3aRegion, '', $phase2d4Region);
check('2D4 sweep: no legacy update() writer in Phase 2D4 handlers', $phase2d4Region !== '' && strpos($phase2d4Region, 'update("') === false && strpos($phase2d4Region, "update('") === false);
check('2D4 sweep: no SELECT * in Phase 2D4 handlers', $phase2d4Region !== '' && strpos($phase2d4Region, 'SELECT *') === false);
check('2D4 sweep: no generic settings/deposit writers or column discovery', $phase2d4Region !== '' && strpos($phase2d4Region, 'information_schema') === false && strpos($phase2d4Region, 'setShopSettingValue(') === false && strpos($phase2d4Region, 'admin_deposit_group_save(') === false);
check('2D4 sweep: no credential columns referenced in Phase 2D4 handlers', $phase2d4Region !== '' && strpos($phase2d4Region, 'webhook_secret') === false && strpos($phase2d4Region, 'oidc_client_secret') === false && strpos($phase2d4Region, 'oidc_client_id') === false && strpos($phase2d4Region, 'password_panel') === false && strpos($phase2d4Region, 'url_panel') === false && strpos($phase2d4Region, 'bot_token') === false && strpos($phase2d4Region, 'walletaddress') === false);
check('2D4 sweep: no direct Telegram send literal in Phase 2D4 handlers', $phase2d4Region !== '' && strpos($phase2d4Region, 'sendmessage(') === false && strpos($phase2d4Region, 'telegram(') === false);
check('2D4 sweep: no raw $_GET in handlers', $phase2d4Region !== '' && strpos($phase2d4Region, '$_GET') === false);
$phase2d4Audit = between($phase2d4KeyedSlice, 'logApiRequest(', 'admin_import_decide');
check('2D4 sweep: decide audit has no sub url, username or message body', $phase2d4Audit !== '' && strpos($phase2d4Audit, 'sub_url') === false && strpos($phase2d4Audit, 'username') === false && strpos($phase2d4Audit, 'message') === false && strpos($phase2d4Audit, 'actor_id') !== false);
$browserSrc2d4 = src($root . '/tests/browser_mode_regression.php');
$authedLine2d4 = between($browserSrc2d4, '$authedActions = [', '];');
foreach (['admin_import_requests', 'admin_import_decide'] as $phase2d4BrowserAction) {
    check("2D4 browser authed: {$phase2d4BrowserAction}", strpos($authedLine2d4, "'{$phase2d4BrowserAction}'") !== false);
}
check('2D4 browser count labels refreshed to 103 authed / 110 token-less', strpos($browserSrc2d4, '7 public -> 200, 145 authed -> 403') !== false && strpos($browserSrc2d4, 'all 145 authed actions') !== false && strpos($browserSrc2d4, 'all 152 token-less -> 403') !== false && strpos($browserSrc2d4, 'all 152 actions') !== false && preg_match_all("/'[A-Za-z0-9_]+'/", $authedLine2d4) === 145);

// --- Phase 2D4b Task 1: manual configs read surface ---
$manualConfigsList2d4b = fnSlice($miniapp, 'mini_admin_manual_configs_list');
checkAdminGate($miniapp, 'mini_admin_manual_configs_list', 'GET');
check('2D4b manual configs list: panel-scoped explicit read, paged', $manualConfigsList2d4b !== '' && strpos($manualConfigsList2d4b, 'SELECT id, namerecord, codeproduct, username, status FROM manualsell WHERE codepanel = :codepanel ORDER BY id DESC LIMIT :limit OFFSET :offset') !== false && strpos($manualConfigsList2d4b, 'SELECT COUNT(*) FROM manualsell WHERE codepanel = :codepanel') !== false && strpos($manualConfigsList2d4b, 'mini_history_pagination($data, 10, 50)') !== false && strpos($manualConfigsList2d4b, "htmlspecialchars_decode(mini_scalar_str(\$data, 'panel_name'), ENT_QUOTES)") !== false && strpos($manualConfigsList2d4b, 'SELECT *') === false);
check('2D4b manual configs list: Manualsale panels and panel products', $manualConfigsList2d4b !== '' && strpos($manualConfigsList2d4b, 'SELECT name_panel, code_panel, status FROM marzban_panel WHERE type = :type ORDER BY display_order, id') !== false && substr_count($manualConfigsList2d4b, "bindValue(':type', 'Manualsale', PDO::PARAM_STR)") === 2 && strpos($manualConfigsList2d4b, 'mini_admin_panel_option(') !== false && strpos($manualConfigsList2d4b, "SELECT code_product, name_product FROM product WHERE Location = :panel_name OR Location = '/all' ORDER BY display_order, id") !== false && strpos($manualConfigsList2d4b, "SELECT code_panel FROM marzban_panel WHERE name_panel = :panel_name AND type = :type LIMIT 1") !== false);
check('2D4b manual configs list: DTO never returns stored config text or credentials', $manualConfigsList2d4b !== '' && strpos($manualConfigsList2d4b, 'contentrecord') === false && strpos($manualConfigsList2d4b, "'sold' =>") !== false && strpos($manualConfigsList2d4b, "'items' => \$items") !== false && strpos($manualConfigsList2d4b, "'products' => \$products") !== false && strpos($manualConfigsList2d4b, "'panels' => \$panels") !== false && strpos($manualConfigsList2d4b, "'total' => \$total") !== false && strpos($manualConfigsList2d4b, 'url_panel') === false && strpos($manualConfigsList2d4b, 'password_panel') === false);
check('2D4b manual configs list: unkeyed read', $manualConfigsList2d4b !== '' && strpos($manualConfigsList2d4b, 'mini_idempotency') === false);

// --- Phase 2D4b Task 2: add manual configs ---
$manualConfigAdd2d4b = fnSlice($miniapp, 'mini_admin_manual_config_add');
checkAdminGate($miniapp, 'mini_admin_manual_config_add', 'POST');
check('2D4b manual config add: keyed 422-before-claim, single store, store-before-echo, actor from context', $manualConfigAdd2d4b !== '' && strpos($manualConfigAdd2d4b, 'mini_idempotency_key($data)') !== false && strpos($manualConfigAdd2d4b, 'idempotency_key_required') !== false && strpos($manualConfigAdd2d4b, 'idempotency_key_required') < strpos($manualConfigAdd2d4b, 'mini_idempotency_claim($pdo,') && strpos($manualConfigAdd2d4b, "mini_idempotency_claim(\$pdo, \$actorId, 'admin_manual_config_add', \$idemKey)") !== false && substr_count($manualConfigAdd2d4b, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($manualConfigAdd2d4b) && strpos($manualConfigAdd2d4b, "\$actorId = (string) (\$ctx['user']['id'] ?? '')") !== false);
check('2D4b manual config add: decodes transport escaping, panel and product validated', $manualConfigAdd2d4b !== '' && strpos($manualConfigAdd2d4b, "htmlspecialchars_decode(mini_scalar_str(\$data, 'configs'), ENT_QUOTES)") !== false && strpos($manualConfigAdd2d4b, "htmlspecialchars_decode(mini_scalar_str(\$data, 'panel_name'), ENT_QUOTES)") !== false && strpos($manualConfigAdd2d4b, "htmlspecialchars_decode(mini_scalar_str(\$data, 'product_code'), ENT_QUOTES)") !== false && strpos($manualConfigAdd2d4b, 'SELECT code_panel FROM marzban_panel WHERE name_panel = :panel_name AND type = :type LIMIT 1') !== false && strpos($manualConfigAdd2d4b, "SELECT code_product FROM product WHERE code_product = :code_product AND (Location = :panel_name OR Location = '/all') LIMIT 1") !== false);
check('2D4b manual config add: shared parser, bounded records, transactional explicit insert', $manualConfigAdd2d4b !== '' && strpos($manualConfigAdd2d4b, 'parseConfigs($configsRaw)') !== false && strpos($manualConfigAdd2d4b, '$parsed === []') !== false && strpos($manualConfigAdd2d4b, 'count($parsed) > 100') !== false && strpos($manualConfigAdd2d4b, 'beginTransaction()') !== false && strpos($manualConfigAdd2d4b, 'INSERT INTO manualsell (codepanel, namerecord, contentrecord, status, codeproduct) VALUES (:codepanel, :namerecord, :contentrecord, :status, :codeproduct)') !== false && strpos($manualConfigAdd2d4b, 'rollBack()') !== false && strpos($manualConfigAdd2d4b, "'inserted' => \$inserted") !== false && strpos($manualConfigAdd2d4b, 'INSERT IGNORE') === false);
check('2D4b manual config add: generic failure log only, never raw exception or config text', $manualConfigAdd2d4b !== '' && strpos($manualConfigAdd2d4b, "error_log('admin_manual_config_add: insert failed')") !== false && strpos($manualConfigAdd2d4b, '$e->getMessage()') === false && ($manualConfigAddAudit2d4b = between($manualConfigAdd2d4b, 'logApiRequest(', 'admin_manual_config_add')) !== '' && strpos($manualConfigAddAudit2d4b, 'panel_name') !== false && strpos($manualConfigAddAudit2d4b, 'product_code') !== false && strpos($manualConfigAddAudit2d4b, 'inserted') !== false && strpos($manualConfigAddAudit2d4b, 'actor_id') !== false && strpos($manualConfigAddAudit2d4b, 'configs') === false && strpos($manualConfigAddAudit2d4b, 'contentrecord') === false);

// --- Phase 2D4b Task 3: delete manual config ---
$manualConfigDelete2d4b = fnSlice($miniapp, 'mini_admin_manual_config_delete');
checkAdminGate($miniapp, 'mini_admin_manual_config_delete', 'POST');
check('2D4b manual config delete: keyed 422-before-claim, single store, store-before-echo', $manualConfigDelete2d4b !== '' && strpos($manualConfigDelete2d4b, 'mini_idempotency_key($data)') !== false && strpos($manualConfigDelete2d4b, 'idempotency_key_required') < strpos($manualConfigDelete2d4b, 'mini_idempotency_claim($pdo,') && strpos($manualConfigDelete2d4b, "mini_idempotency_claim(\$pdo, \$actorId, 'admin_manual_config_delete', \$idemKey)") !== false && substr_count($manualConfigDelete2d4b, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($manualConfigDelete2d4b));
check('2D4b manual config delete: positive id, locked sold guard, pinned delete', $manualConfigDelete2d4b !== '' && strpos($manualConfigDelete2d4b, "mini_scalar_int(\$data, 'config_id', 0)") !== false && strpos($manualConfigDelete2d4b, 'SELECT id, username, status FROM manualsell WHERE id = :config_id LIMIT 1 FOR UPDATE') !== false && strpos($manualConfigDelete2d4b, "trim((string) (\$row['username'] ?? '')) !== '' || (string) (\$row['status'] ?? '') === 'selled'") !== false && strpos($manualConfigDelete2d4b, "'conflict'") !== false && strpos($manualConfigDelete2d4b, 'DELETE FROM manualsell WHERE id = :config_id') !== false && strpos($manualConfigDelete2d4b, 'beginTransaction()') !== false && strpos($manualConfigDelete2d4b, 'commit()') !== false && strpos($manualConfigDelete2d4b, 'rollBack()') !== false);
check('2D4b manual config delete: non-secret audit, no config text', $manualConfigDelete2d4b !== '' && ($manualConfigDeleteAudit2d4b = between($manualConfigDelete2d4b, 'logApiRequest(', 'admin_manual_config_delete')) !== '' && strpos($manualConfigDeleteAudit2d4b, 'config_id') !== false && strpos($manualConfigDeleteAudit2d4b, 'actor_id') !== false && strpos($manualConfigDeleteAudit2d4b, 'contentrecord') === false);

// --- Phase 2D4b Task 4: update manual config content ---
$manualConfigUpdate2d4b = fnSlice($miniapp, 'mini_admin_manual_config_update');
checkAdminGate($miniapp, 'mini_admin_manual_config_update', 'POST');
check('2D4b manual config update: keyed 422-before-claim, single store, store-before-echo', $manualConfigUpdate2d4b !== '' && strpos($manualConfigUpdate2d4b, 'mini_idempotency_key($data)') !== false && strpos($manualConfigUpdate2d4b, 'idempotency_key_required') < strpos($manualConfigUpdate2d4b, 'mini_idempotency_claim($pdo,') && strpos($manualConfigUpdate2d4b, "mini_idempotency_claim(\$pdo, \$actorId, 'admin_manual_config_update', \$idemKey)") !== false && substr_count($manualConfigUpdate2d4b, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($manualConfigUpdate2d4b));
check('2D4b manual config update: decoded content bounded, locked sold guard, pinned update', $manualConfigUpdate2d4b !== '' && strpos($manualConfigUpdate2d4b, "htmlspecialchars_decode(mini_scalar_str(\$data, 'content'), ENT_QUOTES)") !== false && strpos($manualConfigUpdate2d4b, 'strlen($content) > 60000') !== false && strpos($manualConfigUpdate2d4b, 'SELECT id, username, status FROM manualsell WHERE id = :config_id LIMIT 1 FOR UPDATE') !== false && strpos($manualConfigUpdate2d4b, "trim((string) (\$row['username'] ?? '')) !== '' || (string) (\$row['status'] ?? '') === 'selled'") !== false && strpos($manualConfigUpdate2d4b, 'UPDATE manualsell SET contentrecord = :contentrecord WHERE id = :config_id') !== false && strpos($manualConfigUpdate2d4b, 'beginTransaction()') !== false && strpos($manualConfigUpdate2d4b, 'commit()') !== false && strpos($manualConfigUpdate2d4b, 'rollBack()') !== false && strpos($manualConfigUpdate2d4b, 'marzban_panel') === false);
check('2D4b manual config update: non-secret audit, no config text', $manualConfigUpdate2d4b !== '' && ($manualConfigUpdateAudit2d4b = between($manualConfigUpdate2d4b, 'logApiRequest(', 'admin_manual_config_update')) !== '' && strpos($manualConfigUpdateAudit2d4b, 'config_id') !== false && strpos($manualConfigUpdateAudit2d4b, 'actor_id') !== false && strpos($manualConfigUpdateAudit2d4b, 'content') === false);

// --- Phase 2D4b Task 5: frontend types + manual configs read hook ---
$types2d4b = src($root . '/app-src/src/lib/types.ts');
$queries2d4b = src($root . '/app-src/src/lib/queries.ts');
check('2D4b types: manual config list and mutation results', strpos($types2d4b, 'export interface AdminManualConfigItem {') !== false && strpos($types2d4b, 'export interface AdminManualConfigsData {') !== false && strpos($types2d4b, 'export interface AdminManualConfigAddResult {') !== false && strpos($types2d4b, 'export interface AdminManualConfigDeleteResult {') !== false && strpos($types2d4b, 'export interface AdminManualConfigUpdateResult {') !== false && strpos($types2d4b, 'contentrecord') === false);
check('2D4b queries: manual configs key and hook', strpos($queries2d4b, "adminManualConfigs: (panelName: string, page: number) => ['admin', 'manual-configs', panelName, page] as const") !== false && strpos($queries2d4b, 'export function useAdminManualConfigs(') !== false && strpos($queries2d4b, "action<AdminManualConfigsData>('admin_manual_configs_list'") !== false && strpos($queries2d4b, 'crypto.randomUUID') === false);

// --- Phase 2D4b Task 6: manual configs mutations ---
$actions2d4b = src($root . '/app-src/src/lib/admin-actions.ts');
check('2D4b admin-actions: three keyed manual-config mutations with guards', $actions2d4b !== '' && substr_count($actions2d4b, 'export async function adminManualConfigAdd(') === 1 && substr_count($actions2d4b, 'export async function adminManualConfigDelete(') === 1 && substr_count($actions2d4b, 'export async function adminManualConfigUpdate(') === 1 && strpos($actions2d4b, 'requirePanelName(panelName)') !== false && strpos($actions2d4b, 'requireProductCode(productCode)') !== false && strpos($actions2d4b, 'requireConfigsText(configs)') !== false && strpos($actions2d4b, 'requirePositiveInt(configId') !== false && strpos($actions2d4b, 'requireConfigContent(content)') !== false && strpos($actions2d4b, 'crypto.randomUUID') === false);
check('2D4b admin-actions: keyed mutations resolve stored keys', substr_count($actions2d4b, 'idempotency_key: resolveIdempotencyKey(idempotencyKey)') === 58 && substr_count($actions2d4b, 'return response.obj') === 103);

// --- Phase 2D4b Task 7: manual configs catalog section ---
$manualUi2d4b = src($root . '/app-src/src/components/admin/admin-manual-configs.tsx');
$adminScreen2d4b = src($root . '/app-src/src/screens/admin.tsx');
$i18n2d4b = src($root . '/app-src/src/lib/i18n.tsx');
check('2D4b manual configs UI: panel picker, rows and locked sold records', $manualUi2d4b !== '' && strpos($manualUi2d4b, 'data-testid="admin-manual-configs"') !== false && strpos($manualUi2d4b, 'data-testid="admin-manual-configs-panel"') !== false && strpos($manualUi2d4b, 'data-testid="admin-manual-config-row"') !== false && strpos($manualUi2d4b, 'data-testid="admin-manual-config-edit"') !== false && strpos($manualUi2d4b, 'data-testid="admin-manual-config-delete"') !== false && strpos($manualUi2d4b, 'const locked = item.sold') !== false);
check('2D4b manual configs UI: add form, keyed attempt reuse, error mapping, no raw key minting', $manualUi2d4b !== '' && strpos($manualUi2d4b, 'data-testid="admin-manual-config-product"') !== false && strpos($manualUi2d4b, 'data-testid="admin-manual-config-content"') !== false && strpos($manualUi2d4b, 'data-testid="admin-manual-config-add"') !== false && strpos($manualUi2d4b, 'useAdminManualConfigs(true,') !== false && strpos($manualUi2d4b, 'persistentIdempotencyKey(') !== false && strpos($manualUi2d4b, 'clearIdempotencyKey(') !== false && strpos($manualUi2d4b, "'conflict'") !== false && strpos($manualUi2d4b, "'not_found'") !== false && strpos($manualUi2d4b, 'crypto.randomUUID') === false && strpos($manualUi2d4b, 'newIdempotencyKey(') === false);
check('2D4b manual configs mounted in the Catalog tab after products', strpos($adminScreen2d4b, "import { AdminManualConfigs } from '../components/admin/admin-manual-configs'") !== false && strpos($adminScreen2d4b, '<AdminManualConfigs />') !== false && strpos($adminScreen2d4b, '<AdminProducts />') < strpos($adminScreen2d4b, '<AdminManualConfigs />') && strpos($adminScreen2d4b, '<AdminManualConfigs />') < strpos($adminScreen2d4b, '<AdminCategories />'));
$usedKeys2d4b = [];
if (preg_match_all("/'(admin\\.[A-Za-z0-9._]+)'/", $manualUi2d4b, $used2d4b)) { $usedKeys2d4b = array_values(array_unique($used2d4b[1])); }
$missingKeys2d4b = [];
foreach ($usedKeys2d4b as $usedKey2d4b) { if (substr_count($i18n2d4b, "'{$usedKey2d4b}'") !== 2) { $missingKeys2d4b[] = $usedKey2d4b; } }
check('2D4b manual configs i18n: every admin.* key exists in fa and en', $usedKeys2d4b !== [] && $missingKeys2d4b === []);

// --- Phase 2D4b Task 9: cross-cutting regression sweep ---
$phase2d4bHandlers = [
    'admin_manual_configs_list' => ['mini_admin_manual_configs_list', 'GET'],
    'admin_manual_config_add' => ['mini_admin_manual_config_add', 'POST'],
    'admin_manual_config_delete' => ['mini_admin_manual_config_delete', 'POST'],
    'admin_manual_config_update' => ['mini_admin_manual_config_update', 'POST'],
];
$phase2d4bPublic = between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];');
$phase2d4bDispatch = between($miniapp, 'match ($action) {', '};');
foreach ($phase2d4bHandlers as $phase2d4bAction => [$phase2d4bFn, $phase2d4bMethod]) {
    $phase2d4bSlice = fnSlice($miniapp, $phase2d4bFn);
    check("2D4b sweep: {$phase2d4bAction} dispatched once", substr_count($phase2d4bDispatch, "'{$phase2d4bAction}' =>") === 1);
    check("2D4b sweep: {$phase2d4bAction} not public", $phase2d4bPublic !== '' && strpos($phase2d4bPublic, $phase2d4bAction) === false);
    check("2D4b sweep: {$phase2d4bAction} method-first {$phase2d4bMethod}", $phase2d4bSlice !== '' && strpos($phase2d4bSlice, "if (\$method !== '{$phase2d4bMethod}')") !== false && strpos($phase2d4bSlice, "if (\$method !== '{$phase2d4bMethod}')") < strpos($phase2d4bSlice, 'mini_admin_context()'));
    check("2D4b sweep: {$phase2d4bAction} 403 not_admin then 402 fresh blocked", $phase2d4bSlice !== '' && strpos($phase2d4bSlice, "'msg' => 'not_admin'") !== false && strpos($phase2d4bSlice, "\$ctx['user']['User_Status']") !== false && strpos($phase2d4bSlice, 'http_response_code(403)') !== false && strpos($phase2d4bSlice, 'http_response_code(402)') !== false && strpos($phase2d4bSlice, 'http_response_code(403)') < strpos($phase2d4bSlice, 'http_response_code(402)'));
    check("2D4b sweep: {$phase2d4bAction} never reads client-supplied user_id", $phase2d4bSlice !== '' && strpos($phase2d4bSlice, "\$data['user_id']") === false);
}
$phase2d4bKeyedHandlers = [
    'admin_manual_config_add' => 'mini_admin_manual_config_add',
    'admin_manual_config_delete' => 'mini_admin_manual_config_delete',
    'admin_manual_config_update' => 'mini_admin_manual_config_update',
];
foreach ($phase2d4bKeyedHandlers as $phase2d4bKeyedAction => $phase2d4bKeyedFn) {
    $phase2d4bKeyedSlice = fnSlice($miniapp, $phase2d4bKeyedFn);
    $phase2d4bKeyPos = strpos($phase2d4bKeyedSlice, 'idempotency_key_required');
    $phase2d4bClaimPos = strpos($phase2d4bKeyedSlice, 'mini_idempotency_claim');
    check("2D4b sweep: {$phase2d4bKeyedAction} keyed 422-before-claim, single store, store-before-echo", $phase2d4bKeyedSlice !== '' && strpos($phase2d4bKeyedSlice, 'mini_idempotency_key($data)') !== false && $phase2d4bKeyPos !== false && $phase2d4bClaimPos !== false && $phase2d4bKeyPos < $phase2d4bClaimPos && strpos($phase2d4bKeyedSlice, 'http_response_code(422)') !== false && strpos($phase2d4bKeyedSlice, 'http_response_code(422)') < $phase2d4bClaimPos && substr_count($phase2d4bKeyedSlice, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($phase2d4bKeyedSlice) && strpos($phase2d4bKeyedSlice, "mini_idempotency_claim(\$pdo, \$actorId, '{$phase2d4bKeyedAction}', \$idemKey)") !== false);
}
$phase2d4bLockedWrites = [
    'mini_admin_manual_config_delete' => 'DELETE FROM manualsell',
    'mini_admin_manual_config_update' => 'UPDATE manualsell',
];
foreach ($phase2d4bLockedWrites as $phase2d4bLockedFn => $phase2d4bWrite) {
    $phase2d4bLockedSlice = fnSlice($miniapp, $phase2d4bLockedFn);
    check("2D4b sweep: {$phase2d4bLockedFn} locked sold guard before the write", $phase2d4bLockedSlice !== '' && strpos($phase2d4bLockedSlice, 'FOR UPDATE') !== false && strpos($phase2d4bLockedSlice, "(\$row['username'] ?? '')") !== false && strpos($phase2d4bLockedSlice, "(\$row['username'] ?? '')") < strpos($phase2d4bLockedSlice, $phase2d4bWrite));
}
$phase2d4bRegion = between($miniapp, 'function mini_admin_manual_configs_list', 'function mini_admin_panel_credential_fields');
$phase2d4bRegion = str_replace($p3aRegion, '', $phase2d4bRegion);
check('2D4b sweep: no legacy update() writer in Phase 2D4b handlers', $phase2d4bRegion !== '' && strpos($phase2d4bRegion, 'update("') === false && strpos($phase2d4bRegion, "update('") === false);
check('2D4b sweep: no SELECT * in Phase 2D4b handlers', $phase2d4bRegion !== '' && strpos($phase2d4bRegion, 'SELECT *') === false);
check('2D4b sweep: no generic settings/deposit writers or column discovery', $phase2d4bRegion !== '' && strpos($phase2d4bRegion, 'information_schema') === false && strpos($phase2d4bRegion, 'setShopSettingValue(') === false && strpos($phase2d4bRegion, 'admin_deposit_group_save(') === false);
check('2D4b sweep: no credential columns referenced in Phase 2D4b handlers', $phase2d4bRegion !== '' && strpos($phase2d4bRegion, 'webhook_secret') === false && strpos($phase2d4bRegion, 'oidc_client_secret') === false && strpos($phase2d4bRegion, 'oidc_client_id') === false && strpos($phase2d4bRegion, 'password_panel') === false && strpos($phase2d4bRegion, 'url_panel') === false && strpos($phase2d4bRegion, 'bot_token') === false && strpos($phase2d4bRegion, 'walletaddress') === false);
check('2D4b sweep: no direct Telegram send literal in Phase 2D4b handlers', $phase2d4bRegion !== '' && strpos($phase2d4bRegion, 'sendmessage(') === false && strpos($phase2d4bRegion, 'telegram(') === false);
check('2D4b sweep: no raw $_GET in handlers', $phase2d4bRegion !== '' && strpos($phase2d4bRegion, '$_GET') === false);
foreach (['mini_admin_manual_config_delete', 'mini_admin_manual_config_update'] as $phase2d4bAuditFn) {
    $phase2d4bAudit = between(fnSlice($miniapp, $phase2d4bAuditFn), 'logApiRequest(', $phase2d4bAuditFn === 'mini_admin_manual_config_delete' ? 'admin_manual_config_delete' : 'admin_manual_config_update');
    check("2D4b sweep: {$phase2d4bAuditFn} audit has ids only", $phase2d4bAudit !== '' && strpos($phase2d4bAudit, 'config_id') !== false && strpos($phase2d4bAudit, 'actor_id') !== false && strpos($phase2d4bAudit, 'content') === false);
}
$browserSrc2d4b = src($root . '/tests/browser_mode_regression.php');
$authedLine2d4b = between($browserSrc2d4b, '$authedActions = [', '];');
foreach (['admin_manual_configs_list', 'admin_manual_config_add', 'admin_manual_config_delete', 'admin_manual_config_update'] as $phase2d4bBrowserAction) {
    check("2D4b browser authed: {$phase2d4bBrowserAction}", strpos($authedLine2d4b, "'{$phase2d4bBrowserAction}'") !== false);
}
check('2D4b browser count labels refreshed to 103 authed / 110 token-less', strpos($browserSrc2d4b, '7 public -> 200, 145 authed -> 403') !== false && strpos($browserSrc2d4b, 'all 145 authed actions') !== false && strpos($browserSrc2d4b, 'all 152 token-less -> 403') !== false && strpos($browserSrc2d4b, 'all 152 actions') !== false && preg_match_all("/'[A-Za-z0-9_]+'/", $authedLine2d4b) === 145);

// --- Phase 2D4c Task 1: manual order meta read ---
$manualOrderMeta2d4c = fnSlice($miniapp, 'mini_admin_manual_order_meta');
checkAdminGate($miniapp, 'mini_admin_manual_order_meta', 'GET');
check('2D4c manual order meta: explicit panel and product pickers', $manualOrderMeta2d4c !== '' && strpos($manualOrderMeta2d4c, 'SELECT name_panel, code_panel, status, type FROM marzban_panel ORDER BY display_order, id') !== false && strpos($manualOrderMeta2d4c, "SELECT id, code_product, name_product, price_product, Volume_constraint, Service_time FROM product WHERE Location = :panel_name OR Location = '/all' ORDER BY display_order, id") !== false && strpos($manualOrderMeta2d4c, 'SELECT *') === false);
check('2D4c manual order meta: target user summary without secrets', $manualOrderMeta2d4c !== '' && strpos($manualOrderMeta2d4c, 'SELECT id, username, Balance, agent, maxbuyagent, pricediscount FROM user WHERE id = :target_user_id LIMIT 1') !== false && strpos($manualOrderMeta2d4c, "'balance' =>") !== false && strpos($manualOrderMeta2d4c, 'token') === false && strpos($manualOrderMeta2d4c, 'password') === false);
check('2D4c manual order meta: server price and payable check', $manualOrderMeta2d4c !== '' && strpos($manualOrderMeta2d4c, 'admin_order_price($userRow, $productRow)') !== false && strpos($manualOrderMeta2d4c, "'price' => \$price") !== false && strpos($manualOrderMeta2d4c, "'can_pay' => \$canPay") !== false && strpos($manualOrderMeta2d4c, 'maxbuyagent') !== false);
check('2D4c manual order meta: unkeyed read', $manualOrderMeta2d4c !== '' && strpos($manualOrderMeta2d4c, 'mini_idempotency') === false && strpos($manualOrderMeta2d4c, 'logApiRequest') === false);

// --- Phase 2D4c Task 2: manual order create ---
$manualOrderCreate2d4c = fnSlice($miniapp, 'mini_admin_manual_order_create');
checkAdminGate($miniapp, 'mini_admin_manual_order_create', 'POST');
check('2D4c manual order create: keyed 422-before-claim, single store, store-before-echo, actor from context', $manualOrderCreate2d4c !== '' && strpos($manualOrderCreate2d4c, 'mini_idempotency_key($data)') !== false && strpos($manualOrderCreate2d4c, 'idempotency_key_required') !== false && strpos($manualOrderCreate2d4c, 'idempotency_key_required') < strpos($manualOrderCreate2d4c, 'mini_idempotency_claim($pdo,') && strpos($manualOrderCreate2d4c, "mini_idempotency_claim(\$pdo, \$actorId, 'admin_manual_order_create', \$idemKey)") !== false && substr_count($manualOrderCreate2d4c, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($manualOrderCreate2d4c) && strpos($manualOrderCreate2d4c, "\$actorId = (string) (\$ctx['user']['id'] ?? '')") !== false);
check('2D4c manual order create: server-owned price and catalog rows', $manualOrderCreate2d4c !== '' && strpos($manualOrderCreate2d4c, "mini_scalar_int(\$data, 'expected_price', -1)") !== false && strpos($manualOrderCreate2d4c, 'admin_order_price($owner, $product)') !== false && strpos($manualOrderCreate2d4c, 'admin_order_price($lockedOwner, $product)') !== false && substr_count($manualOrderCreate2d4c, '$orderPrice !== $expectedPrice') === 2 && strpos($manualOrderCreate2d4c, "\$data['price']") === false);
check('2D4c manual order create: one transaction around charge, invoice and panel', $manualOrderCreate2d4c !== '' && strpos($manualOrderCreate2d4c, 'beginTransaction()') !== false && strpos($manualOrderCreate2d4c, 'SELECT id, username, Balance, agent, maxbuyagent, pricediscount FROM user WHERE id = :target_user_id FOR UPDATE') !== false && strpos($manualOrderCreate2d4c, 'deductBalance($lockedOwner, $orderPrice)') !== false && strpos($manualOrderCreate2d4c, 'log_balance_change(') !== false && strpos($manualOrderCreate2d4c, 'INSERT INTO invoice (id_user, id_invoice, username, time_sell, Service_location, name_product, price_product, Volume, Service_time, Status, note, notifctions)') !== false && strpos($manualOrderCreate2d4c, 'createUser($panelName, $productCode, $username, $datac)') !== false && strpos($manualOrderCreate2d4c, 'beginTransaction()') < strpos($manualOrderCreate2d4c, 'createUser(') && strpos($manualOrderCreate2d4c, 'createUser(') < strpos($manualOrderCreate2d4c, 'commit()') && strpos($manualOrderCreate2d4c, 'commit()') < strpos($manualOrderCreate2d4c, 'mini_idempotency_store($pdo,'));
check('2D4c manual order create: panel failure rolls back with no refund path', $manualOrderCreate2d4c !== '' && strpos($manualOrderCreate2d4c, 'rollBack()') !== false && strpos($manualOrderCreate2d4c, "'panel_failed'") !== false && strpos($manualOrderCreate2d4c, "error_log('admin_manual_order_create: panel create failed')") !== false && strpos($manualOrderCreate2d4c, 'addBalance(') === false && strpos($manualOrderCreate2d4c, '$e->getMessage()') === false);
check('2D4c manual order create: duplicate and existing identities refused', $manualOrderCreate2d4c !== '' && strpos($manualOrderCreate2d4c, 'SELECT 1 FROM invoice WHERE BINARY username = :username LIMIT 1') !== false && strpos($manualOrderCreate2d4c, "'username_exists'") !== false && strpos($manualOrderCreate2d4c, 'DataUser($panelName, $username)') !== false && strpos($manualOrderCreate2d4c, "'panel_user_exists'") !== false && strpos($manualOrderCreate2d4c, "FROM manualsell WHERE codepanel = :codepanel AND status = 'active' AND codeproduct = :codeproduct") !== false && strpos($manualOrderCreate2d4c, "'no_inventory'") !== false);
check('2D4c manual order create: username normalized, panel identity and stock verified, audit best-effort', $manualOrderCreate2d4c !== '' && strpos($manualOrderCreate2d4c, "preg_match('/^[a-z0-9_]{3,32}$/', \$username)") !== false && strpos($manualOrderCreate2d4c, "strcasecmp(trim((string) (\$DataUserOut['username'] ?? '')), \$username)") !== false && strpos($manualOrderCreate2d4c, "SELECT COUNT(*) FROM manualsell WHERE codepanel = :codepanel AND codeproduct = :codeproduct AND username = :username AND status = 'selled'") !== false && strpos($manualOrderCreate2d4c, "error_log('admin_manual_order_create: audit failed')") !== false);
check('2D4c manual order create: non-secret audit and best-effort notifications', $manualOrderCreate2d4c !== '' && ($manualOrderAudit2d4c = between($manualOrderCreate2d4c, 'logApiRequest(', 'admin_manual_order_create')) !== '' && strpos($manualOrderAudit2d4c, 'target_user_id') !== false && strpos($manualOrderAudit2d4c, 'charged') !== false && strpos($manualOrderAudit2d4c, 'actor_id') !== false && strpos($manualOrderAudit2d4c, 'id_invoice') === false && strpos($manualOrderAudit2d4c, 'username') === false && strpos($manualOrderAudit2d4c, 'token') === false && strpos($manualOrderCreate2d4c, 'sendMessageService(') !== false && strpos($manualOrderCreate2d4c, 'sendReport(') !== false);

// --- Phase 2D4c Task 3: frontend types + manual order meta hook ---
$types2d4c = src($root . '/app-src/src/lib/types.ts');
$queries2d4c = src($root . '/app-src/src/lib/queries.ts');
$manualOrderTypes2d4c = between($types2d4c, 'export interface AdminManualOrderUser {', 'export type AdminUserTransferTableKey');
check('2D4c types: manual order meta and result', $manualOrderTypes2d4c !== false && strpos($manualOrderTypes2d4c, 'export interface AdminManualOrderPanel {') !== false && strpos($manualOrderTypes2d4c, 'export interface AdminManualOrderProduct {') !== false && strpos($manualOrderTypes2d4c, 'export interface AdminManualOrderMeta {') !== false && strpos($manualOrderTypes2d4c, 'export interface AdminManualOrderResult {') !== false && strpos($manualOrderTypes2d4c, 'token') === false && strpos($manualOrderTypes2d4c, 'password') === false);
check('2D4c queries: manual order meta key and hook', strpos($queries2d4c, "adminManualOrderMeta: (targetUserId: number, panelName: string, productId: number) => ['admin', 'manual-order-meta', targetUserId, panelName, productId] as const") !== false && strpos($queries2d4c, 'export function useAdminManualOrderMeta(') !== false && strpos($queries2d4c, "action<AdminManualOrderMeta>('admin_manual_order_meta'") !== false && strpos($queries2d4c, 'crypto.randomUUID') === false);

// --- Phase 2D4c Task 4: manual order create mutation ---
$actions2d4c = src($root . '/app-src/src/lib/admin-actions.ts');
check('2D4c admin-actions: one keyed manual-order create with guards', $actions2d4c !== '' && substr_count($actions2d4c, 'export async function adminManualOrderCreate(') === 1 && strpos($actions2d4c, 'requireTargetUserId(payload.target_user_id)') !== false && strpos($actions2d4c, 'requirePositiveInt(payload.product_id') !== false && strpos($actions2d4c, 'requireServiceUsername(payload.username)') !== false && strpos($actions2d4c, 'requireOrderMode(payload.mode)') !== false && strpos($actions2d4c, 'requireNonNegativeInt(payload.expected_price') !== false && strpos($actions2d4c, 'crypto.randomUUID') === false);
check('2D4c admin-actions: counts and stored key', substr_count($actions2d4c, 'idempotency_key: resolveIdempotencyKey(idempotencyKey)') === 58 && substr_count($actions2d4c, 'return response.obj') === 103);

// --- Phase 2D4c Task 5: manual order orders-tab section ---
$manualOrderUi2d4c = src($root . '/app-src/src/components/admin/admin-manual-order.tsx');
$adminScreen2d4c = src($root . '/app-src/src/screens/admin.tsx');
$i18n2d4c = src($root . '/app-src/src/lib/i18n.tsx');
check('2D4c manual order UI: form fields, summary and confirm surface', $manualOrderUi2d4c !== '' && strpos($manualOrderUi2d4c, 'data-testid="admin-manual-order"') !== false && strpos($manualOrderUi2d4c, 'data-testid="admin-manual-order-user"') !== false && strpos($manualOrderUi2d4c, 'data-testid="admin-manual-order-panel"') !== false && strpos($manualOrderUi2d4c, 'data-testid="admin-manual-order-product"') !== false && strpos($manualOrderUi2d4c, 'data-testid="admin-manual-order-username"') !== false && strpos($manualOrderUi2d4c, 'data-testid="admin-manual-order-mode-pay"') !== false && strpos($manualOrderUi2d4c, 'data-testid="admin-manual-order-mode-free"') !== false && strpos($manualOrderUi2d4c, 'data-testid="admin-manual-order-note"') !== false && strpos($manualOrderUi2d4c, 'data-testid="admin-manual-order-summary"') !== false && strpos($manualOrderUi2d4c, 'data-testid="admin-manual-order-create"') !== false);
check('2D4c manual order UI: keyed attempt reuse, error mapping, no raw key minting', $manualOrderUi2d4c !== '' && strpos($manualOrderUi2d4c, 'useAdminManualOrderMeta(') !== false && strpos($manualOrderUi2d4c, 'persistentIdempotencyKey(') !== false && strpos($manualOrderUi2d4c, 'clearIdempotencyKey(') !== false && strpos($manualOrderUi2d4c, "'insufficient_balance'") !== false && strpos($manualOrderUi2d4c, "'price_changed'") !== false && strpos($manualOrderUi2d4c, "'panel_user_exists'") !== false && strpos($manualOrderUi2d4c, 'crypto.randomUUID') === false && strpos($manualOrderUi2d4c, 'newIdempotencyKey(') === false);
check('2D4c manual order mounted in the Orders tab before services', strpos($adminScreen2d4c, "import { AdminManualOrder } from '../components/admin/admin-manual-order'") !== false && strpos($adminScreen2d4c, '<AdminManualOrder />') !== false && strpos($adminScreen2d4c, '<AdminManualOrder />') < strpos($adminScreen2d4c, '<AdminServices />'));
$usedKeys2d4c = [];
if (preg_match_all("/'(admin\\.[A-Za-z0-9._]+)'/", $manualOrderUi2d4c, $used2d4c)) { $usedKeys2d4c = array_values(array_unique($used2d4c[1])); }
$missingKeys2d4c = [];
foreach ($usedKeys2d4c as $usedKey2d4c) { if (substr_count($i18n2d4c, "'{$usedKey2d4c}'") !== 2) { $missingKeys2d4c[] = $usedKey2d4c; } }
check('2D4c manual order i18n: every admin.* key exists in fa and en', $usedKeys2d4c !== [] && $missingKeys2d4c === []);

// --- Phase 2D4c Task 7: cross-cutting regression sweep ---
$phase2d4cHandlers = [
    'admin_manual_order_meta' => ['mini_admin_manual_order_meta', 'GET'],
    'admin_manual_order_create' => ['mini_admin_manual_order_create', 'POST'],
];
$phase2d4cPublic = between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];');
$phase2d4cDispatch = between($miniapp, 'match ($action) {', '};');
foreach ($phase2d4cHandlers as $phase2d4cAction => [$phase2d4cFn, $phase2d4cMethod]) {
    $phase2d4cSlice = fnSlice($miniapp, $phase2d4cFn);
    check("2D4c sweep: {$phase2d4cAction} dispatched once", substr_count($phase2d4cDispatch, "'{$phase2d4cAction}' =>") === 1);
    check("2D4c sweep: {$phase2d4cAction} not public", $phase2d4cPublic !== '' && strpos($phase2d4cPublic, $phase2d4cAction) === false);
    check("2D4c sweep: {$phase2d4cAction} method-first {$phase2d4cMethod}", $phase2d4cSlice !== '' && strpos($phase2d4cSlice, "if (\$method !== '{$phase2d4cMethod}')") !== false && strpos($phase2d4cSlice, "if (\$method !== '{$phase2d4cMethod}')") < strpos($phase2d4cSlice, 'mini_admin_context()'));
    check("2D4c sweep: {$phase2d4cAction} 403 not_admin then 402 fresh blocked", $phase2d4cSlice !== '' && strpos($phase2d4cSlice, "'msg' => 'not_admin'") !== false && strpos($phase2d4cSlice, "\$ctx['user']['User_Status']") !== false && strpos($phase2d4cSlice, 'http_response_code(403)') !== false && strpos($phase2d4cSlice, 'http_response_code(402)') !== false && strpos($phase2d4cSlice, 'http_response_code(403)') < strpos($phase2d4cSlice, 'http_response_code(402)'));
    check("2D4c sweep: {$phase2d4cAction} never reads client-supplied user_id", $phase2d4cSlice !== '' && strpos($phase2d4cSlice, "\$data['user_id']") === false);
}
$phase2d4cCreate = fnSlice($miniapp, 'mini_admin_manual_order_create');
$phase2d4cKeyPos = strpos($phase2d4cCreate, 'idempotency_key_required');
$phase2d4cClaimPos = strpos($phase2d4cCreate, 'mini_idempotency_claim');
check('2D4c sweep: create keyed 422-before-claim, single store, store-before-echo', $phase2d4cCreate !== '' && strpos($phase2d4cCreate, 'mini_idempotency_key($data)') !== false && $phase2d4cKeyPos !== false && $phase2d4cClaimPos !== false && $phase2d4cKeyPos < $phase2d4cClaimPos && substr_count($phase2d4cCreate, 'mini_idempotency_store($pdo,') === 1 && stores_before_echo($phase2d4cCreate));
check('2D4c sweep: money moves only under the row lock and rolls back', $phase2d4cCreate !== '' && strpos($phase2d4cCreate, 'FOR UPDATE') !== false && strpos($phase2d4cCreate, 'beginTransaction()') !== false && strpos($phase2d4cCreate, 'commit()') !== false && strpos($phase2d4cCreate, 'deductBalance(') !== false && substr_count($phase2d4cCreate, 'addBalance(') === 0 && strpos($phase2d4cCreate, 'FOR UPDATE') < strpos($phase2d4cCreate, 'deductBalance(') && strpos($phase2d4cCreate, 'deductBalance(') < strpos($phase2d4cCreate, 'createUser(') && strpos($phase2d4cCreate, 'createUser(') < strpos($phase2d4cCreate, 'commit()'));
$phase2d4cRegion = between($miniapp, 'function mini_admin_manual_order_meta', 'function mini_admin_panel_credential_fields');
$phase2d4cRegion = str_replace($p3aRegion, '', $phase2d4cRegion);
check('2D4c sweep: no legacy update() writer in Phase 2D4c handlers', $phase2d4cRegion !== '' && strpos($phase2d4cRegion, 'update("') === false && strpos($phase2d4cRegion, "update('") === false);
check('2D4c sweep: no SELECT * in Phase 2D4c handlers', $phase2d4cRegion !== '' && strpos($phase2d4cRegion, 'SELECT *') === false);
check('2D4c sweep: no generic settings/deposit writers or column discovery', $phase2d4cRegion !== '' && strpos($phase2d4cRegion, 'information_schema') === false && strpos($phase2d4cRegion, 'setShopSettingValue(') === false && strpos($phase2d4cRegion, 'admin_deposit_group_save(') === false);
check('2D4c sweep: no credential columns referenced in Phase 2D4c handlers', $phase2d4cRegion !== '' && strpos($phase2d4cRegion, 'webhook_secret') === false && strpos($phase2d4cRegion, 'oidc_client_secret') === false && strpos($phase2d4cRegion, 'oidc_client_id') === false && strpos($phase2d4cRegion, 'password_panel') === false && strpos($phase2d4cRegion, 'url_panel') === false && strpos($phase2d4cRegion, 'bot_token') === false && strpos($phase2d4cRegion, 'walletaddress') === false);
check('2D4c sweep: buyer delivery only through shared helpers', $phase2d4cRegion !== '' && strpos($phase2d4cRegion, 'sendMessageService(') !== false && strpos($phase2d4cRegion, 'sendmessage(') === false && strpos($phase2d4cRegion, 'telegram(') === false);
check('2D4c sweep: no raw $_GET in handlers', $phase2d4cRegion !== '' && strpos($phase2d4cRegion, '$_GET') === false);
$phase2d4cAudit = between($phase2d4cCreate, 'logApiRequest(', 'admin_manual_order_create');
check('2D4c sweep: create audit has ids and amount only', $phase2d4cAudit !== '' && strpos($phase2d4cAudit, 'target_user_id') !== false && strpos($phase2d4cAudit, 'charged') !== false && strpos($phase2d4cAudit, 'actor_id') !== false && strpos($phase2d4cAudit, 'id_invoice') === false && strpos($phase2d4cAudit, 'username') === false);
$browserSrc2d4c = src($root . '/tests/browser_mode_regression.php');
$authedLine2d4c = between($browserSrc2d4c, '$authedActions = [', '];');
foreach (['admin_manual_order_meta', 'admin_manual_order_create'] as $phase2d4cBrowserAction) {
    check("2D4c browser authed: {$phase2d4cBrowserAction}", strpos($authedLine2d4c, "'{$phase2d4cBrowserAction}'") !== false);
}
check('2D4c browser count labels refreshed to 103 authed / 110 token-less', strpos($browserSrc2d4c, '7 public -> 200, 145 authed -> 403') !== false && strpos($browserSrc2d4c, 'all 145 authed actions') !== false && strpos($browserSrc2d4c, 'all 152 token-less -> 403') !== false && strpos($browserSrc2d4c, 'all 152 actions') !== false && preg_match_all("/'[A-Za-z0-9_]+'/", $authedLine2d4c) === 145);

// --- Phase 2D5 Task 1: account transfer preview read ---
$transferPreview2d5 = fnSlice($miniapp, 'mini_admin_user_transfer_preview');
$transferState2d5 = fnSlice($miniapp, 'mini_admin_transfer_state');
$transferCount2d5 = fnSlice($miniapp, 'mini_admin_transfer_count');
$transferMove2d5 = fnSlice($miniapp, 'mini_admin_transfer_move');
$transferRefs2d5 = fnSlice($miniapp, 'mini_admin_transfer_refs');
$transferSpecial2d5 = fnSlice($miniapp, 'mini_admin_transfer_special_refs');
$transferBlockers2d5 = fnSlice($miniapp, 'mini_admin_transfer_blockers');
$transferPlan2d5 = fnSlice($miniapp, 'mini_admin_transfer_plan_hash');
checkAdminGate($miniapp, 'mini_admin_user_transfer_preview', 'GET');
$getParser2d5 = between($miniapp, '$data = array(', '} elseif ($method == "POST")');
check('2D5 transfer preview: GET parser exposes from/to ids as sanitized strings',
    strpos($getParser2d5, "'from_user_id' => isset(\$_GET['from_user_id']) && is_string(\$_GET['from_user_id']) ? \$_GET['from_user_id'] : ''") !== false
    && strpos($getParser2d5, "'to_user_id' => isset(\$_GET['to_user_id']) && is_string(\$_GET['to_user_id']) ? \$_GET['to_user_id'] : ''") !== false
    && strpos($getParser2d5, "'target_user_id'") < strpos($getParser2d5, "'from_user_id'"));
check('2D5 transfer state: explicit user columns, shared blockers and plan hash, no raw rows',
    $transferState2d5 !== ''
    && substr_count($transferState2d5, 'SELECT id, username, Balance, agent, User_Status, register, affiliatescount, checkstatus, pricediscount, maxbuyagent FROM user WHERE id = :id LIMIT 1') === 2
    && strpos($transferState2d5, 'mini_admin_transfer_blockers($pdo, $fromRow, $toRow, $counts)') !== false
    && strpos($transferState2d5, 'mini_admin_transfer_plan_hash($fromRow, $toRow, $counts)') !== false
    && strpos($transferState2d5, 'SELECT *') === false);
check('2D5 transfer refs: frozen literal allow-list, specials are count-only',
    $transferRefs2d5 !== '' && $transferSpecial2d5 !== ''
    && strpos($transferRefs2d5, "'payment_report' => ['Payment_report', 'id_user']") !== false
    && strpos($transferRefs2d5, "'invoice' => ['invoice', 'id_user']") !== false
    && strpos($transferRefs2d5, "'support_message' => ['support_message', 'iduser']") !== false
    && strpos($transferRefs2d5, "'balance_log' => ['BalanceLog', 'id_user']") !== false
    && strpos($transferSpecial2d5, "'botsaz' => ['botsaz', 'id_user']") !== false
    && strpos($transferSpecial2d5, "'message_rule_sent' => ['message_rule_sent', 'id_user']") !== false
    && strpos($transferSpecial2d5, "'user_action_stats' => ['user_action_stats', 'id_user']") !== false
    && strpos($transferSpecial2d5, "'reagent_report' => ['reagent_report', 'user_id']") !== false);
check('2D5 transfer count/move: keyed allow-list lookup, bound values, no request-derived identifier',
    $transferCount2d5 !== '' && $transferMove2d5 !== ''
    && strpos($transferCount2d5, '$refs = mini_admin_transfer_refs() + mini_admin_transfer_special_refs();') !== false
    && strpos($transferCount2d5, 'SELECT COUNT(*) FROM `{$table}` WHERE `{$column}` = :user_id') !== false
    && strpos($transferMove2d5, '$refs = mini_admin_transfer_refs();') !== false
    && strpos($transferMove2d5, 'SET `{$column}` = :to_id WHERE `{$column}` = :from_id') !== false
    && strpos($transferMove2d5, 'mini_admin_transfer_special_refs') === false
    && strpos($transferCount2d5, '$data') === false && strpos($transferMove2d5, '$data') === false);
$blockerCodes2d5 = ['same_user', 'source_agent', 'source_referrals', 'admin_account', 'source_busy', 'target_busy', 'botsaz_conflict', 'reagent_conflict', 'target_id_too_long', 'target_id_exceeds_bigint', 'balance_overflow', 'source_reserved'];
$missingBlockers2d5 = [];
foreach ($blockerCodes2d5 as $blockerCode2d5) { if (strpos($transferBlockers2d5, "'{$blockerCode2d5}'") === false) { $missingBlockers2d5[] = $blockerCode2d5; } }
check('2D5 transfer blockers: every stable code is derived', $transferBlockers2d5 !== '' && $missingBlockers2d5 === []);
$transferWarnings2d5 = fnSlice($miniapp, 'mini_admin_transfer_warnings');
$warningCodes2d5 = ['source_balance_nonzero', 'source_blocked', 'target_blocked', 'profile_discarded', 'shared_panel_username', 'botsaz_moved'];
$missingWarnings2d5 = [];
foreach ($warningCodes2d5 as $warningCode2d5) { if (strpos($transferWarnings2d5, "'{$warningCode2d5}'") === false) { $missingWarnings2d5[] = $warningCode2d5; } }
check('2D5 transfer warnings: every stable code is derived', $transferWarnings2d5 !== '' && $missingWarnings2d5 === []);
check('2D5 transfer plan: versioned canonical sha256 of both rows and counts',
    $transferPlan2d5 !== '' && strpos($transferPlan2d5, "'2d5-v1'") !== false
    && strpos($transferPlan2d5, "hash('sha256'") !== false && strpos($transferPlan2d5, 'json_encode') !== false);
check('2D5 transfer preview: exact DTO keys, blocker gate, read-only',
    $transferPreview2d5 !== ''
    && strpos($transferPreview2d5, "preg_match('/^[1-9]\\d{0,99}$/', \$fromId)") !== false
    && strpos($transferPreview2d5, "preg_match('/^[1-9]\\d{0,99}$/', \$toId)") !== false
    && strpos($transferPreview2d5, "'from' => \$state['from']") !== false
    && strpos($transferPreview2d5, "'to' => \$state['to']") !== false
    && strpos($transferPreview2d5, "'counts' => \$state['counts']") !== false
    && strpos($transferPreview2d5, "'blockers' => \$state['blockers']") !== false
    && strpos($transferPreview2d5, "'warnings' => \$state['warnings']") !== false
    && strpos($transferPreview2d5, "'plan' => \$state['plan']") !== false
    && strpos($transferPreview2d5, "'can_transfer' => \$state['blockers'] === []") !== false
    && strpos($transferPreview2d5, 'intval(') === false
    && strpos($transferPreview2d5, 'beginTransaction') === false
    && strpos($transferPreview2d5, 'mini_idempotency') === false
    && strpos($transferPreview2d5, 'DataUser(') === false
    && strpos($transferPreview2d5, 'createUser(') === false);

// --- Phase 2D5 Task 2: account transfer write ---
$transferWrite2d5 = fnSlice($miniapp, 'mini_admin_user_transfer');
checkAdminGate($miniapp, 'mini_admin_user_transfer', 'POST');
check('2D5 transfer write: keyed 422-before-claim, single store, store-before-echo, actor from context',
    $transferWrite2d5 !== ''
    && strpos($transferWrite2d5, 'mini_idempotency_key($data)') !== false
    && strpos($transferWrite2d5, 'idempotency_key_required') !== false
    && strpos($transferWrite2d5, 'idempotency_key_required') < strpos($transferWrite2d5, 'mini_idempotency_claim($pdo,')
    && strpos($transferWrite2d5, "mini_idempotency_claim(\$pdo, \$actorId, 'admin_user_transfer', \$idemKey)") !== false
    && substr_count($transferWrite2d5, 'mini_idempotency_store($pdo,') === 1
    && stores_before_echo($transferWrite2d5)
    && strpos($transferWrite2d5, "\$actorId = (string) (\$ctx['user']['id'] ?? '')") !== false
    && strpos($transferWrite2d5, "\$data['user_id']") === false);
check('2D5 transfer write: digits-only ids, typed source confirm, 64-hex plan token',
    $transferWrite2d5 !== ''
    && strpos($transferWrite2d5, "preg_match('/^[1-9]\\d{0,99}$/', \$fromId)") !== false
    && strpos($transferWrite2d5, "preg_match('/^[1-9]\\d{0,99}$/', \$toId)") !== false
    && strpos($transferWrite2d5, '$confirmId !== $fromId') !== false
    && strpos($transferWrite2d5, "preg_match('/^[a-f0-9]{64}$/', \$expectedPlan)") !== false
    && strpos($transferWrite2d5, "mini_scalar_str(\$data, 'expected_plan')") !== false
    && strpos($transferWrite2d5, "if (\$state === null)") !== false
    && strpos($transferWrite2d5, "'transfer_blocked'") !== false
    && strpos($transferWrite2d5, "'state_changed'") !== false);
check('2D5 transfer write: both rows locked in deterministic order before any move',
    $transferWrite2d5 !== ''
    && strpos($transferWrite2d5, '$lockIds = [$fromId, $toId];') !== false
    && strpos($transferWrite2d5, 'sort($lockIds, SORT_STRING);') !== false
    && strpos($transferWrite2d5, 'SELECT id FROM user WHERE id = :id FOR UPDATE') !== false
    && strpos($transferWrite2d5, 'FOR UPDATE') < strpos($transferWrite2d5, 'mini_admin_transfer_move('));
check('2D5 transfer write: plan and blockers re-checked under the locks and rolled back',
    $transferWrite2d5 !== ''
    && strpos($transferWrite2d5, '$locked = mini_admin_transfer_state($pdo, $fromId, $toId);') !== false
    && strpos($transferWrite2d5, "hash_equals(\$locked['plan'], \$expectedPlan)") !== false
    && strpos($transferWrite2d5, "\$locked['blockers'] !== []") !== false
    && strpos($transferWrite2d5, 'rollBack()') !== false
    && strpos($transferWrite2d5, 'inTransaction()') !== false);
check('2D5 transfer write: specials use collision-aware explicit SQL',
    $transferWrite2d5 !== ''
    && strpos($transferWrite2d5, 'UPDATE botsaz SET id_user = :to_id WHERE id_user = :from_id') !== false
    && strpos($transferWrite2d5, 'INSERT IGNORE INTO message_rule_sent (rule_id, id_user, sent_at) SELECT rule_id, :to_id, sent_at FROM message_rule_sent WHERE id_user = :from_id') !== false
    && strpos($transferWrite2d5, 'DELETE FROM message_rule_sent WHERE id_user = :from_id') !== false
    && strpos($transferWrite2d5, 'ON DUPLICATE KEY UPDATE counter = user_action_stats.counter + VALUES(counter)') !== false
    && strpos($transferWrite2d5, "label = COALESCE(NULLIF(user_action_stats.label, ''), VALUES(label))") !== false
    && strpos($transferWrite2d5, 'last_used = COALESCE(user_action_stats.last_used, VALUES(last_used))') !== false
    && strpos($transferWrite2d5, 'DELETE FROM user_action_stats WHERE id_user = :from_id') !== false
    && strpos($transferWrite2d5, 'UPDATE reagent_report SET user_id = :to_id WHERE user_id = :from_id') !== false);
check('2D5 transfer write: conserved balance, logged merge, source deleted last, single commit',
    $transferWrite2d5 !== ''
    && strpos($transferWrite2d5, '$balanceAfter = $toBefore + $balanceMoved;') !== false
    && strpos($transferWrite2d5, 'UPDATE user SET Balance = :balance WHERE id = :to_id') !== false
    && strpos($transferWrite2d5, 'log_balance_change($toId, $balanceMoved, $toBefore, $balanceAfter') !== false
    && strpos($transferWrite2d5, 'if ($balanceMoved !== 0)') !== false
    && strpos($transferWrite2d5, 'strlen($fromId) <= 80 ? $fromId :') !== false
    && strpos($transferWrite2d5, '$responseJson = json_encode') < strpos($transferWrite2d5, '$pdo->commit()')
    && strpos($transferWrite2d5, 'rowCount() === 1') !== false
    && strpos($transferWrite2d5, 'DELETE FROM user WHERE id = :from_id') !== false
    && strpos($transferWrite2d5, 'DELETE FROM user WHERE id = :from_id') > strpos($transferWrite2d5, 'mini_admin_transfer_move(')
    && strpos($transferWrite2d5, 'DELETE FROM user WHERE id = :from_id') < strpos($transferWrite2d5, 'commit()')
    && substr_count($transferWrite2d5, 'commit()') === 1
    && strpos($transferWrite2d5, "clearSelectCache('user')") !== false
    && strpos($transferWrite2d5, "clearSelectCache('user')") > strpos($transferWrite2d5, 'commit()'));
check('2D5 transfer write: moved record over the 13 frozen keys with per-table sources',
    $transferWrite2d5 !== ''
    && strpos($transferWrite2d5, '$moved = array_fill_keys(array_keys(mini_admin_transfer_refs() + mini_admin_transfer_special_refs()), 0);') !== false
    && strpos($transferWrite2d5, '$moved[$refKey] = mini_admin_transfer_move($pdo, (string) $refKey, $fromId, $toId);') !== false
    && strpos($transferWrite2d5, "\$moved['botsaz'] = \$stmt->rowCount();") !== false
    && strpos($transferWrite2d5, "\$moved['message_rule_sent'] = \$stmt->rowCount();") !== false
    && strpos($transferWrite2d5, "\$moved['user_action_stats'] = \$stmt->rowCount();") !== false
    && strpos($transferWrite2d5, "\$moved['reagent_report'] = \$stmt->rowCount();") !== false
    && strpos($transferWrite2d5, "'moved' => \$moved") !== false
    && strpos($transferWrite2d5, "'moved_rows' => array_sum(\$moved)") !== false
    && strpos($transferWrite2d5, 'mini_admin_transfer_move(') < strpos($transferWrite2d5, 'log_balance_change('));
check('2D5 transfer write: no panel call, no notification, no balance helper, no update()',
    $transferWrite2d5 !== ''
    && strpos($transferWrite2d5, 'DataUser(') === false && strpos($transferWrite2d5, 'createUser(') === false && strpos($transferWrite2d5, 'RemoveUser(') === false
    && strpos($transferWrite2d5, 'sendmessage(') === false && strpos($transferWrite2d5, 'sendMessageService(') === false && strpos($transferWrite2d5, 'sendReport(') === false
    && strpos($transferWrite2d5, 'addBalance(') === false && strpos($transferWrite2d5, 'deductBalance(') === false
    && strpos($transferWrite2d5, 'update("') === false && strpos($transferWrite2d5, "update('") === false);
check('2D5 transfer write: generic 500 after rollback, no raw exception text',
    $transferWrite2d5 !== ''
    && strpos($transferWrite2d5, 'catch (Throwable $e)') !== false
    && strpos($transferWrite2d5, "error_log('admin_user_transfer: transfer failed')") !== false
    && strpos($transferWrite2d5, '$e->getMessage()') === false);
$transferAudit2d5 = between($transferWrite2d5, 'logApiRequest(', 'admin_user_transfer');
check('2D5 transfer write: non-secret audit with ids, counts and amount only',
    $transferAudit2d5 !== ''
    && strpos($transferAudit2d5, 'from_user_id') !== false && strpos($transferAudit2d5, 'to_user_id') !== false
    && strpos($transferAudit2d5, 'balance_moved') !== false && strpos($transferAudit2d5, 'moved_rows') !== false
    && strpos($transferAudit2d5, 'actor_id') !== false
    && strpos($transferAudit2d5, 'username') === false && strpos($transferAudit2d5, 'id_invoice') === false && strpos($transferAudit2d5, 'token') === false);

// --- Phase 2D5 Task 3: transfer types and preview hook ---
$types2d5 = src($root . '/app-src/src/lib/types.ts');
$queries2d5 = src($root . '/app-src/src/lib/queries.ts');
check('2D5 types: account/counts/preview/result allow-lists',
    strpos($types2d5, 'export interface AdminUserTransferAccount { id: string; username: string; balance: number; agent: string; user_status: string; register: number; affiliatescount: number; invoices: number; active_invoices: number; panels: string[]; botsaz: boolean }') !== false
    && strpos($types2d5, "export type AdminUserTransferTableKey = 'payment_report' | 'invoice' | 'support_message' | 'service_other' | 'giftcode_consumed' | 'cancel_service' | 'import_request' | 'wheel_list' | 'balance_log' | 'botsaz' | 'message_rule_sent' | 'user_action_stats' | 'reagent_report'") !== false
    && strpos($types2d5, 'export type AdminUserTransferCounts = Record<AdminUserTransferTableKey, AdminUserTransferCount>') !== false
    && strpos($types2d5, 'export interface AdminUserTransferPreview { from: AdminUserTransferAccount; to: AdminUserTransferAccount; counts: AdminUserTransferCounts; blockers: string[]; warnings: string[]; plan: string; can_transfer: boolean }') !== false
    && strpos($types2d5, 'export interface AdminUserTransferResult { from_user_id: string; to_user_id: string; balance_moved: number; balance_after: number; moved: AdminUserTransferMoved }') !== false);
check('2D5 queries: transfer preview key and hook with validated GET payload',
    strpos($queries2d5, "adminUserTransferPreview: (fromUserId: string, toUserId: string) => ['admin', 'user-transfer-preview', fromUserId, toUserId] as const") !== false
    && strpos($queries2d5, 'export function useAdminUserTransferPreview(') !== false
    && strpos($queries2d5, "action<AdminUserTransferPreview>('admin_user_transfer_preview'") !== false
    && strpos($queries2d5, 'from_user_id: fromUserId') !== false
    && strpos($queries2d5, 'to_user_id: toUserId') !== false
    && strpos($queries2d5, "enabled: enabled && fromUserId !== '' && toUserId !== ''") !== false
    && strpos($queries2d5, 'crypto.randomUUID') === false);

// --- Phase 2D5 Task 4: transfer mutation ---
$actions2d5 = src($root . '/app-src/src/lib/admin-actions.ts');
check('2D5 admin-actions: transfer mutation validates ids, plan and sends one key',
    $actions2d5 !== ''
    && strpos($actions2d5, 'export interface AdminUserTransferPayload {') !== false
    && strpos($actions2d5, 'export async function adminUserTransfer(') !== false
    && strpos($actions2d5, "action<AdminUserTransferResult>(") !== false
    && strpos($actions2d5, "'admin_user_transfer'") !== false
    && strpos($actions2d5, 'from_user_id: requireTransferUserId(payload.from_user_id') !== false
    && strpos($actions2d5, 'to_user_id: requireTransferUserId(payload.to_user_id') !== false
    && strpos($actions2d5, 'confirm_user_id: requireTransferUserId(payload.confirm_user_id') !== false
    && strpos($actions2d5, 'expected_plan: requirePlanToken(payload.expected_plan)') !== false
    && strpos($actions2d5, 'idempotency_key: resolveIdempotencyKey(idempotencyKey)') !== false
    && strpos($actions2d5, 'return response.obj') !== false);
check('2D5 admin-actions: transfer id and plan guards are strict',
    $actions2d5 !== ''
    && strpos($actions2d5, 'function requireTransferUserId(value: unknown, label: string): string') !== false
    && strpos($actions2d5, 'if (!/^[1-9]\\d{0,99}$/.test(clean)) fail(label)') !== false
    && strpos($actions2d5, 'function requirePlanToken(value: unknown): string') !== false
    && strpos($actions2d5, 'if (!/^[a-f0-9]{64}$/.test(clean)) fail(\'Invalid transfer plan.\')') !== false
    && strpos($actions2d5, 'crypto.randomUUID') === false);

// --- Phase 2D5 Task 5: transfer UI ---
$transferUi2d5 = src($root . '/app-src/src/components/admin/admin-user-transfer.tsx');
$userDetail2d5 = src($root . '/app-src/src/components/admin/admin-user-detail.tsx');
$i18n2d5 = src($root . '/app-src/src/lib/i18n.tsx');
check('2D5 transfer UI: preview, blockers, typed confirm and gated submit',
    $transferUi2d5 !== ''
    && strpos($transferUi2d5, 'data-testid="admin-user-transfer"') !== false
    && strpos($transferUi2d5, 'data-testid="admin-user-transfer-to"') !== false
    && strpos($transferUi2d5, 'data-testid="admin-user-transfer-preview"') !== false
    && strpos($transferUi2d5, 'data-testid="admin-user-transfer-blockers"') !== false
    && strpos($transferUi2d5, 'data-testid="admin-user-transfer-confirm"') !== false
    && strpos($transferUi2d5, 'data-testid="admin-user-transfer-submit"') !== false
    && strpos($transferUi2d5, 'useAdminUserTransferPreview(') !== false
    && strpos($transferUi2d5, 'adminUserTransfer(') !== false
    && strpos($transferUi2d5, 'expected_plan: preview.data.plan') !== false
    && strpos($transferUi2d5, 'confirmId.trim() === fromUserId') !== false
    && strpos($transferUi2d5, 'preview.data?.can_transfer') !== false
    && strpos($transferUi2d5, "'state_changed'") !== false
    && strpos($transferUi2d5, "'transfer_blocked'") !== false);
check('2D5 transfer UI: keyed attempt reuse, no raw key minting',
    $transferUi2d5 !== ''
    && strpos($transferUi2d5, 'persistentIdempotencyKey(') !== false
    && strpos($transferUi2d5, 'clearIdempotencyKey(') !== false
    && strpos($transferUi2d5, 'crypto.randomUUID') === false
    && strpos($transferUi2d5, 'newIdempotencyKey(') === false);
check('2D5 transfer UI: mounted in the user detail sheet before the action forms',
    strpos($userDetail2d5, "import { AdminUserTransfer } from './admin-user-transfer'") !== false
    && strpos($userDetail2d5, '<AdminUserTransfer key={detail.data.id} fromUserId={detail.data.id} />') !== false
    && strpos($userDetail2d5, '<AdminUserTransfer key={detail.data.id} fromUserId={detail.data.id} />') < strpos($userDetail2d5, "{formKind === 'balanceAdjust' ? ("));
$usedKeys2d5 = [];
if (preg_match_all("/'(admin\\.[A-Za-z0-9._]+)'/", $transferUi2d5, $used2d5)) { $usedKeys2d5 = array_values(array_unique($used2d5[1])); }
$missingKeys2d5 = [];
foreach ($usedKeys2d5 as $usedKey2d5) { if (substr_count($i18n2d5, "'{$usedKey2d5}'") !== 2) { $missingKeys2d5[] = $usedKey2d5; } }
check('2D5 transfer i18n: every admin.* key exists in fa and en', $usedKeys2d5 !== [] && $missingKeys2d5 === []);

// --- Phase 2D5 Task 6: smoke coverage ---
$smoke2d5 = src($root . '/app-src/tests/smoke-admin.mjs');
check('2D5 smoke: handlers, slow action and keyed retry flow',
    $smoke2d5 !== ''
    && strpos($smoke2d5, "case 'admin_user_transfer_preview':") !== false
    && strpos($smoke2d5, "case 'admin_user_transfer':") !== false
    && strpos($smoke2d5, "'admin_user_transfer',") !== false
    && strpos($smoke2d5, "waitForPost('admin_user_transfer', {") !== false
    && strpos($smoke2d5, 'transferStateConflictOnce') !== false
    && strpos($smoke2d5, 'transferFailOnce') !== false);

// --- Phase 2D5 Task 7: cross-cutting regression sweep ---
$phase2d5Handlers = [
    'admin_user_transfer_preview' => ['mini_admin_user_transfer_preview', 'GET'],
    'admin_user_transfer' => ['mini_admin_user_transfer', 'POST'],
];
$phase2d5Public = between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];');
$phase2d5Dispatch = between($miniapp, 'match ($action) {', '};');
foreach ($phase2d5Handlers as $phase2d5Action => [$phase2d5Fn, $phase2d5Method]) {
    $phase2d5Slice = fnSlice($miniapp, $phase2d5Fn);
    check("2D5 sweep: {$phase2d5Action} dispatched once", substr_count($phase2d5Dispatch, "'{$phase2d5Action}' =>") === 1);
    check("2D5 sweep: {$phase2d5Action} not public", $phase2d5Public !== '' && strpos($phase2d5Public, $phase2d5Action) === false);
    check("2D5 sweep: {$phase2d5Action} method-first {$phase2d5Method}", $phase2d5Slice !== '' && strpos($phase2d5Slice, "if (\$method !== '{$phase2d5Method}')") !== false && strpos($phase2d5Slice, "if (\$method !== '{$phase2d5Method}')") < strpos($phase2d5Slice, 'mini_admin_context()'));
    check("2D5 sweep: {$phase2d5Action} 403 not_admin then 402 fresh blocked", $phase2d5Slice !== '' && strpos($phase2d5Slice, "'msg' => 'not_admin'") !== false && strpos($phase2d5Slice, "\$ctx['user']['User_Status']") !== false && strpos($phase2d5Slice, 'http_response_code(403)') !== false && strpos($phase2d5Slice, 'http_response_code(402)') !== false && strpos($phase2d5Slice, 'http_response_code(403)') < strpos($phase2d5Slice, 'http_response_code(402)'));
    check("2D5 sweep: {$phase2d5Action} never reads client-supplied user_id", $phase2d5Slice !== '' && strpos($phase2d5Slice, "\$data['user_id']") === false);
}
$phase2d5Region = between($miniapp, 'function mini_admin_transfer_refs', 'function mini_admin_panel_credential_fields');
$phase2d5Region = str_replace($p3aRegion, '', $phase2d5Region);
check('2D5 sweep: no legacy update() writer', $phase2d5Region !== '' && strpos($phase2d5Region, 'update("') === false && strpos($phase2d5Region, "update('") === false);
check('2D5 sweep: no SELECT * or column discovery', $phase2d5Region !== '' && strpos($phase2d5Region, 'SELECT *') === false && strpos($phase2d5Region, 'information_schema') === false && strpos($phase2d5Region, "\$data['table']") === false && strpos($phase2d5Region, "\$data['column']") === false);
check('2D5 sweep: no credential columns referenced', $phase2d5Region !== '' && strpos($phase2d5Region, 'webhook_secret') === false && strpos($phase2d5Region, 'oidc_client_secret') === false && strpos($phase2d5Region, 'oidc_client_id') === false && strpos($phase2d5Region, 'password_panel') === false && strpos($phase2d5Region, 'url_panel') === false && strpos($phase2d5Region, 'bot_token') === false && strpos($phase2d5Region, 'walletaddress') === false);
check('2D5 sweep: no panel or Telegram side channel', $phase2d5Region !== '' && strpos($phase2d5Region, 'DataUser(') === false && strpos($phase2d5Region, 'createUser(') === false && strpos($phase2d5Region, 'RemoveUser(') === false && strpos($phase2d5Region, 'sendmessage(') === false && strpos($phase2d5Region, 'sendMessageService(') === false && strpos($phase2d5Region, 'telegram(') === false);
check('2D5 sweep: no raw $_GET in handlers', $phase2d5Region !== '' && strpos($phase2d5Region, '$_GET') === false);
$browserSrc2d5 = src($root . '/tests/browser_mode_regression.php');
$authedLine2d5 = between($browserSrc2d5, '$authedActions = [', '];');
foreach (['admin_user_transfer_preview', 'admin_user_transfer'] as $phase2d5BrowserAction) {
    check("2D5 browser authed: {$phase2d5BrowserAction}", strpos($authedLine2d5, "'{$phase2d5BrowserAction}'") !== false);
}
check('2D5 browser count labels refreshed to 103 authed / 110 token-less', strpos($browserSrc2d5, '7 public -> 200, 145 authed -> 403') !== false && strpos($browserSrc2d5, 'all 145 authed actions') !== false && strpos($browserSrc2d5, 'all 152 token-less -> 403') !== false && strpos($browserSrc2d5, 'all 152 actions') !== false && preg_match_all("/'[A-Za-z0-9_]+'/", $authedLine2d5) === 145);

// --- Phase 2E1 Task 1: panels list read ---
$panelsList2e1 = fnSlice($miniapp, 'mini_admin_panels_list');
$panelDto2e1 = fnSlice($miniapp, 'mini_admin_panel_dto');
$needsNamecustom2e1 = fnSlice($miniapp, 'mini_admin_username_needs_namecustom');
checkAdminGate($miniapp, 'mini_admin_panels_list', 'GET');
check('2E1 panels list: registered once in dispatch and never public',
    substr_count(between($miniapp, 'match ($action) {', '};'), "'admin_panels_list' => mini_admin_panels_list(\$data, \$method)") === 1
    && strpos(between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];'), 'admin_panels_list') === false);
check('2E1 panels list: explicit non-secret columns, ordered, no SELECT *',
    $panelsList2e1 !== ''
    && strpos($panelsList2e1, 'SELECT id, name_panel, code_panel, type, agent, status, MethodUsername, namecustom FROM marzban_panel ORDER BY display_order, id') !== false
    && strpos($panelsList2e1, 'SELECT *') === false);
check('2E1 panels list: no credential columns in SQL or DTO',
    $panelsList2e1 !== '' && $panelDto2e1 !== ''
    && strpos($panelsList2e1 . $panelDto2e1, 'url_panel') === false
    && strpos($panelsList2e1 . $panelDto2e1, 'username_panel') === false
    && strpos($panelsList2e1 . $panelDto2e1, 'password_panel') === false
    && strpos($panelsList2e1 . $panelDto2e1, 'secret_code') === false
    && strpos($panelsList2e1 . $panelDto2e1, 'bot_token') === false);
check('2E1 panel DTO: exact eight-key allow-list with row id and normalized method',
    $panelDto2e1 !== ''
    && (preg_match_all("/'([a-z_]+)' =>/", $panelDto2e1, $panelDtoMatch2e1) === 8)
    && $panelDtoMatch2e1[1] === ['id', 'name', 'code', 'type', 'agent', 'status', 'method_username', 'namecustom']
    && strpos($panelDto2e1, 'usernameMethodKey(') !== false);
check('2E1 panels list: methods and namecustom set from shared helpers',
    $panelsList2e1 !== ''
    && strpos($panelsList2e1, "'methods' =>") !== false
    && strpos($panelsList2e1, "'namecustom_methods' =>") !== false
    && strpos($panelsList2e1, 'usernameMethodKeys()') !== false
    && strpos($panelsList2e1, 'mini_admin_username_needs_namecustom') !== false
    && $needsNamecustom2e1 !== ''
    && strpos($needsNamecustom2e1, "'customTextRandom'") !== false
    && strpos($needsNamecustom2e1, "'customTextSequential'") !== false
    && strpos($needsNamecustom2e1, "'agentCustomTextSequential'") !== false
    && strpos($needsNamecustom2e1, "'usernameSequential'") !== false
    && strpos($needsNamecustom2e1, "'numericIdRandom'") === false);
check('2E1 panels list: no panel call, no Telegram, no writer',
    $panelsList2e1 !== ''
    && strpos($panelsList2e1, 'DataUser(') === false
    && strpos($panelsList2e1, 'sendmessage(') === false
    && strpos($panelsList2e1, 'telegram(') === false
    && strpos($panelsList2e1, 'update(') === false);

// --- Phase 2E1 Task 2: panel username method write ---
$methodSet2e1 = fnSlice($miniapp, 'mini_admin_panel_username_method_set');
checkAdminGate($miniapp, 'mini_admin_panel_username_method_set', 'POST');
check('2E1 method set: registered once in dispatch and never public',
    substr_count(between($miniapp, 'match ($action) {', '};'), "'admin_panel_username_method_set' => mini_admin_panel_username_method_set(\$data, \$method)") === 1
    && strpos(between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];'), 'admin_panel_username_method_set') === false);
check('2E1 method set: panel name decoded, trimmed and bounded to the established 200 cap',
    $methodSet2e1 !== ''
    && strpos($methodSet2e1, "trim(htmlspecialchars_decode(mini_scalar_str(\$data, 'panel_name'), ENT_QUOTES))") !== false
    && strpos($methodSet2e1, 'strlen($panelName) > 200') !== false);
check('2E1 method set: canonical method key and pattern-checked prefix',
    $methodSet2e1 !== ''
    && strpos($methodSet2e1, 'in_array($methodKey, usernameMethodKeys(), true)') !== false
    && strpos($methodSet2e1, 'mini_admin_username_needs_namecustom($methodKey)') !== false
    && strpos($methodSet2e1, '^\w{3,32}$') !== false);
check('2E1 method set: existing panel required (404) before any write',
    $methodSet2e1 !== ''
    && strpos($methodSet2e1, 'SELECT name_panel FROM marzban_panel WHERE name_panel = :panel_name LIMIT 1') !== false
    && strpos($methodSet2e1, "'msg' => 'not_found'") !== false
    && strpos($methodSet2e1, 'http_response_code(404)') !== false
    && strpos($methodSet2e1, 'http_response_code(404)') < strpos($methodSet2e1, 'UPDATE marzban_panel SET'));
check('2E1 method set: two explicit single-row UPDATEs, no generic writer',
    $methodSet2e1 !== ''
    && strpos($methodSet2e1, 'UPDATE marzban_panel SET MethodUsername = :method, namecustom = :namecustom WHERE name_panel = :panel_name') !== false
    && strpos($methodSet2e1, 'UPDATE marzban_panel SET MethodUsername = :method WHERE name_panel = :panel_name') !== false
    && strpos($methodSet2e1, 'update("') === false
    && strpos($methodSet2e1, "update('") === false
    && strpos($methodSet2e1, 'SELECT *') === false);
check('2E1 method set: unchanged value still succeeds after a rowCount re-check',
    $methodSet2e1 !== ''
    && strpos($methodSet2e1, 'rowCount()') !== false
    && substr_count($methodSet2e1, 'SELECT name_panel FROM marzban_panel WHERE name_panel = :panel_name LIMIT 1') === 2);
check('2E1 method set: cache cleared before the non-secret audit, no idempotency key',
    $methodSet2e1 !== ''
    && strpos($methodSet2e1, "clearSelectCache('marzban_panel')") !== false
    && strpos($methodSet2e1, 'logApiRequest($headers,') !== false
    && strpos($methodSet2e1, "'admin_panel_username_method_set'") !== false
    && strpos($methodSet2e1, "clearSelectCache('marzban_panel')") < strpos($methodSet2e1, 'logApiRequest($headers,')
    && strpos($methodSet2e1, 'mini_idempotency') === false);
check('2E1 method set: no panel driver, Telegram call or credential literal',
    $methodSet2e1 !== ''
    && strpos($methodSet2e1, 'DataUser(') === false
    && strpos($methodSet2e1, 'createUser(') === false
    && strpos($methodSet2e1, 'RemoveUser(') === false
    && strpos($methodSet2e1, 'sendmessage(') === false
    && strpos($methodSet2e1, 'telegram(') === false
    && strpos($methodSet2e1, 'url_panel') === false
    && strpos($methodSet2e1, 'password_panel') === false
    && strpos($methodSet2e1, 'secret_code') === false
    && strpos($methodSet2e1, 'bot_token') === false);

// --- Phase 2E1 Task 3: panel types and list hook ---
$types2e1 = src($root . '/app-src/src/lib/types.ts');
$queries2e1 = src($root . '/app-src/src/lib/queries.ts');
check('2E1 types: panel summary and panels data allow-lists',
    strpos($types2e1, 'export interface AdminPanelSummary { id: number; name: string; code: string; type: string; agent: string; status: string; method_username: string; namecustom: string }') !== false
    && strpos($types2e1, 'export interface AdminPanelsData { items: AdminPanelSummary[]; methods: string[]; namecustom_methods: string[]; panel_types: string[] }') !== false);
check('2E1 queries: panels key and hook use the GET action',
    strpos($queries2e1, "adminPanels: () => ['admin', 'panels'] as const") !== false
    && strpos($queries2e1, 'export function useAdminPanels(enabled: boolean)') !== false
    && strpos($queries2e1, 'action<AdminPanelsData>(') !== false
    && strpos($queries2e1, "'admin_panels_list',") !== false
    && strpos($queries2e1, "{ method: 'GET' }") !== false
    && strpos($queries2e1, 'crypto.randomUUID') === false);

// --- Phase 2E1 Task 4: panel method mutation ---
$actions2e1 = src($root . '/app-src/src/lib/admin-actions.ts');
$methodSetPayload2e1 = between($actions2e1, "'admin_panel_username_method_set',", "{ method: 'POST' }");
check('2E1 admin-actions: unkeyed panel method set with bounded guards',
    strpos($actions2e1, 'export async function adminPanelUsernameMethodSet(') !== false
    && strpos($actions2e1, 'requirePanelName(panelName)') !== false
    && strpos($actions2e1, 'guardText(methodUsername, 100)') !== false
    && strpos($actions2e1, 'guardText(namecustom, 100)') !== false
    && strpos($actions2e1, "if (!method) fail('Invalid username method.')") !== false
    && strpos($actions2e1, '^\w{3,32}$') !== false);
check('2E1 admin-actions: payload is panel/method/conditional prefix only, never a key',
    $methodSetPayload2e1 !== ''
    && strpos($methodSetPayload2e1, 'panel_name: cleanPanel') !== false
    && strpos($methodSetPayload2e1, 'method_username: method') !== false
    && strpos($methodSetPayload2e1, '...(cleanNamecustom ? { namecustom: cleanNamecustom } : {})') !== false
    && strpos($methodSetPayload2e1, 'idempotency_key') === false);

// --- Phase 2E1 Task 5: panels tab UI ---
$panelsUi2e1 = src($root . '/app-src/src/components/admin/admin-panels.tsx');
$adminScreen2e1 = src($root . '/app-src/src/screens/admin.tsx');
$i18n2e1 = src($root . '/app-src/src/lib/i18n.tsx');
check('2E1 panels UI: list, per-row editor, method catalog and error surface',
    $panelsUi2e1 !== ''
    && strpos($panelsUi2e1, 'data-testid="admin-panels"') !== false
    && strpos($panelsUi2e1, 'data-testid="admin-panel-row"') !== false
    && strpos($panelsUi2e1, 'data-testid="admin-panel-edit"') !== false
    && strpos($panelsUi2e1, 'data-testid="admin-panel-method-select"') !== false
    && strpos($panelsUi2e1, 'data-testid="admin-panel-namecustom-input"') !== false
    && strpos($panelsUi2e1, 'data-testid="admin-panel-save"') !== false
    && strpos($panelsUi2e1, 'data-testid="admin-panel-cancel"') !== false
    && strpos($panelsUi2e1, 'data-testid="admin-panel-error"') !== false
    && strpos($panelsUi2e1, 'useAdminPanels(') !== false
    && strpos($panelsUi2e1, 'adminPanelUsernameMethodSet(') !== false
    && strpos($panelsUi2e1, 'panels.data?.methods') !== false
    && strpos($panelsUi2e1, 'panels.data?.namecustom_methods') !== false
    && strpos($panelsUi2e1, '/^\w{3,32}$/') !== false);
check('2E1 panels UI: mirrors the bot menu by hiding the editor for mirza_agent',
    $panelsUi2e1 !== '' && strpos($panelsUi2e1, "panel.type !== 'mirza_agent'") !== false);
check('2E1 panels UI: method save stays unkeyed',
    $panelsUi2e1 !== ''
    && ($panelMethodSave2e1 = between($panelsUi2e1, 'const savePanel = useMutation', 'return (')) !== ''
    && strpos($panelMethodSave2e1, 'persistentIdempotencyKey') === false
    && strpos($panelMethodSave2e1, 'crypto.randomUUID') === false
    && strpos($panelMethodSave2e1, 'newIdempotencyKey') === false
    && strpos($panelMethodSave2e1, 'idempotency') === false);
check('2E1 panels UI: mounted as its own admin tab',
    strpos($adminScreen2e1, "import { AdminPanels } from '../components/admin/admin-panels'") !== false
    && strpos($adminScreen2e1, "{ id: 'panels', labelKey: 'admin.tabPanels', icon: Server }") !== false
    && strpos($adminScreen2e1, "tab === 'panels' ? (") !== false
    && strpos($adminScreen2e1, '<AdminPanels />') !== false);
$usedKeys2e1 = [];
if (preg_match_all("/'(admin\\.[A-Za-z0-9._]+)'/", $panelsUi2e1 . $adminScreen2e1, $used2e1)) { $usedKeys2e1 = array_values(array_unique($used2e1[1])); }
$missingKeys2e1 = [];
foreach ($usedKeys2e1 as $usedKey2e1) { if (substr_count($i18n2e1, "'{$usedKey2e1}'") !== 2) { $missingKeys2e1[] = $usedKey2e1; } }
check('2E1 i18n: every admin.* key used by the panels UI exists in fa and en', $usedKeys2e1 !== [] && $missingKeys2e1 === []);
$missingMethodKeys2e1 = [];
foreach (['usernameSequential', 'numericIdRandom', 'customUsername', 'customUsernameRandom', 'customTextRandom', 'customTextSequential', 'numericIdSequential', 'agentCustomTextSequential'] as $methodLabel2e1) {
    if (substr_count($i18n2e1, "'admin.usernameMethod.{$methodLabel2e1}'") !== 2) { $missingMethodKeys2e1[] = $methodLabel2e1; }
}
check('2E1 i18n: all 8 username method labels exist in fa and en', $missingMethodKeys2e1 === []);

// --- Phase 2E1 Task 6: smoke coverage ---
$smoke2e1 = src($root . '/app-src/tests/smoke-admin.mjs');
check('2E1 smoke: handlers, slow action and unkeyed save flow',
    $smoke2e1 !== ''
    && strpos($smoke2e1, "case 'admin_panels_list':") !== false
    && strpos($smoke2e1, "case 'admin_panel_username_method_set':") !== false
    && strpos($smoke2e1, "'admin_panel_username_method_set',") !== false
    && strpos($smoke2e1, 'panelMethodFailOnce') !== false
    && strpos($smoke2e1, "waitForPost('admin_panel_username_method_set', {") !== false
    && strpos($smoke2e1, 'task-6-admin-panels') !== false);

// --- Phase 2E1 Task 7: cross-cutting regression sweep ---
$phase2e1Handlers = [
    'admin_panels_list' => ['mini_admin_panels_list', 'GET'],
    'admin_panel_username_method_set' => ['mini_admin_panel_username_method_set', 'POST'],
];
$phase2e1Public = between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];');
$phase2e1Dispatch = between($miniapp, 'match ($action) {', '};');
foreach ($phase2e1Handlers as $phase2e1Action => [$phase2e1Fn, $phase2e1Method]) {
    $phase2e1Slice = fnSlice($miniapp, $phase2e1Fn);
    check("2E1 sweep: {$phase2e1Action} dispatched once", substr_count($phase2e1Dispatch, "'{$phase2e1Action}' =>") === 1);
    check("2E1 sweep: {$phase2e1Action} not public", $phase2e1Public !== '' && strpos($phase2e1Public, $phase2e1Action) === false);
    check("2E1 sweep: {$phase2e1Action} method-first {$phase2e1Method}", $phase2e1Slice !== '' && strpos($phase2e1Slice, "if (\$method !== '{$phase2e1Method}')") !== false && strpos($phase2e1Slice, "if (\$method !== '{$phase2e1Method}')") < strpos($phase2e1Slice, 'mini_admin_context()'));
    check("2E1 sweep: {$phase2e1Action} 403 not_admin then 402 fresh blocked", $phase2e1Slice !== '' && strpos($phase2e1Slice, "'msg' => 'not_admin'") !== false && strpos($phase2e1Slice, "\$ctx['user']['User_Status']") !== false && strpos($phase2e1Slice, 'http_response_code(403)') !== false && strpos($phase2e1Slice, 'http_response_code(402)') !== false && strpos($phase2e1Slice, 'http_response_code(403)') < strpos($phase2e1Slice, 'http_response_code(402)'));
    check("2E1 sweep: {$phase2e1Action} never reads client-supplied user_id", $phase2e1Slice !== '' && strpos($phase2e1Slice, "\$data['user_id']") === false);
}
$phase2e1Region = between($miniapp, 'function mini_admin_panel_dto', 'function mini_admin_export_kinds');
$phase2e1Region = str_replace($p3aRegion, '', $phase2e1Region);
check('2E1 sweep: no legacy update() writer', $phase2e1Region !== '' && strpos($phase2e1Region, 'update("') === false && strpos($phase2e1Region, "update('") === false);
check('2E1 sweep: no SELECT * or column discovery', $phase2e1Region !== '' && strpos($phase2e1Region, 'SELECT *') === false && strpos($phase2e1Region, 'information_schema') === false && strpos($phase2e1Region, "\$data['table']") === false && strpos($phase2e1Region, "\$data['column']") === false);
check('2E1 sweep: no credential columns referenced', $phase2e1Region !== '' && strpos($phase2e1Region, 'webhook_secret') === false && strpos($phase2e1Region, 'oidc_client_secret') === false && strpos($phase2e1Region, 'oidc_client_id') === false && strpos($phase2e1Region, 'password_panel') === false && strpos($phase2e1Region, 'url_panel') === false && strpos($phase2e1Region, 'secret_code') === false && strpos($phase2e1Region, 'bot_token') === false && strpos($phase2e1Region, 'walletaddress') === false);
check('2E1 sweep: no panel or Telegram side channel', $phase2e1Region !== '' && strpos($phase2e1Region, 'DataUser(') === false && strpos($phase2e1Region, 'createUser(') === false && strpos($phase2e1Region, 'RemoveUser(') === false && strpos($phase2e1Region, 'sendmessage(') === false && strpos($phase2e1Region, 'sendMessageService(') === false && strpos($phase2e1Region, 'telegram(') === false);
check('2E1 sweep: no raw $_GET and no idempotency machinery', $phase2e1Region !== '' && strpos($phase2e1Region, '$_GET') === false && strpos($phase2e1Region, 'mini_idempotency') === false);
$browserSrc2e1 = src($root . '/tests/browser_mode_regression.php');
$authedLine2e1 = between($browserSrc2e1, '$authedActions = [', '];');
foreach (['admin_panels_list', 'admin_panel_username_method_set'] as $phase2e1BrowserAction) {
    check("2E1 browser authed: {$phase2e1BrowserAction}", strpos($authedLine2e1, "'{$phase2e1BrowserAction}'") !== false);
}
check('2E1 browser count labels refreshed to 103 authed / 110 token-less', strpos($browserSrc2e1, '7 public -> 200, 145 authed -> 403') !== false && strpos($browserSrc2e1, 'all 145 authed actions') !== false && strpos($browserSrc2e1, 'all 152 token-less -> 403') !== false && strpos($browserSrc2e1, 'all 152 actions') !== false && preg_match_all("/'[A-Za-z0-9_]+'/", $authedLine2e1) === 145);

// --- Phase 3A Task 1: export catalog, formatters and summary ---
$exportKinds3a = fnSlice($miniapp, 'mini_admin_export_kinds');
$exportTables3a = fnSlice($miniapp, 'mini_admin_export_tables');
$exportFormat3a = fnSlice($miniapp, 'mini_admin_export_format_row');
$exportNeutralize3a = fnSlice($miniapp, 'mini_admin_export_neutralize_row');
$exportSummary3a = fnSlice($miniapp, 'mini_admin_export_summary');
$exportHelpers3a = $exportKinds3a . $exportTables3a . $exportFormat3a . $exportNeutralize3a . $exportSummary3a;
check('3A export kinds: exactly the four panel kinds',
    $exportKinds3a !== ''
    && strpos($exportKinds3a, "return ['payments', 'users', 'invoices', 'summary'];") !== false);
check('3A export tables: panel queries verbatim under the 50k cap',
    $exportTables3a !== ''
    && substr_count($exportTables3a, 'LIMIT 50000') === 3
    && strpos($exportTables3a, 'SELECT id_order, id_user, price, payment_Status, Payment_Method, time, id_invoice, bottype FROM Payment_report ORDER BY time DESC') !== false
    && strpos($exportTables3a, 'SELECT id, username, namecustom, Balance, User_Status, agent, register, limit_usertest FROM user ORDER BY register DESC') !== false
    && strpos($exportTables3a, 'SELECT id_invoice, id_user, username, Service_location, time_sell, name_product, price_product, Volume, Service_time, Status, refral, auto_extend, id_payment FROM invoice ORDER BY time_sell DESC') !== false
    && strpos($exportTables3a, 'SELECT *') === false);
check('3A export tables: panel headers verbatim, no credential columns',
    $exportTables3a !== ''
    && strpos($exportTables3a, "'headers' => ['id_order', 'id_user', 'price', 'status', 'method', 'time', 'id_invoice', 'bot']") !== false
    && strpos($exportTables3a, "'headers' => ['id', 'username', 'name', 'balance', 'status', 'role', 'register', 'usertest_limit']") !== false
    && strpos($exportTables3a, "'headers' => ['id_invoice', 'id_user', 'username', 'location', 'time_sell', 'product', 'price', 'volume', 'service_time', 'status', 'referral', 'auto_extend', 'id_payment']") !== false
    && strpos($exportTables3a, 'password_panel') === false
    && strpos($exportTables3a, 'url_panel') === false
    && strpos($exportTables3a, 'bot_token') === false);
check('3A export formatters: users register/balance and invoices time/price',
    $exportFormat3a !== ''
    && strpos($exportFormat3a, 'is_numeric($register)') !== false
    && strpos($exportFormat3a, "date('Y/m/d H:i', (int) \$register)") !== false
    && strpos($exportFormat3a, "(string) (int) \$row['Balance']") !== false
    && strpos($exportFormat3a, 'is_numeric($timeSell)') !== false
    && strpos($exportFormat3a, "date('Y/m/d H:i', (int) \$timeSell)") !== false
    && strpos($exportFormat3a, "(string) (int) \$row['price_product']") !== false);
check('3A formula neutralization: exact panel character set and apostrophe prefix',
    $exportNeutralize3a !== ''
    && strpos($exportNeutralize3a, 'in_array($cell[0],') !== false
    && strpos($exportNeutralize3a, "'@'") !== false
    && strpos($exportNeutralize3a, '"\t"') !== false
    && strpos($exportNeutralize3a, '"\r"') !== false
    && strpos($exportNeutralize3a, '$cell = "\'" . $cell') !== false);
check('3A export summary: active-set aggregate and parameterized today cutoffs',
    $exportSummary3a !== ''
    && strpos($exportSummary3a, "('active','end_of_time','end_of_volume','sendedwarn','send_on_hold')") !== false
    && substr_count($exportSummary3a, '>= ?') === 2
    && strpos($exportSummary3a, 'GROUP BY Status') !== false
    && strpos($exportSummary3a, 'GROUP BY payment_Status') !== false
    && strpos($exportSummary3a, "'Total users'") !== false
    && strpos($exportSummary3a, "'Active now'") !== false
    && strpos($exportSummary3a, "'Pending payments'") !== false
    && strpos($exportSummary3a, 'SELECT *') === false);
check('3A export helpers: no writer, delivery or credential literal',
    $exportHelpers3a !== ''
    && strpos($exportHelpers3a, 'update("') === false
    && strpos($exportHelpers3a, "update('") === false
    && strpos($exportHelpers3a, 'telegram(') === false
    && strpos($exportHelpers3a, 'sendDocument(') === false
    && strpos($exportHelpers3a, 'bot_token') === false
    && strpos($exportHelpers3a, 'password_panel') === false);

// --- Phase 3A Task 2: export workbook and trigger ---
$exportCreate3a = fnSlice($miniapp, 'mini_admin_export_create');
$exportWorkbook3a = fnSlice($miniapp, 'mini_admin_export_workbook');
checkAdminGate($miniapp, 'mini_admin_export_create', 'POST');
check('3A export create: registered once in dispatch and never public',
    substr_count(between($miniapp, 'match ($action) {', '};'), "'admin_export_create' => mini_admin_export_create(\$data, \$method)") === 1
    && strpos(between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];'), 'admin_export_create') === false);
check('3A export create: key required before claim, replay echoes the stored response',
    $exportCreate3a !== ''
    && strpos($exportCreate3a, 'mini_idempotency_key($data)') !== false
    && strpos($exportCreate3a, "'idempotency_key_required'") !== false
    && strpos($exportCreate3a, "'idempotency_key_required'") < strpos($exportCreate3a, 'mini_idempotency_claim')
    && strpos($exportCreate3a, "mini_idempotency_claim(\$pdo, \$actorId, 'admin_export_create', \$idemKey)") !== false
    && strpos($exportCreate3a, "\$idem['state'] === 'replay'") !== false
    && strpos($exportCreate3a, "echo \$idem['response']") !== false);
check('3A export create: kind allow-list validated before generation',
    $exportCreate3a !== ''
    && strpos($exportCreate3a, 'in_array($kind, mini_admin_export_kinds(), true)') !== false
    && strpos($exportCreate3a, "'msg' => 'invalid'") !== false
    && strpos($exportCreate3a, 'http_response_code(422)') !== false
    && strpos($exportCreate3a, 'mini_admin_export_kinds()') < strpos($exportCreate3a, 'mini_admin_export_workbook('));
check('3A export create: document is sent only to the acting admin id',
    $exportCreate3a !== ''
    && strpos($exportCreate3a, 'sendDocument($actorId, $path,') !== false
    && strpos($exportCreate3a, "\$data['chat_id']") === false
    && strpos($exportCreate3a, "\$data['user_id']") === false
    && strpos($exportCreate3a, 'sendmessage(') === false);
check('3A export create: send failure is a 502 with nothing stored',
    $exportCreate3a !== ''
    && strpos($exportCreate3a, 'http_response_code(502)') !== false
    && strpos($exportCreate3a, "'msg' => 'export_failed'") !== false
    && strpos($exportCreate3a, "(\$sent['ok'] ?? false) !== true") !== false
    && strpos($exportCreate3a, 'sendDocument($actorId') < strpos($exportCreate3a, 'mini_idempotency_store('));
check('3A export create: temp file removed in finally, store only after delivery',
    $exportCreate3a !== ''
    && strpos($exportCreate3a, '} finally {') !== false
    && strpos($exportCreate3a, 'unlink($path)') !== false
    && strpos($exportCreate3a, 'mini_idempotency_store($pdo, $actorId,') !== false);
check('3A export create: envelope carries no file bytes, filename or path',
    $exportCreate3a !== ''
    && strpos($exportCreate3a, "'obj' => ['sent' => true, 'kind' => \$kind, 'rows' => \$rows]") !== false
    && strpos($exportCreate3a, 'base64') === false
    && strpos($exportCreate3a, 'CURLFile') === false);
check('3A export workbook: panel workbook written to a temp xlsx with failure cleanup',
    $exportWorkbook3a !== ''
    && strpos($exportWorkbook3a, "tempnam(sys_get_temp_dir(), 'mirza_export_')") !== false
    && strpos($exportWorkbook3a, 'new \PhpOffice\PhpSpreadsheet\Spreadsheet()') !== false
    && strpos($exportWorkbook3a, 'new \PhpOffice\PhpSpreadsheet\Writer\Xlsx(') !== false
    && strpos($exportWorkbook3a, '->save($path)') !== false
    && strpos($exportWorkbook3a, 'unlink($path)') !== false
    && strpos($exportWorkbook3a, 'mini_admin_export_summary($pdo)') !== false
    && strpos($exportWorkbook3a, 'mini_admin_export_neutralize_row(') !== false
    && strpos($exportWorkbook3a, 'mini_admin_export_format_row(') !== false);

// --- Phase 3A Task 3: export DTO type and keyed mutation ---
$types3a = src($root . '/app-src/src/lib/types.ts');
$actions3a = src($root . '/app-src/src/lib/admin-actions.ts');
$exportPayload3a = between($actions3a, "'admin_export_create',", "{ method: 'POST' }");
check('3A types: export result allow-list',
    strpos($types3a, 'export interface AdminExportResult { sent: boolean; kind: string; rows: number }') !== false);
check('3A admin-actions: keyed export trigger with closed kind list',
    strpos($actions3a, 'export async function adminExportCreate(') !== false
    && strpos($actions3a, "export const EXPORT_KINDS = ['payments', 'users', 'invoices', 'summary'] as const") !== false
    && strpos($actions3a, "if (!EXPORT_KINDS.includes(cleanKind as (typeof EXPORT_KINDS)[number])) fail('Invalid export kind.')") !== false
    && strpos($actions3a, "'admin_export_create',") !== false
    && strpos($actions3a, 'crypto.randomUUID') === false);
check('3A admin-actions: export payload is kind plus key only',
    $exportPayload3a !== ''
    && strpos($exportPayload3a, 'kind: cleanKind') !== false
    && strpos($exportPayload3a, 'idempotency_key: resolveIdempotencyKey(idempotencyKey)') !== false);

// --- Phase 3A Task 4: System tab and exports UI ---
$exportsUi3a = src($root . '/app-src/src/components/admin/admin-exports.tsx');
$adminScreen3a = src($root . '/app-src/src/screens/admin.tsx');
$errorMessage3a = src($root . '/app-src/src/lib/error-message.ts');
$i18n3a = src($root . '/app-src/src/lib/i18n.tsx');
check('3A exports UI: kind select, trigger, result and error surfaces',
    $exportsUi3a !== ''
    && strpos($exportsUi3a, 'data-testid="admin-exports"') !== false
    && strpos($exportsUi3a, 'data-testid="admin-export-kind"') !== false
    && strpos($exportsUi3a, 'data-testid="admin-export-trigger"') !== false
    && strpos($exportsUi3a, 'data-testid="admin-export-result"') !== false
    && strpos($exportsUi3a, 'data-testid="admin-export-error"') !== false
    && strpos($exportsUi3a, 'adminExportCreate(') !== false
    && strpos($exportsUi3a, 'disabled={trigger.isPending}') !== false);
check('3A exports UI: key persisted per kind and cleared only on success',
    $exportsUi3a !== ''
    && strpos($exportsUi3a, "persistentIdempotencyKey('admin-export', exportKind)") !== false
    && strpos($exportsUi3a, "clearIdempotencyKey('admin-export', exportKind)") !== false
    && strpos($exportsUi3a, "persistentIdempotencyKey('admin-export', exportKind)") < strpos($exportsUi3a, "clearIdempotencyKey('admin-export', exportKind)")
    && strpos($exportsUi3a, 'crypto.randomUUID') === false);
check('3A exports UI: mounted as the System tab',
    strpos($adminScreen3a, "import { AdminExports } from '../components/admin/admin-exports'") !== false
    && strpos($adminScreen3a, "{ id: 'system', labelKey: 'admin.tabSystem', icon: Download }") !== false
    && strpos($adminScreen3a, "tab === 'system' ? (") !== false
    && strpos($adminScreen3a, '<AdminExports />') !== false);
check('3A error mapping: export_failed has a specific message',
    strpos($errorMessage3a, "error.message === 'export_failed'") !== false
    && strpos($errorMessage3a, "t('admin.exportFailed')") !== false);
check('3A i18n: export copy and kinds exist in fa and en',
    substr_count($i18n3a, "'admin.exportSent'") === 2
    && strpos($i18n3a, "'admin.exportSent': 'Export sent to your Telegram chat'") !== false
    && strpos($i18n3a, "'admin.exportFailed': 'Export failed. Please try again.'") !== false
    && substr_count($i18n3a, "'admin.exportKind.") === 8);
$usedKeys3a = [];
if (preg_match_all("/'(admin\\.[A-Za-z0-9._]+)'/", $exportsUi3a . $adminScreen3a, $used3a)) { $usedKeys3a = array_values(array_unique($used3a[1])); }
$missingKeys3a = [];
foreach ($usedKeys3a as $usedKey3a) { if (substr_count($i18n3a, "'{$usedKey3a}'") !== 2) { $missingKeys3a[] = $usedKey3a; } }
check('3A i18n: every admin.* key used by the exports UI exists in fa and en', $usedKeys3a !== [] && $missingKeys3a === []);

// --- Phase 3A Task 5: smoke coverage (static pin deferred to Task 6 by file ownership) ---
$smoke3a = src($root . '/app-src/tests/smoke-admin.mjs');
check('3A smoke: export mock, slow action and retry-with-stored-key flow',
    $smoke3a !== ''
    && strpos($smoke3a, "case 'admin_export_create':") !== false
    && strpos($smoke3a, 'exportFailOnce') !== false
    && strpos($smoke3a, 'exportRequests') !== false
    && strpos($smoke3a, "'admin_export_create',") !== false
    && strpos($smoke3a, "waitForPost('admin_export_create', { kind: 'users' })") !== false
    && strpos($smoke3a, 'task-5-admin-exports') !== false);

// --- Phase 3A Task 6: cross-cutting regression sweep ---
$phase3aHandlers = [
    'admin_export_create' => ['mini_admin_export_create', 'POST'],
];
$phase3aPublic = between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];');
$phase3aDispatch = between($miniapp, 'match ($action) {', '};');
foreach ($phase3aHandlers as $phase3aAction => [$phase3aFn, $phase3aMethod]) {
    $phase3aSlice = fnSlice($miniapp, $phase3aFn);
    check("3A sweep: {$phase3aAction} dispatched once", substr_count($phase3aDispatch, "'{$phase3aAction}' =>") === 1);
    check("3A sweep: {$phase3aAction} not public", $phase3aPublic !== '' && strpos($phase3aPublic, $phase3aAction) === false);
    check("3A sweep: {$phase3aAction} method-first {$phase3aMethod}", $phase3aSlice !== '' && strpos($phase3aSlice, "if (\$method !== '{$phase3aMethod}')") !== false && strpos($phase3aSlice, "if (\$method !== '{$phase3aMethod}')") < strpos($phase3aSlice, 'mini_admin_context()'));
    check("3A sweep: {$phase3aAction} 403 not_admin then 402 fresh blocked", $phase3aSlice !== '' && strpos($phase3aSlice, "'msg' => 'not_admin'") !== false && strpos($phase3aSlice, "\$ctx['user']['User_Status']") !== false && strpos($phase3aSlice, 'http_response_code(403)') !== false && strpos($phase3aSlice, 'http_response_code(402)') !== false && strpos($phase3aSlice, 'http_response_code(403)') < strpos($phase3aSlice, 'http_response_code(402)'));
    check("3A sweep: {$phase3aAction} never reads client-supplied user or chat id", $phase3aSlice !== '' && strpos($phase3aSlice, "\$data['user_id']") === false && strpos($phase3aSlice, "\$data['chat_id']") === false);
}
$phase3aRegion = between($miniapp, 'function mini_admin_export_kinds', 'function mini_admin_panel_credential_fields');
check('3A sweep: no legacy update() writer', $phase3aRegion !== '' && strpos($phase3aRegion, 'update("') === false && strpos($phase3aRegion, "update('") === false);
check('3A sweep: no SELECT * or column discovery', $phase3aRegion !== '' && strpos($phase3aRegion, 'SELECT *') === false && strpos($phase3aRegion, 'information_schema') === false && strpos($phase3aRegion, "\$data['table']") === false && strpos($phase3aRegion, "\$data['column']") === false);
check('3A sweep: no credential columns referenced', $phase3aRegion !== '' && strpos($phase3aRegion, 'webhook_secret') === false && strpos($phase3aRegion, 'oidc_client_secret') === false && strpos($phase3aRegion, 'password_panel') === false && strpos($phase3aRegion, 'url_panel') === false && strpos($phase3aRegion, 'secret_code') === false && strpos($phase3aRegion, 'bot_token') === false && strpos($phase3aRegion, 'walletaddress') === false);
check('3A sweep: no panel driver side channel', $phase3aRegion !== '' && strpos($phase3aRegion, 'DataUser(') === false && strpos($phase3aRegion, 'createUser(') === false && strpos($phase3aRegion, 'RemoveUser(') === false);
check('3A sweep: delivery is sendDocument only, never a chat message', $phase3aRegion !== '' && strpos($phase3aRegion, 'sendDocument(') !== false && strpos($phase3aRegion, 'sendmessage(') === false && strpos($phase3aRegion, 'telegram(') === false);
check('3A sweep: no raw $_GET', $phase3aRegion !== '' && strpos($phase3aRegion, '$_GET') === false);
check('3A sweep: kind list matches between backend and frontend',
    strpos($miniapp, "return ['payments', 'users', 'invoices', 'summary'];") !== false
    && strpos(src($root . '/app-src/src/lib/admin-actions.ts'), "export const EXPORT_KINDS = ['payments', 'users', 'invoices', 'summary'] as const") !== false);

// --- Phase 3A Task 7: browser matrix ---
$browserSrc3a = src($root . '/tests/browser_mode_regression.php');
$authedLine3a = between($browserSrc3a, '$authedActions = [', '];');
check('3A browser authed: admin_export_create', strpos($authedLine3a, "'admin_export_create'") !== false);
check('3A browser count labels refreshed to 103 authed / 110 token-less', strpos($browserSrc3a, '7 public -> 200, 145 authed -> 403') !== false && strpos($browserSrc3a, 'all 145 authed actions') !== false && strpos($browserSrc3a, 'all 152 token-less -> 403') !== false && strpos($browserSrc3a, 'all 152 actions') !== false && preg_match_all("/'[A-Za-z0-9_]+'/", $authedLine3a) === 145);

// --- Phase 3B Task 1: cron time catalog and status DTO ---
$cronTimesFields3b = fnSlice($miniapp, 'mini_admin_cron_times_fields');
$cronTimesDto3b = fnSlice($miniapp, 'mini_admin_cron_times_dto');
$cronStatusDto3b = fnSlice($miniapp, 'mini_admin_cron_status_dto');
$settingSchema3b = src($root . '/db/tables/setting.php');
check('3B times fields: exactly the five cron time settings',
    $cronTimesFields3b !== ''
    && substr_count($cronTimesFields3b, "=> '") === 5
    && strpos($cronTimesFields3b, "'cronvolumere' => 'cronvolumere'") !== false
    && strpos($cronTimesFields3b, "'on_hold_day' => 'on_hold_day'") !== false
    && strpos($cronTimesFields3b, "'removedayc' => 'removedayc'") !== false
    && strpos($cronTimesFields3b, "'volumewarn' => 'volumewarn'") !== false
    && strpos($cronTimesFields3b, "'balance_value_alert' => 'balance_value_alert'") !== false
    && strpos($cronTimesFields3b, 'daywarn') === false);
check('3B times fields: every column exists in the setting schema',
    $settingSchema3b !== ''
    && strpos($settingSchema3b, "'cronvolumere'") !== false
    && strpos($settingSchema3b, "'on_hold_day'") !== false
    && strpos($settingSchema3b, "'removedayc'") !== false
    && strpos($settingSchema3b, "'volumewarn'") !== false
    && strpos($settingSchema3b, "'balance_value_alert'") !== false);
check('3B times DTO: integer allow-list only, never SQL',
    $cronTimesDto3b !== ''
    && strpos($cronTimesDto3b, 'mini_admin_cron_times_fields()') !== false
    && strpos($cronTimesDto3b, '(int) ($row[$column] ?? 0)') !== false
    && strpos($cronTimesDto3b, 'SELECT') === false);
check('3B status DTO: reads the dispatcher state file with a decode fallback',
    $cronStatusDto3b !== ''
    && strpos($cronStatusDto3b, "require_once __DIR__ . '/../cronbot/jobs.php'") !== false
    && strpos($cronStatusDto3b, "dirname(__DIR__) . '/storage/cron_status.json'") !== false
    && strpos($cronStatusDto3b, '@file_get_contents($statusFile)') !== false
    && strpos($cronStatusDto3b, 'json_decode($raw, true)') !== false
    && strpos($cronStatusDto3b, '!is_array($cronStatus)') !== false);
check('3B status DTO: dispatcher freshness mirrors the bot 180s window',
    $cronStatusDto3b !== ''
    && strpos($cronStatusDto3b, '$now - $dispatcher <= 180') !== false
    && strpos($cronStatusDto3b, "'running' => \$running") !== false
    && strpos($cronStatusDto3b, "'ago_seconds' =>") !== false
    && strpos($cronStatusDto3b, 'max(0, $now - $dispatcher)') !== false);
check('3B status DTO: job state precedence mirrors cronStatusMenu',
    $cronStatusDto3b !== ''
    && strpos($cronStatusDto3b, "\$job['job'] === 'lottery'") !== false
    && strpos($cronStatusDto3b, "\$state = 'disabled'") !== false
    && strpos($cronStatusDto3b, "\$state = 'never'") !== false
    && strpos($cronStatusDto3b, "\$state = 'error'") !== false
    && strpos($cronStatusDto3b, "\$state = 'ok'") !== false
    && strpos($cronStatusDto3b, "\$state = 'stale'") !== false
    && strpos($cronStatusDto3b, "\$state = 'disabled'") < strpos($cronStatusDto3b, "\$state = 'never'")
    && strpos($cronStatusDto3b, "\$state = 'never'") < strpos($cronStatusDto3b, "\$state = 'error'")
    && strpos($cronStatusDto3b, "\$state = 'error'") < strpos($cronStatusDto3b, "\$state = 'ok'")
    && strpos($cronStatusDto3b, "\$state = 'ok'") < strpos($cronStatusDto3b, "\$state = 'stale'")
    && strpos($cronStatusDto3b, '$interval * 120 + 120') !== false
    && strpos($cronStatusDto3b, 'max(1, $interval)') !== false);
check('3B status DTO: command only when stopped, CLI command only',
    $cronStatusDto3b !== ''
    && strpos($cronStatusDto3b, "'command' => \$running ? null : mirza_cron_dispatcher_command(") !== false
    && strpos($cronStatusDto3b, 'mirza_cron_dispatcher_curl_command') === false
    && strpos($cronStatusDto3b, 'mirza_cron_configured_secret') === false);
check('3B status DTO: no job error text, secret or shell literal returned',
    $cronStatusDto3b !== ''
    && strpos($cronStatusDto3b, "'failed' => \$failed") !== false
    && strpos($cronStatusDto3b, "'error' =>") === false
    && strpos($cronStatusDto3b, 'shell_exec') === false
    && strpos($cronStatusDto3b, 'crontab') === false
    && strpos($cronStatusDto3b, 'bot_token') === false
    && strpos($cronStatusDto3b, 'webhook_secret') === false);

// --- Phase 3B Task 2: cron status, fix and times handlers ---
$cronStatus3b = fnSlice($miniapp, 'mini_admin_cron_status');
$cronFix3b = fnSlice($miniapp, 'mini_admin_cron_fix');
$cronTimesSet3b = fnSlice($miniapp, 'mini_admin_cron_times_set');
checkAdminGate($miniapp, 'mini_admin_cron_status', 'GET');
checkAdminGate($miniapp, 'mini_admin_cron_fix', 'POST');
checkAdminGate($miniapp, 'mini_admin_cron_times_set', 'POST');
$cronDispatch3b = between($miniapp, 'match ($action) {', '};');
check('3B dispatch: three actions registered once and never public',
    substr_count($cronDispatch3b, "'admin_cron_status' => mini_admin_cron_status(\$data, \$method)") === 1
    && substr_count($cronDispatch3b, "'admin_cron_fix' => mini_admin_cron_fix(\$data, \$method)") === 1
    && substr_count($cronDispatch3b, "'admin_cron_times_set' => mini_admin_cron_times_set(\$data, \$method)") === 1
    && strpos(between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];'), 'admin_cron_') === false);
check('3B status: explicit setting columns and shared DTO',
    $cronStatus3b !== ''
    && strpos($cronStatus3b, 'SELECT scorestatus, cronvolumere, on_hold_day, removedayc, volumewarn, balance_value_alert FROM setting LIMIT 1') !== false
    && strpos($cronStatus3b, 'SELECT *') === false
    && strpos($cronStatus3b, 'mini_admin_cron_status_dto(') !== false
    && strpos($cronStatus3b, '$_GET') === false);
check('3B fix: exactly one activecron() op and nothing else bundled',
    $cronFix3b !== ''
    && substr_count($cronFix3b, 'activecron();') === 1
    && strpos($cronFix3b, 'removeCron(') === false
    && strpos($cronFix3b, 'addCronIfNotExists(') === false
    && strpos($cronFix3b, 'crontab') === false
    && strpos($cronFix3b, 'shell_exec(') === false
    && strpos($cronFix3b, 'exec(') === false);
check('3B fix: refreshes the dashboard DTO and audits the actor',
    $cronFix3b !== ''
    && strpos($cronFix3b, 'activecron();') < strpos($cronFix3b, 'mini_admin_cron_status_dto(')
    && strpos($cronFix3b, 'logApiRequest($headers,') !== false
    && strpos($cronFix3b, "'admin_cron_fix'") !== false
    && strpos($cronFix3b, "'actor_id' => \$actorId") !== false);
check('3B times set: allow-listed columns, digits-only bounded scalars',
    $cronTimesSet3b !== ''
    && strpos($cronTimesSet3b, 'mini_admin_cron_times_fields()') !== false
    && strpos($cronTimesSet3b, 'is_string($raw) || is_int($raw)') !== false
    && strpos($cronTimesSet3b, "preg_match('/^\\d{1,10}\$/', trim((string) \$raw)) !== 1") !== false
    && strpos($cronTimesSet3b, '$value > 2147483647') !== false
    && strpos($cronTimesSet3b, 'if ($provided === [])') !== false);
check('3B times set: prepared per-column UPDATE, no generic writer',
    $cronTimesSet3b !== ''
    && strpos($cronTimesSet3b, 'UPDATE setting SET {$column} = :value') !== false
    && strpos($cronTimesSet3b, "bindValue(':value', (string) \$value, PDO::PARAM_STR)") !== false
    && strpos($cronTimesSet3b, 'update("setting"') === false
    && strpos($cronTimesSet3b, 'information_schema') === false
    && strpos($cronTimesSet3b, "\$data['column']") === false
    && strpos($cronTimesSet3b, '$_GET') === false);
check('3B times set: cache cleared, non-secret audit, returns the times DTO',
    $cronTimesSet3b !== ''
    && strpos($cronTimesSet3b, "clearSelectCache('setting')") !== false
    && strpos($cronTimesSet3b, "'fields' => array_keys(\$provided)") !== false
    && strpos($cronTimesSet3b, 'mini_admin_cron_times_dto(') !== false
    && strpos($cronTimesSet3b, "'admin_cron_times_set'") !== false);
check('3B handlers: no idempotency machinery and no client-supplied ids',
    $cronFix3b . $cronTimesSet3b !== ''
    && strpos($cronFix3b . $cronTimesSet3b, 'mini_idempotency') === false
    && strpos($cronFix3b . $cronTimesSet3b, "\$data['user_id']") === false
    && strpos($cronFix3b . $cronTimesSet3b, "\$data['chat_id']") === false);

// --- Phase 3B Task 3: cron DTO types, read hook and mutations ---
$types3b = src($root . '/app-src/src/lib/types.ts');
$queries3b = src($root . '/app-src/src/lib/queries.ts');
$actions3b = src($root . '/app-src/src/lib/admin-actions.ts');
check('3B types: cron status allow-list',
    strpos($types3b, 'export interface AdminCronJob {') !== false
    && strpos($types3b, 'export interface AdminCronTimes {') !== false
    && strpos($types3b, 'export interface AdminCronStatus {') !== false
    && strpos($types3b, "state: 'ok' | 'stale' | 'never' | 'error' | 'disabled'") !== false
    && strpos($types3b, 'command: string | null') !== false
    && strpos($types3b, 'pdo_mysql: boolean | null') !== false);
check('3B queries: one cron status read action',
    strpos($queries3b, "adminCronStatus: () => ['admin', 'cron-status'] as const") !== false
    && strpos($queries3b, 'export function useAdminCronStatus(enabled: boolean)') !== false
    && strpos($queries3b, "'admin_cron_status',") !== false
    && strpos($queries3b, 'queryKey: queryKeys.adminCronStatus()') !== false
    && strpos($queries3b, 'await action<AdminCronStatus>(') !== false);
check('3B admin-actions: fix and times mutations, no idempotency key',
    strpos($actions3b, 'export const CRON_TIME_FIELDS = [') !== false
    && strpos($actions3b, "'cronvolumere', 'on_hold_day', 'removedayc', 'volumewarn', 'balance_value_alert'") !== false
    && strpos($actions3b, 'export async function adminCronFix()') !== false
    && strpos($actions3b, 'export async function adminCronTimesSet(') !== false
    && strpos($actions3b, "'admin_cron_fix',") !== false
    && strpos($actions3b, "'admin_cron_times_set',") !== false
    && strpos(between($actions3b, 'adminCronFix', 'adminCronTimesSet'), 'idempotency_key') === false
    && strpos(between($actions3b, 'adminCronTimesSet', 'return response.obj'), 'idempotency_key') === false);
$cronTimesPayload3b = between($actions3b, 'adminCronTimesSet', "{ method: 'POST' }");
check('3B admin-actions: times payload is validated allow-listed ints only',
    $cronTimesPayload3b !== ''
    && strpos($cronTimesPayload3b, 'for (const field of CRON_TIME_FIELDS)') !== false
    && strpos($cronTimesPayload3b, "payload[field] = requireSettingInt(value, 'Invalid cron time.')") !== false
    && strpos($cronTimesPayload3b, 'Object.keys(payload).length === 0') !== false
    && strpos($cronTimesPayload3b, 'crypto.randomUUID') === false);

// --- Phase 3B Task 4: System tab cron card ---
$cronUi3b = src($root . '/app-src/src/components/admin/admin-cron.tsx');
$adminScreen3b = src($root . '/app-src/src/screens/admin.tsx');
$i18n3b = src($root . '/app-src/src/lib/i18n.tsx');
check('3B cron UI: dispatcher, command, fix, jobs and times testids',
    $cronUi3b !== ''
    && strpos($cronUi3b, 'data-testid="admin-cron"') !== false
    && strpos($cronUi3b, 'data-testid="admin-cron-dispatcher"') !== false
    && strpos($cronUi3b, 'data-testid="admin-cron-command"') !== false
    && strpos($cronUi3b, 'data-testid="admin-cron-fix"') !== false
    && strpos($cronUi3b, 'data-testid="admin-cron-jobs"') !== false
    && strpos($cronUi3b, 'data-testid={`admin-cron-job-${job.job}`}') !== false
    && strpos($cronUi3b, 'data-testid="admin-cron-times"') !== false
    && strpos($cronUi3b, 'data-testid={`admin-cron-time-${field}`}') !== false
    && strpos($cronUi3b, 'data-testid="admin-cron-times-save"') !== false
    && strpos($cronUi3b, 'data-testid="admin-cron-error"') !== false);
check('3B cron UI: pending disables and cache updates after both mutations',
    $cronUi3b !== ''
    && strpos($cronUi3b, 'disabled={fix.isPending}') !== false
    && strpos($cronUi3b, 'disabled={save.isPending}') !== false
    && strpos($cronUi3b, 'queryClient.setQueryData(queryKeys.adminCronStatus(), result)') !== false
    && strpos($cronUi3b, 'parseIntegerInput(') !== false
    && strpos($cronUi3b, 'crypto.randomUUID') === false);
check('3B cron UI: mounted in the System tab beside exports',
    strpos($adminScreen3b, "import { AdminCron } from '../components/admin/admin-cron'") !== false
    && strpos($adminScreen3b, '<AdminCron />') !== false
    && strpos($adminScreen3b, '<AdminExports />') !== false
    && strpos($adminScreen3b, '<AdminCron />') < strpos($adminScreen3b, '<AdminExports />'));
check('3B i18n: cron copy exists in fa and en',
    substr_count($i18n3b, "'admin.cronTitle'") === 2
    && substr_count($i18n3b, "'admin.cronFix'") === 2
    && substr_count($i18n3b, "'admin.cronTimesSave'") === 2
    && substr_count($i18n3b, "'admin.cronTimesSaved'") === 2
    && substr_count($i18n3b, "'admin.cronState.") === 10
    && substr_count($i18n3b, "'admin.cronTime.") === 10);
$usedKeys3b = [];
if (preg_match_all("/'(admin\\.[A-Za-z0-9._]+)'/", $cronUi3b, $used3b)) { $usedKeys3b = array_values(array_unique($used3b[1])); }
$missingKeys3b = [];
foreach ($usedKeys3b as $usedKey3b) { if (substr_count($i18n3b, "'{$usedKey3b}'") !== 2) { $missingKeys3b[] = $usedKey3b; } }
check('3B i18n: every admin.* key used by the cron UI exists in fa and en', $usedKeys3b !== [] && $missingKeys3b === []);

// --- Phase 3B Task 5: smoke coverage (static pin deferred to Task 6 by file ownership) ---
$smoke3b = src($root . '/app-src/tests/smoke-admin.mjs');
check('3B smoke: cron mocks, slow actions and fix/times flow',
    $smoke3b !== ''
    && strpos($smoke3b, "case 'admin_cron_status':") !== false
    && strpos($smoke3b, "case 'admin_cron_fix':") !== false
    && strpos($smoke3b, "case 'admin_cron_times_set':") !== false
    && strpos($smoke3b, 'cronTimesFailOnce') !== false
    && strpos($smoke3b, 'cronTimesSets') !== false
    && strpos($smoke3b, "'admin_cron_fix',") !== false
    && strpos($smoke3b, "'admin_cron_times_set',") !== false
    && strpos($smoke3b, 'task-5-admin-cron') !== false);

// --- Phase 3B Task 6: cross-cutting regression sweep ---
$phase3bHandlers = [
    'admin_cron_status' => ['mini_admin_cron_status', 'GET'],
    'admin_cron_fix' => ['mini_admin_cron_fix', 'POST'],
    'admin_cron_times_set' => ['mini_admin_cron_times_set', 'POST'],
];
$phase3bPublic = between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];');
$phase3bDispatch = between($miniapp, 'match ($action) {', '};');
foreach ($phase3bHandlers as $phase3bAction => [$phase3bFn, $phase3bMethod]) {
    $phase3bSlice = fnSlice($miniapp, $phase3bFn);
    check("3B sweep: {$phase3bAction} dispatched once", substr_count($phase3bDispatch, "'{$phase3bAction}' =>") === 1);
    check("3B sweep: {$phase3bAction} not public", $phase3bPublic !== '' && strpos($phase3bPublic, $phase3bAction) === false);
    check("3B sweep: {$phase3bAction} method-first {$phase3bMethod}", $phase3bSlice !== '' && strpos($phase3bSlice, "if (\$method !== '{$phase3bMethod}')") !== false && strpos($phase3bSlice, "if (\$method !== '{$phase3bMethod}')") < strpos($phase3bSlice, 'mini_admin_context()'));
    check("3B sweep: {$phase3bAction} 403 not_admin then 402 fresh blocked", $phase3bSlice !== '' && strpos($phase3bSlice, "'msg' => 'not_admin'") !== false && strpos($phase3bSlice, "\$ctx['user']['User_Status']") !== false && strpos($phase3bSlice, 'http_response_code(403)') !== false && strpos($phase3bSlice, 'http_response_code(402)') !== false && strpos($phase3bSlice, 'http_response_code(403)') < strpos($phase3bSlice, 'http_response_code(402)'));
    check("3B sweep: {$phase3bAction} never reads client-supplied user or chat id", $phase3bSlice !== '' && strpos($phase3bSlice, "\$data['user_id']") === false && strpos($phase3bSlice, "\$data['chat_id']") === false);
}
$phase3bRegion = between($miniapp, 'function mini_admin_cron_times_fields', 'function mini_admin_panel_credential_fields');
check('3B sweep: no legacy update() writer', $phase3bRegion !== '' && strpos($phase3bRegion, 'update("') === false && strpos($phase3bRegion, "update('") === false);
check('3B sweep: no SELECT * or column discovery', $phase3bRegion !== '' && strpos($phase3bRegion, 'SELECT *') === false && strpos($phase3bRegion, 'information_schema') === false && strpos($phase3bRegion, "\$data['table']") === false && strpos($phase3bRegion, "\$data['column']") === false);
check('3B sweep: no credential columns referenced', $phase3bRegion !== '' && strpos($phase3bRegion, 'webhook_secret') === false && strpos($phase3bRegion, 'oidc_client_secret') === false && strpos($phase3bRegion, 'password_panel') === false && strpos($phase3bRegion, 'url_panel') === false && strpos($phase3bRegion, 'secret_code') === false && strpos($phase3bRegion, 'bot_token') === false && strpos($phase3bRegion, 'walletaddress') === false);
check('3B sweep: no panel driver or Telegram side channel', $phase3bRegion !== '' && strpos($phase3bRegion, 'DataUser(') === false && strpos($phase3bRegion, 'createUser(') === false && strpos($phase3bRegion, 'RemoveUser(') === false && strpos($phase3bRegion, 'sendmessage(') === false && strpos($phase3bRegion, 'telegram(') === false);
check('3B sweep: no raw $_GET and no idempotency machinery', $phase3bRegion !== '' && strpos($phase3bRegion, '$_GET') === false && strpos($phase3bRegion, 'mini_idempotency') === false);
check('3B sweep: fix never expands beyond activecron', $phase3bRegion !== '' && substr_count($phase3bRegion, 'activecron();') === 1 && strpos($phase3bRegion, 'removeCron(') === false && strpos($phase3bRegion, 'addCronIfNotExists(') === false && strpos($phase3bRegion, 'shell_exec(') === false && strpos($phase3bRegion, 'exec(') === false);
check('3B sweep: no cron secret or curl dispatcher command', $phase3bRegion !== '' && strpos($phase3bRegion, 'mirza_cron_configured_secret') === false && strpos($phase3bRegion, 'mirza_cron_dispatcher_curl_command') === false);
$phase3bMissingTimes = [];
foreach (['cronvolumere', 'on_hold_day', 'removedayc', 'volumewarn', 'balance_value_alert'] as $phase3bColumn) {
    if (strpos($cronTimesFields3b, "'{$phase3bColumn}' => '{$phase3bColumn}'") === false || strpos($cronStatus3b, $phase3bColumn) === false) {
        $phase3bMissingTimes[] = $phase3bColumn;
    }
}
check('3B sweep: every time field is allow-listed and status-reported', $phase3bMissingTimes === []);

// --- Phase 3B Task 7: browser matrix ---
$browserSrc3b = src($root . '/tests/browser_mode_regression.php');
$authedLine3b = between($browserSrc3b, '$authedActions = [', '];');
check('3B browser authed: three cron actions', strpos($authedLine3b, "'admin_cron_status'") !== false && strpos($authedLine3b, "'admin_cron_fix'") !== false && strpos($authedLine3b, "'admin_cron_times_set'") !== false);
check('3B browser count labels refreshed to 106 authed / 113 token-less', strpos($browserSrc3b, '7 public -> 200, 145 authed -> 403') !== false && strpos($browserSrc3b, 'all 145 authed actions') !== false && strpos($browserSrc3b, 'all 152 token-less -> 403') !== false && strpos($browserSrc3b, 'all 152 actions') !== false && preg_match_all("/'[A-Za-z0-9_]+'/", $authedLine3b) === 145);

// --- Phase 3C Task 1: credential catalog, hints and masked DTO ---
$panelCredFields3c = fnSlice($miniapp, 'mini_admin_panel_credential_fields');
$panelSecretHint3c = fnSlice($miniapp, 'mini_admin_secret_hint');
$panelUrlHint3c = fnSlice($miniapp, 'mini_admin_panel_url_hint');
$panelCredDto3c = fnSlice($miniapp, 'mini_admin_panel_credentials_dto');
$panelSchema3c = src($root . '/db/tables/marzban_panel.php');
check('3C credential fields: exactly the four write-only panel columns',
    $panelCredFields3c !== ''
    && substr_count($panelCredFields3c, "=> '") === 4
    && strpos($panelCredFields3c, "'url_panel' => 'url_panel'") !== false
    && strpos($panelCredFields3c, "'username_panel' => 'username_panel'") !== false
    && strpos($panelCredFields3c, "'password_panel' => 'password_panel'") !== false
    && strpos($panelCredFields3c, "'secret_code' => 'secret_code'") !== false
    && strpos($panelCredFields3c, 'bot_token') === false
    && strpos($panelCredFields3c, 'webhook_secret') === false);
check('3C credential fields: every column exists in the marzban_panel schema',
    $panelSchema3c !== ''
    && strpos($panelSchema3c, 'url_panel') !== false
    && strpos($panelSchema3c, 'username_panel') !== false
    && strpos($panelSchema3c, 'password_panel') !== false
    && strpos($panelSchema3c, 'secret_code') !== false);
check('3C secret hint: last-4 only and fully masked at <= 4 chars',
    $panelSecretHint3c !== ''
    && strpos($panelSecretHint3c, 'mb_strlen($trimmed) > 4') !== false
    && strpos($panelSecretHint3c, 'mb_substr($trimmed, -4)') !== false
    && strpos($panelSecretHint3c, "'••••' . \$last4") !== false
    && strpos($panelSecretHint3c, 'return $value') === false);
check('3C URL hint: host only, never userinfo/path/query',
    $panelUrlHint3c !== ''
    && strpos($panelUrlHint3c, 'parse_url(trim($url), PHP_URL_HOST)') !== false
    && strpos($panelUrlHint3c, "'••••@' . \$host") !== false
    && strpos($panelUrlHint3c, 'PHP_URL_USER') === false
    && strpos($panelUrlHint3c, 'PHP_URL_PASS') === false
    && strpos($panelUrlHint3c, 'PHP_URL_PATH') === false
    && strpos($panelUrlHint3c, 'PHP_URL_QUERY') === false
    && strpos($panelUrlHint3c, 'return $url') === false);
check('3C credentials DTO: configured/hint allow-list only, no raw values',
    $panelCredDto3c !== ''
    && strpos($panelCredDto3c, 'foreach (mini_admin_panel_credential_fields() as $key => $column)') !== false
    && substr_count($panelCredDto3c, "'configured' =>") === 1
    && substr_count($panelCredDto3c, "'hint' =>") === 1
    && strpos($panelCredDto3c, "'value' =>") === false
    && strpos($panelCredDto3c, 'SELECT') === false
    && strpos($panelCredDto3c, 'datelogin') === false);

// --- Phase 3C Task 2: credential get/set handlers ---
$panelCredGet3c = fnSlice($miniapp, 'mini_admin_panel_credentials_get');
$panelCredSet3c = fnSlice($miniapp, 'mini_admin_panel_credentials_set');
checkAdminGate($miniapp, 'mini_admin_panel_credentials_get', 'GET');
checkAdminGate($miniapp, 'mini_admin_panel_credentials_set', 'POST');
$panelCredDispatch3c = between($miniapp, 'match ($action) {', '};');
check('3C dispatch: two actions registered once and never public',
    substr_count($panelCredDispatch3c, "'admin_panel_credentials_get' => mini_admin_panel_credentials_get(\$data, \$method)") === 1
    && substr_count($panelCredDispatch3c, "'admin_panel_credentials_set' => mini_admin_panel_credentials_set(\$data, \$method)") === 1
    && strpos(between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];'), 'admin_panel_credentials') === false);
check('3C get: explicit credential columns for one panel, shared DTO',
    $panelCredGet3c !== ''
    && strpos($panelCredGet3c, 'SELECT name_panel, url_panel, username_panel, password_panel, secret_code FROM marzban_panel WHERE name_panel = :panel_name LIMIT 1') !== false
    && strpos($panelCredGet3c, 'SELECT *') === false
    && strpos($panelCredGet3c, 'mini_admin_panel_credentials_dto($row)') !== false
    && strpos($panelCredGet3c, '$_GET') === false
    && strpos($panelCredGet3c, 'PDO::PARAM_STR') !== false);
check('3C get/set: unknown panel is 404, bad panel name is 422',
    $panelCredGet3c . $panelCredSet3c !== ''
    && substr_count($panelCredGet3c . $panelCredSet3c, 'http_response_code(404)') === 3
    && substr_count($panelCredGet3c . $panelCredSet3c, "'msg' => 'not_found'") === 3
    && strpos($panelCredGet3c, "\$panelName === '' || strlen(\$panelName) > 200") !== false
    && strpos($panelCredSet3c, "\$panelName === '' || strlen(\$panelName) > 200") !== false
    && strpos($panelCredGet3c, 'http_response_code(422)') !== false);
check('3C set: allow-list drives column names, never request input',
    $panelCredSet3c !== ''
    && strpos($panelCredSet3c, '$fields = mini_admin_panel_credential_fields();') !== false
    && strpos($panelCredSet3c, 'foreach ($fields as $key => $column)') !== false
    && strpos($panelCredSet3c, '$data[' . "'column'" . ']') === false
    && strpos($panelCredSet3c, '$data[' . "'table'" . ']') === false
    && strpos($panelCredSet3c, 'information_schema') === false);
check('3C set: clear wins over the submitted value and skips its validation',
    $panelCredSet3c !== ''
    && strpos($panelCredSet3c, "filter_var(\$data['clear_' . \$key] ?? false, FILTER_VALIDATE_BOOLEAN)") !== false
    && strpos($panelCredSet3c, '$writes[$column] = null;') !== false
    && strpos($panelCredSet3c, "filter_var(\$data['clear_' . \$key] ?? false, FILTER_VALIDATE_BOOLEAN)") < strpos($panelCredSet3c, "str_starts_with(trim(\$value), '••••')"));
check('3C set: absent and empty keep the stored secret',
    $panelCredSet3c !== ''
    && strpos($panelCredSet3c, 'if (!array_key_exists($key, $data)) {') !== false
    && strpos($panelCredSet3c, "if (trim(\$value) === '') {") !== false);
check('3C set: mask-prefixed value is 422 and can never be stored',
    $panelCredSet3c !== ''
    && strpos($panelCredSet3c, "str_starts_with(trim(\$value), '••••')") !== false
    && strpos($panelCredSet3c, "str_starts_with(trim(\$value), '••••')") < strpos($panelCredSet3c, '$writes[$column] = $value')
    && strpos($panelCredSet3c, 'http_response_code(422)') !== false);
check('3C set: prepared per-field UPDATE with NULL clear',
    $panelCredSet3c !== ''
    && strpos($panelCredSet3c, 'UPDATE marzban_panel SET {$column} = :value WHERE name_panel = :panel_name') !== false
    && strpos($panelCredSet3c, "bindValue(':value', null, PDO::PARAM_NULL)") !== false
    && strpos($panelCredSet3c, "bindValue(':value', \$value, PDO::PARAM_STR)") !== false
    && strpos($panelCredSet3c, "bindValue(':panel_name', \$panelName, PDO::PARAM_STR)") !== false
    && strpos($panelCredSet3c, 'update("marzban_panel"') === false);
check('3C set: existence checked before any UPDATE',
    $panelCredSet3c !== ''
    && strpos($panelCredSet3c, 'WHERE name_panel = :panel_name LIMIT 1') < strpos($panelCredSet3c, 'UPDATE marzban_panel SET {$column}'));
check('3C set: panel session invalidated and select cache cleared',
    $panelCredSet3c !== ''
    && strpos($panelCredSet3c, "array_intersect(array_keys(\$writes), ['url_panel', 'username_panel', 'password_panel'])") !== false
    && strpos($panelCredSet3c, 'UPDATE marzban_panel SET datelogin = NULL WHERE name_panel = :panel_name') !== false
    && strpos($panelCredSet3c, "clearSelectCache('marzban_panel')") !== false);
check('3C set: non-secret audit only, returns the masked DTO',
    $panelCredSet3c !== ''
    && strpos($panelCredSet3c, "if (\$writes !== []) {") !== false
    && strpos($panelCredSet3c, "'fields' => array_keys(\$writes)") !== false
    && strpos($panelCredSet3c, "'cleared' => \$cleared") !== false
    && strpos($panelCredSet3c, "'actor_id' => \$actorId") !== false
    && strpos($panelCredSet3c, "'admin_panel_credentials_set'") !== false
    && preg_match('~logApiRequest\([^;]*\$(value|hint)~', $panelCredSet3c) === 0
    && strpos($panelCredSet3c, 'mini_admin_panel_credentials_dto($row)') !== false);
check('3C set: no response line echoes a submitted or stored value',
    $panelCredSet3c !== ''
    && preg_match('~echo[^;]*\$(value|writes|cleared)~', $panelCredSet3c) === 0);
check('3C handlers: no idempotency machinery and no client-supplied ids',
    $panelCredGet3c . $panelCredSet3c !== ''
    && strpos($panelCredGet3c . $panelCredSet3c, 'mini_idempotency') === false
    && strpos($panelCredGet3c . $panelCredSet3c, "\$data['user_id']") === false
    && strpos($panelCredGet3c . $panelCredSet3c, "\$data['chat_id']") === false);

// --- Phase 3C Task 3: credential types, read hook and set mutation ---
$types3c = src($root . '/app-src/src/lib/types.ts');
$queries3c = src($root . '/app-src/src/lib/queries.ts');
$actions3c = src($root . '/app-src/src/lib/admin-actions.ts');
check('3C types: masked credential allow-list',
    strpos($types3c, 'export interface AdminCredentialField {') !== false
    && strpos($types3c, 'export interface AdminPanelCredentials {') !== false
    && strpos($types3c, 'configured: boolean') !== false
    && strpos($types3c, 'hint: string') !== false
    && strpos($types3c, 'url_panel: AdminCredentialField') !== false
    && strpos($types3c, 'username_panel: AdminCredentialField') !== false
    && strpos($types3c, 'password_panel: AdminCredentialField') !== false
    && strpos($types3c, 'secret_code: AdminCredentialField') !== false);
check('3C queries: one per-panel credential read action',
    strpos($queries3c, "adminPanelCredentials: (panelName: string) => ['admin', 'panel-credentials', panelName] as const") !== false
    && strpos($queries3c, 'export function useAdminPanelCredentials(panelName: string)') !== false
    && strpos($queries3c, "'admin_panel_credentials_get',") !== false
    && strpos($queries3c, '{ panel_name: panelName }') !== false
    && strpos($queries3c, 'queryKey: queryKeys.adminPanelCredentials(panelName)') !== false
    && strpos($queries3c, "enabled: panelName !== '',") !== false);
check('3C admin-actions: set mutation is unkeyed and bounded per field',
    strpos($actions3c, 'export const PANEL_CREDENTIAL_FIELDS = [') !== false
    && strpos($actions3c, "'url_panel', 'username_panel', 'password_panel', 'secret_code'") !== false
    && strpos($actions3c, 'export const PANEL_CREDENTIAL_MAX') !== false
    && strpos($actions3c, 'export async function adminPanelCredentialsSet(') !== false
    && strpos($actions3c, "'admin_panel_credentials_set',") !== false
    && strpos(between($actions3c, 'adminPanelCredentialsSet', 'return response.obj'), 'idempotency_key') === false);
$credPayload3c = between($actions3c, 'adminPanelCredentialsSet', "{ method: 'POST' }");
check('3C admin-actions: clear wins, mask rejected, partial payload',
    $credPayload3c !== ''
    && strpos($credPayload3c, 'if (clears[field]) {') !== false
    && strpos($credPayload3c, 'payload[`clear_${field}`] = true') !== false
    && strpos($credPayload3c, 'continue') !== false
    && strpos($credPayload3c, "startsWith('••••')") !== false
    && strpos($credPayload3c, 'value.trim() ===') !== false
    && strpos($credPayload3c, 'value.length > PANEL_CREDENTIAL_MAX[field]') !== false
    && strpos($credPayload3c, 'Object.keys(payload).length === 1') !== false
    && strpos($credPayload3c, 'crypto.randomUUID') === false);

// --- Phase 3C Task 4: Panels tab credential editor ---
$panelsUi3c = src($root . '/app-src/src/components/admin/admin-panels.tsx');
$i18n3c = src($root . '/app-src/src/lib/i18n.tsx');
check('3C panels UI: credential editor testids and per-field controls',
    $panelsUi3c !== ''
    && strpos($panelsUi3c, 'data-testid="admin-panel-credentials-open"') !== false
    && strpos($panelsUi3c, 'data-testid="admin-panel-credentials"') !== false
    && strpos($panelsUi3c, 'data-testid={`admin-panel-credential-hint-${field}`}') !== false
    && strpos($panelsUi3c, 'data-testid={`admin-panel-credential-input-${field}`}') !== false
    && strpos($panelsUi3c, 'data-testid={`admin-panel-credential-clear-${field}`}') !== false
    && strpos($panelsUi3c, 'data-testid="admin-panel-credentials-save"') !== false
    && strpos($panelsUi3c, 'data-testid="admin-panel-credentials-error"') !== false);
check('3C panels UI: inputs start empty, never prefilled from a hint',
    $panelsUi3c !== ''
    && strpos($panelsUi3c, 'defaultValue') === false
    && strpos($panelsUi3c, 'placeholder={hint}') === false
    && strpos($panelsUi3c, 'value={values[field]}') !== false
    && strpos($panelsUi3c, 'disabled={clears[field]}') !== false);
check('3C panels UI: saves the whole editor state and refreshes the masked DTO',
    $panelsUi3c !== ''
    && strpos($panelsUi3c, 'adminPanelCredentialsSet(panelName, values, clears)') !== false
    && strpos($panelsUi3c, 'queryClient.setQueryData(queryKeys.adminPanelCredentials(panelName), result)') !== false
    && strpos($panelsUi3c, 'disabled={save.isPending || !hasChanges}') !== false
    && strpos($panelsUi3c, 'crypto.randomUUID') === false);
check('3C i18n: credential copy exists in fa and en',
    substr_count($i18n3c, "'admin.credentialsTitle'") === 2
    && substr_count($i18n3c, "'admin.credentialsSave'") === 2
    && substr_count($i18n3c, "'admin.credentialsSaved'") === 2
    && substr_count($i18n3c, "'admin.credentialsKeepHint'") === 2
    && substr_count($i18n3c, "'admin.credentialsClear'") === 2
    && substr_count($i18n3c, "'admin.credentialField.") === 8);
$usedKeys3c = [];
if (preg_match_all("/'(admin\\.[A-Za-z0-9._]+)'/", $panelsUi3c, $used3c)) { $usedKeys3c = array_values(array_unique($used3c[1])); }
$missingKeys3c = [];
foreach ($usedKeys3c as $usedKey3c) { if (substr_count($i18n3c, "'{$usedKey3c}'") !== 2) { $missingKeys3c[] = $usedKey3c; } }
check('3C i18n: every admin.* key used by the credential editor exists in fa and en', $usedKeys3c !== [] && $missingKeys3c === []);

// --- Phase 3C Task 5: smoke coverage (deferred to Task 6 by file ownership) ---
$smoke3c = src($root . '/app-src/tests/smoke-admin.mjs');
check('3C smoke: credential mocks, slow action and clear/422 flow',
    $smoke3c !== ''
    && strpos($smoke3c, "case 'admin_panel_credentials_get':") !== false
    && strpos($smoke3c, "case 'admin_panel_credentials_set':") !== false
    && strpos($smoke3c, 'panelCredentialFailOnce') !== false
    && strpos($smoke3c, 'panelCredentialSets') !== false
    && strpos($smoke3c, "'admin_panel_credentials_set',") !== false
    && strpos($smoke3c, 'task-5-admin-panel-credentials') !== false);

// --- Phase 3C Task 6: cross-cutting regression sweep ---
$phase3cHandlers = [
    'admin_panel_credentials_get' => ['mini_admin_panel_credentials_get', 'GET'],
    'admin_panel_credentials_set' => ['mini_admin_panel_credentials_set', 'POST'],
];
$phase3cPublic = between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];');
$phase3cDispatch = between($miniapp, 'match ($action) {', '};');
foreach ($phase3cHandlers as $phase3cAction => [$phase3cFn, $phase3cMethod]) {
    $phase3cSlice = fnSlice($miniapp, $phase3cFn);
    check("3C sweep: {$phase3cAction} dispatched once", substr_count($phase3cDispatch, "'{$phase3cAction}' =>") === 1);
    check("3C sweep: {$phase3cAction} not public", $phase3cPublic !== '' && strpos($phase3cPublic, $phase3cAction) === false);
    check("3C sweep: {$phase3cAction} method-first {$phase3cMethod}", $phase3cSlice !== '' && strpos($phase3cSlice, "if (\$method !== '{$phase3cMethod}')") !== false && strpos($phase3cSlice, "if (\$method !== '{$phase3cMethod}')") < strpos($phase3cSlice, 'mini_admin_context()'));
    check("3C sweep: {$phase3cAction} 403 not_admin then 402 fresh blocked", $phase3cSlice !== '' && strpos($phase3cSlice, "'msg' => 'not_admin'") !== false && strpos($phase3cSlice, "\$ctx['user']['User_Status']") !== false && strpos($phase3cSlice, 'http_response_code(403)') !== false && strpos($phase3cSlice, 'http_response_code(402)') !== false && strpos($phase3cSlice, 'http_response_code(403)') < strpos($phase3cSlice, 'http_response_code(402)'));
    check("3C sweep: {$phase3cAction} never reads client-supplied user or chat id", $phase3cSlice !== '' && strpos($phase3cSlice, "\$data['user_id']") === false && strpos($phase3cSlice, "\$data['chat_id']") === false);
}
$phase3cRegion = between($miniapp, 'function mini_admin_panel_credential_fields', 'function mini_admin_panel_type_credentials');
check('3C sweep: no legacy update() writer', $phase3cRegion !== '' && strpos($phase3cRegion, 'update("') === false && strpos($phase3cRegion, "update('") === false);
check('3C sweep: no SELECT * or column discovery', $phase3cRegion !== '' && strpos($phase3cRegion, 'SELECT *') === false && strpos($phase3cRegion, 'information_schema') === false && strpos($phase3cRegion, "\$data['table']") === false && strpos($phase3cRegion, "\$data['column']") === false);
check('3C sweep: panel credentials only, no other credential group', $phase3cRegion !== '' && strpos($phase3cRegion, 'webhook_secret') === false && strpos($phase3cRegion, 'oidc_client_secret') === false && strpos($phase3cRegion, 'bot_token') === false && strpos($phase3cRegion, 'walletaddress') === false && strpos($phase3cRegion, 'admin.password') === false && strpos($phase3cRegion, 'PaySetting') === false && strpos($phase3cRegion, 'botsaz') === false);
check('3C sweep: no main bot config key', $phase3cRegion !== '' && strpos($phase3cRegion, 'config.php') === false && strpos($phase3cRegion, '$bot_token') === false && strpos($phase3cRegion, '$APIKEY') === false);
check('3C sweep: no Telegram or panel-driver side channel', $phase3cRegion !== '' && strpos($phase3cRegion, 'DataUser(') === false && strpos($phase3cRegion, 'createUser(') === false && strpos($phase3cRegion, 'RemoveUser(') === false && strpos($phase3cRegion, 'sendmessage(') === false && strpos($phase3cRegion, 'telegram(') === false);
check('3C sweep: no raw $_GET and no idempotency machinery', $phase3cRegion !== '' && strpos($phase3cRegion, '$_GET') === false && strpos($phase3cRegion, 'mini_idempotency') === false);
check('3C sweep: no error_log of credential data', $phase3cRegion !== '' && strpos($phase3cRegion, 'error_log') === false && strpos($phase3cRegion, 'var_dump') === false && strpos($phase3cRegion, 'print_r') === false);
check('3C sweep: one prepared per-field UPDATE and a NULL clear path', $phase3cRegion !== '' && substr_count($phase3cRegion, 'UPDATE marzban_panel SET {$column} = :value WHERE name_panel = :panel_name') === 1 && strpos($phase3cRegion, 'PDO::PARAM_NULL') !== false && strpos($phase3cRegion, 'PDO::PARAM_STR') !== false);
check('3C sweep: clear precedes mask rejection in the loop', $phase3cRegion !== '' && strpos($phase3cRegion, "filter_var(\$data['clear_' . \$key] ?? false, FILTER_VALIDATE_BOOLEAN)") < strpos($phase3cRegion, "str_starts_with(trim(\$value), '••••')"));
check('3C sweep: the audit slice never carries a value or hint', $phase3cRegion !== '' && preg_match('~logApiRequest\([^;]*\$(value|hint)~', $phase3cRegion) === 0 && strpos($phase3cRegion, "'actor_id' => \$actorId") !== false);
check('3C sweep: the DTO carries configured and hint only', $panelCredDto3c !== '' && substr_count($panelCredDto3c, "'configured' =>") === 1 && substr_count($panelCredDto3c, "'hint' =>") === 1 && strpos($panelCredDto3c, "'value' =>") === false);
$phase3cMissing = [];
foreach (['url_panel', 'username_panel', 'password_panel', 'secret_code'] as $phase3cColumn) {
    if (strpos($panelCredFields3c, "'{$phase3cColumn}' => '{$phase3cColumn}'") === false || strpos($panelCredGet3c, $phase3cColumn) === false) {
        $phase3cMissing[] = $phase3cColumn;
    }
}
check('3C sweep: every credential field is allow-listed and read-reported', $phase3cMissing === []);

// --- Phase 3C Task 7: browser matrix ---
$browserSrc3c = src($root . '/tests/browser_mode_regression.php');
$authedLine3c = between($browserSrc3c, '$authedActions = [', '];');
check('3C browser authed: two panel credential actions', strpos($authedLine3c, "'admin_panel_credentials_get'") !== false && strpos($authedLine3c, "'admin_panel_credentials_set'") !== false);
check('3C browser count labels refreshed to 108 authed / 115 token-less', strpos($browserSrc3c, '7 public -> 200, 145 authed -> 403') !== false && strpos($browserSrc3c, 'all 145 authed actions') !== false && strpos($browserSrc3c, 'all 152 token-less -> 403') !== false && strpos($browserSrc3c, 'all 152 actions') !== false && preg_match_all("/'[A-Za-z0-9_]+'/", $authedLine3c) === 145);

// --- Phase 3D Task 1: gateway credential catalog, masked DTO and read helper ---
$gwCredFields3d = fnSlice($miniapp, 'mini_admin_gateway_credential_fields');
$gwCredDto3d = fnSlice($miniapp, 'mini_admin_gateway_credentials_dto');
$gwCredRead3d = fnSlice($miniapp, 'mini_admin_gateway_credentials_read');
$gwPaySchema3d = src($root . '/db/tables/PaySetting.php');
check('3D credential catalog: exactly the variza token and webhook secret',
    $gwCredFields3d !== ''
    && strpos($gwCredFields3d, "'variza' => [") !== false
    && strpos($gwCredFields3d, "'variza_api_token' => 'variza_api_token'") !== false
    && strpos($gwCredFields3d, "'variza_webhook_secret' => 'variza_webhook_secret'") !== false
    && substr_count($gwCredFields3d, "=> '") === 2
    && strpos($gwCredFields3d, "'bot_token'") === false
    && strpos($gwCredFields3d, "'password'") === false
    && strpos($gwCredFields3d, "'merchant") === false
    && strpos($gwCredFields3d, "'walletaddress'") === false
    && strpos($gwCredFields3d, "'CartDirect'") === false);
check('3D credential catalog: every NamePay is a seeded PaySetting key with a NOT NULL value',
    $gwPaySchema3d !== ''
    && strpos($gwPaySchema3d, "'variza_api_token' => '0'") !== false
    && strpos($gwPaySchema3d, "'variza_webhook_secret' => '0'") !== false
    && strpos($gwPaySchema3d, 'ValuePay TEXT') !== false
    && strpos($gwPaySchema3d, 'NOT NULL') !== false);
check('3D credentials DTO: configured/hint only, reuses the 3C hint, 0 sentinel unset',
    $gwCredDto3d !== ''
    && strpos($gwCredDto3d, 'foreach (mini_admin_gateway_credential_fields()[$gateway] as $field => $namePay)') !== false
    && substr_count($gwCredDto3d, "'configured' =>") === 1
    && substr_count($gwCredDto3d, "'hint' =>") === 1
    && strpos($gwCredDto3d, 'mini_admin_secret_hint($value)') !== false
    && strpos($gwCredDto3d, "\$trimmed !== '0'") !== false
    && strpos($gwCredDto3d, "'value' =>") === false
    && strpos($gwCredDto3d, 'ValuePay') === false
    && strpos($gwCredDto3d, 'SELECT') === false);
check('3D credential read: allow-listed PaySetting keys, placeholders from the map',
    $gwCredRead3d !== ''
    && strpos($gwCredRead3d, 'SELECT NamePay, ValuePay FROM PaySetting WHERE NamePay IN ({$placeholders})') !== false
    && strpos($gwCredRead3d, 'array_values(mini_admin_gateway_credential_fields()[$gateway])') !== false
    && strpos($gwCredRead3d, "array_fill(0, count(\$names), '?')") !== false
    && strpos($gwCredRead3d, '$stmt->execute($names)') !== false
    && strpos($gwCredRead3d, 'mini_admin_gateway_credentials_dto($gateway, $values)') !== false
    && strpos($gwCredRead3d, 'SELECT *') === false
    && strpos($gwCredRead3d, 'information_schema') === false);

// --- Phase 3D Task 2: gateway credential get/set handlers ---
$gwGet3d = fnSlice($miniapp, 'mini_admin_gateway_credentials_get');
$gwSet3d = fnSlice($miniapp, 'mini_admin_gateway_credentials_set');
$gwWrite3d = fnSlice($miniapp, 'mini_admin_gateway_credential_write');
checkAdminGate($miniapp, 'mini_admin_gateway_credentials_get', 'GET');
checkAdminGate($miniapp, 'mini_admin_gateway_credentials_set', 'POST');
$gwDispatch3d = between($miniapp, 'match ($action) {', '};');
check('3D dispatch: two actions registered once and never public',
    substr_count($gwDispatch3d, "'admin_gateway_credentials_get' => mini_admin_gateway_credentials_get(\$data, \$method)") === 1
    && substr_count($gwDispatch3d, "'admin_gateway_credentials_set' => mini_admin_gateway_credentials_set(\$data, \$method)") === 1
    && strpos(between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];'), 'admin_gateway_credentials') === false);
check('3D get: catalog gateway only, masked read, no SELECT *',
    $gwGet3d !== ''
    && strpos($gwGet3d, "\$gateway = trim(mini_scalar_str(\$data, 'gateway_name'))") !== false
    && strpos($gwGet3d, 'strlen($gateway) > 50') !== false
    && strpos($gwGet3d, '!isset(mini_admin_gateway_credential_fields()[$gateway])') !== false
    && strpos($gwGet3d, 'mini_admin_gateway_credentials_read($pdo, $gateway)') !== false
    && strpos($gwGet3d, 'SELECT *') === false
    && strpos($gwGet3d, "\$data['user_id']") === false
    && strpos($gwGet3d, "\$data['chat_id']") === false);
check('3D set: unknown gateway is 422 before any write',
    $gwSet3d !== ''
    && strpos($gwSet3d, '!isset(mini_admin_gateway_credential_fields()[$gateway])') !== false
    && strpos($gwSet3d, '!isset(mini_admin_gateway_credential_fields()[$gateway])') < strpos($gwSet3d, 'foreach ($writes as $namePay => $value)')
    && strpos($gwSet3d, 'http_response_code(422)') !== false);
check('3D set: clear wins and skips mask/value validation',
    $gwSet3d !== ''
    && strpos($gwSet3d, "filter_var(\$data['clear_' . \$field] ?? false, FILTER_VALIDATE_BOOLEAN)") !== false
    && strpos($gwSet3d, "\$writes[\$namePay] = '';") !== false
    && strpos($gwSet3d, "\$writes[\$namePay] = '';") < strpos($gwSet3d, "str_starts_with(\$value, '••••')")
    && strpos($gwSet3d, 'PDO::PARAM_NULL') === false);
check('3D set: absent/empty keep, mask is 422, value trimmed and capped at 4096',
    $gwSet3d !== ''
    && strpos($gwSet3d, 'if (!array_key_exists($field, $data)) {') !== false
    && strpos($gwSet3d, '$value = trim((string) $raw);') !== false
    && strpos($gwSet3d, "if (\$value === '') {") !== false
    && strpos($gwSet3d, "str_starts_with(\$value, '••••')") < strpos($gwSet3d, 'strlen($value) > 4096'));
check('3D write: allow-listed UPDATE then defensive INSERT IGNORE, never update()',
    $gwWrite3d !== ''
    && strpos($gwWrite3d, 'UPDATE PaySetting SET ValuePay = :value WHERE NamePay = :namepay') !== false
    && strpos($gwWrite3d, 'SELECT COUNT(*) FROM PaySetting WHERE NamePay = :namepay') !== false
    && strpos($gwWrite3d, 'INSERT IGNORE INTO PaySetting (NamePay, ValuePay) VALUES (:namepay, :value)') !== false
    && strpos($gwWrite3d, 'update("') === false
    && strpos($gwWrite3d, 'information_schema') === false);
check('3D set: cache cleared and non-secret audit only',
    $gwSet3d !== ''
    && strpos($gwSet3d, "clearSelectCache('PaySetting')") !== false
    && strpos($gwSet3d, "'gateway' => \$gateway") !== false
    && strpos($gwSet3d, "'fields' => array_keys(\$writes)") !== false
    && strpos($gwSet3d, "'cleared' => \$cleared") !== false
    && strpos($gwSet3d, "'actor_id' => \$actorId") !== false
    && strpos($gwSet3d, "'admin_gateway_credentials_set'") !== false
    && preg_match('~logApiRequest\([^;]*\$(value|hint)~', $gwSet3d) === 0
    && strpos($gwSet3d, 'mini_admin_gateway_credentials_read($pdo, $gateway)') !== false);
check('3D set: no response line echoes a submitted value',
    $gwSet3d !== '' && preg_match('~echo[^;]*\$(value|writes|cleared)~', $gwSet3d) === 0);
check('3D handlers: no idempotency machinery and no credential read in the write handler',
    $gwGet3d . $gwSet3d !== ''
    && strpos($gwGet3d . $gwSet3d, 'mini_idempotency') === false
    && strpos($gwSet3d, 'SELECT NamePay, ValuePay') === false);

// --- Phase 3D Task 3: gateway credential types, read hook and set mutation ---
$types3d = src($root . '/app-src/src/lib/types.ts');
$queries3d = src($root . '/app-src/src/lib/queries.ts');
$actions3d = src($root . '/app-src/src/lib/admin-actions.ts');
check('3D types: masked gateway DTO reuses AdminCredentialField',
    strpos($types3d, 'export interface AdminGatewayCredentials {') !== false
    && strpos($types3d, 'gateway: string') !== false
    && strpos($types3d, 'fields: Record<string, AdminCredentialField>') !== false);
check('3D queries: one gateway credential read hook',
    strpos($queries3d, "adminGatewayCredentials: (gateway: string) => ['admin', 'gateway-credentials', gateway] as const") !== false
    && strpos($queries3d, 'export function useAdminGatewayCredentials(gateway: string)') !== false
    && strpos($queries3d, "'admin_gateway_credentials_get',") !== false
    && strpos($queries3d, '{ gateway_name: gateway }') !== false
    && strpos($queries3d, 'queryKey: queryKeys.adminGatewayCredentials(gateway)') !== false
    && strpos($queries3d, "enabled: gateway !== '',") !== false);
check('3D admin-actions: unkeyed gateway set with a shared catalog and bound',
    strpos($actions3d, 'export const GATEWAY_CREDENTIAL_FIELDS = {') !== false
    && strpos($actions3d, "variza: ['variza_api_token', 'variza_webhook_secret']") !== false
    && strpos($actions3d, 'export const GATEWAY_CREDENTIAL_MAX = 4096') !== false
    && strpos($actions3d, 'export async function adminGatewayCredentialsSet(') !== false
    && strpos($actions3d, "'admin_gateway_credentials_set',") !== false
    && strpos(between($actions3d, 'adminGatewayCredentialsSet', 'return response.obj'), 'idempotency_key') === false);
$gwPayload3d = between($actions3d, 'adminGatewayCredentialsSet', "{ method: 'POST' }");
check('3D admin-actions: clear wins, mask rejected, untouched fields omitted',
    $gwPayload3d !== ''
    && strpos($gwPayload3d, 'if (clears[field]) {') !== false
    && strpos($gwPayload3d, 'payload[`clear_${field}`] = true') !== false
    && strpos($gwPayload3d, 'continue') !== false
    && strpos($gwPayload3d, "startsWith('••••')") !== false
    && strpos($gwPayload3d, 'value.trim() ===') !== false
    && strpos($gwPayload3d, 'value.length > GATEWAY_CREDENTIAL_MAX') !== false
    && strpos($gwPayload3d, 'Object.keys(payload).length === 1') !== false
    && strpos($gwPayload3d, 'crypto.randomUUID') === false);

// --- Phase 3D Task 4: Gateways tab credential editor ---
$gwUi3d = src($root . '/app-src/src/components/admin/admin-gateway-credentials.tsx');
$adminScreen3d = src($root . '/app-src/src/screens/admin.tsx');
$i18n3d = src($root . '/app-src/src/lib/i18n.tsx');
check('3D gateways tab mounts the credential editor',
    $adminScreen3d !== ''
    && strpos($adminScreen3d, "import { AdminGatewayCredentials } from '../components/admin/admin-gateway-credentials'") !== false
    && strpos($adminScreen3d, "id: 'gateways'") !== false
    && strpos($adminScreen3d, "'admin.tabGateways'") !== false
    && strpos($adminScreen3d, '<AdminGatewayCredentials />') !== false);
check('3D gateway UI: per-field testids and controls',
    $gwUi3d !== ''
    && strpos($gwUi3d, 'data-testid="admin-gateway-credentials"') !== false
    && strpos($gwUi3d, 'data-testid={`admin-gateway-credential-hint-${field}`}') !== false
    && strpos($gwUi3d, 'data-testid={`admin-gateway-credential-input-${field}`}') !== false
    && strpos($gwUi3d, 'data-testid={`admin-gateway-credential-clear-${field}`}') !== false
    && strpos($gwUi3d, 'data-testid="admin-gateway-credentials-save"') !== false
    && strpos($gwUi3d, 'data-testid="admin-gateway-credentials-error"') !== false);
check('3D gateway UI: inputs start empty, clear disables, save refreshes the masked DTO',
    $gwUi3d !== ''
    && strpos($gwUi3d, 'defaultValue') === false
    && strpos($gwUi3d, 'placeholder={hint}') === false
    && strpos($gwUi3d, 'credentials.data?.fields[field]?.configured') !== false
    && strpos($gwUi3d, "value={values[field] ?? ''}") !== false
    && strpos($gwUi3d, 'disabled={clears[field]}') !== false
    && strpos($gwUi3d, 'adminGatewayCredentialsSet(gateway, values, clears)') !== false
    && strpos($gwUi3d, 'queryClient.setQueryData(queryKeys.adminGatewayCredentials(gateway), result)') !== false
    && strpos($gwUi3d, 'disabled={save.isPending || !hasChanges}') !== false
    && strpos($gwUi3d, 'crypto.randomUUID') === false);
check('3D i18n: gateway copy exists in fa and en',
    substr_count($i18n3d, "'admin.tabGateways'") === 2
    && substr_count($i18n3d, "'admin.gatewayCredentialsSaved'") === 2
    && substr_count($i18n3d, "'admin.gateway.variza'") === 2
    && substr_count($i18n3d, "'admin.gatewayField.") === 4);
$usedKeys3d = [];
if (preg_match_all("/'(admin\\.[A-Za-z0-9._]+)'/", $gwUi3d, $used3d)) { $usedKeys3d = array_values(array_unique($used3d[1])); }
$missingKeys3d = [];
foreach ($usedKeys3d as $usedKey3d) { if (substr_count($i18n3d, "'{$usedKey3d}'") !== 2) { $missingKeys3d[] = $usedKey3d; } }
check('3D i18n: every admin.* key used by the gateway editor exists in fa and en', $usedKeys3d !== [] && $missingKeys3d === []);

// --- Phase 3D Task 5: smoke coverage ---
$smoke3d = src($root . '/app-src/tests/smoke-admin.mjs');
check('3D smoke: gateway credential mocks, slow action and clear/422 flow',
    $smoke3d !== ''
    && strpos($smoke3d, "case 'admin_gateway_credentials_get':") !== false
    && strpos($smoke3d, "case 'admin_gateway_credentials_set':") !== false
    && strpos($smoke3d, 'gatewayCredentialFailOnce') !== false
    && strpos($smoke3d, 'gatewayCredentialSets') !== false
    && strpos($smoke3d, "'admin_gateway_credentials_set',") !== false
    && strpos($smoke3d, 'task-5-admin-gateway-credentials') !== false);

// --- Phase 3D Task 6: cross-cutting regression sweep ---
$phase3dHandlers = [
    'admin_gateway_credentials_get' => ['mini_admin_gateway_credentials_get', 'GET'],
    'admin_gateway_credentials_set' => ['mini_admin_gateway_credentials_set', 'POST'],
];
$phase3dPublic = between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];');
$phase3dDispatch = between($miniapp, 'match ($action) {', '};');
foreach ($phase3dHandlers as $phase3dAction => [$phase3dFn, $phase3dMethod]) {
    $phase3dSlice = fnSlice($miniapp, $phase3dFn);
    check("3D sweep: {$phase3dAction} dispatched once", substr_count($phase3dDispatch, "'{$phase3dAction}' =>") === 1);
    check("3D sweep: {$phase3dAction} not public", $phase3dPublic !== '' && strpos($phase3dPublic, $phase3dAction) === false);
    check("3D sweep: {$phase3dAction} method-first {$phase3dMethod}", $phase3dSlice !== '' && strpos($phase3dSlice, "if (\$method !== '{$phase3dMethod}')") !== false && strpos($phase3dSlice, "if (\$method !== '{$phase3dMethod}')") < strpos($phase3dSlice, 'mini_admin_context()'));
    check("3D sweep: {$phase3dAction} 403 not_admin then 402 fresh blocked", $phase3dSlice !== '' && strpos($phase3dSlice, "'msg' => 'not_admin'") !== false && strpos($phase3dSlice, "\$ctx['user']['User_Status']") !== false && strpos($phase3dSlice, 'http_response_code(403)') !== false && strpos($phase3dSlice, 'http_response_code(402)') !== false && strpos($phase3dSlice, 'http_response_code(403)') < strpos($phase3dSlice, 'http_response_code(402)'));
    check("3D sweep: {$phase3dAction} never reads client-supplied user or chat id", $phase3dSlice !== '' && strpos($phase3dSlice, "\$data['user_id']") === false && strpos($phase3dSlice, "\$data['chat_id']") === false);
}
$phase3dRegion = between($miniapp, 'function mini_admin_gateway_credential_fields', 'function mini_admin_agent_credential_fields');
check('3D sweep: no legacy update() writer', $phase3dRegion !== '' && strpos($phase3dRegion, 'update("') === false && strpos($phase3dRegion, "update('") === false);
check('3D sweep: no SELECT * or column discovery', $phase3dRegion !== '' && strpos($phase3dRegion, 'SELECT *') === false && strpos($phase3dRegion, 'information_schema') === false && strpos($phase3dRegion, "\$data['table']") === false && strpos($phase3dRegion, "\$data['column']") === false);
check('3D sweep: variza gateway only, no other credential group', $phase3dRegion !== '' && strpos($phase3dRegion, 'marzban_panel') === false && strpos($phase3dRegion, 'botsaz') === false && strpos($phase3dRegion, 'apinowpayment') === false && strpos($phase3dRegion, 'marchent_tronseller') === false && strpos($phase3dRegion, 'merchant_zarinpal') === false && strpos($phase3dRegion, 'merchant_id_aqayepardakht') === false && strpos($phase3dRegion, 'apiiranpay4') === false && strpos($phase3dRegion, 'apiternado') === false && strpos($phase3dRegion, 'marchent_floypay') === false && strpos($phase3dRegion, 'walletaddress') === false && strpos($phase3dRegion, 'CartDirect') === false && strpos($phase3dRegion, 'oidc_client_secret') === false && strpos($phase3dRegion, 'admin.password') === false);
check('3D sweep: no main bot config key', $phase3dRegion !== '' && strpos($phase3dRegion, 'config.php') === false && strpos($phase3dRegion, '$bot_token') === false && strpos($phase3dRegion, '$APIKEY') === false);
check('3D sweep: no Telegram or panel-driver side channel', $phase3dRegion !== '' && strpos($phase3dRegion, 'DataUser(') === false && strpos($phase3dRegion, 'createUser(') === false && strpos($phase3dRegion, 'RemoveUser(') === false && strpos($phase3dRegion, 'sendmessage(') === false && strpos($phase3dRegion, 'telegram(') === false);
check('3D sweep: no raw $_GET and no idempotency machinery', $phase3dRegion !== '' && strpos($phase3dRegion, '$_GET') === false && strpos($phase3dRegion, 'mini_idempotency') === false);
check('3D sweep: no error_log of credential data', $phase3dRegion !== '' && strpos($phase3dRegion, 'error_log') === false && strpos($phase3dRegion, 'var_dump') === false && strpos($phase3dRegion, 'print_r') === false);
check('3D sweep: allow-listed UPDATE with a defensive INSERT IGNORE fallback', $phase3dRegion !== '' && substr_count($phase3dRegion, 'UPDATE PaySetting SET ValuePay = :value WHERE NamePay = :namepay') === 1 && substr_count($phase3dRegion, 'INSERT IGNORE INTO PaySetting (NamePay, ValuePay) VALUES (:namepay, :value)') === 1 && strpos($phase3dRegion, 'PDO::PARAM_NULL') === false && strpos($phase3dRegion, 'PDO::PARAM_STR') !== false);
check('3D sweep: clear precedes mask rejection and stores the empty string', $phase3dRegion !== '' && strpos($phase3dRegion, "filter_var(\$data['clear_' . \$field] ?? false, FILTER_VALIDATE_BOOLEAN)") < strpos($phase3dRegion, "str_starts_with(\$value, '••••')") && strpos($phase3dRegion, "\$writes[\$namePay] = '';") !== false);
check('3D sweep: the audit slice never carries a value or hint', $phase3dRegion !== '' && preg_match('~logApiRequest\([^;]*\$(value|hint)~', $phase3dRegion) === 0 && strpos($phase3dRegion, "'actor_id' => \$actorId") !== false);
check('3D sweep: the DTO carries configured and hint only', $gwCredDto3d !== '' && substr_count($gwCredDto3d, "'configured' =>") === 1 && substr_count($gwCredDto3d, "'hint' =>") === 1 && strpos($gwCredDto3d, "'value' =>") === false);
$phase3dMissing = [];
foreach (['variza_api_token', 'variza_webhook_secret'] as $phase3dField) {
    if (strpos($gwCredFields3d, "'{$phase3dField}' => '{$phase3dField}'") === false) {
        $phase3dMissing[] = $phase3dField;
    }
}
check('3D sweep: every credential field is allow-listed and read through the catalog', $phase3dMissing === [] && strpos($gwCredRead3d, 'mini_admin_gateway_credential_fields()[$gateway]') !== false);

// --- Phase 3D Task 7: browser matrix ---
$browserSrc3d = src($root . '/tests/browser_mode_regression.php');
$authedLine3d = between($browserSrc3d, '$authedActions = [', '];');
check('3D browser authed: two gateway credential actions', strpos($authedLine3d, "'admin_gateway_credentials_get'") !== false && strpos($authedLine3d, "'admin_gateway_credentials_set'") !== false);
check('3D browser count labels refreshed to 110 authed / 117 token-less', strpos($browserSrc3d, '7 public -> 200, 145 authed -> 403') !== false && strpos($browserSrc3d, 'all 145 authed actions') !== false && strpos($browserSrc3d, 'all 152 token-less -> 403') !== false && strpos($browserSrc3d, 'all 152 actions') !== false && preg_match_all("/'[A-Za-z0-9_]+'/", $authedLine3d) === 145);

// --- Phase 3E Task 1: agent credential inventory, masked DTO and read helper ---
$agentCredFields3e = fnSlice($miniapp, 'mini_admin_agent_credential_fields');
$agentCredWriteFields3e = fnSlice($miniapp, 'mini_admin_agent_credential_write_fields');
$agentCredDto3e = fnSlice($miniapp, 'mini_admin_agent_credentials_dto');
$agentCredRead3e = fnSlice($miniapp, 'mini_admin_agent_credentials_read');
$botSazSchema3e = src($root . '/db/tables/botsaz.php');
check('3E credential inventory: both bot secrets listed, only webhook_secret writable',
    $agentCredFields3e !== ''
    && strpos($agentCredFields3e, "'bot_token'") !== false
    && strpos($agentCredFields3e, "'webhook_secret'") !== false
    && $agentCredWriteFields3e !== ''
    && strpos($agentCredWriteFields3e, "'webhook_secret'") !== false
    && strpos($agentCredWriteFields3e, "'bot_token'") === false);
check('3E credential columns exist in the botsaz schema and webhook_secret is NOT NULL',
    $botSazSchema3e !== ''
    && strpos($botSazSchema3e, 'bot_token varchar(200)') !== false
    && strpos($botSazSchema3e, "webhook_secret varchar(200) NOT NULL DEFAULT ''") !== false);
check('3E credentials DTO: configured/hint only, reusing the 3C hint',
    $agentCredDto3e !== ''
    && strpos($agentCredDto3e, 'foreach (mini_admin_agent_credential_fields() as $column)') !== false
    && substr_count($agentCredDto3e, "'configured' =>") === 1
    && substr_count($agentCredDto3e, "'hint' =>") === 1
    && strpos($agentCredDto3e, 'mini_admin_secret_hint($value)') !== false
    && strpos($agentCredDto3e, "'value' =>") === false
    && strpos($agentCredDto3e, "'bot_token' =>") === false
    && strpos($agentCredDto3e, 'admin_ids') === false
    && strpos($agentCredDto3e, 'SELECT') === false);
check('3E credential read: explicit columns, bounded, prepared, no SELECT *',
    $agentCredRead3e !== ''
    && strpos($agentCredRead3e, 'SELECT id_user, username, bot_token, webhook_secret FROM botsaz ORDER BY id ASC LIMIT 500') !== false
    && strpos($agentCredRead3e, '$pdo->prepare(') !== false
    && strpos($agentCredRead3e, 'mini_admin_agent_credentials_dto($row)') !== false
    && strpos($agentCredRead3e, 'SELECT *') === false
    && strpos($agentCredRead3e, 'admin_ids') === false
    && strpos($agentCredRead3e, 'setting') === false);

// --- Phase 3E Task 2: agent credential get/set handlers ---
$agentGet3e = fnSlice($miniapp, 'mini_admin_agent_credentials_get');
$agentSet3e = fnSlice($miniapp, 'mini_admin_agent_credentials_set');
checkAdminGate($miniapp, 'mini_admin_agent_credentials_get', 'GET');
checkAdminGate($miniapp, 'mini_admin_agent_credentials_set', 'POST');
$agentDispatch3e = between($miniapp, 'match ($action) {', '};');
check('3E dispatch: two actions registered once and never public',
    substr_count($agentDispatch3e, "'admin_agent_credentials_get' => mini_admin_agent_credentials_get(\$data, \$method)") === 1
    && substr_count($agentDispatch3e, "'admin_agent_credentials_set' => mini_admin_agent_credentials_set(\$data, \$method)") === 1
    && strpos(between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];'), 'admin_agent_credentials') === false);
check('3E get: no client input and a masked list read',
    $agentGet3e !== ''
    && strpos($agentGet3e, 'mini_admin_agent_credentials_read($pdo)') !== false
    && strpos($agentGet3e, '$data[') === false
    && strpos($agentGet3e, 'SELECT') === false);
check('3E set: numeric agent id validated before the row read',
    $agentSet3e !== ''
    && strpos($agentSet3e, "\$agentId = trim(mini_scalar_str(\$data, 'agent_id'))") !== false
    && strpos($agentSet3e, '!ctype_digit($agentId)') !== false
    && strpos($agentSet3e, 'strlen($agentId) > 200') !== false
    && strpos($agentSet3e, 'SELECT id, id_user, username, bot_token, webhook_secret FROM botsaz WHERE id_user = :agent_id ORDER BY id ASC LIMIT 1') !== false
    && strpos($agentSet3e, 'http_response_code(422)') < strpos($agentSet3e, 'SELECT id, id_user')
    && strpos($agentSet3e, "'msg' => 'not_found'") !== false
    && strpos($agentSet3e, "\$data['user_id']") === false
    && strpos($agentSet3e, "\$data['chat_id']") === false);
check('3E set: clear wins and skips mask/value validation',
    $agentSet3e !== ''
    && strpos($agentSet3e, "filter_var(\$data['clear_' . \$field] ?? false, FILTER_VALIDATE_BOOLEAN)") !== false
    && strpos($agentSet3e, "\$writes[\$field] = '';") !== false
    && strpos($agentSet3e, "\$writes[\$field] = '';") < strpos($agentSet3e, "str_starts_with(\$value, '••••')")
    && strpos($agentSet3e, 'PDO::PARAM_NULL') === false);
check('3E set: absent/empty keep, mask is 422, value capped at the column width',
    $agentSet3e !== ''
    && strpos($agentSet3e, 'if (!array_key_exists($field, $data)) {') !== false
    && strpos($agentSet3e, '$value = trim((string) $raw);') !== false
    && strpos($agentSet3e, "if (\$value === '') {") !== false
    && strpos($agentSet3e, "str_starts_with(\$value, '••••')") < strpos($agentSet3e, 'strlen($value) > 200'));
check('3E set: bot_token is refused, never written',
    $agentSet3e !== ''
    && strpos($agentSet3e, "array_key_exists('bot_token', \$data) || array_key_exists('clear_bot_token', \$data)") !== false
    && strpos($agentSet3e, 'mini_admin_agent_credential_write_fields()') !== false
    && strpos(between($agentSet3e, 'foreach (mini_admin_agent_credential_write_fields()', 'if ($writes !== [])'), 'bot_token') === false);
check('3E write: allow-listed UPDATE by primary key, conditional restore on webhook failure',
    $agentSet3e !== ''
    && substr_count($agentSet3e, 'UPDATE botsaz SET webhook_secret = :secret WHERE id = :id') === 2
    && substr_count($agentSet3e, 'WHERE id = :id AND webhook_secret = :expected') === 1
    && preg_match('~UPDATE botsaz[^;]*WHERE id_user~', $agentSet3e) === 0
    && strpos($agentSet3e, "setAgentWebhook((string) \$row['bot_token']") !== false
    && strpos($agentSet3e, "if (!is_array(\$hook) || empty(\$hook['ok'])) {") !== false
    && strpos($agentSet3e, 'http_response_code(502)') !== false
    && strpos($agentSet3e, "'msg' => 'webhook_failed'") !== false
    && strpos($agentSet3e, 'update("') === false
    && strpos($agentSet3e, 'information_schema') === false);
check('3E set: cache cleared and non-secret audit only',
    $agentSet3e !== ''
    && strpos($agentSet3e, "clearSelectCache('botsaz')") !== false
    && strpos($agentSet3e, "'agent_id' => (string) \$row['id_user']") !== false
    && strpos($agentSet3e, "'fields' => array_keys(\$writes)") !== false
    && strpos($agentSet3e, "'cleared' => \$cleared") !== false
    && strpos($agentSet3e, "'actor_id' => \$actorId") !== false
    && strpos($agentSet3e, "'admin_agent_credentials_set'") !== false
    && preg_match('~logApiRequest\([^;]*\$(value|hint)~', $agentSet3e) === 0
    && strpos($agentSet3e, 'mini_admin_agent_credentials_read($pdo)') !== false);
check('3E set: no response line echoes a submitted or stored value',
    $agentSet3e !== '' && preg_match('~echo[^;]*\$(value|writes|cleared|newSecret|oldSecret)~', $agentSet3e) === 0);
check('3E handlers: no idempotency machinery and one target-row read',
    $agentGet3e . $agentSet3e !== ''
    && strpos($agentGet3e . $agentSet3e, 'mini_idempotency') === false
    && substr_count($agentSet3e, 'FROM botsaz') === 1);

// --- Phase 3E Task 3: agent credential types, read hook and set mutation ---
$types3e = src($root . '/app-src/src/lib/types.ts');
$queries3e = src($root . '/app-src/src/lib/queries.ts');
$actions3e = src($root . '/app-src/src/lib/admin-actions.ts');
check('3E types: masked agent inventory reuses AdminCredentialField',
    strpos($types3e, 'export interface AdminAgentCredentialItem {') !== false
    && strpos($types3e, 'agent_id: string') !== false
    && strpos($types3e, 'bot_username: string') !== false
    && strpos($types3e, 'fields: Record<string, AdminCredentialField>') !== false
    && strpos($types3e, 'export interface AdminAgentCredentials {') !== false
    && strpos($types3e, 'items: AdminAgentCredentialItem[]') !== false);
check('3E queries: one agent credential read hook',
    strpos($queries3e, "adminAgentCredentials: () => ['admin', 'agent-credentials'] as const") !== false
    && strpos($queries3e, 'export function useAdminAgentCredentials()') !== false
    && strpos($queries3e, "'admin_agent_credentials_get',") !== false
    && strpos($queries3e, 'queryKey: queryKeys.adminAgentCredentials()') !== false);
check('3E admin-actions: unkeyed agent set with a write allow-list and bound',
    strpos($actions3e, "export const AGENT_CREDENTIAL_WRITE_FIELDS = ['webhook_secret'] as const") !== false
    && strpos($actions3e, 'export type AgentCredentialField =') !== false
    && strpos($actions3e, 'export const AGENT_CREDENTIAL_MAX = 200') !== false
    && strpos($actions3e, 'export async function adminAgentCredentialsSet(') !== false
    && strpos($actions3e, "'admin_agent_credentials_set',") !== false
    && strpos(between($actions3e, 'adminAgentCredentialsSet', 'return response.obj'), 'idempotency_key') === false);
$agentPayload3e = between($actions3e, 'adminAgentCredentialsSet', "{ method: 'POST' }");
check('3E admin-actions: clear wins, mask rejected, untouched fields omitted',
    $agentPayload3e !== ''
    && strpos($agentPayload3e, 'if (clears[field]) {') !== false
    && strpos($agentPayload3e, 'payload[`clear_${field}`] = true') !== false
    && strpos($agentPayload3e, 'continue') !== false
    && strpos($agentPayload3e, "startsWith('••••')") !== false
    && strpos($agentPayload3e, 'value.trim() ===') !== false
    && strpos($agentPayload3e, 'value.length > AGENT_CREDENTIAL_MAX') !== false
    && strpos($agentPayload3e, 'Object.keys(payload).length === 1') !== false
    && strpos($agentPayload3e, 'crypto.randomUUID') === false);

// --- Phase 3E Task 4: Agents tab credential editor ---
$agentUi3e = src($root . '/app-src/src/components/admin/admin-agent-credentials.tsx');
$adminScreen3e = src($root . '/app-src/src/screens/admin.tsx');
$i18n3e = src($root . '/app-src/src/lib/i18n.tsx');
check('3E agents tab mounts the representative console with scoped credentials',
    $adminScreen3e !== ''
    && strpos($adminScreen3e, "import { AdminRepresentatives } from '../components/admin/admin-representatives'") !== false
    && strpos($adminScreen3e, "id: 'agents'") !== false
    && strpos($adminScreen3e, "'admin.tabAgents'") !== false
    && strpos($adminScreen3e, '<AdminRepresentatives />') !== false
    && strpos($adminScreen3e, '<AdminAgentCredentials />') === false);
check('3E agent UI: per-card testids and scoped controls',
    $agentUi3e !== ''
    && strpos($agentUi3e, 'data-testid="admin-agent-credentials"') !== false
    && strpos($agentUi3e, 'data-testid={`admin-agent-credential-card-${agentId}`}') !== false
    && strpos($agentUi3e, 'agentId?:') !== false
    && strpos($agentUi3e, 'item.agent_id === agentId') !== false
    && strpos($agentUi3e, 'data-testid={`admin-agent-credential-hint-${field}`}') !== false
    && strpos($agentUi3e, 'data-testid={`admin-agent-credential-input-${field}`}') !== false
    && strpos($agentUi3e, 'data-testid={`admin-agent-credential-clear-${field}`}') !== false
    && strpos($agentUi3e, 'data-testid="admin-agent-credential-save"') !== false
    && strpos($agentUi3e, 'data-testid="admin-agent-credential-error"') !== false);
check('3E agent UI: inputs start empty, clear disables, save refreshes the masked inventory',
    $agentUi3e !== ''
    && strpos($agentUi3e, 'defaultValue') === false
    && strpos($agentUi3e, 'placeholder={hint}') === false
    && strpos($agentUi3e, 'fields[field]?.configured') !== false
    && strpos($agentUi3e, "value={values[field] ?? ''}") !== false
    && strpos($agentUi3e, 'disabled={clears[field]}') !== false
    && strpos($agentUi3e, 'adminAgentCredentialsSet(agentId, values, clears)') !== false
    && strpos($agentUi3e, 'queryClient.setQueryData(queryKeys.adminAgentCredentials(), result)') !== false
    && strpos($agentUi3e, 'disabled={save.isPending || !hasChanges}') !== false
    && strpos($agentUi3e, 'crypto.randomUUID') === false);
check('3E i18n: agent copy exists in fa and en',
    substr_count($i18n3e, "'admin.tabAgents'") === 2
    && substr_count($i18n3e, "'admin.agentCredentialsSaved'") === 2
    && substr_count($i18n3e, "'admin.agentField.") === 4);
$usedKeys3e = [];
if (preg_match_all("/'(admin\\.[A-Za-z0-9._]+)'/", $agentUi3e, $used3e)) { $usedKeys3e = array_values(array_unique($used3e[1])); }
$missingKeys3e = [];
foreach ($usedKeys3e as $usedKey3e) { if (substr_count($i18n3e, "'{$usedKey3e}'") !== 2) { $missingKeys3e[] = $usedKey3e; } }
check('3E i18n: every admin.* key used by the agent editor exists in fa and en', $usedKeys3e !== [] && $missingKeys3e === []);

// --- Phase 3E Task 5: smoke coverage ---
$smoke3e = src($root . '/app-src/tests/smoke-admin.mjs');
check('3E smoke: fixture, state and slow action',
    $smoke3e !== ''
    && strpos($smoke3e, 'const ADMIN_AGENT_CREDENTIALS = {') !== false
    && strpos($smoke3e, 'agentCredentials: structuredClone(ADMIN_AGENT_CREDENTIALS)') !== false
    && strpos($smoke3e, 'agentCredentialFailOnce: true') !== false
    && strpos($smoke3e, 'agentCredentialSets: []') !== false
    && strpos($smoke3e, "'admin_agent_credentials_set',") !== false);
check('3E smoke: masked read, clear wins, 422 retry and mask rejection',
    $smoke3e !== ''
    && strpos($smoke3e, "await step('admin agent credentials: masked read, clear wins, 422 retry'") !== false
    && strpos($smoke3e, "case 'admin_agent_credentials_get':") !== false
    && strpos($smoke3e, "case 'admin_agent_credentials_set':") !== false
    && strpos($smoke3e, "assert.equal(await webhook.inputValue(), '', 'credential inputs never prefill the hint')") !== false
    && strpos($smoke3e, "['agent_id', 'clear_webhook_secret']") !== false
    && strpos($smoke3e, "'a mask must never reach the agent bot'") !== false);

// --- Phase 3E Task 6: cross-cutting regression sweep ---
$phase3eHandlers = [
    'admin_agent_credentials_get' => ['mini_admin_agent_credentials_get', 'GET'],
    'admin_agent_credentials_set' => ['mini_admin_agent_credentials_set', 'POST'],
];
$phase3ePublic = between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];');
$phase3eDispatch = between($miniapp, 'match ($action) {', '};');
foreach ($phase3eHandlers as $phase3eAction => [$phase3eFn, $phase3eMethod]) {
    $phase3eSlice = fnSlice($miniapp, $phase3eFn);
    check("3E sweep: {$phase3eAction} dispatched once", substr_count($phase3eDispatch, "'{$phase3eAction}' =>") === 1);
    check("3E sweep: {$phase3eAction} not public", $phase3ePublic !== '' && strpos($phase3ePublic, $phase3eAction) === false);
    check("3E sweep: {$phase3eAction} method-first {$phase3eMethod}", $phase3eSlice !== '' && strpos($phase3eSlice, "if (\$method !== '{$phase3eMethod}')") !== false && strpos($phase3eSlice, "if (\$method !== '{$phase3eMethod}')") < strpos($phase3eSlice, 'mini_admin_context()'));
    check("3E sweep: {$phase3eAction} 403 not_admin then 402 fresh blocked", $phase3eSlice !== '' && strpos($phase3eSlice, "'msg' => 'not_admin'") !== false && strpos($phase3eSlice, "\$ctx['user']['User_Status']") !== false && strpos($phase3eSlice, 'http_response_code(403)') !== false && strpos($phase3eSlice, 'http_response_code(402)') !== false && strpos($phase3eSlice, 'http_response_code(403)') < strpos($phase3eSlice, 'http_response_code(402)'));
    check("3E sweep: {$phase3eAction} never reads client-supplied user or chat id", $phase3eSlice !== '' && strpos($phase3eSlice, "\$data['user_id']") === false && strpos($phase3eSlice, "\$data['chat_id']") === false);
}
$phase3eRegion = between($miniapp, 'function mini_admin_agent_credential_fields', 'function mini_admin_keyboard_catalog');
check('3E sweep: no legacy update() writer', $phase3eRegion !== '' && strpos($phase3eRegion, 'update("') === false && strpos($phase3eRegion, "update('") === false);
check('3E sweep: no SELECT * or column discovery', $phase3eRegion !== '' && strpos($phase3eRegion, 'SELECT *') === false && strpos($phase3eRegion, 'information_schema') === false && strpos($phase3eRegion, "\$data['table']") === false && strpos($phase3eRegion, "\$data['column']") === false);
check('3E sweep: agent bot webhook only, no other credential group', $phase3eRegion !== '' && strpos($phase3eRegion, 'marzban_panel') === false && strpos($phase3eRegion, 'PaySetting') === false && strpos($phase3eRegion, 'variza') === false && strpos($phase3eRegion, 'oidc_client_secret') === false && strpos($phase3eRegion, 'admin.password') === false && strpos($phase3eRegion, 'CartDirect') === false && strpos($phase3eRegion, 'walletaddress') === false);
check('3E sweep: no main bot key and no bot token variable', $phase3eRegion !== '' && strpos($phase3eRegion, 'config.php') === false && strpos($phase3eRegion, '$APIKEY') === false && strpos($phase3eRegion, '$bot_token') === false);
check('3E sweep: exactly one Telegram side effect through setAgentWebhook', $phase3eRegion !== '' && substr_count($phase3eRegion, 'setAgentWebhook(') === 1 && strpos($phase3eRegion, 'telegram(') === false && strpos($phase3eRegion, 'sendmessage(') === false);
check('3E sweep: no raw $_GET and no idempotency machinery', $phase3eRegion !== '' && strpos($phase3eRegion, '$_GET') === false && strpos($phase3eRegion, 'mini_idempotency') === false);
check('3E sweep: no error_log of credential data', $phase3eRegion !== '' && strpos($phase3eRegion, 'error_log') === false && strpos($phase3eRegion, 'var_dump') === false && strpos($phase3eRegion, 'print_r') === false);
check('3E sweep: allow-listed UPDATE by primary key with a conditional restore path', $phase3eRegion !== '' && substr_count($phase3eRegion, 'UPDATE botsaz SET webhook_secret = :secret WHERE id = :id') === 2 && substr_count($phase3eRegion, 'WHERE id = :id AND webhook_secret = :expected') === 1 && preg_match('~UPDATE botsaz[^;]*WHERE id_user~', $phase3eRegion) === 0 && strpos($phase3eRegion, 'PDO::PARAM_NULL') === false && strpos($phase3eRegion, 'PDO::PARAM_STR') !== false);
check('3E sweep: clear precedes mask rejection and stores the empty string', $phase3eRegion !== '' && strpos($phase3eRegion, "filter_var(\$data['clear_' . \$field] ?? false, FILTER_VALIDATE_BOOLEAN)") < strpos($phase3eRegion, "str_starts_with(\$value, '••••')") && strpos($phase3eRegion, "\$writes[\$field] = '';") !== false);
check('3E sweep: the audit slice never carries a value or hint', $phase3eRegion !== '' && preg_match('~logApiRequest\([^;]*\$(value|hint)~', $phase3eRegion) === 0 && strpos($phase3eRegion, "'actor_id' => \$actorId") !== false);
check('3E sweep: the DTO carries configured and hint only', $agentCredDto3e !== '' && substr_count($agentCredDto3e, "'configured' =>") === 1 && substr_count($agentCredDto3e, "'hint' =>") === 1 && strpos($agentCredDto3e, "'value' =>") === false);
$phase3eMissing = [];
foreach (['bot_token', 'webhook_secret'] as $phase3eField) {
    if (strpos($agentCredFields3e, "'{$phase3eField}'") === false) {
        $phase3eMissing[] = $phase3eField;
    }
}
check('3E sweep: every inventory field is read through the inventory map', $phase3eMissing === [] && strpos($agentCredRead3e, 'mini_admin_agent_credentials_dto($row)') !== false);

// --- Phase 3E Task 7: browser matrix ---
$browserSrc3e = src($root . '/tests/browser_mode_regression.php');
$authedLine3e = between($browserSrc3e, '$authedActions = [', '];');
check('3E browser authed: two agent credential actions', strpos($authedLine3e, "'admin_agent_credentials_get'") !== false && strpos($authedLine3e, "'admin_agent_credentials_set'") !== false);
check('3E browser count labels refreshed to 112 authed / 119 token-less', strpos($browserSrc3e, '7 public -> 200, 145 authed -> 403') !== false && strpos($browserSrc3e, 'all 145 authed actions') !== false && strpos($browserSrc3e, 'all 152 token-less -> 403') !== false && strpos($browserSrc3e, 'all 152 actions') !== false && preg_match_all("/'[A-Za-z0-9_]+'/", $authedLine3e) === 145);

// --- Phase 3F Task 1: keyboard catalog, labels, limits, decode and read DTO ---
$kbCatalog3f = fnSlice($miniapp, 'mini_admin_keyboard_catalog');
$kbLabelKeys3f = fnSlice($miniapp, 'mini_admin_keyboard_label_keys');
$kbLimits3f = fnSlice($miniapp, 'mini_admin_keyboard_limits');
$kbLabels3f = fnSlice($miniapp, 'mini_admin_keyboard_labels');
$kbDecode3f = fnSlice($miniapp, 'mini_admin_keyboard_decode');
$kbDefaults3f = fnSlice($miniapp, 'mini_admin_keyboard_default_rows');
$kbDto3f = fnSlice($miniapp, 'mini_admin_keyboard_dto');
$kbRead3f = fnSlice($miniapp, 'mini_admin_keyboard_read');
check('3F catalog: plain 13-key list with one label key each',
    $kbCatalog3f !== ''
    && strpos($kbCatalog3f, '=>') === false
    && $kbLabelKeys3f !== ''
    && substr_count($kbLabelKeys3f, '=>') === 13);
foreach (['text_sell', 'text_extend', 'text_usertest', 'text_wheel_luck', 'text_Purchased_services', 'accountwallet', 'text_affiliates', 'text_Tariff_list', 'text_support', 'text_help', 'text_agentpanel', 'text_requestagent', 'text_importsub'] as $kbKey3f) {
    check("3F catalog lists {$kbKey3f}", strpos($kbCatalog3f, "'{$kbKey3f}'") !== false && strpos($kbLabelKeys3f, "'{$kbKey3f}' =>") !== false);
}
check('3F limits: 13 rows, 8 per row, 32 buttons, 4096 bytes',
    $kbLimits3f !== ''
    && strpos($kbLimits3f, "'max_rows' => 13") !== false
    && strpos($kbLimits3f, "'max_buttons_per_row' => 8") !== false
    && strpos($kbLimits3f, "'max_buttons' => 32") !== false
    && strpos($kbLimits3f, "'max_json_bytes' => 4096") !== false);
check('3F labels: four bot languages, effective textbot labels with a key fallback',
    $kbLabels3f !== ''
    && strpos($kbLabels3f, "['fa', 'en', 'ru', 'zh']") !== false
    && strpos($kbLabels3f, 'bottext_apply_overrides($langData, $lang)') !== false
    && strpos($kbLabels3f, "\$langData['textbot'][\$textKey]") !== false
    && strpos($kbLabels3f, ': $key;') !== false);
check('3F decode: exact rows, preserved document/button extras and a validity flag',
    $kbDecode3f !== ''
    && strpos($kbDecode3f, 'json_decode($raw, true)') !== false
    && strpos($kbDecode3f, "unset(\$extras['keyboard'])") !== false
    && strpos($kbDecode3f, "unset(\$extra['text'])") !== false
    && strpos($kbDecode3f, "'button_extras' => \$buttonExtras") !== false
    && strpos($kbDecode3f, "'valid' => is_array(\$layout)") !== false);
check('3F defaults come from the setting seed, not the drifted api constant',
    $kbDefaults3f !== ''
    && strpos($kbDefaults3f, 'db/tables/setting.php') !== false
    && strpos($kbDefaults3f, "['seedOnCreate'][0]['keyboardmain']") !== false
    && strpos($kbDefaults3f, 'DEFAULT_MAIN_KEYBOARD') === false);
check('3F DTO: seven explicit fields, no other setting column or secret',
    $kbDto3f !== ''
    && strpos($kbDto3f, "'rows' =>") !== false
    && strpos($kbDto3f, "'legacy' =>") !== false
    && strpos($kbDto3f, "'catalog' =>") !== false
    && strpos($kbDto3f, "'defaults' =>") !== false
    && strpos($kbDto3f, "'limits' =>") !== false
    && strpos($kbDto3f, "'valid' =>") !== false
    && strpos($kbDto3f, "'inline_mode' =>") !== false
    && strpos($kbDto3f, 'password') === false
    && strpos($kbDto3f, 'token') === false
    && strpos($kbDto3f, 'secret') === false
    && strpos($kbDto3f, 'SELECT') === false);
check('3F read: explicit columns, prepared, no SELECT *',
    $kbRead3f !== ''
    && strpos($kbRead3f, 'SELECT keyboardmain, inlinebtnmain FROM setting LIMIT 1') !== false
    && strpos($kbRead3f, '$pdo->prepare(') !== false
    && strpos($kbRead3f, 'SELECT *') === false);
check('3F schema: keyboardmain is TEXT NOT NULL and inlinebtnmain is a setting column',
    strpos(src($root . '/db/tables/setting.php'), 'keyboardmain TEXT NOT NULL') !== false
    && strpos(src($root . '/db/tables/setting.php'), 'inlinebtnmain') !== false);

// --- Phase 3F Task 2: get/set handlers, dispatch and Task 20 dispatch parity ---
$kbValidate3f = fnSlice($miniapp, 'mini_admin_keyboard_validate');
$kbGet3f = between($miniapp, 'function admin_keyboard_get', 'function admin_keyboard_set');
$kbSet3f = fnSlice($miniapp, 'admin_keyboard_set');
checkAdminGate($miniapp, 'admin_keyboard_get', 'GET');
checkAdminGate($miniapp, 'admin_keyboard_set', 'POST');
check('3F get: lang allow-list then explicit read, no audit',
    $kbGet3f !== ''
    && strpos($kbGet3f, "['fa', 'en', 'ru', 'zh']") !== false
    && strpos($kbGet3f, 'mini_admin_keyboard_read($pdo, $lang)') !== false
    && strpos($kbGet3f, 'logApiRequest') === false
    && strpos($kbGet3f, '$_GET') === false);
check('3F validate: list shape, catalog membership, duplicates and every cap',
    $kbValidate3f !== ''
    && strpos($kbValidate3f, 'array_is_list($input)') !== false
    && strpos($kbValidate3f, 'array_is_list($row)') !== false
    && strpos($kbValidate3f, 'in_array($button, $catalog, true)') !== false
    && strpos($kbValidate3f, 'isset($seen[$button])') !== false
    && strpos($kbValidate3f, "\$limits['max_rows']") !== false
    && strpos($kbValidate3f, "\$limits['max_buttons_per_row']") !== false
    && strpos($kbValidate3f, "\$limits['max_buttons']") !== false);
check('3F set: preserves document keys and retained button extras',
    $kbSet3f !== ''
    && strpos($kbSet3f, "\$payload = \$decoded['extras']") !== false
    && strpos($kbSet3f, "\$payload['keyboard'] = \$layout") !== false
    && strpos($kbSet3f, "\$button += \$decoded['button_extras'][\$text]") !== false
    && strpos($kbSet3f, "strlen(\$encoded) > \$limits['max_json_bytes']") !== false
    && strpos($kbSet3f, 'JSON_UNESCAPED_UNICODE') !== false);
check('3F set: prepared allow-listed UPDATE only',
    $kbSet3f !== ''
    && substr_count($kbSet3f, 'UPDATE setting SET keyboardmain = :keyboardmain') === 1
    && strpos($kbSet3f, 'update("setting"') === false
    && strpos($kbSet3f, 'information_schema') === false
    && strpos($kbSet3f, "\$data['table']") === false
    && strpos($kbSet3f, "\$data['column']") === false
    && strpos($kbSet3f, 'PDO::PARAM_STR') !== false);
check('3F set: cache clear and metadata-only audit',
    $kbSet3f !== ''
    && strpos($kbSet3f, "clearSelectCache('setting')") !== false
    && strpos($kbSet3f, "'admin_keyboard_set'") !== false
    && preg_match('~logApiRequest\([^;]*(\$encoded|\$layout|\$button)~', $kbSet3f) === 0
    && strpos($kbSet3f, "'actor_id' => \$actorId") !== false);
$kbDispatch3f = between($miniapp, 'match ($action) {', '};');
check('3F dispatch: get/set registered exactly once and not public',
    substr_count($kbDispatch3f, "'admin_keyboard_get' =>") === 1
    && substr_count($kbDispatch3f, "'admin_keyboard_set' =>") === 1
    && strpos(between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];'), 'admin_keyboard') === false);
check('Task20 dispatch Phase 3F delta matches allow-list exactly', isset($t20DispatchPhase3f, $t20Phase3fAdmin) && $t20Sorted($t20DispatchPhase3f) === $t20Sorted($t20Phase3fAdmin));

// --- Phase 3F Task 3: frontend keyboard types, read hook and set mutation ---
$types3f = src($root . '/app-src/src/lib/types.ts');
$queries3f = src($root . '/app-src/src/lib/queries.ts');
$actions3f = src($root . '/app-src/src/lib/admin-actions.ts');
$kbTypesSlice3f = between($types3f, 'export interface AdminKeyboardData', '}');
check('3F types: keyboard DTO with catalog and limits, no secret fields',
    $kbTypesSlice3f !== ''
    && strpos($types3f, 'export interface AdminKeyboardCatalogItem') !== false
    && strpos($types3f, 'export interface AdminKeyboardLimits') !== false
    && strpos($kbTypesSlice3f, 'rows: string[][]') !== false
    && strpos($kbTypesSlice3f, 'legacy: string[]') !== false
    && strpos($kbTypesSlice3f, 'catalog: AdminKeyboardCatalogItem[]') !== false
    && strpos($kbTypesSlice3f, 'defaults: string[][]') !== false
    && strpos($kbTypesSlice3f, 'limits: AdminKeyboardLimits') !== false
    && strpos($kbTypesSlice3f, 'valid: boolean') !== false
    && strpos($kbTypesSlice3f, 'inline_mode: boolean') !== false
    && strpos($kbTypesSlice3f, 'token') === false);
check('3F queries: lang-scoped key and GET hook',
    strpos($queries3f, "adminKeyboard: (lang: string) => ['admin', 'keyboard', lang] as const") !== false
    && strpos($queries3f, 'export function useAdminKeyboard(lang: string)') !== false
    && strpos($queries3f, "'admin_keyboard_get'") !== false
    && strpos(between($queries3f, 'useAdminKeyboard', 'useAdminCronStatus'), '{ lang }') !== false);
check('3F action: structural caps, duplicate guard, POST literal and object return',
    strpos($actions3f, 'export async function adminKeyboardSet(') !== false
    && strpos($actions3f, "'admin_keyboard_set'") !== false
    && strpos($actions3f, 'KEYBOARD_MAX_ROWS = 13') !== false
    && strpos($actions3f, 'KEYBOARD_MAX_BUTTONS_PER_ROW = 8') !== false
    && strpos($actions3f, 'KEYBOARD_MAX_BUTTONS = 32') !== false
    && strpos($actions3f, 'Duplicate keyboard button') !== false
    && strpos($actions3f, 'crypto.randomUUID') === false);
check('3F action mints no idempotency key',
    strpos(between($actions3f, 'adminKeyboardSet', 'EXPORT_KINDS'), 'idempotency_key') === false);
check('3F admin-actions counts: 88 object returns and 49 idempotency keys',
    substr_count($actions3f, 'return response.obj') === 103
    && substr_count($actions3f, 'idempotency_key:') === 58);
check('Task20 frontend parity: keyboard get/set literals match allow-list exactly',
    isset($t20Phase3fFrontendReads, $t20Phase3fFrontendMutations)
    && $t20Sorted(array_values(array_intersect($t20FrontendReads, $t20Phase3fAdmin))) === $t20Sorted($t20Phase3fFrontendReads)
    && $t20Sorted(array_values(array_intersect($t20FrontendMutations, $t20Phase3fAdmin))) === $t20Sorted($t20Phase3fFrontendMutations));

// --- Phase 3F Task 4: Content-tab keyboard editor and fa/en copy ---
$kbUi3f = src($root . '/app-src/src/components/admin/admin-keyboard.tsx');
$adminScreen3f = src($root . '/app-src/src/screens/admin.tsx');
$i18n3f = src($root . '/app-src/src/lib/i18n.tsx');
$kbContentBranch3f = between($adminScreen3f, "tab === 'content'", "tab === 'accounts'");
check('3F UI: editor mounted in the Content tab after app buttons',
    $kbUi3f !== ''
    && strpos($kbUi3f, 'export function AdminKeyboard()') !== false
    && strpos($adminScreen3f, 'import { AdminKeyboard }') !== false
    && $kbContentBranch3f !== ''
    && strpos($kbContentBranch3f, '<AdminKeyboard />') !== false
    && strpos($kbContentBranch3f, '<AdminAppButtons />') < strpos($kbContentBranch3f, '<AdminKeyboard />'));
check('3F UI: hook, mutation, preview, reset, row/button controls, no raw HTML',
    $kbUi3f !== ''
    && strpos($kbUi3f, 'useAdminKeyboard(') !== false
    && strpos($kbUi3f, 'adminKeyboardSet(') !== false
    && strpos($kbUi3f, 'data-testid="admin-keyboard-preview"') !== false
    && strpos($kbUi3f, 'data-testid="admin-keyboard-row"') !== false
    && strpos($kbUi3f, 'data-testid="admin-keyboard-button"') !== false
    && strpos($kbUi3f, "t('admin.keyboardReset')") !== false
    && strpos($kbUi3f, "t('admin.keyboardSave')") !== false
    && strpos($kbUi3f, 'dangerouslySetInnerHTML') === false
    && strpos($kbUi3f, "'text_sell'") === false);
$kbUsed3f = [];
if (preg_match_all("/'(admin\\.[A-Za-z0-9._]+)'/", $kbUi3f, $kbUsedMatches3f)) {
    $kbUsed3f = array_values(array_unique($kbUsedMatches3f[1]));
}
$kbMissing3f = [];
foreach ($kbUsed3f as $kbUsedKey3f) {
    if (substr_count($i18n3f, "'{$kbUsedKey3f}'") !== 2) {
        $kbMissing3f[] = $kbUsedKey3f;
    }
}
check('3F i18n: every admin.* key used by the keyboard editor exists in fa and en', $kbUsed3f !== [] && $kbMissing3f === []);

// --- Phase 3F Task 5: smoke coverage ---
$smoke3f = src($root . '/app-src/tests/smoke-admin.mjs');
check('3F smoke: fixture, state and mock cases',
    $smoke3f !== ''
    && strpos($smoke3f, 'const ADMIN_KEYBOARD = {') !== false
    && strpos($smoke3f, 'keyboard: structuredClone(ADMIN_KEYBOARD)') !== false
    && strpos($smoke3f, 'keyboardFailOnce: true') !== false
    && strpos($smoke3f, "case 'admin_keyboard_get':") !== false
    && strpos($smoke3f, "case 'admin_keyboard_set':") !== false);
check('3F smoke: edit, 422 retry, save payload and reset flow',
    $smoke3f !== ''
    && strpos($smoke3f, "await step('admin keyboard: edit, 422 retry, save and reset'") !== false
    && strpos($smoke3f, "assert.deepEqual(payloadOf(calls[0]), {") !== false
    && strpos($smoke3f, "getByRole('button', { name: 'Save keyboard' })") !== false
    && strpos($smoke3f, "getByRole('button', { name: 'Reset to default' })") !== false
    && strpos($smoke3f, "assert.equal(await preview.locator('[data-testid=\"admin-keyboard-button\"]').count(), ADMIN_KEYBOARD.defaults.flat().length, 'reset restores the seed rows')") !== false);

// --- Phase 3F Task 6: cross-cutting regression sweep ---
$phase3fHandlers = [
    'admin_keyboard_get' => ['admin_keyboard_get', 'GET'],
    'admin_keyboard_set' => ['admin_keyboard_set', 'POST'],
];
$phase3fPublic = between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];');
$phase3fDispatch = between($miniapp, 'match ($action) {', '};');
foreach ($phase3fHandlers as $phase3fAction => [$phase3fFn, $phase3fMethod]) {
    $phase3fSlice = fnSlice($miniapp, $phase3fFn);
    check("3F sweep: {$phase3fAction} dispatched once", substr_count($phase3fDispatch, "'{$phase3fAction}' =>") === 1);
    check("3F sweep: {$phase3fAction} not public", $phase3fPublic !== '' && strpos($phase3fPublic, $phase3fAction) === false);
    check("3F sweep: {$phase3fAction} method-first {$phase3fMethod}", $phase3fSlice !== '' && strpos($phase3fSlice, "if (\$method !== '{$phase3fMethod}')") !== false && strpos($phase3fSlice, "if (\$method !== '{$phase3fMethod}')") < strpos($phase3fSlice, 'mini_admin_context()'));
    check("3F sweep: {$phase3fAction} 403 not_admin then 402 fresh blocked", $phase3fSlice !== '' && strpos($phase3fSlice, "'msg' => 'not_admin'") !== false && strpos($phase3fSlice, "\$ctx['user']['User_Status']") !== false && strpos($phase3fSlice, 'http_response_code(403)') !== false && strpos($phase3fSlice, 'http_response_code(402)') !== false && strpos($phase3fSlice, 'http_response_code(403)') < strpos($phase3fSlice, 'http_response_code(402)'));
    check("3F sweep: {$phase3fAction} never reads client-supplied user or chat id", $phase3fSlice !== '' && strpos($phase3fSlice, "\$data['user_id']") === false && strpos($phase3fSlice, "\$data['chat_id']") === false);
}
$phase3fRegion = between($miniapp, 'function mini_admin_keyboard_catalog', 'function mini_admin_panel_migrate_enabled');
check('3F sweep: no legacy update() writer', $phase3fRegion !== '' && strpos($phase3fRegion, 'update("') === false && strpos($phase3fRegion, "update('") === false);
check('3F sweep: no SELECT * or column discovery', $phase3fRegion !== '' && strpos($phase3fRegion, 'SELECT *') === false && strpos($phase3fRegion, 'information_schema') === false && strpos($phase3fRegion, "\$data['table']") === false && strpos($phase3fRegion, "\$data['column']") === false);
check('3F sweep: keyboardmain is the only setting column written', $phase3fRegion !== '' && substr_count($phase3fRegion, 'UPDATE setting SET keyboardmain = :keyboardmain') === 1 && strpos($phase3fRegion, 'UPDATE setting SET {$') === false && strpos($phase3fRegion, 'PaySetting') === false && strpos($phase3fRegion, 'shopSetting') === false);
check('3F sweep: no credentials, bot tokens or admin secrets', $phase3fRegion !== '' && strpos($phase3fRegion, 'bot_token') === false && strpos($phase3fRegion, 'webhook_secret') === false && strpos($phase3fRegion, 'admin.password') === false && strpos($phase3fRegion, 'url_panel') === false && strpos($phase3fRegion, 'password_panel') === false && strpos($phase3fRegion, 'secret_code') === false && strpos($phase3fRegion, 'oidc_client_secret') === false && strpos($phase3fRegion, '$APIKEY') === false && strpos($phase3fRegion, 'config.php') === false);
check('3F sweep: no Telegram send and no idempotency machinery', $phase3fRegion !== '' && strpos($phase3fRegion, 'telegram(') === false && strpos($phase3fRegion, 'sendmessage(') === false && strpos($phase3fRegion, 'mini_idempotency') === false);
check('3F sweep: no raw $_GET, no error_log, no debug dump', $phase3fRegion !== '' && strpos($phase3fRegion, '$_GET') === false && strpos($phase3fRegion, 'error_log') === false && strpos($phase3fRegion, 'var_dump') === false && strpos($phase3fRegion, 'print_r') === false);
check('3F sweep: the 2B settings group allow-list stays keyboard-free', $settingsSet !== '' && strpos($settingsSet, 'keyboardmain') === false && strpos($switchMap, 'keyboardmain') === false);

// --- Phase 3F Task 7: browser matrix ---
$browserSrc3f = src($root . '/tests/browser_mode_regression.php');
$authedLine3f = between($browserSrc3f, '$authedActions = [', '];');
check('3F browser authed: two keyboard actions', strpos($authedLine3f, "'admin_keyboard_get'") !== false && strpos($authedLine3f, "'admin_keyboard_set'") !== false);
check('3F browser count labels refreshed to 114 authed / 121 token-less', strpos($browserSrc3f, '7 public -> 200, 145 authed -> 403') !== false && strpos($browserSrc3f, 'all 145 authed actions') !== false && strpos($browserSrc3f, 'all 152 token-less -> 403') !== false && strpos($browserSrc3f, 'all 152 actions') !== false && preg_match_all("/'[A-Za-z0-9_]+'/", $authedLine3f) === 145);

// --- Phase 3G Task 1: gate, panel choices and migrate status ---
// Top-level function slice that stops at the next function of ANY name.
function fnTopSlice(string $source, string $fn): string {
    $start = strpos($source, 'function ' . $fn . '(');
    if ($start === false) { return ''; }
    $end = strpos($source, "\nfunction ", $start + 1);
    $match = strpos($source, "\nmatch (\$action)", $start + 1);
    if ($match !== false && ($end === false || $match < $end)) { $end = $match; }
    return $end === false ? substr($source, $start) : substr($source, $start, $end - $start);
}
$pmEnabled3g = fnTopSlice($miniapp, 'mini_admin_panel_migrate_enabled');
$pmBatch3g = fnTopSlice($miniapp, 'mini_admin_panel_migrate_batch_size');
$pmPanelDto3g = fnTopSlice($miniapp, 'mini_admin_panel_migrate_panel_dto');
$pmPanels3g = fnTopSlice($miniapp, 'mini_admin_panel_migrate_panels');
$pmStatusDto3g = fnTopSlice($miniapp, 'mini_admin_panel_migrate_status_dto');
$pmStatus3g = fnTopSlice($miniapp, 'admin_panel_migrate_status');
checkAdminGate($miniapp, 'admin_panel_migrate_status', 'GET');
check('3G gate: prepared panel_migrate_status read, fail closed',
    $pmEnabled3g !== ''
    && strpos($pmEnabled3g, 'SELECT panel_migrate_status FROM setting LIMIT 1') !== false
    && strpos($pmEnabled3g, '$pdo->prepare(') !== false
    && strpos($pmEnabled3g, "=== '1'") !== false
    && strpos($pmEnabled3g, 'catch (Throwable $e)') !== false
    && strpos($pmEnabled3g, 'return false;') !== false
    && strpos($pmEnabled3g, 'SELECT *') === false);
check('3G batch size: one source of truth at 20',
    $pmBatch3g !== '' && strpos($pmBatch3g, 'return 20;') !== false);
check('3G panel DTO: four picker fields, no credential column',
    $pmPanelDto3g !== ''
    && strpos($pmPanelDto3g, "'name' => (string) (\$row['name_panel'] ?? '')") !== false
    && strpos($pmPanelDto3g, "'code' => (string) (\$row['code_panel'] ?? '')") !== false
    && strpos($pmPanelDto3g, "'type' => (string) (\$row['type'] ?? '')") !== false
    && strpos($pmPanelDto3g, "'status' => (string) (\$row['status'] ?? '')") !== false
    && strpos($pmPanelDto3g, 'url_panel') === false
    && strpos($pmPanelDto3g, 'password_panel') === false
    && strpos($pmPanelDto3g, 'secret_code') === false
    && strpos($pmPanelDto3g, 'username_panel') === false);
check('3G panels: explicit columns, prepared, display order, no SELECT *',
    $pmPanels3g !== ''
    && strpos($pmPanels3g, 'SELECT name_panel, code_panel, type, status FROM marzban_panel ORDER BY display_order, id') !== false
    && strpos($pmPanels3g, '$pdo->prepare(') !== false
    && strpos($pmPanels3g, 'mini_admin_panel_migrate_panel_dto($row)') !== false
    && strpos($pmPanels3g, 'SELECT *') === false);
check('3G status DTO: enabled, batch size and panels only',
    $pmStatusDto3g !== ''
    && strpos($pmStatusDto3g, "'enabled' => \$enabled") !== false
    && strpos($pmStatusDto3g, "'batch_size' => mini_admin_panel_migrate_batch_size()") !== false
    && strpos($pmStatusDto3g, "'panels' => \$panels") !== false
    && strpos($pmStatusDto3g, 'SELECT') === false
    && strpos($pmStatusDto3g, 'token') === false
    && strpos($pmStatusDto3g, 'password') === false);
check('3G status handler: read-only, no audit, no idempotency, no driver call',
    $pmStatus3g !== ''
    && strpos($pmStatus3g, 'mini_admin_panel_migrate_status_dto(mini_admin_panel_migrate_enabled($pdo), mini_admin_panel_migrate_panels($pdo))') !== false
    && strpos($pmStatus3g, 'logApiRequest') === false
    && strpos($pmStatus3g, 'mini_idempotency') === false
    && strpos($pmStatus3g, 'PanelMigrator') === false
    && strpos($pmStatus3g, '->migrate(') === false);
$pmDispatch3g = between($miniapp, 'match ($action) {', '};');
check('3G dispatch: status registered once and not public',
    substr_count($pmDispatch3g, "'admin_panel_migrate_status' =>") === 1
    && strpos(between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];'), 'admin_panel_migrate') === false);

// --- Phase 3G Task 2: migrator factory and single migrate ---
$pmStr3g = fnTopSlice($miniapp, 'mini_admin_panel_migrate_str');
$pmFlag3g = fnTopSlice($miniapp, 'mini_admin_panel_migrate_flag');
$pmItem3g = fnTopSlice($miniapp, 'mini_admin_panel_migrate_item_dto');
$pmFailure3g = fnTopSlice($miniapp, 'mini_admin_panel_migrate_failure');
$pmFactory3g = fnTopSlice($miniapp, 'mini_admin_panel_migrate_migrator');
$pmSingle3g = fnTopSlice($miniapp, 'admin_panel_migrate_single');
checkAdminGate($miniapp, 'admin_panel_migrate_single', 'POST');
check('3G inputs: HTML-decoded strings and strict boolean flags',
    $pmStr3g !== ''
    && strpos($pmStr3g, 'htmlspecialchars_decode(mini_scalar_str($data, $key), ENT_QUOTES)') !== false
    && $pmFlag3g !== ''
    && strpos($pmFlag3g, 'FILTER_VALIDATE_BOOLEAN') !== false
    && strpos($pmFlag3g, 'is_scalar(') !== false);
check('3G item DTO: five fields, no token, subscription URL, configs or msg',
    $pmItem3g !== ''
    && strpos($pmItem3g, "'id_invoice' => \$idInvoice") !== false
    && strpos($pmItem3g, "'phase' =>") !== false
    && strpos($pmItem3g, "'reason' =>") !== false
    && strpos($pmItem3g, "'ok' =>") !== false
    && strpos($pmItem3g, "'source_removed' =>") !== false
    && strpos($pmItem3g, 'token') === false
    && strpos($pmItem3g, 'subscription_url') === false
    && strpos($pmItem3g, 'configs') === false
    && strpos($pmItem3g, "'msg'") === false);
check('3G failure map: not found, conflict, invalid, migrate failed',
    $pmFailure3g !== ''
    && strpos($pmFailure3g, "return [404, 'not_found'];") !== false
    && strpos($pmFailure3g, "return [409, 'conflict'];") !== false
    && strpos($pmFailure3g, "return [422, 'invalid'];") !== false
    && strpos($pmFailure3g, "return [502, 'migrate_failed'];") !== false
    && strpos($pmFailure3g, "'invoice_not_found'") !== false
    && strpos($pmFailure3g, "'in_progress'") !== false
    && strpos($pmFailure3g, "'same_server_requires_confirm'") !== false);
check('3G factory: reuses ManagePanel, keeps the customer notice and reports to the acting admin',
    $pmFactory3g !== ''
    && strpos($pmFactory3g, 'global $ManagePanel;') !== false
    && strpos($pmFactory3g, 'new PanelMigrator($ManagePanel, $pdo, $logger, $notifier)') !== false
    && strpos($pmFactory3g, "languagechange(dirname(__DIR__), \$lang)") !== false
    && strpos($pmFactory3g, "\$texts['users']['panelMigrated']['notice']") !== false
    && strpos($pmFactory3g, "\$adminTexts['panel']['panelMigrateReportLine']") !== false
    && strpos($pmFactory3g, 'sendmessage($actorId,') !== false
    && strpos($pmFactory3g, 'Channel_Report') === false
    && strpos($pmFactory3g, 'catch (Throwable $e)') !== false
    && strpos($pmFactory3g, 'token') === false);
check('3G single: gate before key, claim by action name, exact options',
    $pmSingle3g !== ''
    && strpos($pmSingle3g, 'mini_admin_panel_migrate_enabled($pdo)') !== false
    && strpos($pmSingle3g, 'mini_idempotency_key($data)') !== false
    && strpos($pmSingle3g, 'mini_admin_panel_migrate_enabled($pdo)') < strpos($pmSingle3g, 'mini_idempotency_key($data)')
    && strpos($pmSingle3g, "'idempotency_key_required'") < strpos($pmSingle3g, 'mini_idempotency_claim(')
    && strpos($pmSingle3g, "mini_idempotency_claim(\$pdo, \$actorId, 'admin_panel_migrate_single', \$idemKey)") !== false
    && strpos($pmSingle3g, "->migrate(\$idInvoice, \$targetCode, \$actorId, \$token, ['same_server_confirmed' => \$sameServer])") !== false
    && strpos($pmSingle3g, 'mini_idempotency_store($pdo, $actorId,') !== false
    && stores_before_echo($pmSingle3g));
check('3G single: metadata-only audit',
    $pmSingle3g !== ''
    && strpos($pmSingle3g, "'actor_id' => \$actorId") !== false
    && strpos($pmSingle3g, "'id_invoice' => \$idInvoice") !== false
    && strpos($pmSingle3g, "'target_code' => \$targetCode") !== false
    && preg_match('~logApiRequest\([^;]*\$token~', $pmSingle3g) === 0);
check('3G PanelMigrator is required by the endpoint',
    strpos($miniapp, "require_once __DIR__ . '/../panels/PanelMigrator.php';") !== false);
$pmDispatch3g = between($miniapp, 'match ($action) {', '};');
check('3G dispatch: single registered once', substr_count($pmDispatch3g, "'admin_panel_migrate_single' =>") === 1);

// --- Phase 3G Task 3: bulk dry run and 20-row bulk run ---
$pmPair3g = fnTopSlice($miniapp, 'mini_admin_panel_migrate_pair_source');
$pmDry3g = fnTopSlice($miniapp, 'admin_panel_migrate_bulk_dry_run');
$pmRun3g = fnTopSlice($miniapp, 'admin_panel_migrate_bulk_run');
checkAdminGate($miniapp, 'admin_panel_migrate_bulk_dry_run', 'POST');
checkAdminGate($miniapp, 'admin_panel_migrate_bulk_run', 'POST');
check('3G pair source: both panel codes validated with prepared selects',
    $pmPair3g !== ''
    && strpos($pmPair3g, 'SELECT name_panel FROM marzban_panel WHERE code_panel = :from_code LIMIT 1') !== false
    && strpos($pmPair3g, 'SELECT 1 FROM marzban_panel WHERE code_panel = :to_code LIMIT 1') !== false
    && strpos($pmPair3g, '$fromCode === $toCode') !== false
    && strpos($pmPair3g, '$pdo->prepare(') !== false);
check('3G dry run: read-only, no key, no migrate call, capped items',
    $pmDry3g !== ''
    && strpos($pmDry3g, 'mini_admin_panel_migrate_pair_source($pdo, $fromCode, $toCode)') !== false
    && strpos($pmDry3g, '->bulkDryRun($fromCode, $toCode, $rebuild)') !== false
    && strpos($pmDry3g, "'items_total' => count(\$items)") !== false
    && strpos($pmDry3g, 'array_slice($items, 0, 200)') !== false
    && strpos($pmDry3g, 'mini_idempotency') === false
    && strpos($pmDry3g, '->migrate(') === false);
check('3G bulk run: 20-row cursor batch, stable batch id, keyed replay',
    $pmRun3g !== ''
    && strpos($pmRun3g, 'SELECT id_invoice FROM invoice WHERE Service_location = :source ORDER BY time_sell ASC, id_invoice ASC') !== false
    && strpos($pmRun3g, 'array_search($cursor, $ids, true)') !== false
    && strpos($pmRun3g, '$start = $pos === false ? 0 : $pos + 1;') !== false
    && strpos($pmRun3g, 'array_slice($ids, $start, mini_admin_panel_migrate_batch_size())') !== false
    && strpos($pmRun3g, '$batchId = bin2hex(random_bytes(16));') !== false
    && strpos($pmRun3g, "preg_match('/^[a-f0-9]{32}$/', \$batchId)") !== false
    && strpos($pmRun3g, "mini_idempotency_claim(\$pdo, \$actorId, 'admin_panel_migrate_bulk_run', \$idemKey)") !== false
    && strpos($pmRun3g, "'next_cursor' => \$nextCursor") !== false
    && strpos($pmRun3g, 'mini_idempotency_store($pdo, $actorId,') !== false
    && stores_before_echo($pmRun3g));
check('3G bulk run: per-item migrate carries batch id and both flags',
    $pmRun3g !== ''
    && strpos($pmRun3g, '->migrate($idInvoice, $toCode, $actorId, bin2hex(random_bytes(16)), [') !== false
    && strpos($pmRun3g, "'rebuild_from_invoice' => \$rebuild") !== false
    && strpos($pmRun3g, "'same_server_confirmed' => \$sameServer") !== false
    && strpos($pmRun3g, "'batch_id' => \$batchId") !== false
    && strpos($pmRun3g, 'mini_admin_panel_migrate_item_dto($idInvoice, $result)') !== false);
check('3G bulk run: metadata-only audit',
    $pmRun3g !== ''
    && strpos($pmRun3g, "'batch_id' => \$batchId") !== false
    && strpos($pmRun3g, "'actor_id' => \$actorId") !== false
    && preg_match('~logApiRequest\([^;]*\$token~', $pmRun3g) === 0);
$pmDispatch3g = between($miniapp, 'match ($action) {', '};');
check('3G dispatch: bulk dry run and bulk run registered once',
    substr_count($pmDispatch3g, "'admin_panel_migrate_bulk_dry_run' =>") === 1
    && substr_count($pmDispatch3g, "'admin_panel_migrate_bulk_run' =>") === 1);

// --- Phase 3G Task 4: bulk retry ---
$pmExists3g = fnTopSlice($miniapp, 'mini_admin_panel_migrate_panel_exists');
$pmRetryItems3g = fnTopSlice($miniapp, 'mini_admin_panel_migrate_retry_items');
$pmRetry3g = fnTopSlice($miniapp, 'admin_panel_migrate_bulk_retry');
checkAdminGate($miniapp, 'admin_panel_migrate_bulk_retry', 'POST');
check('3G panel exists: prepared code probe', $pmExists3g !== '' && strpos($pmExists3g, 'SELECT 1 FROM marzban_panel WHERE code_panel = :code LIMIT 1') !== false && strpos($pmExists3g, '$pdo->prepare(') !== false);
check('3G retry scan: latest audit per invoice in the batch, skips migrated rows',
    $pmRetryItems3g !== ''
    && strpos($pmRetryItems3g, "SELECT value FROM service_other WHERE type = 'panel_migrate' ORDER BY id ASC") !== false
    && strpos($pmRetryItems3g, '$pdo->prepare(') !== false
    && strpos($pmRetryItems3g, "\$lastByInvoice[(string) (\$decoded['id_invoice'] ?? '')] = \$decoded;") !== false
    && strpos($pmRetryItems3g, "(string) (\$decoded['batch'] ?? '') !== \$batchId") !== false
    && strpos($pmRetryItems3g, "\$phase === 'done' || \$phase === 'done_source_orphan'") !== false
    && strpos($pmRetryItems3g, "'token' => (string) (\$entry['token'] ?? '')") !== false
    && strpos($pmRetryItems3g, "'rebuild' => !empty(\$entry['source_removed'])") !== false);
check('3G retry: keyed, token reuse, auto rebuild count, batch id preserved',
    $pmRetry3g !== ''
    && strpos($pmRetry3g, "preg_match('/^[a-f0-9]{32}$/', \$batchId)") !== false
    && strpos($pmRetry3g, 'mini_admin_panel_migrate_panel_exists($pdo, $toCode)') !== false
    && strpos($pmRetry3g, "mini_idempotency_claim(\$pdo, \$actorId, 'admin_panel_migrate_bulk_retry', \$idemKey)") !== false
    && strpos($pmRetry3g, "\$token = \$item['token'] !== '' ? \$item['token'] : bin2hex(random_bytes(16));") !== false
    && strpos($pmRetry3g, "'auto_rebuild' => \$autoRebuild") !== false
    && strpos($pmRetry3g, "'next_cursor' => ''") !== false
    && strpos($pmRetry3g, "'batch_id' => \$batchId") !== false
    && stores_before_echo($pmRetry3g));
$pmDispatch3g = between($miniapp, 'match ($action) {', '};');
check('3G dispatch: retry registered once', substr_count($pmDispatch3g, "'admin_panel_migrate_bulk_retry' =>") === 1);

// --- Phase 3G Task 5: frontend migrate types, status hook and mutations ---
$types3g = src($root . '/app-src/src/lib/types.ts');
$queries3g = src($root . '/app-src/src/lib/queries.ts');
$actions3g = src($root . '/app-src/src/lib/admin-actions.ts');
check('3G types: status, panel, item, batch and dry-run DTOs without secrets',
    strpos($types3g, 'export interface AdminPanelMigratePanel') !== false
    && strpos($types3g, 'export interface AdminPanelMigrateStatus') !== false
    && strpos($types3g, 'export interface AdminPanelMigrateItem') !== false
    && strpos($types3g, 'export interface AdminPanelMigrateBatch') !== false
    && strpos($types3g, 'export interface AdminPanelMigrateDryRun') !== false
    && strpos(between($types3g, 'export interface AdminPanelMigrateStatus', 'export interface AdminPanelMigrateItem'), 'enabled: boolean') !== false
    && strpos(between($types3g, 'export interface AdminPanelMigrateStatus', 'export interface AdminPanelMigrateItem'), 'batch_size: number') !== false
    && strpos(between($types3g, 'export interface AdminPanelMigrateBatch', 'export interface AdminPanelMigrateDryRun'), 'next_cursor: string') !== false
    && strpos(between($types3g, 'export interface AdminPanelMigrateBatch', 'export interface AdminPanelMigrateDryRun'), 'auto_rebuild: number') !== false
    && strpos(between($types3g, 'export interface AdminPanelMigrateStatus', 'export interface AdminPanelMigrateDryRun'), 'token') === false
    && strpos(between($types3g, 'export interface AdminPanelMigrateStatus', 'export interface AdminPanelMigrateDryRun'), 'url_panel') === false);
check('3G queries: status key and GET hook',
    strpos($queries3g, "adminPanelMigrateStatus: () => ['admin', 'panel-migrate', 'status'] as const") !== false
    && strpos($queries3g, 'export function useAdminPanelMigrateStatus()') !== false
    && strpos($queries3g, "'admin_panel_migrate_status'") !== false
    && strpos(fnTopSlice($queries3g, 'useAdminPanelMigrateStatus'), "{ method: 'GET' }") !== false);
check('3G actions: four mutations, three keyed',
    strpos($actions3g, 'export async function adminPanelMigrateSingle(') !== false
    && strpos($actions3g, 'export async function adminPanelMigrateBulkDryRun(') !== false
    && strpos($actions3g, 'export async function adminPanelMigrateBulkRun(') !== false
    && strpos($actions3g, 'export async function adminPanelMigrateBulkRetry(') !== false
    && strpos($actions3g, "'admin_panel_migrate_single'") !== false
    && strpos($actions3g, "'admin_panel_migrate_bulk_dry_run'") !== false
    && strpos($actions3g, "'admin_panel_migrate_bulk_run'") !== false
    && strpos($actions3g, "'admin_panel_migrate_bulk_retry'") !== false);
check('3G actions: dry run mints no idempotency key',
    strpos(between($actions3g, 'adminPanelMigrateBulkDryRun', 'adminPanelMigrateBulkRun'), 'idempotency_key') === false);
check('3G admin-actions counts: 92 object returns and 52 idempotency keys',
    substr_count($actions3g, 'return response.obj') === 103
    && substr_count($actions3g, 'idempotency_key:') === 58);
check('Task20 frontend parity: migrate literals match allow-list exactly',
    isset($t20Phase3gFrontendReads, $t20Phase3gFrontendMutations)
    && $t20Sorted(array_values(array_intersect($t20FrontendReads, $t20Phase3gAdmin))) === $t20Sorted($t20Phase3gFrontendReads)
    && $t20Sorted(array_values(array_intersect($t20FrontendMutations, $t20Phase3gAdmin))) === $t20Sorted($t20Phase3gFrontendMutations));
check('Task20 frontend parity Phase P2a reads',
    $t20Sorted(array_values(array_intersect($t20FrontendReads, $t20PhaseP2aAdmin))) === $t20Sorted($t20PhaseP2aFrontendReads));
check('Task20 frontend parity Phase P2a mutations',
    $t20Sorted(array_values(array_intersect($t20FrontendMutations, $t20PhaseP2aAdmin))) === $t20Sorted($t20PhaseP2aFrontendMutations));
check('Task20 frontend parity Phase P3a reads',
    $t20Sorted(array_values(array_intersect($t20FrontendReads, $t20PhaseP3aAdmin))) === $t20Sorted($t20PhaseP3aFrontendReads));
check('Task20 frontend parity Phase P3a mutations',
    $t20Sorted(array_values(array_intersect($t20FrontendMutations, $t20PhaseP3aAdmin))) === $t20Sorted($t20PhaseP3aFrontendMutations));
check('Task20 frontend parity Phase P3b reads',
    $t20Sorted(array_values(array_intersect($t20FrontendReads, $t20PhaseP3bAdmin))) === $t20Sorted($t20PhaseP3bFrontendReads));
check('Task20 frontend parity Phase P3b mutations',
    $t20Sorted(array_values(array_intersect($t20FrontendMutations, $t20PhaseP3bAdmin))) === $t20Sorted($t20PhaseP3bFrontendMutations));
check('Task20 frontend parity Phase PD reads',
    $t20Sorted(array_values(array_intersect($t20FrontendReads, $t20PhasePDAdmin))) === $t20Sorted($t20PhasePDFrontendReads));
check('Task20 frontend parity Phase PD mutations',
    $t20Sorted(array_values(array_intersect($t20FrontendMutations, $t20PhasePDAdmin))) === $t20Sorted($t20PhasePDFrontendMutations));

// --- Phase 3G Task 6: System-tab panel migrate card and copy ---
$pmUi3g = src($root . '/app-src/src/components/admin/admin-panel-migrate.tsx');
$adminScreen3g = src($root . '/app-src/src/screens/admin.tsx');
$i18n3g = src($root . '/app-src/src/lib/i18n.tsx');
$pmSystemBranch3g = between($adminScreen3g, "tab === 'system'", ') : null}');
check('3G UI: mounted in the System tab after exports',
    $pmUi3g !== ''
    && strpos($pmUi3g, 'export function AdminPanelMigrate()') !== false
    && strpos($adminScreen3g, 'import { AdminPanelMigrate }') !== false
    && $pmSystemBranch3g !== ''
    && strpos($pmSystemBranch3g, '<AdminPanelMigrate />') !== false
    && strpos($pmSystemBranch3g, '<AdminExports />') < strpos($pmSystemBranch3g, '<AdminPanelMigrate />'));
check('3G UI: status, pickers, single, dry run, batch and retry controls',
    $pmUi3g !== ''
    && strpos($pmUi3g, 'useAdminPanelMigrateStatus()') !== false
    && strpos($pmUi3g, 'adminPanelMigrateSingle(') !== false
    && strpos($pmUi3g, 'adminPanelMigrateBulkDryRun(') !== false
    && strpos($pmUi3g, 'adminPanelMigrateBulkRun(') !== false
    && strpos($pmUi3g, 'adminPanelMigrateBulkRetry(') !== false
    && strpos($pmUi3g, 'data-testid="admin-panel-migrate-disabled"') !== false
    && strpos($pmUi3g, 'data-testid="admin-panel-migrate-next"') !== false
    && strpos($pmUi3g, 'data-testid="admin-panel-migrate-retry"') !== false
    && strpos($pmUi3g, 'data-testid="admin-panel-migrate-results"') !== false);
check('3G UI: destructive calls go through ConfirmSheet',
    $pmUi3g !== ''
    && strpos($pmUi3g, 'ConfirmSheet') !== false
    && strpos($pmUi3g, 'destructive') !== false
    && strpos($pmUi3g, 'persistentIdempotencyKey(') !== false
    && strpos($pmUi3g, 'clearIdempotencyKey(') !== false
    && strpos($pmUi3g, 'crypto.randomUUID') === false);
check('3G UI: no raw HTML and no credential fields',
    $pmUi3g !== ''
    && strpos($pmUi3g, 'dangerouslySetInnerHTML') === false
    && strpos($pmUi3g, 'password') === false
    && strpos($pmUi3g, 'url_panel') === false
    && strpos($pmUi3g, 'secret') === false
    && strpos($pmUi3g, 'token') === false);
$pmUsed3g = [];
if (preg_match_all("/'(admin\\.[A-Za-z0-9._]+)'/", $pmUi3g, $pmUsedMatches3g)) {
    $pmUsed3g = array_values(array_unique($pmUsedMatches3g[1]));
}
$pmMissing3g = [];
foreach ($pmUsed3g as $pmUsedKey3g) {
    if (substr_count($i18n3g, "'{$pmUsedKey3g}'") !== 2) {
        $pmMissing3g[] = $pmUsedKey3g;
    }
}
check('3G i18n: every admin.* key used by the migrate UI exists in fa and en', $pmUsed3g !== [] && $pmMissing3g === []);
foreach (['incompatible_pair', 'manualsale_blocked', 'unsupported_type', 'target_no_inbounds', 'target_disabled', 'source_unreadable', 'duplicate_on_target', 'on_hold_blocked', 'status_blocked', 'same_server_requires_confirm', 'in_progress'] as $pmReason3g) {
    check("3G i18n: reason {$pmReason3g} in fa and en", substr_count($i18n3g, "'admin.panelMigrateReason.{$pmReason3g}'") === 2);
}

// --- Phase 3G Task 7 (deferred static pin): smoke coverage ---
$smoke3g = src($root . '/app-src/tests/smoke-admin.mjs');
check('3G smoke: fixture, state and mock cases',
    $smoke3g !== ''
    && strpos($smoke3g, 'const ADMIN_PANEL_MIGRATE = {') !== false
    && strpos($smoke3g, 'panelMigrate: structuredClone(ADMIN_PANEL_MIGRATE)') !== false
    && strpos($smoke3g, 'panelMigrateRunFailOnce: true') !== false
    && strpos($smoke3g, "case 'admin_panel_migrate_status':") !== false
    && strpos($smoke3g, "case 'admin_panel_migrate_single':") !== false
    && strpos($smoke3g, "case 'admin_panel_migrate_bulk_dry_run':") !== false
    && strpos($smoke3g, "case 'admin_panel_migrate_bulk_run':") !== false
    && strpos($smoke3g, "case 'admin_panel_migrate_bulk_retry':") !== false);
check('3G smoke: dry run, keyed batch retry, next batch and single confirm',
    $smoke3g !== ''
    && strpos($smoke3g, "await step('admin panel migrate: dry run, batch, retry and single'") !== false
    && strpos($smoke3g, "getByRole('button', { name: 'Dry run' })") !== false
    && strpos($smoke3g, "getByRole('button', { name: 'Run batch' })") !== false
    && strpos($smoke3g, "getByRole('button', { name: 'Run next batch' })") !== false
    && strpos($smoke3g, "getByRole('button', { name: 'Retry failed' })") !== false
    && strpos($smoke3g, "getByRole('button', { name: 'Migrate invoice' })") !== false
    && strpos($smoke3g, 'assert.equal(payloadOf(runCalls[1]).idempotency_key, payloadOf(runCalls[0]).idempotency_key)') !== false
    && strpos($smoke3g, 'assert.notEqual(nextCall.idempotency_key, payloadOf(runCalls[1]).idempotency_key)') !== false);

// --- Phase 3G Task 8: cross-cutting regression sweep ---
$phase3gHandlers = [
    'admin_panel_migrate_status' => 'GET',
    'admin_panel_migrate_single' => 'POST',
    'admin_panel_migrate_bulk_dry_run' => 'POST',
    'admin_panel_migrate_bulk_run' => 'POST',
    'admin_panel_migrate_bulk_retry' => 'POST',
];
$phase3gPublic = between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];');
$phase3gDispatch = between($miniapp, 'match ($action) {', '};');
foreach ($phase3gHandlers as $phase3gAction => $phase3gMethod) {
    $phase3gSlice = fnTopSlice($miniapp, $phase3gAction);
    check("3G sweep: {$phase3gAction} dispatched once", substr_count($phase3gDispatch, "'{$phase3gAction}' =>") === 1);
    check("3G sweep: {$phase3gAction} not public", $phase3gPublic !== '' && strpos($phase3gPublic, $phase3gAction) === false);
    check("3G sweep: {$phase3gAction} method-first {$phase3gMethod}", $phase3gSlice !== '' && strpos($phase3gSlice, "if (\$method !== '{$phase3gMethod}')") !== false && strpos($phase3gSlice, "if (\$method !== '{$phase3gMethod}')") < strpos($phase3gSlice, 'mini_admin_context()'));
    check("3G sweep: {$phase3gAction} 403 not_admin then 402 fresh blocked", $phase3gSlice !== '' && strpos($phase3gSlice, "'msg' => 'not_admin'") !== false && strpos($phase3gSlice, "\$ctx['user']['User_Status']") !== false && strpos($phase3gSlice, 'http_response_code(403)') !== false && strpos($phase3gSlice, 'http_response_code(402)') !== false && strpos($phase3gSlice, 'http_response_code(403)') < strpos($phase3gSlice, 'http_response_code(402)'));
    check("3G sweep: {$phase3gAction} never reads client-supplied user or chat id", $phase3gSlice !== '' && strpos($phase3gSlice, "\$data['user_id']") === false && strpos($phase3gSlice, "\$data['chat_id']") === false);
}
foreach (['admin_panel_migrate_single', 'admin_panel_migrate_bulk_run', 'admin_panel_migrate_bulk_retry'] as $phase3gKeyed) {
    $phase3gSlice = fnTopSlice($miniapp, $phase3gKeyed);
    check("3G sweep: {$phase3gKeyed} requires a key before claiming", $phase3gSlice !== '' && strpos($phase3gSlice, "'idempotency_key_required'") !== false && strpos($phase3gSlice, "'idempotency_key_required'") < strpos($phase3gSlice, 'mini_idempotency_claim('));
    check("3G sweep: {$phase3gKeyed} gate precedes the key", $phase3gSlice !== '' && strpos($phase3gSlice, 'mini_admin_panel_migrate_enabled($pdo)') !== false && strpos($phase3gSlice, 'mini_admin_panel_migrate_enabled($pdo)') < strpos($phase3gSlice, 'mini_idempotency_key($data)'));
}
foreach (['admin_panel_migrate_status', 'admin_panel_migrate_bulk_dry_run'] as $phase3gUnkeyed) {
    $phase3gUnkeyedSlice = fnTopSlice($miniapp, $phase3gUnkeyed);
    check("3G sweep: {$phase3gUnkeyed} stays unkeyed", $phase3gUnkeyedSlice !== '' && strpos($phase3gUnkeyedSlice, 'mini_idempotency') === false);
}
$phase3gRegion = between($miniapp, 'function mini_admin_panel_migrate_enabled', 'function mini_admin_node_str');
$phase3gFactory = fnTopSlice($miniapp, 'mini_admin_panel_migrate_migrator');
$phase3gItemDto = fnTopSlice($miniapp, 'mini_admin_panel_migrate_item_dto');
check('3G sweep: no legacy update() writer', $phase3gRegion !== '' && strpos($phase3gRegion, 'update("') === false && strpos($phase3gRegion, "update('") === false);
check('3G sweep: no SELECT * or column discovery', $phase3gRegion !== '' && strpos($phase3gRegion, 'SELECT *') === false && strpos($phase3gRegion, 'information_schema') === false && strpos($phase3gRegion, "\$data['table']") === false && strpos($phase3gRegion, "\$data['column']") === false);
check('3G sweep: no panel or admin credentials in the region', $phase3gRegion !== '' && strpos($phase3gRegion, 'url_panel') === false && strpos($phase3gRegion, 'password_panel') === false && strpos($phase3gRegion, 'secret_code') === false && strpos($phase3gRegion, 'username_panel') === false && strpos($phase3gRegion, 'bot_token') === false && strpos($phase3gRegion, 'webhook_secret') === false && strpos($phase3gRegion, 'admin.password') === false && strpos($phase3gRegion, 'oidc_client_secret') === false && strpos($phase3gRegion, '$APIKEY') === false);
check('3G sweep: the migration token never reaches a DTO, audit or log', $phase3gRegion !== '' && preg_match('~logApiRequest\([^;]*\$token~', $phase3gRegion) === 0 && $phase3gItemDto !== '' && strpos($phase3gItemDto, 'token') === false && strpos($phase3gRegion, "'configs'") === false);
check('3G sweep: no raw $_GET, no var_dump or print_r', $phase3gRegion !== '' && strpos($phase3gRegion, '$_GET') === false && strpos($phase3gRegion, 'var_dump') === false && strpos($phase3gRegion, 'print_r') === false);
check('3G sweep: Telegram sends and error_log are confined to the migrator factory', $phase3gFactory !== '' && substr_count($phase3gFactory, 'sendmessage(') === 2 && substr_count($phase3gRegion, 'sendmessage(') === 2 && substr_count($phase3gRegion, 'telegram(') === 0 && substr_count($phase3gRegion, 'error_log(') === substr_count($phase3gFactory, 'error_log('));
check('3G sweep: batch size and batch id literals stay in one place', substr_count($phase3gRegion, 'return 20;') === 1 && strpos($phase3gRegion, 'mini_admin_panel_migrate_batch_size()') !== false && substr_count($phase3gRegion, "preg_match('/^[a-f0-9]{32}$/', \$batchId)") === 2);
check('3G sweep: the 2B settings allow-list stays migrate-free', $settingsSet !== '' && $switchMap !== '' && strpos($settingsSet, 'panel_migrate_status') === false && strpos($switchMap, 'panel_migrate_status') === false);
foreach (['admin_panel_migrate_single', 'admin_panel_migrate_bulk_dry_run', 'admin_panel_migrate_bulk_run', 'admin_panel_migrate_bulk_retry'] as $phase3gGated) {
    $phase3gGatedSlice = fnTopSlice($miniapp, $phase3gGated);
    $phase3gGate = $phase3gGatedSlice === '' ? '' : between($phase3gGatedSlice, 'if (!mini_admin_panel_migrate_enabled($pdo))', 'return;');
    check("3G sweep: {$phase3gGated} refuses a disabled gate with 403 migrate_disabled", $phase3gGate !== '' && strpos($phase3gGate, 'http_response_code(403)') !== false && strpos($phase3gGate, "'msg' => 'migrate_disabled'") !== false);
}
check('3G sweep: exactly four migrate POSTs enforce the enabled gate', $phase3gRegion !== '' && substr_count($phase3gRegion, 'if (!mini_admin_panel_migrate_enabled($pdo))') === 4 && substr_count($phase3gRegion, "'msg' => 'migrate_disabled'") === 4);

// --- Phase 3G Task 9: browser matrix ---
$browserSrc3g = src($root . '/tests/browser_mode_regression.php');
$authedLine3g = between($browserSrc3g, '$authedActions = [', '];');
check('3G browser authed: five migrate actions', strpos($authedLine3g, "'admin_panel_migrate_status'") !== false && strpos($authedLine3g, "'admin_panel_migrate_single'") !== false && strpos($authedLine3g, "'admin_panel_migrate_bulk_dry_run'") !== false && strpos($authedLine3g, "'admin_panel_migrate_bulk_run'") !== false && strpos($authedLine3g, "'admin_panel_migrate_bulk_retry'") !== false);
check('3G browser count labels refreshed to 119 authed / 126 token-less', strpos($browserSrc3g, '7 public -> 200, 145 authed -> 403') !== false && strpos($browserSrc3g, 'all 145 authed actions') !== false && strpos($browserSrc3g, 'all 152 token-less -> 403') !== false && strpos($browserSrc3g, 'all 152 actions') !== false && preg_match_all("/'[A-Za-z0-9_]+'/", $authedLine3g) === 145);

// --- Phase 3H Task 1: node helpers and list read ---
function checkNodeGate(string $source, string $fn, string $method): void {
    $slice = fnTopSlice($source, $fn);
    $m = strpos($slice, "if (\$method !== '{$method}')");
    $c = strpos($slice, 'mini_admin_context()');
    check("3H {$fn} method-first {$method} + 403 not_admin + fresh blocked 402", $slice !== '' && $m !== false && $c !== false && $m < $c && strpos($slice, 'http_response_code(403)') !== false && strpos($slice, "'msg' => 'not_admin'") !== false && strpos($slice, "\$ctx['user']['User_Status']") !== false && strpos($slice, 'http_response_code(402)') !== false);
}
$nodeStr3h = fnTopSlice($miniapp, 'mini_admin_node_str');
$nodePanel3h = fnTopSlice($miniapp, 'mini_admin_node_panel');
$nodeId3h = fnTopSlice($miniapp, 'mini_admin_node_id');
$nodeCall3h = fnTopSlice($miniapp, 'mini_admin_node_call');
$nodeRows3h = fnTopSlice($miniapp, 'mini_admin_node_rows');
$nodeSummary3h = fnTopSlice($miniapp, 'mini_admin_node_summary_dto');
$nodesList3h = fnTopSlice($miniapp, 'admin_nodes_list');
check('3H input string: trimmed HTML-decoded scalar', $nodeStr3h !== '' && strpos($nodeStr3h, 'htmlspecialchars_decode(mini_scalar_str($data, $key), ENT_QUOTES)') !== false);
check('3H panel guard: prepared explicit non-secret columns', $nodePanel3h !== '' && strpos($nodePanel3h, 'SELECT name_panel, code_panel, type, status FROM marzban_panel WHERE name_panel = :panel_name LIMIT 1') !== false && strpos($nodePanel3h, '$pdo->prepare(') !== false && strpos($nodePanel3h, 'SELECT *') === false && strpos($nodePanel3h, 'url_panel') === false && strpos($nodePanel3h, 'password_panel') === false && strpos($nodePanel3h, 'secret_code') === false);
check('3H node id: digits-only bounded positive int', $nodeId3h !== '' && strpos($nodeId3h, "preg_match('/^\\d{1,18}$/', \$clean)") !== false && strpos($nodeId3h, 'return $id > 0 ? $id : 0;') !== false);
check('3H panel call: explicit status/error/data normalization', $nodeCall3h !== '' && strpos($nodeCall3h, "'ok' => \$error === '' && \$status >= 200 && \$status < 300") !== false && strpos($nodeCall3h, "'gone' => \$status === 404") !== false && strpos($nodeCall3h, 'json_decode(') !== false);
check('3H rows: nodes wrapper or bare list, id-less rows skipped', $nodeRows3h !== '' && strpos($nodeRows3h, "isset(\$payload['nodes']) && is_array(\$payload['nodes'])") !== false && strpos($nodeRows3h, "isset(\$row['id'])") !== false);
check('3H summary DTO: explicit allow-list without secrets', $nodeSummary3h !== '' && strpos($nodeSummary3h, "'usage_coefficient' => (float)") !== false && strpos($nodeSummary3h, "'xray_version' =>") !== false && strpos($nodeSummary3h, 'url_panel') === false && strpos($nodeSummary3h, 'password_panel') === false && strpos($nodeSummary3h, 'secret') === false && strpos($nodeSummary3h, 'token') === false && strpos($nodeSummary3h, 'certificate') === false && strpos($nodeSummary3h, 'api_key') === false);
checkNodeGate($miniapp, 'admin_nodes_list', 'GET');
check('3H list: marzban-only panel then Get_Nodes', $nodesList3h !== '' && strpos($nodesList3h, 'mini_admin_node_panel($pdo, $panelName)') !== false && strpos($nodesList3h, "['type'] ?? '') !== 'marzban'") !== false && strpos($nodesList3h, 'mini_admin_node_call(Get_Nodes($panelName))') !== false && strpos($nodesList3h, 'mini_admin_node_summary_dto($row)') !== false && strpos($nodesList3h, "'panel_name' => \$panelName, 'nodes' => \$nodes") !== false && strpos($nodesList3h, 'mini_idempotency') === false && strpos($nodesList3h, 'logApiRequest') === false);
$nodeDispatch3h = between($miniapp, 'match ($action) {', '};');
check('3H dispatch: nodes list registered once and not public', substr_count($nodeDispatch3h, "'admin_nodes_list' => admin_nodes_list(\$data, \$method),") === 1 && strpos(between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];'), 'admin_nodes_list') === false);
$t20DispatchPhase3h = array_values(array_diff($t20DispatchAdmin, $t20AdminActions, $t20Phase2aAdmin, $t20Phase2bAdmin, $t20Phase2cAdmin, $t20Phase2c2Admin, $t20Phase2c3Admin, $t20Phase2d1Admin, $t20Phase2d2Admin, $t20Phase2d3Admin, $t20Phase2d4Admin, $t20Phase2d4bAdmin, $t20Phase2d4cAdmin, $t20Phase2d5Admin, $t20Phase2e1Admin, $t20Phase3aAdmin, $t20Phase3bAdmin, $t20Phase3cAdmin, $t20Phase3dAdmin, $t20Phase3eAdmin, $t20Phase3fAdmin, $t20Phase3gAdmin, $t20PhaseP2aAdmin, $t20PhaseP2cAdmin, $t20PhaseP3aAdmin, $t20PhaseP3bAdmin, $t20PhasePDAdmin));
check('Task20 dispatch Phase 3H delta matches allow-list exactly', isset($t20DispatchPhase3h, $t20Phase3hAdmin) && $t20Sorted($t20DispatchPhase3h) === $t20Sorted($t20Phase3hAdmin));
$t20DispatchPhaseP2c = array_values(array_diff($t20DispatchAdmin, $t20AdminActions, $t20Phase2aAdmin, $t20Phase2bAdmin, $t20Phase2cAdmin, $t20Phase2c2Admin, $t20Phase2c3Admin, $t20Phase2d1Admin, $t20Phase2d2Admin, $t20Phase2d3Admin, $t20Phase2d4Admin, $t20Phase2d4bAdmin, $t20Phase2d4cAdmin, $t20Phase2d5Admin, $t20Phase2e1Admin, $t20Phase3aAdmin, $t20Phase3bAdmin, $t20Phase3cAdmin, $t20Phase3dAdmin, $t20Phase3eAdmin, $t20Phase3fAdmin, $t20Phase3gAdmin, $t20Phase3hAdmin, $t20PhaseP2aAdmin, $t20PhaseP3aAdmin, $t20PhaseP3bAdmin, $t20PhasePDAdmin));
check('Task20 dispatch P2c delta matches allow-list exactly', $t20Sorted($t20DispatchPhaseP2c) === $t20Sorted($t20PhaseP2cAdmin));
$t20DispatchPhaseP2a = array_values(array_diff($t20DispatchAdmin, $t20AdminActions, $t20Phase2aAdmin, $t20Phase2bAdmin, $t20Phase2cAdmin, $t20Phase2c2Admin, $t20Phase2c3Admin, $t20Phase2d1Admin, $t20Phase2d2Admin, $t20Phase2d3Admin, $t20Phase2d4Admin, $t20Phase2d4bAdmin, $t20Phase2d4cAdmin, $t20Phase2d5Admin, $t20Phase2e1Admin, $t20Phase3aAdmin, $t20Phase3bAdmin, $t20Phase3cAdmin, $t20Phase3dAdmin, $t20Phase3eAdmin, $t20Phase3fAdmin, $t20Phase3gAdmin, $t20Phase3hAdmin, $t20PhaseP2cAdmin, $t20PhaseP3aAdmin, $t20PhaseP3bAdmin, $t20PhasePDAdmin));
check('Task20 dispatch P2a delta matches allow-list exactly', $t20Sorted($t20DispatchPhaseP2a) === $t20Sorted($t20PhaseP2aAdmin));
$t20DispatchPhaseP3a = array_values(array_diff($t20DispatchAdmin, $t20AdminActions, $t20Phase2aAdmin, $t20Phase2bAdmin, $t20Phase2cAdmin, $t20Phase2c2Admin, $t20Phase2c3Admin, $t20Phase2d1Admin, $t20Phase2d2Admin, $t20Phase2d3Admin, $t20Phase2d4Admin, $t20Phase2d4bAdmin, $t20Phase2d4cAdmin, $t20Phase2d5Admin, $t20Phase2e1Admin, $t20Phase3aAdmin, $t20Phase3bAdmin, $t20Phase3cAdmin, $t20Phase3dAdmin, $t20Phase3eAdmin, $t20Phase3fAdmin, $t20Phase3gAdmin, $t20Phase3hAdmin, $t20PhaseP2aAdmin, $t20PhaseP2cAdmin, $t20PhaseP3bAdmin, $t20PhasePDAdmin));
check('Task20 dispatch P3a delta matches allow-list exactly', $t20Sorted($t20DispatchPhaseP3a) === $t20Sorted($t20PhaseP3aAdmin));
$t20DispatchPhaseP3b = array_values(array_diff($t20DispatchAdmin, $t20AdminActions, $t20Phase2aAdmin, $t20Phase2bAdmin, $t20Phase2cAdmin, $t20Phase2c2Admin, $t20Phase2c3Admin, $t20Phase2d1Admin, $t20Phase2d2Admin, $t20Phase2d3Admin, $t20Phase2d4Admin, $t20Phase2d4bAdmin, $t20Phase2d4cAdmin, $t20Phase2d5Admin, $t20Phase2e1Admin, $t20Phase3aAdmin, $t20Phase3bAdmin, $t20Phase3cAdmin, $t20Phase3dAdmin, $t20Phase3eAdmin, $t20Phase3fAdmin, $t20Phase3gAdmin, $t20Phase3hAdmin, $t20PhaseP2aAdmin, $t20PhaseP2cAdmin, $t20PhaseP3aAdmin, $t20PhasePDAdmin));
check('Task20 dispatch P3b delta matches allow-list exactly', $t20Sorted($t20DispatchPhaseP3b) === $t20Sorted($t20PhaseP3bAdmin));
$t20DispatchPhasePD = array_values(array_diff($t20DispatchAdmin, $t20AdminActions, $t20Phase2aAdmin, $t20Phase2bAdmin, $t20Phase2cAdmin, $t20Phase2c2Admin, $t20Phase2c3Admin, $t20Phase2d1Admin, $t20Phase2d2Admin, $t20Phase2d3Admin, $t20Phase2d4Admin, $t20Phase2d4bAdmin, $t20Phase2d4cAdmin, $t20Phase2d5Admin, $t20Phase2e1Admin, $t20Phase3aAdmin, $t20Phase3bAdmin, $t20Phase3cAdmin, $t20Phase3dAdmin, $t20Phase3eAdmin, $t20Phase3fAdmin, $t20Phase3gAdmin, $t20Phase3hAdmin, $t20PhaseP2aAdmin, $t20PhaseP2cAdmin, $t20PhaseP3aAdmin, $t20PhaseP3bAdmin));
check('Task20 dispatch PD delta matches allow-list exactly', $t20Sorted($t20DispatchPhasePD) === $t20Sorted($t20PhasePDAdmin));

// --- Phase 3H Task 2: node detail and parser key ---
$getParser3h = between($miniapp, '$data = array(', '} elseif ($method == "POST")');
check('3H GET parser: node_id int key next to panel_name', strpos($getParser3h, "'node_id' => isset(\$_GET['node_id']) && is_numeric(\$_GET['node_id']) ? (int) \$_GET['node_id'] : 0,") !== false);
$nodeDetailDto3h = fnTopSlice($miniapp, 'mini_admin_node_detail_dto');
$nodeUsage3h = fnTopSlice($miniapp, 'mini_admin_node_usage');
$nodeDetail3h = fnTopSlice($miniapp, 'admin_node_detail');
check('3H detail DTO: explicit allow-list with usage, no secrets', $nodeDetailDto3h !== '' && strpos($nodeDetailDto3h, "'port' => (int)") !== false && strpos($nodeDetailDto3h, "'api_port' => (int)") !== false && strpos($nodeDetailDto3h, "'usage_total' => \$uplink + \$downlink") !== false && strpos($nodeDetailDto3h, "'usage_available' => \$usageAvailable") !== false && strpos($nodeDetailDto3h, 'url_panel') === false && strpos($nodeDetailDto3h, 'password_panel') === false && strpos($nodeDetailDto3h, 'token') === false && strpos($nodeDetailDto3h, 'certificate') === false && strpos($nodeDetailDto3h, 'api_key') === false);
check('3H usage: lifetime counters first, panel fallback, failure non-fatal', $nodeUsage3h !== '' && strpos($nodeUsage3h, "isset(\$node['uplink'])") !== false && strpos($nodeUsage3h, "\$node['lifetime_uplink'] ?? \$node['uplink']") !== false && strpos($nodeUsage3h, 'Get_usage_Nodes($panelName)') !== false && strpos($nodeUsage3h, "(int) (\$row['node_id'] ?? 0) === \$nodeId") !== false && strpos($nodeUsage3h, 'return [0, 0, false];') !== false);
checkNodeGate($miniapp, 'admin_node_detail', 'GET');
check('3H detail: 404 gone, 502 panel error, DTO echoed', $nodeDetail3h !== '' && strpos($nodeDetail3h, "if (\$call['gone'])") !== false && strpos($nodeDetail3h, "'msg' => 'not_found'") !== false && strpos($nodeDetail3h, "'msg' => 'panel_error'") !== false && strpos($nodeDetail3h, 'mini_admin_node_usage($panelName, $nodeId, $node)') !== false && strpos($nodeDetail3h, 'mini_admin_node_detail_dto($node, $uplink, $downlink, $usageAvailable)') !== false && strpos($nodeDetail3h, 'mini_idempotency') === false && strpos($nodeDetail3h, 'logApiRequest') === false);
check('3H detail dispatch: registered once and not public', substr_count($nodeDispatch3h, "'admin_node_detail' => admin_node_detail(\$data, \$method),") === 1 && strpos(between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];'), 'admin_node_detail') === false);

// --- Phase 3H Task 3: node update ---
$nodeChanges3h = fnTopSlice($miniapp, 'mini_admin_node_changes');
$nodeUpdate3h = fnTopSlice($miniapp, 'admin_node_update');
check('3H changes: explicit allow-list, null invalid, no mass assignment', $nodeChanges3h !== '' && strpos($nodeChanges3h, "array_key_exists('name', \$data)") !== false && strpos($nodeChanges3h, "array_key_exists('address', \$data)") !== false && strpos($nodeChanges3h, "array_key_exists('usage_coefficient', \$data)") !== false && strpos($nodeChanges3h, 'is_finite($coefficient)') !== false && strpos($nodeChanges3h, 'return null;') !== false && strpos($nodeChanges3h, 'foreach ($data') === false && strpos($nodeChanges3h, "['id']") === false && strpos($nodeChanges3h, "['api_port']") === false);
checkNodeGate($miniapp, 'admin_node_update', 'POST');
check('3H update: existence precheck then Modifyuser_node, 502 on non-node result', $nodeUpdate3h !== '' && strpos($nodeUpdate3h, 'Get_Node($panelName, (string) $nodeId)') !== false && strpos($nodeUpdate3h, '$changes === null || $changes === []') !== false && strpos($nodeUpdate3h, 'Modifyuser_node($panelName, (string) $nodeId, $changes)') !== false && strpos($nodeUpdate3h, "!is_array(\$result) || !isset(\$result['id'])") !== false && strpos($nodeUpdate3h, "'updated' => true") !== false && strpos($nodeUpdate3h, 'mini_idempotency') === false && strpos($nodeUpdate3h, 'logApiRequest') === false && strpos($nodeUpdate3h, 'update("') === false && strpos($nodeUpdate3h, 'SELECT ') === false);
check('3H update dispatch: registered once and not public', substr_count($nodeDispatch3h, "'admin_node_update' => admin_node_update(\$data, \$method),") === 1 && strpos(between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];'), 'admin_node_update') === false);

// --- Phase 3H Task 4: keyed node delete ---
$nodeDelete3h = fnTopSlice($miniapp, 'admin_node_delete');
$nodeDeleteStore3h = strpos($nodeDelete3h, "mini_idempotency_store(\$pdo, \$actorId, 'admin_node_delete', \$idemKey, \$responseJson);");
$nodeDeleteEcho3h = strpos($nodeDelete3h, 'echo $responseJson;');
checkNodeGate($miniapp, 'admin_node_delete', 'POST');
check('3H delete: key required before claim', $nodeDelete3h !== '' && strpos($nodeDelete3h, "'idempotency_key_required'") !== false && strpos($nodeDelete3h, "'idempotency_key_required'") < strpos($nodeDelete3h, 'mini_idempotency_claim('));
check('3H delete: replay returns the stored response', $nodeDelete3h !== '' && strpos($nodeDelete3h, "if (\$claim['state'] === 'replay')") !== false && strpos($nodeDelete3h, "echo \$claim['response'];") !== false);
check('3H delete: panel 404 is success, other failure 502', $nodeDelete3h !== '' && strpos($nodeDelete3h, 'removenode($panelName, (string) $nodeId)') !== false && strpos($nodeDelete3h, "if (!\$call['ok'] && !\$call['gone'])") !== false && strpos($nodeDelete3h, "'msg' => 'panel_error'") !== false);
check('3H delete: metadata audit and store-before-echo', $nodeDelete3h !== '' && strpos($nodeDelete3h, 'logApiRequest($headers,') !== false && strpos($nodeDelete3h, "'admin_node_delete'") !== false && strpos($nodeDelete3h, "'node_id' => \$nodeId") !== false && $nodeDeleteStore3h !== false && $nodeDeleteEcho3h !== false && $nodeDeleteStore3h < $nodeDeleteEcho3h);
check('3H delete dispatch: registered once and not public', substr_count($nodeDispatch3h, "'admin_node_delete' => admin_node_delete(\$data, \$method),") === 1 && strpos(between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];'), 'admin_node_delete') === false);

// --- Phase 3H Task 5: node reconnect ---
$nodeReconnect3h = fnTopSlice($miniapp, 'admin_node_reconnect');
checkNodeGate($miniapp, 'admin_node_reconnect', 'POST');
check('3H reconnect: panel call, 404 gone, 502 failure, no idempotency', $nodeReconnect3h !== '' && strpos($nodeReconnect3h, 'reconnect_node($panelName, (string) $nodeId)') !== false && strpos($nodeReconnect3h, "if (\$call['gone'])") !== false && strpos($nodeReconnect3h, "'msg' => 'not_found'") !== false && strpos($nodeReconnect3h, "'msg' => 'panel_error'") !== false && strpos($nodeReconnect3h, "'reconnected' => true") !== false && strpos($nodeReconnect3h, 'mini_idempotency') === false && strpos($nodeReconnect3h, 'logApiRequest') === false);
check('3H reconnect dispatch: registered once and not public', substr_count($nodeDispatch3h, "'admin_node_reconnect' => admin_node_reconnect(\$data, \$method),") === 1 && strpos(between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];'), 'admin_node_reconnect') === false);

// --- Phase 3H Task 9: cross-cutting regression sweep ---
$phase3hHandlers = [
    'admin_nodes_list' => 'GET',
    'admin_node_detail' => 'GET',
    'admin_node_update' => 'POST',
    'admin_node_delete' => 'POST',
    'admin_node_reconnect' => 'POST',
];
$phase3hPublic = between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];');
$phase3hDispatch = between($miniapp, 'match ($action) {', '};');
foreach ($phase3hHandlers as $phase3hAction => $phase3hMethod) {
    $phase3hSlice = fnTopSlice($miniapp, $phase3hAction);
    check("3H sweep: {$phase3hAction} dispatched once", substr_count($phase3hDispatch, "'{$phase3hAction}' =>") === 1);
    check("3H sweep: {$phase3hAction} not public", $phase3hPublic !== '' && strpos($phase3hPublic, $phase3hAction) === false);
    check("3H sweep: {$phase3hAction} method-first {$phase3hMethod}", $phase3hSlice !== '' && strpos($phase3hSlice, "if (\$method !== '{$phase3hMethod}')") !== false && strpos($phase3hSlice, "if (\$method !== '{$phase3hMethod}')") < strpos($phase3hSlice, 'mini_admin_context()'));
    check("3H sweep: {$phase3hAction} 403 not_admin then 402 fresh blocked", $phase3hSlice !== '' && strpos($phase3hSlice, "'msg' => 'not_admin'") !== false && strpos($phase3hSlice, "\$ctx['user']['User_Status']") !== false && strpos($phase3hSlice, 'http_response_code(403)') !== false && strpos($phase3hSlice, 'http_response_code(402)') !== false && strpos($phase3hSlice, 'http_response_code(403)') < strpos($phase3hSlice, 'http_response_code(402)'));
    check("3H sweep: {$phase3hAction} never reads client-supplied user or chat id", $phase3hSlice !== '' && strpos($phase3hSlice, "\$data['user_id']") === false && strpos($phase3hSlice, "\$data['chat_id']") === false);
    $phase3hPanelAt = strpos($phase3hSlice, 'mini_admin_node_panel($pdo, $panelName)');
    $phase3hNodeCallAt = false;
    foreach (['Get_Nodes(', 'Get_Node(', 'removenode(', 'reconnect_node(', 'Modifyuser_node('] as $phase3hCallLiteral) {
        $phase3hCallAt = strpos($phase3hSlice, $phase3hCallLiteral);
        if ($phase3hCallAt !== false && ($phase3hNodeCallAt === false || $phase3hCallAt < $phase3hNodeCallAt)) {
            $phase3hNodeCallAt = $phase3hCallAt;
        }
    }
    check("3H sweep: {$phase3hAction} resolves the panel before any node call", $phase3hPanelAt !== false && $phase3hNodeCallAt !== false && $phase3hPanelAt < $phase3hNodeCallAt && strpos($phase3hSlice, "['type'] ?? '') !== 'marzban'") !== false);
}
foreach (['admin_nodes_list', 'admin_node_detail', 'admin_node_update', 'admin_node_reconnect'] as $phase3hUnkeyed) {
    check("3H sweep: {$phase3hUnkeyed} stays unkeyed", strpos(fnTopSlice($miniapp, $phase3hUnkeyed), 'mini_idempotency') === false);
}
$phase3hRegion = between($miniapp, 'function mini_admin_node_str', 'match ($action)');
check('3H sweep: exactly one panel guard query, five type checks', $phase3hRegion !== '' && substr_count($phase3hRegion, 'SELECT name_panel, code_panel, type, status FROM marzban_panel WHERE name_panel = :panel_name LIMIT 1') === 1 && substr_count($phase3hRegion, "!== 'marzban'") === 5);
check('3H sweep: no legacy update() writer, no SELECT * and no column discovery', $phase3hRegion !== '' && strpos($phase3hRegion, 'update("') === false && strpos($phase3hRegion, "update('") === false && strpos($phase3hRegion, 'SELECT *') === false && strpos($phase3hRegion, 'information_schema') === false && strpos($phase3hRegion, "\$data['table']") === false && strpos($phase3hRegion, "\$data['column']") === false);
check('3H sweep: no panel or admin credentials in the region', $phase3hRegion !== '' && strpos($phase3hRegion, 'url_panel') === false && strpos($phase3hRegion, 'password_panel') === false && strpos($phase3hRegion, 'secret_code') === false && strpos($phase3hRegion, 'username_panel') === false && strpos($phase3hRegion, 'datelogin') === false && strpos($phase3hRegion, 'bot_token') === false && strpos($phase3hRegion, 'webhook_secret') === false && strpos($phase3hRegion, 'admin.password') === false && strpos($phase3hRegion, 'oidc_client_secret') === false && strpos($phase3hRegion, '$APIKEY') === false);
check('3H sweep: no raw $_GET, no Telegram send, no debug dump', $phase3hRegion !== '' && strpos($phase3hRegion, '$_GET') === false && strpos($phase3hRegion, 'sendmessage(') === false && strpos($phase3hRegion, 'telegram(') === false && strpos($phase3hRegion, 'var_dump') === false && strpos($phase3hRegion, 'print_r') === false);
$phase3hDtos = fnTopSlice($miniapp, 'mini_admin_node_summary_dto') . fnTopSlice($miniapp, 'mini_admin_node_detail_dto');
foreach (["'certificate'", "'api_key'", "'token'", "'url_panel'", "'password_panel'", "'secret_code'", "'username_panel'", "'bot_token'", "'webhook_secret'"] as $phase3hBanned) {
    check("3H sweep: node DTOs never emit {$phase3hBanned}", $phase3hDtos !== '' && strpos($phase3hDtos, $phase3hBanned) === false);
}
$phase3hDelete = fnTopSlice($miniapp, 'admin_node_delete');
check('3H sweep: delete is the only keyed handler and audits metadata only', $phase3hDelete !== '' && strpos($phase3hDelete, 'mini_idempotency_claim(') !== false && strpos($phase3hDelete, 'logApiRequest($headers,') !== false && strpos($phase3hDelete, "'admin_node_delete'") !== false && preg_match('~logApiRequest\([^;]*token~', $phase3hDelete) === 0 && strpos($phase3hDelete, 'password') === false);
check('3H sweep: the 2B settings allow-list stays node-free', $settingsSet !== '' && $switchMap !== '' && strpos($settingsSet, 'usage_coefficient') === false && strpos($switchMap, 'usage_coefficient') === false);

// --- Phase 3H Task 10: browser matrix ---
$browserSrc3h = src($root . '/tests/browser_mode_regression.php');
$authedLine3h = between($browserSrc3h, '$authedActions = [', '];');
check('3H browser authed: five node actions', strpos($authedLine3h, "'admin_nodes_list'") !== false && strpos($authedLine3h, "'admin_node_detail'") !== false && strpos($authedLine3h, "'admin_node_update'") !== false && strpos($authedLine3h, "'admin_node_delete'") !== false && strpos($authedLine3h, "'admin_node_reconnect'") !== false);
check('3H browser count labels refreshed to 124 authed / 138 token-less', strpos($browserSrc3h, '7 public -> 200, 145 authed -> 403') !== false && strpos($browserSrc3h, 'all 145 authed actions') !== false && strpos($browserSrc3h, 'all 152 token-less -> 403') !== false && strpos($browserSrc3h, 'all 152 actions') !== false && preg_match_all("/'[A-Za-z0-9_]+'/", $authedLine3h) === 145);

// --- P1 Task 1: role labels ---
$i18nP1a = src($root . '/app-src/src/lib/i18n.tsx');
check(
    'P1 role labels: f is a regular user in fa/en, admin Seller and n/n2 untouched',
    strpos($i18nP1a, "'admin.depositRole.f': 'کاربر عادی',") !== false
    && strpos($i18nP1a, "'admin.depositRole.f': 'Regular user',") !== false
    && strpos($i18nP1a, "'admin.depositRole.n': 'نماینده',") !== false
    && strpos($i18nP1a, "'admin.depositRole.n': 'Representative',") !== false
    && strpos($i18nP1a, "'admin.depositRole.n2': 'نماینده ویژه',") !== false
    && strpos($i18nP1a, "'admin.depositRole.n2': 'Senior representative',") !== false
    && strpos($i18nP1a, "'admin.depositRole.allusers': 'همه کاربران',") !== false
    && strpos($i18nP1a, "'admin.depositRole.allusers': 'All users',") !== false
    && strpos($i18nP1a, "'admin.accountRole.Seller': 'فروشنده',") !== false
    && strpos($i18nP1a, "'admin.accountRole.Seller': 'Seller',") !== false
);

// --- P1 Task 2: cron duration view ---
$formatP1b = src($root . '/app-src/src/lib/format.ts');
$cronP1b = src($root . '/app-src/src/components/admin/admin-cron.tsx');
$i18nP1b = src($root . '/app-src/src/lib/i18n.tsx');
check(
    'P1 duration helper: d/h/m/s decomposition, zero-part rules and clamp',
    $formatP1b !== ''
    && strpos($formatP1b, 'export function formatDuration(totalSeconds: number): string') !== false
    && strpos($formatP1b, 'Number.isFinite(totalSeconds)') !== false
    && strpos($formatP1b, 'Math.max(0, Math.floor(totalSeconds))') !== false
    && strpos($formatP1b, '86400') !== false
    && strpos($formatP1b, '3600') !== false
    && strpos($formatP1b, 'parts.length === 0') !== false
    && strpos($formatP1b, 'parts.join') !== false
);
check(
    'P1 cron UI: switch toggles h/m/s for dispatcher and every job last-run',
    $cronP1b !== ''
    && strpos($cronP1b, 'data-testid="admin-cron-time-view"') !== false
    && strpos($cronP1b, '<Switch') !== false
    && strpos($cronP1b, 'formatDuration(') !== false
    && strpos($cronP1b, 'data-testid="admin-cron-dispatcher-ago"') !== false
    && strpos($cronP1b, 'data-testid={`admin-cron-job-ago-${job.job}`}') !== false
    && strpos($cronP1b, "t('admin.cronNormalTimeView')") !== false
);
check('P1 cron i18n: normal time view in fa and en', substr_count($i18nP1b, "'admin.cronNormalTimeView'") === 2);

// --- P1 Task 3: admin user list filters (backend) ---
$usersListP1c = between($miniapp, 'function mini_admin_users_list', 'function mini_admin_user_detail');
$getParserP1c = between($miniapp, 'if ($method == "GET")', '} elseif ($method == "POST")');
check(
    'P1 users list: filter allow-lists and balance validation fail closed',
    $usersListP1c !== ''
    && strpos($usersListP1c, "['', 'all', 'Active', 'block']") !== false
    && strpos($usersListP1c, "['', 'all', 'f', 'n', 'n2']") !== false
    && strpos($usersListP1c, "['', 'all', 'customer', 'notcustomer']") !== false
    && strpos($usersListP1c, 'minBalanceRaw') !== false
    && strpos($usersListP1c, 'maxBalanceRaw') !== false
    && strpos($usersListP1c, '$minBalance > $maxBalance') !== false
    && strpos($usersListP1c, 'http_response_code(422)') !== false
);
check(
    'P1 users list: bound SQL clauses for status, agent, invoice split and balance range',
    $usersListP1c !== ''
    && strpos($usersListP1c, 'User_Status = :status') !== false
    && strpos($usersListP1c, 'agent = :agent') !== false
    && strpos($usersListP1c, 'EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = u.id)') !== false
    && strpos($usersListP1c, 'NOT EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = u.id)') !== false
    && strpos($usersListP1c, 'Balance >= :min_balance') !== false
    && strpos($usersListP1c, 'Balance <= :max_balance') !== false
    && strpos($usersListP1c, 'FROM user u{$whereSql}') !== false
    && strpos($usersListP1c, 'SELECT *') === false
);
check(
    'P1 GET parser: customer/min/max balance are sanitized strings, status and agent already exist',
    $getParserP1c !== ''
    && strpos($getParserP1c, "'customer' => isset(\$_GET['customer']) && is_string(\$_GET['customer']) ? \$_GET['customer'] : ''") !== false
    && strpos($getParserP1c, "'min_balance' => isset(\$_GET['min_balance']) && is_string(\$_GET['min_balance']) ? \$_GET['min_balance'] : ''") !== false
    && strpos($getParserP1c, "'max_balance' => isset(\$_GET['max_balance']) && is_string(\$_GET['max_balance']) ? \$_GET['max_balance'] : ''") !== false
    && strpos($getParserP1c, "'status' =>") !== false
    && strpos($getParserP1c, "'agent' =>") !== false
);

// --- P1 Task 4: admin user filters (frontend) ---
$usersUiP1d = src($root . '/app-src/src/components/admin/admin-users.tsx');
$queriesP1d = src($root . '/app-src/src/lib/queries.ts');
$i18nP1d = src($root . '/app-src/src/lib/i18n.tsx');
check(
    'P1 users UI: five filter controls feed the list hook',
    $usersUiP1d !== ''
    && strpos($usersUiP1d, 'id="admin-user-status-filter"') !== false
    && strpos($usersUiP1d, 'id="admin-user-agent-filter"') !== false
    && strpos($usersUiP1d, 'id="admin-user-customer-filter"') !== false
    && strpos($usersUiP1d, 'id="admin-user-min-balance"') !== false
    && strpos($usersUiP1d, 'id="admin-user-max-balance"') !== false
    && strpos($usersUiP1d, "status: status === 'all' ? undefined : status") !== false
    && strpos($usersUiP1d, "customer: customer === 'all' ? undefined : customer") !== false
    && strpos($usersUiP1d, 'minBalance: minBalanceSearch') !== false
    && strpos($usersUiP1d, 'maxBalance: maxBalanceSearch') !== false
);
check(
    'P1 users query: params object key and GET payload carry every filter',
    $queriesP1d !== ''
    && strpos($queriesP1d, "adminUsers: (params: AdminUsersParams) => ['admin', 'users', params] as const") !== false
    && strpos($queriesP1d, 'queryKeys.adminUsers(filters)') !== false
    && strpos($queriesP1d, 'status: status || undefined') !== false
    && strpos($queriesP1d, 'agent: agent || undefined') !== false
    && strpos($queriesP1d, 'customer: customer || undefined') !== false
    && strpos($queriesP1d, 'min_balance: minBalance || undefined') !== false
    && strpos($queriesP1d, 'max_balance: maxBalance || undefined') !== false
);
$p1NewKeys = ['admin.userStatusFilter', 'admin.userStatus.all', 'admin.userStatus.active', 'admin.userStatus.blocked', 'admin.agentFilter', 'admin.agentFilter.all', 'admin.customerFilter', 'admin.customerFilter.all', 'admin.customerFilter.customer', 'admin.customerFilter.notcustomer', 'admin.minBalance', 'admin.maxBalance'];
foreach ($p1NewKeys as $p1Key) {
    check("P1 i18n {$p1Key} fa+en", substr_count($i18nP1d, "'{$p1Key}'") === 2);
}

// --- P1 Task 5: admin translation pass ---
$usersUiP1e = src($root . '/app-src/src/components/admin/admin-users.tsx');
$discountsP1e = src($root . '/app-src/src/components/admin/admin-discounts.tsx');
$i18nP1e = src($root . '/app-src/src/lib/i18n.tsx');
check(
    'P1 translation pass: UUID label, discount agent options and product placeholder use t()',
    $usersUiP1e !== ''
    && $discountsP1e !== ''
    && strpos($usersUiP1e, '>UUID</Label>') === false
    && strpos($usersUiP1e, "t('admin.uuidLabel')") !== false
    && strpos($usersUiP1e, "admin.userStatus.active") !== false
    && strpos($usersUiP1e, "admin.userStatus.blocked") !== false
    && strpos($discountsP1e, '<option value="">allusers</option>') === false
    && strpos($discountsP1e, "t('admin.depositRole.allusers')") !== false
    && strpos($discountsP1e, 'placeholder="all"') === false
    && strpos($discountsP1e, "placeholder={t('admin.typeAll')}") !== false
    && substr_count($i18nP1e, "'admin.uuidLabel'") === 2
);

// --- P1 Task 6: Nodes tab removed from the miniapp UI (backend stays) ---
$adminScreenP1f = src($root . '/app-src/src/screens/admin.tsx');
$queriesP1f = src($root . '/app-src/src/lib/queries.ts');
$actionsP1f = src($root . '/app-src/src/lib/admin-actions.ts');
$typesP1f = src($root . '/app-src/src/lib/types.ts');
$i18nP1f = src($root . '/app-src/src/lib/i18n.tsx');
$dispatchP1f = between($miniapp, 'match ($action) {', '};');
$browserP1f = src($root . '/tests/browser_mode_regression.php');
check(
    'P1 nodes UI removal: component, tab, hooks, mutations, DTOs and copy are gone',
    !is_file($root . '/app-src/src/components/admin/admin-nodes.tsx')
    && strpos($adminScreenP1f, 'AdminNodes') === false
    && strpos($adminScreenP1f, "'nodes'") === false
    && strpos($queriesP1f, 'adminNodes:') === false
    && strpos($queriesP1f, 'adminNodeDetail:') === false
    && strpos($queriesP1f, 'useAdminNodes(') === false
    && strpos($queriesP1f, 'useAdminNodeDetail(') === false
    && strpos($actionsP1f, 'adminNodeUpdate(') === false
    && strpos($actionsP1f, 'adminNodeReconnect(') === false
    && strpos($actionsP1f, 'adminNodeDelete(') === false
    && strpos($typesP1f, 'AdminNodeSummary') === false
    && strpos($typesP1f, 'AdminNodesData') === false
    && strpos($typesP1f, 'AdminNodeDetail') === false
    && strpos($i18nP1f, "'admin.tabNodes'") === false
    && strpos($i18nP1f, "'admin.nodeDeleteConfirm'") === false
);
check(
    'P1 nodes backend untouched: five actions still dispatched and browser-listed',
    substr_count($dispatchP1f, "'admin_nodes_list' =>") === 1
    && substr_count($dispatchP1f, "'admin_node_detail' =>") === 1
    && substr_count($dispatchP1f, "'admin_node_update' =>") === 1
    && substr_count($dispatchP1f, "'admin_node_delete' =>") === 1
    && substr_count($dispatchP1f, "'admin_node_reconnect' =>") === 1
    && strpos(between($browserP1f, '$authedActions = [', '];'), "'admin_node_delete'") !== false
);
check(
    'P1 nodes UI removal: one keyed mutation fewer, object returns unchanged',
    substr_count($actionsP1f, 'idempotency_key:') === 58
    && substr_count($actionsP1f, 'return response.obj') === 103
);

// --- P2a Task 1: advanced settings read + browser/runtime writes ---
$advGetP2a = between($miniapp, 'function mini_admin_advanced_settings_get', 'function mini_admin_advanced_settings_set');
$advSetP2a = between($miniapp, 'function mini_admin_advanced_settings_set', 'function mini_admin_bot_texts_get');
$advDtoP2a = between($miniapp, 'function mini_advanced_settings_dto', 'function mini_admin_advanced_settings_get');
$advGroupsP2a = between($miniapp, 'function mini_advanced_setting_groups', 'function mini_advanced_settings_dto');
$dispatchP2a = between($miniapp, 'match ($action) {', 'default =>');
$browserP2a = src($root . '/tests/browser_mode_regression.php');
$selfP2a = src($root . '/tests/miniapp_regression.php');
check(
    'P2a advanced settings: both actions dispatched once and never public',
    substr_count($dispatchP2a, "'admin_advanced_settings_get' =>") === 1
    && substr_count($dispatchP2a, "'admin_advanced_settings_set' =>") === 1
    && strpos(between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];'), 'admin_advanced_settings') === false
);
check(
    'P2a advanced settings GET: admin gate first, explicit DTO call',
    $advGetP2a !== ''
    && strpos($advGetP2a, "if (\$method !== 'GET')") !== false
    && strpos($advGetP2a, 'mini_admin_context()') !== false
    && strpos($advGetP2a, "'not_admin'") !== false
    && strpos($advGetP2a, "'user blocked'") !== false
    && strpos($advGetP2a, 'mini_advanced_settings_dto($pdo)') !== false
);
check(
    'P2a advanced settings DTO: explicit columns, masked secret, no bot key or admin password',
    $advDtoP2a !== ''
    && strpos($advDtoP2a, 'SELECT browser_login_enabled') !== false
    && strpos($advDtoP2a, 'mini_admin_secret_hint(') !== false
    && strpos($advDtoP2a, 'APIKEY') === false
    && strpos($advDtoP2a, "'password'") === false
    && strpos($advDtoP2a, 'SELECT *') === false
);
check(
    'P2a advanced settings set: group allow-list and fixed column writers only',
    $advSetP2a !== ''
    && strpos($advSetP2a, '$groups = mini_advanced_setting_groups();') !== false
    && strpos($advSetP2a, 'array_keys($groups)') !== false
    && strpos($advSetP2a, 'UPDATE setting SET ') !== false
    && strpos($advSetP2a, 'mini_admin_gateway_credential_write(') !== false
    && strpos($advSetP2a, 'mini_admin_shop_setting_write(') !== false
    && strpos($advSetP2a, 'update("setting"') === false
    && strpos($advSetP2a, '$_REQUEST') === false
);
check(
    'P2a advanced settings groups: browser/runtime frozen allow-list',
    $advGroupsP2a !== ''
    && strpos($advGroupsP2a, "'browser_login_enabled'") !== false
    && strpos($advGroupsP2a, "'browser_login_bot_username'") !== false
    && strpos($advGroupsP2a, "'oidc_client_id'") !== false
    && strpos($advGroupsP2a, "'oidc_client_secret'") !== false
    && strpos($advGroupsP2a, "'statuspayg'") !== false
    && strpos($advGroupsP2a, "'statuscleanup'") !== false
    && strpos($advGroupsP2a, "'cleanupdays'") !== false
    && strpos($advGroupsP2a, "'cleanupnotify'") !== false
    && strpos($advGroupsP2a, "'owner_inactive_days'") !== false
    && strpos($advGroupsP2a, "'card_protect_content'") !== false
);
$settingSchemaP2a = src($root . '/db/tables/setting.php');
$paySchemaP2a = src($root . '/db/tables/PaySetting.php');
$shopSchemaP2a = src($root . '/db/tables/shopSetting.php');
check(
    'P2a allow-listed columns exist in the shipped schemas',
    strpos($settingSchemaP2a, "'browser_login_enabled'") !== false
    && strpos($settingSchemaP2a, "'browser_login_bot_username'") !== false
    && strpos($settingSchemaP2a, "'oidc_client_id'") !== false
    && strpos($settingSchemaP2a, "'oidc_client_secret'") !== false
    && strpos($settingSchemaP2a, "'owner_inactive_days'") !== false
    && strpos($settingSchemaP2a, "'card_protect_content'") !== false
    && strpos($paySchemaP2a, "'statuspayg'") !== false
    && strpos($shopSchemaP2a, "'statuscleanup'") !== false
    && strpos($shopSchemaP2a, "'cleanupdays'") !== false
    && strpos($shopSchemaP2a, "'cleanupnotify'") !== false
);
check(
    'P2a browser matrix lists both advanced settings actions',
    substr_count($browserP2a, "'admin_advanced_settings_get'") === 1
    && substr_count($browserP2a, "'admin_advanced_settings_set'") === 1
);
check(
    'P2a dispatch parity list contains both advanced settings actions exactly once',
    preg_match('/^\$t20PhaseP2aAdmin = \[(.*?)\];/m', $selfP2a, $p2aListMatch) === 1
    && substr_count($p2aListMatch[1], "'admin_advanced_settings_get'") === 1
    && substr_count($p2aListMatch[1], "'admin_advanced_settings_set'") === 1
);

// --- P2a Task 2: security/gateway writes + shared IP helpers ---
$advSetP2b = between($miniapp, 'function mini_admin_advanced_settings_set', 'function mini_admin_bot_texts_get');
$gatewayCatalogP2b = between($miniapp, 'function mini_advanced_gateway_catalog', 'function mini_advanced_settings_dto');
$ipLibP2b = src($root . '/lib/ip_allowlist.php');
$panelConfigP2b = src($root . '/panel/inc/config.php');
$functionsP2b = src($root . '/function.php');
$keyboardP2b = src($root . '/keyboard.php');
check(
    'P2a shared IP helpers: one definition in lib, required by function.php and panel config',
    $ipLibP2b !== ''
    && substr_count($ipLibP2b, 'function panel_ip_in_cidr(') === 1
    && substr_count($ipLibP2b, 'function panel_valid_ip_entry(') === 1
    && substr_count($ipLibP2b, 'function panel_ip_allowed(') === 1
    && strpos($panelConfigP2b, 'function panel_valid_ip_entry(') === false
    && strpos($panelConfigP2b, 'function panel_ip_allowed(') === false
    && strpos($functionsP2b, "require_once __DIR__ . '/lib/ip_allowlist.php'") !== false
);
check(
    'P2a gateway catalog: fixed PaySetting keys, off values from the shared config, no request input',
    $gatewayCatalogP2b !== ''
    && strpos($gatewayCatalogP2b, 'get_payment_gateways_config()') !== false
    && strpos($gatewayCatalogP2b, "'chashbackcart'") !== false
    && strpos($gatewayCatalogP2b, "'cashbacknowpayment'") !== false
    && strpos($gatewayCatalogP2b, "\$config['off_value']") !== false
    && strpos($gatewayCatalogP2b, '$_GET') === false
    && strpos($gatewayCatalogP2b, '$_POST') === false
    && substr_count($functionsP2b, "'off_value' =>") === 12
    && strpos($keyboardP2b, "'off' => \$gatewayMenu['off']") === false
);
check(
    'P2a security writes: password verify/hash/rate limit and IP lock-out guard',
    $advSetP2b !== ''
    && strpos($advSetP2b, 'password_verify(') !== false
    && strpos($advSetP2b, 'hash_equals(') !== false
    && strpos($advSetP2b, 'PASSWORD_BCRYPT') !== false
    && strpos($advSetP2b, "'cost' => 12") !== false
    && strpos($advSetP2b, 'UPDATE admin SET password = :hash WHERE id_admin = :id') !== false
    && strpos($advSetP2b, "'admin_password_change'") !== false
    && strpos($advSetP2b, "'current_password'") !== false
    && strpos($advSetP2b, "'new_password'") !== false
    && strpos($advSetP2b, 'panel_valid_ip_entry(') !== false
    && strpos($advSetP2b, 'panel_ip_allowed(') !== false
    && strpos($advSetP2b, "'would_lock_out'") !== false
    && strpos($advSetP2b, 'panel_allowed_ips') !== false
    && strpos(src($root . '/db/tables/setting.php'), "'panel_allowed_ips'") !== false
);
check(
    'P2a gateway writes: catalog-selected keys, min<=max, cashback only when mapped',
    $advSetP2b !== ''
    && strpos($advSetP2b, 'mini_advanced_gateway_catalog()') !== false
    && strpos($advSetP2b, "\$def['status']") !== false
    && strpos($advSetP2b, "\$def['min']") !== false
    && strpos($advSetP2b, "\$def['max']") !== false
    && strpos($advSetP2b, "\$def['cashback']") !== false
    && strpos($advSetP2b, 'mini_admin_gateway_credential_write(') !== false
);
check(
    'P2a security writes: malformed allowed_ips and NUL passwords are rejected',
    $advSetP2b !== ''
    && strpos($advSetP2b, "!is_string(\$data['allowed_ips'] ?? null)") !== false
    && strpos($advSetP2b, 'str_contains($new, "\0")') !== false
);
check(
    'P2a set: transport-decoded values, passwords never trimmed',
    $advSetP2b !== ''
    && strpos($advSetP2b, "mini_transport_str(\$data, 'group')") !== false
    && strpos($advSetP2b, 'mini_transport_str($data, $field)') !== false
    && strpos($advSetP2b, "mini_transport_str(\$data, 'current_password')") !== false
    && strpos($advSetP2b, "mini_transport_str(\$data, 'new_password')") !== false
    && strpos($advSetP2b, "mini_transport_str(\$data, 'allowed_ips')") !== false
    && strpos($advSetP2b, "mini_transport_str(\$data, 'gateway')") !== false
    && strpos($advSetP2b, 'trim($current)') === false
    && strpos($advSetP2b, 'trim($new)') === false
);
check(
    'P2a set: unknown keys rejected before validation and writes',
    $advSetP2b !== ''
    && strpos($advSetP2b, "\$allowedKeys = ['actions' => true, 'group' => true, 'user_id' => true];") !== false
    && strpos($advSetP2b, 'if (!isset($allowedKeys[(string) $key]))') !== false
    && strpos($advSetP2b, '$allowedKeys[\'allowed_ips\'] = true;') !== false
    && strpos($advSetP2b, '$allowedKeys[\'current_password\'] = true;') !== false
    && strpos($advSetP2b, '$allowedKeys[\'new_password\'] = true;') !== false
    && strpos($advSetP2b, "foreach (['gateway', 'enabled', 'min', 'max', 'cashback'] as \$key)") !== false
    && strpos($advSetP2b, 'if (!isset($allowedKeys[(string) $key]))') < strpos($advSetP2b, '$changed = [];')
);
$allowedKeysP2 = between($advSetP2b, '$allowedKeys = [', 'foreach (array_keys($data) as $key)');
check(
    'P2a set: clear_ keys are allow-listed only for secret fields',
    $allowedKeysP2 !== ''
    && substr_count($allowedKeysP2, "'clear_' . \$field") === 1
    && strpos($allowedKeysP2, "if (\$def['kind'] === 'secret')") !== false
);
check(
    'P2a set: null/array/empty toggles are 422 in the group loop and the gateway',
    $advSetP2b !== ''
    && strpos($advSetP2b, "if (\$raw === null || is_array(\$raw) || (is_string(\$raw) && trim(\$raw) === ''))") !== false
    && strpos($advSetP2b, "if (\$rawEnabled === null || is_array(\$rawEnabled) || (is_string(\$rawEnabled) && trim(\$rawEnabled) === ''))") !== false
);
check(
    'P2a browser username: leading @ stripped before the frozen pattern',
    $advGroupsP2a !== ''
    && strpos($advGroupsP2a, "'strip_at' => true") !== false
    && strpos($advSetP2b, "if (!empty(\$def['strip_at']) && str_starts_with(\$value, '@'))") !== false
);

// Behavioral: transport decoding restores every character sanitize_recursive
// escaped, including &, quotes and <>, and never trims the value.
$transportHelperP2 = extractFunction($miniapp, 'mini_transport_str');
$scalarHelperP2 = extractFunction($miniapp, 'mini_scalar_str');
if ($transportHelperP2 === '' || $scalarHelperP2 === '') {
    check('P2a transport decode helper extractable', false);
} else {
    if (!function_exists('mini_scalar_str')) {
        eval($scalarHelperP2);
    }
    if (!function_exists('mini_transport_str')) {
        eval($transportHelperP2);
    }
    foreach (['p@ss&word', "q\"uo'te<>", ' leading-and-trailing '] as $transportValueP2) {
        $escapedP2 = htmlspecialchars($transportValueP2, ENT_QUOTES, 'UTF-8');
        check(
            'P2a transport decode round-trips ' . json_encode($transportValueP2),
            mini_transport_str(['value' => $escapedP2], 'value') === $transportValueP2
        );
    }
}

// --- P2a Task 3: browser/runtime settings cards ---
$typesP2c = src($root . '/app-src/src/lib/types.ts');
$queriesP2c = src($root . '/app-src/src/lib/queries.ts');
$actionsP2c = src($root . '/app-src/src/lib/admin-actions.ts');
$adminScreenP2c = src($root . '/app-src/src/screens/admin.tsx');
$browserCardP2c = src($root . '/app-src/src/components/admin/admin-browser-login-settings.tsx');
$runtimeCardP2c = src($root . '/app-src/src/components/admin/admin-runtime-settings.tsx');
$i18nP2c = src($root . '/app-src/src/lib/i18n.tsx');
$selfP2c = src($root . '/tests/miniapp_regression.php');
check(
    'P2a frontend: DTO, query key, read hook and guarded mutation are wired',
    strpos($typesP2c, 'export interface AdminAdvancedSettings {') !== false
    && strpos($typesP2c, 'export type AdminAdvancedSettingsGroup =') !== false
    && strpos($queriesP2c, "adminAdvancedSettings: ['admin', 'advanced-settings'] as const") !== false
    && strpos($queriesP2c, "'admin_advanced_settings_get'") !== false
    && strpos($actionsP2c, "'admin_advanced_settings_set'") !== false
    && strpos($actionsP2c, 'function adminAdvancedSettingsSet(') !== false
);
check(
    'P2a browser/runtime cards render in the settings tab with fixed testids',
    $browserCardP2c !== ''
    && $runtimeCardP2c !== ''
    && strpos($browserCardP2c, 'data-testid="admin-browser-login-settings"') !== false
    && strpos($browserCardP2c, 'data-testid="admin-browser-login-save"') !== false
    && strpos($runtimeCardP2c, 'data-testid="admin-runtime-settings"') !== false
    && strpos($runtimeCardP2c, 'data-testid="admin-runtime-save"') !== false
    && strpos($adminScreenP2c, '<AdminBrowserLoginSettings />') !== false
    && strpos($adminScreenP2c, '<AdminRuntimeSettings />') !== false
);
$p2aKeys1 = ['admin.browserLoginTitle', 'admin.browserLoginEnabled', 'admin.browserLoginUsername', 'admin.browserLoginUsernameHint', 'admin.oidcClientId', 'admin.oidcClientSecret', 'admin.oidcClientSecretHint', 'admin.oidcSecretClear', 'admin.runtimeTitle', 'admin.paygEnabled', 'admin.cleanupEnabled', 'admin.cleanupDays', 'admin.cleanupNotify', 'admin.ownerInactiveDays', 'admin.cardProtectContent', 'admin.advancedSave', 'admin.advancedSaved'];
foreach ($p2aKeys1 as $p2aKey) {
    check("P2a i18n {$p2aKey} fa+en", substr_count($i18nP2c, "'{$p2aKey}'") === 2);
}
check(
    'P2a admin-actions counts: one new object return, no new idempotency key',
    substr_count($actionsP2c, 'return response.obj') === 103
    && substr_count($actionsP2c, 'idempotency_key:') === 58
);
check(
    'P2a frontend parity lists contain the new read and mutation',
    preg_match('/^\$t20PhaseP2aFrontendReads = \[(.*?)\];/m', $selfP2c, $p2aReadsMatch) === 1
    && preg_match('/^\$t20PhaseP2aFrontendMutations = \[(.*?)\];/m', $selfP2c, $p2aMutationsMatch) === 1
    && substr_count($p2aReadsMatch[1], "'admin_advanced_settings_get'") === 1
    && substr_count($p2aMutationsMatch[1], "'admin_advanced_settings_set'") === 1
);

// --- P2a Task 4: security/gateway settings cards ---
$securityCardP2d = src($root . '/app-src/src/components/admin/admin-security-settings.tsx');
$gatewayCardP2d = src($root . '/app-src/src/components/admin/admin-gateway-settings.tsx');
$actionsP2d = src($root . '/app-src/src/lib/admin-actions.ts');
$adminScreenP2d = src($root . '/app-src/src/screens/admin.tsx');
$i18nP2d = src($root . '/app-src/src/lib/i18n.tsx');
check(
    'P2a security card: current/new/confirm, mismatch guard, IP save',
    $securityCardP2d !== ''
    && strpos($securityCardP2d, 'data-testid="admin-security-settings"') !== false
    && strpos($securityCardP2d, 'data-testid="admin-security-password-save"') !== false
    && strpos($securityCardP2d, 'data-testid="admin-security-ips-save"') !== false
    && strpos($securityCardP2d, "adminAdvancedSettingsSet('security_password'") !== false
    && strpos($securityCardP2d, "adminAdvancedSettingsSet('security_ips'") !== false
    && strpos($securityCardP2d, "t('admin.passwordMismatch')") !== false
    && strpos($securityCardP2d, 'current_password') !== false
    && strpos($securityCardP2d, 'new_password') !== false
);
check(
    'P2a gateway card: one save per catalog gateway, cashback disabled when unmapped',
    $gatewayCardP2d !== ''
    && strpos($gatewayCardP2d, 'data-testid="admin-gateway-settings"') !== false
    && strpos($gatewayCardP2d, 'data-testid={`admin-gateway-save-${item.gateway}`}') !== false
    && strpos($gatewayCardP2d, "adminAdvancedSettingsSet('gateway'") !== false
    && strpos($gatewayCardP2d, 'item.cashback === null') !== false
    && strpos($gatewayCardP2d, 'dir="ltr"') !== false
);
check(
    'P2a gateway card: max = 0 (unlimited) is not rejected by the min/max guard',
    strpos($gatewayCardP2d, 'if (max > 0 && min > max)') !== false
    && strpos($gatewayCardP2d, 'if (min > max)') === false
);
check(
    'P2a browser card: clearing the OIDC secret sends the clear flag, never an empty value',
    $browserCardP2c !== ''
    && strpos($browserCardP2c, 'fields.clear_oidc_client_secret = true') !== false
    && strpos($browserCardP2c, "fields.oidc_client_secret = ''") === false
);
check(
    'P2a browser card: leading @ stripped from the username before saving',
    $browserCardP2c !== ''
    && strpos($browserCardP2c, "username.trim().replace(/^@/, '')") !== false
);
check(
    'P2a action guard: five frozen groups only',
    $actionsP2d !== ''
    && strpos($actionsP2d, "const ADVANCED_SETTING_GROUPS = ['browser', 'runtime', 'security_ips', 'security_password', 'gateway'] as const") !== false
);
check(
    'P2a security/gateway cards render in the settings tab',
    strpos($adminScreenP2d, '<AdminSecuritySettings />') !== false
    && strpos($adminScreenP2d, '<AdminGatewaySettings />') !== false
);
$p2aKeys2 = ['admin.securityTitle', 'admin.adminPasswordTitle', 'admin.currentPassword', 'admin.newPassword', 'admin.confirmNewPassword', 'admin.passwordChanged', 'admin.passwordMismatch', 'admin.allowedIps', 'admin.allowedIpsHint', 'admin.allowedIpsLockOut', 'admin.gatewaysTitle', 'admin.gatewayEnabled', 'admin.gatewayMin', 'admin.gatewayMax', 'admin.gatewayCashback', 'admin.gatewayMinMaxInvalid'];
foreach ($p2aKeys2 as $p2aKey2) {
    check("P2a i18n {$p2aKey2} fa+en", substr_count($i18nP2d, "'{$p2aKey2}'") === 2);
}

// --- P2b Task 5: user import backend ---
$importOptionsP2e = between($miniapp, 'function mini_import_options', 'function mini_import_submit');
$importSubmitP2e = between($miniapp, 'function mini_import_submit', 'function mini_ticket_status');
$importEnabledP2e = between($miniapp, 'function mini_import_enabled', 'function mini_import_panels');
$importPanelsP2e = between($miniapp, 'function mini_import_panels', 'function mini_import_options');
$dispatchP2e = between($miniapp, 'match ($action) {', 'default =>');
$browserP2e = src($root . '/tests/browser_mode_regression.php');
check(
    'P2b import actions dispatched once as user actions and never public',
    substr_count($dispatchP2e, "'import_options' =>") === 1
    && substr_count($dispatchP2e, "'import_submit' =>") === 1
    && strpos(between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];'), 'import_') === false
    && substr_count($browserP2e, "'import_options'") === 1
    && substr_count($browserP2e, "'import_submit'") === 1
);
check(
    'P2b import enabled mirrors the bot flag and keyboard button',
    $importEnabledP2e !== ''
    && strpos($importEnabledP2e, "import_sub_enabled") !== false
    && strpos($importEnabledP2e, "check_active_btn(") !== false
    && strpos($importEnabledP2e, "'text_importsub'") !== false
);
check(
    'P2b import panels: bot panel predicate plus miniapp visibility, agent-scoped',
    $importPanelsP2e !== ''
    && strpos($importPanelsP2e, "status = 'active'") !== false
    && strpos($importPanelsP2e, "(agent = :agent OR agent = 'all')") !== false
    && strpos($importPanelsP2e, "COALESCE(import_sub_status, 'onimportsub') = 'onimportsub'") !== false
    && strpos($importPanelsP2e, 'mini_panel_visible(') !== false
    && strpos($importPanelsP2e, 'ORDER BY display_order, id') !== false
);
check(
    'P2b import options: enabled flag decides the panel list, no user rows returned',
    $importOptionsP2e !== ''
    && strpos($importOptionsP2e, 'mini_import_enabled($setting)') !== false
    && strpos($importOptionsP2e, 'mini_import_panels($pdo, $usercheck)') !== false
    && strpos($importOptionsP2e, "'enabled'") !== false
    && strpos($importOptionsP2e, "'panels'") !== false
    && strpos($importOptionsP2e, 'import_request') === false
);
check(
    'P2b import submit: validation, duplicate guard, rate limit and bot helpers',
    $importSubmitP2e !== ''
    && strpos($importSubmitP2e, "['username', 'url']") !== false
    && strpos($importSubmitP2e, '~(?!_)^[a-zA-Z0-9_]{2,100}(?<!_)$~') !== false
    && strpos($importSubmitP2e, 'FILTER_VALIDATE_URL') !== false
    && strpos($importSubmitP2e, "stripos(\$url, 'http')") !== false
    && strpos($importSubmitP2e, 'mini_import_panels($pdo, $usercheck)') !== false
    && strpos($importSubmitP2e, 'panelUserCached(') !== false
    && strpos($importSubmitP2e, 'importSubThresholdCheck(') !== false
    && strpos($importSubmitP2e, 'importSubSubmitPending(') !== false
    && strpos($importSubmitP2e, 'importSubSubmitUrl(') !== false
    && strpos($importSubmitP2e, "'import_pending'") !== false
    && strpos($importSubmitP2e, "'feature_disabled'") !== false
    && strpos($importSubmitP2e, 'rate_limit_check(') !== false
    && strpos($importSubmitP2e, "'import_submit'") !== false
    && strpos($importSubmitP2e, 'id_user = :user') !== false
    && strpos($importSubmitP2e, 'INSERT INTO import_request') === false
    && strpos($importSubmitP2e, 'sendmessage(') === false
);
check(
    'P2b import submit: transport-decodes panel, username and URL before validation',
    $importSubmitP2e !== ''
    && strpos($importSubmitP2e, "mini_transport_str(\$data, 'mode')") !== false
    && strpos($importSubmitP2e, "mini_transport_str(\$data, 'panel_name')") !== false
    && strpos($importSubmitP2e, "mini_transport_str(\$data, 'username')") !== false
    && strpos($importSubmitP2e, "mini_transport_str(\$data, 'sub_url')") !== false
);

// --- P2b Task 6: import card ---
$importCardP2f = src($root . '/app-src/src/screens/import.tsx');
$accountScreenP2f = src($root . '/app-src/src/screens/account.tsx');
$accountActionsP2f = src($root . '/app-src/src/lib/account-actions.ts');
$queriesP2f = src($root . '/app-src/src/lib/queries.ts');
$i18nP2f = src($root . '/app-src/src/lib/i18n.tsx');
check(
    'P2b import screen: mounted at /import, panel select, both modes and submit',
    $importCardP2f !== ''
    && strpos($accountScreenP2f, 'ImportSub') === false
    && strpos($importCardP2f, 'data-testid="import-sub"') !== false
    && strpos($importCardP2f, 'id="import-panel"') !== false
    && strpos($importCardP2f, 'data-testid="import-mode-username"') !== false
    && strpos($importCardP2f, 'data-testid="import-mode-url"') !== false
    && strpos($importCardP2f, 'data-testid="import-submit"') !== false
    && strpos($importCardP2f, 'id="import-username"') !== false
    && strpos($importCardP2f, 'id="import-url"') !== false
    && strpos($importCardP2f, 'const panels = options.data?.panels ?? []') !== false
);
check(
    'P2b import data layer: query literal in queries, mutation literal in account-actions',
    strpos($queriesP2f, "'import_options'") !== false
    && strpos($accountActionsP2f, "'import_submit'") !== false
    && strpos($accountActionsP2f, 'function importSubmit(') !== false
);
$p2bKeys = ['account.importTitle', 'account.importDesc', 'account.importModeUsername', 'account.importModeUrl', 'account.importPanel', 'account.importUsername', 'account.importUrl', 'account.importSubmit', 'account.importSubmitted', 'account.importPending', 'account.importFeatureOff', 'account.importNoPanel', 'account.importPanelInvalid', 'account.importUserNotFound', 'account.importInvalidUsername', 'account.importInvalidUrl', 'account.importThreshold', 'account.importLowTraffic', 'account.importLowDays'];
foreach ($p2bKeys as $p2bKey) {
    check("P2b i18n {$p2bKey} fa+en", substr_count($i18nP2f, "'{$p2bKey}'") === 2);
}

// --- P2c Task 7: receipt media endpoint ---
$mediaP2g = between($miniapp, 'function mini_admin_receipt_media', 'function mini_admin_receipt_confirm');
$summaryP2g = between($miniapp, 'function mini_admin_receipt_summary', 'function mini_admin_balance_log_item');
$downloadP2g = between(src($root . '/lib/receipt_dedupe.php'), 'function receipt_download_photo_bytes', 'function receipt_build_fingerprint');
$dispatchP2g = between($miniapp, 'match ($action) {', 'default =>');
$browserP2g = src($root . '/tests/browser_mode_regression.php');
check(
    'P2c receipt media: dispatched once, admin-only, main-bot rows only',
    substr_count($dispatchP2g, "'admin_receipt_media' =>") === 1
    && substr_count($browserP2g, "'admin_receipt_media'") === 1
    && strpos(between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];'), 'admin_receipt_media') === false
    && $mediaP2g !== ''
    && strpos($mediaP2g, 'mini_admin_context()') !== false
    && strpos($mediaP2g, "'not_admin'") !== false
    && strpos($mediaP2g, 'admin_payment_is_main_bot(') !== false
    && strpos($mediaP2g, 'SELECT id_order, receipt_type, receipt_file_id, bottype') !== false
    && strpos($mediaP2g, 'SELECT *') === false
);
check(
    'P2c receipt media: 404/502 only, bounded download, safe headers',
    $mediaP2g !== ''
    && strpos($mediaP2g, 'receipt_download_photo_bytes(') !== false
    && strpos($mediaP2g, '8 * 1024 * 1024') !== false
    && strpos($mediaP2g, 'http_response_code(404)') !== false
    && strpos($mediaP2g, 'http_response_code(502)') !== false
    && strpos($mediaP2g, "'media_unavailable'") !== false
    && strpos($mediaP2g, "'no_media'") !== false
    && strpos($mediaP2g, 'getimagesizefromstring(') !== false
    && strpos($mediaP2g, "header('Cache-Control: no-store')") !== false
    && strpos($mediaP2g, "header('X-Content-Type-Options: nosniff')") !== false
    && strpos($mediaP2g, 'APIKEY') !== false
    && strpos($mediaP2g, 'error_log(') === false
);
check(
    'P2c media helper: optional max bytes and no file id in logs',
    $downloadP2g !== ''
    && strpos($downloadP2g, 'int $maxBytes = 0') !== false
    && strpos($downloadP2g, '$maxBytes') !== false
    && strpos($downloadP2g, 'file_id=') === false
    && strpos($downloadP2g, 'CURLOPT_TIMEOUT') !== false
    && strpos($downloadP2g, 'finally') !== false
);
check(
    'P2c receipt DTO: has_media boolean only, file id never leaves the query',
    $summaryP2g !== ''
    && strpos($summaryP2g, "'has_media'") !== false
    && strpos($summaryP2g, 'receipt_file_id') === false
    && substr_count($miniapp, 'AS has_media') >= 2
);
$selfP2g = src($root . '/tests/miniapp_regression.php');
check(
    'P2c dispatch parity list contains the media action exactly once',
    preg_match('/^\$t20PhaseP2cAdmin = \[(.*?)\];/m', $selfP2g, $p2cListMatch) === 1
    && substr_count($p2cListMatch[1], "'admin_receipt_media'") === 1
);

// --- P2c Task 8: receipt media viewer ---
$apiTsP2h = src($root . '/app-src/src/lib/api.ts');
$queriesP2h = src($root . '/app-src/src/lib/queries.ts');
$receiptsUiP2h = src($root . '/app-src/src/components/admin/admin-receipts.tsx');
$typesP2h = src($root . '/app-src/src/lib/types.ts');
$i18nP2h = src($root . '/app-src/src/lib/i18n.tsx');
check(
    'P2c api blob helper: raw request reused, bearer header, JSON error parsing',
    strpos($apiTsP2h, 'async function requestRaw(') !== false
    && strpos($apiTsP2h, 'export async function actionBlob(') !== false
    && strpos($apiTsP2h, 'return response.blob()') !== false
    && strpos($apiTsP2h, 'await requestRaw(') !== false
);
check(
    'P2c media query and viewer: lazy fetch, object URL revoked, thumbnail only when has_media',
    strpos($queriesP2h, "'admin_receipt_media'") !== false
    && strpos($queriesP2h, 'useReceiptMedia(') !== false
    && strpos($receiptsUiP2h, 'URL.createObjectURL(') !== false
    && strpos($receiptsUiP2h, 'URL.revokeObjectURL(') !== false
    && strpos($receiptsUiP2h, 'item.has_media') !== false
    && strpos($receiptsUiP2h, 'data-testid={`receipt-media-open-${item.id_order}`}') !== false
    && strpos($receiptsUiP2h, 'data-testid="receipt-media-image"') !== false
    && strpos($typesP2h, 'has_media: boolean') !== false
);
$p2cKeys = ['admin.viewReceipt', 'admin.receiptImageTitle', 'admin.receiptImageUnavailable'];
foreach ($p2cKeys as $p2cKey) {
    check("P2c i18n {$p2cKey} fa+en", substr_count($i18nP2h, "'{$p2cKey}'") === 2);
}

// --- P3a Task 1: representative read model ---
$p3aSummary = extractFunction($miniapp, 'mini_admin_agent_summary');
$p3aDetailDto = extractFunction($miniapp, 'mini_admin_agent_detail_dto');
$p3aList = extractFunction($miniapp, 'mini_admin_agents_list');
$p3aDetail = extractFunction($miniapp, 'mini_admin_agent_detail');
$p3aDispatch = between($miniapp, 'match ($action) {', 'default =>');
check(
    'P3a representative reads: dispatched once and never public',
    substr_count($p3aDispatch, "'admin_agents_list' =>") === 1
    && substr_count($p3aDispatch, "'admin_agent_detail' =>") === 1
    && strpos(between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];'), 'admin_agents_list') === false
);
check(
    'P3a representative summary: explicit allow-list, no token or webhook secret',
    $p3aSummary !== ''
    && strpos($p3aSummary, "'user_id' =>") !== false
    && strpos($p3aSummary, "'role' =>") !== false
    && strpos($p3aSummary, "'credit_cap' =>") !== false
    && strpos($p3aSummary, "'bot' =>") !== false
    && strpos($p3aSummary, "'affiliates' =>") !== false
    && strpos($p3aSummary, 'bot_token') === false
    && strpos($p3aSummary, 'webhook_secret') === false
    && strpos($p3aSummary, "'token'") === false
);
check(
    'P3a representative detail: reuses sale-limit and price helpers, counts codes without hashes',
    $p3aDetailDto !== ''
    && strpos($p3aDetailDto, 'agent_sale_limits_get(') !== false
    && strpos($p3aDetailDto, 'mini_agent_setting_decode(') !== false
    && strpos($p3aDetailDto, 'mini_agent_prices_public(') !== false
    && strpos($p3aDetailDto, 'FROM agent_login_codes') !== false
    && strpos($p3aDetailDto, 'code_hash') === false
    && strpos($p3aDetailDto, 'bot_token') === false
);
check(
    'P3a representative list: explicit columns, prepared paging, no request globals',
    $p3aList !== ''
    && strpos($p3aList, 'SELECT id, username, Balance') !== false
    && strpos($p3aList, 'SELECT *') === false
    && strpos($p3aList, 'LIMIT :limit OFFSET :offset') !== false
    && strpos($p3aList, "bindValue(':limit', \$limit, PDO::PARAM_INT)") !== false
    && strpos($p3aList, "bindValue(':offset', \$offset, PDO::PARAM_INT)") !== false
    && strpos($p3aList, '$_GET') === false
    && strpos($p3aList, "'pending_requests' =>") !== false
);
check(
    'P3a representative detail action: admin gate first and not_agent rejected',
    $p3aDetail !== ''
    && strpos($p3aDetail, "if (\$method !== 'GET')") !== false
    && strpos($p3aDetail, 'mini_admin_context()') !== false
    && strpos($p3aDetail, "'not_admin'") !== false
    && strpos($p3aDetail, "'user blocked'") !== false
    && strpos($p3aDetail, "'not_agent'") !== false
);

// --- P3a Task 2: representative settings + sale limits ---
$p3aUpdate = extractFunction($miniapp, 'mini_admin_agent_update');
$p3aLimits = extractFunction($miniapp, 'mini_admin_agent_sale_limits_set');
$p3aDispatch2 = between($miniapp, 'match ($action) {', 'default =>');
check(
    'P3a representative writes: dispatched once and never public',
    substr_count($p3aDispatch2, "'admin_agent_update' =>") === 1
    && substr_count($p3aDispatch2, "'admin_agent_sale_limits_set' =>") === 1
    && strpos(between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];'), 'admin_agent_update') === false
);
check(
    'P3a representative update: fixed column map, no generic update(), no balance or role',
    $p3aUpdate !== ''
    && strpos($p3aUpdate, 'UPDATE user SET pricediscount = ') !== false
    && strpos($p3aUpdate, 'UPDATE user SET maxbuyagent = ') !== false
    && strpos($p3aUpdate, 'UPDATE user SET expire = ') !== false
    && strpos($p3aUpdate, '$_REQUEST') === false
    && strpos($p3aUpdate, 'update("user"') === false
    && strpos($p3aUpdate, "'Balance'") === false
    && strpos($p3aUpdate, "'agent' =>") === false
);
check(
    'P3a representative update: bot JSON merges through the shared price helpers and validates min',
    $p3aUpdate !== ''
    && strpos($p3aUpdate, 'mini_agent_prices_merge(') !== false
    && strpos($p3aUpdate, 'mini_agent_price_below_min(') !== false
    && strpos($p3aUpdate, "'price_below_min'") !== false
    && strpos($p3aUpdate, "'bot_not_found'") !== false
    && strpos($p3aUpdate, 'UPDATE botsaz SET setting = ') !== false
    && strpos($p3aUpdate, 'UPDATE botsaz SET hide_panel = ') !== false
    && strpos($p3aUpdate, 'bot_token') === false
);
check(
    'P3a sale limits: locked transaction, period enum, cap-vs-current guard',
    $p3aLimits !== ''
    && strpos($p3aLimits, 'FOR UPDATE') !== false
    && strpos($p3aLimits, "['none', 'daily', 'monthly']") !== false
    && strpos($p3aLimits, 'agent_sale_current_total(') !== false
    && strpos($p3aLimits, "'cap_below_current'") !== false
    && strpos($p3aLimits, 'UPDATE user SET minsaleagent = ?, maxsaleagent = ?, saleperiodagent = ?, salecapagent = ?, minperiodagent = ?, minperiodwarn = ?, minperiodcheck = ? WHERE id = ?') !== false
    && strpos($p3aLimits, 'beginTransaction()') !== false
    && strpos($p3aLimits, 'commit()') !== false
);

// --- P3a Task 3: representative role + request queue ---
$p3aRole = extractFunction($miniapp, 'mini_admin_agent_role_set');
$p3aReqList = extractFunction($miniapp, 'mini_admin_agent_requests_list');
$p3aReqDecide = extractFunction($miniapp, 'mini_admin_agent_request_decide');
check(
    'P3a role set: keyed, confirmed removal, full reset, bot untouched',
    $p3aRole !== ''
    && strpos($p3aRole, 'mini_idempotency_key(') !== false
    && strpos($p3aRole, "'confirm_user_id'") !== false
    && strpos($p3aRole, 'FOR UPDATE') !== false
    && strpos($p3aRole, 'logApiRequest(') !== false
    && strpos($p3aRole, "UPDATE user SET agent = 'f'") !== false
    && strpos($p3aRole, 'minsaleagent = 0') !== false
    && strpos($p3aRole, 'saleperiodagent = \'none\'') !== false
    && strpos($p3aRole, 'minperiodagent = 0') !== false
    && strpos($p3aRole, "minperiodwarn = ''") !== false
    && strpos($p3aRole, "minperiodcheck = ''") !== false
    && strpos($p3aRole, 'DELETE FROM Requestagent WHERE id') !== false
    && strpos($p3aRole, 'DELETE FROM botsaz') === false
);
check(
    'P3a request list: explicit columns, status enum, prepared paging',
    $p3aReqList !== ''
    && strpos($p3aReqList, 'SELECT id, username, time, Description, status, type FROM Requestagent') !== false
    && strpos($p3aReqList, "['waiting', 'accept', 'reject', 'all']") !== false
    && strpos($p3aReqList, 'SELECT *') === false
    && strpos($p3aReqList, 'LIMIT :limit OFFSET :offset') !== false
);
check(
    'P3a request decide: keyed, locked, conditional, single refund',
    $p3aReqDecide !== ''
    && strpos($p3aReqDecide, 'FOR UPDATE') !== false
    && strpos($p3aReqDecide, 'mini_idempotency_claim(') !== false
    && strpos($p3aReqDecide, "'already_reviewed'") !== false
    && strpos($p3aReqDecide, "status NOT IN ('reject', 'accept')") !== false
    && strpos($p3aReqDecide, 'addBalance(') !== false
    && substr_count($p3aReqDecide, 'addBalance(') === 1
    && strpos($p3aReqDecide, 'logApiRequest(') !== false
    && strpos($p3aReqDecide, "UPDATE user SET agent = :type, expire = NULL") !== false
    && strpos($p3aReqDecide, 'mini_idempotency_store(') !== false
);

// --- P3a Task 4: representatives tab UI ---
$p3aActions = src($root . '/app-src/src/lib/admin-actions.ts');
$p3aQueries = src($root . '/app-src/src/lib/queries.ts');
$p3aTypes = src($root . '/app-src/src/lib/types.ts');
$p3aRepsUi = src($root . '/app-src/src/components/admin/admin-representatives.tsx');
$p3aRepDetailUi = src($root . '/app-src/src/components/admin/admin-representative-detail.tsx');
$p3aScreen = src($root . '/app-src/src/screens/admin.tsx');
$p3aI18n = src($root . '/app-src/src/lib/i18n.tsx');
check(
    'P3a UI: agents tab renders the representatives console',
    strpos($p3aScreen, '<AdminRepresentatives />') !== false
    && strpos($p3aScreen, '<AdminAgentCredentials />') === false
);
check(
    'P3a UI: list renders stats, filters and masked bot row',
    $p3aRepsUi !== ''
    && strpos($p3aRepsUi, "t('admin.repsStatsPending')") !== false
    && strpos($p3aRepsUi, "t('admin.repsSearch')") !== false
    && strpos($p3aRepsUi, 'bot.username') !== false
    && strpos($p3aRepsUi, "t('admin.repsNoBot')") !== false
    && strpos($p3aRepsUi, 'bot_token') === false
);
check(
    'P3a UI: detail has settings, limits, bot, requests and scoped credentials',
    $p3aRepDetailUi !== ''
    && strpos($p3aRepDetailUi, 'adminAgentUpdate') !== false
    && strpos($p3aRepDetailUi, 'adminAgentSaleLimitsSet') !== false
    && strpos($p3aRepDetailUi, '<AdminAgentCredentials agentId=') !== false
    && strpos($p3aRepDetailUi, 'adminAgentRequestDecide') !== false
    && strpos($p3aRepDetailUi, 'ConfirmSheet') !== false
);
$p3aCredUi = src($root . '/app-src/src/components/admin/admin-agent-credentials.tsx');
check(
    'P3a UI: credential scoping is presentation-only and filters by agent id',
    strpos($p3aCredUi, 'agentId?:') !== false
    && strpos($p3aCredUi, 'item.agent_id === agentId') !== false
    && strpos($p3aCredUi, 'bot_token') === false
);
check(
    'P3a UI: mutations resolve stored keys and return objects',
    substr_count($p3aActions, 'idempotency_key:') === 58
    && substr_count($p3aActions, 'return response.obj') === 103
);
check(
    'P3a UI: hooks and DTOs exist',
    strpos($p3aQueries, 'export function useAdminAgents(') !== false
    && strpos($p3aQueries, 'export function useAdminAgentDetail(') !== false
    && strpos($p3aTypes, 'export interface AdminAgentSummary') !== false
    && strpos($p3aTypes, 'export interface AdminAgentDetail') !== false
);
foreach (['admin.repsTitle', 'admin.repsDesc', 'admin.repsSearch', 'admin.repsStatus', 'admin.repsAll', 'admin.repsEmpty', 'admin.repsStatsTotal', 'admin.repsStatsPending', 'admin.repsStatsBalance', 'admin.repsDiscount', 'admin.repsCreditCap', 'admin.repsExpire', 'admin.repsExpireDays', 'admin.repsSaleLimits', 'admin.repsSaleMin', 'admin.repsSaleMax', 'admin.repsSalePeriod', 'admin.repsSaleCap', 'admin.repsSaleCurrent', 'admin.repsPeriodNone', 'admin.repsPeriodDaily', 'admin.repsPeriodMonthly', 'admin.repsBotSettings', 'admin.repsBotPrices', 'admin.repsHiddenPanels', 'admin.repsRequests', 'admin.repsApprove', 'admin.repsReject', 'admin.repsAddRole', 'admin.repsRemoveRole', 'admin.repsRemoveWarning', 'admin.repsSaved', 'admin.repsRequestReviewed', 'admin.repsActiveLoginCodes', 'admin.repsNoBot', 'admin.repsBotUsername', 'admin.repsWebhookConfigured', 'admin.repsReferrals', 'admin.repsTargetId', 'admin.repsNamecustom'] as $p3aKey) {
    check("P3a i18n {$p3aKey} fa+en", substr_count($p3aI18n, "'{$p3aKey}'") === 2);
}

// --- P3a region sweep: older phase sweeps strip $p3aRegion, so pin it here ---
// The only credential-column touches allowed in P3a are the two non-secret
// shapes the plan itself specifies: a masked webhook-configured boolean and
// the invoice stats join on the bot token. Remove those exact shapes, then
// nothing else may name a credential column.
$p3aSweep = str_replace(["(webhook_secret <> '')", 'i.bottype = b.bot_token'], '', $p3aRegion);
check('P3a sweep: no legacy update() writer', $p3aRegion !== '' && preg_match('/(?<![\w$>])update\(/', $p3aRegion) === 0);
check('P3a sweep: no SELECT * or column discovery', $p3aRegion !== '' && stripos($p3aRegion, 'select *') === false && strpos($p3aRegion, 'information_schema') === false && strpos($p3aRegion, "\$data['table']") === false && strpos($p3aRegion, "\$data['column']") === false);
check('P3a sweep: no raw bot token or webhook secret select', $p3aSweep !== '' && strpos($p3aSweep, 'bot_token') === false && strpos($p3aSweep, 'webhook_secret') === false);
check('P3a sweep: no credential columns or literals', $p3aRegion !== '' && strpos($p3aRegion, 'password_panel') === false && strpos($p3aRegion, 'url_panel') === false && strpos($p3aRegion, 'secret_code') === false && strpos($p3aRegion, 'oidc_client_secret') === false && strpos($p3aRegion, 'walletaddress') === false);
check('P3a sweep: no raw superglobals or panel driver side channel', $p3aRegion !== '' && strpos($p3aRegion, '$_GET') === false && strpos($p3aRegion, '$_REQUEST') === false && strpos($p3aRegion, 'DataUser(') === false && strpos($p3aRegion, 'createUser(') === false && strpos($p3aRegion, 'RemoveUser(') === false);

// --- P3b Task 5: panel create + non-secret edit ---
$p3bCreate = extractFunction($miniapp, 'mini_admin_panel_create');
$p3bUpdate = extractFunction($miniapp, 'mini_admin_panel_update');
$p3bTypeCreds = extractFunction($miniapp, 'mini_admin_panel_type_credentials');
$p3bDetailDto = extractFunction($miniapp, 'mini_admin_panel_detail_dto');
$p3bPanelDto = extractFunction($miniapp, 'mini_admin_panel_dto');
$p3bPanelsList = extractFunction($miniapp, 'mini_admin_panels_list');
check(
    'P3b panel create: type-driven credential shape and fixed insert',
    $p3bCreate !== ''
    && strpos($p3bCreate, 'PanelRegistry::types()') !== false
    && strpos($p3bCreate, 'mini_admin_panel_type_credentials(') !== false
    && strpos($p3bCreate, "'name_taken'") !== false
    && strpos($p3bCreate, 'INSERT INTO marzban_panel (') !== false
    && strpos($p3bCreate, 'display_order = id') !== false
    && strpos($p3bCreate, '$_REQUEST') === false
    && strpos($p3bCreate, 'password_panel') !== false
);
check(
    'P3b panel create: credential matrix matches the bot wizard',
    $p3bTypeCreds !== ''
    && strpos($p3bTypeCreds, "'Manualsale'") !== false
    && strpos($p3bTypeCreds, "'hiddify'") !== false
    && strpos($p3bTypeCreds, "'mirza_agent'") !== false
    && strpos($p3bTypeCreds, "'marzban'") !== false
    && strpos($p3bTypeCreds, "'user_pass'") !== false
    && strpos($p3bTypeCreds, "'token'") !== false
);
check(
    'P3b panel update: explicit column map, rename moves invoices and products, no secret columns',
    $p3bUpdate !== ''
    && strpos($p3bUpdate, 'UPDATE invoice SET Service_location = :new WHERE Service_location = :old') !== false
    && strpos($p3bUpdate, 'UPDATE product SET Location = :new WHERE Location = :old') !== false
    && strpos($p3bUpdate, 'UPDATE marzban_panel SET name_panel = :new WHERE id = :id') !== false
    && strpos($p3bUpdate, "in_array(\$column, \$writableColumns, true)") !== false
    && strpos($p3bUpdate, "'password_panel'") === false
    && strpos($p3bUpdate, "'url_panel'") === false
    && strpos($p3bUpdate, 'update("marzban_panel"') === false
);
check(
    'P3b panel detail DTO: operational fields only, credentials masked, prices read-only',
    $p3bDetailDto !== ''
    && strpos($p3bDetailDto, "'credentials' =>") !== false
    && strpos($p3bDetailDto, 'mini_admin_panel_credentials_dto(') !== false
    && strpos($p3bDetailDto, "'prices' =>") !== false
    && strpos($p3bDetailDto, "'proxies_configured' =>") !== false
    && strpos($p3bDetailDto, "\$row['password_panel']") === false
    && strpos($p3bDetailDto, "\$row['secret_code']") === false
    && strpos($p3bDetailDto, 'bot_token') === false
);
$p3bPricesList = '';
if (preg_match('/foreach \(\[([^\]]+)\] as \$priceColumn\)/', $p3bDetailDto, $p3bPricesMatch)) {
    $p3bPricesList = $p3bPricesMatch[1];
}
$p3bPricesKeys = [];
if (preg_match_all("/'([A-Za-z_]+)'/", $p3bPricesList, $p3bPricesNames)) {
    $p3bPricesKeys = $p3bPricesNames[1];
}
check(
    'P3b panel detail DTO: exact nine read-only price keys',
    $p3bPricesKeys === ['priceextravolume', 'pricecustomvolume', 'pricecustomtime', 'priceextratime', 'mainvolume', 'maxvolume', 'maintime', 'maxtime', 'customvolume']
);
check('P3b panel summary DTO carries the row id', $p3bPanelDto !== '' && strpos($p3bPanelDto, "'id' => (int)") !== false);
check(
    'P3b panels list exposes the driver type catalogue and keeps row ids',
    $p3bPanelsList !== ''
    && strpos($p3bPanelsList, 'SELECT id, name_panel, code_panel') !== false
    && strpos($p3bPanelsList, "'panel_types' => PanelRegistry::types()") !== false
);

// --- P3b Task 6: guarded panel delete + inbounds ---
$p3bDelete = extractFunction($miniapp, 'mini_admin_panel_delete');
$p3bInboundsGet = extractFunction($miniapp, 'mini_admin_panel_inbounds_get');
$p3bInboundsClear = extractFunction($miniapp, 'mini_admin_panel_inbounds_clear');
check(
    'P3b panel delete: keyed, confirmed by name, invoice-ref 409, product disable, last-panel guard',
    $p3bDelete !== ''
    && strpos($p3bDelete, 'mini_idempotency_key(') !== false
    && strpos($p3bDelete, "'confirm_name'") !== false
    && strpos($p3bDelete, 'mini_idempotency_claim(') !== false
    && strpos($p3bDelete, 'SELECT COUNT(*) FROM invoice WHERE Service_location') !== false
    && strpos($p3bDelete, "'panel_in_use'") !== false
    && strpos($p3bDelete, "'last_active_panel'") !== false
    && strpos($p3bDelete, "UPDATE product SET status_product = 'disable' WHERE Location") !== false
    && strpos($p3bDelete, 'DELETE FROM marzban_panel WHERE id') !== false
    && strpos($p3bDelete, 'logApiRequest(') !== false
    && strpos($p3bDelete, 'DELETE FROM invoice') === false
    && strpos($p3bDelete, 'DELETE FROM product') === false
);
check(
    'P3b inbounds get: stored list only, live marzban catalogue, no proxies contents',
    $p3bInboundsGet !== ''
    && strpos($p3bInboundsGet, 'SELECT name_panel, type, inbounds FROM marzban_panel') !== false
    && strpos($p3bInboundsGet, 'getinbounds(') !== false
    && strpos($p3bInboundsGet, "'live_supported' =>") !== false
    && strpos($p3bInboundsGet, "'proxies' =>") === false
    && strpos($p3bInboundsGet, 'json_decode($row[\'proxies\']') === false
);
check(
    'P3b inbounds clear: keyed prepared null write',
    $p3bInboundsClear !== ''
    && strpos($p3bInboundsClear, 'mini_idempotency_key(') !== false
    && strpos($p3bInboundsClear, 'SELECT name_panel FROM marzban_panel WHERE name_panel = :panel_name') !== false
    && strpos($p3bInboundsClear, 'UPDATE marzban_panel SET inbounds = NULL WHERE name_panel = :panel_name') !== false
    && strpos($p3bInboundsClear, 'logApiRequest(') !== false
    && strpos($p3bInboundsClear, '$_GET') === false
);

// --- P3b Task 7: panels tab CRUD UI ---
$p3bActions = src($root . '/app-src/src/lib/admin-actions.ts');
$p3bPanelsUi = src($root . '/app-src/src/components/admin/admin-panels.tsx');
$p3bTypes = src($root . '/app-src/src/lib/types.ts');
$p3bQueries = src($root . '/app-src/src/lib/queries.ts');
$p3bI18n = src($root . '/app-src/src/lib/i18n.tsx');
check(
    'P3b UI: panel create, edit, delete and inbounds controls exist',
    $p3bPanelsUi !== ''
    && strpos($p3bPanelsUi, "t('admin.panelCreate')") !== false
    && strpos($p3bPanelsUi, "t('admin.panelEdit')") !== false
    && strpos($p3bPanelsUi, "t('admin.panelDelete')") !== false
    && strpos($p3bPanelsUi, "t('admin.panelInbounds')") !== false
    && strpos($p3bPanelsUi, 'ConfirmSheet') !== false
);
check(
    'P3b UI: mutations and hooks are wired with stored keys',
    substr_count($p3bActions, 'idempotency_key:') === 58
    && substr_count($p3bActions, 'return response.obj') === 103
    && strpos($p3bActions, 'confirm_name') !== false
    && strpos($p3bQueries, 'export function useAdminPanelDetail(') !== false
    && strpos($p3bQueries, 'export function useAdminPanelInbounds(') !== false
    && strpos($p3bTypes, 'export interface AdminPanelDetail') !== false
);
foreach ([
    'admin.panelCreate', 'admin.panelEdit', 'admin.panelDelete', 'admin.panelDeleteWarning',
    'admin.panelDeleteConfirm', 'admin.panelInUse', 'admin.panelLastActive', 'admin.panelUrl',
    'admin.panelUsername', 'admin.panelPassword', 'admin.panelAgentVisibility', 'admin.panelDisplayOrder',
    'admin.panelEnabled', 'admin.panelInbounds', 'admin.panelInboundsStored', 'admin.panelInboundsLive',
    'admin.panelInboundsUnsupported', 'admin.panelInboundsClear', 'admin.panelInboundsCleared',
    'admin.panelCreated', 'admin.panelUpdated', 'admin.panelDeleted', 'admin.panelNameTaken',
    'admin.panelCredentialsHint', 'admin.panelManualsaleNoCredentials', 'admin.panelTokenHint',
    'admin.panelFilterAgent', 'admin.panelAgentAll',
    'admin.panelSublink', 'admin.panelConfig', 'admin.panelConecton', 'admin.panelTestAccount',
    'admin.panelLimit', 'admin.panelExtendMethod', 'admin.panelStatusExtend', 'admin.panelSubvip',
    'admin.panelChangeloc', 'admin.panelVersion', 'admin.panelOnHoldTest', 'admin.panelExtraVolume',
    'admin.panelExtraTime', 'admin.panelImportSub', 'admin.panelInboundStatus', 'admin.panelLinksubx',
    'admin.panelTestTime', 'admin.panelTestVolume', 'admin.panelNamecustom',
] as $p3bKey) {
    check("P3b i18n {$p3bKey} fa+en", substr_count($p3bI18n, "'{$p3bKey}'") === 2);
}

// --- P3b Task 7 fix round 1: read-only panel detail action ---
$p3bDetailRead = extractFunction($miniapp, 'mini_admin_panel_detail');
$p3bDetailQueries = src($root . '/app-src/src/lib/queries.ts');
$p3bDetailBrowser = src($root . '/tests/browser_mode_regression.php');
$p3bDetailDispatch = between($miniapp, 'match ($action) {', '};');
check(
    'P3b panel detail: GET-only admin read, explicit masked DTO, no writes or audit',
    $p3bDetailRead !== ''
    && strpos($p3bDetailRead, "if (\$method !== 'GET')") !== false
    && strpos($p3bDetailRead, "if (\$method !== 'GET')") < strpos($p3bDetailRead, 'mini_admin_context()')
    && strpos($p3bDetailRead, 'mini_admin_context()') !== false
    && strpos($p3bDetailRead, 'http_response_code(403)') !== false
    && strpos($p3bDetailRead, 'http_response_code(402)') !== false
    && strpos($p3bDetailRead, 'http_response_code(403)') < strpos($p3bDetailRead, 'http_response_code(402)')
    && strpos($p3bDetailRead, 'mini_admin_int_field($data, \'panel_id\'') !== false
    && strpos($p3bDetailRead, 'url_panel, username_panel, password_panel, secret_code') !== false
    && strpos($p3bDetailRead, 'priceextravolume, pricecustomvolume') !== false
    && strpos($p3bDetailRead, 'mini_admin_panel_detail_dto($row)') !== false
    && strpos($p3bDetailRead, 'UPDATE ') === false
    && strpos($p3bDetailRead, 'INSERT ') === false
    && strpos($p3bDetailRead, 'DELETE ') === false
    && strpos($p3bDetailRead, 'SELECT *') === false
    && strpos($p3bDetailRead, '$_GET') === false
    && strpos($p3bDetailRead, 'logApiRequest(') === false
);
check(
    'P3b panel detail: panel_id parser key, single dispatch, frontend hook and browser matrix',
    strpos($miniapp, "'panel_id' => isset(\$_GET['panel_id']) && is_numeric(\$_GET['panel_id']) ? (int) \$_GET['panel_id'] : 0,") !== false
    && substr_count($p3bDetailDispatch, "'admin_panel_detail' =>") === 1
    && strpos($p3bDetailQueries, 'export function useAdminPanelDetail(') !== false
    && strpos($p3bDetailQueries, "'admin_panel_detail'") !== false
    && strpos($p3bDetailBrowser, "'admin_panel_detail'") !== false
);

// --- P3b region sweep: same compensating guard as P3a ---
// Credential column names are legitimate here (create writes them once in the
// fixed INSERT, detail selects them only to mask), so this sweep pins the
// generic-writer/discovery/superglobal bans instead.
$p3bRegion = between($miniapp, 'function mini_admin_panel_type_credentials', 'function mini_admin_panel_delete_options');
check('P3b sweep: no legacy update() writer', $p3bRegion !== '' && preg_match('/(?<![\w$>])update\(/', $p3bRegion) === 0);
check('P3b sweep: no SELECT * or column discovery', $p3bRegion !== '' && stripos($p3bRegion, 'select *') === false && strpos($p3bRegion, 'information_schema') === false && strpos($p3bRegion, "\$data['table']") === false && strpos($p3bRegion, "\$data['column']") === false);
check('P3b sweep: no raw superglobals or panel driver side channel', $p3bRegion !== '' && strpos($p3bRegion, '$_GET') === false && strpos($p3bRegion, '$_REQUEST') === false && strpos($p3bRegion, 'DataUser(') === false && strpos($p3bRegion, 'createUser(') === false && strpos($p3bRegion, 'RemoveUser(') === false && strpos($p3bRegion, 'sendmessage(') === false && strpos($p3bRegion, 'telegram(') === false);

// --- P3 final fix wave: blank agent, labels, error mapping, help copy ---
$p3FinalActions = src($root . '/app-src/src/lib/admin-actions.ts');
$p3FinalPanelsUi = src($root . '/app-src/src/components/admin/admin-panels.tsx');
$p3FinalRepUi = src($root . '/app-src/src/components/admin/admin-representative-detail.tsx');
$p3FinalI18n = src($root . '/app-src/src/lib/i18n.tsx');
check(
    'P3 fix: an explicit blank agent id never degrades to all',
    $p3bCreate !== ''
    && strpos($p3bCreate, "array_key_exists('agent', \$data)") !== false
    && strpos($p3FinalActions, "input.agent !== undefined") !== false
    && strpos($p3FinalActions, "if (!agent) fail(") !== false
    && strpos($p3FinalPanelsUi, "agentMode === 'custom' && agentId.trim() === ''") !== false
);
foreach (['admin.panelAgentId', 'admin.panelAgentIdRequired', 'admin.actionInvalid', 'admin.repErrorNotFound', 'admin.repErrorNotAgent', 'admin.repErrorBotNotFound', 'admin.repErrorPriceBelowMin', 'admin.repErrorMaxBelowMin', 'admin.repErrorCapBelowCurrent', 'admin.repErrorAlreadyReviewed'] as $p3FinalKey) {
    check("P3 fix i18n {$p3FinalKey} fa+en", substr_count($p3FinalI18n, "'{$p3FinalKey}'") === 2);
}
check(
    'P3 fix: bot price inputs carry visible volume/time labels',
    strpos($p3FinalRepUi, "'agent.volume'") !== false
    && strpos($p3FinalRepUi, "'agent.time'") !== false
    && strpos($p3FinalRepUi, "'agent.priceVolume'") !== false
    && strpos($p3FinalRepUi, "'agent.minPriceVolume'") !== false
    && strpos($p3FinalRepUi, "'agent.priceTime'") !== false
    && strpos($p3FinalRepUi, "'agent.minPriceTime'") !== false
    && strpos($p3FinalRepUi, '<Label htmlFor={testId}>{t(labelKey)}</Label>') !== false
);
check(
    'P3 fix: representative guards map to dictionary copy including the current turnover',
    strpos($p3FinalRepUi, 'representativeErrorMessage(error, t)') !== false
    && strpos($p3FinalRepUi, "case 'cap_below_current'") !== false
    && strpos($p3FinalRepUi, "t('admin.repErrorCapBelowCurrent', {") !== false
    && strpos($p3FinalRepUi, "case 'already_reviewed'") !== false
);
check(
    'P3 fix: panel create/detail/credentials map name_taken and generic invalid',
    strpos($p3FinalPanelsUi, "error.message === 'name_taken'") !== false
    && strpos($p3FinalPanelsUi, "t('admin.panelNameTaken')") !== false
    && strpos($p3FinalPanelsUi, "error.message === 'invalid'") !== false
    && substr_count($p3FinalPanelsUi, 'panelMutationMessage(err, t)') === 3
);
check(
    'P3 fix: help copy matches the rendered cards',
    strpos($p3FinalI18n, 'cleanup removes a service only after the configured days of inactivity') !== false
    && strpos($p3FinalI18n, 'older than the configured number of days') === false
    && strpos($p3FinalI18n, 'top-up bonus') === false
    && strpos($p3FinalI18n, 'payment method; only receipts') === false
    && strpos($p3FinalI18n, 'volume-reset strategy') !== false
);

// --- P3c Task 8: help marks on settings cards + filters ---
$helpI18n = src($root . '/app-src/src/lib/i18n.tsx');
$helpKeys8 = [
    'help.settings.features', 'help.settings.switches', 'help.settings.browserLogin', 'help.settings.runtime',
    'help.settings.security', 'help.settings.gateways', 'help.settings.shop', 'help.settings.deposit',
    'help.settings.card', 'help.settings.limits', 'help.settings.rewards', 'help.filters.users',
    'help.filters.receipts',
];
foreach ($helpKeys8 as $helpKey) {
    check(
        "P3c help {$helpKey}: title+body in fa and en",
        substr_count($helpI18n, "'{$helpKey}.title'") === 2
        && substr_count($helpI18n, "'{$helpKey}.body'") === 2
    );
}
$helpSettingsUi = src($root . '/app-src/src/components/admin/admin-settings.tsx');
$helpUsersUi = src($root . '/app-src/src/components/admin/admin-users.tsx');
$helpReceiptsUi = src($root . '/app-src/src/components/admin/admin-receipts.tsx');
check('P3c help: settings card mounts its mark', strpos($helpSettingsUi, "t('help.settings.features.title')") !== false && strpos($helpSettingsUi, '<HelpMark') !== false);
check('P3c help: user filter bar mounts its mark', strpos($helpUsersUi, "t('help.filters.users.title')") !== false);
check('P3c help: receipt filter bar mounts its mark', strpos($helpReceiptsUi, "t('help.filters.receipts.title')") !== false);

// --- P3c Task 9: forms + destructive help and the global ledger guard ---
$helpKeys9 = [
    'help.product.pricing', 'help.product.limits', 'help.panel.identity', 'help.rep.role',
    'help.rep.saleLimits', 'help.destructive.panelDelete', 'help.destructive.roleRemove',
    'help.destructive.serviceHardDelete', 'help.destructive.receiptOverride',
];
foreach ($helpKeys9 as $helpKey) {
    check(
        "P3c help {$helpKey}: title+body in fa and en",
        substr_count($helpI18n, "'{$helpKey}.title'") === 2
        && substr_count($helpI18n, "'{$helpKey}.body'") === 2
    );
}
$allHelpKeys = array_merge($helpKeys8, $helpKeys9);
$adminHelpLiterals = [];
foreach (glob($root . '/app-src/src/components/admin/*.tsx') as $adminUiFile) {
    preg_match_all("/'help\\.([a-zA-Z0-9.]+)\\.(title|body)'/", src($adminUiFile), $helpMatches);
    foreach (array_unique($helpMatches[1]) as $helpMatch) {
        $adminHelpLiterals[] = 'help.' . $helpMatch;
    }
}
$adminHelpLiterals = array_values(array_unique($adminHelpLiterals));
sort($adminHelpLiterals);
sort($allHelpKeys);
check('P3c help: every admin help literal is in the ledger', $adminHelpLiterals === $allHelpKeys);
check('P3c help: ledger has 22 marks, not one per field', count($allHelpKeys) === 22);
$adminHelpFileList = glob($root . '/app-src/src/components/admin/*.tsx');
$adminHelpSourceAll = '';
foreach ($adminHelpFileList as $adminHelpFile) {
    $adminHelpSourceAll .= src($adminHelpFile);
}
check('P3c help: exactly 22 marks are mounted', preg_match_all("/<HelpMark\\s+label=\\{t\\('help\\./", $adminHelpSourceAll) === 22);
check('P3c help: no admin component overloads one surface', max(array_map(static function ($file) {
    return substr_count(src($file), '<HelpMark');
}, $adminHelpFileList)) <= 3);

// --- P4 Task 1: privilege-change serialization + token revocation ---
$p4Tokens = src($root . '/lib/auth_tokens.php');
$p4Update = extractFunction($miniapp, 'mini_admin_account_update');
$p4Create = extractFunction($miniapp, 'mini_admin_account_create');
$p4Delete = extractFunction($miniapp, 'mini_admin_account_delete');
$p4Logout = extractFunction($miniapp, 'mini_logout');
$p4I18n = src($root . '/app-src/src/lib/i18n.tsx');
$p4LockPos = strpos($p4Update, 'miniapp_user_lock($pdo, $idAdmin, 5)');
$p4BeginPos = strpos($p4Update, 'beginTransaction()');
$p4RulePos = strpos($p4Update, 'UPDATE admin SET rule');
$p4RevokePos = strpos($p4Update, 'revoke_miniapp_token(');
$p4CommitPos = strpos($p4Update, '$pdo->commit()');
check(
    'P4 token helpers: lock on the existing name, unlock never throws, revocation clears both columns',
    $p4Tokens !== ''
    && strpos($p4Tokens, 'function miniapp_user_lock(') !== false
    && strpos($p4Tokens, 'function miniapp_user_unlock(') !== false
    && strpos($p4Tokens, 'function revoke_miniapp_token(') !== false
    && strpos($p4Tokens, "'mirza_user_' . \$userId") !== false
    && strpos($p4Tokens, 'GET_LOCK') !== false
    && strpos($p4Tokens, 'RELEASE_LOCK') !== false
    && strpos($p4Tokens, 'UPDATE user SET token = NULL, token_expires_at = NULL WHERE id = ?') !== false
    && strpos($p4Tokens, 'catch (Throwable') !== false
);
check(
    'P4 token helpers are loaded everywhere and own the miniapp pipeline lock',
    strpos($functions, 'lib/auth_tokens.php') !== false
    && strpos($miniapp, 'if (!miniapp_user_lock($pdo, (string) $usercheck[\'id\']))') !== false
    && strpos($miniapp, 'SELECT GET_LOCK') === false
    && $p4Logout !== ''
    && strpos($p4Logout, 'revoke_miniapp_token(') !== false
);
check(
    'P4 privilege writers: target lock outside the transaction, revoke inside it, unlock in finally',
    $p4Update !== ''
    && $p4LockPos !== false && $p4BeginPos !== false && $p4RulePos !== false && $p4RevokePos !== false && $p4CommitPos !== false
    && $p4LockPos < $p4BeginPos
    && $p4RulePos < $p4RevokePos && $p4RevokePos < $p4CommitPos
    && strpos($p4Update, 'miniapp_user_unlock($pdo, $idAdmin)') !== false
    && strpos($p4Update, 'finally') !== false
    && strpos($p4Update, "'busy'") !== false
    && strpos($p4Update, 'if ($idAdmin !== $actorTrim)') !== false
    && $p4Create !== '' && strpos($p4Create, 'revoke_miniapp_token($pdo, $idAdmin)') !== false
    && $p4Delete !== '' && strpos($p4Delete, 'revoke_miniapp_token($pdo, $idAdmin)') !== false
);
check(
    'P4 busy message is translated in both dictionaries',
    substr_count($p4I18n, "'admin.accountBusy'") === 2
    && strpos(src($root . '/app-src/src/components/admin/admin-accounts.tsx'), "error.message === 'busy'") !== false
);

// --- P4 Task 2: password change revokes the bearer ---
$p4PwRegion = between($advSetP2b, "if (\$group === 'security_password')", "if (\$group === 'gateway')");
$p4PwUpdate = strpos($p4PwRegion, 'UPDATE admin SET password = :hash WHERE id_admin = :id');
$p4PwBegin = strpos($p4PwRegion, 'beginTransaction()');
$p4PwRevoke = strpos($p4PwRegion, 'revoke_miniapp_token($pdo, $actorId)');
$p4PwCommit = strpos($p4PwRegion, '$pdo->commit()');
check(
    'P4 password change: revoke committed with the password write, never echoed',
    $p4PwUpdate !== false && $p4PwBegin !== false && $p4PwRevoke !== false && $p4PwCommit !== false
    && $p4PwBegin < $p4PwUpdate && $p4PwUpdate < $p4PwRevoke && $p4PwRevoke < $p4PwCommit
    && strpos($p4PwRegion, "'token' =>") === false
    && strpos($p4PwRegion, "'new_password' =>") === false
);
$p4PanelSettings = src($root . '/panel/settings.php');
$p4PanelRevoke = strpos($p4PanelSettings, 'revoke_miniapp_token($pdo, (string) $admin[\'id_admin\'])');
$p4PanelUpdate = strpos($p4PanelSettings, 'UPDATE admin SET password');
check(
    'P4 panel password change: miniapp bearer revoked after the password write',
    $p4PanelRevoke !== false && $p4PanelUpdate !== false && $p4PanelUpdate < $p4PanelRevoke
);

// --- P4 Task 3: authenticated rate limits ---
$p4AuthLimitPos = strpos($miniapp, "'miniapp_auth', 'user:' . \$usercheck['id'], 300, 60");
$p4AdminLimitPos = strpos($miniapp, "'miniapp_admin', 'user:' . \$usercheck['id'], 120, 60, true");
$p4ExpiryPos = strpos($miniapp, '"Token expired"');
$p4PipelineLockPos = strpos($miniapp, 'miniapp_user_lock(');
check(
    'P4 rate limits: per-token buckets, admin fail-closed, after expiry and before the lock',
    $p4AuthLimitPos !== false
    && $p4AdminLimitPos !== false
    && $p4ExpiryPos !== false
    && $p4PipelineLockPos !== false
    && $p4AuthLimitPos > $p4ExpiryPos
    && $p4AuthLimitPos < $p4PipelineLockPos
    && strpos($miniapp, "str_starts_with(\$preAction, 'admin_')") !== false
    && substr_count($miniapp, "header('Retry-After: '") >= 3
    && strpos($miniapp, "'retry_after' => \$authLimit['retry_after']") !== false
);

// --- P4 Task 4: role snapshot + outcome in the admin audit row ---
$p4Pipeline = between($miniapp, '$isPublicRequest =', 'function mini_panel_visible');
$p4AuditBlock = between($p4Pipeline, 'if (str_starts_with($auditAction', '} else {');
check(
    'P4 audit: admin rows are written at shutdown with role, status and outcome only',
    $p4AuditBlock !== ''
    && strpos($p4AuditBlock, 'register_shutdown_function') !== false
    && strpos($p4AuditBlock, "'admin_rule' =>") !== false
    && strpos($p4AuditBlock, "'status' =>") !== false
    && strpos($p4AuditBlock, "'outcome' =>") !== false
    && strpos($p4AuditBlock, 'http_response_code()') !== false
    && strpos($p4AuditBlock, "select('admin', 'rule', 'id_admin'") !== false
    && strpos($p4AuditBlock, 'mini_admin_context()') === false
    && strpos($p4AuditBlock, "'token' =>") === false
    && strpos($p4AuditBlock, "'password' =>") === false
    && strpos($p4AuditBlock, 'file_get_contents(') === false
    && strpos($p4Pipeline, "logApiRequest(\$headers, ['method' => \$method, 'user_id' => \$auditUserId], \$auditAction);") !== false
);

// --- P4 Task 5: runtime negative-auth suite ---
$p4Runtime = src($root . '/tests/admin_auth_runtime.php');
check(
    'P4 runtime suite: DB-gated, every negative identity, rate limit and audit asserted',
    $p4Runtime !== ''
    && strpos($p4Runtime, 'MIRZA_TEST_PDO_DSN') !== false
    && strpos($p4Runtime, '[SKIP]') !== false
    && strpos($p4Runtime, '990000101') !== false
    && strpos($p4Runtime, '990000110') !== false
    && substr_count($p4Runtime, "'not_admin'") >= 3
    && strpos($p4Runtime, "'user blocked'") !== false
    && strpos($p4Runtime, "'Token expired'") !== false
    && strpos($p4Runtime, "'Token invalid'") !== false
    && strpos($p4Runtime, "'miniapp_admin'") !== false
    && strpos($p4Runtime, "'busy'") !== false
    && strpos($p4Runtime, "'admin_rule'") !== false
    && strpos($p4Runtime, "'outcome'") !== false
);

// --- P4 Task 6: admin authorization sweep ---
$p4DispatchBlock = between($miniapp, 'match ($action) {', 'default =>');
preg_match_all("/'(admin_[a-z_0-9]+)' => ([a-zA-Z_0-9]+)\(/", $p4DispatchBlock, $p4DispatchMatches, PREG_SET_ORDER);
$p4AdminActions = [];
foreach ($p4DispatchMatches as $p4Match) {
    $p4AdminActions[$p4Match[1]] = $p4Match[2];
}
$p4Post = 0;
$p4Get = 0;
$p4GateViolations = [];
$p4GetWrites = [];
foreach ($p4AdminActions as $p4Action => $p4Fn) {
    $p4Body = extractFunction($miniapp, $p4Fn);
    $p4IsPost = preg_match('/\$method\s*!==?\s*[\'"]POST[\'"]/', $p4Body, $p4MethodMatch, PREG_OFFSET_CAPTURE) === 1;
    $p4IsGet = !$p4IsPost && preg_match('/\$method\s*!==?\s*[\'"]GET[\'"]/', $p4Body, $p4MethodMatch, PREG_OFFSET_CAPTURE) === 1;
    if ($p4IsPost) { $p4Post++; } elseif ($p4IsGet) { $p4Get++; }
    $p4CtxPos = strpos($p4Body, 'mini_admin_context()');
    $p4GuardPos = strpos($p4Body, 'if (!$ctx)');
    $p4BlockedPos = strpos($p4Body, "User_Status'] ?? '') == 'block'");
    if (
        (!$p4IsPost && !$p4IsGet)
        || $p4CtxPos === false || $p4GuardPos === false || $p4BlockedPos === false
        || substr_count($p4Body, 'mini_admin_context()') !== 1
        || !($p4MethodMatch[0][1] < $p4CtxPos && $p4CtxPos < $p4GuardPos && $p4GuardPos < $p4BlockedPos)
    ) {
        $p4GateViolations[] = $p4Action;
    }
    $p4Stripped = preg_replace('#/\*.*?\*/#s', '', $p4Body);
    $p4Stripped = preg_replace('#^\s*//.*$#m', '', $p4Stripped);
    if ($p4IsGet && preg_match('/\b(UPDATE|INSERT INTO|DELETE FROM)\b|->exec\(/', $p4Stripped)) {
        $p4GetWrites[] = $p4Action;
    }
}
check(
    'P4 sweep: 164 admin actions, 106 POST / 58 GET, no duplicate dispatch key',
    count($p4AdminActions) === 164
    && $p4Post === 106
    && $p4Get === 58
    && count($p4DispatchMatches) === 164
    && count(array_unique($p4AdminActions)) === 164
);
check('P4 sweep: every admin handler is method -> context -> guard -> blocked', $p4GateViolations === []);
check('P4 sweep: no GET admin handler writes', $p4GetWrites === []);
$p4PublicBlock = between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];');
preg_match_all("/'([a-z_0-9]+)'/", $p4PublicBlock, $p4PublicMatches);
sort($p4PublicMatches[1]);
check(
    'P4 sweep: public allow-list is exactly the 7 catalog actions and never admin',
    $p4PublicMatches[1] === ['categories', 'countries', 'custom_price', 'feature_status', 'services', 'terms', 'time_ranges']
);

// --- P4 fix: boolean request flags must use the filter id, not flags-as-id ---
check(
    'P4 fix: no combined flags used as the filter id',
    strpos($miniapp, 'FILTER_VALIDATE_BOOLEAN |') === false
);
check(
    'P4 fix: admin_user_block parses its block flag with FILTER_NULL_ON_FAILURE',
    strpos($miniapp, "\$block = filter_var(mini_scalar_str(\$data, 'block'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);") !== false
);

// --- P5: receipt OCR + text image in the miniapp ---
$p5Summary = between($miniapp, 'function mini_admin_receipt_summary', 'function mini_admin_balance_log_item');
foreach (['receipt_type', 'duplicate_of', 'match_type', 'ocr_status', 'ocr_preview'] as $p5DtoKey) {
    check("P5 receipt DTO field {$p5DtoKey}", strpos($p5Summary, "'{$p5DtoKey}' =>") !== false);
}
check('P5 receipt DTO still hides the file id, full OCR text and bottype', strpos($p5Summary, 'receipt_file_id') === false && strpos($p5Summary, 'receipt_ocr_text') === false && strpos($p5Summary, 'bottype') === false);
$p5Media = between($miniapp, 'function mini_admin_receipt_media', 'function mini_admin_receipt_confirm');
check('P5 media renders text receipts as PNG', strpos($p5Media, 'receipt_render_text_image(') !== false && strpos($p5Media, "header('Content-Type: image/png')") !== false);
check('P5 media keeps the photo path and headers', strpos($p5Media, 'receipt_download_photo_bytes(') !== false && strpos($p5Media, "header('Cache-Control: no-store')") !== false && strpos($p5Media, "header('X-Content-Type-Options: nosniff')") !== false);
check('P5 media never logs', strpos($p5Media, 'error_log(') === false);
$p5DecPos = strpos($p5Media, 'dec_not_confirmed');
$p5PreviewPos = strpos($p5Media, 'receipt_text_preview');
check('P5 media prefers the raw receipt text over the preview', $p5DecPos !== false && $p5PreviewPos !== false && $p5DecPos < $p5PreviewPos);
$p5Types = src($root . '/app-src/src/lib/types.ts');
$p5ReceiptTypes = between($p5Types, 'interface AdminReceiptSummary', 'interface AdminBalanceLogItem');
check('P5 types carry the new DTO fields', strpos($p5ReceiptTypes, 'receipt_type: string | null') !== false && strpos($p5ReceiptTypes, 'duplicate_of: string | null') !== false && strpos($p5ReceiptTypes, 'match_type: string | null') !== false && strpos($p5ReceiptTypes, 'ocr_status: string | null') !== false && strpos($p5ReceiptTypes, 'ocr_preview: string | null') !== false);
$p5ReceiptsUi = src($root . '/app-src/src/components/admin/admin-receipts.tsx');
check('P5 UI opens media for text receipts too', strpos($p5ReceiptsUi, "item.has_media || item.receipt_type === 'text'") !== false);
check('P5 UI shows the duplicate hint', strpos($p5ReceiptsUi, 'receiptDuplicateHint') !== false);
$p5I18n = src($root . '/app-src/src/lib/i18n.tsx');
check('P5 duplicate hint translated fa+en', substr_count($p5I18n, "'admin.receiptDuplicateHint'") === 2);

// --- P5: OCR settings surfaces ---
$p5SwitchMap = fnSlice($miniapp, 'mini_admin_feature_switch_map');
check('P5 OCR switch mapped in the miniapp', strpos($p5SwitchMap, "'ocr_enabled' => ['column' => 'ocr_enabled', 'on' => '1', 'off' => '0']") !== false);
$p5SettingsUi = src($root . '/app-src/src/components/admin/admin-settings.tsx');
check('P5 OCR switch rendered in the miniapp settings', strpos($p5SettingsUi, "key: 'ocr_enabled'") !== false);
$p5I18nOcr = src($root . '/app-src/src/lib/i18n.tsx');
check('P5 OCR switch label fa+en', substr_count($p5I18nOcr, "'admin.featureSwitch.ocr_enabled'") === 2);
$p5PanelSettings = src($root . '/panel/settings.php');
check('P5 panel OCR card saves the setting', strpos($p5PanelSettings, "save_receipt_ocr") !== false && strpos($p5PanelSettings, "UPDATE setting SET ocr_enabled") !== false);
check('P5 panel OCR card warns it is off by default', strpos($p5PanelSettings, 'Off by default') !== false);
$p5Readme = src($root . '/README.md');
check('P5 README documents the Tesseract install', strpos($p5Readme, 'tesseract-ocr-fas') !== false);

// --- P-F2 Task 5: period sales floor in the representative API ---
$pf2Limits = extractFunction($miniapp, 'mini_admin_agent_sale_limits_set');
$pf2DetailDto = extractFunction($miniapp, 'mini_admin_agent_detail_dto');
check(
    'P-F2 sale limits: floor is validated, merged, guarded and marked',
    $pf2Limits !== ''
    && strpos($pf2Limits, "['min', 'max', 'cap', 'floor']") !== false
    && strpos($pf2Limits, "'floor_above_cap'") !== false
    && strpos($pf2Limits, 'agent_sale_floor_next_markers(') !== false
    && strpos($pf2Limits, "'floor' =>") !== false
    && strpos($pf2Limits, 'minperiodwarn') !== false
    && strpos($pf2Limits, 'minperiodcheck') !== false
    && strpos($pf2Limits, "\$markerInput['floor'] = \$provided['floor']") !== false
    && strpos($pf2Limits, "\$markerInput['period'] = \$provided['period']") !== false
    && strpos($pf2Limits, "!== (int) (\$stored['floor'] ?? 0)") !== false
    && strpos($pf2Limits, "!== (string) (\$stored['period'] ?? 'none')") !== false
);
check(
    'P-F2 sale limits: the exact 7-column write is pinned',
    strpos($pf2Limits, 'UPDATE user SET minsaleagent = ?, maxsaleagent = ?, saleperiodagent = ?, salecapagent = ?, minperiodagent = ?, minperiodwarn = ?, minperiodcheck = ? WHERE id = ?') !== false
);
check(
    'P-F2 representative detail: DTO exposes the floor inside the allow-list',
    $pf2DetailDto !== ''
    && strpos($pf2DetailDto, "'floor' => (int) (\$limits['floor'] ?? 0),") !== false
);
$pf2Response = between($pf2Limits, '$response = [', 'logApiRequest(');
check(
    'P-F2 sale limits: the response is the allow-list, never a marker',
    $pf2Response !== ''
    && strpos($pf2Response, "'floor' =>") !== false
    && strpos($pf2Response, 'minperiodwarn') === false
    && strpos($pf2Response, 'minperiodcheck') === false
);

// --- P-F2 Task 6: floor field in the representatives sheet ---
$pf2DetailUi = src($root . '/app-src/src/components/admin/admin-representative-detail.tsx');
$pf2Types = src($root . '/app-src/src/lib/types.ts');
$pf2Actions = src($root . '/app-src/src/lib/admin-actions.ts');
$pf2I18n = src($root . '/app-src/src/lib/i18n.tsx');
check(
    'P-F2 UI: floor state, hydration, dirty check, payload and input',
    $pf2DetailUi !== ''
    && strpos($pf2DetailUi, 'const [saleFloor, setSaleFloor]') !== false
    && strpos($pf2DetailUi, 'setSaleFloor(String(data.sale_limits.floor))') !== false
    && strpos($pf2DetailUi, 'intText(saleFloor) !== data.sale_limits.floor') !== false
    && strpos($pf2DetailUi, 'if (intText(saleFloor) !== data.sale_limits.floor) input.floor = intText(saleFloor)') !== false
    && strpos($pf2DetailUi, 'if (salePeriod !== data.sale_limits.period) input.period = salePeriod') !== false
    && strpos($pf2DetailUi, 'data-testid="admin-rep-limit-floor"') !== false
);
check(
    'P-F2 UI: the DTO and the mutation input carry the floor',
    strpos($pf2Types, 'floor: number') !== false
    && strpos($pf2Actions, 'floor?: number') !== false
    && strpos($pf2Actions, 'payload.floor = requireSettingInt(input.floor') !== false
);
check(
    'P-F2 UI: keyed-action counts stay stable',
    substr_count($pf2Actions, 'idempotency_key:') === 58
    && substr_count($pf2Actions, 'return response.obj') === 103
);
foreach (['admin.repsSaleFloor', 'admin.repsFloorHint'] as $pf2Key) {
    check("P-F2 i18n {$pf2Key} fa+en", substr_count($pf2I18n, "'{$pf2Key}'") === 2);
}
check(
    'P-F2 i18n: the floor hint states the end-of-period removal and 0 = off',
    strpos($pf2I18n, 'اگر فروش دوره از این عدد کمتر باشد، در پایان دوره نقش نماینده حذف می‌شود. ۰ = غیرفعال.') !== false
    && strpos($pf2I18n, 'If period turnover ends below this number, the representative role is removed at period end. 0 = off.') !== false
);
check(
    'P-F2 error copy: floor_above_cap is translated instead of leaking the token',
    substr_count($pf2I18n, "'admin.repErrorFloorAboveCap'") === 2
    && strpos($pf2DetailUi, "case 'floor_above_cap':") !== false
    && strpos($pf2DetailUi, "t('admin.repErrorFloorAboveCap')") !== false
);

// --- Panel delete options Task 5: options read + backup delete ---
$pdOptions = extractFunction($miniapp, 'mini_admin_panel_delete_options');
$pdBackupDelete = extractFunction($miniapp, 'mini_admin_panel_backup_delete');
$pdDispatch5 = between($miniapp, 'match ($action) {', 'default =>');
check(
    'PD options: dispatched once, never public, GET gate first',
    substr_count($pdDispatch5, "'admin_panel_delete_options' =>") === 1
    && strpos(between($miniapp, 'const MINIAPP_PUBLIC_ACTIONS', '];'), 'admin_panel_delete_options') === false
    && preg_match('/\$method\s*!==\s*[\'"]GET[\'"]/', $pdOptions) === 1
    && strpos($pdOptions, 'mini_admin_context()') !== false
    && strpos($pdOptions, "'not_admin'") !== false
);
check(
    'PD options: frozen DTO, no credentials or paths',
    $pdOptions !== ''
    && strpos($pdOptions, "'live_by_time' =>") !== false
    && strpos($pdOptions, "'traffic_unknown' =>") !== false
    && strpos($pdOptions, "'pending_payments' =>") !== false
    && strpos($pdOptions, "'pair_ok' =>") !== false
    && strpos($pdOptions, "'backup_writable' =>") !== false
    && strpos($pdOptions, 'password_panel') === false
    && strpos($pdOptions, 'bot_token') === false
    && strpos($pdOptions, 'storage/backup') === false
);
check(
    'PD options: inventory, liveness and one reachability probe',
    $pdOptions !== ''
    && strpos($pdOptions, 'panelDeleteReferenceInventory(') !== false
    && strpos($pdOptions, 'panelDeleteInvoiceLiveByTime(') !== false
    && strpos($pdOptions, '->DataUser(') !== false
    && strpos($pdOptions, 'panelMigratePairAllowed(') !== false
);
check(
    'PD backup delete: keyed, confirmed, engine-owned, audited without secrets',
    $pdBackupDelete !== ''
    && strpos($pdBackupDelete, 'mini_idempotency_key(') !== false
    && strpos($pdBackupDelete, "'confirm_name'") !== false
    && strpos($pdBackupDelete, 'mini_idempotency_claim(') !== false
    && strpos($pdBackupDelete, 'panelDeleteExecute(') !== false
    && strpos($pdBackupDelete, "'backup_file' =>") !== false
    && strpos($pdBackupDelete, 'logApiRequest(') !== false
    && strpos($pdBackupDelete, 'mini_idempotency_store(') !== false
    && strpos($pdBackupDelete, 'DELETE FROM invoice') === false
    && strpos($pdBackupDelete, 'password_panel') === false
);

// --- Panel delete options Task 6: batched live migration ---
$pdMigrateLive = extractFunction($miniapp, 'mini_admin_panel_migrate_live');
check(
    'PD migrate live: migrate feature gate and keyed claim',
    $pdMigrateLive !== ''
    && strpos($pdMigrateLive, 'mini_admin_panel_migrate_enabled(') !== false
    && strpos($pdMigrateLive, "'migrate_disabled'") !== false
    && strpos($pdMigrateLive, 'mini_idempotency_claim(') !== false
    && strpos($pdMigrateLive, "'panel_busy'") !== false
);
check(
    'PD migrate live: shared batch engine, shipped migrator, no reimplementation',
    $pdMigrateLive !== ''
    && strpos($pdMigrateLive, 'panelDeleteMigrateBatch(') !== false
    && strpos($pdMigrateLive, 'mini_admin_panel_migrate_migrator(') !== false
    && strpos($pdMigrateLive, "'batch_id' =>") !== false
    && strpos($pdMigrateLive, "'next_cursor' =>") !== false
    && strpos($pdMigrateLive, '->migrate(') === false
    && strpos($pdMigrateLive, 'logApiRequest(') !== false
    && strpos($pdMigrateLive, 'mini_idempotency_store(') !== false
);
check(
    'PD migrate live: a partial source abort keeps its report and is surfaced',
    $pdMigrateLive !== ''
    && strpos($pdMigrateLive, "'reachable' =>") !== false
    && strpos($pdMigrateLive, "'code' => $code") !== false
    && strpos($pdMigrateLive, "\$code === 'source_unreachable' && (int) (\$result['processed'] ?? 0) === 0") !== false
);
check(
    'PD migrate live: the busy pre-check covers both claim directions',
    $pdMigrateLive !== ''
    && strpos($pdMigrateLive, 'Service_location = :panel_name_source') !== false
    && strpos($pdMigrateLive, 'migrate_target = :panel_name_target') !== false
);

// --- Panel delete options Task 7: panels tab UI ---
$pdPanelsUi = src($root . '/app-src/src/components/admin/admin-panels.tsx');
$pdActionsUi = src($root . '/app-src/src/lib/admin-actions.ts');
$pdQueriesUi = src($root . '/app-src/src/lib/queries.ts');
$pdTypesUi = src($root . '/app-src/src/lib/types.ts');
$pdI18nUi = src($root . '/app-src/src/lib/i18n.tsx');
check(
    'PD UI: the 409 opens both options plus cancel',
    $pdPanelsUi !== ''
    && strpos($pdPanelsUi, "t('admin.panelDeleteWithBackup')") !== false
    && strpos($pdPanelsUi, "t('admin.panelDeleteMigrate')") !== false
    && strpos($pdPanelsUi, 'adminPanelBackupDelete') !== false
    && strpos($pdPanelsUi, 'adminPanelMigrateLive') !== false
    && strpos($pdPanelsUi, 'data-testid="admin-panel-delete-options"') !== false
);
check(
    'PD UI: typed confirm and the live force checkbox',
    $pdPanelsUi !== ''
    && strpos($pdPanelsUi, "t('admin.panelDeleteForceLive')") !== false
    && strpos($pdPanelsUi, 'forceLive') !== false
    && strpos($pdActionsUi, 'force_live') !== false
    && strpos($pdPanelsUi, 'data-testid="admin-panel-delete-options-confirm"') !== false
);
check(
    'PD UI: two new keyed mutations resolve stored keys',
    substr_count($pdActionsUi, 'idempotency_key:') === 58
    && substr_count($pdActionsUi, 'return response.obj') === 103
);
check(
    'PD UI: hooks and DTOs exist',
    strpos($pdQueriesUi, 'export function useAdminPanelDeleteOptions(') !== false
    && strpos($pdTypesUi, 'export interface AdminPanelDeleteOptions') !== false
    && strpos($pdTypesUi, 'export interface AdminPanelBackupDeleteResult') !== false
    && strpos($pdTypesUi, 'export interface AdminPanelMigrateLiveResult') !== false
);
check(
    'PD UI: the sheet stays open while running and the migrate retry resumes',
    $pdPanelsUi !== ''
    && preg_match('/canClose=\{[^}]*backupDelete\.isPending[^}]*\}/', $pdPanelsUi) === 1
    && preg_match('/canClose=\{[^}]*migrateLive\.isPending[^}]*\}/', $pdPanelsUi) === 1
    && strpos($pdPanelsUi, 'migrateProgress') !== false
    && strpos($pdPanelsUi, 'resetMigrateProgress') !== false
    && strpos($pdPanelsUi, 'forceLive && forceRequired') !== false
    && strpos($pdPanelsUi, 'migrateOutcome.last?.remaining') !== false
);

// C2/I1/I2: the client stops on a source abort, keys the panel/target into the
// intent, and demands an explicit force ack whenever a migration failed.
$pdIntentStart = strpos($pdPanelsUi, 'const intent = JSON.stringify([');
$pdIntentEnd = $pdIntentStart === false ? false : strpos($pdPanelsUi, '])', $pdIntentStart);
$pdIntentExpr = $pdIntentStart === false || $pdIntentEnd === false ? '' : substr($pdPanelsUi, $pdIntentStart, $pdIntentEnd - $pdIntentStart + 2);
check(
    'PD UI: the migrate intent keys panel, target, confirm name, batch and cursor',
    $pdIntentExpr !== ''
    && strpos($pdIntentExpr, 'panelId') !== false
    && strpos($pdIntentExpr, 'migrateTargetValue') !== false
    && strpos($pdIntentExpr, 'panel?.name') !== false
    && strpos($pdIntentExpr, 'batchId') !== false
    && strpos($pdIntentExpr, 'cursor') !== false
);
check(
    'PD UI: a source abort stops the loop instead of claiming completion',
    $pdPanelsUi !== ''
    && strpos($pdPanelsUi, 'if (!result.reachable)') !== false
    && strpos($pdPanelsUi, 'migrateOutcome.unreachable') !== false
    && strpos($pdPanelsUi, 'setMigrateError(t(\'admin.panelDeleteUnreachable\'))') !== false
);
check(
    'PD UI: failed migrations require an explicit force ack, never a pre-check',
    $pdPanelsUi !== ''
    && preg_match('/const forceRequired = liveByTime > 0 \|\| \(migrateOutcome\?\.failed \?\? 0\) > 0/', $pdPanelsUi) === 1
    && strpos($pdPanelsUi, '(forceRequired && !forceLive)') !== false
    && strpos($pdPanelsUi, 'setForceLive(failed > 0)') === false
);
$pdI18nKeys = [
    'admin.panelDeleteOptionsTitle',
    'admin.panelDeleteOptionsDesc',
    'admin.panelDeleteWithBackup',
    'admin.panelDeleteWithBackupDesc',
    'admin.panelDeleteMigrate',
    'admin.panelDeleteMigrateDesc',
    'admin.panelDeleteMigrateDisabled',
    'admin.panelDeleteUnreachable',
    'admin.panelDeleteBackupConfirm',
    'admin.panelDeleteBackupDone',
    'admin.panelDeleteLiveWarning',
    'admin.panelDeletePendingPayments',
    'admin.panelDeleteBusy',
    'admin.panelDeleteBackupFailed',
    'admin.panelDeleteNoTargets',
    'admin.panelDeleteMigrateBatchDone',
    'admin.panelDeleteMigrateContinue',
    'admin.panelDeleteMigrateFinished',
    'admin.panelDeleteMigrateFailed',
    'admin.panelDeleteForceLive',
    'admin.panelDeleteTarget',
    'admin.panelDeleteStartMigrate',
];
foreach ($pdI18nKeys as $pdI18nKey) {
    check("PD i18n {$pdI18nKey} fa+en", substr_count($pdI18nUi, "'{$pdI18nKey}'") === 2);
}

// --- P1 Task 1: import toggle + main-menu ensure (backend) ---
$importEnsureP1a = extractFunction($miniapp, 'mini_import_keyboard_ensure');
if ($importEnsureP1a === '') {
    check('P1 import ensure helper is extractable', false);
} else {
    eval($importEnsureP1a);
    $baseKeyboardP1a = '{"keyboard":[[{"text":"text_sell"},{"text":"text_extend"}],[{"text":"accountwallet"}]],"style":"legacy"}';
    $ensuredP1a = mini_import_keyboard_ensure($baseKeyboardP1a);
    $ensuredRowsP1a = is_string($ensuredP1a) ? (json_decode($ensuredP1a, true)['keyboard'] ?? []) : [];
    check(
        'P1 import ensure: missing button is appended as the standard last row, everything else kept',
        is_string($ensuredP1a)
        && $ensuredP1a !== $baseKeyboardP1a
        && (json_decode($ensuredP1a, true)['style'] ?? null) === 'legacy'
        && count($ensuredRowsP1a) === 3
        && $ensuredRowsP1a[0] === [['text' => 'text_sell'], ['text' => 'text_extend']]
        && $ensuredRowsP1a[1] === [['text' => 'accountwallet']]
        && $ensuredRowsP1a[2] === [['text' => 'text_importsub']]
    );
    check(
        'P1 import ensure: idempotent when the button already exists anywhere',
        mini_import_keyboard_ensure('{"keyboard":[[{"text":"text_sell"},{"text":"text_importsub"}]]}') === '{"keyboard":[[{"text":"text_sell"},{"text":"text_importsub"}]]}'
        && is_string($ensuredP1a)
        && mini_import_keyboard_ensure($ensuredP1a) === $ensuredP1a
    );
    check(
        'P1 import ensure: malformed or non-keyboard documents are refused, never rewritten',
        mini_import_keyboard_ensure('') === null
        && mini_import_keyboard_ensure('{not json') === null
        && mini_import_keyboard_ensure('[]') === null
        && mini_import_keyboard_ensure('{"inline_keyboard":[]}') === null
        && mini_import_keyboard_ensure('{"keyboard":"nope"}') === null
        && mini_import_keyboard_ensure('{"keyboard":{"row":[{"text":"text_sell"}]}}') === null
    );
    check(
        'P1 import ensure: per-button extras survive the re-encode',
        (json_decode((string) mini_import_keyboard_ensure('{"keyboard":[[{"text":"text_sell","style":"primary"}]]}'), true)['keyboard'][0][0] ?? null) === ['text' => 'text_sell', 'style' => 'primary']
    );
    check(
        'P1 import ensure: JSON objects are not collapsed into lists',
        mini_import_keyboard_ensure('{"keyboard":{}}') === null
        && mini_import_keyboard_ensure('{"keyboard":{"0":[{"text":"text_sell"}]}}') === null
        && mini_import_keyboard_ensure('{"keyboard":[{"0":{"text":"text_sell"}}]}') === null
    );
    check(
        'P1 import ensure: empty-object extras and per-button objects round-trip as objects',
        (static function (): bool {
            $out = mini_import_keyboard_ensure('{"keyboard":[[{"text":"text_sell","web_app":{}}]],"extra":{}}');
            if (!is_string($out)) {
                return false;
            }
            $doc = json_decode($out);
            return $doc instanceof stdClass
                && $doc->extra instanceof stdClass
                && $doc->keyboard[0][0]->web_app instanceof stdClass
                && $doc->keyboard[1][0]->text === 'text_importsub';
        })()
    );
    check(
        'P1 import ensure: non-list rows and non-object buttons are refused',
        mini_import_keyboard_ensure('{"keyboard":["row"]}') === null
        && mini_import_keyboard_ensure('{"keyboard":[["text_sell"]]}') === null
        && mini_import_keyboard_ensure('{"keyboard":[[[]]]}') === null
        && mini_import_keyboard_ensure('{"keyboard":[[null]]}') === null
    );
    check(
        'P1 import ensure: the whole keyboard is validated even when the button is found',
        mini_import_keyboard_ensure('{"keyboard":[[{"text":"text_importsub"}],{"0":[]}]}') === null
        && mini_import_keyboard_ensure('{"keyboard":[[{"text":"text_importsub"},[]]]}') === null
        && mini_import_keyboard_ensure('{"keyboard":[[{"text":"text_importsub"}],"row"]}') === null
    );
    check(
        'P1 import ensure: a valid keyboard with the button at the end stays idempotent',
        mini_import_keyboard_ensure('{"keyboard":[[{"text":"text_sell"}],[{"text":"text_importsub"}]]}') === '{"keyboard":[[{"text":"text_sell"}],[{"text":"text_importsub"}]]}'
    );
    check(
        'P1 import ensure: the appended button is encoded as a JSON object',
        mini_import_keyboard_ensure('{"keyboard":[]}') === '{"keyboard":[[{"text":"text_importsub"}]]}'
    );
}

// Behavioral: the miniapp transport always posts {actions, ...params} and the
// authenticated dispatcher injects user_id into $data before the handler runs;
// the advanced-settings allow-list must accept both transport keys, and a
// runtime import save must repair a drifted main-menu button on a
// production-shaped (sanitized fixture) keyboard instead of answering 422
// invalid.
$advGroupsRuntimeP1a = extractFunction($miniapp, 'mini_advanced_setting_groups');
$advSetRuntimeP1a = extractFunction($miniapp, 'mini_admin_advanced_settings_set');
if ($advGroupsRuntimeP1a === '' || $advSetRuntimeP1a === '' || !function_exists('mini_import_keyboard_ensure')) {
    check('P1 runtime save behavior: handler pieces extractable', false);
} else {
    if (!function_exists('mini_advanced_setting_groups')) {
        eval($advGroupsRuntimeP1a);
    }
    if (!function_exists('mini_admin_advanced_settings_set')) {
        eval($advSetRuntimeP1a);
    }
    if (!function_exists('mini_admin_context')) {
        function mini_admin_context(): ?array
        {
            return ['user' => ['id' => '7', 'User_Status' => 'active'], 'admin' => ['rule' => 'administrator']];
        }
    }
    if (!function_exists('logApiRequest')) {
        function logApiRequest($headers, array $data, string $action): void
        {
        }
    }
    if (!function_exists('clearSelectCache')) {
        function clearSelectCache($table = null): void
        {
        }
    }
    if (!function_exists('mini_admin_gateway_credential_write')) {
        function mini_admin_gateway_credential_write($pdo, string $name, string $value): void
        {
            $GLOBALS['advRuntimeWrites'][] = "PaySetting.{$name}={$value}";
        }
    }
    if (!function_exists('mini_admin_shop_setting_write')) {
        function mini_admin_shop_setting_write($pdo, string $name, string $value): void
        {
            $GLOBALS['advRuntimeWrites'][] = "shopSetting.{$name}={$value}";
        }
    }
    if (!class_exists('MiniAdvancedFakePdo')) {
        class MiniAdvancedFakeStmt
        {
            private string $sql;
            private array $bound = [];
            public function __construct(string $sql)
            {
                $this->sql = $sql;
            }
            public function bindValue($param, $value, $type = null): bool
            {
                $this->bound[(string) $param] = $value;
                return true;
            }
            public function execute(): bool
            {
                if (str_starts_with($this->sql, 'UPDATE setting SET keyboardmain')) {
                    $GLOBALS['advRuntimeKeyboard'] = (string) ($this->bound[':keyboardmain'] ?? '');
                }
                return true;
            }
            public function fetchColumn()
            {
                return $GLOBALS['advRuntimeKeyboard'];
            }
        }
        class MiniAdvancedFakePdo
        {
            public function prepare(string $sql)
            {
                return new MiniAdvancedFakeStmt($sql);
            }
        }
    }
    $advRuntimeSavedPdo = $GLOBALS['pdo'] ?? null;
    $GLOBALS['pdo'] = new MiniAdvancedFakePdo();
    $GLOBALS['advRuntimeKeyboard'] = '{"keyboard":[[{"text":"text_sell"},{"text":"text_extend"}],[{"text":"accountwallet"}]],"style":"legacy"}';
    $GLOBALS['advRuntimeWrites'] = [];
    set_error_handler(static function (): bool {
        return true;
    });
    ob_start();
    mini_admin_advanced_settings_set(['actions' => 'admin_advanced_settings_set', 'group' => 'runtime', 'user_id' => '7', 'import_sub_enabled' => true], 'POST');
    $advRuntimeOut = ob_get_clean();
    restore_error_handler();
    $GLOBALS['pdo'] = $advRuntimeSavedPdo;
    $advRuntimeResponse = json_decode($advRuntimeOut, true);
    $advRuntimeDoc = json_decode((string) $GLOBALS['advRuntimeKeyboard'], true);
    $advRuntimeRows = $advRuntimeDoc['keyboard'] ?? [];
    check(
        'P1 runtime save: transport actions and injected user_id accepted, import menu button repaired',
        ($advRuntimeResponse['status'] ?? false) === true
        && ($advRuntimeResponse['obj']['changed'] ?? []) === ['import_sub_enabled']
        && ($advRuntimeResponse['obj']['keyboard_updated'] ?? false) === true
        && count($advRuntimeRows) === 3
        && $advRuntimeRows[2] === [['text' => 'text_importsub']]
        && ($advRuntimeDoc['style'] ?? null) === 'legacy'
    );
    // Exact production payload shape for the runtime card save (sanitized):
    // the client posts only changed fields next to the action/group selectors
    // and the authenticated dispatcher injects user_id. Every value is valid,
    // so the save must succeed instead of being rejected by the allow-list.
    $GLOBALS['pdo'] = new MiniAdvancedFakePdo();
    $GLOBALS['advRuntimeKeyboard'] = '{"keyboard":[[{"text":"text_importsub"}]]}';
    $GLOBALS['advRuntimeWrites'] = [];
    set_error_handler(static function (): bool {
        return true;
    });
    ob_start();
    mini_admin_advanced_settings_set([
        'actions' => 'admin_advanced_settings_set',
        'group' => 'runtime',
        'user_id' => '7',
        'import_sub_enabled' => true,
        'cleanup_notify' => true,
        'card_protect_content' => true,
        'cleanup_days' => 30,
        'owner_inactive_days' => 0,
    ], 'POST');
    $advRuntimeFullOut = ob_get_clean();
    restore_error_handler();
    $GLOBALS['pdo'] = $advRuntimeSavedPdo;
    $advRuntimeFull = json_decode($advRuntimeFullOut, true);
    check(
        'P1 runtime save: full production payload with injected user_id accepted',
        ($advRuntimeFull['status'] ?? false) === true
        && ($advRuntimeFull['obj']['changed'] ?? []) === ['cleanup_days', 'cleanup_notify', 'owner_inactive_days', 'card_protect_content', 'import_sub_enabled']
        && ($advRuntimeFull['obj']['keyboard_updated'] ?? null) === null
        && $GLOBALS['advRuntimeWrites'] === ['shopSetting.cleanupdays=30', 'shopSetting.cleanupnotify=oncleanupnotify']
    );
    // The hardening intent stays: a genuinely unknown field is still 422.
    $GLOBALS['pdo'] = new MiniAdvancedFakePdo();
    $GLOBALS['advRuntimeKeyboard'] = '{"keyboard":[]}';
    $GLOBALS['advRuntimeWrites'] = [];
    set_error_handler(static function (): bool {
        return true;
    });
    ob_start();
    mini_admin_advanced_settings_set(['actions' => 'admin_advanced_settings_set', 'group' => 'runtime', 'import_sub_enabled' => true, 'bogus' => 'x'], 'POST');
    $advRuntimeBogusOut = ob_get_clean();
    restore_error_handler();
    $GLOBALS['pdo'] = $advRuntimeSavedPdo;
    $advRuntimeBogus = json_decode($advRuntimeBogusOut, true);
    check(
        'P1 runtime save: unknown field still rejected as invalid',
        ($advRuntimeBogus['status'] ?? null) === false
        && ($advRuntimeBogus['msg'] ?? '') === 'invalid'
        && $GLOBALS['advRuntimeWrites'] === []
        && $GLOBALS['advRuntimeKeyboard'] === '{"keyboard":[]}'
    );
}
$advGroupsP1a = between($miniapp, 'function mini_advanced_setting_groups', 'function mini_advanced_gateway_catalog');
$advDtoP1a = between($miniapp, 'function mini_advanced_settings_dto', 'function mini_admin_advanced_settings_get');
$advSetP1a = between($miniapp, 'function mini_admin_advanced_settings_set', 'function mini_admin_bot_texts_get');
$settingSeedP1a = src($root . '/db/tables/setting.php');
$settingsApiP1a = src($root . '/api/settings.php');
$indexSrcP1a = src($root . '/index.php');
check(
    'P1 runtime group: import toggle is one allow-listed setting column',
    $advGroupsP1a !== ''
    && strpos($advGroupsP1a, "'import_sub_enabled' => ['store' => 'setting', 'column' => 'import_sub_enabled', 'kind' => 'toggle', 'on' => '1', 'off' => '0']") !== false
);
check(
    'P1 runtime DTO: import flag is a strict boolean from the setting row',
    $advDtoP1a !== ''
    && strpos($advDtoP1a, "'import_sub_enabled' => (string) (\$row['import_sub_enabled'] ?? '1') === '1'") !== false
    && strpos($advDtoP1a, 'SELECT *') === false
);
check(
    'P1 runtime DTO: menu-button presence is computed from keyboardmain',
    $advDtoP1a !== ''
    && strpos($advDtoP1a, 'keyboardmain') !== false
    && strpos($advDtoP1a, "'import_menu_button' => check_active_btn((string) (\$row['keyboardmain'] ?? ''), 'text_importsub')") !== false
);
check(
    'P1 advanced set: enabling ensures the menu button before writes, disabling never touches it',
    $advSetP1a !== ''
    && strpos($advSetP1a, 'mini_import_keyboard_ensure(') !== false
    && strpos($advSetP1a, "\$write['column'] === 'import_sub_enabled'") !== false
    && strpos($advSetP1a, "\$write['value'] === '1'") !== false
    && strpos($advSetP1a, 'UPDATE setting SET keyboardmain = :keyboardmain') !== false
    && strpos($advSetP1a, "'keyboard_invalid'") !== false
    && strpos($advSetP1a, "'keyboard_updated'") !== false
    && strpos($advSetP1a, '$importKeyboard = null;') !== false
    && strpos($advSetP1a, 'if ($keyboardUpdated) {') !== false
    && strpos($advSetP1a, "\$result['keyboard_updated'] = true;") !== false
    && strpos($advSetP1a, 'update("setting"') === false
    && strpos($advSetP1a, 'mini_import_keyboard_ensure(') < strpos($advSetP1a, 'UPDATE setting SET keyboardmain')
    && strpos($advSetP1a, "'keyboard_invalid'") < strpos($advSetP1a, 'UPDATE setting SET keyboardmain')
    && strpos($advSetP1a, "'keyboard_invalid'") < strpos($advSetP1a, 'UPDATE setting SET {$')
);
check(
    'P1 keyboard defaults: install seed, settings reset and index overwrite all keep the import row',
    strpos(between($settingSeedP1a, '$keyboardMain = ', ';'), 'text_importsub') !== false
    && strpos($settingSeedP1a, "['import_sub_enabled', '1', 'VARCHAR(10)']") !== false
    && strpos(between($settingsApiP1a, 'const DEFAULT_MAIN_KEYBOARD', ';'), '{"text":"text_requestagent"}],[{"text":"text_importsub"}]]}') !== false
    && strpos(between($indexSrcP1a, '$keyboardmain = ', ';'), '{"text":"text_requestagent"}],[{"text":"text_importsub"}]]}') !== false
);

// --- P1 Task 2: admin runtime import switch ---
$runtimeCardP1b = src($root . '/app-src/src/components/admin/admin-runtime-settings.tsx');
$typesP1b = src($root . '/app-src/src/lib/types.ts');
$errorsP1b = src($root . '/app-src/src/lib/error-message.ts');
$i18nP1b = src($root . '/app-src/src/lib/i18n.tsx');
check(
    'P1 runtime switch: import flag is a seeded boolean in the switch list and draft',
    $runtimeCardP1b !== ''
    && strpos($runtimeCardP1b, "key: 'import_sub_enabled'") !== false
    && strpos($runtimeCardP1b, "labelKey: 'admin.importSubEnabled'") !== false
    && strpos($runtimeCardP1b, "hintKey: 'admin.importSubEnabledHint'") !== false
    && strpos($runtimeCardP1b, 'import_sub_enabled: boolean') !== false
    && strpos($runtimeCardP1b, 'const serverImportSub = runtime?.import_sub_enabled') !== false
    && strpos($runtimeCardP1b, 'import_sub_enabled: serverImportSub === true && serverImportMenuButton === true') !== false
);
check(
    'P1 runtime switch: drifted raw flag (menu button missing) renders off and repairs in one save',
    $runtimeCardP1b !== ''
    && strpos($runtimeCardP1b, 'const serverImportMenuButton = runtime?.import_menu_button') !== false
    && strpos($runtimeCardP1b, "key === 'import_sub_enabled'") !== false
    && strpos($runtimeCardP1b, 'runtime.import_sub_enabled && runtime.import_menu_button') !== false
    && strpos($typesP1b, 'import_menu_button: boolean') !== false
);
check(
    'P1 runtime switch: a restored menu is reported from the set response',
    $runtimeCardP1b !== ''
    && strpos($runtimeCardP1b, 'result.keyboard_updated') !== false
    && strpos($runtimeCardP1b, "t('admin.importMenuRestored')") !== false
    && strpos($typesP1b, 'import_sub_enabled: boolean') !== false
    && strpos($typesP1b, 'keyboard_updated?: boolean') !== false
    && strpos($errorsP1b, "error.message === 'keyboard_invalid'") !== false
    && strpos($errorsP1b, "t('admin.importKeyboardInvalid')") !== false
);
foreach (['admin.importSubEnabled', 'admin.importSubEnabledHint', 'admin.importMenuRestored', 'admin.importKeyboardInvalid'] as $p1bKey) {
    check("P1 i18n {$p1bKey} fa+en", substr_count($i18nP1b, "'{$p1bKey}'") === 2);
}

// --- P1 Task 3: home import entry + /import screen ---
$homeP1c = src($root . '/app-src/src/screens/home.tsx');
$appSrcP1c = src($root . '/app-src/src/app.tsx');
$accountP1c = src($root . '/app-src/src/screens/account.tsx');
$importScreenP1c = src($root . '/app-src/src/screens/import.tsx');
$i18nP1c = src($root . '/app-src/src/lib/i18n.tsx');
check(
    'P1 import entry: home tiles only when import options are enabled, linking to /import',
    $homeP1c !== ''
    && strpos($homeP1c, 'useImportOptions(ready)') !== false
    && strpos($homeP1c, 'importOptions.data?.enabled') !== false
    && strpos($homeP1c, 'data-testid="home-import-entry"') !== false
    && strpos($homeP1c, 'to="/import"') !== false
);
check(
    'P1 import screen: /import hosts the form, account no longer does',
    $importScreenP1c !== ''
    && strpos($importScreenP1c, 'export function ImportScreen()') !== false
    && strpos($importScreenP1c, '<Page') !== false
    && strpos($importScreenP1c, '<SessionNotice') !== false
    && strpos($importScreenP1c, 'data-testid="import-sub"') !== false
    && strpos($importScreenP1c, 'data-testid="import-submit"') !== false
    && strpos($importScreenP1c, 'options.data.enabled === false') !== false
    && strpos($appSrcP1c, 'path="import"') !== false
    && strpos($appSrcP1c, '<ImportScreen />') !== false
    && strpos($accountP1c, 'ImportSub') === false
);
check(
    'P1 import screen: a failed import_options renders an ErrorState with retry',
    $importScreenP1c !== ''
    && strpos($importScreenP1c, 'options.isError') !== false
    && strpos($importScreenP1c, '<ErrorState') !== false
    && strpos($importScreenP1c, 'onRetry={() => void options.refetch()}') !== false
    && strpos($importScreenP1c, "from '../components/ui/state'") !== false
);
check('P1 import entry i18n: home tile label in fa and en', substr_count($i18nP1c, "'home.importSub'") === 2);

// --- GF Task 4: global representative sales floor API ---
$gfGroups = extractFunction($miniapp, 'mini_advanced_setting_groups');
$gfSet = extractFunction($miniapp, 'mini_admin_advanced_settings_set');
$gfList = extractFunction($miniapp, 'mini_admin_agents_list');
check(
    'GF global floor is in the runtime allow-list',
    $gfGroups !== ''
    && strpos($gfGroups, "'global_floor' => ['store' => 'setting', 'column' => 'agent_floor_global', 'kind' => 'int'") !== false
);
check(
    'GF representative list exposes the global floor',
    $gfList !== ''
    && strpos($gfList, "'global_floor' => (int) (\$setting['agent_floor_global'] ?? 0),") !== false
);
check(
    'GF global floor write is fixed-column and marker-safe',
    $gfSet !== ''
    && strpos($gfSet, 'UPDATE setting SET agent_floor_global = :value') !== false
    && strpos($gfSet, 'agent_sale_effective_floor(') !== false
    && strpos($gfSet, 'agent_sale_floor_markers(') !== false
    && strpos($gfSet, "WHERE id = ? AND agent IN ('n','n2') AND minperiodagent = 0") !== false
);
check(
    'GF global floor write consumes the validated pending value',
    $gfSet !== ''
    && strpos($gfSet, "\$write['column'] === 'agent_floor_global'") !== false
    && strpos($gfSet, 'count($pending) > 1') !== false
    && strpos($gfSet, "clearSelectCache('setting')") !== false
    && strpos($gfSet, "clearSelectCache('user')") !== false
    && strpos($gfSet, "\$audit['global_floor'] = \$globalFloor") !== false
    && strpos($gfSet, "\$audit['markers_reset'] = \$markersReset") !== false
    && strpos($gfSet, "\$result['markers_reset'] = \$markersReset") !== false
);

// --- GF Task 5: global floor header card ---
$gfTypes = src($root . '/app-src/src/lib/types.ts');
$gfActions = src($root . '/app-src/src/lib/admin-actions.ts');
$gfListUi = src($root . '/app-src/src/components/admin/admin-representatives.tsx');
$gfI18n = src($root . '/app-src/src/lib/i18n.tsx');
check(
    'GF UI: the page DTO carries the global floor',
    strpos($gfTypes, 'global_floor: number') !== false
    && strpos($gfTypes, 'markers_reset?: number') !== false
);
check(
    'GF UI: the representatives header card saves the global floor',
    $gfListUi !== ''
    && strpos($gfListUi, 'data-testid="admin-reps-global-floor"') !== false
    && strpos($gfListUi, 'data-testid="admin-reps-global-floor-input"') !== false
    && strpos($gfListUi, 'data-testid="admin-reps-global-floor-save"') !== false
    && strpos($gfListUi, "adminAdvancedSettingsSet('runtime'") !== false
    && strpos($gfListUi, 'global_floor: globalFloorValue') !== false
    && strpos($gfListUi, 'toLatinDigits(globalFloor)') !== false
    && strpos($gfListUi, '2147483647') !== false
    && strpos($gfListUi, 'admin.repsGlobalFloorInvalid') !== false
    && strpos($gfListUi, 'data-testid="admin-reps-global-floor-error"') !== false
);
foreach (['admin.repsGlobalFloor', 'admin.repsGlobalFloorHint', 'admin.repsGlobalFloorInvalid'] as $gfKey) {
    check("GF i18n {$gfKey} fa+en", substr_count($gfI18n, "'{$gfKey}'") === 2);
}
check(
    'GF UI: the shipped action count pins stay stable',
    substr_count($gfActions, 'idempotency_key:') === 58
    && substr_count($gfActions, 'return response.obj') === 103
);

// --- Imported URL subscription regression guards ---
check('imported URL helper exists in function.php', strpos($functions, 'function importSubForInvoice') !== false && strpos($functions, 'function mini_is_url_import_invoice') !== false);
check('imported URL delete helper uses a transaction', strpos($functions, 'beginTransaction()') !== false && strpos($functions, 'function importSubDeleteService') !== false);
check('mini_service returns an imported payload without panel lookup', strpos($miniapp, "'is_imported' => true") !== false && strpos($miniapp, "importSubForInvoice(\$invoice)") !== false);
check('mini_invoices marks imported rows', strpos($invoicesSrc, "'is_imported' => \$isImported") !== false);
check('mini_renew resolves imported URL renewals conditionally', strpos($renewSrc, 'mirzaImportSubCanRenew(') !== false && strpos($renewSrc, 'Renewal is not available for imported subscriptions') !== false && strpos($renewSrc, '$panelUsername') !== false && strpos($renewSrc, "imported_unresolved") !== false);
check('mini_service exposes imported display_name and can_renew', strpos($miniapp, "'display_name' =>") !== false && strpos($miniapp, "'can_renew' => \$canRenew") !== false);
check('mini_invoices exposes imported display_name', strpos($invoicesSrc, "'display_name' => \$isImported ? (\$displayName ?? null) : null") !== false);
check('mini_delete_service uses DB-only helper for URL imports', strpos($deleteServiceSrc, 'importSubDeleteService(') !== false);
check('frontend types expose is_imported', strpos(src($root . '/app-src/src/lib/types.ts'), 'is_imported?: boolean') !== false);
check('frontend types expose display_name/can_renew', strpos(src($root . '/app-src/src/lib/types.ts'), 'display_name?: string | null') !== false && strpos(src($root . '/app-src/src/lib/types.ts'), 'can_renew?: boolean') !== false);

echo $fail === 0 ? "\nALL MINIAPP CHECKS PASSED\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
