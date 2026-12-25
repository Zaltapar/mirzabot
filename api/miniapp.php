<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/utils.php';
require_once __DIR__ . '/../lib/rate_limit.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../panels/PanelMigrator.php';
require_once __DIR__ . '/../panels/PanelDelete.php';
require_once __DIR__ . '/../jdf.php';

// Standalone website (browser mode): the server-enforced read-only public
// catalog allow-list. Every other action keeps requiring a valid bearer
// token. Behind the default-off setting.browser_login_enabled.
const MINIAPP_PUBLIC_ACTIONS = ['countries','categories','time_ranges','services','custom_price','feature_status','terms'];

header('Content-Type: application/json; charset=utf-8');
date_default_timezone_set('Asia/Tehran');
ini_set('default_charset', 'UTF-8');
ini_set('error_log', 'error_log');
$ManagePanel = new ManagePanel();
$headers = getallheaders();
$setting = select("setting", "*");
$method = $_SERVER['REQUEST_METHOD'];
$data = null;
if ($method == "GET") {
    $data = array(
        'actions' => isset($_GET['actions']) && is_string($_GET['actions']) ? $_GET['actions'] : '',
        'user_id' => isset($_GET['user_id']) && is_numeric($_GET['user_id']) ? (int) $_GET['user_id'] : 0,
        'page' => isset($_GET['page']) && is_numeric($_GET['page']) && $_GET['page'] > 0 ? (int) $_GET['page'] : 1,
        'limit' => isset($_GET['limit']) && is_numeric($_GET['limit']) && $_GET['limit'] > 0 ? (int) $_GET['limit'] : 10,
        'q' => isset($_GET['q']) && is_string($_GET['q']) ? $_GET['q'] : null,
        'username' => isset($_GET['username']) && is_string($_GET['username']) ? $_GET['username'] : null,
        'id_panel' => isset($_GET['country_id']) && is_string($_GET['country_id']) ? $_GET['country_id'] : "",
        'category_id' => isset($_GET['category_id']) && is_string($_GET['category_id']) ? $_GET['category_id'] : 0,
        'time_range_day' => isset($_GET['time_range_day']) && is_string($_GET['time_range_day']) ? $_GET['time_range_day'] : 0,
        'traffic_gb' => isset($_GET['traffic_gb']) && is_string($_GET['traffic_gb']) ? $_GET['traffic_gb'] : 0,
        'time_days' => isset($_GET['time_days']) && is_string($_GET['time_days']) ? $_GET['time_days'] : 0,
        'period' => isset($_GET['period']) && is_string($_GET['period']) ? $_GET['period'] : '',
        'status' => isset($_GET['status']) && is_string($_GET['status']) ? $_GET['status'] : '',
        'order_id' => isset($_GET['order_id']) && is_scalar($_GET['order_id']) ? (string) $_GET['order_id'] : '',
        'target_user_id' => isset($_GET['target_user_id']) && is_numeric($_GET['target_user_id']) ? (int) $_GET['target_user_id'] : 0,
        'from_user_id' => isset($_GET['from_user_id']) && is_string($_GET['from_user_id']) ? $_GET['from_user_id'] : '',
        'to_user_id' => isset($_GET['to_user_id']) && is_string($_GET['to_user_id']) ? $_GET['to_user_id'] : '',
        'id_invoice' => isset($_GET['id_invoice']) && is_scalar($_GET['id_invoice']) ? (string) $_GET['id_invoice'] : '',
        'receipt_id' => isset($_GET['receipt_id']) && is_scalar($_GET['receipt_id']) ? (string) $_GET['receipt_id'] : '',
        'id_admin' => isset($_GET['id_admin']) && is_numeric($_GET['id_admin']) ? (int) $_GET['id_admin'] : 0,
        'panel_name' => isset($_GET['panel_name']) && is_string($_GET['panel_name']) ? $_GET['panel_name'] : '',
        'panel_id' => isset($_GET['panel_id']) && is_numeric($_GET['panel_id']) ? (int) $_GET['panel_id'] : 0,
        'node_id' => isset($_GET['node_id']) && is_numeric($_GET['node_id']) ? (int) $_GET['node_id'] : 0,
        'agent' => isset($_GET['agent']) && is_string($_GET['agent']) ? $_GET['agent'] : '',
        'category' => isset($_GET['category']) && is_string($_GET['category']) ? $_GET['category'] : '',
        'gateway_name' => isset($_GET['gateway_name']) && is_string($_GET['gateway_name']) ? $_GET['gateway_name'] : '',
        'lang' => isset($_GET['lang']) && is_string($_GET['lang']) ? $_GET['lang'] : '',
        'phone' => isset($_GET['phone']) && is_string($_GET['phone']) ? $_GET['phone'] : '',
        'mode' => isset($_GET['mode']) && is_string($_GET['mode']) ? $_GET['mode'] : '',
        'volume_gb' => isset($_GET['volume_gb']) && is_numeric($_GET['volume_gb']) ? (int) $_GET['volume_gb'] : 0,
        'days' => isset($_GET['days']) && is_numeric($_GET['days']) ? (int) $_GET['days'] : 0,
        'months' => isset($_GET['months']) && is_numeric($_GET['months']) ? (int) $_GET['months'] : 0,
        'product_id' => isset($_GET['product_id']) && is_string($_GET['product_id']) ? $_GET['product_id'] : '',
        'giftcode_id' => isset($_GET['giftcode_id']) && is_numeric($_GET['giftcode_id']) ? (int) $_GET['giftcode_id'] : 0,
        'discount_id' => isset($_GET['discount_id']) && is_numeric($_GET['discount_id']) ? (int) $_GET['discount_id'] : 0,
        'tracking' => isset($_GET['tracking']) && is_string($_GET['tracking']) ? $_GET['tracking'] : '',
        'article_id' => isset($_GET['article_id']) && is_numeric($_GET['article_id']) ? (int) $_GET['article_id'] : 0,
        'rule_id' => isset($_GET['rule_id']) && is_numeric($_GET['rule_id']) ? (int) $_GET['rule_id'] : 0,
        'uuid' => isset($_GET['uuid']) && is_string($_GET['uuid']) ? $_GET['uuid'] : '',
        'customer' => isset($_GET['customer']) && is_string($_GET['customer']) ? $_GET['customer'] : '',
        'min_balance' => isset($_GET['min_balance']) && is_string($_GET['min_balance']) ? $_GET['min_balance'] : '',
        'max_balance' => isset($_GET['max_balance']) && is_string($_GET['max_balance']) ? $_GET['max_balance'] : ''
    );
} elseif ($method == "POST") {
    $data = json_decode(file_get_contents("php://input"), true);
}
if (!is_array($data)) {
    echo json_encode([
        'status' => false,
        'msg' => "Data invalid",
        'obj' => []
    ]);
    return;
}

$data = sanitize_recursive($data);

$authorization = (string) (headerValue($headers, 'Authorization') ?? '');
$tokencheck = preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $authorization, $bearerMatch) ? $bearerMatch[1] : '';
// Pre-auth read of the action (no behavior change: pure read). The public
// browser-guest path only engages when the feature is on, the method is GET,
// NO bearer token is presented, and the action is allow-listed.
$preAction = is_scalar($data['actions'] ?? null) ? (string) $data['actions'] : '';
$browserLoginEnabled = ((string) ($setting['browser_login_enabled'] ?? '0')) === '1';
$guestUser = ['id' => '0', 'agent' => 'f', 'pricediscount' => '0', 'terms_accepted' => '0', 'limit_usertest' => '0'];
$isPublicRequest = $browserLoginEnabled && $method === 'GET' && $tokencheck === '' && in_array($preAction, MINIAPP_PUBLIC_ACTIONS, true);

if (!$isPublicRequest) {
if ($tokencheck === '') {
    http_response_code(403);
    echo json_encode([
        'status' => false,
        'msg' => "Token invalid",
    ]);
    return;
}

// Authenticate before touching anything else: the session token, not the
// client-supplied user_id, decides whose account this request acts on.
$usercheck = select('user', "*", "token", $tokencheck, "select");
if (!$usercheck || !is_string($usercheck['token']) || !hash_equals($usercheck['token'], $tokencheck)) {
    http_response_code(403);
    echo json_encode([
        'status' => false,
        'msg' => "Token invalid",
    ]);
    return;
}
// Fail closed on NULL/0 expiry: issuance (issue_miniapp_token in
// api/login_widget.php) always sets a future token_expires_at and only
// reuses a token whose expiry is still in the future, so a NULL/0 expiry
// can only be a pre-migration legacy token. Reject it here; the client
// re-authenticates via Telegram initData (api/verify.php) or the OIDC
// widget flow, both of which rotate NULL-expiry tokens to a fresh
// token with an expiry.
$tokenExpiresAt = (int) ($usercheck['token_expires_at'] ?? 0);
if ($tokenExpiresAt <= time()) {
    http_response_code(403);
    echo json_encode([
        'status' => false,
        'msg' => "Token expired",
        'obj' => [],
    ]);
    return;
}
// Authenticated abuse limits: one bucket per user for every action, plus a
// stricter fail-closed bucket for the administrator console. The public guest
// path keeps its own per-IP limit below.
$authLimit = rate_limit_check($pdo, 'miniapp_auth', 'user:' . $usercheck['id'], 300, 60);
if (!$authLimit['allowed']) {
    http_response_code(429);
    header('Retry-After: ' . (int) $authLimit['retry_after']);
    echo json_encode(['status' => false, 'msg' => 'Too many requests', 'retry_after' => $authLimit['retry_after']]);
    return;
}
if (str_starts_with($preAction, 'admin_')) {
    $adminLimit = rate_limit_check($pdo, 'miniapp_admin', 'user:' . $usercheck['id'], 120, 60, true);
    if (!$adminLimit['allowed']) {
        http_response_code(429);
        header('Retry-After: ' . (int) $adminLimit['retry_after']);
        echo json_encode(['status' => false, 'msg' => 'Too many requests', 'retry_after' => $adminLimit['retry_after']]);
        return;
    }
}
// The caller is authenticated now: load the language for this user instead of
// the pre-auth default. Only supported codes are accepted, and languagechange()
// itself falls back to fa for an unknown or missing language file.
$supportedLanguages = ['fa', 'en', 'ru', 'zh', 'ar'];
$userLang = is_scalar($usercheck['lang'] ?? null) ? (string) $usercheck['lang'] : 'fa';
if (!in_array($userLang, $supportedLanguages, true)) {
    $userLang = 'fa';
}
$textbotlang = languagechange(null, $userLang);
$data['user_id'] = $usercheck['id'];
if ($method !== "GET") {
    if (!miniapp_user_lock($pdo, (string) $usercheck['id'])) {
        http_response_code(429);
        echo json_encode([
            'status' => false,
            'msg' => "Too many requests",
        ]);
        return;
    }
}

if ($usercheck['User_Status'] == "block") {
    http_response_code(402);
    echo json_encode([
        'status' => false,
        'msg' => "user blocked",
    ]);
    return;
}

$errorreport = topicId('errorreport');
$porsantreport = topicId('porsantreport');
$buyreport = topicId('buyreport');
$action = $data['actions'] ?? '';
$auditAction = is_scalar($action) ? (string) $action : '';
$auditUserId = (string) $usercheck['id'];

// One audit row per authenticated action. logApiRequest() strips
// Authorization/token/cookie from the headers it stores. Administrator
// actions are logged at shutdown so the row carries the fresh role snapshot
// and the final HTTP outcome - never a request body or a secret.
if (str_starts_with($auditAction, 'admin_')) {
    // Snapshot the caller's admin rule (if any) with a fresh, cache-disabled
    // read. The request admin-context helper returns null for Seller/support,
    // but the audit row must carry their actual rule so a non-admin attempt
    // stays attributable. No secret is read or logged.
    $auditAdminRow = select('admin', 'rule', 'id_admin', $auditUserId, 'select', ['cache' => false]);
    $auditRole = is_array($auditAdminRow) && isset($auditAdminRow['rule']) ? (string) $auditAdminRow['rule'] : 'none';
    register_shutdown_function(static function () use ($headers, $method, $auditUserId, $auditRole, $auditAction): void {
        $status = http_response_code();
        $status = is_int($status) ? $status : 200;
        try {
            logApiRequest($headers, [
                'method' => $method,
                'user_id' => $auditUserId,
                'admin_rule' => $auditRole,
                'status' => $status,
                'outcome' => $status >= 400 ? 'error' : 'ok',
            ], $auditAction);
        } catch (Throwable $e) {
            error_log('miniapp audit log: ' . $e->getMessage());
        }
    });
} else {
    try {
        logApiRequest($headers, ['method' => $method, 'user_id' => $auditUserId], $auditAction);
    } catch (Throwable $e) {
        error_log('miniapp audit log: ' . $e->getMessage());
    }
}
} else {
// Browser-guest public catalog path: synthetic actor, pre-auth default
// language, no user lock, no blocked check, no audit row. Abuse controls are
// the per-IP guest rate limit and a short public cache TTL.
$usercheck = $guestUser;
$data['user_id'] = '0';
$action = $preAction;
$textbotlang = languagechange(null, 'fa');
$publicLimit = rate_limit_check($pdo, 'miniapp_public_ip', 'ip:' . (api_client_ip() ?: 'unknown'), 120, 60);
if (!$publicLimit['allowed']) {
    http_response_code(429);
    echo json_encode([
        'status' => false,
        'msg' => "Too many requests",
        'retry_after' => $publicLimit['retry_after'],
    ]);
    return;
}
header('Cache-Control: public, max-age=30');
}

/**
 * A panel is usable by a user only when the main bot would show it: active,
 * not hidden for this user/tier, matching the user's agent, and not a
 * manual-sale panel. hide_user is a JSON list that may hold ints or strings.
 */
function mini_panel_visible(array $panel, array $user): bool
{
    if (strtolower(trim((string) ($panel['status'] ?? ''))) !== 'active') {
        return false;
    }
    if ((string) ($panel['type'] ?? '') === 'Manualsale') {
        return false;
    }
    $userAgent = (string) ($user['agent'] ?? 'f');
    $panelAgent = (string) ($panel['agent'] ?? 'all');
    if ($panelAgent !== 'all' && $panelAgent !== $userAgent) {
        return false;
    }
    if (function_exists('panelHiddenForTier') && panelHiddenForTier($panel, $userAgent)) {
        return false;
    }
    $hidden = $panel['hide_user'] ?? null;
    if ($hidden !== null && $hidden !== '') {
        $hiddenUsers = is_array($hidden) ? $hidden : json_decode((string) $hidden, true);
        if (is_array($hiddenUsers)) {
            $userId = (string) ($user['id'] ?? '');
            // Guest catalog (synthetic actor id 0): any panel that is hidden
            // per-user must never leak into the public catalog.
            if ($userId === '0' && $hiddenUsers !== []) {
                return false;
            }
            foreach ($hiddenUsers as $hiddenUser) {
                if (is_scalar($hiddenUser) && (string) $hiddenUser === $userId) {
                    return false;
                }
            }
        }
    }
    return true;
}

/** Request fields may be arrays/objects after json_decode: only accept scalars. */
function mini_scalar_str(array $data, string $key, string $default = ''): string
{
    $value = $data[$key] ?? null;
    return is_scalar($value) ? (string) $value : $default;
}

function mini_scalar_int(array $data, string $key, int $default = 0): int
{
    $value = $data[$key] ?? null;
    return is_scalar($value) ? (int) $value : $default;
}

/**
 * Undo the transport escaping sanitize_recursive() applies to request strings
 * (htmlspecialchars with ENT_QUOTES). Never trims: passwords and secrets may
 * legitimately contain leading/trailing spaces.
 */
function mini_transport_str(array $data, string $key, string $default = ''): string
{
    return htmlspecialchars_decode(mini_scalar_str($data, $key, $default), ENT_QUOTES);
}

/** Invoice status is the fallback source of truth when no panel snapshot is cached. */
function mini_invoice_db_status(array $invoice): string
{
    $status = strtolower(trim((string) ($invoice['Status'] ?? '')));
    return $status !== '' ? $status : 'unknown';
}

function mini_invoices(array $data, string $method): void
{
    global $pdo, $textbotlang, $ManagePanel;

    if ($method !== "GET") {
        echo json_encode([
            'status' => false,
            'msg' => "Method invalid; must be GET",
        ]);
        return;
    }
    $limit = mini_scalar_int($data, 'limit', 10);
    if ($limit < 1) {
        $limit = 10;
    }
    if ($limit > 10)
        $limit = 10;
    $page = mini_scalar_int($data, 'page', 1);
    if ($page < 1) {
        $page = 1;
    }
    $user_id = $data['user_id'];
    $username = mini_scalar_str($data, 'q');
    $offset = ($page - 1) * $limit;
    if ($username !== '') {
        $querywhere = " AND username LIKE :username";
    } else {
        $querywhere = "";
    }
    $countStmt = $pdo->prepare("SELECT COUNT(*) as total FROM invoice WHERE id_user = :user_id AND (status = 'active' OR status = 'end_of_time'  OR status = 'end_of_volume' OR status = 'sendedwarn' OR Status = 'send_on_hold') $querywhere");
    $countStmt->bindValue(':user_id', $user_id);
    if ($username !== '') {
        $username = "%$username%";
        $countStmt->bindValue(':username', $username, PDO::PARAM_STR);
    }
    $countStmt->execute();
    $totalItems = $countStmt->fetchColumn();
    $totalPages = ceil($totalItems / $limit);
    $stmt = $pdo->prepare("SELECT id_invoice,username,note,name_product,Service_location,Status FROM invoice WHERE id_user = :user_id AND (status = 'active' OR status = 'end_of_time'  OR status = 'end_of_volume' OR status = 'sendedwarn' OR Status = 'send_on_hold') $querywhere  ORDER BY time_sell DESC LIMIT :limit OFFSET :offset ");
    $stmt->bindValue(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    if ($username !== '') {
        $username = "%$username%";
        $stmt->bindValue(':username', $username, PDO::PARAM_STR);
    }
    $stmt->execute();
    $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $datauser = [];
    if (is_array($invoices)) {
        foreach ($invoices as $invoice) {
            $isImported = mini_is_url_import_invoice($invoice);
            $loc = (string) $invoice['Service_location'];
            $u = (string) $invoice['username'];
            $realUsername = null;
            $trafficAvailable = false;
            $unlimitedTraffic = false;
            if ($isImported) {
                // URL imports have no live panel user; read stored metadata only.
                $importedRow = importSubForInvoice($invoice);
                $meta = is_array($importedRow) ? mirzaImportSubExtractMeta($importedRow) : null;
                $hasSnapshot = is_array($meta) && !empty($meta['ok']);
                if (!$hasSnapshot) {
                    $expire = $textbotlang['common']['labels']['unknown'];
                    $status = mini_invoice_db_status($invoice);
                    $realUsername = null;
                    $displayName = null;
                    $trafficAvailable = false;
                    $unlimitedTraffic = false;
                } else {
                    $expireTs = (int) ($meta['expire'] ?? 0);
                    $expire = $expireTs > 0 ? jdate('Y/m/d', $expireTs) : ($textbotlang['common']['labels']['unlimited'] ?? 'unlimited');
                    $status = !empty($meta['status']) ? (string) $meta['status'] : mini_invoice_db_status($invoice);
                    $realUsername = isset($meta['username']) && is_string($meta['username']) && trim($meta['username']) !== '' ? trim($meta['username']) : null;
                    $displayName = isset($meta['display_name']) && is_string($meta['display_name']) && trim($meta['display_name']) !== '' ? trim($meta['display_name']) : null;
                    $trafficAvailable = !empty($meta['traffic_available']);
                    $unlimitedTraffic = !empty($meta['unlimited_traffic']);
                }
            } else {
                // List endpoint: only read the existing cache, never the panel.
                // A live lookup costs 1-5s per row, so on a cold cache we fall
                // back to the invoice status instead. The detail endpoint
                // (mini_service) is where live panel data is fetched for a
                // single service.
                $DataUserOut = panelUserStale($loc, $u);
                $hasSnapshot = is_array($DataUserOut) && ($DataUserOut['status'] ?? '') != "Unsuccessful";
                if (!$hasSnapshot) {
                    $expire = $textbotlang['common']['labels']['unknown'];
                    $status = mini_invoice_db_status($invoice);
                } else {
                    $expire = $DataUserOut['expire'] ? jdate('Y/m/d', $DataUserOut['expire']) : $textbotlang['common']['labels']['unlimited'];
                    $status = $DataUserOut['status'];
                }
            }
            $productName = trim((string) ($invoice['name_product'] ?? ''));
            if ($productName === '' && $isImported) {
                $productName = $textbotlang['users']['importSub']['importedName'] ?? 'Imported subscription';
            }
            $datauser[] = [
                'id_invoice' => $invoice['id_invoice'],
                'username' => $invoice['username'],
                'status' => $status,
                'expire' => $expire,
                'note' => $invoice['note'],
                'cached' => $hasSnapshot,
                'product_name' => $productName,
                'is_imported' => $isImported,
                'real_username' => $isImported ? ($realUsername ?? null) : null,
                'display_name' => $isImported ? ($displayName ?? null) : null,
                'traffic_available' => $isImported ? $trafficAvailable : null,
                'unlimited_traffic' => $isImported ? $unlimitedTraffic : null,
            ];
        }
    }
    echo json_encode([
        'status' => true,
        'msg' => "Successful",
        'obj' => $datauser,
        'meta' => [
            'currentPage' => $page,
            'totalPages' => $totalPages,
            'totalItems' => $totalItems,
            'limit' => $limit
        ]
    ]);
}

/**
 * Auto-renew state for the mini app service detail, as an explicit
 * allow-list: no panel credentials, tokens or URLs ever reach the client.
 * $userId is part of the contract so callers pass the authenticated user id
 * explicitly; the DTO itself reads only the given invoice/panel/user rows.
 */
function mini_auto_renew_dto(array $invoice, ?array $panel, array $usercheck, string $userId, array $features, array $labels = []): array
{
    global $pdo;
    $spec = json_decode((string) ($invoice['auto_extend_spec'] ?? ''), true);
    $spec = is_array($spec) ? $spec : [];
    $enabled = (string) ($invoice['auto_extend'] ?? '0') === '1';
    $reason = autoExtendUnsupportedReason($invoice, $panel, $labels);
    $reason = in_array($reason, ['unsupported_type', 'extend_off', 'test_service'], true) ? $reason : null;
    $code = trim((string) ($spec['code_product'] ?? ''));
    $isCustomCode = in_array($code, ['customvolume', 'custom_volume'], true);
    // Mode mirrors the cron's resolution order (autoExtendResolveProduct): a
    // resolvable stored product wins, then stored volume/days. When the stored
    // product no longer resolves the cron falls back to volume/days, so the
    // product mode reported here is an approximation for that edge case.
    $agent = (string) ($usercheck['agent'] ?? 'f');
    $panelName = (string) ($panel['name_panel'] ?? '');
    $codeResolves = false;
    if ($code !== '' && !$isCustomCode && $panelName !== '') {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM product WHERE code_product = ? AND (Location = ? OR Location = '/all') AND (agent = ? OR agent = 'all') AND one_buy_status != '1' AND status_product != 'disable'");
        $stmt->execute([$code, $panelName, $agent]);
        $codeResolves = (int) $stmt->fetchColumn() > 0;
    }
    if ($codeResolves) {
        $mode = 'product';
    } elseif (isset($spec['volume'])) {
        $mode = 'volume_days';
    } elseif ($code !== '' && !$isCustomCode) {
        $mode = 'product'; // approximation: the cron may fall back to volume/days
    } else {
        $mode = null;
    }
    return [
        'flag' => ($features['auto_renew'] ?? false) === true,
        'eligible' => $reason === null,
        'reason' => $reason,
        'enabled' => $enabled,
        'mode' => $mode,
        'custom_volume' => autoExtendCustomVolumeService($invoice, $labels),
        'volume_gb' => isset($spec['volume']) ? (int) $spec['volume'] : null,
        'days' => isset($spec['days']) ? (int) $spec['days'] : null,
        'product_id' => isset($spec['code_product']) ? (string) $spec['code_product'] : null,
        'product_name' => isset($spec['name_product']) ? (string) $spec['name_product'] : null,
        'price' => isset($spec['price']) ? (int) $spec['price'] : null,
        'renew_at_any_price' => !isset($spec['price_lock']) || (int) $spec['price_lock'] === 1,
        'retries' => autoExtendRetryLimit($invoice),
        'attempts' => (int) ($invoice['auto_extend_attempts'] ?? 0),
        'last_attempt_at' => (int) ($invoice['auto_extend_last_attempt'] ?? 0),
        'max_retries' => AUTOEXTEND_MAX_RETRIES,
        'default_retries' => AUTOEXTEND_DEFAULT_RETRIES,
    ];
}

function mini_service(array $data, string $method): void
{
    global $pdo, $textbotlang, $ManagePanel, $usercheck;

    if ($method !== "GET") {
        echo json_encode([
            'status' => false,
            'msg' => "Method invalid; must be GET",
        ]);
        return;
    }
    $user_id = $data['user_id'];
    $features = mini_feature_values();
    $username = mini_scalar_str($data, 'username');
    $stmt = $pdo->prepare("SELECT * FROM invoice WHERE id_user = :user_id AND (status = 'active' OR status = 'end_of_time'  OR status = 'end_of_volume' OR status = 'sendedwarn' OR Status = 'send_on_hold') AND username = :username");
    $stmt->bindValue(':user_id', $user_id, PDO::PARAM_INT);
    $stmt->bindValue(':username', $username, PDO::PARAM_STR);
    $stmt->execute();
    $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($invoice) {
        $importedRow = importSubForInvoice($invoice);
        if (is_array($importedRow)) {
            $importedName = trim((string) ($invoice['name_product'] ?? ''));
            if ($importedName === '') {
                $importedName = $textbotlang['users']['importSub']['importedName'] ?? 'Imported subscription';
            }
            $importedLink = trim((string) ($importedRow['value'] ?? ''));
            $config = [];
            if ($importedLink !== '') {
                $config[] = [
                    'type' => "link",
                    'value' => $importedLink
                ];
            }
            $autoRenewPanel = [
                'name_panel' => '',
                'type' => 'imported',
                'status_extend' => 'off_extend',
            ];

            // Resolve/refresh stored metadata (short TTL), never crash on failure.
            $meta = mirzaImportSubExtractMeta($importedRow);
            $staleMeta = $meta;
            $rowId = (int) ($importedRow['id'] ?? 0);
            if (mirzaImportSubMetadataStale($meta)) {
                $fresh = null;
                try {
                    $fresh = mirzaFetchSubscriptionMetadata($importedLink);
                } catch (Throwable $e) {
                    $fresh = null;
                }
                if (is_array($fresh)) {
                    $freshHasData = !empty($fresh['traffic_available']) || !empty($fresh['username'])
                        || (isset($fresh['display_name']) && is_string($fresh['display_name']) && trim($fresh['display_name']) !== '');
                    $staleHasDisplayName = is_array($staleMeta) && isset($staleMeta['display_name']) && is_string($staleMeta['display_name']) && trim($staleMeta['display_name']) !== '';
                    $staleHasUsername = is_array($staleMeta) && isset($staleMeta['username']) && is_string($staleMeta['username']) && trim($staleMeta['username']) !== '';
                    // Preserve previously resolved identity fields when fresh fetch lacks them.
                    if (is_array($staleMeta)) {
                        if ((!isset($fresh['username']) || !is_string($fresh['username']) || trim($fresh['username']) === '') && $staleHasUsername) {
                            $fresh['username'] = $staleMeta['username'];
                        }
                        if ((!isset($fresh['display_name']) || !is_string($fresh['display_name']) || trim($fresh['display_name']) === '') && $staleHasDisplayName) {
                            $fresh['display_name'] = $staleMeta['display_name'];
                        }
                    }
                    $shouldStore = false;
                    if (!empty($fresh['ok']) && ($freshHasData || $staleMeta === null || $staleHasDisplayName || $staleHasUsername)) {
                        $shouldStore = true;
                    } elseif (empty($fresh['ok']) && $staleMeta === null) {
                        $shouldStore = true; // record safe error info when no stale metadata
                    }
                    if ($shouldStore) {
                        $existingOutput = mirzaImportSubReadOutput($importedRow['output'] ?? null);
                        $merged = mirzaMergeImportSubOutput($existingOutput, $fresh);
                        if ($rowId > 0) {
                            mirzaImportSubUpdateOutput($rowId, $merged);
                        }
                        $meta = $fresh;
                    } else {
                        // Keep stale metadata; do not clobber with empty/failed fetch.
                        $meta = $staleMeta;
                    }
                }
            }

            $hasMeta = is_array($meta) && !empty($meta['ok']);
            $trafficAvailable = $hasMeta && !empty($meta['traffic_available']);
            $unlimitedTraffic = $hasMeta && !empty($meta['unlimited_traffic']);
            $realUsername = $hasMeta && isset($meta['username']) && is_string($meta['username']) ? trim($meta['username']) : null;
            $displayName = $hasMeta && isset($meta['display_name']) && is_string($meta['display_name']) ? trim($meta['display_name']) : null;
            $canRenew = false;

            // Resolve real panel username for XUI URL imports when missing (read-only, cached).
            $resolveMeta = is_array($meta) ? $meta : [];
            $needsResolve = ($realUsername === null || $realUsername === '');
            if ($needsResolve) {
                $resolved = mirzaImportSubCanRenew($invoice, $importedRow, $resolveMeta);
                $canRenew = !empty($resolved['can_renew']);
                if (!empty($resolved['display_name']) && $displayName === null) {
                    $displayName = (string) $resolved['display_name'];
                }
                if (!empty($resolved['username']) && is_string($resolved['username'])) {
                    $realUsername = trim((string) $resolved['username']);
                    // Cache resolved identity in metadata without clobbering traffic fields.
                    $storeMeta = is_array($meta) ? $meta : ['ok' => false, 'fetched_at' => time(), 'error' => 'username_resolved'];
                    $storeMeta['username'] = $realUsername;
                    if (!array_key_exists('display_name', $storeMeta) || ($displayName !== null && $displayName !== '')) {
                        $storeMeta['display_name'] = ($displayName !== null && $displayName !== '') ? $displayName : ($storeMeta['display_name'] ?? null);
                    }
                    if (empty($storeMeta['fetched_at'])) {
                        $storeMeta['fetched_at'] = time();
                    }
                    $existingOutput = mirzaImportSubReadOutput($importedRow['output'] ?? null);
                    $merged = mirzaMergeImportSubOutput($existingOutput, $storeMeta);
                    if ($rowId > 0) {
                        mirzaImportSubUpdateOutput($rowId, $merged);
                    }
                    $meta = $storeMeta;
                    $hasMeta = !empty($meta['ok']) || $realUsername !== null;
                }
            } else {
                $resolved = mirzaImportSubCanRenew($invoice, $importedRow, $resolveMeta);
                $canRenew = !empty($resolved['can_renew']);
                if (!empty($resolved['display_name']) && $displayName === null) {
                    $displayName = (string) $resolved['display_name'];
                }
                // keep resolved username from meta
                $realUsername = $realUsername !== '' ? $realUsername : null;
            }

            if ($trafficAvailable) {
                $totalGb = round(((int) ($meta['data_limit'] ?? 0)) / pow(1024, 3), 2);
                $usedGb = round(((int) ($meta['used_traffic'] ?? 0)) / pow(1024, 3), 2);
                $remainingGb = round(((int) ($meta['remaining_traffic'] ?? 0)) / pow(1024, 3), 2);
            } else {
                $totalGb = 0;
                $usedGb = 0;
                $remainingGb = 0;
            }

            $expireTs = $hasMeta ? (int) ($meta['expire'] ?? 0) : 0;
            if ($expireTs > 0) {
                $expirationDate = jdate('Y/m/d', $expireTs);
            } else {
                $expirationDate = $hasMeta
                    ? ($textbotlang['common']['labels']['unlimited'] ?? 'unlimited')
                    : ($textbotlang['common']['labels']['unknown'] ?? 'unknown');
            }

            if ($hasMeta && !empty($meta['status'])) {
                $importedStatus = (string) $meta['status'];
            } else {
                $importedStatus = mini_invoice_db_status($invoice);
            }

            $lastUpdate = null;
            if ($hasMeta && !empty($meta['fetched_at'])) {
                $lastUpdate = jdate('Y/m/d H:i:s', (int) $meta['fetched_at']);
            }

            echo json_encode([
                'status' => true,
                'msg' => "Successful",
                'obj' => array(
                    'status' => $importedStatus,
                    'username' => $invoice['username'],
                    'real_username' => $realUsername,
                    'display_name' => ($displayName !== null && $displayName !== '') ? $displayName : null,
                    'id_invoice' => $invoice['id_invoice'],
                    'product_name' => $importedName,
                    'total_traffic_gb' => $totalGb,
                    'used_traffic_gb' => $usedGb,
                    'remaining_traffic_gb' => $remainingGb,
                    'expiration_time' => $expirationDate,
                    'last_subscription_update' => $lastUpdate,
                    'online_at' => $textbotlang['common']['labels']['unknown'],
                    'panel_id' => '',
                    'pending_remove_request' => false,
                    'is_imported' => true,
                    'can_renew' => $canRenew,
                    'traffic_available' => $trafficAvailable,
                    'unlimited_traffic' => $unlimitedTraffic,
                    'cached' => $hasMeta,
                    'auto_renew' => mini_auto_renew_dto($invoice, $autoRenewPanel, $usercheck, (string) $data['user_id'], $features, $textbotlang),
                    'service_output' => $config
                ),
            ]);
            return;
        }
        $panel = select("marzban_panel", "*", "name_panel", $invoice['Service_location'], "select");
        if (!$panel) {
            http_response_code(404);
            echo json_encode([
                'status' => false,
                'msg' => "Panel Not Found",
                'obj' => []
            ]);
            return;
        }
        $DataUserOut = panelUserCached($invoice['Service_location'], $invoice['username'], 20);
        if (!is_array($DataUserOut) || !array_key_exists('data_limit', $DataUserOut) || !array_key_exists('used_traffic', $DataUserOut)) {
            http_response_code(502);
            echo json_encode([
                'status' => false,
                'msg' => isset($DataUserOut['msg']) ? $DataUserOut['msg'] : "Service data unavailable",
                'obj' => []
            ]);
            return;
        }
        $data_limit_bytes = is_numeric($DataUserOut['data_limit']) ? (float) $DataUserOut['data_limit'] : 0;
        $used_traffic_bytes = is_numeric($DataUserOut['used_traffic']) ? (float) $DataUserOut['used_traffic'] : 0;
        $remaining_traffic_bytes = max($data_limit_bytes - $used_traffic_bytes, 0);
        $data_limit = $data_limit_bytes / pow(1024, 3);
        $used_Traffic = $used_traffic_bytes / pow(1024, 3);
        $remaining_traffic = $remaining_traffic_bytes / pow(1024, 3);
        $config = [];
        if (in_array($panel['type'], ['marzban', 'marzneshin', 'x-ui_single', 'hiddify'])) {
            if ($panel['sublink'] == "onsublink" && !empty($DataUserOut['subscription_url'])) {
                $config[] = [
                    'type' => "link",
                    'value' => $DataUserOut['subscription_url']
                ];
            }
            if ($panel['config'] == "onconfig" && !empty($DataUserOut['links'])) {
                $config[] = [
                    'type' => "config",
                    'value' => $DataUserOut['links']
                ];
            }
        } elseif ($panel['type'] == "WGDashboard") {
            $config[] = [
                'type' => "file",
                'value' => $DataUserOut['subscription_url'] ?? '',
                'filename' => $panel['inboundid'] . "_" . $invoice['id_user'] . "_" . $invoice['id_invoice'] . ".config"
            ];
        } elseif (in_array($panel['type'], ['mikrotik', 'ibsng'])) {
            $config[] = [
                'type' => "password",
                'value' => $DataUserOut['password'] ?? ''
            ];
        }
        if (isset($DataUserOut['sub_updated_at']) && $DataUserOut['sub_updated_at'] !== null) {
            $sub_updated = $DataUserOut['sub_updated_at'];
            $dateTime = new DateTime($sub_updated, new DateTimeZone('UTC'));
            $dateTime->setTimezone(new DateTimeZone('Asia/Tehran'));
            $lastupdate = jdate('Y/m/d H:i:s', $dateTime->getTimestamp());
        } else {
            $lastupdate = null;
        }
        if (($DataUserOut['online_at'] ?? null) == "online") {
            $lastonline = $textbotlang['common']['connection']['online'];
        } elseif (($DataUserOut['online_at'] ?? null) == "offline") {
            $lastonline = $textbotlang['common']['connection']['offline'];
        } else {
            if (isset($DataUserOut['online_at']) && $DataUserOut['online_at'] !== null) {
                $dateString = $DataUserOut['online_at'];
                $date = new DateTime($dateString, new DateTimeZone('UTC'));
                $date->setTimezone(new DateTimeZone('Asia/Tehran'));
                $lastonline = jdate('Y/m/d H:i:s', $date->getTimestamp());
            } else {
                $lastonline = $textbotlang['common']['connection']['notConnected'];
            }
        }
        $expireTimestamp = isset($DataUserOut['expire']) && is_numeric($DataUserOut['expire']) ? (int) $DataUserOut['expire'] : 0;
        $expirationDate = $expireTimestamp ? jdate('Y/m/d', $expireTimestamp) : $textbotlang['common']['labels']['unlimited'];
        $pendingRemoveRequest = livePendingCancelRequestCount($pdo, (string) $invoice['username']);
        $usernameOutput = $DataUserOut['username'] ?? $invoice['username'];
        echo json_encode([
            'status' => true,
            'msg' => "Successful",
            'obj' => array(
                'status' => $DataUserOut['status'],
                'username' => $usernameOutput,
                'id_invoice' => $invoice['id_invoice'],
                'product_name' => $invoice['name_product'],
                'total_traffic_gb' => round($data_limit, 2),
                'used_traffic_gb' => round($used_Traffic, 2),
                'remaining_traffic_gb' => round($remaining_traffic, 2),
                'expiration_time' => $expirationDate,
                'last_subscription_update' => $lastupdate,
                'online_at' => $lastonline,
                'panel_id' => (string) $panel['code_panel'],
                'pending_remove_request' => ($pendingRemoveRequest ?? 0) > 0,
                'is_imported' => false,
                'auto_renew' => mini_auto_renew_dto($invoice, $panel, $usercheck, (string) $data['user_id'], $features, $textbotlang),
                'service_output' => $config
            ),
        ]);
    } else {
        http_response_code(404);
        echo json_encode([
            'status' => false,
            'msg' => "Service Not  Found",
            'obj' => []
        ]);
    }
}

function mini_user_info(array $data, string $method): void
{
    global $pdo, $textbotlang, $usercheck;

    if ($method !== "GET") {
        echo json_encode([
            'status' => false,
            'msg' => "Method invalid; must be GET",
        ]);
        return;
    }
    $user_info = $usercheck;
    if ($user_info) {
        if ($user_info['codeInvitation'] == null) {
            $randomString = bin2hex(random_bytes(4));
            update("user", "codeInvitation", $randomString, "id", $user_info['id']);
            $user_info['codeInvitation'] = $randomString;
        }
        if ($user_info['number'] == "none") {
            $numberphone = $textbotlang['common']['labels']['receiptNotSent'];
        } else {
            $numberphone = $user_info['number'];
        }
        if ($user_info['number'] == "confrim number by admin") {
            $numberphone = $textbotlang['common']['labels']['confirmedByAdmin'];
        }
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM invoice WHERE id_user = :id_user AND name_product != :name_product AND (status = 'active' OR status = 'end_of_time'  OR status = 'end_of_volume' OR status = 'sendedwarn' OR Status = 'send_on_hold')");
        $stmt->bindValue(':name_product', $textbotlang['common']['labels']['testServiceName'], PDO::PARAM_STR);
        $stmt->bindValue(':id_user', $user_info['id'], PDO::PARAM_INT);
        $stmt->execute();
        $countorder = (int) $stmt->fetchColumn();
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM Payment_report WHERE id_user = :from_id AND payment_Status = 'paid'");
        $stmt->execute([
            ':from_id' => $user_info['id']
        ]);
        $countpayment = (int) $stmt->fetchColumn();
        $groupuser = [
            'f' => $textbotlang['common']['roles']['normal'],
            'n' => $textbotlang['common']['roles']['agent'],
            'n2' => $textbotlang['common']['roles']['advancedAgent'],
        ][$user_info['agent']];
        $userjoin = jdate('Y/m/d', $user_info['register']);
        $adminRow = select('admin', '*', 'id_admin', (string) $user_info['id'], 'select', ['cache' => false]);
        $isAdmin = is_array($adminRow) && (string) ($adminRow['rule'] ?? '') === 'administrator';
        $adminRule = is_array($adminRow) ? (string) ($adminRow['rule'] ?? '') : null;
        echo json_encode([
            'status' => true,
            'msg' => "Successful",
            'obj' => [
                'codeInvitation' => $user_info['codeInvitation'],
                'balance' => $user_info['Balance'],
                'phone' => $numberphone,
                'count_order' => $countorder,
                'count_payment' => $countpayment,
                'group_type' => $groupuser,
                'agent' => $user_info['agent'],
                'is_agent' => in_array((string) $user_info['agent'], ['n', 'n2'], true),
                'is_admin' => $isAdmin,
                'admin_rule' => $adminRule,
                'time_join' => $userjoin,
                'affiliatescount' => $user_info['affiliatescount']

            ]
        ]);
    } else {
        http_response_code(404);
        echo json_encode([
            'status' => false,
            'msg' => "User Not  Found",
        ]);
    }
}

function mini_countries(array $data, string $method): void
{
    global $pdo, $setting, $textbotlang, $usercheck;

    if ($method !== "GET") {
        echo json_encode([
            'status' => false,
            'msg' => "Method invalid; must be GET",
        ]);
        return;
    }
    $user_info = $usercheck;
    if ($user_info) {
        $stmt = $pdo->prepare("SELECT * FROM marzban_panel WHERE status = 'active' AND (agent = :agent OR agent = 'all') AND type != 'Manualsale' ORDER BY display_order, id");
        $stmt->bindParam(':agent', $user_info['agent']);
        $stmt->execute();
        $panel_list = [];
        $setting = select("setting", "*", null, null, "select");
        ;
        $is_note = false;
        if ($setting['statusnamecustom'] == 'onnamecustom')
            $is_note = true;
        if ($setting['statusnoteforf'] == "0" && $user_info['agent'] == "f")
            $is_note = false;
        while ($result = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (in_array(usernameMethodKey($result['MethodUsername']), ['customUsername', 'customUsernameRandom'], true)) {
                $is_username = true;
            } else {
                $is_username = false;
            }
            $statuscustomvolume = panelAgentValue($result['customvolume'], $user_info['agent']);
            if (intval($statuscustomvolume) == 1 && $result['type'] != "Manualsale") {
                $is_custom = true;
            } else {
                $is_custom = false;
            }
            if (!mini_panel_visible($result, $user_info))
                continue;
            $panel_list[] = [
                'id' => $result['code_panel'],
                'name' => $result['name_panel'],
                'is_custom' => $is_custom,
                'is_username' => $is_username,
                'is_note' => $is_note
            ];
        }
        echo json_encode([
            'status' => true,
            'msg' => "Successful",
            'obj' => $panel_list
        ]);
    } else {
        http_response_code(404);
        echo json_encode([
            'status' => false,
            'msg' => "User Not  Found",
        ]);
    }
}

function mini_categories(array $data, string $method): void
{
    global $pdo, $setting, $usercheck;

    if ($method !== "GET") {
        echo json_encode([
            'status' => false,
            'msg' => "Method invalid; must be GET",
        ]);
        return;
    }
    $user_info = $usercheck;
    if ($user_info) {
        $setting = select("setting", "*", null, null, "select");
        if ($setting['statuscategorygenral'] == "offcategorys") {
            echo json_encode(array(
                'status' => true,
                'msg' => "Successful",
                'obj' => []
            ));
            return;
        }
        $stmt = $pdo->prepare("SELECT * FROM category ORDER BY display_order, id");
        $stmt->execute();
        $panel = select("marzban_panel", "*", "code_panel", mini_scalar_str($data, 'id_panel'), "select");
        if (empty($panel) || !mini_panel_visible($panel, $user_info)) {
            echo json_encode(array(
                'status' => false,
                'msg' => "panel not fonud!(invalid id_panel)"
            ));
            return;
        }
        $countStmt = $pdo->prepare("SELECT category AS cat, COUNT(*) AS c FROM product WHERE (Location = :location OR Location = '/all') AND agent = :agent AND status_product != 'disable' GROUP BY category");
        $countStmt->bindParam(':location', $panel['name_panel'], PDO::PARAM_STR);
        $countStmt->bindParam(':agent', $user_info['agent']);
        $countStmt->execute();
        $categoryCounts = [];
        foreach ($countStmt->fetchAll(PDO::FETCH_ASSOC) as $catRow) {
            $categoryKey = mb_strtolower(trim((string) $catRow['cat']), 'UTF-8');
            $categoryCounts[$categoryKey] = ($categoryCounts[$categoryKey] ?? 0) + (int) $catRow['c'];
        }
        $category_list = [];
        while ($result = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (empty($categoryCounts[mb_strtolower(trim((string) $result['remark']), 'UTF-8')]))
                continue;
            $category_list[] = [
                'id' => $result['id'],
                'name' => $result['remark'],
            ];
        }
        echo json_encode([
            'status' => true,
            'msg' => "Successful",
            'obj' => $category_list
        ]);
    } else {
        http_response_code(404);
        echo json_encode([
            'status' => false,
            'msg' => "User Not  Found",
        ]);
    }
}

function mini_time_ranges(array $data, string $method): void
{
    global $pdo, $setting, $textbotlang, $usercheck;

    if ($method !== "GET") {
        echo json_encode([
            'status' => false,
            'msg' => "Method invalid; must be GET",
        ]);
        return;
    }
    $user_info = $usercheck;
    if ($user_info) {
        $setting = select("setting", "*", null, null, "select");
        if ($setting['statuscategory'] == "offcategory") {
            echo json_encode(array(
                'status' => true,
                'msg' => "Successful",
                'obj' => []
            ));
            return;
        }
        $category_time_list = [];
        $panel = select("marzban_panel", "*", "code_panel", mini_scalar_str($data, 'id_panel'), "select");
        if (empty($panel) || !mini_panel_visible($panel, $user_info)) {
            echo json_encode(array(
                'status' => false,
                'msg' => "panel not fonud!(invalid id_panel)"
            ));
            return;
        }
        $stmt = $pdo->prepare("SELECT (Service_time) FROM product WHERE (Location = :name_panel OR Location = '/all') AND  agent = :agent");
        $stmt->bindValue(':agent', $user_info['agent'], PDO::PARAM_STR);
        $stmt->bindValue(':name_panel', $panel['name_panel'], PDO::PARAM_STR);
        $stmt->execute();
        $montheproduct = array_flip(array_flip($stmt->fetchAll(PDO::FETCH_COLUMN)));
        if (in_array("1", $montheproduct)) {
            $category_time_list[] = array(
                'id' => 0,
                'name' => $textbotlang['common']['duration']['1day'],
                'day' => 1
            );
        }
        if (in_array("7", $montheproduct)) {
            $category_time_list[] = array(
                'id' => 0,
                'name' => $textbotlang['common']['duration']['7day'],
                'day' => 7
            );
        }
        if (in_array("31", $montheproduct)) {
            $category_time_list[] = array(
                'id' => 0,
                'name' => $textbotlang['common']['duration']['1'],
                'day' => 31
            );
        }
        if (in_array("30", $montheproduct)) {
            $category_time_list[] = array(
                'id' => 0,
                'name' => $textbotlang['common']['duration']['1'],
                'day' => 30
            );
        }
        if (in_array("61", $montheproduct)) {
            $category_time_list[] = array(
                'id' => 0,
                'name' => $textbotlang['common']['duration']['2'],
                'day' => 61
            );
        }
        if (in_array("60", $montheproduct)) {
            $category_time_list[] = array(
                'id' => 0,
                'name' => $textbotlang['common']['duration']['2'],
                'day' => 60
            );
        }
        if (in_array("91", $montheproduct)) {
            $category_time_list[] = array(
                'id' => 0,
                'name' => $textbotlang['common']['duration']['3'],
                'day' => 91
            );
        }
        if (in_array("90", $montheproduct)) {
            $category_time_list[] = array(
                'id' => 0,
                'name' => $textbotlang['common']['duration']['3'],
                'day' => 90
            );
        }
        if (in_array("121", $montheproduct)) {
            $category_time_list[] = array(
                'id' => 0,
                'name' => $textbotlang['common']['duration']['4'],
                'day' => 121
            );
        }
        if (in_array("120", $montheproduct)) {
            $category_time_list[] = array(
                'id' => 0,
                'name' => $textbotlang['common']['duration']['4'],
                'day' => 120
            );
        }
        if (in_array("181", $montheproduct)) {
            $category_time_list[] = array(
                'id' => 0,
                'name' => $textbotlang['common']['duration']['6'],
                'day' => 181
            );
        }
        if (in_array("180", $montheproduct)) {
            $category_time_list[] = array(
                'id' => 0,
                'name' => $textbotlang['common']['duration']['6'],
                'day' => 180
            );
        }
        if (in_array("365", $montheproduct)) {
            $category_time_list[] = array(
                'id' => 0,
                'name' => $textbotlang['common']['duration']['365'],
                'day' => 365
            );
        }
        if (in_array("0", $montheproduct)) {
            $category_time_list[] = array(
                'id' => 0,
                'name' => $textbotlang['common']['duration']['byVolume'],
                'day' => 0
            );
        }
        echo json_encode([
            'status' => true,
            'msg' => "Successful",
            'obj' => $category_time_list
        ]);
    } else {
        http_response_code(404);
        echo json_encode([
            'status' => false,
            'msg' => "User Not  Found",
        ]);
    }
}

function mini_services(array $data, string $method): void
{
    global $pdo, $usercheck;

    if ($method !== "GET") {
        echo json_encode([
            'status' => false,
            'msg' => "Method invalid; must be GET",
        ]);
        return;
    }
    $product_list = [];
    $user_info = $usercheck;
    if ($user_info) {
        $panel = select("marzban_panel", "*", "code_panel", mini_scalar_str($data, 'id_panel'), "select");
        if (empty($panel) || !mini_panel_visible($panel, $user_info)) {
            echo json_encode(array(
                'status' => false,
                'msg' => "panel not fonud!(invalid id_panel)"
            ));
            return;
        }
        $category_remark = null;
        $category_remarks = "";
        $queryParams = [':loc' => $panel['name_panel'], ':ag' => $user_info['agent']];
        $selected_category_id = is_scalar($data['category_id'] ?? null) ? $data['category_id'] : null;
        $categoryId = mini_scalar_str($data, 'category_id');
        if ($categoryId !== '' && $categoryId !== '0') {
            $category_remark = select("category", "*", "id", $categoryId, "select");
            if (!is_array($category_remark) || !isset($category_remark['remark'])) {
                echo json_encode([
                    'status' => false,
                    'msg' => "category not found!(invalid category_id)",
                ]);
                return;
            }
            $category_remarks = "AND category = :catrem";
            $queryParams[':catrem'] = $category_remark['remark'];
            $selected_category_id = $category_remark['id'];
        }
        $time_range_day = "";
        $timeRangeDay = mini_scalar_int($data, 'time_range_day');
        if ($timeRangeDay !== 0) {
            $time_range_day = "AND Service_time = :trd";
            $queryParams[':trd'] = $timeRangeDay;
        }
        $stmt = $pdo->prepare("SELECT * FROM product WHERE (Location = :loc OR Location = '/all')AND agent= :ag AND status_product != 'disable' $category_remarks $time_range_day ORDER BY display_order, id");
        $stmt->execute($queryParams);
        $product_list = [];
        $countorder = null;
        while ($result = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $hide_panel = json_decode($result['hide_panel'], true);
            if (!is_array($hide_panel)) {
                $hide_panel = [];
            }
            if (in_array($panel['name_panel'], $hide_panel))
                continue;
            if ($result['one_buy_status'] == "1") {
                if ($countorder === null) {
                    $stmts2 = $pdo->prepare("SELECT COUNT(*) FROM invoice WHERE Status != 'Unpaid' AND id_user = :mp4");
                    $stmts2->execute([':mp4' => $user_info['id']]);
                    $countorder = (int) $stmts2->fetchColumn();
                }
                if ($countorder != 0)
                    continue;
            }
            $result['price_product'] = applyGlobalSale($result['price_product']);
            if (intval($user_info['pricediscount']) != 0) {
                $resultper = ($result['price_product'] * $user_info['pricediscount']) / 100;
                $result['price_product'] = $result['price_product'] - $resultper;
            }
            $product_list[] = [
                'id' => $result['code_product'],
                'name' => $result['name_product'],
                'description' => $result['note'],
                'price' => $result['price_product'],
                'traffic_gb' => $result['Volume_constraint'],
                'time_days' => intval($result['Service_time']),
                'category_id' => $selected_category_id,
                'country_id' => $panel['code_panel'],
                'time_range_id' => $result['Service_time']

            ];
        }
        echo json_encode([
            'status' => true,
            'msg' => "Successful",
            'discount_entry' => discountCodeEntryEnabled(),
            'obj' => $product_list
        ]);
    } else {
        http_response_code(404);
        echo json_encode([
            'status' => false,
            'msg' => "User Not  Found",
        ]);
    }
}

function mini_custom_price(array $data, string $method): void
{
    global $usercheck;

    if ($method !== "GET") {
        echo json_encode([
            'status' => false,
            'msg' => "Method invalid; must be GET",
        ]);
        return;
    }
    $user_info = $usercheck;
    if ($user_info) {
        $panel = select("marzban_panel", "*", "code_panel", mini_scalar_str($data, 'id_panel'), "select");
        if (empty($panel) || !mini_panel_visible($panel, $user_info)) {
            echo json_encode(array(
                'status' => false,
                'msg' => "panel not fonud!(invalid id_panel)"
            ));
            return;
        }
        $agentKey = $user_info['agent'];
        $statuscustomvolume = panelAgentValue($panel['customvolume'], $agentKey);
        $mainvolume = panelAgentValue($panel['mainvolume'], $agentKey);
        $maxvolume = panelAgentValue($panel['maxvolume'], $agentKey);
        $maintime = panelAgentValue($panel['maintime'], $agentKey);
        $maxtime = panelAgentValue($panel['maxtime'], $agentKey);
        $traffic_price = panelAgentValue($panel['pricecustomvolume'], $agentKey);
        $time_price = panelAgentValue($panel['pricecustomtime'], $agentKey);
        if (intval($statuscustomvolume) == 1 && $panel['type'] != "Manualsale") {
            $price = applyGlobalSale(($traffic_price * mini_scalar_int($data, 'traffic_gb')) + ($time_price * mini_scalar_int($data, 'time_days')));
        } else {
            $price = false;
        }
        echo json_encode([
            'status' => true,
            'msg' => "Successful",
            'obj' => array(
                'price' => $price,
                'traffic_min' => intval($mainvolume),
                'traffic_max' => intval($maxvolume),
                'time_min' => intval($maintime),
                'time_max' => intval($maxtime)
            )
        ]);
    } else {
        http_response_code(404);
        echo json_encode([
            'status' => false,
            'msg' => "User Not  Found",
        ]);
    }
}

function mini_idempotency_key(array $data): string
{
    $key = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ($data['idempotency_key'] ?? '');
    $key = is_scalar($key) ? trim((string) $key) : '';
    return preg_match('/^[A-Za-z0-9._:-]{8,128}$/', $key) ? $key : '';
}

function mini_idempotency_claim(PDO $pdo, string $userId, string $action, string $key): array
{
    if ($key === '') {
        return ['state' => 'new', 'response' => null];
    }
    $hash = hash('sha256', $userId . '|' . $action . '|' . $key);
    try {
        $stmt = $pdo->prepare("SELECT response FROM idempotency_keys WHERE idem_hash = ? LIMIT 1");
        $stmt->execute([$hash]);
        $stored = $stmt->fetchColumn();
    } catch (Throwable $e) {
        // Table not migrated yet (or a DB hiccup): behave as if no key was sent.
        error_log('idempotency claim: ' . $e->getMessage());
        return ['state' => 'new', 'response' => null];
    }
    return $stored === false ? ['state' => 'new', 'response' => null] : ['state' => 'replay', 'response' => (string) $stored];
}

function mini_idempotency_store(PDO $pdo, string $userId, string $action, string $key, string $response): void
{
    if ($key === '') {
        return;
    }
    $hash = hash('sha256', $userId . '|' . $action . '|' . $key);
    try {
        $stmt = $pdo->prepare("INSERT INTO idempotency_keys (idem_hash, user_id, action, response, created_at) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE response = response");
        $stmt->execute([$hash, $userId, $action, $response, time()]);
        if (random_int(1, 20) === 1) {
            $pdo->prepare("DELETE FROM idempotency_keys WHERE created_at < ?")->execute([time() - 86400]);
        }
    } catch (Throwable $e) {
        error_log('idempotency store: ' . $e->getMessage());
    }
}

/**
 * Validate the optional `discount_code` field of a purchase request.
 * Returns ['ok' => bool, 'code' => string, 'percent' => float,
 * 'error' => string, 'row' => array|null].
 */
function mini_resolve_discount(array $data, array $user, array $panel, string $productCode, array $types): array
{
    $result = ['ok' => true, 'code' => '', 'percent' => 0.0, 'error' => '', 'row' => null];
    $raw = $data['discount_code'] ?? null;
    if (!is_scalar($raw) || trim((string) $raw) === '') {
        return $result;
    }
    if (!discountCodeEntryEnabled()) {
        $result['ok'] = false;
        $result['error'] = 'discount_disabled';
        return $result;
    }
    $code = trim((string) $raw);
    $resolved = resolveDiscountSellCode($code, $productCode, (string) ($panel['code_panel'] ?? ''), (string) ($user['agent'] ?? ''), $types, $user['id']);
    if (!$resolved['ok']) {
        $result['ok'] = false;
        $result['error'] = (string) $resolved['error'];
        $result['row'] = $resolved['row'];
        return $result;
    }
    $result['code'] = $code;
    $result['percent'] = (float) $resolved['row']['price'];
    $result['row'] = $resolved['row'];

    return $result;
}

function mini_discount_error_message(array $discount): string
{
    global $textbotlang;
    if (($discount['error'] ?? '') === 'discount_disabled') {
        return (string) ($textbotlang['users']['Discount']['discountEntryDisabled'] ?? 'Discount code entry is disabled.');
    }

    return discountSellErrorText($discount['error'] ?? '', $discount['row'] ?? null, $textbotlang);
}

function mini_purchase(array $data, string $method): void
{
    global $pdo, $setting, $textbotlang, $ManagePanel, $errorreport, $porsantreport, $buyreport, $usercheck, $usernamebot;

    if ($method !== "POST") {
        echo json_encode([
            'status' => false,
            'msg' => "Method invalid; must be POST",
        ]);
        return;
    }
    $idemKey = mini_idempotency_key($data);
    $idem = mini_idempotency_claim($pdo, (string) $data['user_id'], 'purchase', $idemKey);
    if ($idem['state'] === 'replay') {
        // Only successful purchases are stored, so a replay is always a 200.
        // A repeated card checkout re-arms the receipt step when the stored
        // order is still pending and no receipt was submitted yet; a paid or
        // settled order is never re-armed.
        $replayed = json_decode((string) $idem['response'], true);
        $replayedOrderId = is_array($replayed) ? trim((string) ($replayed['obj']['order_id'] ?? '')) : '';
        if ($replayedOrderId !== '') {
            try {
                $stmtReplay = $pdo->prepare("SELECT p.id_order FROM Payment_report p
                    INNER JOIN invoice i ON i.id_payment = p.id_order
                    WHERE p.id_order = ? AND p.id_user = ?
                      AND p.Payment_Method IN ('cart to cart', 'arze digital offline')
                      AND LOWER(COALESCE(p.payment_Status, '')) = 'unpaid'
                      AND (p.refunded_at IS NULL OR p.refunded_at = '')
                      AND LOWER(COALESCE(i.Status, '')) = 'unpaid'
                    LIMIT 1");
                $stmtReplay->execute([$replayedOrderId, (string) $usercheck['id']]);
                if ($stmtReplay->fetchColumn() !== false) {
                    step('cart_to_cart_user', $usercheck['id']);
                    update("user", "Processing_value", $replayedOrderId, "id", $usercheck['id']);
                }
            } catch (Throwable $e) {
                error_log('card replay re-arm failed: ' . $e->getMessage());
            }
        }
        http_response_code(200);
        echo $idem['response'];
        return;
    }
    if (!empty($data['custom_username']) && !preg_match('~(?!_)^[a-z][a-z\d_]{2,32}(?<!_)$~i', (string) $data['custom_username'])) {
        http_response_code(400);
        echo json_encode(array(
            'status' => false,
            'msg' => strip_tags($textbotlang['users']['invalidusername'])
        ));
        return;
    }
    $panel = select("marzban_panel", "*", "code_panel", mini_scalar_str($data, 'country_id'), "select");
    if (empty($panel)) {
        http_response_code(500);
        echo json_encode(array(
            'status' => false,
            'msg' => $textbotlang['users']['sell']['panelMissing']
        ));
        return;
    }
    if (!mini_panel_visible($panel, $usercheck)) {
        http_response_code(500);
        echo json_encode(array(
            'status' => false,
            'msg' => $textbotlang['users']['sell']['panelInactive']
        ));
        return;
    }
    if (is_numeric($panel['limit_panel'])) {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM invoice WHERE Status IN ('active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold') AND Service_location = ?");
        $stmt->execute([$panel['name_panel']]);
        if ((int) $stmt->fetchColumn() >= intval($panel['limit_panel'])) {
            http_response_code(500);
            echo json_encode(array(
                'status' => false,
                'msg' => strip_tags($textbotlang['users']['sell']['panelCapacityFull'])
            ));
            return;
        }
    }
    $user_info = $usercheck;
    if (empty($data['custom_service'])) {
        $product = select("product", "*", "code_product", mini_scalar_str($data, 'service_id'), "select");
        if (!empty($product)) {
            $productLocation = $product['Location'] ?? '';
            $allowedLocation = ($productLocation === $panel['name_panel'] || $productLocation === '/all');
            $hide_panel = json_decode($product['hide_panel'] ?? '', true);
            if (!is_array($hide_panel)) {
                $hide_panel = [];
            }
            $blocked = !$allowedLocation
                || ($product['agent'] ?? null) !== $user_info['agent']
                || ($product['status_product'] ?? '') == "disable"
                || in_array($panel['name_panel'], $hide_panel);
            if (!$blocked && ($product['one_buy_status'] ?? null) == "1") {
                $stmtOneBuy = $pdo->prepare("SELECT COUNT(*) FROM invoice WHERE Status != 'Unpaid' AND id_user = :uid");
                $stmtOneBuy->execute([':uid' => $user_info['id']]);
                if ((int) $stmtOneBuy->fetchColumn() != 0) {
                    $blocked = true;
                }
            }
            if ($blocked) {
                http_response_code(403);
                echo json_encode(array(
                    'status' => false,
                    'msg' => $textbotlang['users']['sell']['productNotFound']
                ));
                return;
            }
        }
    } else {
        $agentKey = $user_info['agent'];
        if (intval(panelAgentValue($panel['customvolume'], $agentKey)) !== 1 || $panel['type'] == "Manualsale") {
            http_response_code(403);
            echo json_encode(array(
                'status' => false,
                'msg' => $textbotlang['users']['sell']['invalidVolumeRestart']
            ));
            return;
        }
        $mainvolume = panelAgentValue($panel['mainvolume'], $agentKey);
        $maxvolume = panelAgentValue($panel['maxvolume'], $agentKey);
        $maintime = panelAgentValue($panel['maintime'], $agentKey);
        $maxtime = panelAgentValue($panel['maxtime'], $agentKey);
        $custompricevalue = panelAgentValue($panel['pricecustomvolume'], $agentKey);
        $customtimevalueprice = panelAgentValue($panel['pricecustomtime'], $agentKey);
        $customsrvice = $data['custom_service'];
        if (!is_array($customsrvice) || !isset($customsrvice['traffic_gb'], $customsrvice['time_days'])
            || !is_numeric($customsrvice['traffic_gb']) || !is_numeric($customsrvice['time_days'])) {
            http_response_code(500);
            echo json_encode(array(
                'status' => false,
                'msg' => $textbotlang['users']['sell']['invalidVolumeRestart']
            ));
            return;
        }
        $product = array(
            'code_product' => "customvolume",
            'name_product' => $textbotlang['users']['customSellVolume']['title'],
            'Volume_constraint' => (int) $customsrvice['traffic_gb'],
            'Service_time' => (int) $customsrvice['time_days'],
            'Location' => $panel['name_panel'],
            'category' => null,
            'price_product' => ((int) $customsrvice['traffic_gb'] * $custompricevalue) + ((int) $customsrvice['time_days'] * $customtimevalueprice)
        );
        if (intval($product['Volume_constraint']) > $maxvolume or intval($product['Volume_constraint']) < $mainvolume) {
            http_response_code(500);
            echo json_encode(array(
                'status' => false,
                'msg' => $textbotlang['users']['sell']['invalidVolumeRestart']
            ));
            return;
        }
        if (intval($product['Service_time']) > $maxtime or intval($product['Service_time']) < $maintime) {
            http_response_code(500);
            echo json_encode(array(
                'status' => false,
                'msg' => $textbotlang['users']['sell']['invalidTimeRestart']
            ));
            return;
        }
        if ($product['price_product'] <= 0) {
            http_response_code(403);
            echo json_encode(array(
                'status' => false,
                'msg' => $textbotlang['users']['sell']['invalidVolumeRestart']
            ));
            return;
        }
    }
    if (empty($product)) {
        http_response_code(500);
        echo json_encode(array(
            'status' => false,
            'msg' => $textbotlang['users']['sell']['productNotFound']
        ));
        return;
    }
    // Hard gates: admin-configured requirements must be satisfied before any
    // balance is debited or anything is created on the panel. Each gate only
    // applies when the admin actually configured it.
    if (trim((string) ($setting['terms_text'] ?? '')) !== '' && (string) ($user_info['terms_accepted'] ?? '') !== '1') {
        echo json_encode(['status' => false, 'msg' => 'terms_required', 'obj' => []]);
        return;
    }
    $requiredChannels = select("channels", "link", null, null, "FETCH_COLUMN");
    if (is_array($requiredChannels) && count($requiredChannels) > 0 && (string) ($user_info['joinchannel'] ?? '') !== 'active') {
        echo json_encode(['status' => false, 'msg' => 'channel_required', 'obj' => []]);
        return;
    }
    $purchaseFeatures = json_decode((string) ($setting['miniapp_features'] ?? ''), true);
    if (is_array($purchaseFeatures) && isset($purchaseFeatures['purchase']) && !$purchaseFeatures['purchase']) {
        echo json_encode(['status' => false, 'msg' => 'feature_disabled', 'obj' => []]);
        return;
    }
    $discount = mini_resolve_discount($data, $user_info, $panel, (string) ($product['code_product'] ?? 'all'), ['all', 'buy']);
    if (!$discount['ok']) {
        http_response_code(400);
        echo json_encode(['status' => false, 'msg' => mini_discount_error_message($discount), 'obj' => []]);
        return;
    }
    $product['price_product'] = applyGlobalSale($product['price_product']);
    if ($discount['percent'] > 0) {
        $product['price_product'] = applyDiscountPercent($product['price_product'], $discount['percent']);
    }
    if (intval($user_info['pricediscount']) != 0) {
        $result = ($product['price_product'] * $user_info['pricediscount']) / 100;
        $product['price_product'] = $product['price_product'] - $result;
        sendmessage($user_info['id'], sprintf($textbotlang['users']['Discount']['discountapplied'], $user_info['pricediscount']), null, 'HTML');
    }
    $price_product = $product['price_product'];

    // Optional card-to-card mode: the full order price is paid by card and the
    // wallet is never touched. Everything above (panel/product checks, gates,
    // discount, pricing) is the same validation as a wallet purchase.
    $isCardPay = $price_product > 0 && mini_scalar_str($data, 'pay_method') === 'card';
    $card = null;
    if ($isCardPay) {
        // Payment rows and invoice amounts are integer Toman. The wallet path
        // keeps its existing values untouched. A positive price that rounds to
        // zero would create an unpayable 0-Toman order, so it is clamped to 1.
        $roundedPrice = (int) round((float) $price_product);
        $price_product = $roundedPrice > 0 ? $roundedPrice : 1;
        // A card order the user cannot pay for would only leave a dangling
        // unpaid invoice and payment row, so refuse before creating anything.
        $stmt = $pdo->prepare("SELECT cardnumber, namecard FROM card_number ORDER BY RAND() LIMIT 1");
        $stmt->execute();
        $card = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($card) || trim((string) ($card['cardnumber'] ?? '')) === '') {
            echo json_encode(['status' => false, 'msg' => 'Card-to-card payment is not available right now', 'obj' => []]);
            return;
        }
        // Drop abandoned unpaid invoices whose payment is already closed; an
        // invoice with a pending Unpaid/waiting payment is preserved.
        cancelPendingGatewayOrders($user_info['id']);
    }

    $charged = false;
    if (!$isCardPay && $price_product > 0) {
        if ($user_info['agent'] == "n2") {
            $min_balance = intval($user_info['maxbuyagent']) != 0 ? -intval($user_info['maxbuyagent']) : PHP_INT_MIN;
            $error_msg = $textbotlang['users']['Balance']['maxpurchasereached'];
        } else {
            $min_balance = 0;
            $error_msg = $textbotlang['users']['Balance']['lessThanPrice'];
        }
        $stmt = $pdo->prepare("UPDATE user SET Balance = Balance - :price WHERE id = :id AND Balance - :price_check >= :min_balance");
        $stmt->execute([':price' => $price_product, ':id' => $user_info['id'], ':price_check' => $price_product, ':min_balance' => $min_balance]);
        if ($stmt->rowCount() === 0) {
            http_response_code(500);
            echo json_encode(array(
                'status' => false,
                'msg' => $error_msg
            ));
            return;
        }
        $charged = true;
    }

    // $randomString becomes invoice.id_invoice, i.e. the /sub/<token>
    // credential: mint 32 hex chars (varchar(200) column) so it cannot
    // be enumerated. It also feeds generateUsername() as before.
    $randomString = bin2hex(random_bytes(16));

    $rolledBack = false;
    $refundOnFailure = function () use ($pdo, $user_info, $price_product, $randomString, &$charged, &$rolledBack) {
        if ($rolledBack) {
            return;
        }
        $rolledBack = true;

        try {
            $stmt = $pdo->prepare("DELETE FROM invoice WHERE id_invoice = :id_invoice");
            $stmt->execute([':id_invoice' => $randomString]);
        } catch (Exception $e) {
            error_log("Failed to roll back invoice {$randomString}: " . $e->getMessage());
        }

        if (!$charged) {
            return;
        }

        try {
            $stmt = $pdo->prepare("UPDATE user SET Balance = Balance + :price WHERE id = :id");
            $stmt->execute([':price' => $price_product, ':id' => $user_info['id']]);
            $charged = false;
        } catch (Exception $e) {
            error_log("Failed to refund user {$user_info['id']}: " . $e->getMessage());
        }
    };

    try {
        $username_ac = generateUsername($user_info['id'], $panel['MethodUsername'], $user_info['username'], $randomString, $data['custom_username'] ?? null, $panel['namecustom'], $user_info['namecustom']);
        $username_ac = strtolower($username_ac);
        $DataUserOut = $ManagePanel->DataUser($panel['name_panel'], $username_ac);
        for ($attempt = 0; $attempt < 3 && (isset($DataUserOut['username']) || rowExists("invoice", "username", $username_ac)); $attempt++) {
            $username_ac = refreshUsernameSuffix($username_ac);
            $DataUserOut = $ManagePanel->DataUser($panel['name_panel'], $username_ac);
        }
        if (isset($DataUserOut['username']) || rowExists("invoice", "username", $username_ac)) {
            $refundOnFailure();
            http_response_code(500);
            echo json_encode(array(
                'status' => false,
                'msg' => $textbotlang['users']['sell']['usernameExists']
            ));
            return;
        }
        $notifctions = json_encode(array(
            'volume' => false,
            'time' => false,
        ));
        $stmt = $pdo->prepare("INSERT IGNORE INTO invoice (id_user, id_invoice, username,time_sell, Service_location, name_product, price_product, Volume, Service_time,Status,note,refral,notifctions) VALUES (?, ?, ?, ?, ?, ?, ?, ?,?,?,?,?,?)");
        // A card order stays unpaid until the admin confirms the receipt;
        // DirectPayment then claims it (`Status = 'unpaid'` -> active) and
        // creates the panel user. The wallet purchase keeps its active row.
        $Status = $isCardPay ? "unpaid" : "active";
        $date = time();
        $custom_note = isset($data['custom_note']) && strlen(strval($data['custom_note'])) > 1 ? $data['custom_note'] : null;
        $stmt->execute([$user_info['id'], $randomString, $username_ac, $date, $panel['name_panel'], $product['name_product'], $price_product, $product['Volume_constraint'], $product['Service_time'], $Status, $custom_note, $user_info['affiliates'], $notifctions]);
        if ($isCardPay) {
            if ($stmt->rowCount() !== 1) {
                // The insert was ignored (id collision): nothing was created,
                // so never run the delete-based rollback here.
                echo json_encode(['status' => false, 'msg' => $textbotlang['users']['sell']['subscriptionError'], 'obj' => []]);
                return;
            }
            // Full price, no wallet debit: create_payment_report (purpose
            // order) links the payment to this invoice and DirectPayment
            // delivers it after the admin confirms the receipt. One prepared
            // statement fills both fields so a half-written row is impossible.
            $stmtCardInvoice = $pdo->prepare("UPDATE invoice SET payable_amount = ?, code_product = ? WHERE id_invoice = ? AND id_user = ?");
            $stmtCardInvoice->execute([(string) $price_product, (string) $product['code_product'], $randomString, (string) $user_info['id']]);
            update("user", "Processing_value_one", $randomString, "id", $user_info['id']);
            $cardUser = $user_info;
            $cardUser['Processing_value_one'] = $randomString;
            $payment = create_payment_report((string) $user_info['id'], (int) $price_product, 'cart to cart', 'get_step_payment_buy', 'order', $cardUser);
            if (!($payment['ok'] ?? false) || empty($payment['id_order'])) {
                update("user", "Processing_value_one", "0", "id", $user_info['id']);
                $refundOnFailure();
                echo json_encode(['status' => false, 'msg' => (string) ($payment['message'] ?? 'Payment failed'), 'obj' => []]);
                return;
            }
            $orderId = (string) $payment['id_order'];
            // Persist the applied code on the payment itself. The user-wide
            // Processing_value_four slot is overwritten by every checkout, so
            // it cannot be trusted to consume exactly this order's code later.
            // An empty string is stored for "no code" (NULL means legacy/wallet).
            // Codes beyond the column size keep the legacy slot behavior rather
            // than being truncated into an unconsumable value; MySQL counts
            // characters, so use mb_strlen when the extension is available.
            $discountCodeLength = function_exists('mb_strlen') ? mb_strlen($discount['code'], 'UTF-8') : strlen($discount['code']);
            if ($discount['code'] === '' || $discountCodeLength <= 64) {
                $stmtCardDiscount = $pdo->prepare("UPDATE Payment_report SET discount_code = ? WHERE id_order = ?");
                $stmtCardDiscount->execute([$discount['code'], $orderId]);
            }
            $botUsername = ltrim(trim((string) $usernamebot), '@');
            $obj = [
                'order_id' => $orderId,
                'invoice_id' => $randomString,
                'card_number' => (string) ($card['cardnumber'] ?? ''),
                'card_name' => (string) ($card['namecard'] ?? ''),
                'amount' => (int) $price_product,
                'receipt_url' => $botUsername !== '' ? 'https://t.me/' . $botUsername : '',
            ];
            // The receipt handler in index.php binds the photo to this order
            // via the user's step and Processing_value, exactly like the bot.
            step('cart_to_cart_user', $user_info['id']);
            update("user", "Processing_value", $orderId, "id", $user_info['id']);
            // Always rewrite the pending discount slot: a leftover "dis_..."
            // from an abandoned flow must not be consumed on this delivery.
            update(
                "user",
                "Processing_value_four",
                $discount['code'] !== '' ? "dis_" . $discount['code'] : "none",
                "id",
                $user_info['id']
            );
            $guideTemplate = trim((string) ($textbotlang['textbot']['cartReceiptGuideOrder'] ?? ''));
            if ($guideTemplate === '') {
                $guideTemplate = trim((string) ($textbotlang['textbot']['cartReceiptGuide'] ?? ''));
            }
            if ($guideTemplate === '') {
                $guideTemplate = trim((string) ($textbotlang['textbot']['cart'] ?? ''));
            }
            if ($guideTemplate !== '') {
                // Card fields are free text: escape them for HTML so a holder
                // name with "&" or "<" cannot break the Telegram message.
                $receiptGuide = strtr($guideTemplate, [
                    '{price}' => number_format($price_product),
                    '{card_number}' => htmlspecialchars($obj['card_number'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                    '{name_card}' => htmlspecialchars($obj['card_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                ]);
                if (($setting['card_protect_content'] ?? '1') == '1') {
                    telegram('sendmessage', [
                        'chat_id' => $user_info['id'],
                        'text' => $receiptGuide,
                        'parse_mode' => 'HTML',
                        'protect_content' => true,
                    ]);
                } else {
                    sendmessage($user_info['id'], $receiptGuide, null, 'HTML');
                }
            }
            $responseJson = json_encode(['status' => true, 'msg' => 'Send the receipt in the bot chat', 'obj' => $obj]);
            if ($responseJson !== false) {
                mini_idempotency_store($pdo, (string) $data['user_id'], 'purchase', $idemKey, $responseJson);
            }
            echo $responseJson;
            return;
        }
        $datetimestep = strtotime("+" . $product['Service_time'] . "days");
        if ($product['Service_time'] == 0) {
            $datetimestep = 0;
        } else {
            $datetimestep = strtotime(date("Y-m-d H:i:s", $datetimestep));
        }
        $datac = array(
            'expire' => $datetimestep,
            'data_limit' => $product['Volume_constraint'] * pow(1024, 3),
            'from_id' => $user_info['id'],
            'username' => $user_info['username'],
            'type' => 'buy'
        );
        $dataoutput = $ManagePanel->createUser($panel['name_panel'], $product['code_product'], $username_ac, $datac);
        if (!is_array($dataoutput) || ($dataoutput['username'] ?? null) == null) {
            $refundOnFailure();

            http_response_code(500);
            echo json_encode(array(
                'status' => false,
                'msg' => $textbotlang['users']['sell']['subscriptionError']
            ));

            $errorDetail = json_encode(is_array($dataoutput) ? ($dataoutput['msg'] ?? null) : null);
            $texterros = sprintf($textbotlang['Admin']['reportgroup']['errorSubscriptionCreateAdmin'], $errorDetail, $user_info['id'], $user_info['username'], $panel['name_panel']);
            sendReport($texterros, $setting['Channel_Report'], $errorreport);
            return;
        }
    } catch (Throwable $e) {
        error_log("Purchase failed for user {$user_info['id']}: " . $e->getMessage());
        $refundOnFailure();

        http_response_code(500);
        echo json_encode(array(
            'status' => false,
            'msg' => $textbotlang['users']['sell']['subscriptionError']
        ));
        return;
    }

    if ($discount['code'] !== '') {
        $discountConsume = consumeDiscountSellCode($discount['code'], $user_info['id']);
        logDiscountConsumeFailure($discountConsume, 'mini purchase', $user_info['id']);
    }
    $config = "";
    $output_config_link = $panel['sublink'] == "onsublink" ? ($dataoutput['subscription_url'] ?? "") : "";
    if ($panel['config'] == "onconfig" && is_array($dataoutput['configs'] ?? null)) {
        foreach ($dataoutput['configs'] as $link) {
            $config .= "\n" . $link;
        }
    }
    $textbotlang['textbot']['afterPay'] = $panel['type'] == "Manualsale" ? $textbotlang['textbot']['manual'] : $textbotlang['textbot']['afterPay'];
    $textbotlang['textbot']['afterPay'] = $panel['type'] == "WGDashboard" ? $textbotlang['textbot']['wgDashboard'] : $textbotlang['textbot']['afterPay'];
    $textbotlang['textbot']['afterPay'] = $panel['type'] == "ibsng" || $panel['type'] == "mikrotik" ? $textbotlang['textbot']['afterPayIbsng'] : $textbotlang['textbot']['afterPay'];
    if (intval($product['Service_time']) == 0)
        $product['Service_time'] = $textbotlang['users']['status']['unlimited'];
    if (intval($product['Volume_constraint']) == 0)
        $product['Volume_constraint'] = $textbotlang['users']['status']['unlimited'];
    $textcreatuser = str_replace('{username}', "<code>{$dataoutput['username']}</code>", $textbotlang['textbot']['afterPay']);
    $textcreatuser = str_replace('{name_service}', $product['name_product'], $textcreatuser);
    $textcreatuser = str_replace('{location}', $panel['name_panel'], $textcreatuser);
    $textcreatuser = str_replace('{day}', $product['Service_time'], $textcreatuser);
    $textcreatuser = str_replace('{volume}', $product['Volume_constraint'], $textcreatuser);
    $textcreatuser = str_replace('{config}', "<code>{$output_config_link}</code>", $textcreatuser);
    $textcreatuser = str_replace('{links}', $config, $textcreatuser);
    $textcreatuser = str_replace('{links2}', $output_config_link, $textcreatuser);
    sendMessageService($panel, $dataoutput['configs'] ?? null, $output_config_link, $user_info['username'], null, $textcreatuser, $randomString, $user_info['id'], __DIR__ . '/../images.jpg', wireguard: $dataoutput['wireguard'] ?? []);
    if (in_array(usernameMethodKey($panel['MethodUsername']), ['customTextSequential', 'usernameSequential', 'numericIdSequential', 'agentCustomTextSequential'], true)) {
        $value = intval($user_info['number_username']) + 1;
        update("user", "number_username", $value, "id", $user_info['id']);
        if (in_array(usernameMethodKey($panel['MethodUsername']), ['customTextSequential', 'agentCustomTextSequential'], true)) {
            $value = intval($setting['numbercount']) + 1;
            update("setting", "numbercount", $value);
        }
    }
    $affiliatescommission = select("affiliates", "*", null, null, "select");
    $marzbanporsant_one_buy = select("affiliates", "*", null, null, "select");
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM invoice WHERE name_product != :name_product AND id_user = :id_user");
    $stmt->bindParam(':id_user', $user_info['id']);
    $stmt->bindParam(':name_product', $textbotlang['common']['labels']['testServiceName']);
    $stmt->execute();
    $countinvoice = (int) $stmt->fetchColumn();
    if ($affiliatescommission['status_commission'] == "oncommission" && ($user_info['affiliates'] != null && intval($user_info['affiliates']) != 0)) {
        if ($marzbanporsant_one_buy['porsant_one_buy'] == "on_buy_porsant") {
            if ($countinvoice == 1) {
                $result = ($product['price_product'] * $setting['affiliatespercentage']) / 100;
                $user_Balance = select("user", "*", "id", $user_info['affiliates'], "select");
                $Balance_prim = $user_Balance['Balance'] + $result;
                if (intval($setting['scorestatus']) == 1) {
                    sendmessage($user_info['affiliates'], $textbotlang['users']['affiliates']['pointsEarned2'], null, 'html');
                    $scorenew = $user_Balance['score'] + 2;
                    update("user", "score", $scorenew, "id", $user_info['affiliates']);
                }
                update("user", "Balance", $Balance_prim, "id", $user_info['affiliates']);
                $result = number_format($result);
                $dateacc = date('Y/m/d H:i:s');
                $textadd = sprintf($textbotlang['users']['affiliates']['commissionPaidMiniapp'], $result);
                $textreportport = sprintf($textbotlang['Admin']['reportgroup']['commissionPaidMiniapp'], $result, $user_info['affiliates'], $user_info['id'], $dateacc);
                if (strlen($setting['Channel_Report']) > 0) {
                    telegram('sendmessage', [
                        'chat_id' => $setting['Channel_Report'],
                        'message_thread_id' => $porsantreport,
                        'text' => $textreportport,
                        'parse_mode' => "HTML"
                    ]);
                }
                sendmessage($user_info['affiliates'], $textadd, null, 'HTML');
            } else {

                $result = ($product['price_product'] * $setting['affiliatespercentage']) / 100;
                $user_Balance = select("user", "*", "id", $user_info['affiliates'], "select");
                $Balance_prim = $user_Balance['Balance'] + $result;
                if (intval($setting['scorestatus']) == 1) {
                    sendmessage($user_info['affiliates'], $textbotlang['users']['affiliates']['pointsEarned2b'], null, 'html');
                    $scorenew = $user_Balance['score'] + 2;
                    update("user", "score", $scorenew, "id", $user_info['affiliates']);
                }
                update("user", "Balance", $Balance_prim, "id", $user_info['affiliates']);
                $result = number_format($result);
                $dateacc = date('Y/m/d H:i:s');
                $textadd = sprintf($textbotlang['users']['affiliates']['commissionPaidMiniapp2'], $result);
                $textreportport = sprintf($textbotlang['Admin']['reportgroup']['commissionPaidMiniapp2'], $result, $user_info['affiliates'], $user_info['id'], $dateacc);
                if (strlen($setting['Channel_Report']) > 0) {
                    telegram('sendmessage', [
                        'chat_id' => $setting['Channel_Report'],
                        'message_thread_id' => $porsantreport,
                        'text' => $textreportport,
                        'parse_mode' => "HTML"
                    ]);
                }
                sendmessage($user_info['affiliates'], $textadd, null, 'HTML');
            }
        }
    }
    if (intval($setting['scorestatus']) == 1) {
        sendmessage($user_info['id'], $textbotlang['users']['affiliates']['pointsEarned1'], null, 'html');
        $scorenew = $user_info['score'] + 1;
        update("user", "score", $scorenew, "id", $user_info['id']);
    }
    $balanceformatsell = number_format(select("user", "Balance", "id", $user_info['id'], "select")['Balance'], 0);
    $textonebuy = "";
    if ($countinvoice == 1) {
        $textonebuy = $textbotlang['common']['labels']['firstPurchase'];
    }
    $balanceformatsellbefore = number_format($user_info['Balance'], 0);
    $Response = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['Admin']['manageUser']['manageUserBtn'], 'callback_data' => 'manageuser_' . $user_info['id']],
            ],
        ]
    ]);
    $timejalali = jdate('Y/m/d H:i:s');
    $text_report = sprintf($textbotlang['Admin']['reportgroup']['accountCreatedMiniapp'], $textonebuy, $user_info['id'], $user_info['username'], $username_ac, $panel['name_panel'], $product['name_product'], $product['Service_time'], $product['Volume_constraint'], $balanceformatsellbefore, $balanceformatsell, $randomString, $user_info['agent'], $user_info['number'], $product['category'], $product['price_product'], $timejalali);
    if (strlen($setting['Channel_Report']) > 0) {
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $buyreport,
            'text' => $text_report,
            'parse_mode' => "HTML",
            'reply_markup' => $Response
        ]);
    }
    // Only the successful outcome is stored, so every other state can retry.
    // Residual risk: a crash between panel/invoice creation and this store
    // leaves no idempotency row, so a retry with the same key could buy again.
    $responseJson = json_encode(array(
        'success' => true,
        "message" => "ok",
        "order_id" => $randomString,
        "service" => array(
            'id' => $randomString,
            "username" => $username_ac,
            "status" => "active",
            "expire" => $datetimestep
        )
    ));
    if ($responseJson !== false) {
        mini_idempotency_store($pdo, (string) $data['user_id'], 'purchase', $idemKey, $responseJson);
    }
    echo $responseJson;
}

function mini_owns_service(string $user_id, string $username): ?array
{
    global $pdo;
    $stmt = $pdo->prepare("SELECT * FROM invoice WHERE id_user = :user_id AND username = :username AND (Status IS NULL OR LOWER(Status) NOT IN ('removebyadmin', 'removebyuser')) ORDER BY time_sell DESC LIMIT 1");
    $stmt->bindValue(':user_id', $user_id, PDO::PARAM_STR);
    $stmt->bindValue(':username', $username, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

/**
 * Extra volume/time offer of one panel, mirroring the main bot's service
 * keyboard: status_extend plus the per-panel extra*_status switch. Prices are
 * role-keyed ({f,n,n2}) and the configured limits are the panel's own
 * maxvolume/maxtime values.
 */
function mini_extra_config(array $panel, string $agent): array
{
    $extendEnabled = (string) ($panel['status_extend'] ?? '') !== 'off_extend';
    $volumeEnabled = $extendEnabled && (string) ($panel['extravol_status'] ?? 'onextravol') !== 'offextravol';
    $timeEnabled = $extendEnabled && (string) ($panel['extratime_status'] ?? 'onextratime') !== 'offextratime';
    $volumePrice = (int) panelAgentValue($panel['priceextravolume'] ?? '', $agent);
    $timePrice = (int) panelAgentValue($panel['priceextratime'] ?? '', $agent);
    $volumeMax = (int) panelAgentValue($panel['maxvolume'] ?? '', $agent);
    $timeMax = (int) panelAgentValue($panel['maxtime'] ?? '', $agent);

    return [
        // A zero price would hand out free volume/time; treat it as disabled.
        'volume' => [
            'enabled' => $volumeEnabled && $volumePrice > 0,
            'unit_price' => max(0, $volumePrice),
            'min' => 1,
            'max' => max(0, $volumeMax),
        ],
        'time' => [
            'enabled' => $timeEnabled && $timePrice > 0,
            'unit_price' => max(0, $timePrice),
            'min' => 1,
            'max' => max(0, $timeMax),
        ],
    ];
}

/** Service states the bot's extra volume/time flows accept. */
function mini_extra_service_state(string $status): bool
{
    return in_array($status, ['active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold'], true);
}

/**
 * Same formula as index.php: role unit price x amount, then each discount in
 * order (global sale, discount code, account discount). The last two
 * arguments are optional so existing 3-argument callers keep their result.
 */
function mini_extra_price(int $unitPrice, int $amount, int $discountPercent, int $salePercent = 0, int $codePercent = 0): int
{
    $price = (float) ($unitPrice * $amount);
    if ($salePercent > 0) {
        // The sale always goes through the shared helper when function.php is
        // loaded; the inline fallback keeps this function evaluable alone.
        if (function_exists('applyGlobalSale')) {
            $price = (float) applyGlobalSale($price);
        } else {
            $salePercent = min($salePercent, 100);
            $price = max(0, $price - ($price * $salePercent) / 100);
        }
    }
    foreach ([$codePercent, $discountPercent] as $percent) {
        $percent = (float) $percent;
        if ($percent <= 0) {
            continue;
        }
        if (function_exists('applyDiscountPercent')) {
            $price = (float) applyDiscountPercent($price, $percent);
        } else {
            // Keep this helper self-contained when it is evaluated in isolation.
            $percent = min($percent, 100);
            $price = max(0, $price - ($price * $percent) / 100);
        }
    }

    return (int) max(0, round($price));
}

/** Post-purchase panel snapshot with the same field names as the service detail. */
function mini_extra_service_summary(string $panelName, string $username, array $invoice, array $fallback = []): array
{
    global $textbotlang;

    $fresh = panelUserCached($panelName, $username, 30, true);
    // A transient lookup failure must not report zeros over a working service:
    // keep the pre-purchase snapshot instead.
    $snapshot = is_array($fresh) && ($fresh['status'] ?? '') !== 'Unsuccessful' ? $fresh : $fallback;
    $dataLimit = is_numeric($snapshot['data_limit'] ?? null) ? (float) $snapshot['data_limit'] : 0;
    $used = is_numeric($snapshot['used_traffic'] ?? null) ? (float) $snapshot['used_traffic'] : 0;
    $expire = is_numeric($snapshot['expire'] ?? null) ? (int) $snapshot['expire'] : 0;

    return [
        'username' => is_scalar($snapshot['username'] ?? null) ? (string) $snapshot['username'] : $username,
        'product_name' => is_scalar($invoice['name_product'] ?? null) ? (string) $invoice['name_product'] : '',
        'status' => is_scalar($snapshot['status'] ?? null) ? (string) $snapshot['status'] : '',
        'total_traffic_gb' => round($dataLimit / pow(1024, 3), 2),
        'used_traffic_gb' => round($used / pow(1024, 3), 2),
        'remaining_traffic_gb' => round(max($dataLimit - $used, 0) / pow(1024, 3), 2),
        'expiration_time' => $expire
            ? jdate('Y/m/d', $expire)
            : (string) ($textbotlang['common']['labels']['unlimited'] ?? ''),
    ];
}

function mini_extra_options(array $data, string $method): void
{
    global $usercheck;

    if ($method !== "GET") {
        echo json_encode(['status' => false, 'msg' => "Method invalid; must be GET", 'obj' => []]);
        return;
    }
    $username = mini_scalar_str($data, 'username');
    if ($username === '') {
        http_response_code(400);
        echo json_encode(['status' => false, 'msg' => "Username invalid", 'obj' => []]);
        return;
    }
    $invoice = mini_owns_service((string) $usercheck['id'], $username);
    if (!$invoice) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => "Service Not Found", 'obj' => []]);
        return;
    }
    if (importSubForInvoice($invoice)) {
        http_response_code(400);
        echo json_encode(['status' => false, 'msg' => "Extra options are not available for imported subscriptions", 'obj' => []]);
        return;
    }
    $panel = select("marzban_panel", "*", "name_panel", $invoice['Service_location'], "select");
    if (!$panel) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => "Panel Not Found", 'obj' => []]);
        return;
    }
    if (!mini_panel_visible($panel, $usercheck)) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => "Panel unavailable", 'obj' => []]);
        return;
    }
    $config = mini_extra_config($panel, (string) $usercheck['agent']);
    // The purchase handler only accepts live states; do not advertise add-ons
    // for a service the bot would refuse (e.g. disabled or unpaid).
    if (!mini_extra_service_state((string) ($invoice['Status'] ?? ''))) {
        $config['volume']['enabled'] = false;
        $config['time']['enabled'] = false;
    }

    echo json_encode([
        'status' => true,
        'msg' => "Successful",
        'obj' => [
            'username' => $username,
            'balance' => (int) ($usercheck['Balance'] ?? 0),
            'discount' => (int) ($usercheck['pricediscount'] ?? 0),
            'sale' => globalSalePercent(),
            'discount_entry' => discountCodeEntryEnabled(),
            'volume' => $config['volume'],
            'time' => $config['time'],
        ],
    ]);
}

function mini_extra_purchase(array $data, string $method): void
{
    global $pdo, $textbotlang, $ManagePanel, $usercheck;

    if ($method !== "POST") {
        echo json_encode(['status' => false, 'msg' => "Method invalid; must be POST", 'obj' => []]);
        return;
    }
    $username = mini_scalar_str($data, 'username');
    $type = mini_scalar_str($data, 'type');
    $amount = mini_scalar_int($data, 'amount');
    if ($username === '') {
        http_response_code(400);
        echo json_encode(['status' => false, 'msg' => "Username invalid", 'obj' => []]);
        return;
    }
    if (!in_array($type, ['volume', 'time'], true)) {
        http_response_code(400);
        echo json_encode(['status' => false, 'msg' => "Type invalid; must be volume or time", 'obj' => []]);
        return;
    }
    if ($amount < 1) {
        http_response_code(400);
        echo json_encode(['status' => false, 'msg' => "Amount invalid", 'obj' => []]);
        return;
    }

    $idemKey = mini_idempotency_key($data);
    $idem = mini_idempotency_claim($pdo, (string) $data['user_id'], 'extra_purchase', $idemKey);
    if ($idem['state'] === 'replay') {
        // Only successful purchases are stored, so a replay is always a 200.
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $invoice = mini_owns_service((string) $usercheck['id'], $username);
    if (!$invoice) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => "Service Not Found", 'obj' => []]);
        return;
    }
    if (importSubForInvoice($invoice)) {
        http_response_code(400);
        echo json_encode(['status' => false, 'msg' => "Extra purchase is not available for imported subscriptions", 'obj' => []]);
        return;
    }
    if (!mini_extra_service_state((string) ($invoice['Status'] ?? ''))) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => "Service is not in a purchasable state", 'obj' => []]);
        return;
    }
    $panelName = (string) $invoice['Service_location'];
    $panel = select("marzban_panel", "*", "name_panel", $panelName, "select");
    if (!$panel) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => "Panel Not Found", 'obj' => []]);
        return;
    }
    if (!mini_panel_visible($panel, $usercheck)) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => "Panel unavailable", 'obj' => []]);
        return;
    }
    $config = mini_extra_config($panel, (string) $usercheck['agent']);
    $offer = $config[$type];
    if (!$offer['enabled']) {
        http_response_code(400);
        echo json_encode(['status' => false, 'msg' => 'extra_unavailable', 'obj' => []]);
        return;
    }
    $max = (int) $offer['max'];
    // The configured panel limit wins; without one keep a sane upper bound.
    if (($max > 0 && $amount > $max) || $amount > 10000) {
        http_response_code(400);
        echo json_encode(['status' => false, 'msg' => 'amount_out_of_range', 'obj' => ['min' => 1, 'max' => $max]]);
        return;
    }

    $discount = mini_resolve_discount($data, $usercheck, $panel, (string) ($invoice['code_product'] ?? 'all'), ['all', 'extend']);
    if (!$discount['ok']) {
        http_response_code(400);
        echo json_encode(['status' => false, 'msg' => mini_discount_error_message($discount), 'obj' => []]);
        return;
    }
    $unitPrice = (int) $offer['unit_price'];
    $price = mini_extra_price($unitPrice, $amount, (int) ($usercheck['pricediscount'] ?? 0), globalSalePercent(), (int) round($discount['percent']));

    // Atomic debit: the UPDATE only succeeds when the balance (or the n2
    // credit line) covers the price, so two requests can never overdraw.
    if (!deductBalance($usercheck, $price)) {
        $balance = (float) ($usercheck['Balance'] ?? 0);
        $agent = (string) ($usercheck['agent'] ?? '');
        $creditLimit = $agent === 'n2' ? (int) ($usercheck['maxbuyagent'] ?? 0) : 0;
        // n2 may overdraw up to maxbuyagent; a zero limit means no cap.
        $shortfall = ($agent === 'n2' && $creditLimit === 0)
            ? 0
            : max(0, $price - ($balance + $creditLimit));
        http_response_code(402);
        echo json_encode([
            'status' => false,
            'msg' => 'insufficient_balance',
            'obj' => ['shortfall' => (int) ceil($shortfall)],
        ]);
        return;
    }

    $panelUser = panelUserCached($panelName, $username, 30);
    if (!is_array($panelUser) || ($panelUser['status'] ?? '') === 'Unsuccessful') {
        addBalance($usercheck['id'], $price);
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'extra_purchase_failed', 'obj' => ['refunded' => true]]);
        return;
    }

    try {
        $extra = $type === 'volume'
            ? $ManagePanel->extra_volume($username, $panel['code_panel'], $amount)
            : $ManagePanel->extra_time($username, $panel['code_panel'], $amount);
    } catch (Throwable $e) {
        error_log("mini extra {$type} failed for {$username}: " . $e->getMessage());
        $extra = ['status' => false, 'msg' => 'operation failed'];
    }
    if (!is_array($extra) || ($extra['status'] ?? false) == false) {
        // The panel change did not happen: give the money back before replying.
        addBalance($usercheck['id'], $price);
        $panelMsg = 'operation failed';
        if (is_array($extra) && isset($extra['msg']) && is_scalar($extra['msg'])) {
            $panelMsg = trim(strip_tags((string) $extra['msg']));
        }
        // Panel errors can echo credentials; redact URLs with userinfo, bearer
        // headers and token-shaped text before it reaches logs or the client.
        $panelMsg = (string) preg_replace('#https?://[^@\s/]+@#i', 'https://[redacted]@', $panelMsg);
        $panelMsg = (string) preg_replace('/\bBearer\s+\S+/i', 'Bearer [redacted]', $panelMsg);
        $panelMsg = (string) preg_replace('/\d{5,}:[A-Za-z0-9_-]{10,}/', '[redacted]', $panelMsg);
        if ($panelMsg === '') {
            $panelMsg = 'operation failed';
        }
        error_log("mini extra {$type} panel failure for {$username}: {$panelMsg}");
        http_response_code(502);
        echo json_encode([
            'status' => false,
            'msg' => 'extra_purchase_failed',
            'obj' => ['refunded' => true, 'reason' => mb_substr($panelMsg, 0, 300)],
        ]);
        return;
    }

    bustPanelDataCache($panelName, $username);
    if ($discount['code'] !== '') {
        $discountConsume = consumeDiscountSellCode($discount['code'], $usercheck['id']);
        logDiscountConsumeFailure($discountConsume, 'mini extra purchase', $usercheck['id']);
    }

    // Persist the purchase exactly like index.php's wallet-paid extra flow.
    $recordValue = $type === 'volume'
        ? json_encode([
            'volume_value' => $amount,
            'priceـper_gig' => $unitPrice,
            'old_volume' => $panelUser['data_limit'] ?? 0,
            'expire_old' => $panelUser['expire'] ?? 0,
        ])
        : json_encode([
            'day' => $amount,
            'priceـper_day' => $unitPrice,
            'old_volume' => $panelUser['data_limit'] ?? 0,
            'expire_old' => $panelUser['expire'] ?? 0,
        ]);
    $recordType = $type === 'volume' ? 'extra_user' : 'extra_time_user';
    $bookkeeping = true;
    try {
        $stmt = $pdo->prepare("INSERT IGNORE INTO service_other (id_user, username, value, type, time, price, output) VALUES (:id_user, :username, :value, :type, :time, :price, :output)");
        $stmt->execute([
            ':id_user' => $usercheck['id'],
            ':username' => $username,
            ':value' => $recordValue,
            ':type' => $recordType,
            ':time' => date('Y/m/d H:i:s'),
            ':price' => $price,
            ':output' => json_encode($extra),
        ]);
        if ($stmt->rowCount() < 1) {
            $bookkeeping = false;
            error_log('mini extra service_other ignored: ' . json_encode($stmt->errorInfo()));
        }
    } catch (Throwable $e) {
        $bookkeeping = false;
        error_log("mini extra service_other insert failed for {$username}: " . $e->getMessage());
    }
    if (!$bookkeeping) {
        // The panel change succeeded and is not refunded; only the paid record
        // is missing, so surface it loudly and in the reply.
        error_log("CRITICAL: mini extra {$type} applied for {$username} (user {$usercheck['id']}) but the service_other record was not written (price {$price})");
    }

    $freshUser = select("user", "*", "id", $usercheck['id'], "select");
    $balance = is_array($freshUser)
        ? (int) ($freshUser['Balance'] ?? 0)
        : (int) $usercheck['Balance'] - $price;
    $responseObj = [
        'type' => $type,
        'amount' => $amount,
        'unit_price' => $unitPrice,
        'price' => $price,
        'balance' => $balance,
        'service' => mini_extra_service_summary($panelName, $username, $invoice, $panelUser),
        'bookkeeping' => $bookkeeping,
    ];
    if (!$bookkeeping) {
        $responseObj['warning'] = 'bookkeeping_failed';
    }
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => $responseObj]);
    if ($responseJson !== false) {
        mini_idempotency_store($pdo, (string) $data['user_id'], 'extra_purchase', $idemKey, $responseJson);
    }
    echo $responseJson;
}

function mini_renew(array $data, string $method): void
{
    global $pdo, $textbotlang, $ManagePanel, $usercheck;

    if ($method !== "POST") {
        echo json_encode(['status' => false, 'msg' => "Method invalid; must be POST", 'obj' => []]);
        return;
    }
    $username = isset($data['username']) && is_string($data['username']) ? trim($data['username']) : '';
    if ($username === '') {
        http_response_code(400);
        echo json_encode(['status' => false, 'msg' => "Username invalid", 'obj' => []]);
        return;
    }
    $productId = '';
    if (isset($data['product_id'])) {
        if (!is_string($data['product_id'])) {
            http_response_code(400);
            echo json_encode(['status' => false, 'msg' => "Product invalid", 'obj' => []]);
            return;
        }
        $productId = trim($data['product_id']);
    }
    $customService = null;
    if (isset($data['custom_service'])) {
        $rawCustom = $data['custom_service'];
        if (!is_array($rawCustom) || !isset($rawCustom['volume_gb'], $rawCustom['time_days'])
            || !is_numeric($rawCustom['volume_gb']) || !is_numeric($rawCustom['time_days'])) {
            http_response_code(400);
            echo json_encode(['status' => false, 'msg' => "Custom service invalid", 'obj' => []]);
            return;
        }
        $customService = [
            'volume_gb' => (int) $rawCustom['volume_gb'],
            'time_days' => (int) $rawCustom['time_days'],
        ];
        if ($customService['volume_gb'] < 0 || $customService['time_days'] < 0) {
            http_response_code(400);
            echo json_encode(['status' => false, 'msg' => "Custom service invalid", 'obj' => []]);
            return;
        }
    }
    if ($productId === '' && $customService === null) {
        http_response_code(400);
        echo json_encode(['status' => false, 'msg' => "Product required", 'obj' => []]);
        return;
    }

    $idemKey = mini_idempotency_key($data);
    $idem = mini_idempotency_claim($pdo, (string) $data['user_id'], 'renew', $idemKey);
    if ($idem['state'] === 'replay') {
        // Only successful renewals are stored, so a replay is always a 200.
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $invoice = mini_owns_service((string) $usercheck['id'], $username);
    if (!$invoice) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => "Service Not Found", 'obj' => []]);
        return;
    }
    if (!in_array((string) ($invoice['Status'] ?? ''), ['active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold'], true)) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => "Service cannot be renewed in its current state", 'obj' => []]);
        return;
    }
    $importedRow = importSubForInvoice($invoice);
    $panelUsername = $username;
    $isImportedRenewal = is_array($importedRow);
    if ($isImportedRenewal) {
        $resolved = mirzaImportSubCanRenew($invoice, $importedRow, mirzaImportSubExtractMeta($importedRow));
        $panelUsername = is_string($resolved['username'] ?? null) ? trim((string) $resolved['username']) : '';
        if ($panelUsername === '' || empty($resolved['can_renew'])) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => "Renewal is not available for imported subscriptions", 'obj' => ['code' => 'imported_unresolved']]);
            return;
        }
        // Cache resolved username for future refreshes.
        $meta = mirzaImportSubExtractMeta($importedRow);
        $meta = is_array($meta) ? $meta : ['ok' => false, 'fetched_at' => time(), 'error' => 'username_resolved'];
        $changed = false;
        if (($meta['username'] ?? null) !== $panelUsername) {
            $meta['username'] = $panelUsername;
            $changed = true;
        }
        if (!empty($resolved['display_name']) && empty($meta['display_name'])) {
            $meta['display_name'] = $resolved['display_name'];
            $changed = true;
        }
        if ($changed) {
            $rowId = (int) ($importedRow['id'] ?? 0);
            $existingOutput = mirzaImportSubReadOutput($importedRow['output'] ?? null);
            $merged = mirzaMergeImportSubOutput($existingOutput, $meta);
            if ($rowId > 0) {
                mirzaImportSubUpdateOutput($rowId, $merged);
            }
        }
    }
    $panelName = (string) $invoice['Service_location'];
    $panel = select("marzban_panel", "*", "name_panel", $panelName, "select");
    if (!$panel) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => "Panel Not Found", 'obj' => []]);
        return;
    }
    if (!mini_panel_visible($panel, $usercheck)) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => "Panel unavailable", 'obj' => []]);
        return;
    }
    if (($panel['status_extend'] ?? '') == "off_extend") {
        http_response_code(400);
        echo json_encode(['status' => false, 'msg' => "Extend is not supported for this service", 'obj' => []]);
        return;
    }

    $agentKey = (string) $usercheck['agent'];
    $product = null;
    if ($customService !== null) {
        if (intval(panelAgentValue($panel['customvolume'], $agentKey)) !== 1) {
            http_response_code(403);
            echo json_encode(['status' => false, 'msg' => $textbotlang['users']['sell']['invalidVolumeRestart'] ?? 'Invalid volume', 'obj' => []]);
            return;
        }
        $mainvolume = panelAgentValue($panel['mainvolume'], $agentKey);
        $maxvolume = panelAgentValue($panel['maxvolume'], $agentKey);
        $maintime = panelAgentValue($panel['maintime'], $agentKey);
        $maxtime = panelAgentValue($panel['maxtime'], $agentKey);
        $customPriceVolume = panelAgentValue($panel['pricecustomvolume'], $agentKey);
        $customPriceTime = panelAgentValue($panel['pricecustomtime'], $agentKey);
        if ($customService['volume_gb'] > intval($maxvolume) || $customService['volume_gb'] < intval($mainvolume)) {
            http_response_code(400);
            echo json_encode(['status' => false, 'msg' => $textbotlang['users']['sell']['invalidVolumeRestart'] ?? 'Invalid volume', 'obj' => []]);
            return;
        }
        if ($customService['time_days'] > intval($maxtime) || $customService['time_days'] < intval($maintime)) {
            http_response_code(400);
            echo json_encode(['status' => false, 'msg' => $textbotlang['users']['sell']['invalidTimeRestart'] ?? 'Invalid time', 'obj' => []]);
            return;
        }
        $price = ($customService['volume_gb'] * $customPriceVolume) + ($customService['time_days'] * $customPriceTime);
        if ($price <= 0) {
            http_response_code(400);
            echo json_encode(['status' => false, 'msg' => $textbotlang['users']['sell']['invalidVolumeRestart'] ?? 'Invalid volume', 'obj' => []]);
            return;
        }
        $product = [
            'code_product' => 'customvolume',
            'name_product' => $textbotlang['users']['customSellVolume']['title'] ?? 'Custom volume',
            'Volume_constraint' => $customService['volume_gb'],
            'Service_time' => $customService['time_days'],
            'price_product' => $price,
            'note' => '',
        ];
    } else {
        $stmt = $pdo->prepare("SELECT * FROM product WHERE (Location = :location OR Location = '/all') AND agent = :agent AND code_product = :code_product AND one_buy_status = '0' AND status_product != 'disable'");
        $stmt->execute([
            ':location' => $panelName,
            ':agent' => $agentKey,
            ':code_product' => $productId,
        ]);
        $product = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    if (!is_array($product)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => $textbotlang['users']['sell']['productNotFound'] ?? 'Product not found', 'obj' => []]);
        return;
    }
    if ($customService === null) {
        $hidePanel = json_decode((string) ($product['hide_panel'] ?? ''), true);
        if (is_array($hidePanel) && in_array($panelName, $hidePanel)) {
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => $textbotlang['users']['sell']['productNotFound'] ?? 'Product not found', 'obj' => []]);
            return;
        }
    }
    $price = applyGlobalSale(max(0, (float) $product['price_product']));
    if (intval($usercheck['pricediscount']) != 0) {
        $price = max(0, $price - ($price * (float) $usercheck['pricediscount']) / 100);
    }

    $panelUser = panelUserCached($panelName, $panelUsername, 30);
    if (!is_array($panelUser) || ($panelUser['status'] ?? '') === 'Unsuccessful') {
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => "Service data unavailable", 'obj' => []]);
        return;
    }

    if (!deductBalance($usercheck, $price)) {
        $shortfall = max(0, $price - (float) ($usercheck['Balance'] ?? 0));
        http_response_code(402);
        echo json_encode([
            'status' => false,
            'msg' => 'insufficient_balance',
            'obj' => ['shortfall' => $shortfall, 'code' => 'insufficient_balance'],
        ]);
        return;
    }

    try {
        $extend = $ManagePanel->extend($panel['Methodextend'] ?? '', $product['Volume_constraint'], $product['Service_time'], $panelUsername, $product['code_product'], $panel['code_panel']);
    } catch (Throwable $e) {
        addBalance($usercheck['id'], $price);
        error_log("mini renew extend failed for {$username} ({$panelUsername}): " . $e->getMessage());
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => "Renewal failed", 'obj' => ['username' => $username, 'refunded' => true]]);
        return;
    }
    if (!is_array($extend) || ($extend['status'] ?? false) == false) {
        addBalance($usercheck['id'], $price);
        $panelMsg = 'operation failed';
        if (is_array($extend) && isset($extend['msg'])) {
            $panelMsg = is_scalar($extend['msg']) ? trim(strip_tags((string) $extend['msg'])) : 'operation failed';
        }
        if ($panelMsg === '') {
            $panelMsg = 'operation failed';
        }
        error_log("mini renew panel failure for {$username} ({$panelUsername}): {$panelMsg}");
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => mb_substr($panelMsg, 0, 300), 'obj' => ['username' => $username, 'refunded' => true]]);
        return;
    }

    bustPanelDataCache($panelName, $panelUsername);
    // Persist the renewed period on the invoice so expiry checks (including
    // mini_service_toggle) see the new period, exactly like the bot extend
    // flows in cronbot/autoextend.php and admin.php. Service_time is finalized
    // below once the live panel expiry is known.
    update("invoice", "Volume", (string) $product['Volume_constraint'], "id_invoice", $invoice['id_invoice']);

    $bookkeeping = true;
    try {
        $stmt = $pdo->prepare("INSERT INTO service_other (id_user, username, value, type, time, price, output, status) VALUES (:id_user, :username, :value, :type, :time, :price, :output, :status)");
        $stmt->execute([
            ':id_user' => $usercheck['id'],
            ':username' => $panelUsername,
            ':value' => json_encode([
                'volumebuy' => $product['Volume_constraint'],
                'Service_time' => $product['Service_time'],
                'oldvolume' => $panelUser['data_limit'] ?? 0,
                'oldtime' => $panelUser['expire'] ?? 0,
                'code_product' => $product['code_product'],
                'invoice_username' => $username,
            ]),
            ':type' => 'extend_user',
            ':time' => date('Y/m/d H:i:s'),
            ':price' => $price,
            ':output' => json_encode($extend),
            ':status' => 'paid',
        ]);
        if ($stmt->rowCount() < 1) {
            $bookkeeping = false;
        }
    } catch (Throwable $e) {
        $bookkeeping = false;
        error_log("mini renew service_other insert failed for {$username}: " . $e->getMessage());
    }
    if (!$bookkeeping) {
        // The extension itself succeeded and is not refunded; only the paid
        // bookkeeping record is missing, so surface it loudly and in the reply.
        error_log("CRITICAL: mini renew extended {$username} ({$panelUsername}) for user {$usercheck['id']} but the paid service_other record was not written (invoice {$invoice['id_invoice']}, price {$price})");
    }
    update("invoice", "Status", "active", "id_invoice", $invoice['id_invoice']);
    resetAutoExtendRetryBudget($invoice['id_invoice'], $invoice);
    if (isset($textbotlang['common']['labels']['testService2']) && ($invoice['name_product'] ?? '') == $textbotlang['common']['labels']['testService2']) {
        update("invoice", "name_product", $product['name_product'], "id_invoice", $invoice['id_invoice']);
        update("invoice", "price_product", $product['price_product'], "id_invoice", $invoice['id_invoice']);
    }

    $fresh = panelUserCached($panelName, $panelUsername, 30, true);
    $expire = 0;
    if (is_array($fresh) && is_numeric($fresh['expire'] ?? null)) {
        $expire = (int) $fresh['expire'];
    } elseif (is_numeric($extend['expire'] ?? null)) {
        $expire = (int) $extend['expire'];
    }

    // Mikrotik derives expiry as time_sell + Service_time*86400, so never store
    // a period shorter than the live panel expiry after the renewal. time_sell
    // is the purchase anchor and must not move.
    $timeSell = (int) ($invoice['time_sell'] ?? 0);
    $serviceTime = (int) $product['Service_time'];
    if ($expire > 0 && $timeSell > 0) {
        $serviceTime = max($serviceTime, (int) ceil(($expire - $timeSell) / 86400));
    }
    update("invoice", "Service_time", (string) $serviceTime, "id_invoice", $invoice['id_invoice']);

    if ($isImportedRenewal && is_array($importedRow)) {
        try {
            $importedLink = trim((string) ($importedRow['value'] ?? ''));
            $freshMeta = $importedLink !== '' ? mirzaFetchSubscriptionMetadata($importedLink) : null;
            $meta = mirzaImportSubExtractMeta($importedRow);
            $meta = is_array($meta) ? $meta : [];
            $rowId = (int) ($importedRow['id'] ?? 0);
            if (is_array($freshMeta) && !empty($freshMeta['ok'])) {
                if ((!isset($freshMeta['username']) || !is_string($freshMeta['username']) || trim($freshMeta['username']) === '') && $panelUsername !== '') {
                    $freshMeta['username'] = $panelUsername;
                }
                if ((!isset($freshMeta['display_name']) || !is_string($freshMeta['display_name']) || trim($freshMeta['display_name']) === '') && !empty($meta['display_name'])) {
                    $freshMeta['display_name'] = $meta['display_name'];
                }
                $existingOutput = mirzaImportSubReadOutput($importedRow['output'] ?? null);
                $merged = mirzaMergeImportSubOutput($existingOutput, $freshMeta);
                if ($rowId > 0) {
                    mirzaImportSubUpdateOutput($rowId, $merged);
                }
            } elseif ($panelUsername !== '') {
                // At least persist resolved username; do not clobber good traffic/expiry on failed fetch.
                $changed = false;
                if (($meta['username'] ?? null) !== $panelUsername) {
                    $meta['username'] = $panelUsername;
                    $changed = true;
                }
                if (!array_key_exists('display_name', $meta)) {
                    $meta['display_name'] = null;
                    $changed = true;
                }
                if ($changed && $rowId > 0) {
                    $existingOutput = mirzaImportSubReadOutput($importedRow['output'] ?? null);
                    $merged = mirzaMergeImportSubOutput($existingOutput, $meta);
                    mirzaImportSubUpdateOutput($rowId, $merged);
                }
            }
        } catch (Throwable $e) {
            error_log('mini renew imported metadata refresh failed');
        }
    }

    $renewObj = ['username' => $username, 'expire' => $expire, 'price' => $price, 'bookkeeping' => $bookkeeping];
    if (!$bookkeeping) {
        $renewObj['warning'] = 'bookkeeping_failed';
    }
    $responseJson = json_encode([
        'status' => true,
        'msg' => 'Renewed',
        'obj' => $renewObj,
    ]);
    if ($responseJson !== false) {
        mini_idempotency_store($pdo, (string) $data['user_id'], 'renew', $idemKey, $responseJson);
    }
    echo $responseJson;
}

/**
 * Shared validator for the auto-renew preview and set actions (spec §B.4
 * steps 3-8 and 10). Performs the ownership and panel lookups itself and
 * returns them so the caller does not repeat them. Policy fields (price lock,
 * retries) are set-only and validated by the caller, so $isSet only records
 * the caller's intent.
 *
 * @param bool $isSet The caller will persist the resolved spec (set) or not (preview).
 * @return array{ok:bool,http:int,msg:string,reason:?string,mode:?string,price:float,spec:array,invoiceId:string,panel:array}
 */
function mini_auto_extend_resolve(array $data, array $usercheck, bool $isSet, array $labels): array
{
    global $pdo;

    $err = static function (int $http, string $msg, ?string $reason = null): array {
        return ['ok' => false, 'http' => $http, 'msg' => $msg, 'reason' => $reason, 'mode' => null, 'price' => 0.0, 'spec' => [], 'invoiceId' => '', 'panel' => []];
    };

    $username = mini_scalar_str($data, 'username');
    $idInvoice = trim(mini_scalar_str($data, 'id_invoice'));
    if ($username === '' || $idInvoice === '') {
        return $err(422, 'invalid');
    }

    $invoice = mini_owns_service((string) $data['user_id'], $username);
    if (!$invoice || (string) $invoice['id_invoice'] !== $idInvoice) {
        return $err(404, 'Service Not Found');
    }

    $norm = strtolower(trim((string) ($invoice['Status'] ?? '')));
    if (!in_array($norm, ['active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold'], true)) {
        return $err(409, 'Service cannot be auto-renewed in its current state');
    }

    $panelName = (string) $invoice['Service_location'];
    $panel = select("marzban_panel", "*", "name_panel", $panelName, "select");
    if (!$panel) {
        return $err(404, 'Panel Not Found');
    }
    if (!mini_panel_visible($panel, $usercheck)) {
        return $err(403, 'Panel unavailable');
    }

    $reason = autoExtendUnsupportedReason($invoice, $panel, $labels);
    if ($reason !== null) {
        return $err($reason === 'panel_missing' ? 404 : 422, $reason === 'panel_missing' ? 'Panel Not Found' : 'auto_renew_unsupported', $reason);
    }

    // Caller context: the agent key prices the panel and scopes the product
    // query, exactly like the cron's $user['agent'].
    $agent = (string) ($usercheck['agent'] ?? 'f');
    // Mode input mapping: the two plan branches resolve to the stored
    // 'product' mode, the custom branch to 'volume_days'.
    $modeInput = strtolower(trim(mini_scalar_str($data, 'mode')));
    $mode = null;
    $spec = [];
    $row = null;
    $volume = 0;
    $days = 0;
    if ($modeInput === 'volume_days') {
        if (!autoExtendCustomVolumeService($invoice, $labels)) {
            return $err(422, 'invalid');
        }
        $volume = mini_scalar_int($data, 'volume_gb');
        $days = mini_scalar_int($data, 'days');
        $mainvolume = (int) panelAgentValue($panel['mainvolume'] ?? '', $agent);
        $maxvolume = (int) panelAgentValue($panel['maxvolume'] ?? '', $agent);
        $maintime = (int) panelAgentValue($panel['maintime'] ?? '', $agent);
        $maxtime = (int) panelAgentValue($panel['maxtime'] ?? '', $agent);
        if ($volume <= 0 || $days <= 0 || $volume < $mainvolume || $volume > $maxvolume || $days < $maintime || $days > $maxtime) {
            return $err(422, 'invalid');
        }
        $spec = ['volume' => $volume, 'days' => $days];
        $mode = 'volume_days';
    } elseif ($modeInput === 'months' || $modeInput === 'product') {
        $productId = mini_scalar_str($data, 'product_id');
        $months = 0;
        if ($modeInput === 'months') {
            // months is a filter only: it is never stored in the spec.
            $months = mini_scalar_int($data, 'months');
            if ($months <= 0 || $productId === '') {
                return $err(422, 'invalid');
            }
        } elseif ($productId === '') {
            return $err(422, 'invalid');
        }
        // The cron's product filters, so the picker, preview and renewal agree.
        $productSql = "SELECT * FROM product WHERE code_product = ? AND (Location = ? OR Location = '/all') AND (agent = ? OR agent = 'all') AND one_buy_status != '1' AND status_product != 'disable'";
        $productArgs = [$productId, $panelName, $agent];
        if ($months > 0) {
            $productSql .= " AND Service_time = ?";
            $productArgs[] = $months;
        }
        $stmt = $pdo->prepare($productSql . " LIMIT 1");
        $stmt->execute($productArgs);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return $err(422, 'invalid');
        }
        $hide = json_decode((string) ($row['hide_panel'] ?? ''), true);
        if (is_array($hide) && in_array($panel['name_panel'], $hide)) {
            return $err(422, 'invalid');
        }
        // One spec shape for both plan branches; storage keys stay the
        // cron's (code/name/volume/days), the preview response maps them.
        $spec = [
            'code_product' => $row['code_product'],
            'name_product' => $row['name_product'],
            'volume' => (int) $row['Volume_constraint'],
            'days' => (int) $row['Service_time'],
        ];
        $mode = 'product';
    } else {
        return $err(422, 'invalid');
    }

    if ($mode === 'product') {
        $price = autoExtendEffectivePrice((float) $row['price_product'], false, $usercheck['pricediscount'] ?? 0);
    } else {
        // The custom-volume helper already applies the global sale.
        $base = autoExtendCustomPriceFromPanel($panel, $agent, $volume, $days);
        if ($base === null) {
            return $err(422, 'invalid');
        }
        $price = autoExtendEffectivePrice($base, true, $usercheck['pricediscount'] ?? 0);
    }
    if ($price <= 0) {
        return $err(422, 'invalid');
    }

    return ['ok' => true, 'http' => 200, 'msg' => 'Successful', 'reason' => null, 'mode' => $mode, 'price' => $price, 'spec' => $spec, 'invoiceId' => (string) $invoice['id_invoice'], 'panel' => $panel];
}

function mini_auto_extend_preview(array $data, string $method): void
{
    global $textbotlang, $usercheck;

    if ($method !== "GET") {
        echo json_encode(['status' => false, 'msg' => "Method invalid; must be GET", 'obj' => []]);
        return;
    }
    $features = mini_feature_values();
    $labels = $textbotlang;
    if (($features['auto_renew'] ?? false) !== true) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'feature_disabled', 'obj' => []]);
        return;
    }
    $resolved = mini_auto_extend_resolve($data, $usercheck, false, $labels);
    if (!$resolved['ok']) {
        http_response_code($resolved['http']);
        echo json_encode(['status' => false, 'msg' => $resolved['msg'], 'obj' => $resolved['reason'] !== null ? ['reason' => $resolved['reason']] : []]);
        return;
    }
    // Response mapping only: storage keeps the cron's keys.
    $spec = $resolved['spec'];
    $specOut = [
        'product_id' => isset($spec['code_product']) ? (string) $spec['code_product'] : null,
        'product_name' => isset($spec['name_product']) ? (string) $spec['name_product'] : null,
        'volume_gb' => isset($spec['volume']) ? (int) $spec['volume'] : null,
        'days' => isset($spec['days']) ? (int) $spec['days'] : null,
    ];
    $balance = (int) ($usercheck['Balance'] ?? 0);
    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'price' => $resolved['price'],
            'balance' => $balance,
            'sufficient' => $balance >= $resolved['price'],
            'mode' => $resolved['mode'],
            'spec' => $specOut,
            'max_retries' => AUTOEXTEND_MAX_RETRIES,
            'default_retries' => AUTOEXTEND_DEFAULT_RETRIES,
        ],
    ]);
}

function mini_auto_extend_set(array $data, string $method): void
{
    global $pdo, $textbotlang, $usercheck;

    if ($method !== "POST") {
        echo json_encode(['status' => false, 'msg' => "Method invalid; must be POST", 'obj' => []]);
        return;
    }
    $userId = (string) $data['user_id'];
    $features = mini_feature_values();
    $labels = $textbotlang;
    $idemKey = mini_idempotency_key($data);
    $idem = mini_idempotency_claim($pdo, $userId, 'auto_extend_set', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }
    if (($features['auto_renew'] ?? false) !== true) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'feature_disabled', 'obj' => []]);
        return;
    }
    $resolved = mini_auto_extend_resolve($data, $usercheck, true, $labels);
    if (!$resolved['ok']) {
        http_response_code($resolved['http']);
        echo json_encode(['status' => false, 'msg' => $resolved['msg'], 'obj' => $resolved['reason'] !== null ? ['reason' => $resolved['reason']] : []]);
        return;
    }
    // Policy fields are set-only (steps 9 and 11).
    $renewAtAnyPrice = $data['renew_at_any_price'] ?? null;
    if (!is_bool($renewAtAnyPrice)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    // sanitize_recursive() stringifies JSON integers, so retries arrives as
    // "0"/"1"/"2" on the normal path: accept those canonical strings (and real
    // ints from internal callers), then normalize to int for the spec.
    $retriesRaw = $data['retries'] ?? null;
    if (is_string($retriesRaw) && ctype_digit($retriesRaw) && in_array($retriesRaw, ['0', '1', '2'], true)) {
        $retries = (int) $retriesRaw;
    } elseif (is_int($retriesRaw) && in_array($retriesRaw, [0, 1, 2], true)) {
        $retries = $retriesRaw;
    } else {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $price = (int) round($resolved['price']);
    saveAutoExtendSpec($resolved['invoiceId'], $resolved['spec'], $price, $renewAtAnyPrice, $retries, (string) $userId);
    $fresh = select("invoice", "*", "id_invoice", $resolved['invoiceId'], "select");
    if (!is_array($fresh) || $fresh === []) {
        // The reservation is written even when the re-read fails: synthesize
        // the saved row so a successful set never reports enabled:false.
        $fallbackSpec = $resolved['spec'];
        $fallbackSpec['price_lock'] = $renewAtAnyPrice ? 1 : 0;
        $fallbackSpec['price'] = $price;
        $fresh = [
            'id_invoice' => $resolved['invoiceId'],
            'auto_extend' => '1',
            'auto_extend_spec' => json_encode($fallbackSpec, JSON_UNESCAPED_UNICODE),
            'auto_extend_retries' => (string) $retries,
            'auto_extend_attempts' => '0',
        ];
    }
    $dto = mini_auto_renew_dto($fresh, $resolved['panel'], $usercheck, $userId, $features, $labels);
    $balance = (int) ($usercheck['Balance'] ?? 0);
    $responseJson = json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'auto_renew' => $dto,
            'price' => $price,
            'balance' => $balance,
            'sufficient' => $balance >= $price,
        ],
    ]);
    if ($responseJson !== false) {
        mini_idempotency_store($pdo, $userId, 'auto_extend_set', $idemKey, $responseJson);
    }
    echo $responseJson;
}

function mini_auto_extend_off(array $data, string $method): void
{
    global $pdo, $textbotlang, $usercheck;

    if ($method !== "POST") {
        echo json_encode(['status' => false, 'msg' => "Method invalid; must be POST", 'obj' => []]);
        return;
    }
    $userId = (string) $data['user_id'];
    $features = mini_feature_values();
    $labels = $textbotlang;
    $username = mini_scalar_str($data, 'username');
    $idInvoice = trim(mini_scalar_str($data, 'id_invoice'));
    $invoice = mini_owns_service($userId, $username);
    if (!$invoice || (string) $invoice['id_invoice'] !== $idInvoice) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'Service Not Found', 'obj' => []]);
        return;
    }
    // No flag, status or panel check: a user must always be able to stop
    // renewals, even when the operator switched the feature off.
    $idemKey = mini_idempotency_key($data);
    $idem = mini_idempotency_claim($pdo, $userId, 'auto_extend_off', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }
    // Exact bot parity (index.php autoextoff handler), owner-pinned: the row
    // was already verified above, this keeps a stale id from clearing another
    // user's reservation.
    update("invoice", "auto_extend", "0", "id_invoice", $idInvoice, "id_user", $userId);
    update("invoice", "auto_extend_spec", null, "id_invoice", $idInvoice, "id_user", $userId);
    update("invoice", "auto_extend_attempts", "0", "id_invoice", $idInvoice, "id_user", $userId);
    update("invoice", "auto_extend_tech_started_at", "0", "id_invoice", $idInvoice, "id_user", $userId);
    update("invoice", "auto_extend_next_retry_at", "0", "id_invoice", $idInvoice, "id_user", $userId);
    clearSelectCache('invoice');
    $fresh = select("invoice", "*", "id_invoice", $idInvoice, "select");
    $fresh = is_array($fresh) ? $fresh : [];
    // Best effort: a missing panel row must not block turning renewals off.
    $panelRow = select("marzban_panel", "*", "name_panel", $fresh['Service_location'] ?? '', "select");
    $dto = mini_auto_renew_dto($fresh, is_array($panelRow) ? $panelRow : null, $usercheck, $userId, $features, $labels);
    if (!is_array($panelRow) || $panelRow === []) {
        // A missing panel row cannot support renewals: keep the reason enum
        // filtered (null) but never report the service as eligible.
        $dto['eligible'] = false;
    }
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['auto_renew' => $dto]]);
    if ($responseJson !== false) {
        mini_idempotency_store($pdo, $userId, 'auto_extend_off', $idemKey, $responseJson);
    }
    echo $responseJson;
}

function mini_service_toggle(array $data, string $method): void
{
    global $pdo, $ManagePanel, $textbotlang;
    if ($method !== "POST") {
        echo json_encode(['status' => false, 'msg' => "Method invalid; must be POST", 'obj' => []]);
        return;
    }
    $username = mini_scalar_str($data, 'username');
    $enabled = filter_var(mini_scalar_str($data, 'active'), FILTER_VALIDATE_BOOLEAN);
    $invoice = mini_owns_service((string) $data['user_id'], $username);
    if (!$invoice) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => "Service Not Found", 'obj' => []]);
        return;
    }
    if (importSubForInvoice($invoice)) {
        http_response_code(400);
        echo json_encode(['status' => false, 'msg' => "Toggle is not available for imported subscriptions", 'obj' => []]);
        return;
    }
    // Only user-owned active/disabled services may be toggled. Anything else
    // (admin suspension, removal, failed or unpaid orders) is rejected here.
    $invoiceStatus = strtolower(trim((string) ($invoice['Status'] ?? '')));
    if (!in_array($invoiceStatus, ['active', 'disabled'], true)) {
        echo json_encode(['status' => false, 'msg' => 'service_not_toggleable', 'obj' => []]);
        return;
    }
    $panelName = (string) $invoice['Service_location'];
    $live = panelUserCached($panelName, $username, 20, true);
    $current = strtolower(trim((string) (is_array($live) ? ($live['status'] ?? '') : '')));
    if (!in_array($current, ['active', 'disabled'], true)) {
        echo json_encode(['status' => false, 'msg' => 'service_not_toggleable', 'obj' => []]);
        return;
    }
    // Expired or exhausted services are not toggleable; their lifecycle jobs
    // own them. The panel's live expiry is authoritative after a renewal
    // (0 means unlimited); the invoice period is only a fallback.
    $liveExpire = is_numeric($live['expire'] ?? null) ? (int) $live['expire'] : null;
    if ($liveExpire !== null) {
        $expired = $liveExpire > 0 && $liveExpire < time();
    } else {
        $serviceTime = (int) ($invoice['Service_time'] ?? 0);
        $timeSell = (int) ($invoice['time_sell'] ?? 0);
        $expired = $serviceTime > 0 && $timeSell > 0 && ($timeSell + $serviceTime * 86400) < time();
    }
    if ($expired) {
        echo json_encode(['status' => false, 'msg' => 'service_not_toggleable', 'obj' => []]);
        return;
    }
    $dataLimit = is_numeric($live['data_limit'] ?? null) ? (float) $live['data_limit'] : 0;
    $usedTraffic = is_numeric($live['used_traffic'] ?? null) ? (float) $live['used_traffic'] : 0;
    if ($dataLimit > 0 && max($dataLimit - $usedTraffic, 0) <= 0) {
        echo json_encode(['status' => false, 'msg' => 'service_not_toggleable', 'obj' => []]);
        return;
    }
    $target = $enabled ? 'active' : 'disabled';
    if ($current === $target) {
        echo json_encode(['status' => true, 'msg' => "already", 'obj' => ['status' => $current]]);
        return;
    }
    $res = $ManagePanel->Change_status($username, $panelName);
    $ok = is_array($res) && !empty($res['status']) && $res['status'] !== 'Unsuccessful' && $res['status'] !== false;
    if ($ok) {
        update("invoice", "Status", $target, "id_invoice", $invoice['id_invoice']);
        bustPanelDataCache($panelName, $username);
    }
    http_response_code($ok ? 200 : 502);
    echo json_encode([
        'status' => $ok,
        'msg' => $ok ? "Successful" : (is_array($res) ? ($res['msg'] ?? "Toggle failed") : "Toggle failed"),
        'obj' => ['status' => $ok ? $target : $current],
    ]);
}

function mini_edit_note(array $data, string $method): void
{
    global $pdo, $ManagePanel;
    if ($method !== "POST") {
        echo json_encode(['status' => false, 'msg' => "Method invalid; must be POST", 'obj' => []]);
        return;
    }
    $username = (string) ($data['username'] ?? '');
    $note = mb_substr(trim((string) ($data['note'] ?? '')), 0, 300);
    $invoice = mini_owns_service((string) $data['user_id'], $username);
    if (!$invoice) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => "Service Not Found", 'obj' => []]);
        return;
    }
    $stmt = $pdo->prepare("UPDATE invoice SET note = ? WHERE id_invoice = ?");
    $stmt->execute([$note, $invoice['id_invoice']]);
    // Best-effort mirror to the panel (not all panels accept notes). URL imports
    // have no panel user, so skip the panel call entirely.
    if (importSubForInvoice($invoice)) {
        $res = false;
    } else {
        $res = $ManagePanel->Modifyuser($username, (string) $invoice['Service_location'], ['note' => $note]);
    }
    echo json_encode([
        'status' => true,
        'msg' => "Successful",
        'obj' => ['note' => $note, 'panel_synced' => is_array($res) && !empty($res['status'])],
    ]);
}

function mini_report_issue(array $data, string $method): void
{
    global $pdo, $textbotlang, $setting, $errorreport, $adminnumber;
    if ($method !== "POST") {
        echo json_encode(['status' => false, 'msg' => "Method invalid; must be POST", 'obj' => []]);
        return;
    }
    $user_id = (string) $data['user_id'];
    $username = (string) ($data['username'] ?? '');
    $text = mb_substr(trim((string) ($data['text'] ?? '')), 0, 2000);
    if ($text === '') {
        echo json_encode(['status' => false, 'msg' => "Message is required", 'obj' => []]);
        return;
    }
    if ($username !== '' && !mini_owns_service($user_id, $username)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => "Service Not Found", 'obj' => []]);
        return;
    }
    $user = select('user', 'username', 'id', $user_id, 'select');
    $tracking = bin2hex(random_bytes(4));
    $departman = select('departman', 'name_departman', null, null, 'select');
    $depart = $departman['name_departman'] ?? 'general';
    $stmt = $pdo->prepare("INSERT INTO support_message (Tracking, idsupport, iduser, name_departman, text, result, time, status) VALUES (?, ?, ?, ?, ?, '', ?, 'Unseen')");
    $timejalali = jdate('Y/m/d H:i:s');
    $stmt->execute([$tracking, (string) ($adminnumber ?? ''), $user_id, $depart, $text, $timejalali]);
    if (strlen((string) ($setting['Channel_Report'] ?? '')) > 0 && $errorreport) {
        $reportText = sprintf(
            $textbotlang['Admin']['reportgroup']['issueReportedMiniapp'] ?? "🚨 Report from %s%s: %s",
            htmlspecialchars((string) ($user['username'] ?? $user_id), ENT_QUOTES, 'UTF-8'),
            ($username !== '' ? " (service: " . htmlspecialchars($username, ENT_QUOTES, 'UTF-8') . ")" : ''),
            htmlspecialchars($text, ENT_QUOTES, 'UTF-8')
        );
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $errorreport,
            'text' => $reportText,
            'parse_mode' => "HTML",
        ]);
    }
    echo json_encode(['status' => true, 'msg' => "Successful", 'obj' => ['ticket' => $tracking]]);
}

function mini_delete_expired(array $data, string $method): void
{
    global $pdo, $ManagePanel;
    if ($method !== "POST") {
        echo json_encode(['status' => false, 'msg' => "Method invalid; must be POST", 'obj' => []]);
        return;
    }
    $username = mini_scalar_str($data, 'username');
    $invoice = mini_owns_service((string) $data['user_id'], $username);
    if (!$invoice) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => "Service Not Found", 'obj' => []]);
        return;
    }
    $features = mini_feature_values();
    if (($features['delete_expired'] ?? false) !== true) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'feature_disabled', 'obj' => []]);
        return;
    }
    $norm = strtolower(trim((string) ($invoice['Status'] ?? '')));
    if (!in_array($norm, ['end_of_time', 'end_of_volume'], true)) {
        echo json_encode(['status' => false, 'msg' => "Only expired services can be deleted", 'obj' => []]);
        return;
    }
    if (importSubForInvoice($invoice)) {
        if (!importSubDeleteService((string) $data['user_id'], (string) $invoice['id_invoice'], $username)) {
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'Service changed; try again', 'obj' => []]);
            return;
        }
        echo '{"status":true,"msg":"Successful","obj":{"panel_removed":false}}';
        return;
    }
    $panelName = (string) $invoice['Service_location'];
    $siblings = liveSiblingInvoiceCount($pdo, $username, $panelName, (string) $invoice['id_invoice']);
    if ($siblings === null) {
        http_response_code(503);
        echo json_encode(['status' => false, 'msg' => 'service_check_failed', 'obj' => []]);
        return;
    }
    if ($siblings > 0) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'service_shared', 'obj' => []]);
        return;
    }
    $pendingCancel = livePendingCancelRequestCount($pdo, $username);
    if ($pendingCancel === null) {
        http_response_code(503);
        echo json_encode(['status' => false, 'msg' => 'service_check_failed', 'obj' => []]);
        return;
    }
    if ($pendingCancel > 0) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'pending_request', 'obj' => []]);
        return;
    }
    $res = $ManagePanel->RemoveUser($panelName, $username);
    $outcome = panelRemovalOutcome($res);
    if (!$outcome['proceed']) {
        http_response_code(502);
        $panelMsg = $outcome['msg'] !== '' ? $outcome['msg'] : 'Panel removal failed';
        error_log(sprintf('mirza miniapp panel removal failed: username=%s id_invoice=%s msg=%s', $username, (string) $invoice['id_invoice'], $panelMsg));
        echo json_encode(['status' => false, 'msg' => 'panel_failed', 'obj' => ['panel_removed' => false]]);
        return;
    }
    $stmt = $pdo->prepare("DELETE FROM invoice WHERE id_invoice = ? AND id_user = ?");
    $stmt->execute([$invoice['id_invoice'], (string) $data['user_id']]);
    if ($stmt->rowCount() !== 1) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'Service changed; try again', 'obj' => []]);
        return;
    }
    bustPanelDataCache($panelName, $username);
    echo json_encode(['status' => true, 'msg' => "Successful", 'obj' => ['panel_removed' => $outcome['removed']]]);
}

function mini_delete_service(array $data, string $method): void
{
    global $pdo, $ManagePanel, $setting;
    if ($method !== "POST") {
        echo json_encode(['status' => false, 'msg' => "Method invalid; must be POST", 'obj' => []]);
        return;
    }
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, (string) $data['user_id'], 'delete_service', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }
    $features = mini_feature_values();
    if (($features['delete_service'] ?? false) !== true) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'feature_disabled', 'obj' => []]);
        return;
    }
    $username = mini_scalar_str($data, 'username');
    $idInvoice = trim(mini_scalar_str($data, 'id_invoice'));
    if ($idInvoice === '') {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => "Service Not Found", 'obj' => []]);
        return;
    }
    $invoice = mini_owns_service((string) $data['user_id'], $username);
    if (!$invoice || (string) ($invoice['id_invoice'] ?? '') !== $idInvoice) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => "Service Not Found", 'obj' => []]);
        return;
    }
    $norm = strtolower(trim((string) ($invoice['Status'] ?? '')));
    if (in_array($norm, ['removebyuser', 'removebyadmin'], true)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => "Service Not Found", 'obj' => []]);
        return;
    }
    if ($norm === 'unpaid') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'Unpaid service cannot be deleted', 'obj' => []]);
        return;
    }
    if (importSubForInvoice($invoice)) {
        // URL imports are DB-only: no panel user exists to remove.
        if (!importSubDeleteService((string) $data['user_id'], $idInvoice, $username)) {
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'Service changed; try again', 'obj' => []]);
            return;
        }
        echo '{"status":true,"msg":"Successful","obj":{"panel_removed":false}}';
        return;
    }
    $liveStmt = $pdo->prepare("SELECT id_invoice FROM invoice WHERE id_invoice = ? LIMIT 1");
    $liveStmt->execute([$idInvoice]);
    if ($liveStmt->fetchColumn() === false) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => "Service Not Found", 'obj' => []]);
        return;
    }
    $panelName = (string) $invoice['Service_location'];
    $siblings = liveSiblingInvoiceCount($pdo, $username, $panelName, $idInvoice);
    if ($siblings === null) {
        http_response_code(503);
        echo json_encode(['status' => false, 'msg' => 'service_check_failed', 'obj' => []]);
        return;
    }
    if ($siblings > 0) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'service_shared', 'obj' => []]);
        return;
    }
    $pendingCancel = livePendingCancelRequestCount($pdo, $username);
    if ($pendingCancel === null) {
        http_response_code(503);
        echo json_encode(['status' => false, 'msg' => 'service_check_failed', 'obj' => []]);
        return;
    }
    if ($pendingCancel > 0) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'pending_request', 'obj' => []]);
        return;
    }
    $res = $ManagePanel->RemoveUser($panelName, $username);
    $outcome = panelRemovalOutcome($res);
    if (!$outcome['proceed']) {
        http_response_code(502);
        $panelMsg = $outcome['msg'] !== '' ? $outcome['msg'] : 'Panel removal failed';
        error_log(sprintf('mirza miniapp panel removal failed: username=%s id_invoice=%s msg=%s', $username, $idInvoice, $panelMsg));
        echo json_encode(['status' => false, 'msg' => 'panel_failed', 'obj' => ['panel_removed' => false]]);
        return;
    }
    $stmt = $pdo->prepare("DELETE FROM invoice WHERE id_invoice = ? AND id_user = ?");
    $stmt->execute([$idInvoice, (string) $data['user_id']]);
    if ($stmt->rowCount() !== 1) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'Service changed; try again', 'obj' => []]);
        return;
    }
    bustPanelDataCache($panelName, $username);
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['panel_removed' => $outcome['removed']]]);
    mini_idempotency_store($pdo, (string) $data['user_id'], 'delete_service', $idemKey, $responseJson);
    echo $responseJson;
}

function mini_change_link(array $data, string $method): void
{
    global $ManagePanel, $domainhosts;
    if ($method !== "POST") {
        echo json_encode(['status' => false, 'msg' => "Method invalid; must be POST", 'obj' => []]);
        return;
    }
    $username = (string) ($data['username'] ?? '');
    $invoice = mini_owns_service((string) $data['user_id'], $username);
    if (!$invoice) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => "Service Not Found", 'obj' => []]);
        return;
    }
    if (importSubForInvoice($invoice)) {
        http_response_code(400);
        echo json_encode(['status' => false, 'msg' => "Link rotation is not available for imported subscriptions", 'obj' => []]);
        return;
    }
    $panelName = (string) $invoice['Service_location'];
    $res = $ManagePanel->Revoke_sub($panelName, $username);
    $ok = is_array($res) && !empty($res['status']) && $res['status'] !== 'Unsuccessful' && $res['status'] !== false;
    bustPanelDataCache($panelName, $username);
    $newLink = '';
    if ($ok && !empty($res['subscription_url'])) {
        $newLink = (string) $res['subscription_url'];
    } elseif ($ok) {
        $newLink = "https://$domainhosts/sub/" . (string) $invoice['id_invoice'];
    }
    http_response_code($ok ? 200 : 502);
    echo json_encode([
        'status' => $ok,
        'msg' => $ok ? "Successful" : "Link update failed",
        'obj' => ['subscription_url' => $newLink],
    ]);
}

function mini_feature_defaults(): array
{
    return [
        'toggle_service' => true, 'edit_note' => true, 'report_issue' => true,
        'delete_expired' => true, 'change_link' => true, 'ticket_status' => true,
        'channel_check' => true, 'usertest' => true, 'delete_service' => false,
        'auto_renew' => false,
    ];
}

function mini_feature_values(): array
{
    global $setting;
    $stored = json_decode((string) ($setting['miniapp_features'] ?? ''), true);
    return array_merge(mini_feature_defaults(), is_array($stored) ? $stored : []);
}

function mini_feature_status(array $data, string $method): void
{
    global $setting, $usercheck, $usernamebot;
    if ($method !== "GET") {
        echo json_encode(['status' => false, 'msg' => "Method invalid; must be GET", 'obj' => []]);
        return;
    }
    $features = mini_feature_values();
    $features['terms_required'] = strlen((string) ($setting['terms_text'] ?? '')) > 0;
    $features['terms_accepted'] = ((string) ($usercheck['terms_accepted'] ?? '0')) === '1';
    $features['test_account_available'] = ((int) ($usercheck['limit_usertest'] ?? 0)) > 0;
    // Standalone website (browser mode): additive fields, both modes. The
    // widget username is public information (the SPA uses it for the t.me
    // fallback link), and so is the OIDC client id — the Login Widget script
    // tag needs it in data-client-id (core.telegram.org/widgets/login).
    $browserLoginOn = ((string) ($setting['browser_login_enabled'] ?? '0')) === '1';
    $features['browser_login_enabled'] = $browserLoginOn;
    if ($browserLoginOn) {
        $botOverride = ltrim(trim((string) ($setting['browser_login_bot_username'] ?? '')), '@');
        $features['bot_username'] = $botOverride !== '' ? $botOverride : ltrim((string) $usernamebot, '@');
        // Digits-only, always a string ('' when the setting is unset): the
        // frontend gate is `browser_oidc_client_id !== ''`.
        $features['browser_oidc_client_id'] = preg_replace('/\D+/', '', (string) ($setting['oidc_client_id'] ?? ''));
    }
    echo json_encode(['status' => true, 'msg' => "Successful", 'obj' => $features]);
}

/**
 * Append the standard import entry to a stored main-menu keyboard when it is
 * missing. Idempotent: a keyboard that already carries text_importsub in any
 * row is returned byte-for-byte. The document is decoded in object mode so
 * JSON objects stay objects and arrays stay arrays, and the whole structure is
 * validated before deciding: a malformed document is refused (null) even when
 * an earlier row already carries the button, instead of being returned or
 * rewritten. Returns null for a document that is not a usable keyboard object,
 * so the caller refuses instead of overwriting a custom or corrupt layout.
 */
function mini_import_keyboard_ensure(string $keyboardmain): ?string
{
    $decoded = json_decode($keyboardmain);
    if (!$decoded instanceof stdClass || !property_exists($decoded, 'keyboard') || !is_array($decoded->keyboard)) {
        return null;
    }
    $found = false;
    foreach ($decoded->keyboard as $row) {
        if (!is_array($row)) {
            return null;
        }
        foreach ($row as $button) {
            if (!$button instanceof stdClass) {
                return null;
            }
            if (($button->text ?? null) === 'text_importsub') {
                $found = true;
            }
        }
    }
    if ($found) {
        return $keyboardmain;
    }
    $decoded->keyboard[] = [(object) ['text' => 'text_importsub']];
    $encoded = json_encode($decoded, JSON_UNESCAPED_UNICODE);
    return is_string($encoded) ? $encoded : null;
}

/** Bot parity: import is on only when the setting and the bot keyboard button are on. */
function mini_import_enabled(array $setting): bool
{
    return ((string) ($setting['import_sub_enabled'] ?? '1') === '1')
        && check_active_btn((string) ($setting['keyboardmain'] ?? ''), 'text_importsub');
}

/**
 * Active panels that accept imports and are visible to this user, in display
 * order. The bot predicate is kept verbatim; mini_panel_visible adds the
 * miniapp's hide-user/hide-tier restrictions.
 */
function mini_import_panels(PDO $pdo, array $user): array
{
    $stmt = $pdo->prepare("SELECT name_panel, status, type, agent, hide_user, hide_tiers FROM marzban_panel WHERE status = 'active' AND (agent = :agent OR agent = 'all') AND COALESCE(import_sub_status, 'onimportsub') = 'onimportsub' ORDER BY display_order, id");
    $stmt->bindValue(':agent', (string) ($user['agent'] ?? 'f'), PDO::PARAM_STR);
    $stmt->execute();
    $panels = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (mini_panel_visible($row, $user)) {
            $panels[] = (string) $row['name_panel'];
        }
    }
    return $panels;
}

function mini_import_options(array $data, string $method): void
{
    global $pdo, $setting, $usercheck;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $enabled = mini_import_enabled($setting);
    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'enabled' => $enabled,
            'panels' => $enabled ? mini_import_panels($pdo, $usercheck) : [],
        ],
    ]);
}

/**
 * Submit an existing subscription for import approval, mirroring the bot's
 * importsub flow. Side effects go through the bot helpers only; the request
 * pipeline's per-user GET_LOCK already serializes POSTs, so no second lock.
 */
function mini_import_submit(array $data, string $method): void
{
    global $pdo, $setting, $textbotlang, $usercheck;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $userId = (string) ($usercheck['id'] ?? '');
    if (!mini_import_enabled($setting)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'feature_disabled', 'obj' => []]);
        return;
    }
    // POST strings were HTML-escaped in transport by sanitize_recursive():
    // decode before matching panel names and validating URLs.
    $mode = trim(mini_transport_str($data, 'mode'));
    if (!in_array($mode, ['username', 'url'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $panel = trim(mini_transport_str($data, 'panel_name'));
    if ($panel === '' || !in_array($panel, mini_import_panels($pdo, $usercheck), true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'panel_invalid', 'obj' => []]);
        return;
    }
    $limit = rate_limit_check($pdo, 'import_submit', 'user:' . $userId, 5, 600);
    if (!$limit['allowed']) {
        header('Retry-After: ' . (int) $limit['retry_after']);
        http_response_code(429);
        echo json_encode(['status' => false, 'msg' => 'Too many requests', 'obj' => []]);
        return;
    }

    if ($mode === 'username') {
        $username = trim(mini_transport_str($data, 'username'));
        if (!preg_match('~(?!_)^[a-zA-Z0-9_]{2,100}(?<!_)$~', $username)) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid_username', 'obj' => []]);
            return;
        }
        $stmt = $pdo->prepare("SELECT id FROM import_request WHERE id_user = :user AND panel_name = :panel AND status = 'pending' AND sub_username = :sub LIMIT 1");
        $stmt->execute([':user' => $userId, ':panel' => $panel, ':sub' => $username]);
        if ($stmt->fetchColumn() !== false) {
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'import_pending', 'obj' => []]);
            return;
        }
        $check = panelUserCached($panel, $username, 30);
        if (!is_array($check) || ($check['status'] ?? '') === 'Unsuccessful' || empty($check['username'])) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'user_not_found', 'obj' => []]);
            return;
        }
        $threshold = importSubThresholdCheck($check, $setting, $textbotlang);
        if (!$threshold['ok']) {
            http_response_code(422);
            echo json_encode([
                'status' => false,
                'msg' => 'import_threshold',
                'obj' => [
                    'traffic_gb' => $threshold['data']['trafficGB'] ?? null,
                    'days' => $threshold['data']['days'] ?? null,
                    'min_traffic_gb' => (float) ($setting['import_min_traffic_gb'] ?? 0),
                    'min_days' => (int) ($setting['import_min_days'] ?? 0),
                ],
            ]);
            return;
        }
        importSubSubmitPending((int) $userId, $panel, $username, $threshold, $textbotlang, $setting);
    } else {
        $url = trim(mini_transport_str($data, 'sub_url'));
        if ($url === '' || strlen($url) > 2000 || !filter_var($url, FILTER_VALIDATE_URL) || stripos($url, 'http') !== 0) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid_url', 'obj' => []]);
            return;
        }
        $stmt = $pdo->prepare("SELECT id FROM import_request WHERE id_user = :user AND panel_name = :panel AND status = 'pending' AND sub_url = :url LIMIT 1");
        $stmt->execute([':user' => $userId, ':panel' => $panel, ':url' => $url]);
        if ($stmt->fetchColumn() !== false) {
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'import_pending', 'obj' => []]);
            return;
        }
        importSubSubmitUrl((int) $userId, $panel, $url, $textbotlang, $setting);
    }
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['state' => 'pending']]);
}

function mini_ticket_status(array $data, string $method): void
{
    global $pdo;
    if ($method !== "GET") {
        echo json_encode(['status' => false, 'msg' => "Method invalid; must be GET", 'obj' => []]);
        return;
    }
    $user_id = (string) $data['user_id'];
    $stmt = $pdo->prepare("SELECT Tracking, name_departman, text, result, time, status FROM support_message WHERE iduser = :user_id ORDER BY time DESC LIMIT 50");
    $stmt->bindValue(':user_id', $user_id, PDO::PARAM_STR);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode(['status' => true, 'msg' => "Successful", 'obj' => is_array($rows) ? $rows : []]);
}

/**
 * Turn a channels.link value into a getChatMember chat_id.
 *
 * Admins may store a bare username ("zaltivpn"), an @handle, a t.me URL, a
 * numeric chat id or an invite link. The shared normalizeTelegramChatId()
 * helper unwraps URLs, prefixes bare usernames with @, keeps numeric ids and
 * rejects invite links (the Bot API cannot resolve them to a chat id), so they
 * are reported as not checkable instead of being sent to Telegram.
 *
 * @return array{chat_id: string, checkable: bool, error: string}
 */
function mini_channel_target(string $raw): array
{
    $chatId = normalizeTelegramChatId($raw);
    if ($chatId !== '') {
        return ['chat_id' => $chatId, 'checkable' => true, 'error' => ''];
    }
    $looksLikeInvite = strpos($raw, '+') !== false || stripos($raw, 'joinchat') !== false;
    return [
        'chat_id' => '',
        'checkable' => false,
        'error' => $looksLikeInvite
            ? 'invite link cannot be checked; use the channel username or numeric id'
            : 'channel link is empty',
    ];
}

/**
 * Safe, human readable reason for a failed getChatMember call.
 *
 * The Telegram description is mapped to a short reason and any bot-token
 * shaped text is redacted defensively before it reaches the client.
 */
function mini_channel_error(array $response): string
{
    $code = (int) ($response['error_code'] ?? 0);
    $description = is_scalar($response['description'] ?? null) ? (string) $response['description'] : '';
    $lower = strtolower($description);
    if (
        $code === 403
        || strpos($lower, 'not a participant') !== false
        || strpos($lower, 'not an administrator') !== false
        || strpos($lower, 'member list is inaccessible') !== false
        || strpos($lower, 'chat_admin_required') !== false
    ) {
        return 'bot is not an administrator of the channel';
    }
    if (strpos($lower, 'chat not found') !== false) {
        return 'channel not found; check the username or numeric id';
    }
    if (strpos($lower, 'user not found') !== false) {
        return 'user not found in this chat';
    }
    if ($description !== '') {
        $safe = preg_replace('/\d{5,}:[A-Za-z0-9_-]{10,}/', '[redacted]', $description);
        return substr((string) $safe, 0, 160);
    }
    return 'telegram request failed';
}

function mini_channel_check(array $data, string $method): void
{
    if ($method !== "GET") {
        echo json_encode(['status' => false, 'msg' => "Method invalid; must be GET", 'obj' => []]);
        return;
    }
    $user_id = (string) $data['user_id'];
    $channels = select("channels", "*", null, null, "fetchAll") ?: [];
    $results = [];
    $allJoined = true;
    $required = false;
    foreach ($channels as $row) {
        $id = trim((string) ($row['link'] ?? ''));
        if ($id === '') {
            continue;
        }
        $required = true;
        $target = mini_channel_target($id);
        $joined = false;
        $error = $target['error'];
        if ($target['checkable']) {
            $resp = telegram('getChatMember', ['chat_id' => $target['chat_id'], 'user_id' => $user_id]);
            if (!is_array($resp)) {
                $resp = [];
            }
            $status = is_array($resp['result'] ?? null) && is_scalar($resp['result']['status'] ?? null)
                ? (string) $resp['result']['status']
                : '';
            $joined = !empty($resp['ok']) && in_array($status, ['member', 'creator', 'administrator'], true);
            if (empty($resp['ok'])) {
                $error = mini_channel_error($resp);
            } elseif (!$joined) {
                $error = 'user is not a member of the channel';
            }
        }
        if (!$joined) {
            $allJoined = false;
        }
        $result = [
            'id' => $id,
            'chat_id' => $target['chat_id'],
            'join' => (string) ($row['linkjoin'] ?? ''),
            'remark' => (string) ($row['remark'] ?? ''),
            'joined' => $joined,
            'checkable' => $target['checkable'],
        ];
        if ($error !== '') {
            $result['error'] = $error;
        }
        $results[] = $result;
    }
    // Mirror the membership result so the purchase gate can be satisfied from
    // the mini app: 'active' only when every configured channel is joined.
    if ($allJoined) {
        update("user", "joinchannel", "active", "id", $user_id);
    } else {
        update("user", "joinchannel", "", "id", $user_id);
    }
    echo json_encode([
        'status' => true,
        'msg' => "Successful",
        'obj' => ['required' => $required, 'joined' => $allJoined, 'channels' => $results],
    ]);
}

function mini_terms(array $data, string $method): void
{
    global $setting, $usercheck;
    if ($method !== "GET") {
        echo json_encode(['status' => false, 'msg' => "Method invalid; must be GET", 'obj' => []]);
        return;
    }
    echo json_encode([
        'status' => true,
        'msg' => "Successful",
        'obj' => [
            'text' => (string) ($setting['terms_text'] ?? ''),
            'required' => strlen((string) ($setting['terms_text'] ?? '')) > 0,
            'accepted' => ((string) ($usercheck['terms_accepted'] ?? '0')) === '1',
        ],
    ]);
}

function mini_terms_accept(array $data, string $method): void
{
    global $pdo, $usercheck;
    if ($method !== "POST") {
        echo json_encode(['status' => false, 'msg' => "Method invalid; must be POST", 'obj' => []]);
        return;
    }
    try {
        $stmt = $pdo->prepare("UPDATE user SET terms_accepted = '1' WHERE id = ?");
        $stmt->execute([(string) $usercheck['id']]);
    } catch (Throwable $e) {
        // Column may not exist on a very old schema; degrade gracefully.
        echo json_encode(['status' => false, 'msg' => "Terms storage unavailable", 'obj' => []]);
        return;
    }
    echo json_encode(['status' => true, 'msg' => "Successful", 'obj' => ['accepted' => true]]);
}

function mini_usertest(array $data, string $method): void
{
    global $pdo, $ManagePanel, $textbotlang, $setting, $errorreport;
    if ($method !== "POST") {
        echo json_encode(['status' => false, 'msg' => "Method invalid; must be POST", 'obj' => []]);
        return;
    }
    $user_id = (string) $data['user_id'];
    $user = select('user', '*', 'id', $user_id, 'select');
    if (!$user) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => "User Not Found", 'obj' => []]);
        return;
    }
    $idemKey = mini_idempotency_key($data);
    $idem = mini_idempotency_claim($pdo, $user_id, 'usertest', $idemKey);
    if ($idem['state'] === 'replay') {
        // Only successful test accounts are stored, so a replay is always a 200.
        http_response_code(200);
        echo $idem['response'];
        return;
    }
    $attemptLimit = (int) $user['limit_usertest'];
    if ($attemptLimit <= 0) {
        echo json_encode(['status' => false, 'msg' => "No test-account attempts left", 'obj' => []]);
        return;
    }
    $panel = select("marzban_panel", "*", "TestAccount", "ONTestAccount", "select");
    if (!is_array($panel) || ($panel['type'] ?? '') === "Manualsale" || strtolower(trim((string) ($panel['status'] ?? ''))) !== 'active') {
        echo json_encode(['status' => false, 'msg' => "No panel with test accounts enabled", 'obj' => []]);
        return;
    }
    if (!mini_panel_visible($panel, $user)) {
        echo json_encode(['status' => false, 'msg' => "Test accounts unavailable for you", 'obj' => []]);
        return;
    }
    if (is_numeric($panel['limit_panel'] ?? null)) {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM invoice WHERE Status IN ('active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold') AND Service_location = ?");
        $stmt->execute([$panel['name_panel']]);
        if ((int) $stmt->fetchColumn() >= (int) $panel['limit_panel']) {
            echo json_encode(['status' => false, 'msg' => "Test accounts are full on this panel", 'obj' => []]);
            return;
        }
    }
    // $randomString becomes invoice.id_invoice, i.e. the /sub/<token>
    // credential: mint 32 hex chars (varchar(200) column) so it cannot
    // be enumerated. It also feeds the usertest username as before.
    $randomString = bin2hex(random_bytes(16));
    $username_ac = strtolower($user['username'] . "_" . $randomString);
    $datac = [
        'expire' => strtotime(date("Y-m-d H:i:s", strtotime("+" . (int) $panel['time_usertest'] . "hours"))),
        'data_limit' => (int) $panel['val_usertest'] * 1048576,
        'from_id' => $user_id,
        'username' => $user['username'],
        'type' => 'usertest',
    ];
    $notifctions = json_encode(['volume' => false, 'time' => false]);
    $stmt = $pdo->prepare("INSERT IGNORE INTO invoice (id_user, id_invoice, username, time_sell, Service_location, name_product, price_product, Volume, Service_time, Status, notifctions) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([
        $user_id, $randomString, $username_ac, time(), $panel['name_panel'],
        $textbotlang['common']['labels']['testService5'] ?? 'usertest', '0',
        $panel['val_usertest'], $panel['time_usertest'], 'active', $notifctions,
    ]);
    update("user", "limit_usertest", $attemptLimit - 1, "id", $user_id);
    try {
        $out = $ManagePanel->createUser($panel['name_panel'], "usertest", $username_ac, $datac);
    } catch (Throwable $e) {
        error_log("usertest createUser failed for {$user_id}: " . $e->getMessage());
        $out = null;
    }
    if (!is_array($out) || empty($out['username'])) {
        update("invoice", "Status", "Unsuccessful", "id_invoice", $randomString);
        // On failure, restore the attempt only if the counter still holds the
        // value we set, so a concurrent consumption is never overwritten.
        $currentLimit = select('user', 'limit_usertest', 'id', $user_id, 'select');
        if (is_array($currentLimit) && (int) $currentLimit['limit_usertest'] === $attemptLimit - 1) {
            update("user", "limit_usertest", $attemptLimit, "id", $user_id);
        }
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => "Test account creation failed", 'obj' => []]);
        return;
    }
    bustPanelDataCache($panel['name_panel'], $out['username']);
    $responseJson = json_encode([
        'status' => true,
        'msg' => "Successful",
        'obj' => [
            'username' => $out['username'],
            'subscription_url' => (string) ($out['subscription_url'] ?? ''),
            'configs' => is_array($out['configs'] ?? null) ? $out['configs'] : [],
        ],
    ]);
    if ($responseJson !== false) {
        mini_idempotency_store($pdo, $user_id, 'usertest', $idemKey, $responseJson);
    }
    echo $responseJson;
}

function mini_logout(array $data, string $method): void
{
    global $pdo, $usercheck;
    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST']);
        return;
    }
    revoke_miniapp_token($pdo, (string) $usercheck['id']);
    echo json_encode(['status' => true, 'msg' => 'Logged out', 'obj' => []]);
}

function mini_wallet_topup(array $data, string $method): void
{
    global $pdo, $usercheck, $usernamebot, $setting, $textbotlang;
    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST']);
        return;
    }
    $rawAmount = $data['amount'] ?? null;
    $methodKey = $data['method'] ?? null;
    if (!is_string($methodKey) || !in_array($methodKey, ['cart_to_offline', 'zarinpal', 'aqayepardakht', 'variza'], true)) {
        echo json_encode(['status' => false, 'msg' => 'Unsupported payment method', 'obj' => []]);
        return;
    }
    if (is_int($rawAmount)) {
        $amount = $rawAmount;
    } elseif (is_string($rawAmount) && ctype_digit($rawAmount)) {
        $amount = (int) $rawAmount;
    } else {
        $amount = 0;
    }
    if ($amount <= 0) {
        echo json_encode(['status' => false, 'msg' => 'Invalid amount', 'obj' => []]);
        return;
    }
    if (!payment_method_enabled($methodKey)) {
        echo json_encode(['status' => false, 'msg' => 'Payment method is disabled', 'obj' => []]);
        return;
    }
    $idemKey = mini_idempotency_key($data);
    $idem = mini_idempotency_claim($pdo, (string) $usercheck['id'], 'wallet_topup', $idemKey);
    if ($idem['state'] === 'replay') {
        // Only successful top-ups are stored, so a replay is always a 200.
        http_response_code(200);
        echo $idem['response'];
        return;
    }
    $validation = validate_topup_amount((string) $usercheck['id'], $amount, $methodKey, '', 'miniapp');
    if (!($validation['ok'] ?? false)) {
        echo json_encode(['status' => false, 'msg' => (string) ($validation['message'] ?? 'Invalid amount'), 'obj' => []]);
        return;
    }
    // Card-to-card needs a configured card before anything is created: an
    // order the user cannot pay for would only leave a dangling payment row.
    $card = null;
    if ($methodKey === 'cart_to_offline') {
        $stmt = $pdo->prepare("SELECT cardnumber, namecard FROM card_number ORDER BY RAND() LIMIT 1");
        $stmt->execute();
        $card = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($card) || trim((string) ($card['cardnumber'] ?? '')) === '') {
            echo json_encode(['status' => false, 'msg' => 'Card-to-card payment is not available right now', 'obj' => []]);
            return;
        }
    }
    $labels = ['cart_to_offline' => 'cart to cart', 'zarinpal' => 'zarinpal', 'aqayepardakht' => 'aqayepardakht', 'variza' => 'variza'];
    $payment = create_payment_report((string) $usercheck['id'], $amount, $labels[$methodKey], 'get_step_payment', 'topup', $usercheck);
    if (!($payment['ok'] ?? false) || empty($payment['id_order'])) {
        echo json_encode(['status' => false, 'msg' => (string) ($payment['message'] ?? 'Payment failed'), 'obj' => []]);
        return;
    }
    $orderId = (string) $payment['id_order'];
    $obj = ['order_id' => $orderId, 'method' => $methodKey];

    if ($methodKey === 'cart_to_offline') {
        $obj['card_number'] = (string) ($card['cardnumber'] ?? '');
        $obj['card_name'] = (string) ($card['namecard'] ?? '');
        $obj['receipt_url'] = 'https://t.me/' . ltrim((string) $usernamebot, '@');
        // The receipt handler in index.php binds the photo to this order via
        // the user's step and Processing_value, exactly like the bot flow.
        step('cart_to_cart_user', $usercheck['id']);
        update("user", "Processing_value", $orderId, "id", $usercheck['id']);
        // The mini app leaves the user in the bot chat with the step armed:
        // send the deposit details once so the chat is not empty. Replays and
        // failures returned earlier, so this only runs for a new payment.
        $guideTemplate = trim((string) ($textbotlang['textbot']['cartReceiptGuide'] ?? ''));
        if ($guideTemplate === '') {
            $guideTemplate = trim((string) ($textbotlang['textbot']['cart'] ?? ''));
        }
        if ($guideTemplate !== '') {
            // The card fields are free text: escape them for parse_mode HTML
            // so an "&" or "<" in the holder name cannot make Telegram reject
            // the message. The JSON response keeps the raw values.
            $receiptGuide = strtr($guideTemplate, [
                '{price}' => number_format($amount),
                '{card_number}' => htmlspecialchars($obj['card_number'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                '{name_card}' => htmlspecialchars($obj['card_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            ]);
            if (($setting['card_protect_content'] ?? '1') == '1') {
                // The sendmessage helper has no protect_content option, so the
                // sensitive card message goes through the Telegram client
                // directly, the same way index.php sends the bot's card message.
                telegram('sendmessage', [
                    'chat_id' => $usercheck['id'],
                    'text' => $receiptGuide,
                    'parse_mode' => 'HTML',
                    'protect_content' => true,
                ]);
            } else {
                sendmessage($usercheck['id'], $receiptGuide, null, 'HTML');
            }
        }
        $responseJson = json_encode(['status' => true, 'msg' => 'Send the receipt in the bot chat', 'obj' => $obj]);
        if ($responseJson !== false) {
            mini_idempotency_store($pdo, (string) $usercheck['id'], 'wallet_topup', $idemKey, $responseJson);
        }
        echo $responseJson;
        return;
    }

    // Each gateway helper returns its provider's native payload, so reuse the
    // exact keys the main bot already consumes in index.php instead of
    // inventing a shared shape.
    $paymentUrl = '';
    if ($methodKey === 'zarinpal') {
        $gateway = createPayZarinpal($amount, $orderId);
        $gatewayData = is_array($gateway) && is_array($gateway['data'] ?? null) ? $gateway['data'] : [];
        $authority = (string) ($gatewayData['authority'] ?? '');
        if ((int) ($gatewayData['code'] ?? 0) === 100 && $authority !== '') {
            $paymentUrl = 'https://www.zarinpal.com/pg/StartPay/' . $authority;
            // payment/zarinpal.php looks the order up by this authority.
            $stmt = $pdo->prepare("UPDATE Payment_report SET dec_not_confirmed = ? WHERE id_order = ?");
            $stmt->execute([$authority, $orderId]);
        }
    } elseif ($methodKey === 'aqayepardakht') {
        $gateway = createPayaqayepardakht($amount, $orderId);
        $transId = is_array($gateway) ? (string) ($gateway['transid'] ?? '') : '';
        if (is_array($gateway) && ($gateway['status'] ?? '') === 'success' && $transId !== '') {
            $paymentUrl = 'https://panel.aqayepardakht.ir/startpay/' . $transId;
        }
    } else {
        $gateway = createPayVariza($amount, $orderId);
        if (is_array($gateway) && !empty($gateway['pay_url'])) {
            $paymentUrl = (string) $gateway['pay_url'];
            $stmt = $pdo->prepare("UPDATE Payment_report SET dec_not_confirmed = ? WHERE id_order = ?");
            $stmt->execute([(string) ($gateway['slug'] ?? $orderId), $orderId]);
        }
    }
    if ($paymentUrl === '') {
        // Same as the main bot: an unusable payment link expires the report.
        $stmt = $pdo->prepare("UPDATE Payment_report SET payment_Status = 'expire' WHERE id_order = ?");
        $stmt->execute([$orderId]);
        echo json_encode(['status' => false, 'msg' => 'Could not create the payment link', 'obj' => []]);
        return;
    }
    $obj['payment_url'] = $paymentUrl;
    $responseJson = json_encode(['status' => true, 'msg' => 'Pay in your browser', 'obj' => $obj]);
    if ($responseJson !== false) {
        mini_idempotency_store($pdo, (string) $usercheck['id'], 'wallet_topup', $idemKey, $responseJson);
    }
    echo $responseJson;
}

/**
 * Shared page/limit parsing for the history endpoints.
 *
 * $defaultLimit applies when the request has no usable `limit`; an explicit
 * limit is always capped at $maxLimit so a single page can never turn into an
 * unbounded scan. order_history uses the 10/10 defaults; payment_history asks
 * for 20/20 so the wallet screen keeps its legacy 20-row default and its
 * paginated meta stays consistent on later pages. page is clamped so the
 * computed offset can never overflow an integer.
 *
 * @return array{0:int,1:int} [page, limit]
 */
function mini_history_pagination(array $data, int $defaultLimit = 10, int $maxLimit = 10): array
{
    if ($defaultLimit < 1) {
        $defaultLimit = 10;
    }
    if ($maxLimit < 1) {
        $maxLimit = $defaultLimit;
    }
    $rawLimit = $data['limit'] ?? null;
    if (is_scalar($rawLimit) && (int) $rawLimit > 0) {
        $limit = min((int) $rawLimit, $maxLimit);
    } else {
        $limit = $defaultLimit;
    }
    $page = mini_scalar_int($data, 'page', 1);
    if ($page < 1) {
        $page = 1;
    }
    if ($page > 1000000) {
        $page = 1000000;
    }
    return [$page, $limit];
}

/**
 * Canonical status of one history row.
 *
 * Invoices keep the bot's lifecycle values grouped into the states the app
 * offers as filters. service_other rows are add-on purchases: '' is the
 * legacy default of a completed insert and 'paid' the explicit one.
 */
function mini_history_status_normalize(string $raw, string $kind): string
{
    $status = strtolower(trim($raw));
    if ($kind === 'service') {
        if ($status === '' || $status === 'paid') {
            return 'active';
        }
        return $status;
    }
    switch ($status) {
        case 'end_of_time':
        case 'end_of_volume':
        case 'expired':
        case 'expire':
            return 'expired';
        case 'sendedwarn':
        case 'send_on_hold':
            return 'on_hold';
        case 'removebyadmin':
        case 'removebyuser':
        case 'disablebyadmin':
        case 'disabled':
        case 'disabledn':
        case 'removetime':
        case 'removevolume':
            return 'removed';
        case 'failed':
        case 'unsuccessful':
            return 'failed';
        case 'paid':
            return 'active';
        case '':
            return 'unknown';
        default:
            return $status;
    }
}

/** Normalize an order_history status filter; raw legacy values map to groups. */
function mini_order_filter_normalize(string $raw): string
{
    $status = strtolower(trim($raw));
    if ($status === '') {
        return '';
    }
    $aliases = [
        'end_of_time' => 'expired',
        'end_of_volume' => 'expired',
        'expire' => 'expired',
        'sendedwarn' => 'on_hold',
        'send_on_hold' => 'on_hold',
        'removebyadmin' => 'removed',
        'removebyuser' => 'removed',
        'disablebyadmin' => 'removed',
        'disabled' => 'removed',
        'disabledn' => 'removed',
        'removetime' => 'removed',
        'removevolume' => 'removed',
        'unsuccessful' => 'failed',
        'paid' => 'active',
    ];
    return $aliases[$status] ?? $status;
}

/** One public order_history row; only whitelisted fields leave the API. */
function mini_order_history_row(array $row, string $kind): array
{
    $status = mini_history_status_normalize((string) ($row['status_raw'] ?? ''), $kind);
    return [
        'kind' => $kind,
        'id' => (string) ($row['id'] ?? ''),
        'username' => (string) ($row['username'] ?? ''),
        'product' => (string) ($row['product'] ?? ''),
        'price' => (int) ($row['price'] ?? 0),
        'status' => $status,
        'time' => (string) ($row['time'] ?? ''),
        'pending' => $status === 'unpaid',
    ];
}

/**
 * Merge invoice and service_other rows into one normalized list, newest first.
 * time_sell/time are VARCHAR: numeric timestamps and legacy datetime text are
 * both accepted; unparseable times sort last.
 */
function mini_order_history_merge(array $invoiceRows, array $serviceRows): array
{
    $items = [];
    foreach ($invoiceRows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $row['status_raw'] = $row['Status'] ?? '';
        $row['id'] = $row['id_invoice'] ?? '';
        $row['product'] = $row['name_product'] ?? '';
        $row['price'] = $row['price_product'] ?? 0;
        $row['time'] = $row['time_sell'] ?? '';
        $items[] = mini_order_history_row($row, 'invoice');
    }
    foreach ($serviceRows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $row['status_raw'] = $row['status'] ?? '';
        $row['product'] = $row['type'] ?? '';
        $items[] = mini_order_history_row($row, 'service');
    }
    $decorated = [];
    foreach ($items as $item) {
        $decorated[] = ['item' => $item, 'ts' => mini_invoice_time_ts($item['time'])];
    }
    usort($decorated, static function (array $a, array $b): int {
        if ($a['ts'] === null && $b['ts'] === null) {
            return 0;
        }
        if ($a['ts'] === null) {
            return 1;
        }
        if ($b['ts'] === null) {
            return -1;
        }
        return $b['ts'] <=> $a['ts'];
    });
    return array_values(array_map(static function (array $entry): array {
        return $entry['item'];
    }, $decorated));
}

/** Applies the optional order_history status filter to normalized items. */
function mini_order_history_filter(array $items, string $filter): array
{
    if ($filter === '') {
        return $items;
    }
    return array_values(array_filter($items, static function (array $item) use ($filter): bool {
        if ($filter === 'pending') {
            return $item['pending'] === true;
        }
        return $item['status'] === $filter;
    }));
}

/**
 * The caller's complete order history: every invoice status plus the
 * service_other add-on purchases, merged, filtered and paginated.
 */
function mini_order_history(array $data, string $method): void
{
    global $pdo, $usercheck;
    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET']);
        return;
    }
    $userId = $usercheck['id'] ?? null;
    if (!is_scalar($userId) || (string) $userId === '') {
        echo json_encode(['status' => false, 'msg' => 'User invalid', 'obj' => []]);
        return;
    }
    [$page, $limit] = mini_history_pagination($data);
    $filter = mini_order_filter_normalize(mini_scalar_str($data, 'status'));

    // Both legs are scoped to the authenticated caller; only the columns that
    // feed the public row leave the database. The invoice leg is limited to
    // main-bot rows like payment_history, and each source is bounded to its
    // newest 500 rows so the merged, PHP-sorted list stays bounded in memory
    // (pagination is exact for any user with fewer rows per source).
    // invoice has no auto-increment id, so its recency proxy is the numeric
    // time_sell prefix (legacy datetime rows cast to their year and sort last).
    $stmt = $pdo->prepare('SELECT id_invoice, username, name_product, price_product, Status, time_sell
        FROM invoice WHERE id_user = ? AND (bottype IS NULL OR bottype = \'\')
        ORDER BY CAST(time_sell AS UNSIGNED) DESC LIMIT 500');
    $stmt->execute([(string) $userId]);
    $invoiceRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare('SELECT id, username, type, price, status, time
        FROM service_other WHERE id_user = ?
        ORDER BY id DESC LIMIT 500');
    $stmt->execute([(string) $userId]);
    $serviceRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $items = mini_order_history_filter(
        mini_order_history_merge(
            is_array($invoiceRows) ? $invoiceRows : [],
            is_array($serviceRows) ? $serviceRows : []
        ),
        $filter
    );
    $totalItems = count($items);
    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => array_values(array_slice($items, ($page - 1) * $limit, $limit)),
        'meta' => [
            'currentPage' => $page,
            'totalPages' => $totalItems > 0 ? (int) ceil($totalItems / $limit) : 0,
            'totalItems' => $totalItems,
            'limit' => $limit,
        ],
    ]);
}

function mini_order_status(array $data, string $method): void
{
    global $pdo, $usercheck;
    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $orderId = mini_scalar_str($data, 'order_id');
    if (!preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $orderId)) {
        echo json_encode(['status' => false, 'msg' => 'order_id_invalid', 'obj' => []]);
        return;
    }
    // Scoped to the authenticated caller: another user's payment id is a
    // plain not-found, never a row.
    $stmt = $pdo->prepare("SELECT p.id_order, p.price, p.payment_Status, p.reconciled, p.refunded_at,
            i.id_invoice, i.Status AS invoice_status, i.username
        FROM Payment_report p
        LEFT JOIN invoice i ON i.id_payment = p.id_order
        WHERE p.id_order = ? AND p.id_user = ?
        LIMIT 1");
    $stmt->execute([$orderId, (string) $usercheck['id']]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        echo json_encode(['status' => false, 'msg' => 'order_not_found', 'obj' => []]);
        return;
    }
    $paymentStatus = strtolower(trim((string) ($row['payment_Status'] ?? '')));
    $invoiceStatus = strtolower(trim((string) ($row['invoice_status'] ?? '')));
    $username = (string) ($row['username'] ?? '');
    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'order_id' => (string) ($row['id_order'] ?? ''),
            'invoice_id' => (string) ($row['id_invoice'] ?? ''),
            'price' => (int) ($row['price'] ?? 0),
            'payment_status' => (string) ($row['payment_Status'] ?? ''),
            'invoice_status' => (string) ($row['invoice_status'] ?? ''),
            'username' => $username,
            // Only a paid payment whose invoice was delivered has a service.
            'delivered' => $paymentStatus === 'paid' && $invoiceStatus === 'active' && $username !== '',
            'refunded' => trim((string) ($row['refunded_at'] ?? '')) !== '',
        ],
    ]);
}

function mini_payment_history(array $data, string $method): void
{
    global $pdo, $usercheck;
    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET']);
        return;
    }
    $userId = $usercheck['id'] ?? null;
    if (!is_scalar($userId) || (string) $userId === '') {
        echo json_encode(['status' => false, 'msg' => 'User invalid', 'obj' => []]);
        return;
    }
    [$page, $limit] = mini_history_pagination($data, 20, 20);
    $filter = strtolower(trim(mini_scalar_str($data, 'status')));

    // Main-bot payments only, exactly like the original wallet history. The
    // status filter is either one of the app's groups or a raw payment status.
    $where = "id_user = :user_id AND (bottype IS NULL OR bottype = '')";
    $params = [':user_id' => (string) $userId];
    $groups = [
        'pending' => "LOWER(COALESCE(payment_Status, '')) IN ('unpaid', 'waiting') AND (refunded_at IS NULL OR refunded_at = '')",
        'paid' => "LOWER(COALESCE(payment_Status, '')) = 'paid' AND (refunded_at IS NULL OR refunded_at = '')",
        'failed' => "LOWER(COALESCE(payment_Status, '')) IN ('reject', 'rejected', 'expire')",
        'refunded' => "refunded_at IS NOT NULL AND refunded_at <> ''",
    ];
    if ($filter !== '') {
        if (isset($groups[$filter])) {
            $where .= ' AND ' . $groups[$filter];
        } else {
            $where .= " AND LOWER(COALESCE(payment_Status, '')) = :status";
            $params[':status'] = $filter;
        }
    }

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM Payment_report WHERE $where");
    $countStmt->execute($params);
    $totalItems = (int) $countStmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT id_order, price, Payment_Method, payment_Status, time, reconciled, refunded_at
        FROM Payment_report WHERE $where ORDER BY id DESC LIMIT :limit OFFSET :offset");
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value, PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', ($page - 1) * $limit, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // obj keeps the original row shape; meta is additive for the paged list.
    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => is_array($rows) ? $rows : [],
        'meta' => [
            'currentPage' => $page,
            'totalPages' => $totalItems > 0 ? (int) ceil($totalItems / $limit) : 0,
            'totalItems' => $totalItems,
            'limit' => $limit,
        ],
    ]);
}

/**
 * Representative context for the agent console.
 *
 * The caller row is re-read without the select cache so a role change applies
 * immediately, and only n/n2 pass. The sales bot is always looked up by the
 * authenticated user id, never by a client-supplied representative id.
 */
function mini_agent_context(): ?array
{
    global $pdo, $usercheck;

    $userId = is_scalar($usercheck['id'] ?? null) ? (string) $usercheck['id'] : '';
    if ($userId === '') {
        return null;
    }
    $user = select('user', '*', 'id', $userId, 'select', ['cache' => false]);
    if (!is_array($user) || !in_array((string) ($user['agent'] ?? 'f'), ['n', 'n2'], true)) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT * FROM botsaz WHERE id_user = ? LIMIT 1');
    $stmt->execute([$userId]);
    $botsaz = $stmt->fetch(PDO::FETCH_ASSOC);

    return [
        'user' => $user,
        'botsaz' => is_array($botsaz) ? $botsaz : null,
    ];
}

/**
 * Administrator context for admin_* handlers.
 *
 * Clones the agent fresh-read pattern: the token owner's user row and admin
 * row are re-read without the select cache so role/block changes apply
 * immediately. Only rule === 'administrator' passes in v1; the global
 * $usercheck row is never mutated, callers use the returned fresh user row.
 */
function mini_admin_context(): ?array   // null = not an administrator
{
    global $pdo, $usercheck;
    $userId = is_scalar($usercheck['id'] ?? null) ? (string) $usercheck['id'] : '';
    if ($userId === '') return null;              // token owner only (clone agent fresh-read)
    $user = select('user', '*', 'id', $userId, 'select', ['cache' => false]);
    if (!is_array($user)) return null;
    $admin = select('admin', '*', 'id_admin', $userId, 'select', ['cache' => false]);
    if (!is_array($admin) || (string) ($admin['rule'] ?? '') !== 'administrator') {
        return null;                              // fresh read: role changes apply now
    }
    return ['user' => $user, 'admin' => $admin];
}

function mini_admin_stats_overview(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM user');
    $stmt->execute();
    $users = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM invoice');
    $stmt->execute();
    $orders = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COALESCE(SUM(price), 0) FROM Payment_report WHERE payment_Status = 'paid'");
    $stmt->execute();
    $revenue = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM Payment_report WHERE Payment_Method = 'cart to cart' AND payment_Status = 'waiting' AND (bottype IS NULL OR bottype = '')");
    $stmt->execute();
    $pendingReceipts = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM invoice WHERE Status = 'active'");
    $stmt->execute();
    $servicesActive = (int) $stmt->fetchColumn();

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'users' => $users,
            'orders' => $orders,
            'revenue' => $revenue,
            'pending_receipts' => $pendingReceipts,
            'services_active' => $servicesActive,
        ],
    ]);
}

function mini_admin_user_summary(array $row): array
{
    return [
        'id' => (string) ($row['id'] ?? ''),
        'username' => (string) ($row['username'] ?? ''),
        'balance' => (int) ($row['Balance'] ?? 0),
        'agent' => (string) ($row['agent'] ?? ''),
        'user_status' => (string) ($row['User_Status'] ?? ''),
        'phone' => (string) ($row['number'] ?? ''),
        'register' => (int) ($row['register'] ?? 0),
    ];
}

function mini_admin_user_detail_dto(array $row): array
{
    $dto = mini_admin_user_summary($row);
    $dto['affiliatescount'] = (int) ($row['affiliatescount'] ?? 0);
    $dto['limitchangeloc'] = (int) ($row['limitchangeloc'] ?? 0);
    $dto['limit_usertest'] = (int) ($row['limit_usertest'] ?? 0);
    $dto['hide_panel'] = null;
    $dto['cardpayment'] = (string) ($row['cardpayment'] ?? '0') === '1';
    return $dto;
}

function mini_admin_receipt_summary(array $row): array
{
    return [
        'id_order' => (string) ($row['id_order'] ?? ''),
        'id_user' => (string) ($row['id_user'] ?? ''),
        'price' => (int) ($row['price'] ?? 0),
        'status' => (string) ($row['payment_Status'] ?? ''),
        'method' => (string) ($row['Payment_Method'] ?? ''),
        'time' => (string) ($row['time'] ?? ''),
        'id_invoice' => isset($row['id_invoice']) ? (string) $row['id_invoice'] : null,
        'has_media' => (int) ($row['has_media'] ?? 0) === 1,
        'receipt_type' => isset($row['receipt_type']) && $row['receipt_type'] !== '' ? (string) $row['receipt_type'] : null,
        'duplicate_of' => isset($row['receipt_duplicate_of_order_id']) && $row['receipt_duplicate_of_order_id'] !== '' ? (string) $row['receipt_duplicate_of_order_id'] : null,
        'match_type' => isset($row['receipt_duplicate_match_type']) && $row['receipt_duplicate_match_type'] !== '' ? (string) $row['receipt_duplicate_match_type'] : null,
        'ocr_status' => isset($row['receipt_ocr_status']) && $row['receipt_ocr_status'] !== '' ? (string) $row['receipt_ocr_status'] : null,
        'ocr_preview' => isset($row['receipt_ocr_preview']) && $row['receipt_ocr_preview'] !== '' ? (string) $row['receipt_ocr_preview'] : null,
    ];
}

function mini_admin_balance_log_item(array $row): array
{
    return [
        'time' => (string) ($row['created_at'] ?? ''),
        'amount' => (int) ($row['amount'] ?? 0),
        'before' => (int) ($row['balance_before'] ?? 0),
        'after' => (int) ($row['balance_after'] ?? 0),
        'source' => (string) ($row['source'] ?? ''),
        'reason' => isset($row['reason']) ? (string) $row['reason'] : null,
        'actor_id' => (string) ($row['actor_id'] ?? ''),
        'ref_id' => isset($row['ref_id']) ? (string) $row['ref_id'] : null,
    ];
}

function mini_admin_users_list(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    [$page, $limit] = mini_history_pagination($data, 10, 50);
    $offset = ($page - 1) * $limit;
    $targetUserId = mini_scalar_int($data, 'target_user_id', 0);
    if ($targetUserId < 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $q = trim(mini_scalar_str($data, 'q'));
    $phone = trim(mini_scalar_str($data, 'phone'));
    $uuid = trim(mini_scalar_str($data, 'uuid'));
    $status = trim(mini_scalar_str($data, 'status'));
    $agent = trim(mini_scalar_str($data, 'agent'));
    $customer = trim(mini_scalar_str($data, 'customer'));
    if (
        !in_array($status, ['', 'all', 'Active', 'block'], true)
        || !in_array($agent, ['', 'all', 'f', 'n', 'n2'], true)
        || !in_array($customer, ['', 'all', 'customer', 'notcustomer'], true)
    ) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $minBalanceRaw = trim(mini_scalar_str($data, 'min_balance'));
    $maxBalanceRaw = trim(mini_scalar_str($data, 'max_balance'));
    if (
        ($minBalanceRaw !== '' && preg_match('/^-?\d{1,18}$/', $minBalanceRaw) !== 1)
        || ($maxBalanceRaw !== '' && preg_match('/^-?\d{1,18}$/', $maxBalanceRaw) !== 1)
    ) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $minBalance = $minBalanceRaw === '' ? null : (int) $minBalanceRaw;
    $maxBalance = $maxBalanceRaw === '' ? null : (int) $maxBalanceRaw;
    if ($minBalance !== null && $maxBalance !== null && $minBalance > $maxBalance) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $clauses = [];
    $params = [];
    if ($targetUserId > 0) {
        $clauses[] = 'id = :target_user_id';
        $params[':target_user_id'] = (string) $targetUserId;
    }
    if ($q !== '') {
        $qPattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';
        $clauses[] = "(username LIKE :q_name ESCAPE '!' OR id LIKE :q_id ESCAPE '!')";
        $params[':q_name'] = $qPattern;
        $params[':q_id'] = $qPattern;
    }
    if ($phone !== '') {
        $clauses[] = 'number = :phone';
        $params[':phone'] = $phone;
    }
    if ($uuid !== '') {
        $clauses[] = 'id IN (SELECT DISTINCT id_user FROM invoice WHERE uuid = :uuid)';
        $params[':uuid'] = $uuid;
    }
    if ($status !== '' && $status !== 'all') {
        $clauses[] = 'User_Status = :status';
        $params[':status'] = $status;
    }
    if ($agent !== '' && $agent !== 'all') {
        $clauses[] = 'agent = :agent';
        $params[':agent'] = $agent;
    }
    if ($customer === 'customer') {
        $clauses[] = 'EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = u.id)';
    } elseif ($customer === 'notcustomer') {
        $clauses[] = 'NOT EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = u.id)';
    }
    if ($minBalance !== null) {
        $clauses[] = 'Balance >= :min_balance';
        $params[':min_balance'] = (string) $minBalance;
    }
    if ($maxBalance !== null) {
        $clauses[] = 'Balance <= :max_balance';
        $params[':max_balance'] = (string) $maxBalance;
    }
    $whereSql = $clauses === [] ? '' : ' WHERE ' . implode(' AND ', $clauses);

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM user u{$whereSql}");
    foreach ($params as $name => $value) {
        $stmt->bindValue($name, $value, PDO::PARAM_STR);
    }
    $stmt->execute();
    $total = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT id, username, Balance, agent, User_Status, number, register FROM user u{$whereSql} ORDER BY register DESC, id ASC LIMIT :limit OFFSET :offset");
    foreach ($params as $name => $value) {
        $stmt->bindValue($name, $value, PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = mini_admin_user_summary($row);
    }
    $pages = $total > 0 ? (int) ceil($total / $limit) : 0;

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ],
    ]);
}

function mini_admin_user_detail(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $targetUserId = mini_scalar_int($data, 'target_user_id', 0);
    if ($targetUserId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT id, username, Balance, agent, User_Status, number, register, affiliatescount, limitchangeloc, limit_usertest, cardpayment FROM user WHERE id = :target_user_id LIMIT 1');
    $stmt->bindValue(':target_user_id', (string) $targetUserId, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => mini_admin_user_detail_dto($row),
    ]);
}

function mini_admin_user_payments(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $targetUserId = mini_scalar_int($data, 'target_user_id', 0);
    if ($targetUserId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT id FROM user WHERE id = :target_user_id LIMIT 1');
    $stmt->bindValue(':target_user_id', (string) $targetUserId, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->fetchColumn() === false) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    [$page, $limit] = mini_history_pagination($data, 10, 50);
    $offset = ($page - 1) * $limit;
    $where = "id_user = :target_user_id AND (bottype IS NULL OR bottype = '')";

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM Payment_report WHERE {$where}");
    $stmt->bindValue(':target_user_id', (string) $targetUserId, PDO::PARAM_STR);
    $stmt->execute();
    $total = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT id_order, id_user, price, payment_Status, Payment_Method, time, id_invoice, (receipt_file_id IS NOT NULL AND receipt_file_id <> '') AS has_media FROM Payment_report WHERE {$where} ORDER BY id DESC LIMIT :limit OFFSET :offset");
    $stmt->bindValue(':target_user_id', (string) $targetUserId, PDO::PARAM_STR);
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = mini_admin_receipt_summary($row);
    }
    $pages = $total > 0 ? (int) ceil($total / $limit) : 0;

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ],
    ]);
}

function mini_admin_user_balance_log(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $targetUserId = mini_scalar_int($data, 'target_user_id', 0);
    if ($targetUserId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT id FROM user WHERE id = :target_user_id LIMIT 1');
    $stmt->bindValue(':target_user_id', (string) $targetUserId, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->fetchColumn() === false) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    [$page, $limit] = mini_history_pagination($data, 10, 50);
    $offset = ($page - 1) * $limit;
    $where = 'id_user = :target_user_id';

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM BalanceLog WHERE {$where}");
    $stmt->bindValue(':target_user_id', (string) $targetUserId, PDO::PARAM_STR);
    $stmt->execute();
    $total = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT created_at, amount, balance_before, balance_after, source, reason, actor_id, ref_id FROM BalanceLog WHERE {$where} ORDER BY id DESC LIMIT :limit OFFSET :offset");
    $stmt->bindValue(':target_user_id', (string) $targetUserId, PDO::PARAM_STR);
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = mini_admin_balance_log_item($row);
    }
    $pages = $total > 0 ? (int) ceil($total / $limit) : 0;

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ],
    ]);
}

/**
 * admin_user_balance_adjust = bot add/withdraw branch (addbalanceuser_/
 * lowbalanceuser_ via manual_balance_reason add|deduct): with a reason the
 * locked admin_manual_balance_add helper runs, without one addBalance +
 * log_balance_change directly; deduct always uses
 * admin_manual_balance_deduct (never a negative addBalance — addBalance is
 * positive-only). admin_balance_manual_credit below is the separate
 * mandatory-reason manual credit; the two endpoints do not overlap beyond
 * sharing the locked add helper when a reason is supplied here.
 */
function mini_admin_user_balance_adjust(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? $data['user_id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_user_balance_adjust', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $targetUserId = mini_scalar_int($data, 'target_user_id', 0);
    if ($targetUserId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $direction = trim(mini_scalar_str($data, 'direction'));
    if (!in_array($direction, ['add', 'deduct', 'zero'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $amount = mini_scalar_int($data, 'amount', 0);
    if ($direction !== 'zero' && $amount <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $reason = trim(mini_scalar_str($data, 'reason'));
    if (function_exists('mb_substr')) {
        $reason = mb_substr($reason, 0, 255);
    } else {
        $reason = substr($reason, 0, 255);
    }
    $targetId = (string) $targetUserId;

    $stmt = $pdo->prepare('SELECT id, Balance FROM user WHERE id = :target_user_id LIMIT 1');
    $stmt->bindValue(':target_user_id', (string) $targetUserId, PDO::PARAM_STR);
    $stmt->execute();
    $targetRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($targetRow)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    $before = (int) ($targetRow['Balance'] ?? 0);

    $delta = 0;
    $after = $before;
    $failureCode = '';
    if ($direction === 'add') {
        $delta = $amount;
        if ($reason !== '') {
            $result = admin_manual_balance_add($targetId, $amount, $reason, $actorId);
            if (!($result['ok'] ?? false)) {
                $failureCode = (string) ($result['code'] ?? 'error');
            } else {
                $after = (int) ($result['after'] ?? ($before + $amount));
            }
        } else {
            if ($before + $amount > 2147483647) {
                $failureCode = 'overflow';
            } else {
                addBalance($targetId, $amount);
                $after = $before + $amount;
                log_balance_change($targetId, $amount, $before, $after, 'manual', $reason, $actorId, '');
            }
        }
    } elseif ($direction === 'deduct') {
        $delta = -$amount;
        $result = admin_manual_balance_deduct($targetId, $amount, $reason, $actorId);
        if (!($result['ok'] ?? false)) {
            $failureCode = (string) ($result['code'] ?? 'error');
        } else {
            $after = (int) ($result['after'] ?? ($before - $amount));
        }
    } else {
        // direction 'zero' deducts the exact fresh balance through the deduct
        // path so a BalanceLog row is written (the bot zerobalance- shortcut
        // writes Balance=0 directly with no log — deliberate deviation); a
        // negative fresh balance is added back to exactly zero instead.
        $delta = -$before;
        $zeroReason = $reason !== '' ? $reason : 'zeroed by admin';
        if ($before === 0) {
            $after = 0;
        } elseif ($before > 0) {
            $result = admin_manual_balance_deduct($targetId, $before, $zeroReason, $actorId);
            if (!($result['ok'] ?? false)) {
                $failureCode = (string) ($result['code'] ?? 'error');
            } else {
                $after = (int) ($result['after'] ?? 0);
            }
        } else {
            $result = admin_manual_balance_add($targetId, -$before, $zeroReason, $actorId);
            if (!($result['ok'] ?? false)) {
                $failureCode = (string) ($result['code'] ?? 'error');
            } else {
                $after = (int) ($result['after'] ?? 0);
            }
        }
    }
    if ($failureCode !== '') {
        logApiRequest($headers, ['target_user_id' => $targetId, 'delta' => $delta, 'actor_id' => $actorId, 'result' => $failureCode], 'admin_user_balance_adjust');
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    logApiRequest($headers, ['target_user_id' => $targetId, 'delta' => $delta, 'actor_id' => $actorId], 'admin_user_balance_adjust');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['balance' => $after]]);
    mini_idempotency_store($pdo, $actorId, 'admin_user_balance_adjust', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * admin_balance_manual_credit = manual credit with mandatory reason: inserts
 * its own 'add balance by admin' Payment_report row via
 * admin_manual_balance_add and returns its ref. No receipt id is taken, so
 * this never claims a pre-existing Payment_report (that payment-claim manual
 * credit flow is a different bot branch and not this endpoint).
 */
function mini_admin_balance_manual_credit(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? $data['user_id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_balance_manual_credit', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $targetUserId = mini_scalar_int($data, 'target_user_id', 0);
    if ($targetUserId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $amount = mini_scalar_int($data, 'amount', 0);
    if ($amount <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $reason = trim(mini_scalar_str($data, 'reason'));
    if ($reason === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    if (function_exists('mb_substr')) {
        $reason = mb_substr($reason, 0, 255);
    } else {
        $reason = substr($reason, 0, 255);
    }
    $targetId = (string) $targetUserId;

    $stmt = $pdo->prepare('SELECT id, Balance FROM user WHERE id = :target_user_id LIMIT 1');
    $stmt->bindValue(':target_user_id', (string) $targetUserId, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->fetchColumn() === false) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $result = admin_manual_balance_add($targetId, $amount, $reason, $actorId);
    if (!($result['ok'] ?? false)) {
        $failureCode = (string) ($result['code'] ?? 'error');
        logApiRequest($headers, ['target_user_id' => $targetId, 'delta' => $amount, 'actor_id' => $actorId, 'result' => $failureCode], 'admin_balance_manual_credit');
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $balance = (int) ($result['after'] ?? 0);
    $ref = (string) ($result['ref'] ?? '');
    logApiRequest($headers, ['target_user_id' => $targetId, 'delta' => $amount, 'actor_id' => $actorId], 'admin_balance_manual_credit');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['balance' => $balance, 'ref' => $ref]]);
    mini_idempotency_store($pdo, $actorId, 'admin_balance_manual_credit', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * admin_user_block clones the bot block/unblock writes: acceptblock_
 * (admin.php:4482) writes User_Status='block'; unbanuserr_ (admin.php:4537-4538)
 * writes User_Status='Active' and resets description_blocking to a single
 * space. The bot prompt guards (already blocked / already Active) are
 * wizard-entry feedback, so this JSON handler performs the idempotent set
 * instead; the block-description wizard step has no frozen payload and is
 * not written here.
 */
function mini_admin_user_block(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? $data['user_id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_user_block', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $targetUserId = mini_scalar_int($data, 'target_user_id', 0);
    if ($targetUserId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    if (!is_scalar($data['block'] ?? null)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $block = filter_var(mini_scalar_str($data, 'block'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    if ($block === null) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $targetId = (string) $targetUserId;

    $stmt = $pdo->prepare('SELECT id FROM user WHERE id = :target_user_id LIMIT 1');
    $stmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->fetchColumn() === false) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $userStatus = $block ? 'block' : 'Active';
    if ($block) {
        $stmt = $pdo->prepare('UPDATE user SET User_Status = :user_status WHERE id = :target_user_id');
    } else {
        $stmt = $pdo->prepare("UPDATE user SET User_Status = :user_status, description_blocking = ' ' WHERE id = :target_user_id");
    }
    $stmt->bindValue(':user_status', $userStatus, PDO::PARAM_STR);
    $stmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->rowCount() !== 1) {
        // Race guard: no CLIENT_FOUND_ROWS is configured, so rowCount 0 with a
        // live row means the value was already set; only a vanished row is 404.
        $checkStmt = $pdo->prepare('SELECT id FROM user WHERE id = :target_user_id LIMIT 1');
        $checkStmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
        $checkStmt->execute();
        if ($checkStmt->fetchColumn() === false) {
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }
    }
    clearSelectCache('user');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['user_status' => $userStatus]]);
    mini_idempotency_store($pdo, $actorId, 'admin_user_block', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * admin_user_verify clones verify_ (admin.php:4504, writes user.verify='1')
 * and unverify- (admin.php:4509, writes user.verify='0'). The frozen obj is
 * {number}: it returns the target's current number unchanged, because the
 * bot verify branches never touch the number column (the confirmed-by-admin
 * number sentinel belongs to confirmnumber_, see below).
 */
function mini_admin_user_verify(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? $data['user_id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_user_verify', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $targetUserId = mini_scalar_int($data, 'target_user_id', 0);
    if ($targetUserId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    if (!is_scalar($data['verified'] ?? null)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $verified = filter_var(mini_scalar_str($data, 'verified'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    if ($verified === null) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $targetId = (string) $targetUserId;

    $stmt = $pdo->prepare('SELECT id, number FROM user WHERE id = :target_user_id LIMIT 1');
    $stmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
    $stmt->execute();
    $targetRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($targetRow)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    $number = (string) ($targetRow['number'] ?? '');

    $verifyValue = $verified ? '1' : '0';
    $stmt = $pdo->prepare('UPDATE user SET verify = :verify WHERE id = :target_user_id');
    $stmt->bindValue(':verify', $verifyValue, PDO::PARAM_STR);
    $stmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->rowCount() !== 1) {
        // Race guard: rowCount 0 with a live row means the flag was already
        // set; only a vanished row is a 404.
        $checkStmt = $pdo->prepare('SELECT id FROM user WHERE id = :target_user_id LIMIT 1');
        $checkStmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
        $checkStmt->execute();
        if ($checkStmt->fetchColumn() === false) {
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }
    }
    clearSelectCache('user');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['number' => $number]]);
    mini_idempotency_store($pdo, $actorId, 'admin_user_verify', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * admin_user_confirm_phone clones confirmnumber_ (admin.php:4544), which
 * writes the accepted-phone sentinel to user.number verbatim (sic,
 * 'confrim number by admin'; mini_user_info displays it as the
 * confirmed-by-admin label). roll_Status is a separate display field and is
 * not written, matching the bot branch.
 */
function mini_admin_user_confirm_phone(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? $data['user_id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_user_confirm_phone', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $targetUserId = mini_scalar_int($data, 'target_user_id', 0);
    if ($targetUserId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $targetId = (string) $targetUserId;

    $stmt = $pdo->prepare('SELECT id FROM user WHERE id = :target_user_id LIMIT 1');
    $stmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->fetchColumn() === false) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $confirmedNumber = 'confrim number by admin';
    $stmt = $pdo->prepare('UPDATE user SET number = :number WHERE id = :target_user_id');
    $stmt->bindValue(':number', $confirmedNumber, PDO::PARAM_STR);
    $stmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->rowCount() !== 1) {
        $checkStmt = $pdo->prepare('SELECT id FROM user WHERE id = :target_user_id LIMIT 1');
        $checkStmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
        $checkStmt->execute();
        if ($checkStmt->fetchColumn() === false) {
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }
    }
    clearSelectCache('user');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['number' => $confirmedNumber]]);
    mini_idempotency_store($pdo, $actorId, 'admin_user_confirm_phone', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * admin_user_affiliates_remove clones the bulk branch removeaffiliateuser-
 * (admin.php:4650-4654): the target is the referrer; its affiliatescount is
 * reset to '0' and every referred user is detached (affiliates='0'). The
 * single-detach removeaffiliate- branch has no frozen endpoint and is not
 * implemented here. This bulk detach is irreversible (the original referrer
 * ids are lost), so it carries the supplemental audit entry of the
 * destructive set — target and actor identifiers only.
 */
function mini_admin_user_affiliates_remove(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? $data['user_id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_user_affiliates_remove', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $targetUserId = mini_scalar_int($data, 'target_user_id', 0);
    if ($targetUserId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $targetId = (string) $targetUserId;

    $stmt = $pdo->prepare('SELECT id FROM user WHERE id = :target_user_id LIMIT 1');
    $stmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->fetchColumn() === false) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    // The two writes are one bulk detach: keep them atomic so a failure
    // between them cannot leave the count reset with referrals attached.
    $pdo->beginTransaction();
    $stmt = $pdo->prepare("UPDATE user SET affiliatescount = '0' WHERE id = :target_user_id");
    $stmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->rowCount() !== 1) {
        $checkStmt = $pdo->prepare('SELECT id FROM user WHERE id = :target_user_id LIMIT 1');
        $checkStmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
        $checkStmt->execute();
        if ($checkStmt->fetchColumn() === false) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }
    }
    // Bulk detach: zero changed rows here is legitimate (no referrals).
    $stmt = $pdo->prepare("UPDATE user SET affiliates = '0' WHERE affiliates = :target_user_id");
    $stmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
    $stmt->execute();
    $pdo->commit();
    clearSelectCache('user');
    logApiRequest($headers, ['target_user_id' => $targetId, 'actor_id' => $actorId], 'admin_user_affiliates_remove');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['affiliatescount' => 0]]);
    mini_idempotency_store($pdo, $actorId, 'admin_user_affiliates_remove', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * admin_user_location_limit clones the per-user set branch
 * changeloclimitbyuser_ -> getlimitchangenewbyuser (admin.php:10602-10619):
 * the submitted digits overwrite user.limitchangeloc directly — the column is
 * the used-count counter the user bot enforces against setting.limitnumber,
 * so the frozen limit is written verbatim (no increment, no clamp here).
 */
function mini_admin_user_location_limit(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? $data['user_id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_user_location_limit', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $targetUserId = mini_scalar_int($data, 'target_user_id', 0);
    if ($targetUserId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    if (!is_scalar($data['limit'] ?? null)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $limit = mini_scalar_int($data, 'limit', 0);
    if ($limit < 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $targetId = (string) $targetUserId;

    $stmt = $pdo->prepare('SELECT id FROM user WHERE id = :target_user_id LIMIT 1');
    $stmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->fetchColumn() === false) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('UPDATE user SET limitchangeloc = :limit WHERE id = :target_user_id');
    $stmt->bindValue(':limit', (string) $limit, PDO::PARAM_STR);
    $stmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->rowCount() !== 1) {
        $checkStmt = $pdo->prepare('SELECT id FROM user WHERE id = :target_user_id LIMIT 1');
        $checkStmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
        $checkStmt->execute();
        if ($checkStmt->fetchColumn() === false) {
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }
    }
    clearSelectCache('user');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['limit' => $limit]]);
    mini_idempotency_store($pdo, $actorId, 'admin_user_location_limit', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * admin_user_hide_panel clones getuserhide (admin.php:9022-9037, appends the
 * user id to the panel's marzban_panel.hide_user JSON list) and
 * getuserhideforremove (admin.php:9041-9068, removes it). The storage is
 * panel-scoped, so panel_name is required alongside the frozen scalars
 * (inventory amendment (1)); entries are compared as strings, appends are
 * deduped, and both directions are idempotent sets.
 */
function mini_admin_user_hide_panel(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? $data['user_id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_user_hide_panel', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $targetUserId = mini_scalar_int($data, 'target_user_id', 0);
    if ($targetUserId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    if (!is_scalar($data['hidden'] ?? null)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $hidden = filter_var(mini_scalar_str($data, 'hidden'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    if ($hidden === null) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $panelName = trim(mini_scalar_str($data, 'panel_name'));
    if ($panelName === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $targetId = (string) $targetUserId;
    $targetIdStr = $targetId;

    $stmt = $pdo->prepare('SELECT id FROM user WHERE id = :target_user_id LIMIT 1');
    $stmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->fetchColumn() === false) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT name_panel, hide_user FROM marzban_panel WHERE name_panel = :panel_name LIMIT 1');
    $stmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
    $stmt->execute();
    $panelRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($panelRow)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $storedHideUser = $panelRow['hide_user'] ?? null;
    $decodedList = [];
    if (is_string($storedHideUser) && $storedHideUser !== '') {
        $decoded = json_decode($storedHideUser, true);
        if (is_array($decoded)) {
            $decodedList = $decoded;
        }
    }
    $hiddenListNormalized = [];
    foreach ($decodedList as $hiddenEntry) {
        if (is_scalar($hiddenEntry)) {
            $hiddenListNormalized[] = (string) $hiddenEntry;
        }
    }
    $originalList = $hiddenListNormalized;
    if ($hidden) {
        if (!in_array($targetIdStr, $hiddenListNormalized, true)) {
            $hiddenListNormalized[] = $targetIdStr;
        }
    } else {
        $hiddenListNormalized = array_values(array_filter($hiddenListNormalized, static function ($entry) use ($targetIdStr) {
            return $entry !== $targetIdStr;
        }));
    }

    // Skip the write when the effective list is unchanged (idempotent
    // re-hide / re-unhide); the panel row was already existence-checked.
    if ($hiddenListNormalized !== $originalList) {
        $stmt = $pdo->prepare('UPDATE marzban_panel SET hide_user = :hide_user WHERE name_panel = :panel_name');
        $stmt->bindValue(':hide_user', json_encode($hiddenListNormalized), PDO::PARAM_STR);
        $stmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
        $stmt->execute();
        if ($stmt->rowCount() !== 1) {
            $checkStmt = $pdo->prepare('SELECT name_panel FROM marzban_panel WHERE name_panel = :panel_name LIMIT 1');
            $checkStmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
            $checkStmt->execute();
            if ($checkStmt->fetchColumn() === false) {
                http_response_code(404);
                echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
                return;
            }
        }
        clearSelectCache('marzban_panel');
    }
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['hidden' => $hidden]]);
    mini_idempotency_store($pdo, $actorId, 'admin_user_hide_panel', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * admin_user_send_message adapts the sendmessageuser_ wizard
 * (admin.php:1725-1781) to a single JSON call: the bot resolves the target
 * from step state and DMs it directly with no DB row written; here the
 * target is validated up front (404 when unknown) and the text is delivered
 * through the same sendmessage helper. The photo and reply-button variants
 * have no frozen payload and stay bot-only; the message body is never passed
 * to any audit logging.
 */
function mini_admin_user_send_message(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? $data['user_id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_user_send_message', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $targetUserId = mini_scalar_int($data, 'target_user_id', 0);
    if ($targetUserId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $text = mini_scalar_str($data, 'text');
    $textLength = function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);
    if (trim($text) === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    if ($textLength > 4096) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $targetId = (string) $targetUserId;

    $stmt = $pdo->prepare('SELECT id FROM user WHERE id = :target_user_id LIMIT 1');
    $stmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->fetchColumn() === false) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $sendResult = sendmessage($targetId, $text, null, 'HTML');
    if (!is_array($sendResult) || !($sendResult['ok'] ?? false)) {
        // Nothing is stored on send failure, so the same key may retry.
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'send_failed', 'obj' => []]);
        return;
    }
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['sent' => true]]);
    mini_idempotency_store($pdo, $actorId, 'admin_user_send_message', $idemKey, $responseJson);
    echo $responseJson;
}

function mini_admin_service_summary(array $row): array
{
    return [
        'id_invoice' => (string) ($row['id_invoice'] ?? ''),
        'username' => (string) ($row['username'] ?? ''),
        'id_user' => (string) ($row['id_user'] ?? ''),
        'status' => (string) ($row['Status'] ?? ''),
        'location' => (string) ($row['Service_location'] ?? ''),
        'product' => (string) ($row['name_product'] ?? ''),
        'price' => (int) ($row['price_product'] ?? 0),
        'time_sell' => (string) ($row['time_sell'] ?? ''),
        'note' => (string) ($row['note'] ?? ''),
    ];
}

function mini_admin_service_detail_dto(array $row): array
{
    $dto = mini_admin_service_summary($row);
    $dto['volume'] = (string) ($row['Volume'] ?? '');
    $dto['service_time'] = (string) ($row['Service_time'] ?? '');
    // Read-only auto-renew state: display fields only, never panel credentials.
    $spec = json_decode((string) ($row['auto_extend_spec'] ?? ''), true);
    $spec = is_array($spec) ? $spec : [];
    $dto['auto_extend'] = [
        'enabled' => (string) ($row['auto_extend'] ?? '0') === '1',
        'spec' => [
            'volume_gb' => isset($spec['volume']) ? (int) $spec['volume'] : null,
            'days' => isset($spec['days']) ? (int) $spec['days'] : null,
            'product_id' => (string) ($spec['code_product'] ?? ''),
            'product_name' => (string) ($spec['name_product'] ?? ''),
            'price' => isset($spec['price']) ? (int) $spec['price'] : null,
            'renew_at_any_price' => !isset($spec['price_lock']) || (int) $spec['price_lock'] === 1,
        ],
        'retries' => autoExtendRetryLimit($row),
        'attempts' => (int) ($row['auto_extend_attempts'] ?? 0),
        'last_attempt_at' => (int) ($row['auto_extend_last_attempt'] ?? 0),
    ];
    return $dto;
}

function mini_admin_services_list(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    [$page, $limit] = mini_history_pagination($data, 10, 50);
    $offset = ($page - 1) * $limit;
    $q = trim(mini_scalar_str($data, 'q'));
    $status = trim(mini_scalar_str($data, 'status'));

    $clauses = [];
    $params = [];
    if ($q !== '') {
        $qPattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';
        $clauses[] = "(username LIKE :q_name ESCAPE '!' OR note LIKE :q_note ESCAPE '!' OR id_invoice LIKE :q_id ESCAPE '!')";
        $params[':q_name'] = $qPattern;
        $params[':q_note'] = $qPattern;
        $params[':q_id'] = $qPattern;
    }
    if ($status !== '') {
        $clauses[] = 'Status = :status';
        $params[':status'] = $status;
    }
    $whereSql = $clauses === [] ? '' : ' WHERE ' . implode(' AND ', $clauses);

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM invoice{$whereSql}");
    foreach ($params as $name => $value) {
        $stmt->bindValue($name, $value, PDO::PARAM_STR);
    }
    $stmt->execute();
    $total = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT id_invoice, username, id_user, Status, Service_location, name_product, price_product, time_sell, note FROM invoice{$whereSql} ORDER BY time_sell DESC, id_invoice ASC LIMIT :limit OFFSET :offset");
    foreach ($params as $name => $value) {
        $stmt->bindValue($name, $value, PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = mini_admin_service_summary($row);
    }
    $pages = $total > 0 ? (int) ceil($total / $limit) : 0;

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ],
    ]);
}

function mini_admin_service_detail(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    // id_invoice is a varchar token column (db/tables/invoice.php), so the
    // positivity check here is a non-empty scalar, not an int cast.
    $idInvoice = trim(mini_scalar_str($data, 'id_invoice'));
    if ($idInvoice === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    // R-08: the auto-extend columns feed the read-only DTO section.
    $stmt = $pdo->prepare('SELECT id_invoice, username, id_user, Status, Service_location, name_product, price_product, time_sell, note, Volume, Service_time, auto_extend, auto_extend_spec, auto_extend_retries, auto_extend_attempts, auto_extend_last_attempt FROM invoice WHERE id_invoice = :id_invoice LIMIT 1');
    $stmt->bindValue(':id_invoice', $idInvoice, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => mini_admin_service_detail_dto($row),
    ]);
}

/**
 * admin_service_extend clones the bot admin extend (confirmserivceadmin-,
 * admin.php:9432) under controller amendment (6): panel-first. The panel
 * extend call runs before any local invoice/service_other write, so a panel
 * failure is a 502 with no local change. No pre-write is needed to feed the
 * panel call: ManagePanel::extend() consumes its $new_limit/$time_day scalar
 * arguments directly (panels.php:195,233,236) and never reads the invoice
 * Volume/Service_time columns. On success the bot's local elements apply:
 * absolute Volume/Service_time set, name_product kept, price_product=0,
 * service_other extend_user_by_admin paid row for the acting admin, and
 * invoice Status=active.
 */
function mini_admin_service_extend(array $data, string $method): void
{
    global $pdo, $headers, $ManagePanel;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? $data['user_id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_service_extend', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $idInvoice = trim(mini_scalar_str($data, 'id_invoice'));
    if ($idInvoice === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $volumeGb = mini_scalar_int($data, 'volume_gb', 0);
    $days = mini_scalar_int($data, 'days', 0);
    if ($volumeGb < 0 || $days < 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    if ($volumeGb === 0 && $days === 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT id_invoice, username, Service_location, Status, name_product, auto_extend_attempts, auto_extend_last_attempt, auto_extend_tech_started_at, auto_extend_next_retry_at FROM invoice WHERE id_invoice = :id_invoice LIMIT 1');
    $stmt->bindValue(':id_invoice', $idInvoice, PDO::PARAM_STR);
    $stmt->execute();
    $invoiceRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($invoiceRow)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    $normalizedStatus = strtolower(trim((string) ($invoiceRow['Status'] ?? '')));
    if (strpos($normalizedStatus, 'removeby') === 0) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    if (!in_array((string) ($invoiceRow['Status'] ?? ''), ['active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $panelName = (string) ($invoiceRow['Service_location'] ?? '');
    $invoiceUsername = (string) ($invoiceRow['username'] ?? '');
    $stmt = $pdo->prepare('SELECT name_panel, code_panel, Methodextend FROM marzban_panel WHERE name_panel = :panel_name LIMIT 1');
    $stmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
    $stmt->execute();
    $panelRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($panelRow)) {
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'panel_not_found', 'obj' => []]);
        return;
    }

    try {
        $extend = $ManagePanel->extend($panelRow['Methodextend'] ?? '', $volumeGb, $days, $invoiceUsername, 'custom_volume', $panelRow['code_panel'] ?? '');
    } catch (Throwable $e) {
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'extend_failed', 'obj' => []]);
        return;
    }
    if (!is_array($extend) || ($extend['status'] ?? false) == false) {
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'extend_failed', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('UPDATE invoice SET name_product = :name_product, price_product = :price_product, Volume = :volume, Service_time = :service_time, Status = :status WHERE id_invoice = :id_invoice');
    $stmt->execute([
        ':name_product' => (string) ($invoiceRow['name_product'] ?? ''),
        ':price_product' => '0',
        ':volume' => (string) $volumeGb,
        ':service_time' => (string) $days,
        ':status' => 'active',
        ':id_invoice' => $idInvoice,
    ]);
    resetAutoExtendRetryBudget($idInvoice, $invoiceRow);
    $value = $volumeGb . "_" . $days;
    $stmt = $pdo->prepare('INSERT IGNORE INTO service_other (id_user, username, value, type, time, price, output, status) VALUES (:id_user, :username, :value, :type, :time, :price, :output, :status)');
    $stmt->execute([
        ':id_user' => $actorId,
        ':username' => $invoiceUsername,
        ':value' => $value,
        ':type' => 'extend_user_by_admin',
        ':time' => date('Y/m/d H:i:s'),
        ':price' => '0',
        ':output' => json_encode($extend),
        ':status' => 'paid',
    ]);
    bustPanelDataCache($panelName, $invoiceUsername);
    clearSelectCache('invoice');
    logApiRequest($headers, ['id_invoice' => $idInvoice, 'volume_gb' => $volumeGb, 'days' => $days, 'actor_id' => $actorId], 'admin_service_extend');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['id_invoice' => $idInvoice, 'status' => 'active']]);
    mini_idempotency_store($pdo, $actorId, 'admin_service_extend', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * admin_service_disable clones the bot single-invoice toggle
 * (confirmaccountdisableadmin_, admin.php:10853): panel Change_status first
 * (only when a toggle is needed to reach the requested direction), then the
 * local invoice Status is derived from the re-read panel status — active
 * stays/rereads active, anything else becomes disablebyadmin. A panel
 * Unsuccessful is a 502 with no local write.
 */
function mini_admin_service_disable(array $data, string $method): void
{
    global $pdo, $headers, $ManagePanel;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? $data['user_id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_service_disable', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $idInvoice = trim(mini_scalar_str($data, 'id_invoice'));
    if ($idInvoice === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    if (!is_scalar($data['disabled'] ?? null)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $disabled = filter_var(mini_scalar_str($data, 'disabled'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    if ($disabled === null) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT id_invoice, username, Service_location, Status FROM invoice WHERE id_invoice = :id_invoice LIMIT 1');
    $stmt->bindValue(':id_invoice', $idInvoice, PDO::PARAM_STR);
    $stmt->execute();
    $invoiceRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($invoiceRow)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    $normalizedStatus = strtolower(trim((string) ($invoiceRow['Status'] ?? '')));
    if (strpos($normalizedStatus, 'removeby') === 0) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $panelName = (string) ($invoiceRow['Service_location'] ?? '');
    $invoiceUsername = (string) ($invoiceRow['username'] ?? '');
    try {
        $preRead = $ManagePanel->DataUser($panelName, $invoiceUsername);
    } catch (Throwable $e) {
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'panel_failed', 'obj' => []]);
        return;
    }
    $panelStatus = is_array($preRead) ? (string) ($preRead['status'] ?? '') : '';
    if (!is_array($preRead) || $panelStatus === 'Unsuccessful') {
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'panel_failed', 'obj' => []]);
        return;
    }
    if ($panelStatus === 'on_hold') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    if ($disabled) {
        if ($panelStatus === 'active') {
            try {
                $changeOut = $ManagePanel->Change_status($invoiceUsername, $panelName);
                if (!is_array($changeOut) || empty($changeOut['status']) || $changeOut['status'] === 'Unsuccessful' || $changeOut['status'] === false) {
                    http_response_code(502);
                    echo json_encode(['status' => false, 'msg' => 'panel_failed', 'obj' => []]);
                    return;
                }
                $postRead = $ManagePanel->DataUser($panelName, $invoiceUsername);
            } catch (Throwable $e) {
                http_response_code(502);
                echo json_encode(['status' => false, 'msg' => 'panel_failed', 'obj' => []]);
                return;
            }
            $panelStatus = is_array($postRead) ? (string) ($postRead['status'] ?? '') : '';
        }
    } else {
        if ($panelStatus !== 'active') {
            try {
                $changeOut = $ManagePanel->Change_status($invoiceUsername, $panelName);
                if (!is_array($changeOut) || empty($changeOut['status']) || $changeOut['status'] === 'Unsuccessful' || $changeOut['status'] === false) {
                    http_response_code(502);
                    echo json_encode(['status' => false, 'msg' => 'panel_failed', 'obj' => []]);
                    return;
                }
                $postRead = $ManagePanel->DataUser($panelName, $invoiceUsername);
            } catch (Throwable $e) {
                http_response_code(502);
                echo json_encode(['status' => false, 'msg' => 'panel_failed', 'obj' => []]);
                return;
            }
            $panelStatus = is_array($postRead) ? (string) ($postRead['status'] ?? '') : '';
        }
    }

    $invoiceStatus = ($panelStatus === 'active') ? 'active' : 'disablebyadmin';
    $stmt = $pdo->prepare('UPDATE invoice SET Status = :status WHERE id_invoice = :id_invoice');
    $stmt->bindValue(':status', $invoiceStatus, PDO::PARAM_STR);
    $stmt->bindValue(':id_invoice', $idInvoice, PDO::PARAM_STR);
    $stmt->execute();
    bustPanelDataCache($panelName, $invoiceUsername);
    clearSelectCache('invoice');
    logApiRequest($headers, ['id_invoice' => $idInvoice, 'disabled' => $disabled, 'actor_id' => $actorId], 'admin_service_disable');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['status' => $invoiceStatus]]);
    mini_idempotency_store($pdo, $actorId, 'admin_service_disable', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * admin_service_remove is the soft branch of the bot remove family
 * (removeservice-, admin.php:4655). Per R5 it keeps the safer Task-3 M4
 * panel gate plus the refundable-set conditional UPDATE instead of the
 * bot's unconditional status write. FinalFix claim-first: the conditional
 * UPDATE runs first inside a transaction (a claim-loss 409 has no panel
 * side effect); RemoveUser runs in the same transaction and a panel
 * failure rolls back to a 502 {panel_removed:false}. No refund is issued.
 */
function mini_admin_service_remove(array $data, string $method): void
{
    global $pdo, $headers, $ManagePanel;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? $data['user_id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_service_remove', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $idInvoice = trim(mini_scalar_str($data, 'id_invoice'));
    if ($idInvoice === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT id_invoice, username, Service_location FROM invoice WHERE id_invoice = :id_invoice LIMIT 1');
    $stmt->bindValue(':id_invoice', $idInvoice, PDO::PARAM_STR);
    $stmt->execute();
    $invoiceRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($invoiceRow)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $panelName = (string) ($invoiceRow['Service_location'] ?? '');
    $invoiceUsername = (string) ($invoiceRow['username'] ?? '');

    // FinalFix claim-first: the conditional UPDATE runs inside the
    // transaction BEFORE any panel side effect, so a claim-loss 409 never
    // deletes the panel user. RemoveUser (M4 proceed predicate) runs in
    // the same transaction (mirroring remove+refund); a non-proceed
    // result or a throwable rolls the claim back.
    $ownTx = !$pdo->inTransaction();
    try {
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        $claim = $pdo->prepare("UPDATE invoice SET Status = 'removebyadmin' WHERE id_invoice = ? AND Status IN ('active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold', 'disablebyadmin')");
        $claim->bindValue(1, $idInvoice, PDO::PARAM_STR);
        $claim->execute();
        clearSelectCache('invoice');
        if ($claim->rowCount() !== 1) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            clearSelectCache('invoice');
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'already_removed', 'obj' => []]);
            return;
        }
        try {
            $res = $ManagePanel->RemoveUser($panelName, $invoiceUsername);
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            clearSelectCache('invoice');
            http_response_code(502);
            echo json_encode(['status' => false, 'msg' => 'panel_failed', 'obj' => ['panel_removed' => false]]);
            return;
        }
        $removedPanel = is_array($res) && !empty($res['status']) && $res['status'] !== 'Unsuccessful' && $res['status'] !== false;
        $notFoundOnPanel = is_array($res) && stripos((string) ($res['msg'] ?? ''), 'not found') !== false;
        $status404OnPanel = is_array($res) && stripos((string) ($res['msg'] ?? ''), '404') !== false;
        if (!$removedPanel && !$notFoundOnPanel && !$status404OnPanel) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            clearSelectCache('invoice');
            http_response_code(502);
            echo json_encode(['status' => false, 'msg' => 'panel_failed', 'obj' => ['panel_removed' => false]]);
            return;
        }
        if ($ownTx) {
            $pdo->commit();
        }
    } catch (Throwable $removeError) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        clearSelectCache('invoice');
        error_log('admin_service_remove failed: ' . $removeError->getMessage() . '; invoice=' . $idInvoice);
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'panel_failed', 'obj' => ['panel_removed' => false]]);
        return;
    }

    bustPanelDataCache($panelName, $invoiceUsername);
    clearSelectCache('invoice');
    logApiRequest($headers, ['id_invoice' => $idInvoice, 'actor_id' => $actorId], 'admin_service_remove');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['status' => 'removebyadmin']]);
    mini_idempotency_store($pdo, $actorId, 'admin_service_remove', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * admin_service_remove_refund clones the bot removeserviceandback-
 * transaction (admin.php:4664-4750): refundable-set check, DataUser
 * prechecks (User not found -> 404, Unsuccessful -> 502, both before any
 * write), normalize_non_negative_amount(price_product) with null -> 422
 * pre-transaction, then the atomic claim UPDATE gates exactly one refund.
 * Per R5 the claim additionally carries the main-bot bottype predicate
 * (documented deviation: the bot claim at admin.php:4696 has none).
 * RemoveUser Unsuccessful is the only panel shape that rolls back; any
 * throwable rolls back to a 502. The payer is locked FOR UPDATE, credited
 * via addBalance, and logged via log_balance_change ('refund').
 */
function mini_admin_service_remove_refund(array $data, string $method): void
{
    global $pdo, $headers, $ManagePanel;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? $data['user_id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_service_remove_refund', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $idInvoice = trim(mini_scalar_str($data, 'id_invoice'));
    if ($idInvoice === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT id_invoice, username, id_user, Status, Service_location, price_product, bottype FROM invoice WHERE id_invoice = :id_invoice LIMIT 1');
    $stmt->bindValue(':id_invoice', $idInvoice, PDO::PARAM_STR);
    $stmt->execute();
    $invoiceRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($invoiceRow)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $refundableInvoiceStatuses = ['active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold', 'disablebyadmin'];
    $invoiceStatus = strtolower(trim((string) ($invoiceRow['Status'] ?? '')));
    if (!in_array($invoiceStatus, $refundableInvoiceStatuses, true)) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'already_removed', 'obj' => []]);
        return;
    }

    $panelName = (string) ($invoiceRow['Service_location'] ?? '');
    $invoiceUsername = (string) ($invoiceRow['username'] ?? '');
    $payerId = (string) ($invoiceRow['id_user'] ?? '');
    try {
        $dataUserOut = $ManagePanel->DataUser($panelName, $invoiceUsername);
    } catch (Throwable $e) {
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'panel_failed', 'obj' => []]);
        return;
    }
    if (!is_array($dataUserOut) || (($dataUserOut['msg'] ?? '') === 'User not found')) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    if (($dataUserOut['status'] ?? '') == "Unsuccessful") {
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'panel_failed', 'obj' => []]);
        return;
    }

    $refundAmount = normalize_non_negative_amount($invoiceRow['price_product'] ?? null);
    if ($refundAmount === null) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $ownTx = !$pdo->inTransaction();
    try {
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        $claim = $pdo->prepare("UPDATE invoice SET Status = 'removebyadmin' WHERE id_invoice = ? AND Status IN ('active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold', 'disablebyadmin') AND (bottype IS NULL OR bottype = '')");
        $claim->bindValue(1, $idInvoice, PDO::PARAM_STR);
        $claim->execute();
        clearSelectCache('invoice');
        if ($claim->rowCount() !== 1) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            clearSelectCache('invoice');
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'already_removed', 'obj' => []]);
            return;
        }
        $removeResult = $ManagePanel->RemoveUser($panelName, $invoiceUsername);
        if (is_array($removeResult) && ($removeResult['status'] ?? '') == "Unsuccessful") {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            clearSelectCache('invoice');
            http_response_code(502);
            echo json_encode(['status' => false, 'msg' => 'panel_failed', 'obj' => []]);
            return;
        }
        $lock = $pdo->prepare("SELECT Balance FROM user WHERE id = ? FOR UPDATE");
        $lock->bindValue(1, $payerId, PDO::PARAM_STR);
        $lock->execute();
        $lockedUser = $lock->fetch(PDO::FETCH_ASSOC);
        if (!is_array($lockedUser)) {
            throw new RuntimeException('refund target user not found');
        }
        $balanceBefore = intval($lockedUser['Balance'] ?? 0);
        if ($balanceBefore + $refundAmount > 2147483647) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            clearSelectCache('invoice');
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        addBalance($payerId, $refundAmount);
        if ($refundAmount > 0) {
            log_balance_change((string) $payerId, $refundAmount, $balanceBefore, $balanceBefore + $refundAmount, 'refund', 'Service removed and refunded by administrator', $actorId, $idInvoice);
        }
        if ($ownTx) {
            $pdo->commit();
        }
    } catch (Throwable $refundError) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        clearSelectCache('invoice');
        error_log('admin_service_remove_refund failed: ' . $refundError->getMessage() . '; invoice=' . $idInvoice);
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'refund_failed', 'obj' => []]);
        return;
    }

    bustPanelDataCache($panelName, $invoiceUsername);
    clearSelectCache('invoice');
    logApiRequest($headers, ['id_invoice' => $idInvoice, 'refunded' => $refundAmount, 'target_user_id' => $payerId, 'actor_id' => $actorId], 'admin_service_remove_refund');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['status' => 'removebyadmin', 'refunded' => $refundAmount]]);
    mini_idempotency_store($pdo, $actorId, 'admin_service_remove_refund', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * admin_service_hard_delete is panel-first per spec §B.4: RemoveUser always
 * runs first (M5) under the Task-3 M4 proceed predicate, a panel failure is
 * a 502 with the row kept, and only then is the invoice row deleted. This
 * deliberately does not clone the bot confirmremovefulls- variant
 * (admin.php:10893), which deletes without any panel call.
 */
function mini_admin_service_hard_delete(array $data, string $method): void
{
    global $pdo, $headers, $ManagePanel;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? $data['user_id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_service_hard_delete', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $idInvoice = trim(mini_scalar_str($data, 'id_invoice'));
    if ($idInvoice === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT id_invoice, username, Service_location FROM invoice WHERE id_invoice = :id_invoice LIMIT 1');
    $stmt->bindValue(':id_invoice', $idInvoice, PDO::PARAM_STR);
    $stmt->execute();
    $invoiceRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($invoiceRow)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $panelName = (string) ($invoiceRow['Service_location'] ?? '');
    $invoiceUsername = (string) ($invoiceRow['username'] ?? '');
    try {
        $res = $ManagePanel->RemoveUser($panelName, $invoiceUsername);
    } catch (Throwable $e) {
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'panel_failed', 'obj' => []]);
        return;
    }
    $removedPanel = is_array($res) && !empty($res['status']) && $res['status'] !== 'Unsuccessful' && $res['status'] !== false;
    $notFoundOnPanel = is_array($res) && stripos((string) ($res['msg'] ?? ''), 'not found') !== false;
    $status404OnPanel = is_array($res) && stripos((string) ($res['msg'] ?? ''), '404') !== false;
    if (!$removedPanel && !$notFoundOnPanel && !$status404OnPanel) {
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'panel_failed', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare("DELETE FROM invoice WHERE id_invoice = ?");
    $stmt->bindValue(1, $idInvoice, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->rowCount() !== 1) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'already_removed', 'obj' => []]);
        return;
    }

    bustPanelDataCache($panelName, $invoiceUsername);
    clearSelectCache('invoice');
    logApiRequest($headers, ['id_invoice' => $idInvoice, 'actor_id' => $actorId], 'admin_service_hard_delete');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['deleted' => true]]);
    mini_idempotency_store($pdo, $actorId, 'admin_service_hard_delete', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * cancel_service DTO: the table has no time column
 * (db/tables/cancel_service.php), so time is null rather than invented.
 */
function mini_admin_remove_request_summary(array $row): array
{
    return [
        'id_invoice' => (string) ($row['id_invoice'] ?? ''),
        'username' => (string) ($row['username'] ?? ''),
        'id_user' => (string) ($row['id_user'] ?? ''),
        'description' => (string) ($row['description'] ?? ''),
        'status' => (string) ($row['status'] ?? ''),
        'time' => null,
    ];
}

function mini_admin_remove_requests(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    [$page, $limit] = mini_history_pagination($data, 10, 50);
    $offset = ($page - 1) * $limit;

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM cancel_service WHERE status = 'waiting'");
    $stmt->execute();
    $total = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT c.username, c.id_user, c.description, c.status, (SELECT i.id_invoice FROM invoice i WHERE i.username = c.username ORDER BY i.time_sell DESC, i.id_invoice DESC LIMIT 1) AS id_invoice FROM cancel_service c WHERE c.status = 'waiting' ORDER BY c.id DESC LIMIT :limit OFFSET :offset");
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = mini_admin_remove_request_summary($row);
    }
    $pages = $total > 0 ? (int) ceil($total / $limit) : 0;

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ],
    ]);
}

/**
 * admin_remove_request_decide implements R3 bot semantics for the
 * cancel_service remove-request flow (rejectremoceserviceadmin-,
 * remoceserviceadmin-, remoceserviceadminmanual- and the
 * getpricebackremove / descriptionsrequsts steps, admin.php:6346-6494):
 * the request is keyed by invoice.username resolved server-side from the
 * scalar-string id_invoice; approve credits either the pro-rata remainder
 * (bot formulae ported below) or the admin-entered manual amount when the
 * payload carries amount, and reject only closes the request. Payload
 * mapping: approve+refund=true without amount = pro-rata approve,
 * approve+refund=true with amount = manual-amount approve,
 * approve+refund=false = approve without credit (no bot button; the frozen
 * refund bool is its switch), amount without refund=true is a 422 conflict,
 * and reject accepts the optional reason text the bot collects in its
 * descriptionsrequsts step (absent reason leaves the stored description).
 * Deviations from the bot, following the money-move pattern: the
 * waiting->accept transition is a conditional UPDATE claim inside the
 * transaction, the manual amount is validated before the panel removal
 * (the bot manual path credits only after amount entry), the payer is
 * locked and credited with a balance log before the panel removal inside
 * the transaction (the bot pro-rata path also credits first; the bot writes
 * Balance directly with no log, and a panel Unsuccessful rollback undoes
 * the credit), a negative pro-rata remainder clamps to 0, and the invoice
 * status write is pinned to the addressed id_invoice instead of the bot
 * by-username update.
 */
function mini_admin_remove_request_decide(array $data, string $method): void
{
    global $pdo, $headers, $ManagePanel;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? $data['user_id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_remove_request_decide', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $idInvoice = trim(mini_scalar_str($data, 'id_invoice'));
    if ($idInvoice === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $decision = trim(mini_scalar_str($data, 'decision'));
    if (!in_array($decision, ['approve', 'reject'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $refund = false;
    if ($decision === 'approve' && is_scalar($data['refund'] ?? null)) {
        $refund = filter_var(mini_scalar_str($data, 'refund'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($refund === null) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
    }
    $manualAmountPresent = $decision === 'approve' && array_key_exists('amount', $data) && is_scalar($data['amount'] ?? null) && trim(mini_scalar_str($data, 'amount')) !== '';
    $refundAmount = 0;
    if ($manualAmountPresent) {
        if ($refund !== true) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $manualAmount = normalize_non_negative_amount(mini_scalar_str($data, 'amount'));
        if ($manualAmount === null) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $refundAmount = $manualAmount;
    }

    $stmt = $pdo->prepare('SELECT id_invoice, username, id_user, Status, Service_location, price_product, Service_time FROM invoice WHERE id_invoice = :id_invoice LIMIT 1');
    $stmt->bindValue(':id_invoice', $idInvoice, PDO::PARAM_STR);
    $stmt->execute();
    $invoiceRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($invoiceRow)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    $invoiceUsername = (string) ($invoiceRow['username'] ?? '');
    if ($invoiceUsername === '') {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    $panelName = (string) ($invoiceRow['Service_location'] ?? '');
    $payerId = (string) ($invoiceRow['id_user'] ?? '');

    $cancelStmt = $pdo->prepare('SELECT id_user, username, description, status FROM cancel_service WHERE username = :username ORDER BY id DESC LIMIT 1');
    $cancelStmt->bindValue(':username', $invoiceUsername, PDO::PARAM_STR);
    $cancelStmt->execute();
    $cancelRow = $cancelStmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($cancelRow)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    if (($cancelRow['status'] ?? '') !== 'waiting') {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'already_reviewed', 'obj' => []]);
        return;
    }

    if ($decision === 'reject') {
        $reasonPresent = array_key_exists('reason', $data) && is_scalar($data['reason'] ?? null);
        $reasonLength = $reasonPresent ? (function_exists('mb_strlen') ? mb_strlen(mini_scalar_str($data, 'reason')) : strlen(mini_scalar_str($data, 'reason'))) : 0;
        if ($reasonLength > 4096) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $rejectDescription = $reasonPresent ? trim(mini_scalar_str($data, 'reason')) : (string) ($cancelRow['description'] ?? '');
        $claim = $pdo->prepare("UPDATE cancel_service SET status = 'reject', description = ? WHERE username = ? AND status = 'waiting'");
        $claim->bindValue(1, $rejectDescription, PDO::PARAM_STR);
        $claim->bindValue(2, $invoiceUsername, PDO::PARAM_STR);
        $claim->execute();
        if ($claim->rowCount() !== 1) {
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'already_reviewed', 'obj' => []]);
            return;
        }
        clearSelectCache('cancel_service');
        logApiRequest($headers, ['id_invoice' => $idInvoice, 'username' => $invoiceUsername, 'decision' => 'reject', 'target_user_id' => (string) ($cancelRow['id_user'] ?? ''), 'actor_id' => $actorId], 'admin_remove_request_decide');
        $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['status' => 'reject', 'refunded' => 0, 'amount' => 0]]);
        mini_idempotency_store($pdo, $actorId, 'admin_remove_request_decide', $idemKey, $responseJson);
        echo $responseJson;
        return;
    }
    // approve path begins
    if ($refund === true && !$manualAmountPresent) {
        try {
            $dataUserOut = $ManagePanel->DataUser($panelName, $invoiceUsername);
        } catch (Throwable $e) {
            http_response_code(502);
            echo json_encode(['status' => false, 'msg' => 'panel_failed', 'obj' => []]);
            return;
        }
        if (!is_array($dataUserOut) || (($dataUserOut['msg'] ?? '') === 'User not found')) {
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }
        if (($dataUserOut['status'] ?? '') == "Unsuccessful") {
            http_response_code(502);
            echo json_encode(['status' => false, 'msg' => 'panel_failed', 'obj' => []]);
            return;
        }
        if (($dataUserOut['data_limit'] ?? null) == null && ($dataUserOut['expire'] ?? null) == null) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $extrasStmt = $pdo->prepare("SELECT SUM(price) FROM service_other WHERE username = :username AND type != 'change_location' AND type != 'extend_user' AND COALESCE(status, '') NOT IN ('unpaid', 'failed') LIMIT 1");
        $extrasStmt->bindValue(':username', $invoiceUsername, PDO::PARAM_STR);
        $extrasStmt->execute();
        $extrasRow = $extrasStmt->fetch(PDO::FETCH_ASSOC);
        $extrasSum = is_array($extrasRow) ? intval($extrasRow['SUM(price)'] ?? 0) : 0;
        $invoicePrice = (float) ($invoiceRow['price_product'] ?? 0);
        $pricelast = 0;
        if (($dataUserOut['status'] ?? '') == "on_hold") {
            $pricelast = $invoicePrice;
        } elseif (($dataUserOut['data_limit'] ?? null) == null) {
            $serviceTime = (float) ($invoiceRow['Service_time'] ?? 0);
            if ($serviceTime > 0) {
                $pricetime = ($invoicePrice / $serviceTime) + intval($extrasSum);
                $pricelast = (($dataUserOut['expire'] - time()) / 86400) * $pricetime;
            } else {
                $pricelast = 0;
            }
        } elseif (($dataUserOut['expire'] ?? null) == null) {
            $dataLimit = isset($dataUserOut['data_limit']) ? (float) $dataUserOut['data_limit'] : 0;
            if ($dataLimit > 0) {
                $volumelefts = ($dataLimit - (float) ($dataUserOut['used_traffic'] ?? 0)) / pow(1024, 3);
                $volumeDivisor = $dataLimit / pow(1024, 3);
                $volumeleft = $volumeDivisor > 0 ? $volumelefts / $volumeDivisor : 0;
                $pricelast = round($volumeleft * ($invoicePrice + intval($extrasSum)), 2);
            } else {
                $pricelast = 0;
            }
        } else {
            $serviceTime = (float) ($invoiceRow['Service_time'] ?? 0);
            $dataLimit = isset($dataUserOut['data_limit']) ? (float) $dataUserOut['data_limit'] : 0;
            $volumeDivisor = $dataLimit / pow(1024, 3);
            if ($serviceTime > 0 && $volumeDivisor > 0) {
                $timeleft = (round(($dataUserOut['expire'] - time()) / 86400, 0)) / $serviceTime;
                $volumelefts = ($dataLimit - (float) ($dataUserOut['used_traffic'] ?? 0)) / pow(1024, 3);
                $volumeleft = $volumelefts / $volumeDivisor;
                $pricelast = round($timeleft * $volumeleft * ($invoicePrice + intval($extrasSum)), 2);
            } else {
                $pricelast = 0;
            }
        }
        $refundAmount = max(0, intval($pricelast));
    }

    $ownTx = !$pdo->inTransaction();
    try {
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        $claim = $pdo->prepare("UPDATE cancel_service SET status = 'accept' WHERE username = ? AND status = 'waiting'");
        $claim->bindValue(1, $invoiceUsername, PDO::PARAM_STR);
        $claim->execute();
        clearSelectCache('cancel_service');
        if ($claim->rowCount() !== 1) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            clearSelectCache('cancel_service');
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'already_reviewed', 'obj' => []]);
            return;
        }
        if ($refundAmount > 0) {
            $lock = $pdo->prepare("SELECT Balance FROM user WHERE id = ? FOR UPDATE");
            $lock->bindValue(1, $payerId, PDO::PARAM_STR);
            $lock->execute();
            $lockedUser = $lock->fetch(PDO::FETCH_ASSOC);
            if (!is_array($lockedUser)) {
                throw new RuntimeException('refund target user not found');
            }
            $balanceBefore = intval($lockedUser['Balance'] ?? 0);
            if ($balanceBefore + $refundAmount > 2147483647) {
                if ($ownTx && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                clearSelectCache('invoice');
                clearSelectCache('cancel_service');
                http_response_code(422);
                echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
                return;
            }
            addBalance($payerId, $refundAmount);
            log_balance_change((string) $payerId, $refundAmount, $balanceBefore, $balanceBefore + $refundAmount, 'refund', 'Remove request approved and refunded by administrator', $actorId, $idInvoice);
        }
        $removeResult = $ManagePanel->RemoveUser($panelName, $invoiceUsername);
        if (is_array($removeResult) && ($removeResult['status'] ?? '') == "Unsuccessful") {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            clearSelectCache('cancel_service');
            clearSelectCache('invoice');
            http_response_code(502);
            echo json_encode(['status' => false, 'msg' => 'panel_failed', 'obj' => []]);
            return;
        }
        $invoiceClaim = $pdo->prepare("UPDATE invoice SET Status = 'removebyadmin' WHERE id_invoice = ?");
        $invoiceClaim->bindValue(1, $idInvoice, PDO::PARAM_STR);
        $invoiceClaim->execute();
        clearSelectCache('invoice');
        $invoiceCheck = $pdo->prepare('SELECT id_invoice FROM invoice WHERE id_invoice = ? LIMIT 1');
        $invoiceCheck->bindValue(1, $idInvoice, PDO::PARAM_STR);
        $invoiceCheck->execute();
        if ($invoiceCheck->fetchColumn() === false) {
            throw new RuntimeException('remove-request invoice not found');
        }
        if ($ownTx) {
            $pdo->commit();
        }
    } catch (Throwable $decideError) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        clearSelectCache('invoice');
        clearSelectCache('cancel_service');
        error_log('admin_remove_request_decide failed: ' . $decideError->getMessage() . '; invoice=' . $idInvoice);
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'refund_failed', 'obj' => []]);
        return;
    }

    bustPanelDataCache($panelName, $invoiceUsername);
    clearSelectCache('invoice');
    clearSelectCache('cancel_service');
    logApiRequest($headers, ['id_invoice' => $idInvoice, 'username' => $invoiceUsername, 'refunded' => $refundAmount, 'target_user_id' => $payerId, 'actor_id' => $actorId], 'admin_remove_request_decide');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['status' => 'accept', 'refunded' => $refundAmount, 'amount' => $refundAmount]]);
    mini_idempotency_store($pdo, $actorId, 'admin_remove_request_decide', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * admin_receipts_list clones the bot pending-receipts list predicate
 * (admin.php pendingReceipts: Payment_Method='cart to cart' AND
 * payment_Status='waiting' AND main-bot bottype) plus the R8 optional
 * receipt_id (= id_order, 32-hex scalar string) filter. FinalFix adds
 * the optional status='held' filter listing paid held_limit main-bot
 * rows for admin_receipt_refund_held; the no-param default is unchanged.
 */
function mini_admin_receipts_list(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    [$page, $limit] = mini_history_pagination($data, 10, 50);
    $offset = ($page - 1) * $limit;
    $receiptIdFilter = trim(mini_scalar_str($data, 'receipt_id'));
    $statusFilter = trim(mini_scalar_str($data, 'status'));
    if (!in_array($statusFilter, ['', 'held'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $whereSql = "WHERE Payment_Method = 'cart to cart' AND payment_Status = 'waiting' AND (bottype IS NULL OR bottype = '')";
    if ($statusFilter === 'held') {
        $whereSql = "WHERE payment_Status = 'paid' AND reconciled = 'held_limit' AND (bottype IS NULL OR bottype = '')";
    }
    if ($receiptIdFilter !== '') {
        $whereSql .= ' AND id_order = :receipt_id';
    }

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM Payment_report {$whereSql}");
    if ($receiptIdFilter !== '') {
        $stmt->bindValue(':receipt_id', $receiptIdFilter, PDO::PARAM_STR);
    }
    $stmt->execute();
    $total = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT id_order, id_user, price, payment_Status, Payment_Method, time, id_invoice, receipt_type, receipt_duplicate_of_order_id, receipt_duplicate_match_type, receipt_ocr_status, receipt_ocr_preview, (receipt_file_id IS NOT NULL AND receipt_file_id <> '') AS has_media FROM Payment_report {$whereSql} ORDER BY id DESC LIMIT :limit OFFSET :offset");
    if ($receiptIdFilter !== '') {
        $stmt->bindValue(':receipt_id', $receiptIdFilter, PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = mini_admin_receipt_summary($row);
    }
    $pages = $total > 0 ? (int) ceil($total / $limit) : 0;

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ],
    ]);
}

/**
 * admin_receipt_media streams the stored Telegram receipt photo for one
 * main-bot payment row. The file id stays server-side: it is resolved with
 * getFile and downloaded with the bot token from config, never echoed or
 * logged. Responses are binary (GET only) with no-store/nosniff headers;
 * a missing row or missing photo is a stable 404 and any download/type
 * failure is a 502.
 */
function mini_admin_receipt_media(array $data, string $method): void
{
    global $pdo, $APIKEY;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $receiptId = trim(mini_scalar_str($data, 'receipt_id'));
    if (preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $receiptId) !== 1) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $stmt = $pdo->prepare('SELECT id_order, receipt_type, receipt_file_id, bottype, dec_not_confirmed, receipt_text_preview, price, id_user, time, payment_Status, receipt_duplicate_of_order_id, receipt_duplicate_match_type FROM Payment_report WHERE id_order = :receipt_id LIMIT 1');
    $stmt->bindValue(':receipt_id', $receiptId, PDO::PARAM_STR);
    $stmt->execute();
    $payment = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($payment)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    if (!admin_payment_is_main_bot($payment)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $fileId = trim((string) ($payment['receipt_file_id'] ?? ''));
    if (trim((string) ($payment['receipt_type'] ?? '')) === 'text') {
        $textReceipt = trim((string) ($payment['dec_not_confirmed'] ?? ''));
        if ($textReceipt === '') {
            $textReceipt = trim((string) ($payment['receipt_text_preview'] ?? ''));
        }
        if ($textReceipt === '') {
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'no_media', 'obj' => []]);
            return;
        }
        $duplicateOf = trim((string) ($payment['receipt_duplicate_of_order_id'] ?? ''));
        $matchType = trim((string) ($payment['receipt_duplicate_match_type'] ?? ''));
        $warning = $duplicateOf === '' ? '' : '⚠️ رسید تکراری احتمالی: ' . $duplicateOf . ($matchType === '' ? '' : ' (' . $matchType . ')');
        $png = receipt_render_text_image([
            'title' => 'رسید متنی',
            'meta' => [
                'مبلغ' => number_format((int) ($payment['price'] ?? 0)) . ' تومان',
                'کاربر' => (string) ($payment['id_user'] ?? ''),
                'سفارش' => (string) ($payment['id_order'] ?? ''),
                'تاریخ' => (string) ($payment['time'] ?? ''),
            ],
            'body' => $textReceipt,
            'warning' => $warning,
        ]);
        if (!is_string($png) || $png === '') {
            http_response_code(502);
            echo json_encode(['status' => false, 'msg' => 'media_unavailable', 'obj' => []]);
            return;
        }
        header('Content-Type: image/png');
        header('Content-Length: ' . strlen($png));
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'");
        echo $png;
        return;
    }
    if (trim((string) ($payment['receipt_type'] ?? '')) !== 'photo' || $fileId === '') {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'no_media', 'obj' => []]);
        return;
    }

    $bytes = receipt_download_photo_bytes($fileId, (string) $APIKEY, 5, 8 * 1024 * 1024);
    $info = is_string($bytes) ? @getimagesizefromstring($bytes) : false;
    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    $mime = is_array($info) ? (string) image_type_to_mime_type((int) ($info[2] ?? 0)) : '';
    if (!is_string($bytes) || $bytes === '' || !isset($allowed[$mime])) {
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'media_unavailable', 'obj' => []]);
        return;
    }

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . strlen($bytes));
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: inline; filename="receipt.' . $allowed[$mime] . '"');
    header("Content-Security-Policy: default-src 'none'");
    echo $bytes;
}

/**
 * admin_receipt_confirm clones the root Confirm_pay_ flow (admin.php):
 * main-bot + pending-order (reviewReceiptsFirst) + terminal guards, then
 * under the mirza_receipt_gate lock (proceed-anyway on lock failure, as the
 * bot does — no invented 409) receipt_paid_gate(false) ->
 * claimPaymentPaid -> DirectPayment, hold-for-review on failure, cashback
 * only on delivered-ok, and the post-success paid/Processing writes.
 * Idempotency stores only the delivered-ok envelope: a 502-hold stores
 * nothing, so a same-key retry re-enters and claimPaymentPaid's predicate
 * (already-claimed/held row) answers 409 with no second credit.
 */
function mini_admin_receipt_confirm(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? $data['user_id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_receipt_confirm', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $receiptId = trim(mini_scalar_str($data, 'receipt_id'));
    if ($receiptId === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $payment = select("Payment_report", "*", "id_order", $receiptId, "select", ['cache' => false]);
    if (!is_array($payment)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    if (!admin_payment_is_main_bot($payment)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $payerId = (string) ($payment['id_user'] ?? '');
    $currentOrder = paymentOrder($receiptId);
    if (!$currentOrder['invoice'] && !$currentOrder['service']) {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM Payment_report p WHERE p.id_user = ? AND (p.bottype IS NULL OR p.bottype = '') AND p.payment_Status NOT IN ('paid', 'Unpaid', 'expire', 'reject') AND (EXISTS (SELECT 1 FROM invoice i WHERE i.id_payment = p.id_order) OR EXISTS (SELECT 1 FROM service_other s WHERE s.id_payment = p.id_order))");
        $stmt->execute([$payerId]);
        if ((int) $stmt->fetchColumn() > 0) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
    }
    $paymentStatusLower = strtolower(trim((string) ($payment['payment_Status'] ?? '')));
    if (in_array($paymentStatusLower, ['paid', 'reject', 'rejected', 'expire'], true) || trim((string) ($payment['refunded_at'] ?? '')) !== '') {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'already_reviewed', 'obj' => []]);
        return;
    }

    $receiptGateLockHeld = receipt_lock_acquire('mirza_receipt_gate', 5);
    try {
        $receiptGate = receipt_paid_gate($receiptId, false, '');
        if (!($receiptGate['allowed'] ?? false)) {
            logApiRequest($headers, ['receipt_id' => $receiptId, 'amount' => (int) ($payment['price'] ?? 0), 'target_user_id' => $payerId, 'actor_id' => $actorId, 'result' => 'duplicate'], 'admin_receipt_confirm');
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'duplicate', 'obj' => []]);
            return;
        }
        if (!claimPaymentPaid($receiptId)) {
            logApiRequest($headers, ['receipt_id' => $receiptId, 'amount' => (int) ($payment['price'] ?? 0), 'target_user_id' => $payerId, 'actor_id' => $actorId, 'result' => 'already_reviewed'], 'admin_receipt_confirm');
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'already_reviewed', 'obj' => []]);
            return;
        }
        try {
            $directPaymentResult = DirectPayment($receiptId);
        } catch (Throwable $directPaymentError) {
            error_log('miniapp admin_receipt_confirm ' . $receiptId . ': ' . $directPaymentError->getMessage());
            if (!mirzaPaymentWasRefunded($receiptId)) {
                hold_payment_for_review($receiptId, 'Admin confirmation failed: ' . $directPaymentError->getMessage());
            }
            logApiRequest($headers, ['receipt_id' => $receiptId, 'amount' => (int) ($payment['price'] ?? 0), 'target_user_id' => $payerId, 'actor_id' => $actorId, 'result' => 'held_limit'], 'admin_receipt_confirm');
            http_response_code(502);
            echo json_encode(['status' => false, 'msg' => 'payment_failed', 'obj' => []]);
            return;
        }
    } finally {
        if ($receiptGateLockHeld) {
            receipt_lock_release('mirza_receipt_gate');
        }
    }

    $reconciledRow = select("Payment_report", "reconciled", "id_order", $receiptId, "select", ['cache' => false]);
    $reconciledState = strtolower(trim((string) (is_array($reconciledRow) ? ($reconciledRow['reconciled'] ?? '') : '')));
    $deliveredOk = ($directPaymentResult['ok'] ?? false) && $reconciledState !== 'held_limit';
    if (!$deliveredOk) {
        if ($reconciledState !== 'held_limit' && !mirzaPaymentWasRefunded($receiptId)) {
            $holdState = hold_payment_for_review(
                $receiptId,
                'Admin confirmation failed: ' . (string) ($directPaymentResult['message'] ?? ($directPaymentResult['code'] ?? 'unknown'))
            );
            if ($holdState === 'held_limit') {
                $reconciledState = 'held_limit';
            }
        }
        logApiRequest($headers, ['receipt_id' => $receiptId, 'amount' => (int) ($payment['price'] ?? 0), 'target_user_id' => $payerId, 'actor_id' => $actorId, 'result' => $reconciledState === 'held_limit' ? 'held_limit' : 'failed'], 'admin_receipt_confirm');
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'payment_failed', 'obj' => []]);
        return;
    }

    $cashbackRow = select("PaySetting", "ValuePay", "NamePay", "chashbackcart", "select");
    $pricecashback = is_array($cashbackRow) ? ($cashbackRow['ValuePay'] ?? '0') : '0';
    if ($deliveredOk && $pricecashback != "0" && !mirzaPaymentWasRefunded($receiptId)) {
        $cashbackResult = ($payment['price'] * $pricecashback) / 100;
        addBalance($payerId, $cashbackResult);
    }

    $paidStmt = $pdo->prepare("UPDATE Payment_report SET payment_Status = 'paid' WHERE id_order = ?");
    $paidStmt->execute([$receiptId]);
    clearSelectCache('Payment_report');
    $processingStmt = $pdo->prepare("UPDATE user SET Processing_value_one = 'none', Processing_value_tow = 'none', Processing_value_four = 'none' WHERE id = ?");
    $processingStmt->execute([$payerId]);
    clearSelectCache('user');

    logApiRequest($headers, ['receipt_id' => $receiptId, 'amount' => (int) ($payment['price'] ?? 0), 'target_user_id' => $payerId, 'actor_id' => $actorId], 'admin_receipt_confirm');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['delivered' => true]]);
    mini_idempotency_store($pdo, $actorId, 'admin_receipt_confirm', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * admin_receipt_reject clones the bot reject_pay_ + reject-dec steps in one
 * request: the bot writes payment_Status='reject' immediately, then the
 * free-text reason into dec_not_confirmed; here both land in one conditional
 * UPDATE pinned to the waiting status (absent reason = empty dec write).
 */
function mini_admin_receipt_reject(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? $data['user_id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_receipt_reject', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $receiptId = trim(mini_scalar_str($data, 'receipt_id'));
    if ($receiptId === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $reason = trim(mini_scalar_str($data, 'reason'));
    $payment = select("Payment_report", "*", "id_order", $receiptId, "select", ['cache' => false]);
    if (!is_array($payment)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    if (!admin_payment_is_main_bot($payment)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $paymentStatusLower = strtolower(trim((string) ($payment['payment_Status'] ?? '')));
    if (in_array($paymentStatusLower, ['paid', 'reject', 'rejected', 'expire'], true)) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'already_reviewed', 'obj' => []]);
        return;
    }
    $claim = $pdo->prepare("UPDATE Payment_report SET payment_Status = 'reject', dec_not_confirmed = ? WHERE id_order = :receipt_id AND payment_Status = 'waiting' AND (bottype IS NULL OR bottype = '')");
    $claim->bindValue(1, $reason, PDO::PARAM_STR);
    $claim->bindValue(':receipt_id', $receiptId, PDO::PARAM_STR);
    $claim->execute();
    clearSelectCache('Payment_report');
    if ($claim->rowCount() !== 1) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'already_reviewed', 'obj' => []]);
        return;
    }
    $payerId = (string) ($payment['id_user'] ?? '');
    logApiRequest($headers, ['receipt_id' => $receiptId, 'amount' => (int) ($payment['price'] ?? 0), 'target_user_id' => $payerId, 'actor_id' => $actorId, 'result' => 'reject'], 'admin_receipt_reject');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['status' => 'reject']]);
    mini_idempotency_store($pdo, $actorId, 'admin_receipt_reject', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * admin_receipt_override implements the DEPOSIT variant only, following
 * the FinalFix ruling that reverses the amendment-7 mapping. The bot
 * override_deposit_ guards (recoverable + topup purpose, reason
 * required) gate a credit through the existing-row claim path
 * admin_manual_payment_credit (gate -> claim paid/manual -> lock ->
 * addBalance -> BalanceLog) so exactly one paid Payment_report row
 * exists. Per bot parity (credit_topup credits the receipt price, not
 * an entered amount) the credited amount is the receipt price; the
 * frozen payload amount>0 is still validated but not credited, a
 * documented ruling-compliant deviation. The helper BalanceLog row is
 * rewritten to source='manual_override' with the acting admin and
 * reason (bot override_deposit_reason log semantics). The
 * deliver-duplicate variant (dup_override_ DirectPayment) is Phase 2
 * deferred, not here. Credit failure rolls the claim back, holds the
 * payment for review (overflow/error only) and answers without storing
 * the idempotency response.
 */
function mini_admin_receipt_override(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? $data['user_id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_receipt_override', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $receiptId = trim(mini_scalar_str($data, 'receipt_id'));
    if ($receiptId === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $amount = mini_scalar_int($data, 'amount', 0);
    if ($amount <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $reason = trim(mini_scalar_str($data, 'reason'));
    if ($reason === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    if (function_exists('mb_substr')) {
        $reason = mb_substr($reason, 0, 255);
    } else {
        $reason = substr($reason, 0, 255);
    }
    $payment = select("Payment_report", "*", "id_order", $receiptId, "select", ['cache' => false]);
    if (!is_array($payment)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    if (!admin_payment_is_main_bot($payment)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $paymentMethodLower = strtolower(trim((string) ($payment['Payment_Method'] ?? '')));
    $status = strtolower(trim((string) ($payment['payment_Status'] ?? '')));
    $reconciled = strtolower(trim((string) ($payment['reconciled'] ?? '')));
    $recoverable = !in_array($paymentMethodLower, ['add balance by admin', 'low balance by admin'], true)
        && !receipt_row_has_fingerprint($payment)
        && trim((string) ($payment['receipt_type'] ?? '')) === ''
        && !receipt_row_is_flagged($payment)
        && trim((string) ($payment['refunded_at'] ?? '')) === ''
        && !in_array($status, ['reject', 'rejected', 'expire'], true)
        && !in_array($reconciled, ['delivered', 'manual', 'refunded', 'orphan'], true)
        && ($reconciled === 'held_limit' || in_array($status, ['unpaid', 'waiting'], true));
    if (!$recoverable) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $purpose = strtolower(trim((string) ($payment['purpose'] ?? '')));
    if (!in_array($purpose, ['topup', 'order'], true)) {
        $linkedOrder = paymentOrder($receiptId);
        $purpose = (is_array($linkedOrder['invoice']) || is_array($linkedOrder['service'])) ? 'order' : 'topup';
    }
    if ($purpose !== 'topup') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $payerId = (string) ($payment['id_user'] ?? '');
    $targetUser = select("user", "*", "id", $payerId, "select", ['cache' => false]);
    if (!is_array($targetUser)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    $receiptAmount = normalize_non_negative_amount($payment['price'] ?? null);
    if ($receiptAmount === null || $receiptAmount <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $receiptGateLockHeld = receipt_lock_acquire('mirza_receipt_gate', 5);
    $overrideOwnTx = !$pdo->inTransaction();
    try {
        $receiptGate = receipt_paid_gate($receiptId, true, '');
        if (!($receiptGate['allowed'] ?? false)) {
            logApiRequest($headers, ['receipt_id' => $receiptId, 'amount' => $receiptAmount, 'target_user_id' => $payerId, 'actor_id' => $actorId, 'result' => 'duplicate'], 'admin_receipt_override');
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'duplicate', 'obj' => []]);
            return;
        }
        if ($overrideOwnTx) {
            $pdo->beginTransaction();
        }
        $overrideResult = admin_manual_payment_credit($receiptId, $receiptAmount, $reason, $actorId, true);
        if (!($overrideResult['ok'] ?? false)) {
            $overrideCode = (string) ($overrideResult['code'] ?? 'error');
            if ($overrideOwnTx && $pdo->inTransaction()) { $pdo->rollBack(); }
            if ($overrideCode === 'duplicate') {
                logApiRequest($headers, ['receipt_id' => $receiptId, 'amount' => $receiptAmount, 'target_user_id' => $payerId, 'actor_id' => $actorId, 'result' => 'duplicate'], 'admin_receipt_override');
                http_response_code(422);
                echo json_encode(['status' => false, 'msg' => 'duplicate', 'obj' => []]);
                return;
            }
            if ($overrideCode === 'already') {
                logApiRequest($headers, ['receipt_id' => $receiptId, 'amount' => $receiptAmount, 'target_user_id' => $payerId, 'actor_id' => $actorId, 'result' => 'already_reviewed'], 'admin_receipt_override');
                http_response_code(409);
                echo json_encode(['status' => false, 'msg' => 'already_reviewed', 'obj' => []]);
                return;
            }
            if (!mirzaPaymentWasRefunded($receiptId)) {
                hold_payment_for_review($receiptId, 'Admin confirmation failed: manual override credit failed');
            }
            logApiRequest($headers, ['receipt_id' => $receiptId, 'amount' => $receiptAmount, 'target_user_id' => $payerId, 'actor_id' => $actorId, 'result' => $overrideCode], 'admin_receipt_override');
            http_response_code(502);
            echo json_encode(['status' => false, 'msg' => 'payment_failed', 'obj' => []]);
            return;
        }
        $overrideAfter = (int) ($overrideResult['after'] ?? 0);
        $logStmt = $pdo->prepare("SELECT id FROM BalanceLog WHERE ref_id = ? ORDER BY id DESC LIMIT 1");
        $logStmt->execute([$receiptId]);
        $overrideLogId = (int) $logStmt->fetchColumn();
        if ($overrideLogId > 0) {
            $logUpdate = $pdo->prepare("UPDATE BalanceLog SET source = 'manual_override', actor_id = ?, reason = ? WHERE id = ?");
            $logUpdate->execute([$actorId, $reason, $overrideLogId]);
        } else {
            log_balance_change($payerId, 0, $overrideAfter, $overrideAfter, 'manual_override', $reason, $actorId, $receiptId);
        }
        if ($overrideOwnTx) {
            $pdo->commit();
        }
    } catch (Throwable $overrideError) {
        if ($overrideOwnTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (!mirzaPaymentWasRefunded($receiptId)) {
            hold_payment_for_review($receiptId, 'Admin confirmation failed: ' . $overrideError->getMessage());
        }
        logApiRequest($headers, ['receipt_id' => $receiptId, 'amount' => $receiptAmount, 'target_user_id' => $payerId, 'actor_id' => $actorId, 'result' => 'error'], 'admin_receipt_override');
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'payment_failed', 'obj' => []]);
        return;
    } finally {
        if ($receiptGateLockHeld) {
            receipt_lock_release('mirza_receipt_gate');
        }
    }

    logApiRequest($headers, ['receipt_id' => $receiptId, 'amount' => $receiptAmount, 'target_user_id' => $payerId, 'actor_id' => $actorId], 'admin_receipt_override');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['delivered' => true]]);
    mini_idempotency_store($pdo, $actorId, 'admin_receipt_override', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * admin_receipt_refund_held clones the bot refund_held_order_ flow
 * (admin.php:5192): a held order payment (payment_Status='paid' AND
 * reconciled='held_limit', main-bot scoped) is refunded to the payer
 * while its linked order is still undelivered. The inlined
 * admin_payment_refundable guards (order purpose, held_limit, paid,
 * not refunded/terminal, linked invoice not active / service not paid)
 * fail to 409 refund_unavailable; the atomic held_limit->refunded
 * claim (rowCount gate) guarantees exactly one refund, the payer is
 * locked FOR UPDATE, overflow rolls back, and the credit lands via
 * addBalance + log_balance_change ('refund', bot reason/actor/ref).
 * The bot uses no receipt lock here, so none is taken. Idempotency
 * stores only the success envelope {receipt_id, refunded}.
 */
function mini_admin_receipt_refund_held(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? $data['user_id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_receipt_refund_held', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $receiptId = trim(mini_scalar_str($data, 'receipt_id'));
    if ($receiptId === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $payment = select("Payment_report", "*", "id_order", $receiptId, "select", ['cache' => false]);
    if (!is_array($payment)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    if (!admin_payment_is_main_bot($payment)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $linkedOrder = paymentOrder($receiptId);
    $purpose = strtolower(trim((string) ($payment['purpose'] ?? '')));
    if (!in_array($purpose, ['topup', 'order'], true)) {
        $purpose = (is_array($linkedOrder['invoice']) || is_array($linkedOrder['service'])) ? 'order' : 'topup';
    }
    $status = strtolower(trim((string) ($payment['payment_Status'] ?? '')));
    $reconciled = strtolower(trim((string) ($payment['reconciled'] ?? '')));
    $invoiceActive = is_array($linkedOrder['invoice']) && strtolower(trim((string) ($linkedOrder['invoice']['Status'] ?? ''))) === 'active';
    $servicePaid = is_array($linkedOrder['service']) && strtolower(trim((string) ($linkedOrder['service']['status'] ?? ''))) === 'paid';
    if ($purpose !== 'order' || $reconciled !== 'held_limit' || $status !== 'paid' || trim((string) ($payment['refunded_at'] ?? '')) !== '' || in_array($status, ['reject', 'rejected', 'expire'], true) || $invoiceActive || $servicePaid) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'refund_unavailable', 'obj' => []]);
        return;
    }

    $payerId = trim((string) ($payment['id_user'] ?? ''));
    $amount = normalize_amount_input($payment['price'] ?? null);
    if ($payerId === '' || $amount === null) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $ownTx = !$pdo->inTransaction();
    try {
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        $refundedAt = (new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran')))->format('Y/m/d H:i:s');
        $claim = $pdo->prepare("UPDATE Payment_report SET reconciled = 'refunded', refunded_at = ?
            WHERE id_order = ?
              AND (bottype IS NULL OR bottype = '')
              AND reconciled = 'held_limit'
              AND (refunded_at IS NULL OR refunded_at = '')
              AND payment_Status = 'paid'");
        $claim->execute([$refundedAt, $receiptId]);
        clearSelectCache('Payment_report');
        if ($claim->rowCount() !== 1) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            clearSelectCache('Payment_report');
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'refund_unavailable', 'obj' => []]);
            return;
        }
        $lock = $pdo->prepare("SELECT Balance FROM user WHERE id = ? FOR UPDATE");
        $lock->execute([$payerId]);
        $lockedUser = $lock->fetch(PDO::FETCH_ASSOC);
        if (!is_array($lockedUser)) {
            throw new RuntimeException('held order refund target user not found');
        }
        $before = intval($lockedUser['Balance'] ?? 0);
        if ($before + $amount > 2147483647) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            clearSelectCache('Payment_report');
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        addBalance($payerId, $amount);
        log_balance_change($payerId, $amount, $before, $before + $amount, 'refund', 'Held order payment refunded by administrator', $actorId, $receiptId);
        if ($ownTx) {
            $pdo->commit();
        }
    } catch (Throwable $refundHeldError) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        clearSelectCache('Payment_report');
        error_log('admin_receipt_refund_held failed: ' . $refundHeldError->getMessage() . '; payment=' . $receiptId);
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'refund_failed', 'obj' => []]);
        return;
    }

    clearSelectCache('Payment_report');
    logApiRequest($headers, ['receipt_id' => $receiptId, 'amount' => $amount, 'refunded' => $amount, 'target_user_id' => $payerId, 'actor_id' => $actorId], 'admin_receipt_refund_held');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['receipt_id' => $receiptId, 'refunded' => $amount]]);
    mini_idempotency_store($pdo, $actorId, 'admin_receipt_refund_held', $idemKey, $responseJson);
    echo $responseJson;
}

function mini_agent_overview(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET']);
        return;
    }
    $context = mini_agent_context();
    if ($context === null) {
        echo json_encode(['status' => false, 'msg' => 'not_agent', 'obj' => []]);
        return;
    }
    $user = $context['user'];
    $botsaz = $context['botsaz'];
    $limits = agent_sale_limits_get((string) $user['id'], $pdo);
    $hasBot = is_array($botsaz);
    $webhookConfigured = $hasBot && (string) ($botsaz['webhook_secret'] ?? '') !== '';
    // Only public bot fields leave the API: never the token or the webhook secret.
    $botPublic = [
        'username' => $hasBot ? (string) ($botsaz['username'] ?? '') : '',
        'exists' => $hasBot,
        'webhook_configured' => $webhookConfigured,
        'time' => $hasBot ? (int) ($botsaz['time'] ?? 0) : 0,
    ];
    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'agent' => (string) ($user['agent'] ?? ''),
            'is_agent' => true,
            'balance' => (int) ($user['Balance'] ?? 0),
            'expire' => (int) ($user['expire'] ?? 0),
            'pricediscount' => (int) ($user['pricediscount'] ?? 0),
            'maxbuyagent' => (int) ($user['maxbuyagent'] ?? 0),
            'namecustom' => (string) ($user['namecustom'] ?? ''),
            'register' => (int) ($user['register'] ?? 0),
            'botsaz' => $botPublic,
            'sale_limits' => [
                'min' => (int) ($limits['min'] ?? 0),
                'max' => (int) ($limits['max'] ?? 0),
                'period' => (string) ($limits['period'] ?? 'none'),
                'cap' => (int) ($limits['cap'] ?? 0),
                'current' => (int) ($limits['current'] ?? 0),
                'remaining' => $limits['remaining'] === null ? null : (int) $limits['remaining'],
            ],
        ],
    ]);
}

/**
 * Normalize invoice.time_sell (VARCHAR) to a Unix timestamp.
 *
 * New rows store a numeric timestamp as a string, legacy rows store a
 * datetime string. Empty, unparseable or non-positive values return null so
 * callers can skip them.
 */
function mini_invoice_time_ts($value): ?int
{
    $raw = trim((string) $value);
    if ($raw === '') {
        return null;
    }
    $ts = ctype_digit($raw) ? (int) $raw : strtotime($raw);
    return ($ts === false || $ts <= 0) ? null : (int) $ts;
}

/**
 * Last-14-days order count and turnover series for a sales bot.
 *
 * time_sell is a VARCHAR with two formats, so the day bucket is resolved in
 * PHP. The SQL prefilter branches on the format: numeric rows are compared as
 * numbers, legacy datetime strings as 'Y/m/d H:i:s' text.
 */
function mini_agent_sales_series(string $botToken, PDO $pdo): array
{
    $today = strtotime('today');
    $days = [];
    for ($i = 13; $i >= 0; $i--) {
        $key = date('Y-m-d', $today - $i * 86400);
        $days[$key] = ['date' => $key, 'orders' => 0, 'amount' => 0];
    }

    if ($botToken === '') {
        return array_values($days);
    }

    $cutoff = $today - 13 * 86400;
    $stmt = $pdo->prepare(
        "SELECT time_sell, price_product FROM invoice
         WHERE bottype = :bot_token
           AND Status IN ('active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold')
           AND (
               (time_sell REGEXP '^[0-9]+$' AND CAST(time_sell AS UNSIGNED) >= :numeric_cutoff)
               OR (time_sell NOT REGEXP '^[0-9]+$' AND time_sell >= :datetime_cutoff)
           )"
    );
    $stmt->bindValue(':bot_token', $botToken, PDO::PARAM_STR);
    $stmt->bindValue(':numeric_cutoff', (string) $cutoff, PDO::PARAM_STR);
    $stmt->bindValue(':datetime_cutoff', date('Y/m/d H:i:s', $cutoff), PDO::PARAM_STR);
    $stmt->execute();

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $ts = mini_invoice_time_ts($row['time_sell'] ?? '');
        if ($ts === null) {
            continue;
        }
        $key = date('Y-m-d', $ts);
        if (!isset($days[$key])) {
            continue;
        }
        $days[$key]['orders']++;
        $days[$key]['amount'] += (int) ($row['price_product'] ?? 0);
    }

    return array_values($days);
}

/**
 * Confirmed and pending deposit totals for a sales bot.
 *
 * Pending matches the open-payment statuses used by the deposit flows
 * (Unpaid until a receipt is sent, waiting while it is reviewed).
 */
function mini_agent_deposit_totals(string $botToken, PDO $pdo): array
{
    $stmt = $pdo->prepare(
        "SELECT
            COALESCE(SUM(CASE WHEN payment_Status = 'paid' THEN price ELSE 0 END), 0) AS confirmed_sum,
            COALESCE(SUM(CASE WHEN payment_Status IN ('Unpaid', 'waiting') THEN 1 ELSE 0 END), 0) AS pending_count,
            COALESCE(SUM(CASE WHEN payment_Status IN ('Unpaid', 'waiting') THEN price ELSE 0 END), 0) AS pending_sum
         FROM Payment_report WHERE bottype = ?"
    );
    $stmt->execute([$botToken]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    return [
        'confirmed_sum' => (int) ($row['confirmed_sum'] ?? 0),
        'pending_count' => (int) ($row['pending_count'] ?? 0),
        'pending_sum' => (int) ($row['pending_sum'] ?? 0),
    ];
}

function mini_agent_stats(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET']);
        return;
    }
    $context = mini_agent_context();
    if ($context === null) {
        echo json_encode(['status' => false, 'msg' => 'not_agent', 'obj' => []]);
        return;
    }
    $user = $context['user'];
    $botsaz = $context['botsaz'];
    $repId = (string) $user['id'];
    $limits = agent_sale_limits_get($repId, $pdo);

    // Optional period override, constrained to the same values the limits use.
    $period = strtolower(trim(mini_scalar_str($data, 'period')));
    if (!in_array($period, ['daily', 'monthly'], true)) {
        $period = (string) ($limits['period'] ?? 'none');
    }
    if (!in_array($period, ['daily', 'monthly'], true)) {
        $period = 'none';
    }

    // The caller's own sales bot token is the only ownership key used below.
    $botToken = is_array($botsaz) ? (string) ($botsaz['bot_token'] ?? '') : '';
    $activeStatuses = "('active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold')";

    $turnover = agent_sale_current_total($repId, $period, $pdo);
    $orderCount = 0;
    $activeServices = 0;
    $customerCount = 0;
    $confirmedSum = 0;
    $pendingCount = 0;
    $pendingSum = 0;

    if ($botToken !== '') {
        if ($period !== 'none') {
            [$start, $end] = sale_period_bounds($period);
            $stmt = $pdo->prepare(
                "SELECT COUNT(*) FROM invoice
                 WHERE bottype = :bot_token
                   AND Status IN $activeStatuses
                   AND time_sell BETWEEN :start AND :end"
            );
            $stmt->bindValue(':bot_token', $botToken, PDO::PARAM_STR);
            $stmt->bindValue(':start', (string) $start, PDO::PARAM_STR);
            $stmt->bindValue(':end', (string) $end, PDO::PARAM_STR);
            $stmt->execute();
            $orderCount = (int) $stmt->fetchColumn();
        }

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM invoice WHERE bottype = ? AND Status IN $activeStatuses");
        $stmt->execute([$botToken]);
        $activeServices = (int) $stmt->fetchColumn();

        $stmt = $pdo->prepare('SELECT COUNT(DISTINCT id_user) FROM invoice WHERE bottype = ?');
        $stmt->execute([$botToken]);
        $customerCount = (int) $stmt->fetchColumn();

        $depositTotals = mini_agent_deposit_totals($botToken, $pdo);
        $confirmedSum = $depositTotals['confirmed_sum'];
        $pendingCount = $depositTotals['pending_count'];
        $pendingSum = $depositTotals['pending_sum'];
    }
    // Empty buckets keep the response shape stable when there is no sales bot.
    $series = mini_agent_sales_series($botToken, $pdo);

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'period' => $period,
            'turnover' => $turnover,
            'orders' => $orderCount,
            'active_services' => $activeServices,
            'customers' => $customerCount,
            'deposits' => [
                'confirmed_sum' => $confirmedSum,
                'pending_count' => $pendingCount,
                'pending_sum' => $pendingSum,
            ],
            'series' => $series,
        ],
    ]);
}

function mini_agent_deposits(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET']);
        return;
    }
    $context = mini_agent_context();
    if ($context === null) {
        echo json_encode(['status' => false, 'msg' => 'not_agent', 'obj' => []]);
        return;
    }
    $botsaz = $context['botsaz'];
    $botToken = is_array($botsaz) ? (string) ($botsaz['bot_token'] ?? '') : '';

    $limit = mini_scalar_int($data, 'limit', 10);
    if ($limit < 1) {
        $limit = 10;
    }
    if ($limit > 10) {
        $limit = 10;
    }
    $page = mini_scalar_int($data, 'page', 1);
    if ($page < 1) {
        $page = 1;
    }
    $offset = ($page - 1) * $limit;

    $items = [];
    $total = 0;
    $totals = ['confirmed_sum' => 0, 'pending_count' => 0, 'pending_sum' => 0];

    if ($botToken !== '') {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM Payment_report WHERE bottype = ?');
        $stmt->execute([$botToken]);
        $total = (int) $stmt->fetchColumn();

        $totals = mini_agent_deposit_totals($botToken, $pdo);

        $stmt = $pdo->prepare(
            'SELECT id_order, price, payment_Status, time, Payment_Method
             FROM Payment_report WHERE bottype = :bot_token
             ORDER BY id DESC LIMIT :limit OFFSET :offset'
        );
        $stmt->bindValue(':bot_token', $botToken, PDO::PARAM_STR);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            // Explicit whitelist: bottype/token never leaves the API.
            $items[] = [
                'id_order' => (string) ($row['id_order'] ?? ''),
                'price' => (int) ($row['price'] ?? 0),
                'payment_Status' => (string) ($row['payment_Status'] ?? ''),
                'time' => (string) ($row['time'] ?? ''),
                'Payment_Method' => (string) ($row['Payment_Method'] ?? ''),
            ];
        }
    }

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'page' => $page,
            'limit' => $limit,
            'total' => $total,
            'total_pages' => $total > 0 ? (int) ceil($total / $limit) : 0,
            'totals' => $totals,
            'items' => $items,
        ],
    ]);
}

/**
 * The representative naming prefix follows the same rule as the bot's
 * selectname flow (index.php), so a value saved here is always accepted there.
 */
function mini_agent_namecustom_pattern(): string
{
    return '~(?!_)^[a-z][a-z\d_]{2,32}(?<!_)$~i';
}

/** A usable prefix: matching the bot rule and not the 'none' unset default. */
function mini_agent_namecustom_valid($value): bool
{
    if (!is_scalar($value)) {
        return false;
    }
    $name = (string) $value;
    if ($name === '' || strcasecmp($name, 'none') === 0) {
        return false;
    }
    return preg_match(mini_agent_namecustom_pattern(), $name) === 1;
}

function mini_agent_naming_get(array $data, string $method): void
{
    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET']);
        return;
    }
    $context = mini_agent_context();
    if ($context === null) {
        echo json_encode(['status' => false, 'msg' => 'not_agent', 'obj' => []]);
        return;
    }
    // Only the authenticated caller's own row is ever read.
    $name = (string) ($context['user']['namecustom'] ?? '');
    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'name' => $name,
            'valid' => mini_agent_namecustom_valid($name),
        ],
    ]);
}

function mini_agent_naming_set(array $data, string $method): void
{
    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST']);
        return;
    }
    $context = mini_agent_context();
    if ($context === null) {
        echo json_encode(['status' => false, 'msg' => 'not_agent', 'obj' => []]);
        return;
    }
    $name = $data['name'] ?? null;
    if (!is_scalar($name) || (string) $name === '') {
        echo json_encode(['status' => false, 'msg' => 'name_required', 'obj' => []]);
        return;
    }
    $name = (string) $name;
    if (strcasecmp($name, 'none') === 0) {
        echo json_encode(['status' => false, 'msg' => 'name_reserved', 'obj' => []]);
        return;
    }
    if (!mini_agent_namecustom_valid($name)) {
        echo json_encode(['status' => false, 'msg' => 'name_invalid', 'obj' => []]);
        return;
    }
    // update() runs a prepared UPDATE; the id is the authenticated caller's.
    update("user", "namecustom", $name, "id", $context['user']['id']);
    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => ['name' => $name],
    ]);
}

/** The four base price keys the representative console may read or write. */
function mini_agent_price_keys(): array
{
    return ['pricevolume', 'pricetime', 'minpricevolume', 'minpricetime'];
}

/** Decode a botsaz.setting JSON value; missing or corrupt values become []. */
function mini_agent_setting_decode($raw): array
{
    if (!is_scalar($raw)) {
        return [];
    }
    $setting = json_decode((string) $raw, true);
    return is_array($setting) ? $setting : [];
}

/**
 * Normalize one requested price.
 *
 * Only non-negative integers are accepted, either as JSON integers or as
 * all-digit strings coming from a form field. Floats, negative numbers,
 * booleans, arrays and mixed text are rejected with null.
 */
function mini_agent_price_value($value): ?int
{
    if (is_int($value)) {
        return $value >= 0 ? $value : null;
    }
    if (is_string($value) && $value !== '' && ctype_digit($value)) {
        return (int) $value;
    }
    return null;
}

/** Merge validated price updates into a setting, preserving every other key. */
function mini_agent_prices_merge(array $setting, array $updates): array
{
    foreach ($updates as $key => $value) {
        $setting[$key] = $value;
    }
    return $setting;
}

/** Public price snapshot: the four known keys as integers, 0 when unset. */
function mini_agent_prices_public(array $setting): array
{
    $prices = [];
    foreach (mini_agent_price_keys() as $key) {
        $value = $setting[$key] ?? null;
        $prices[$key] = is_numeric($value) ? max(0, (int) $value) : 0;
    }
    return $prices;
}

/** True when a price and its minimum are both known and the price is lower. */
function mini_agent_price_below_min(array $setting): bool
{
    foreach ([['minpricevolume', 'pricevolume'], ['minpricetime', 'pricetime']] as [$minKey, $priceKey]) {
        if (
            isset($setting[$minKey], $setting[$priceKey])
            && is_numeric($setting[$minKey]) && is_numeric($setting[$priceKey])
            && (int) $setting[$minKey] > (int) $setting[$priceKey]
        ) {
            return true;
        }
    }
    return false;
}

function mini_agent_prices_get(array $data, string $method): void
{
    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $context = mini_agent_context();
    if ($context === null) {
        echo json_encode(['status' => false, 'msg' => 'not_agent', 'obj' => []]);
        return;
    }
    $botsaz = $context['botsaz'];
    $setting = is_array($botsaz) ? mini_agent_setting_decode($botsaz['setting'] ?? '') : [];
    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => mini_agent_prices_public($setting),
    ]);
}

function mini_agent_prices_set(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $context = mini_agent_context();
    if ($context === null) {
        echo json_encode(['status' => false, 'msg' => 'not_agent', 'obj' => []]);
        return;
    }
    $botsaz = $context['botsaz'];
    if (!is_array($botsaz)) {
        echo json_encode(['status' => false, 'msg' => 'botsaz_not_found', 'obj' => []]);
        return;
    }

    $updates = [];
    foreach (mini_agent_price_keys() as $key) {
        if (!array_key_exists($key, $data)) {
            continue;
        }
        $value = mini_agent_price_value($data[$key]);
        if ($value === null) {
            echo json_encode(['status' => false, 'msg' => 'price_invalid', 'obj' => []]);
            return;
        }
        $updates[$key] = $value;
    }
    if ($updates === []) {
        echo json_encode(['status' => false, 'msg' => 'price_required', 'obj' => []]);
        return;
    }

    // Start from the stored JSON so unrelated settings are never dropped.
    $setting = mini_agent_prices_merge(mini_agent_setting_decode($botsaz['setting'] ?? ''), $updates);
    if (mini_agent_price_below_min($setting)) {
        echo json_encode(['status' => false, 'msg' => 'price_below_min', 'obj' => []]);
        return;
    }
    $encoded = json_encode($setting, JSON_UNESCAPED_UNICODE);
    if ($encoded === false) {
        echo json_encode(['status' => false, 'msg' => 'setting_invalid', 'obj' => []]);
        return;
    }

    // Ownership comes from the authenticated caller: only their botsaz row.
    $stmt = $pdo->prepare('UPDATE botsaz SET setting = ? WHERE id_user = ?');
    $stmt->execute([$encoded, (string) $context['user']['id']]);

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => mini_agent_prices_public($setting),
    ]);
}

/**
 * Validate a customer id before it is ever used to build a wallet path.
 *
 * Customer ids are numeric Telegram ids. Anything else - traversal
 * sequences, separators, surrounding whitespace, arrays or values longer
 * than 20 digits - is rejected here, never at the filesystem layer.
 */
function mini_agent_customer_id($value): ?string
{
    if (!is_scalar($value)) {
        return null;
    }
    $raw = (string) $value;
    return preg_match('/^[0-9]{1,20}$/D', $raw) === 1 ? $raw : null;
}

/**
 * Read a customer's wallet balance from the representative's data directory.
 *
 * The path is built only from server-side values plus an already validated
 * customer id. Both the data directory and the wallet file are resolved with
 * realpath and must stay under their expected roots, so symlinks or crafted
 * names cannot escape. Read-only: the file is never written and the resolved
 * path never leaves this function.
 */
function mini_agent_wallet_balance(string $webRoot, string $instanceName, string $customerId): ?int
{
    if (mini_agent_customer_id($customerId) === null || $instanceName === '') {
        return null;
    }
    $vpnbotRoot = realpath($webRoot . '/vpnbot');
    if ($vpnbotRoot === false || !is_dir($vpnbotRoot)) {
        return null;
    }
    $vpnbotPrefix = rtrim($vpnbotRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    $dataDir = realpath($vpnbotRoot . DIRECTORY_SEPARATOR . $instanceName . DIRECTORY_SEPARATOR . 'data');
    if ($dataDir === false || !is_dir($dataDir) || strncmp($dataDir, $vpnbotPrefix, strlen($vpnbotPrefix)) !== 0) {
        return null;
    }
    $dataPrefix = rtrim($dataDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    $walletPath = realpath($dataDir . DIRECTORY_SEPARATOR . $customerId . DIRECTORY_SEPARATOR . $customerId . '.json');
    if ($walletPath === false || !is_file($walletPath) || strncmp($walletPath, $dataPrefix, strlen($dataPrefix)) !== 0) {
        return null;
    }
    $raw = @file_get_contents($walletPath);
    if ($raw === false || trim($raw) === '') {
        return null;
    }
    $wallet = json_decode($raw, true);
    if (!is_array($wallet) || !isset($wallet['Balance']) || !is_numeric($wallet['Balance'])) {
        return null;
    }
    return (int) $wallet['Balance'];
}

function mini_agent_customers(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET']);
        return;
    }
    $context = mini_agent_context();
    if ($context === null) {
        echo json_encode(['status' => false, 'msg' => 'not_agent', 'obj' => []]);
        return;
    }
    $repId = (string) $context['user']['id'];
    $botsaz = $context['botsaz'];
    $botToken = is_array($botsaz) ? (string) ($botsaz['bot_token'] ?? '') : '';

    $limit = mini_scalar_int($data, 'limit', 10);
    if ($limit < 1) {
        $limit = 10;
    }
    if ($limit > 10) {
        $limit = 10;
    }
    $page = mini_scalar_int($data, 'page', 1);
    if ($page < 1) {
        $page = 1;
    }
    $offset = ($page - 1) * $limit;
    $q = trim(mini_scalar_str($data, 'q'));
    $q = function_exists('mb_substr') ? mb_substr($q, 0, 32) : substr($q, 0, 32);

    $total = 0;
    $items = [];
    // Without a sales-bot token there can be no owned customers: never let an
    // empty token match unattributed invoice rows.
    if ($botToken !== '') {
        // Ownership always comes from the authenticated caller's botsaz row.
        $where = ' WHERE b.id_user = :rep_id AND i.bottype = :bot_token';
        $params = [':rep_id' => $repId, ':bot_token' => $botToken];
        if ($q !== '') {
            $where .= ' AND i.id_user LIKE :q_prefix';
            // Keep user input literal: % and _ must not become LIKE wildcards.
            $params[':q_prefix'] = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        }

        $stmt = $pdo->prepare('SELECT COUNT(DISTINCT i.id_user) FROM invoice i JOIN botsaz b ON i.bottype = b.bot_token' . $where);
        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value, PDO::PARAM_STR);
        }
        $stmt->execute();
        $total = (int) $stmt->fetchColumn();

        // time_sell is a VARCHAR with numeric and legacy datetime formats; both
        // are normalized to a Unix timestamp so last activity sorts correctly.
        $stmt = $pdo->prepare(
            "SELECT i.id_user,
                    COUNT(*) AS orders,
                    COALESCE(SUM(CAST(NULLIF(i.price_product, '') AS SIGNED)), 0) AS paid_sum,
                    MAX(CASE WHEN i.time_sell REGEXP '^[0-9]+$'
                             THEN CAST(i.time_sell AS UNSIGNED)
                             ELSE UNIX_TIMESTAMP(STR_TO_DATE(i.time_sell, '%Y/%m/%d %H:%i:%s'))
                        END) AS last_activity
             FROM invoice i
             JOIN botsaz b ON i.bottype = b.bot_token" . $where . '
             GROUP BY i.id_user
             ORDER BY last_activity DESC, i.id_user ASC
             LIMIT :limit OFFSET :offset'
        );
        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value, PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $items[] = [
                'customer_id' => (string) ($row['id_user'] ?? ''),
                'orders' => (int) ($row['orders'] ?? 0),
                'paid_sum' => (int) ($row['paid_sum'] ?? 0),
                'last_activity' => isset($row['last_activity']) ? (int) $row['last_activity'] : null,
            ];
        }
    }

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'q' => $q,
            'page' => $page,
            'limit' => $limit,
            'total' => $total,
            'total_pages' => $total > 0 ? (int) ceil($total / $limit) : 0,
            'items' => $items,
        ],
    ]);
}

function mini_agent_customer(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET']);
        return;
    }
    $context = mini_agent_context();
    if ($context === null) {
        echo json_encode(['status' => false, 'msg' => 'not_agent', 'obj' => []]);
        return;
    }
    // Validate the id before it can reach any path or query below.
    $customerId = mini_agent_customer_id($data['customer_id'] ?? null);
    if ($customerId === null) {
        echo json_encode(['status' => false, 'msg' => 'customer_id_invalid', 'obj' => []]);
        return;
    }

    $user = $context['user'];
    $botsaz = $context['botsaz'];
    $botToken = is_array($botsaz) ? (string) ($botsaz['bot_token'] ?? '') : '';

    $invoices = [];
    if ($botToken !== '') {
        $stmt = $pdo->prepare(
            "SELECT id_invoice, username, Status, Service_location, time_sell, note, Volume, Service_time, price_product
             FROM invoice
             WHERE bottype = :bot_token AND id_user = :customer_id
             ORDER BY CASE WHEN time_sell REGEXP '^[0-9]+$'
                           THEN CAST(time_sell AS UNSIGNED)
                           ELSE UNIX_TIMESTAMP(STR_TO_DATE(time_sell, '%Y/%m/%d %H:%i:%s'))
                      END DESC"
        );
        $stmt->bindValue(':bot_token', $botToken, PDO::PARAM_STR);
        $stmt->bindValue(':customer_id', $customerId, PDO::PARAM_STR);
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            // Explicit whitelist: bottype, payment data and paths never leave.
            $invoices[] = [
                'id_invoice' => (string) ($row['id_invoice'] ?? ''),
                'username' => (string) ($row['username'] ?? ''),
                'status' => (string) ($row['Status'] ?? ''),
                'location' => (string) ($row['Service_location'] ?? ''),
                'time_sell' => (string) ($row['time_sell'] ?? ''),
                'note' => (string) ($row['note'] ?? ''),
                'volume' => (string) ($row['Volume'] ?? ''),
                'service_time' => (string) ($row['Service_time'] ?? ''),
                'price' => (int) ($row['price_product'] ?? 0),
            ];
        }
    }

    $balance = null;
    if (is_array($botsaz)) {
        // The caller id is authenticated and equals botsaz.id_user; the bot
        // username comes from the caller's own row, never from the request.
        $instanceName = (string) $user['id'] . (string) ($botsaz['username'] ?? '');
        $balance = mini_agent_wallet_balance(dirname(__DIR__), $instanceName, $customerId);
    }

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'customer_id' => $customerId,
            'balance' => $balance,
            'invoices' => $invoices,
        ],
    ]);
}

function mini_admin_product_summary(array $row): array
{
    return [
        'id' => (int) ($row['id'] ?? 0),
        'code' => (string) ($row['code_product'] ?? ''),
        'name' => (string) ($row['name_product'] ?? ''),
        'price' => (int) ($row['price_product'] ?? 0),
        'volume' => (int) ($row['Volume_constraint'] ?? 0),
        'service_time' => (int) ($row['Service_time'] ?? 0),
        'location' => (string) ($row['Location'] ?? ''),
        'agent' => (string) ($row['agent'] ?? ''),
        'note' => (string) ($row['note'] ?? ''),
        'data_limit_reset' => (string) ($row['data_limit_reset'] ?? ''),
        'category' => isset($row['category']) ? (string) $row['category'] : null,
        'status' => (string) ($row['status_product'] ?? ''),
        'one_buy' => (string) ($row['one_buy_status'] ?? '') === '1',
        'limit_ip' => (int) ($row['limit_ip'] ?? 0),
        'display_order' => (int) ($row['display_order'] ?? 0),
    ];
}

function mini_admin_panel_option(array $row): array
{
    return [
        'name' => (string) ($row['name_panel'] ?? ''),
        'code' => (string) ($row['code_panel'] ?? ''),
        'status' => (string) ($row['status'] ?? ''),
    ];
}

function mini_admin_products_list(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    [$page, $limit] = mini_history_pagination($data, 10, 50);
    $offset = ($page - 1) * $limit;
    $q = trim(mini_scalar_str($data, 'q'));
    $category = trim(mini_scalar_str($data, 'category'));
    $panelName = trim(mini_scalar_str($data, 'panel_name'));
    $agent = trim(mini_scalar_str($data, 'agent'));
    if ($agent !== '' && !in_array($agent, ['f', 'n', 'n2'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $clauses = [];
    $params = [];
    if ($q !== '') {
        $qPattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';
        $clauses[] = "(name_product LIKE :q_name ESCAPE '!' OR code_product LIKE :q_code ESCAPE '!')";
        $params[':q_name'] = $qPattern;
        $params[':q_code'] = $qPattern;
    }
    if ($category !== '') {
        $clauses[] = 'category = :category';
        $params[':category'] = $category;
    }
    if ($panelName !== '') {
        $clauses[] = 'Location = :panel_name';
        $params[':panel_name'] = $panelName;
    }
    if ($agent !== '') {
        $clauses[] = 'agent = :agent';
        $params[':agent'] = $agent;
    }
    $whereSql = $clauses === [] ? '' : ' WHERE ' . implode(' AND ', $clauses);

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM product{$whereSql}");
    foreach ($params as $name => $value) {
        $stmt->bindValue($name, $value, PDO::PARAM_STR);
    }
    $stmt->execute();
    $total = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT id, code_product, name_product, price_product, Volume_constraint, Service_time, Location, agent, note, data_limit_reset, category, status_product, one_buy_status, limit_ip, display_order FROM product{$whereSql} ORDER BY display_order, id LIMIT :limit OFFSET :offset");
    foreach ($params as $name => $value) {
        $stmt->bindValue($name, $value, PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = mini_admin_product_summary($row);
    }
    $pages = $total > 0 ? (int) ceil($total / $limit) : 0;

    $stmt = $pdo->prepare('SELECT name_panel, code_panel, status FROM marzban_panel ORDER BY display_order, id');
    $stmt->execute();
    $panels = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $panelRow) {
        $panels[] = mini_admin_panel_option($panelRow);
    }

    $stmt = $pdo->prepare('SELECT id, remark, display_order FROM category ORDER BY display_order, id');
    $stmt->execute();
    $categories = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $categoryRow) {
        $categories[] = mini_admin_category_summary($categoryRow);
    }

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'panels' => $panels,
            'categories' => $categories,
        ],
    ]);
}

function mini_admin_product_detail(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $productId = mini_scalar_int($data, 'product_id', 0);
    if ($productId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT id, code_product, name_product, price_product, Volume_constraint, Service_time, Location, agent, note, data_limit_reset, category, status_product, one_buy_status, limit_ip, display_order FROM product WHERE id = :product_id');
    $stmt->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $nameProduct = (string) ($row['name_product'] ?? '');
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM invoice WHERE name_product = :name_product');
    $stmt->bindValue(':name_product', $nameProduct, PDO::PARAM_STR);
    $stmt->execute();
    $countInvoice = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare('SELECT COALESCE(SUM(price_product), 0) FROM invoice WHERE name_product = :name_product');
    $stmt->bindValue(':name_product', $nameProduct, PDO::PARAM_STR);
    $stmt->execute();
    $sumInvoice = (int) $stmt->fetchColumn();

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'product' => mini_admin_product_summary($row),
            'count_invoice' => $countInvoice,
            'sum_invoice' => $sumInvoice,
        ],
    ]);
}

function mini_admin_product_create(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $name = trim(mini_scalar_str($data, 'name'));
    $nameLength = function_exists('mb_strlen') ? mb_strlen($name) : strlen($name);
    if ($name === '' || $nameLength > 150 || containsHtmlMarkup($name)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM product WHERE name_product = :name');
    $stmt->bindValue(':name', $name, PDO::PARAM_STR);
    $stmt->execute();
    if ((int) $stmt->fetchColumn() !== 0) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'name_exists', 'obj' => []]);
        return;
    }

    $location = trim(mini_scalar_str($data, 'location'));
    if ($location === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    if ($location !== '/all') {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM marzban_panel WHERE name_panel = :location');
        $stmt->bindValue(':location', $location, PDO::PARAM_STR);
        $stmt->execute();
        if ((int) $stmt->fetchColumn() === 0) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
    }

    $agent = trim(mini_scalar_str($data, 'agent', 'f'));
    if ($agent === '') {
        $agent = 'f';
    }
    if (!in_array($agent, ['f', 'n', 'n2'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $price = mini_scalar_int($data, 'price', 0);
    $volume = mini_scalar_int($data, 'volume', 0);
    $serviceTime = mini_scalar_int($data, 'service_time', 0);
    if ($price < 0 || $volume < 0 || $serviceTime < 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $note = trim(mini_scalar_str($data, 'note'));
    $noteLength = function_exists('mb_strlen') ? mb_strlen($note) : strlen($note);
    if ($noteLength > 2000) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $dataLimitReset = trim(mini_scalar_str($data, 'data_limit_reset', 'no_reset'));
    if ($dataLimitReset === '') {
        $dataLimitReset = 'no_reset';
    }
    $resetLength = function_exists('mb_strlen') ? mb_strlen($dataLimitReset) : strlen($dataLimitReset);
    if ($resetLength > 100) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $category = trim(mini_scalar_str($data, 'category'));
    if ($category === '') {
        $category = null;
    } else {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM category WHERE remark = :category');
        $stmt->bindValue(':category', $category, PDO::PARAM_STR);
        $stmt->execute();
        if ((int) $stmt->fetchColumn() === 0) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
    }

    $code = '';
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $candidate = bin2hex(random_bytes(3));
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM product WHERE code_product = :code');
        $stmt->bindValue(':code', $candidate, PDO::PARAM_STR);
        $stmt->execute();
        if ((int) $stmt->fetchColumn() === 0) {
            $code = $candidate;
            break;
        }
    }
    if ($code === '') {
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare("INSERT INTO product (code_product, name_product, price_product, Volume_constraint, Service_time, Location, agent, note, data_limit_reset, category, one_buy_status, hide_panel) VALUES (:code_product, :name_product, :price_product, :Volume_constraint, :Service_time, :Location, :agent, :note, :data_limit_reset, :category, '0', '{}')");
    $stmt->bindValue(':code_product', $code, PDO::PARAM_STR);
    $stmt->bindValue(':name_product', $name, PDO::PARAM_STR);
    $stmt->bindValue(':price_product', $price, PDO::PARAM_INT);
    $stmt->bindValue(':Volume_constraint', $volume, PDO::PARAM_INT);
    $stmt->bindValue(':Service_time', $serviceTime, PDO::PARAM_INT);
    $stmt->bindValue(':Location', $location, PDO::PARAM_STR);
    $stmt->bindValue(':agent', $agent, PDO::PARAM_STR);
    $stmt->bindValue(':note', $note, PDO::PARAM_STR);
    $stmt->bindValue(':data_limit_reset', $dataLimitReset, PDO::PARAM_STR);
    if ($category === null) {
        $stmt->bindValue(':category', null, PDO::PARAM_NULL);
    } else {
        $stmt->bindValue(':category', $category, PDO::PARAM_STR);
    }
    $stmt->execute();
    $productId = (int) $pdo->lastInsertId();

    $stmt = $pdo->prepare('UPDATE product SET display_order = id WHERE id = :product_id');
    $stmt->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $stmt->execute();

    clearSelectCache('product');
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['id' => $productId]]);
}

function mini_admin_product_update(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $productId = mini_scalar_int($data, 'product_id', 0);
    if ($productId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $stmt = $pdo->prepare('SELECT id, name_product FROM product WHERE id = :product_id LIMIT 1');
    $stmt->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $stmt->execute();
    $productRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($productRow)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    $oldName = (string) ($productRow['name_product'] ?? '');

    $setParts = [];
    $params = [];
    $changed = [];
    $nameChanged = false;
    $newName = '';

    if (array_key_exists('name', $data)) {
        $name = trim(mini_scalar_str($data, 'name'));
        $nameLength = function_exists('mb_strlen') ? mb_strlen($name) : strlen($name);
        if ($name === '' || $nameLength > 150 || containsHtmlMarkup($name)) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM product WHERE name_product = :name AND id <> :product_id');
        $stmt->bindValue(':name', $name, PDO::PARAM_STR);
        $stmt->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $stmt->execute();
        if ((int) $stmt->fetchColumn() !== 0) {
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'name_exists', 'obj' => []]);
            return;
        }
        $setParts[] = 'name_product = :name_product';
        $params[':name_product'] = $name;
        $changed[] = 'name';
        if ($name !== $oldName) {
            $nameChanged = true;
            $newName = $name;
        }
    }
    if (array_key_exists('price', $data)) {
        $price = mini_scalar_int($data, 'price', 0);
        if ($price < 0) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $setParts[] = 'price_product = :price_product';
        $params[':price_product'] = $price;
        $changed[] = 'price';
    }
    if (array_key_exists('volume', $data)) {
        $volume = mini_scalar_int($data, 'volume', 0);
        if ($volume < 0) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $setParts[] = 'Volume_constraint = :Volume_constraint';
        $params[':Volume_constraint'] = $volume;
        $changed[] = 'volume';
    }
    if (array_key_exists('service_time', $data)) {
        $serviceTime = mini_scalar_int($data, 'service_time', 0);
        if ($serviceTime < 0) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $setParts[] = 'Service_time = :Service_time';
        $params[':Service_time'] = $serviceTime;
        $changed[] = 'service_time';
    }
    if (array_key_exists('location', $data)) {
        $location = trim(mini_scalar_str($data, 'location'));
        if ($location === '') {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        if ($location !== '/all') {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM marzban_panel WHERE name_panel = :location');
            $stmt->bindValue(':location', $location, PDO::PARAM_STR);
            $stmt->execute();
            if ((int) $stmt->fetchColumn() === 0) {
                http_response_code(422);
                echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
                return;
            }
        }
        $setParts[] = 'Location = :Location';
        $params[':Location'] = $location;
        $changed[] = 'location';
    }
    if (array_key_exists('agent', $data)) {
        $agent = trim(mini_scalar_str($data, 'agent', 'f'));
        if ($agent === '') {
            $agent = 'f';
        }
        if (!in_array($agent, ['f', 'n', 'n2'], true)) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $setParts[] = 'agent = :agent';
        $params[':agent'] = $agent;
        $changed[] = 'agent';
    }
    if (array_key_exists('note', $data)) {
        $note = trim(mini_scalar_str($data, 'note'));
        $noteLength = function_exists('mb_strlen') ? mb_strlen($note) : strlen($note);
        if ($noteLength > 2000) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $setParts[] = 'note = :note';
        $params[':note'] = $note;
        $changed[] = 'note';
    }
    if (array_key_exists('data_limit_reset', $data)) {
        $dataLimitReset = trim(mini_scalar_str($data, 'data_limit_reset', 'no_reset'));
        if ($dataLimitReset === '') {
            $dataLimitReset = 'no_reset';
        }
        $resetLength = function_exists('mb_strlen') ? mb_strlen($dataLimitReset) : strlen($dataLimitReset);
        if ($resetLength > 100) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $setParts[] = 'data_limit_reset = :data_limit_reset';
        $params[':data_limit_reset'] = $dataLimitReset;
        $changed[] = 'data_limit_reset';
    }
    if (array_key_exists('category', $data)) {
        $category = trim(mini_scalar_str($data, 'category'));
        if ($category === '') {
            $category = null;
        } else {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM category WHERE remark = :category');
            $stmt->bindValue(':category', $category, PDO::PARAM_STR);
            $stmt->execute();
            if ((int) $stmt->fetchColumn() === 0) {
                http_response_code(422);
                echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
                return;
            }
        }
        $setParts[] = 'category = :category';
        $params[':category'] = $category;
        $changed[] = 'category';
    }
    if (array_key_exists('limit_ip', $data)) {
        $limitIp = mini_scalar_int($data, 'limit_ip', 0);
        if ($limitIp < 0) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $setParts[] = 'limit_ip = :limit_ip';
        $params[':limit_ip'] = $limitIp;
        $changed[] = 'limit_ip';
    }

    if ($setParts === []) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    try {
        $pdo->beginTransaction();
        if ($nameChanged) {
            $stmt = $pdo->prepare('UPDATE invoice SET name_product = :new_name WHERE name_product = :old_name');
            $stmt->bindValue(':new_name', $newName, PDO::PARAM_STR);
            $stmt->bindValue(':old_name', $oldName, PDO::PARAM_STR);
            $stmt->execute();
        }
        $stmt = $pdo->prepare('UPDATE product SET ' . implode(', ', $setParts) . ' WHERE id = :product_id');
        foreach ($params as $placeholder => $value) {
            if ($value === null) {
                $stmt->bindValue($placeholder, null, PDO::PARAM_NULL);
            } elseif (is_int($value)) {
                $stmt->bindValue($placeholder, $value, PDO::PARAM_INT);
            } else {
                $stmt->bindValue($placeholder, $value, PDO::PARAM_STR);
            }
        }
        $stmt->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $stmt->execute();
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_product_update: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    }

    clearSelectCache('product');
    if ($nameChanged) {
        clearSelectCache('invoice');
    }
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['changed' => $changed]]);
}

function mini_admin_product_delete(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? $data['user_id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_product_delete', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $productId = mini_scalar_int($data, 'product_id', 0);
    if ($productId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT code_product FROM product WHERE id = :product_id LIMIT 1');
    $stmt->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $stmt->execute();
    $productRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($productRow)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    $code = (string) ($productRow['code_product'] ?? '');

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM DiscountSell WHERE code_product = :code_product');
    $stmt->bindValue(':code_product', $code, PDO::PARAM_STR);
    $stmt->execute();
    if ((int) $stmt->fetchColumn() !== 0) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'product_in_use', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('DELETE FROM product WHERE id = :product_id');
    $stmt->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $stmt->execute();
    if ($stmt->rowCount() !== 1) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'already_deleted', 'obj' => []]);
        return;
    }

    clearSelectCache('product');
    logApiRequest($headers, ['product_id' => $productId, 'code_product' => $code, 'actor_id' => $actorId], 'admin_product_delete');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['deleted' => true]]);
    mini_idempotency_store($pdo, $actorId, 'admin_product_delete', $idemKey, $responseJson);
    echo $responseJson;
}

function mini_admin_product_toggle(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $productId = mini_scalar_int($data, 'product_id', 0);
    if ($productId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM product WHERE id = :product_id');
    $stmt->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $stmt->execute();
    if ((int) $stmt->fetchColumn() === 0) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $field = trim(mini_scalar_str($data, 'field'));
    $fieldColumns = ['sale' => 'status_product', 'first_purchase' => 'one_buy_status'];
    if (!isset($fieldColumns[$field])) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $column = $fieldColumns[$field];
    if (!array_key_exists('enabled', $data) || !is_scalar($data['enabled'])) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $enabledRaw = $data['enabled'];
    if (is_string($enabledRaw) && trim($enabledRaw) === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $enabled = filter_var($enabledRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    if ($enabled === null) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    if ($column === 'status_product') {
        $value = $enabled ? 'active' : 'disable';
        $stmt = $pdo->prepare('UPDATE product SET status_product = :status WHERE id = :product_id');
        $stmt->bindValue(':status', $value, PDO::PARAM_STR);
        $stmt->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $stmt->execute();
    } else {
        $value = $enabled ? '1' : '0';
        $stmt = $pdo->prepare('UPDATE product SET one_buy_status = :one_buy WHERE id = :product_id');
        $stmt->bindValue(':one_buy', $value, PDO::PARAM_STR);
        $stmt->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $stmt->execute();
    }

    clearSelectCache('product');
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['field' => $field, 'value' => $value]]);
}

function mini_admin_products_group_price(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? $data['user_id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_products_group_price', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $panelName = trim(mini_scalar_str($data, 'panel_name'));
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM marzban_panel WHERE name_panel = :location');
    $stmt->bindValue(':location', $panelName, PDO::PARAM_STR);
    $stmt->execute();
    if ((int) $stmt->fetchColumn() === 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $agent = trim(mini_scalar_str($data, 'agent'));
    if (!in_array($agent, ['f', 'n', 'n2'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $direction = trim(mini_scalar_str($data, 'direction'));
    if (!in_array($direction, ['increase', 'decrease'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $mode = trim(mini_scalar_str($data, 'mode', 'static'));
    if ($mode === '') {
        $mode = 'static';
    }
    if (!in_array($mode, ['static', 'percent'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    if ($direction === 'decrease' && $mode === 'percent') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $amount = mini_scalar_int($data, 'amount', 0);
    if ($amount <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM product WHERE Location = :location AND agent = :agent');
    $stmt->bindValue(':location', $panelName, PDO::PARAM_STR);
    $stmt->bindValue(':agent', $agent, PDO::PARAM_STR);
    $stmt->execute();
    if ((int) $stmt->fetchColumn() === 0) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    if ($direction === 'decrease') {
        $stmt = $pdo->prepare('UPDATE product SET price_product = ROUND(price_product - :amount) WHERE Location = :location AND agent = :agent');
    } elseif ($mode === 'static') {
        $stmt = $pdo->prepare('UPDATE product SET price_product = price_product + :amount WHERE Location = :location AND agent = :agent');
    } else {
        $stmt = $pdo->prepare('UPDATE product SET price_product = price_product + (price_product * :amount / 100) WHERE Location = :location AND agent = :agent');
    }
    $stmt->bindValue(':amount', $amount, PDO::PARAM_INT);
    $stmt->bindValue(':location', $panelName, PDO::PARAM_STR);
    $stmt->bindValue(':agent', $agent, PDO::PARAM_STR);
    $stmt->execute();
    $affected = $stmt->rowCount();
    clearSelectCache('product');
    logApiRequest($headers, ['panel_name' => $panelName, 'agent' => $agent, 'direction' => $direction, 'mode' => $mode, 'amount' => $amount, 'affected' => $affected, 'actor_id' => $actorId], 'admin_products_group_price');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['affected' => $affected]]);
    mini_idempotency_store($pdo, $actorId, 'admin_products_group_price', $idemKey, $responseJson);
    echo $responseJson;
}

function mini_admin_category_summary(array $row): array
{
    return [
        'id' => (int) ($row['id'] ?? 0),
        'remark' => (string) ($row['remark'] ?? ''),
        'display_order' => (int) ($row['display_order'] ?? 0),
    ];
}

function mini_admin_categories_list(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    [$page, $limit] = mini_history_pagination($data, 10, 50);
    $offset = ($page - 1) * $limit;
    $q = trim(mini_scalar_str($data, 'q'));

    $clauses = [];
    $params = [];
    if ($q !== '') {
        $qPattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';
        $clauses[] = "remark LIKE :q_remark ESCAPE '!'";
        $params[':q_remark'] = $qPattern;
    }
    $whereSql = $clauses === [] ? '' : ' WHERE ' . implode(' AND ', $clauses);

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM category{$whereSql}");
    foreach ($params as $name => $value) {
        $stmt->bindValue($name, $value, PDO::PARAM_STR);
    }
    $stmt->execute();
    $total = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT id, remark, display_order FROM category{$whereSql} ORDER BY display_order, id LIMIT :limit OFFSET :offset");
    foreach ($params as $name => $value) {
        $stmt->bindValue($name, $value, PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = mini_admin_category_summary($row);
    }
    $pages = $total > 0 ? (int) ceil($total / $limit) : 0;

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ],
    ]);
}

function mini_admin_category_create(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $remark = trim(mini_scalar_str($data, 'remark'));
    $remarkLength = function_exists('mb_strlen') ? mb_strlen($remark) : strlen($remark);
    if ($remark === '' || $remarkLength > 500) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM category WHERE remark = :remark');
    $stmt->bindValue(':remark', $remark, PDO::PARAM_STR);
    $stmt->execute();
    if ((int) $stmt->fetchColumn() !== 0) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'name_exists', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('INSERT INTO category (remark) VALUES (:remark)');
    $stmt->bindValue(':remark', $remark, PDO::PARAM_STR);
    $stmt->execute();
    $id = (int)$pdo->lastInsertId();

    $stmt = $pdo->prepare('UPDATE category SET display_order = id WHERE id = :category_id');
    $stmt->bindValue(':category_id', $id, PDO::PARAM_INT);
    $stmt->execute();

    clearSelectCache('category');
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['id' => $id]]);
}

function mini_admin_category_update(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $categoryId = mini_scalar_int($data, 'category_id', 0);
    if ($categoryId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $remark = trim(mini_scalar_str($data, 'remark'));
    $remarkLength = function_exists('mb_strlen') ? mb_strlen($remark) : strlen($remark);
    if ($remark === '' || $remarkLength > 500) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id, remark FROM category WHERE id = :category_id FOR UPDATE');
        $stmt->bindValue(':category_id', $categoryId, PDO::PARAM_INT);
        $stmt->execute();
        $categoryRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($categoryRow)) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }

        $stmt = $pdo->prepare('SELECT COUNT(*) FROM category WHERE remark = :remark AND id <> :category_id');
        $stmt->bindValue(':remark', $remark, PDO::PARAM_STR);
        $stmt->bindValue(':category_id', $categoryId, PDO::PARAM_INT);
        $stmt->execute();
        if ((int) $stmt->fetchColumn() !== 0) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'name_exists', 'obj' => []]);
            return;
        }

        $oldRemark = (string) ($categoryRow['remark'] ?? '');
        $stmt = $pdo->prepare('UPDATE product SET category = :new_category WHERE BINARY category = :old_category');
        $stmt->bindValue(':new_category', $remark, PDO::PARAM_STR);
        $stmt->bindValue(':old_category', $oldRemark, PDO::PARAM_STR);
        $stmt->execute();

        $stmt = $pdo->prepare('UPDATE category SET remark = :remark WHERE id = :category_id');
        $stmt->bindValue(':remark', $remark, PDO::PARAM_STR);
        $stmt->bindValue(':category_id', $categoryId, PDO::PARAM_INT);
        $stmt->execute();
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_category_update: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    }

    clearSelectCache('category');
    clearSelectCache('product');
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['remark' => $remark]]);
}

function mini_admin_category_delete(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? $data['user_id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_category_delete', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $categoryId = mini_scalar_int($data, 'category_id', 0);
    if ($categoryId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT remark FROM category WHERE id = :category_id LIMIT 1');
    $stmt->bindValue(':category_id', $categoryId, PDO::PARAM_INT);
    $stmt->execute();
    $categoryRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($categoryRow)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    $remark = (string) ($categoryRow['remark'] ?? '');

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM product WHERE BINARY category = :remark');
    $stmt->bindValue(':remark', $remark, PDO::PARAM_STR);
    $stmt->execute();
    if ((int) $stmt->fetchColumn() !== 0) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'category_in_use', 'obj' => []]);
        return;
    }

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT remark FROM category WHERE id = :category_id FOR UPDATE');
        $stmt->bindValue(':category_id', $categoryId, PDO::PARAM_INT);
        $stmt->execute();
        $lockedRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($lockedRow)) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }
        $lockedRemark = (string) ($lockedRow['remark'] ?? '');
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM product WHERE BINARY category = :remark');
        $stmt->bindValue(':remark', $lockedRemark, PDO::PARAM_STR);
        $stmt->execute();
        if ((int) $stmt->fetchColumn() !== 0) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'category_in_use', 'obj' => []]);
            return;
        }
        $stmt = $pdo->prepare('DELETE FROM category WHERE id = :category_id');
        $stmt->bindValue(':category_id', $categoryId, PDO::PARAM_INT);
        $stmt->execute();
        if ($stmt->rowCount() !== 1) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'already_deleted', 'obj' => []]);
            return;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_category_delete: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    }

    clearSelectCache('category');
    logApiRequest($headers, ['category_id' => $categoryId, 'actor_id' => $actorId], 'admin_category_delete');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['deleted' => true]]);
    mini_idempotency_store($pdo, $actorId, 'admin_category_delete', $idemKey, $responseJson);
    echo $responseJson;
}

function mini_admin_giftcode_dto(array $row): array
{
    return [
        'id' => (int) ($row['id'] ?? 0),
        'code' => (string) ($row['code'] ?? ''),
        'price' => (int) ($row['price'] ?? 0),
        'limit_use' => (int) ($row['limituse'] ?? 0),
        'limit_used' => (int) ($row['limitused'] ?? 0),
    ];
}

function mini_admin_giftcodes_list(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    [$page, $limit] = mini_history_pagination($data, 10, 50);
    $offset = ($page - 1) * $limit;
    $q = trim(mini_scalar_str($data, 'q'));

    $clauses = [];
    $params = [];
    if ($q !== '') {
        $qPattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';
        $clauses[] = "code LIKE :q_code ESCAPE '!'";
        $params[':q_code'] = $qPattern;
    }
    $whereSql = $clauses === [] ? '' : ' WHERE ' . implode(' AND ', $clauses);

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM Discount{$whereSql}");
    foreach ($params as $name => $value) {
        $stmt->bindValue($name, $value, PDO::PARAM_STR);
    }
    $stmt->execute();
    $total = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT id, code, price, limituse, limitused FROM Discount{$whereSql} ORDER BY id LIMIT :limit OFFSET :offset");
    foreach ($params as $name => $value) {
        $stmt->bindValue($name, $value, PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = mini_admin_giftcode_dto($row);
    }
    $pages = $total > 0 ? (int) ceil($total / $limit) : 0;

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ],
    ]);
}

function mini_admin_giftcodes_detail(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $giftcodeId = mini_scalar_int($data, 'giftcode_id', 0);
    if ($giftcodeId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT id, code, price, limituse, limitused FROM Discount WHERE id = :giftcode_id LIMIT 1');
    $stmt->bindValue(':giftcode_id', $giftcodeId, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => mini_admin_giftcode_dto($row),
    ]);
}

function mini_admin_giftcodes_create(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $code = trim(mini_scalar_str($data, 'code'));
    if (!preg_match('/^[A-Za-z0-9]{1,64}$/', $code)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM DiscountSell WHERE codeDiscount = :code');
    $stmt->bindValue(':code', $code, PDO::PARAM_STR);
    $stmt->execute();
    $existsDiscountSell = (int) $stmt->fetchColumn() !== 0;
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM Discount WHERE code = :code');
    $stmt->bindValue(':code', $code, PDO::PARAM_STR);
    $stmt->execute();
    $existsDiscount = (int) $stmt->fetchColumn() !== 0;
    if ($existsDiscountSell || $existsDiscount) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'code_exists', 'obj' => []]);
        return;
    }

    $price = mini_scalar_int($data, 'price', 0);
    $limitUse = mini_scalar_int($data, 'limit_use', 0);
    if ($price < 0 || $limitUse < 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('INSERT INTO Discount (code, price, limituse, limitused) VALUES (:code, :price, :limituse, 0)');
    $stmt->bindValue(':code', $code, PDO::PARAM_STR);
    $stmt->bindValue(':price', $price, PDO::PARAM_INT);
    $stmt->bindValue(':limituse', $limitUse, PDO::PARAM_INT);
    $stmt->execute();
    $id = (int) $pdo->lastInsertId();

    clearSelectCache('Discount');
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['id' => $id]]);
}

function mini_admin_giftcodes_delete(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? $data['user_id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_giftcodes_delete', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $giftcodeId = mini_scalar_int($data, 'giftcode_id', 0);
    if ($giftcodeId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT code FROM Discount WHERE id = :giftcode_id LIMIT 1');
    $stmt->bindValue(':giftcode_id', $giftcodeId, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    $code = (string) ($row['code'] ?? '');

    $stmt = $pdo->prepare('DELETE FROM Discount WHERE id = :giftcode_id');
    $stmt->bindValue(':giftcode_id', $giftcodeId, PDO::PARAM_INT);
    $stmt->execute();
    if ($stmt->rowCount() !== 1) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'already_deleted', 'obj' => []]);
        return;
    }

    clearSelectCache('Discount');
    logApiRequest($headers, ['giftcode_id' => $giftcodeId, 'code' => $code, 'actor_id' => $actorId], 'admin_giftcodes_delete');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['deleted' => true]]);
    mini_idempotency_store($pdo, $actorId, 'admin_giftcodes_delete', $idemKey, $responseJson);
    echo $responseJson;
}

function mini_admin_discount_dto(array $row): array
{
    global $pdo;

    $productCode = (string) ($row['code_product'] ?? '');
    $productName = null;
    if ($productCode !== '' && $productCode !== 'all') {
        $stmt = $pdo->prepare('SELECT name_product FROM product WHERE code_product = :code_product LIMIT 1');
        $stmt->bindValue(':code_product', $productCode, PDO::PARAM_STR);
        $stmt->execute();
        $resolvedProductName = $stmt->fetchColumn();
        $productName = is_string($resolvedProductName) ? $resolvedProductName : null;
    }
    $panelCode = (string) ($row['code_panel'] ?? '');
    $panelName = null;
    if ($panelCode !== '' && $panelCode !== '/all') {
        $stmt = $pdo->prepare('SELECT name_panel FROM marzban_panel WHERE code_panel = :code_panel LIMIT 1');
        $stmt->bindValue(':code_panel', $panelCode, PDO::PARAM_STR);
        $stmt->execute();
        $resolvedPanelName = $stmt->fetchColumn();
        $panelName = is_string($resolvedPanelName) ? $resolvedPanelName : null;
    }

    return [
        'id' => (int) ($row['id'] ?? 0),
        'code' => (string) ($row['codeDiscount'] ?? ''),
        'percent' => (int) ($row['price'] ?? 0),
        'limit' => (int) ($row['limitDiscount'] ?? 0),
        'used' => (int) ($row['usedDiscount'] ?? 0),
        'agent' => (string) ($row['agent'] ?? ''),
        'use_first' => (string) ($row['usefirst'] ?? ''),
        'use_user' => (string) ($row['useuser'] ?? ''),
        'product_code' => $productCode,
        'product_name' => $productName,
        'panel_code' => $panelCode,
        'panel_name' => $panelName,
        'time' => (string) ($row['time'] ?? ''),
        'type' => (string) ($row['type'] ?? ''),
    ];
}

function mini_admin_discounts_list(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    [$page, $limit] = mini_history_pagination($data, 10, 50);
    $offset = ($page - 1) * $limit;
    $q = trim(mini_scalar_str($data, 'q'));

    $clauses = [];
    $params = [];
    if ($q !== '') {
        $qPattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';
        $clauses[] = "codeDiscount LIKE :q_code ESCAPE '!'";
        $params[':q_code'] = $qPattern;
    }
    $whereSql = $clauses === [] ? '' : ' WHERE ' . implode(' AND ', $clauses);

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM DiscountSell{$whereSql}");
    foreach ($params as $name => $value) {
        $stmt->bindValue($name, $value, PDO::PARAM_STR);
    }
    $stmt->execute();
    $total = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT id, codeDiscount, price, limitDiscount, usedDiscount, agent, usefirst, useuser, code_product, code_panel, time, type FROM DiscountSell{$whereSql} ORDER BY id LIMIT :limit OFFSET :offset");
    foreach ($params as $name => $value) {
        $stmt->bindValue($name, $value, PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = mini_admin_discount_dto($row);
    }
    $pages = $total > 0 ? (int) ceil($total / $limit) : 0;

    $stmt = $pdo->prepare('SELECT code_product, name_product FROM product ORDER BY display_order, id');
    $stmt->execute();
    $products = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $productRow) {
        $products[] = [
            'code' => (string) ($productRow['code_product'] ?? ''),
            'name' => (string) ($productRow['name_product'] ?? ''),
        ];
    }

    $stmt = $pdo->prepare('SELECT name_panel, code_panel, status FROM marzban_panel ORDER BY display_order, id');
    $stmt->execute();
    $panels = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $panelRow) {
        $panels[] = mini_admin_panel_option($panelRow);
    }

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'products' => $products,
            'panels' => $panels,
        ],
    ]);
}

function mini_admin_discounts_detail(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $discountId = mini_scalar_int($data, 'discount_id', 0);
    if ($discountId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT id, codeDiscount, price, limitDiscount, usedDiscount, agent, usefirst, useuser, code_product, code_panel, time, type FROM DiscountSell WHERE id = :discount_id LIMIT 1');
    $stmt->bindValue(':discount_id', $discountId, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => mini_admin_discount_dto($row),
    ]);
}

function mini_admin_discounts_create(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $code = trim(mini_scalar_str($data, 'code'));
    if (!preg_match('/^[A-Za-z0-9]{1,64}$/', $code)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM DiscountSell WHERE codeDiscount = :code');
    $stmt->bindValue(':code', $code, PDO::PARAM_STR);
    $stmt->execute();
    $existsDiscountSell = (int) $stmt->fetchColumn() !== 0;
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM Discount WHERE code = :code');
    $stmt->bindValue(':code', $code, PDO::PARAM_STR);
    $stmt->execute();
    $existsDiscount = (int) $stmt->fetchColumn() !== 0;
    if ($existsDiscountSell || $existsDiscount) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'code_exists', 'obj' => []]);
        return;
    }

    $percent = mini_scalar_int($data, 'percent', 0);
    if ($percent < 1 || $percent > 100) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $limitUse = mini_scalar_int($data, 'limit_use', 0);
    if ($limitUse < 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $agent = trim(mini_scalar_str($data, 'agent', 'allusers'));
    if ($agent === '') {
        $agent = 'allusers';
    }
    if (!in_array($agent, ['f', 'n', 'n2', 'allusers'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $useFirst = trim(mini_scalar_str($data, 'use_first', '0'));
    if ($useFirst === '') {
        $useFirst = '0';
    }
    if (!in_array($useFirst, ['0', '1'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $useUser = mini_scalar_int($data, 'use_user', 0);
    if ($useUser < 0 || ($limitUse > 0 && $useUser > $limitUse)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $productCode = trim(mini_scalar_str($data, 'product_code', 'all'));
    if ($productCode === '') {
        $productCode = 'all';
    }
    if ($productCode !== 'all') {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM product WHERE code_product = :code_product');
        $stmt->bindValue(':code_product', $productCode, PDO::PARAM_STR);
        $stmt->execute();
        if ((int) $stmt->fetchColumn() === 0) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
    }
    $panelCode = trim(mini_scalar_str($data, 'panel_code', '/all'));
    if ($panelCode === '') {
        $panelCode = '/all';
    }
    if ($panelCode !== '/all') {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM marzban_panel WHERE code_panel = :code_panel');
        $stmt->bindValue(':code_panel', $panelCode, PDO::PARAM_STR);
        $stmt->execute();
        if ((int) $stmt->fetchColumn() === 0) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
    }

    $hours = mini_scalar_int($data, 'hours', 0);
    if ($hours < 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $time = $hours === 0 ? '0' : (string) (time() + ($hours * 3600));

    $type = trim(mini_scalar_str($data, 'type', 'all'));
    if ($type === '') {
        $type = 'all';
    }
    if (!in_array($type, ['buy', 'extend', 'all'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('INSERT INTO DiscountSell (codeDiscount, price, limitDiscount, usedDiscount, agent, usefirst, useuser, code_product, code_panel, time, type) VALUES (:codeDiscount, :price, :limitDiscount, :usedDiscount, :agent, :usefirst, :useuser, :code_product, :code_panel, :time, :type)');
    $stmt->bindValue(':codeDiscount', $code, PDO::PARAM_STR);
    $stmt->bindValue(':price', $percent, PDO::PARAM_INT);
    $stmt->bindValue(':limitDiscount', $limitUse, PDO::PARAM_INT);
    $stmt->bindValue(':usedDiscount', 0, PDO::PARAM_INT);
    $stmt->bindValue(':agent', $agent, PDO::PARAM_STR);
    $stmt->bindValue(':usefirst', $useFirst, PDO::PARAM_STR);
    $stmt->bindValue(':useuser', (string) $useUser, PDO::PARAM_STR);
    $stmt->bindValue(':code_product', $productCode, PDO::PARAM_STR);
    $stmt->bindValue(':code_panel', $panelCode, PDO::PARAM_STR);
    $stmt->bindValue(':time', $time, PDO::PARAM_STR);
    $stmt->bindValue(':type', $type, PDO::PARAM_STR);
    $stmt->execute();
    $id = (int) $pdo->lastInsertId();

    clearSelectCache('DiscountSell');
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['id' => $id]]);
}

function mini_admin_discounts_update(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $discountId = mini_scalar_int($data, 'discount_id', 0);
    if ($discountId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT id, codeDiscount, price, limitDiscount, usedDiscount, agent, usefirst, useuser, code_product, code_panel, time, type FROM DiscountSell WHERE id = :discount_id LIMIT 1');
    $stmt->bindValue(':discount_id', $discountId, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $hasHours = array_key_exists('hours', $data);
    $hasLimitUse = array_key_exists('limit_use', $data);
    if (!$hasHours && !$hasLimitUse) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $changed = [];
    $hours = 0;
    if ($hasHours) {
        $hours = mini_scalar_int($data, 'hours', 0);
        if ($hours < 0) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $changed[] = 'hours';
    }
    $limitUse = 0;
    if ($hasLimitUse) {
        $limitUse = mini_scalar_int($data, 'limit_use', 0);
        if ($limitUse < 0) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $changed[] = 'limit_use';
    }

    $time = $hasHours ? ($hours === 0 ? '0' : (string) (time() + ($hours * 3600))) : (string) $row['time'];
    $limit = $hasLimitUse ? (string) $limitUse : (string) $row['limitDiscount'];

    $stmt = $pdo->prepare('UPDATE DiscountSell SET time = :time, limitDiscount = :limit WHERE id = :discount_id');
    $stmt->bindValue(':time', $time, PDO::PARAM_STR);
    $stmt->bindValue(':limit', $limit, PDO::PARAM_STR);
    $stmt->bindValue(':discount_id', $discountId, PDO::PARAM_INT);
    $stmt->execute();

    clearSelectCache('DiscountSell');
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['changed' => $changed]]);
}

function mini_admin_discounts_delete(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? $data['user_id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_discounts_delete', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $discountId = mini_scalar_int($data, 'discount_id', 0);
    if ($discountId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT codeDiscount FROM DiscountSell WHERE id = :discount_id LIMIT 1');
    $stmt->bindValue(':discount_id', $discountId, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    $code = (string) ($row['codeDiscount'] ?? '');

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('DELETE FROM Giftcodeconsumed WHERE code = :code');
        $stmt->bindValue(':code', $code, PDO::PARAM_STR);
        $stmt->execute();
        $stmt = $pdo->prepare('DELETE FROM DiscountSell WHERE id = :discount_id');
        $stmt->bindValue(':discount_id', $discountId, PDO::PARAM_INT);
        $stmt->execute();
        if ($stmt->rowCount() !== 1) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'already_deleted', 'obj' => []]);
            return;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_discounts_delete: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    }

    clearSelectCache('DiscountSell');
    logApiRequest($headers, ['discount_id' => $discountId, 'actor_id' => $actorId], 'admin_discounts_delete');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['deleted' => true]]);
    mini_idempotency_store($pdo, $actorId, 'admin_discounts_delete', $idemKey, $responseJson);
    echo $responseJson;
}

function mini_admin_ticket_dto(array $row): array
{
    return [
        'id' => (int) ($row['id'] ?? 0),
        'tracking' => (string) ($row['Tracking'] ?? ''),
        'id_user' => (string) ($row['iduser'] ?? ''),
        'username' => (string) ($row['username'] ?? ''),
        'department' => (string) ($row['name_departman'] ?? ''),
        'text' => (string) ($row['text'] ?? ''),
        'result' => (string) ($row['result'] ?? ''),
        'time' => (string) ($row['time'] ?? ''),
        'status' => (string) ($row['status'] ?? ''),
    ];
}

function mini_admin_tickets_list(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    [$page, $limit] = mini_history_pagination($data, 10, 50);
    $offset = ($page - 1) * $limit;
    $q = trim(mini_scalar_str($data, 'q'));
    $status = mini_scalar_str($data, 'status');
    $statusOk = in_array($status, ['Unseen', 'Answered', 'Pending', 'Customerresponse', 'close'], true);

    $whereSql = ' WHERE 1=1';
    $params = [];
    if ($q !== '') {
        $qPattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';
        $whereSql .= " AND (m.Tracking LIKE :q_tracking ESCAPE '!' OR m.iduser LIKE :q_user ESCAPE '!' OR u.username LIKE :q_username ESCAPE '!' OR m.text LIKE :q_text ESCAPE '!')";
        $params[':q_tracking'] = $qPattern;
        $params[':q_user'] = $qPattern;
        $params[':q_username'] = $qPattern;
        $params[':q_text'] = $qPattern;
    }
    if ($statusOk) {
        $whereSql .= ' AND m.status = :status';
        $params[':status'] = $status;
    }

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM support_message m LEFT JOIN user u ON u.id = m.iduser{$whereSql}");
    foreach ($params as $name => $value) {
        $stmt->bindValue($name, $value, PDO::PARAM_STR);
    }
    $stmt->execute();
    $total = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT m.id, m.Tracking, m.iduser, m.name_departman, m.text, m.result, m.time, m.status, u.username FROM support_message m LEFT JOIN user u ON u.id = m.iduser{$whereSql} ORDER BY m.time DESC LIMIT :limit OFFSET :offset");
    foreach ($params as $name => $value) {
        $stmt->bindValue($name, $value, PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = mini_admin_ticket_dto($row);
    }
    $pages = $total > 0 ? (int) ceil($total / $limit) : 0;

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ],
    ]);
}

function mini_admin_ticket_detail(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $tracking = trim(mini_scalar_str($data, 'tracking'));
    if ($tracking === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT m.id, m.Tracking, m.iduser, m.name_departman, m.text, m.result, m.time, m.status, u.username FROM support_message m LEFT JOIN user u ON u.id = m.iduser WHERE m.Tracking = :tracking LIMIT 1');
    $stmt->bindValue(':tracking', $tracking, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => mini_admin_ticket_dto($row),
    ]);
}

function mini_admin_ticket_reply(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $tracking = trim(mini_scalar_str($data, 'tracking'));
    if ($tracking === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $text = trim(mini_scalar_str($data, 'text'));
    $textLength = function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);
    if ($text === '' || $textLength > 4096) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT id, Tracking, iduser, status FROM support_message WHERE Tracking = :tracking LIMIT 1');
    $stmt->bindValue(':tracking', $tracking, PDO::PARAM_STR);
    $stmt->execute();
    $ticket = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($ticket)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    $ticketStatus = (string) ($ticket['status'] ?? '');
    if ($ticketStatus === 'Answered') {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'already_answered', 'obj' => []]);
        return;
    }
    if ($ticketStatus === 'close') {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'ticket_closed', 'obj' => []]);
        return;
    }

    $time = date('Y/m/d H:i:s');
    $stmt = $pdo->prepare("UPDATE support_message SET status = 'Answered', result = :result, time = :time WHERE Tracking = :tracking");
    $stmt->bindValue(':result', $text, PDO::PARAM_STR);
    $stmt->bindValue(':time', $time, PDO::PARAM_STR);
    $stmt->bindValue(':tracking', $tracking, PDO::PARAM_STR);
    $stmt->execute();

    $kb = json_encode(['inline_keyboard' => [[['text' => '↩️', 'callback_data' => 'Responsesusera_' . $tracking]]]]);
    sendmessage($ticket['iduser'], $text, $kb, 'HTML');

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => ['tracking' => $tracking, 'status' => 'Answered'],
    ]);
}

function mini_admin_ticket_close(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $tracking = trim(mini_scalar_str($data, 'tracking'));
    if ($tracking === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT id, Tracking, iduser, status FROM support_message WHERE Tracking = :tracking LIMIT 1');
    $stmt->bindValue(':tracking', $tracking, PDO::PARAM_STR);
    $stmt->execute();
    $ticket = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($ticket)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare("UPDATE support_message SET status = 'close' WHERE Tracking = :tracking");
    $stmt->bindValue(':tracking', $tracking, PDO::PARAM_STR);
    $stmt->execute();

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => ['tracking' => $tracking, 'status' => 'close'],
    ]);
}

function mini_admin_feature_switch_map(): array
{
    return [
        'statusbot' => ['column' => 'Bot_Status', 'on' => 'botstatuson', 'off' => 'botstatusoff'],
        'role' => ['column' => 'roll_Status', 'on' => 'rolleon', 'off' => 'rolleoff'],
        'notifnew' => ['column' => 'statusnewuser', 'on' => 'onnewuser', 'off' => 'offnewuser'],
        'usernamebtn' => ['column' => 'NotUser', 'on' => 'onnotuser', 'off' => 'offnotuser'],
        'inlinebtnmain' => ['column' => 'inlinebtnmain', 'on' => 'oninline', 'off' => 'offinline'],
        'modern_buttons' => ['column' => 'modern_buttons', 'on' => '1', 'off' => '0'],
        'rich_messages' => ['column' => 'rich_messages', 'on' => '1', 'off' => '0'],
        'keyconfig' => ['column' => 'status_keyboard_config', 'on' => '1', 'off' => '0'],
        'statussupportpv' => ['column' => 'statussupportpv', 'on' => 'onpvsupport', 'off' => 'offpvsupport'],
        'btn_status_category' => ['column' => 'categoryhelp', 'on' => '1', 'off' => '0'],
        'linkappstatus' => ['column' => 'linkappstatus', 'on' => '1', 'off' => '0'],
        'Authenticationphone' => ['column' => 'get_number', 'on' => 'onAuthenticationphone', 'off' => 'offAuthenticationphone'],
        'Authenticationiran' => ['column' => 'iran_number', 'on' => 'onAuthenticationiran', 'off' => 'offAuthenticationiran'],
        'verifystart' => ['column' => 'verifystart', 'on' => 'onverify', 'off' => 'offverify'],
        'verifybyuser' => ['column' => 'verifybucodeuser', 'on' => 'onverify', 'off' => 'offverify'],
        'bulkbuy' => ['column' => 'bulkbuy', 'on' => 'onbulk', 'off' => 'offbulk'],
        'compycart' => ['column' => 'statuscopycart', 'on' => '1', 'off' => '0'],
        'cardprotect' => ['column' => 'cardprotect', 'on' => '1', 'off' => '0'],
        'Debtsettlement' => ['column' => 'Debtsettlement', 'on' => '1', 'off' => '0'],
        'alert_balance' => ['column' => 'alert_balance', 'on' => '1', 'off' => '0'],
        'changeloc' => ['column' => 'statuslimitchangeloc', 'on' => '1', 'off' => '0'],
        'statusnamecustom' => ['column' => 'statusnamecustom', 'on' => 'onnamecustom', 'off' => 'offnamecustom'],
        'statusnamecustomf' => ['column' => 'statusnoteforf', 'on' => '1', 'off' => '0'],
        'customtime_zero_approval' => ['column' => 'customtime_zero_approval', 'on' => '1', 'off' => '0'],
        'ocr_enabled' => ['column' => 'ocr_enabled', 'on' => '1', 'off' => '0'],
    ];
}

function mini_admin_settings_dto(array $row): array
{
    $miniapp = [];
    $stored = json_decode((string) ($row['miniapp_features'] ?? ''), true);
    foreach (mini_feature_defaults() as $k => $default) {
        $miniapp[$k] = is_array($stored) && array_key_exists($k, $stored) ? (bool) $stored[$k] : $default;
    }

    $switches = [];
    foreach (mini_admin_feature_switch_map() as $key => $def) {
        $switches[$key] = (string) ($row[$def['column']] ?? '') === $def['on'];
    }

    $cronMap = json_decode((string) ($row['cron_status'] ?? ''), true);
    if (!is_array($cronMap)) $cronMap = [];
    $cron = [];
    foreach (['test', 'day', 'volume', 'remove', 'remove_volume', 'on_hold', 'autoextend', 'uptime_node', 'uptime_panel'] as $k) {
        $cron[$k] = !empty($cronMap[$k]);
    }

    return ['miniapp_features' => $miniapp, 'feature_switches' => $switches, 'cron_features' => $cron];
}

function mini_admin_settings_get(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $columns = ['miniapp_features', 'cron_status'];
    foreach (mini_admin_feature_switch_map() as $def) {
        $columns[] = $def['column'];
    }
    $stmt = $pdo->prepare('SELECT ' . implode(', ', $columns) . ' FROM setting LIMIT 1');
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => mini_admin_settings_dto($row)]);
}

function mini_admin_settings_set(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $actorId = (string) ($ctx['user']['id'] ?? '');
    $group = trim(mini_scalar_str($data, 'group'));
    $key = trim(mini_scalar_str($data, 'key'));
    if (!in_array($group, ['miniapp_features', 'feature_switch', 'cron_feature'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    if (!array_key_exists('enabled', $data) || !is_scalar($data['enabled'])) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $enabledRaw = $data['enabled'];
    if (is_string($enabledRaw) && trim($enabledRaw) === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $enabled = filter_var($enabledRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    if ($enabled === null) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    if ($group === 'miniapp_features') {
        if (!array_key_exists($key, mini_feature_defaults())) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $stmt = $pdo->prepare('SELECT miniapp_features FROM setting LIMIT 1');
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }
        $map = json_decode((string) ($row['miniapp_features'] ?? ''), true);
        if (!is_array($map)) $map = [];
        $map[$key] = $enabled;
        $stmt = $pdo->prepare('UPDATE setting SET miniapp_features = :value');
        $stmt->bindValue(':value', json_encode($map), PDO::PARAM_STR);
        $stmt->execute();
    } elseif ($group === 'cron_feature') {
        if (!in_array($key, ['test', 'day', 'volume', 'remove', 'remove_volume', 'on_hold', 'autoextend', 'uptime_node', 'uptime_panel'], true)) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $stmt = $pdo->prepare('SELECT cron_status FROM setting LIMIT 1');
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }
        $map = json_decode((string) ($row['cron_status'] ?? ''), true);
        if (!is_array($map)) $map = [];
        $map[$key] = $enabled;
        $stmt = $pdo->prepare('UPDATE setting SET cron_status = :value');
        $stmt->bindValue(':value', json_encode($map), PDO::PARAM_STR);
        $stmt->execute();
    } else {
        $switchMap = mini_admin_feature_switch_map();
        $def = $switchMap[$key] ?? null;
        if ($def === null) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $column = $def['column'];
        $value = $enabled ? $def['on'] : $def['off'];
        $stmt = $pdo->prepare("UPDATE setting SET {$column} = :value");
        $stmt->bindValue(':value', $value, PDO::PARAM_STR);
        $stmt->execute();
    }

    clearSelectCache('setting');
    logApiRequest($headers, ['group' => $group, 'key' => $key, 'enabled' => $enabled, 'actor_id' => $actorId], 'admin_settings_set');
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['group' => $group, 'key' => $key, 'enabled' => $enabled]]);
}

/**
 * Server-side allow-list for admin_advanced_settings_set. Every column name
 * is a literal from this map - request input never reaches SQL. `store`
 * selects the table/writer; `kind` selects the validator.
 */
function mini_advanced_setting_groups(): array
{
    return [
        'browser' => [
            'enabled' => ['store' => 'setting', 'column' => 'browser_login_enabled', 'kind' => 'toggle', 'on' => '1', 'off' => '0'],
            'bot_username' => ['store' => 'setting', 'column' => 'browser_login_bot_username', 'kind' => 'string', 'max' => 100, 'pattern' => '/^[A-Za-z0-9_]{0,100}$/', 'strip_at' => true],
            'oidc_client_id' => ['store' => 'setting', 'column' => 'oidc_client_id', 'kind' => 'string', 'max' => 20, 'pattern' => '/^\d{0,20}$/'],
            'oidc_client_secret' => ['store' => 'setting', 'column' => 'oidc_client_secret', 'kind' => 'secret', 'max' => 200],
        ],
        'runtime' => [
            'payg_enabled' => ['store' => 'PaySetting', 'column' => 'statuspayg', 'kind' => 'toggle', 'on' => 'onpayg', 'off' => 'offpayg'],
            'cleanup_enabled' => ['store' => 'shopSetting', 'column' => 'statuscleanup', 'kind' => 'toggle', 'on' => 'oncleanup', 'off' => 'offcleanup'],
            'cleanup_days' => ['store' => 'shopSetting', 'column' => 'cleanupdays', 'kind' => 'int', 'min' => 1, 'max' => 3650],
            'cleanup_notify' => ['store' => 'shopSetting', 'column' => 'cleanupnotify', 'kind' => 'toggle', 'on' => 'oncleanupnotify', 'off' => 'offcleanupnotify'],
            'owner_inactive_days' => ['store' => 'setting', 'column' => 'owner_inactive_days', 'kind' => 'int', 'min' => 0, 'max' => 3650],
            'card_protect_content' => ['store' => 'setting', 'column' => 'card_protect_content', 'kind' => 'toggle', 'on' => '1', 'off' => '0'],
            'import_sub_enabled' => ['store' => 'setting', 'column' => 'import_sub_enabled', 'kind' => 'toggle', 'on' => '1', 'off' => '0'],
            'global_floor' => ['store' => 'setting', 'column' => 'agent_floor_global', 'kind' => 'int', 'min' => 0, 'max' => 2147483647],
        ],
    ];
}

/** Fixed gateway catalog: keys and labels come from the shared config; the cashback map is a server literal. */
function mini_advanced_gateway_catalog(): array
{
    $cashback = [
        'cart_to_offline' => 'chashbackcart',
        'aqayepardakht' => 'chashbackaqaypardokht',
        'zarinpal' => 'chashbackzarinpal',
        'variza' => 'chashbackvariza',
        'plisio' => 'chashbackplisio',
        'nowpayment' => 'cashbacknowpayment',
        'iranpay1' => 'chashbackiranpay1',
        'iranpay2' => 'chashbackiranpay2',
        'iranpay3' => 'chashbackiranpay3',
        'iranpay4' => 'chashbackiranpay4',
        'startelegrams' => 'chashbackstar',
    ];
    $catalog = [];
    foreach (get_payment_gateways_config() as $key => $config) {
        $catalog[$key] = [
            'label' => (string) ($config['label'] ?? $key),
            'status' => (string) $config['status_key'],
            'on' => (string) $config['on_value'],
            'off' => (string) ($config['off_value'] ?? '0'),
            'min' => (string) $config['min_key'],
            'max' => (string) $config['max_key'],
            'cashback' => $cashback[$key] ?? null,
        ];
    }
    return $catalog;
}

/**
 * Explicit allow-list DTO (M13). The OIDC secret is write-only (§B.3): only
 * configured + hint ever leave this builder. No admin username/password and
 * no main bot key.
 */
function mini_advanced_settings_dto(PDO $pdo): array
{
    $stmt = $pdo->prepare('SELECT browser_login_enabled, browser_login_bot_username, oidc_client_id, oidc_client_secret, owner_inactive_days, card_protect_content, import_sub_enabled, keyboardmain, panel_allowed_ips FROM setting LIMIT 1');
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        $row = [];
    }
    $secret = trim((string) ($row['oidc_client_secret'] ?? ''));
    $gateways = [];
    foreach (mini_advanced_gateway_catalog() as $gateway => $def) {
        $gateways[] = [
            'gateway' => $gateway,
            'label' => $def['label'],
            'enabled' => (string) getPaySettingValue($def['status'], $def['off']) === $def['on'],
            'min' => (int) getPaySettingValue($def['min'], 0),
            'max' => (int) getPaySettingValue($def['max'], 0),
            'cashback' => $def['cashback'] === null ? null : (int) getPaySettingValue($def['cashback'], 0),
        ];
    }
    return [
        'browser' => [
            'enabled' => (string) ($row['browser_login_enabled'] ?? '0') === '1',
            'bot_username' => (string) ($row['browser_login_bot_username'] ?? ''),
            'oidc_client_id' => (string) ($row['oidc_client_id'] ?? ''),
            'oidc_client_secret' => [
                'configured' => $secret !== '',
                'hint' => $secret !== '' ? mini_admin_secret_hint($secret) : '',
            ],
        ],
        'runtime' => [
            'payg_enabled' => (string) getPaySettingValue('statuspayg', 'offpayg') === 'onpayg',
            'cleanup_enabled' => (string) getShopSettingValue('statuscleanup', 'offcleanup') === 'oncleanup',
            'cleanup_days' => (int) getShopSettingValue('cleanupdays', 30),
            'cleanup_notify' => (string) getShopSettingValue('cleanupnotify', 'oncleanupnotify') === 'oncleanupnotify',
            'owner_inactive_days' => (int) ($row['owner_inactive_days'] ?? 0),
            'card_protect_content' => (string) ($row['card_protect_content'] ?? '1') === '1',
            'import_sub_enabled' => (string) ($row['import_sub_enabled'] ?? '1') === '1',
            // Presence of the menu row, not the raw flag: import is only
            // usable when both are on, and the admin switch must be able to
            // repair a drifted "flag on, button missing" state in one save.
            'import_menu_button' => check_active_btn((string) ($row['keyboardmain'] ?? ''), 'text_importsub'),
        ],
        'security' => [
            'allowed_ips' => (string) ($row['panel_allowed_ips'] ?? ''),
        ],
        'gateways' => $gateways,
    ];
}

function mini_admin_advanced_settings_get(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => mini_advanced_settings_dto($pdo)]);
}

function mini_admin_advanced_settings_set(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $actorId = (string) ($ctx['user']['id'] ?? '');
    $group = trim(mini_transport_str($data, 'group'));
    $groups = mini_advanced_setting_groups();
    $specialGroups = ['security_ips', 'security_password', 'gateway'];
    if (!in_array($group, array_keys($groups), true) && !in_array($group, $specialGroups, true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    // Unknown keys are rejected before any validation or write: the request
    // may only carry the transport action selector, the group selector,
    // allow-listed fields, the gateway selector and clear_<field> for
    // secret/credential fields (§B). The dispatcher has already consumed
    // 'actions', but the JSON body always carries it next to the params, and
    // the authenticated transport injects the token owner's 'user_id' into
    // $data before dispatch (never trusted from the client: it is overwritten
    // from $usercheck), so both are accepted.
    $allowedKeys = ['actions' => true, 'group' => true, 'user_id' => true];
    foreach ($groups[$group] ?? [] as $field => $def) {
        $allowedKeys[$field] = true;
        if ($def['kind'] === 'secret') {
            $allowedKeys['clear_' . $field] = true;
        }
    }
    if ($group === 'gateway') {
        foreach (['gateway', 'enabled', 'min', 'max', 'cashback'] as $key) {
            $allowedKeys[$key] = true;
        }
    } elseif ($group === 'security_ips') {
        $allowedKeys['allowed_ips'] = true;
    } elseif ($group === 'security_password') {
        $allowedKeys['current_password'] = true;
        $allowedKeys['new_password'] = true;
    }
    foreach (array_keys($data) as $key) {
        if (!isset($allowedKeys[(string) $key])) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
    }

    $changed = [];
    $pending = [];
    foreach ($groups[$group] ?? [] as $field => $def) {
        $clearField = 'clear_' . $field;
        $clear = filter_var($data[$clearField] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (!$clear && !array_key_exists($field, $data)) {
            continue;
        }
        $raw = $data[$field] ?? null;
        if ($def['kind'] === 'secret') {
            // Credentials are stored exactly as sent after transport decoding:
            // never trim a secret (spaces may be significant).
            $value = $clear ? '' : mini_transport_str($data, $field);
            if (!$clear && $value === '') {
                continue;
            }
            if (!$clear && str_starts_with($value, '••••')) {
                http_response_code(422);
                echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
                return;
            }
            if (strlen($value) > (int) $def['max']) {
                http_response_code(422);
                echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
                return;
            }
        } elseif ($def['kind'] === 'toggle') {
            // filter_var(null/'') is false, not null: reject non-boolean
            // payloads (null, arrays, empty strings) explicitly.
            if ($raw === null || is_array($raw) || (is_string($raw) && trim($raw) === '')) {
                http_response_code(422);
                echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
                return;
            }
            $enabled = filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($enabled === null) {
                http_response_code(422);
                echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
                return;
            }
            $value = $enabled ? (string) $def['on'] : (string) $def['off'];
        } elseif ($def['kind'] === 'int') {
            $int = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => (int) $def['min'], 'max_range' => (int) $def['max']]]);
            if ($int === false) {
                http_response_code(422);
                echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
                return;
            }
            $value = (string) $int;
        } else {
            $value = trim(mini_transport_str($data, $field));
            if (!empty($def['strip_at']) && str_starts_with($value, '@')) {
                $value = substr($value, 1);
            }
            if (strlen($value) > (int) $def['max'] || preg_match((string) $def['pattern'], $value) !== 1) {
                http_response_code(422);
                echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
                return;
            }
        }
        $pending[] = ['store' => (string) $def['store'], 'column' => (string) $def['column'], 'value' => $value];
        $changed[] = $field;
    }

    // Enabling import also restores its main-menu button: the bot and the
    // miniapp gate require both the setting and the keyboard entry. Disabling
    // never touches the keyboard. This runs before any write, so an unreadable
    // keyboard rejects the whole request instead of half-applying it.
    $importKeyboard = null;
    $importKeyboardBefore = '';
    foreach ($pending as $write) {
        if ($write['store'] === 'setting' && $write['column'] === 'import_sub_enabled' && $write['value'] === '1') {
            $stmt = $pdo->prepare('SELECT keyboardmain FROM setting LIMIT 1');
            $stmt->execute();
            $importKeyboardBefore = (string) ($stmt->fetchColumn() ?: '');
            $importKeyboard = mini_import_keyboard_ensure($importKeyboardBefore);
            if ($importKeyboard === null) {
                http_response_code(422);
                echo json_encode(['status' => false, 'msg' => 'keyboard_invalid', 'obj' => []]);
                return;
            }
        }
    }

    if ($group === 'security_ips') {
        if (!is_string($data['allowed_ips'] ?? null)) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $raw = trim(mini_transport_str($data, 'allowed_ips'));
        $entries = preg_split('/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (strlen($raw) > 4000 || count($entries) > 100) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        foreach ($entries as $entry) {
            if (!panel_valid_ip_entry($entry)) {
                http_response_code(422);
                echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
                return;
            }
        }
        $normalized = implode(', ', $entries);
        $currentIp = api_client_ip();
        if ($entries !== [] && $currentIp !== '' && !panel_ip_allowed($currentIp, $normalized)) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'would_lock_out', 'obj' => ['current_ip' => $currentIp]]);
            return;
        }
        $stmt = $pdo->prepare('UPDATE setting SET panel_allowed_ips = :value');
        $stmt->bindValue(':value', $normalized, PDO::PARAM_STR);
        $stmt->execute();
        clearSelectCache('setting');
        logApiRequest($headers, ['group' => 'security_ips', 'actor_id' => $actorId], 'admin_advanced_settings_set');
        echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['group' => 'security_ips', 'changed' => ['allowed_ips']]]);
        return;
    }

    if ($group === 'security_password') {
        // Passwords are transport-decoded but never trimmed: whitespace is part
        // of the credential and must match the web panel's raw POST handling.
        $current = mini_transport_str($data, 'current_password');
        $new = mini_transport_str($data, 'new_password');
        if ($current === '' || str_contains($new, "\0") || strlen($new) < 6 || strlen($new) > 72 || str_starts_with($new, '••••')) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $limit = rate_limit_check($pdo, 'admin_password_change', 'admin:' . $actorId, 5, 300);
        if (!$limit['allowed']) {
            http_response_code(429);
            header('Retry-After: ' . (int) $limit['retry_after']);
            echo json_encode(['status' => false, 'msg' => 'Too many requests', 'obj' => []]);
            return;
        }
        $stored = (string) ($ctx['admin']['password'] ?? '');
        $isHash = str_starts_with($stored, '$2') || str_starts_with($stored, '$argon2');
        $valid = $isHash ? password_verify($current, $stored) : hash_equals($stored, $current);
        if (!$valid) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'wrong_password', 'obj' => []]);
            return;
        }
        $hash = password_hash($new, PASSWORD_BCRYPT, ['cost' => 12]);
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('UPDATE admin SET password = :hash WHERE id_admin = :id');
            $stmt->bindValue(':hash', $hash, PDO::PARAM_STR);
            $stmt->bindValue(':id', (string) ($ctx['admin']['id_admin'] ?? ''), PDO::PARAM_STR);
            $stmt->execute();
            revoke_miniapp_token($pdo, $actorId);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('admin password change: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
            return;
        }
        logApiRequest($headers, ['group' => 'security_password', 'actor_id' => $actorId], 'admin_advanced_settings_set');
        echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['group' => 'security_password', 'changed' => ['new_password']]]);
        return;
    }

    if ($group === 'gateway') {
        $catalog = mini_advanced_gateway_catalog();
        $gateway = trim(mini_transport_str($data, 'gateway'));
        $invalid = static function (): void {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        };
        if (!isset($catalog[$gateway])) {
            $invalid();
            return;
        }
        $def = $catalog[$gateway];
        $writes = [];
        if (array_key_exists('enabled', $data)) {
            // filter_var(null/'') is false, not null: reject non-boolean
            // payloads (null, arrays, empty strings) explicitly.
            $rawEnabled = $data['enabled'];
            if ($rawEnabled === null || is_array($rawEnabled) || (is_string($rawEnabled) && trim($rawEnabled) === '')) {
                $invalid();
                return;
            }
            $enabled = filter_var($rawEnabled, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($enabled === null) {
                $invalid();
                return;
            }
            $writes[$def['status']] = $enabled ? $def['on'] : $def['off'];
        }
        foreach (['min' => 'min', 'max' => 'max', 'cashback' => 'cashback'] as $field => $key) {
            if (!array_key_exists($field, $data)) {
                continue;
            }
            if ($key === 'cashback' && $def['cashback'] === null) {
                $invalid();
                return;
            }
            $int = filter_var($data[$field], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]);
            if ($int === false) {
                $invalid();
                return;
            }
            $writes[$key === 'cashback' ? $def['cashback'] : $def[$key]] = (string) $int;
        }
        $effectiveMin = array_key_exists($def['min'], $writes) ? (int) $writes[$def['min']] : (int) getPaySettingValue($def['min'], 0);
        $effectiveMax = array_key_exists($def['max'], $writes) ? (int) $writes[$def['max']] : (int) getPaySettingValue($def['max'], 0);
        if ($effectiveMax > 0 && $effectiveMin > $effectiveMax) {
            $invalid();
            return;
        }
        if ($writes === []) {
            $invalid();
            return;
        }
        foreach ($writes as $name => $value) {
            mini_admin_gateway_credential_write($pdo, $name, $value);
        }
        clearSelectCache('PaySetting');
        echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['group' => 'gateway', 'changed' => array_keys($writes)]]);
        return;
    }

    // Global representative sales floor (§C/§E): one fixed-column setting
    // write plus the inherited marker reset in the same transaction. The
    // Representatives card is the only caller and sends this field alone, so a
    // mixed payload is rejected before the floor transaction could commit
    // ahead of a sibling write that later fails.
    $globalFloor = null;
    $markersReset = null;
    foreach ($pending as $write) {
        if ($write['column'] === 'agent_floor_global') {
            $globalFloor = (int) $write['value'];
        }
    }
    if ($globalFloor !== null) {
        if (count($pending) > 1) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $markersReset = 0;
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('UPDATE setting SET agent_floor_global = :value');
            $stmt->bindValue(':value', $globalFloor, PDO::PARAM_INT);
            $stmt->execute();
            $stmt = $pdo->prepare("SELECT id, saleperiodagent FROM user WHERE agent IN ('n','n2') AND minperiodagent = 0");
            $stmt->execute();
            $reps = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $resetMarkers = $pdo->prepare("UPDATE user SET minperiodwarn = ?, minperiodcheck = ? WHERE id = ? AND agent IN ('n','n2') AND minperiodagent = 0");
            foreach ($reps as $rep) {
                $effective = agent_sale_effective_floor((string) ($rep['saleperiodagent'] ?? ''), 0, $globalFloor);
                $markers = agent_sale_floor_markers($effective['period'], $effective['floor']);
                $resetMarkers->execute([$markers['warn'], $markers['check'], (string) $rep['id']]);
                $markersReset++;
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('admin_advanced_settings_set global floor: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
            return;
        }
        clearSelectCache('setting');
        clearSelectCache('user');
    }

    if ($changed === []) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    // Validate every field first, then write: a 422 on a later field must not
    // leave earlier fields half-applied.
    foreach ($pending as $write) {
        if ($write['column'] === 'agent_floor_global') {
            // Applied by the global floor transaction above.
            continue;
        }
        if ($write['store'] === 'PaySetting') {
            mini_admin_gateway_credential_write($pdo, $write['column'], $write['value']);
        } elseif ($write['store'] === 'shopSetting') {
            mini_admin_shop_setting_write($pdo, $write['column'], $write['value']);
        } else {
            $stmt = $pdo->prepare("UPDATE setting SET {$write['column']} = :value");
            $stmt->bindValue(':value', $write['value'], PDO::PARAM_STR);
            $stmt->execute();
        }
    }
    $keyboardUpdated = false;
    if ($importKeyboard !== null && $importKeyboard !== $importKeyboardBefore) {
        $stmt = $pdo->prepare('UPDATE setting SET keyboardmain = :keyboardmain');
        $stmt->bindValue(':keyboardmain', $importKeyboard, PDO::PARAM_STR);
        $stmt->execute();
        $keyboardUpdated = true;
    }
    clearSelectCache('setting');
    clearSelectCache('PaySetting');
    $audit = ['group' => $group, 'fields' => $changed, 'keyboard_updated' => $keyboardUpdated, 'actor_id' => $actorId];
    if ($globalFloor !== null) {
        $audit['global_floor'] = $globalFloor;
        $audit['markers_reset'] = $markersReset;
    }
    logApiRequest($headers, $audit, 'admin_advanced_settings_set');
    $result = ['group' => $group, 'changed' => $changed];
    if ($keyboardUpdated) {
        $result['keyboard_updated'] = true;
    }
    if ($globalFloor !== null) {
        $result['markers_reset'] = $markersReset;
    }
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => $result]);
}

function mini_admin_bot_texts_get(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $allowedLangs = ['fa', 'en', 'ru', 'zh'];
    $rawLang = trim(mini_scalar_str($data, 'lang'));
    $lang = $rawLang === '' ? 'fa' : $rawLang;
    if (!in_array($lang, $allowedLangs, true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $langData = require __DIR__ . '/../lang/' . $lang . '.php';
    if (!is_array($langData)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $langs = [];
    foreach (($langData['bottext']['langs'] ?? []) as $code => $label) {
        $langs[] = ['code' => (string) $code, 'label' => (string) $label];
    }
    $catalog = $langData['bottext']['items'] ?? [];

    $stmt = $pdo->prepare('SELECT text_edit FROM setting LIMIT 1');
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    $editMap = json_decode((string) ($row['text_edit'] ?? ''), true);
    $langMap = is_array($editMap) && is_array($editMap[$lang] ?? null) ? $editMap[$lang] : [];

    $items = [];
    $q = trim(mini_scalar_str($data, 'q'));
    foreach ($catalog as $item) {
        $key = (string) ($item['key'] ?? '');
        $label = (string) ($item['label'] ?? '');
        $parts = explode('.', $key);
        if (count($parts) !== 2) continue;
        [$p0, $p1] = $parts;
        $default = (string) ($langData[$p0][$p1] ?? '');
        $override = isset($langMap[$p0][$p1]) && is_string($langMap[$p0][$p1]) ? $langMap[$p0][$p1] : null;
        $value = $override ?? $default;
        $overridden = $override !== null;
        if ($q !== '' && mb_stripos($key . "\n" . $label . "\n" . $default . "\n" . $value, $q) === false) {
            continue;
        }
        $items[] = ['key' => $key, 'label' => $label, 'default' => $default, 'value' => $value, 'overridden' => $overridden];
    }

    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['lang' => $lang, 'langs' => $langs, 'items' => $items]]);
}

function mini_admin_bot_texts_set(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $actorId = (string) ($ctx['user']['id'] ?? '');
    $allowedLangs = ['fa', 'en', 'ru', 'zh'];
    $lang = trim(mini_scalar_str($data, 'lang'));
    if (!in_array($lang, $allowedLangs, true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $key = trim(mini_scalar_str($data, 'key'));
    $newText = trim(mini_scalar_str($data, 'text'));

    $langData = require __DIR__ . '/../lang/' . $lang . '.php';
    if (!is_array($langData)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $validKey = false;
    foreach (($langData['bottext']['items'] ?? []) as $item) {
        if (($item['key'] ?? '') === $key) {
            $validKey = true;
            break;
        }
    }
    if (!$validKey) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    if ($newText === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    if (mb_strlen($newText) > 4096) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $reset = $newText === '0';
    $parts = explode('.', $key);
    $p0 = $parts[0] ?? '';
    $p1 = $parts[1] ?? '';

    $stmt = $pdo->prepare('SELECT text_edit FROM setting LIMIT 1');
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    $map = json_decode((string) ($row['text_edit'] ?? ''), true);
    if (!is_array($map)) $map = [];
    if (!isset($map[$lang]) || !is_array($map[$lang])) $map[$lang] = [];
    if (!isset($map[$lang][$p0]) || !is_array($map[$lang][$p0])) $map[$lang][$p0] = [];

    if ($reset) {
        unset($map[$lang][$p0][$p1]);
        if (empty($map[$lang][$p0])) unset($map[$lang][$p0]);
        if (empty($map[$lang])) unset($map[$lang]);
    } else {
        $map[$lang][$p0][$p1] = $newText;
    }

    $stmt = $pdo->prepare('UPDATE setting SET text_edit = :text_edit');
    if ($map === []) {
        $stmt->bindValue(':text_edit', null, PDO::PARAM_NULL);
    } else {
        $stmt->bindValue(':text_edit', json_encode($map, JSON_UNESCAPED_UNICODE), PDO::PARAM_STR);
    }
    $stmt->execute();
    clearSelectCache('setting');

    if ($reset) {
        $value = (string) ($langData[$p0][$p1] ?? '');
        $overridden = false;
    } else {
        $value = $newText;
        $overridden = true;
    }
    logApiRequest($headers, ['lang' => $lang, 'key' => $key, 'reset' => $reset, 'actor_id' => $actorId], 'admin_bot_texts_set');
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['lang' => $lang, 'key' => $key, 'overridden' => $overridden, 'value' => $value]]);
}

function mini_admin_article_dto(array $row): array
{
    return [
        'id' => (int) ($row['id'] ?? 0),
        'name' => (string) ($row['name_os'] ?? ''),
        'category' => (string) ($row['category'] ?? ''),
        'type_media' => ((string) ($row['type_Media_os'] ?? '') !== '' ? (string) $row['type_Media_os'] : 'text'),
        'media' => (string) ($row['Media_os'] ?? ''),
        'description' => (string) ($row['Description_os'] ?? ''),
    ];
}

function mini_admin_articles_list(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    [$page, $limit] = mini_history_pagination($data, 10, 50);
    $offset = ($page - 1) * $limit;
    $q = trim(mini_scalar_str($data, 'q'));
    $category = trim(mini_scalar_str($data, 'category'));

    $clauses = [];
    $params = [];
    if ($q !== '') {
        $qPattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';
        $clauses[] = "(name_os LIKE :q_name ESCAPE '!' OR Description_os LIKE :q_description ESCAPE '!' OR category LIKE :q_category ESCAPE '!')";
        $params[':q_name'] = $qPattern;
        $params[':q_description'] = $qPattern;
        $params[':q_category'] = $qPattern;
    }
    if ($category !== '') {
        $clauses[] = 'category = :category';
        $params[':category'] = $category;
    }
    $whereSql = $clauses === [] ? '' : ' WHERE ' . implode(' AND ', $clauses);

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM help{$whereSql}");
    foreach ($params as $name => $value) {
        $stmt->bindValue($name, $value, PDO::PARAM_STR);
    }
    $stmt->execute();
    $total = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT id, name_os, Media_os, type_Media_os, category, Description_os FROM help{$whereSql} ORDER BY id LIMIT :limit OFFSET :offset");
    foreach ($params as $name => $value) {
        $stmt->bindValue($name, $value, PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = mini_admin_article_dto($row);
    }
    $pages = $total > 0 ? (int) ceil($total / $limit) : 0;

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ],
    ]);
}

function mini_admin_article_detail(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $articleId = mini_scalar_int($data, 'article_id', 0);
    if ($articleId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT id, name_os, Media_os, type_Media_os, category, Description_os FROM help WHERE id = :article_id LIMIT 1');
    $stmt->bindValue(':article_id', $articleId, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => mini_admin_article_dto($row)]);
}

function mini_admin_article_create(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $name = trim(mini_scalar_str($data, 'name'));
    if ($name === '' || mb_strlen($name) > 150) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM help WHERE name_os = :name');
    $stmt->bindValue(':name', $name, PDO::PARAM_STR);
    $stmt->execute();
    if ((int) $stmt->fetchColumn() !== 0) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'name_exists', 'obj' => []]);
        return;
    }

    $category = trim(mini_scalar_str($data, 'category'));
    if ($category === '') {
        $category = '0';
    }
    if (mb_strlen($category) > 150) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $type = trim(mini_scalar_str($data, 'type_media'));
    if ($type === '') {
        $type = 'text';
    }
    if (!in_array($type, ['text', 'photo', 'video', 'document'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $media = trim(mini_scalar_str($data, 'media'));
    $description = mini_scalar_str($data, 'description');
    if (mb_strlen($description) > 10000 || mb_strlen($media) > 5000) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    if ($type === 'text') {
        if ($media !== '') {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $media = '';
    } elseif ($media === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('INSERT INTO help (name_os, Media_os, type_Media_os, category, Description_os) VALUES (:name_os, :Media_os, :type_Media_os, :category, :Description_os)');
    $stmt->bindValue(':name_os', $name, PDO::PARAM_STR);
    $stmt->bindValue(':Media_os', $media, PDO::PARAM_STR);
    $stmt->bindValue(':type_Media_os', $type, PDO::PARAM_STR);
    $stmt->bindValue(':category', $category, PDO::PARAM_STR);
    $stmt->bindValue(':Description_os', $description, PDO::PARAM_STR);
    $stmt->execute();
    $id = (int) $pdo->lastInsertId();
    clearSelectCache('help');

    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['id' => $id]]);
}

function mini_admin_article_update(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $articleId = mini_scalar_int($data, 'article_id', 0);
    if ($articleId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $stmt = $pdo->prepare('SELECT id, name_os, Media_os, type_Media_os, category, Description_os FROM help WHERE id = :article_id LIMIT 1');
    $stmt->bindValue(':article_id', $articleId, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $existingName = (string) ($row['name_os'] ?? '');
    $existingCategory = (string) ($row['category'] ?? '');
    $existingTypeRaw = (string) ($row['type_Media_os'] ?? '');
    $existingType = $existingTypeRaw !== '' ? $existingTypeRaw : 'text';
    $existingMedia = (string) ($row['Media_os'] ?? '');
    $existingDescription = (string) ($row['Description_os'] ?? '');

    $hasName = array_key_exists('name', $data);
    $hasCategory = array_key_exists('category', $data);
    $hasType = array_key_exists('type_media', $data);
    $hasMedia = array_key_exists('media', $data);
    $hasDescription = array_key_exists('description', $data);
    if (!$hasName && !$hasCategory && !$hasType && !$hasMedia && !$hasDescription) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $name = $hasName ? trim(mini_scalar_str($data, 'name')) : $existingName;
    if ($name === '' || mb_strlen($name) > 150) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    if ($hasName && $name !== $existingName) {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM help WHERE name_os = :name AND id <> :article_id');
        $stmt->bindValue(':name', $name, PDO::PARAM_STR);
        $stmt->bindValue(':article_id', $articleId, PDO::PARAM_INT);
        $stmt->execute();
        if ((int) $stmt->fetchColumn() !== 0) {
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'name_exists', 'obj' => []]);
            return;
        }
    }

    $category = $existingCategory;
    if ($hasCategory) {
        $category = trim(mini_scalar_str($data, 'category'));
        if ($category === '') {
            $category = '0';
        }
    }
    if (mb_strlen($category) > 150) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $type = $existingType;
    if ($hasType) {
        $type = trim(mini_scalar_str($data, 'type_media'));
        if ($type === '') {
            $type = 'text';
        }
        if (!in_array($type, ['text', 'photo', 'video', 'document'], true)) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
    }

    if ($type === 'text') {
        if ($hasMedia && trim(mini_scalar_str($data, 'media')) !== '') {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $media = '';
    } else {
        $media = $hasMedia ? trim(mini_scalar_str($data, 'media')) : $existingMedia;
        if ($media === '' || mb_strlen($media) > 5000) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
    }

    $description = $hasDescription ? mini_scalar_str($data, 'description') : $existingDescription;
    if (mb_strlen($description) > 10000) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $changed = [];
    if ($hasName && $name !== $existingName) {
        $changed[] = 'name';
    }
    if ($hasCategory && $category !== $existingCategory) {
        $changed[] = 'category';
    }
    if ($hasType && $type !== $existingType) {
        $changed[] = 'type_media';
    }
    if ($media !== $existingMedia) {
        $changed[] = 'media';
    }
    if ($hasDescription && $description !== $existingDescription) {
        $changed[] = 'description';
    }

    $stmt = $pdo->prepare('UPDATE help SET name_os = :name_os, Media_os = :Media_os, type_Media_os = :type_Media_os, category = :category, Description_os = :Description_os WHERE id = :article_id');
    $stmt->bindValue(':name_os', $name, PDO::PARAM_STR);
    $stmt->bindValue(':Media_os', $media, PDO::PARAM_STR);
    $stmt->bindValue(':type_Media_os', $type, PDO::PARAM_STR);
    $stmt->bindValue(':category', $category, PDO::PARAM_STR);
    $stmt->bindValue(':Description_os', $description, PDO::PARAM_STR);
    $stmt->bindValue(':article_id', $articleId, PDO::PARAM_INT);
    $stmt->execute();
    clearSelectCache('help');

    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['changed' => $changed]]);
}

function mini_admin_article_delete(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $actorId = (string) ($ctx['user']['id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_article_delete', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $articleId = mini_scalar_int($data, 'article_id', 0);
    if ($articleId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT id FROM help WHERE id = :article_id LIMIT 1');
    $stmt->bindValue(':article_id', $articleId, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('DELETE FROM help WHERE id = :article_id');
    $stmt->bindValue(':article_id', $articleId, PDO::PARAM_INT);
    $stmt->execute();
    if ($stmt->rowCount() !== 1) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'already_deleted', 'obj' => []]);
        return;
    }

    clearSelectCache('help');
    logApiRequest($headers, ['article_id' => $articleId, 'actor_id' => $actorId], 'admin_article_delete');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['deleted' => true]]);
    mini_idempotency_store($pdo, $actorId, 'admin_article_delete', $idemKey, $responseJson);
    echo $responseJson;
}

function mini_admin_app_button_dto(array $row): array
{
    return [
        'id' => (int) ($row['id'] ?? 0),
        'name' => (string) ($row['name'] ?? ''),
        'link' => (string) ($row['link'] ?? ''),
    ];
}

function mini_admin_app_buttons_list(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    [$page, $limit] = mini_history_pagination($data, 10, 50);
    $offset = ($page - 1) * $limit;
    $q = trim(mini_scalar_str($data, 'q'));

    $clauses = [];
    $params = [];
    if ($q !== '') {
        $qPattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';
        $clauses[] = "(name LIKE :q_name ESCAPE '!' OR link LIKE :q_link ESCAPE '!')";
        $params[':q_name'] = $qPattern;
        $params[':q_link'] = $qPattern;
    }
    $whereSql = $clauses === [] ? '' : ' WHERE ' . implode(' AND ', $clauses);

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM app{$whereSql}");
    foreach ($params as $name => $value) {
        $stmt->bindValue($name, $value, PDO::PARAM_STR);
    }
    $stmt->execute();
    $total = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT id, name, link FROM app{$whereSql} ORDER BY id LIMIT :limit OFFSET :offset");
    foreach ($params as $name => $value) {
        $stmt->bindValue($name, $value, PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = mini_admin_app_button_dto($row);
    }
    $pages = $total > 0 ? (int) ceil($total / $limit) : 0;

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ],
    ]);
}

function mini_admin_app_button_create(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $name = trim(mini_scalar_str($data, 'name'));
    if ($name === '' || mb_strlen($name) > 200) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM app WHERE name = :name');
    $stmt->bindValue(':name', $name, PDO::PARAM_STR);
    $stmt->execute();
    if ((int) $stmt->fetchColumn() !== 0) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'name_exists', 'obj' => []]);
        return;
    }

    $link = trim(mini_scalar_str($data, 'link'));
    $scheme = parse_url($link, PHP_URL_SCHEME);
    if ($link === '' || mb_strlen($link) > 200 || !filter_var($link, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('INSERT INTO app (name, link) VALUES (:name, :link)');
    $stmt->bindValue(':name', $name, PDO::PARAM_STR);
    $stmt->bindValue(':link', $link, PDO::PARAM_STR);
    $stmt->execute();
    $id = (int) $pdo->lastInsertId();
    clearSelectCache('app');

    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['id' => $id]]);
}

function mini_admin_app_button_update(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $buttonId = mini_scalar_int($data, 'button_id', 0);
    if ($buttonId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $stmt = $pdo->prepare('SELECT id, name, link FROM app WHERE id = :button_id LIMIT 1');
    $stmt->bindValue(':button_id', $buttonId, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $existingName = (string) ($row['name'] ?? '');
    $existingLink = (string) ($row['link'] ?? '');

    $hasName = array_key_exists('name', $data);
    $hasLink = array_key_exists('link', $data);
    if (!$hasName && !$hasLink) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $name = $hasName ? trim(mini_scalar_str($data, 'name')) : $existingName;
    if ($name === '' || mb_strlen($name) > 200) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    if ($hasName && $name !== $existingName) {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM app WHERE name = :name AND id <> :button_id');
        $stmt->bindValue(':name', $name, PDO::PARAM_STR);
        $stmt->bindValue(':button_id', $buttonId, PDO::PARAM_INT);
        $stmt->execute();
        if ((int) $stmt->fetchColumn() !== 0) {
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'name_exists', 'obj' => []]);
            return;
        }
    }

    $link = $hasLink ? trim(mini_scalar_str($data, 'link')) : $existingLink;
    if ($hasLink) {
        $scheme = parse_url($link, PHP_URL_SCHEME);
        if ($link === '' || mb_strlen($link) > 200 || !filter_var($link, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true)) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
    }

    $changed = [];
    if ($hasName && $name !== $existingName) {
        $changed[] = 'name';
    }
    if ($hasLink && $link !== $existingLink) {
        $changed[] = 'link';
    }

    $stmt = $pdo->prepare('UPDATE app SET name = :name, link = :link WHERE id = :button_id');
    $stmt->bindValue(':name', $name, PDO::PARAM_STR);
    $stmt->bindValue(':link', $link, PDO::PARAM_STR);
    $stmt->bindValue(':button_id', $buttonId, PDO::PARAM_INT);
    $stmt->execute();
    clearSelectCache('app');

    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['changed' => $changed]]);
}

function mini_admin_app_button_delete(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $actorId = (string) ($ctx['user']['id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_app_button_delete', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $buttonId = mini_scalar_int($data, 'button_id', 0);
    if ($buttonId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT id, name FROM app WHERE id = :button_id LIMIT 1');
    $stmt->bindValue(':button_id', $buttonId, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('DELETE FROM app WHERE id = :button_id');
    $stmt->bindValue(':button_id', $buttonId, PDO::PARAM_INT);
    $stmt->execute();
    if ($stmt->rowCount() !== 1) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'already_deleted', 'obj' => []]);
        return;
    }

    clearSelectCache('app');
    logApiRequest($headers, ['button_id' => $buttonId, 'actor_id' => $actorId], 'admin_app_button_delete');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['deleted' => true]]);
    mini_idempotency_store($pdo, $actorId, 'admin_app_button_delete', $idemKey, $responseJson);
    echo $responseJson;
}

function mini_admin_channel_dto(array $row): array
{
    return [
        'remark' => (string) ($row['remark'] ?? ''),
        'link' => (string) ($row['link'] ?? ''),
        'linkjoin' => (string) ($row['linkjoin'] ?? ''),
    ];
}

function mini_admin_channels_list(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT remark, link, linkjoin FROM channels ORDER BY remark, link');
    $stmt->execute();
    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = mini_admin_channel_dto($row);
    }

    $stmt = $pdo->prepare('SELECT Channel_Report FROM setting LIMIT 1');
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $reportChannel = (string) ($row['Channel_Report'] ?? '');

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'items' => $items,
            'report_channel' => $reportChannel,
        ],
    ]);
}

function mini_admin_channel_create(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $link = trim(mini_scalar_str($data, 'link'));
    $remark = trim(mini_scalar_str($data, 'remark'));
    $linkjoin = trim(mini_scalar_str($data, 'linkjoin'));
    if ($link === '' || mb_strlen($link) > 200 || $remark === '' || mb_strlen($remark) > 200 || $linkjoin === '' || mb_strlen($linkjoin) > 200) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $scheme = parse_url($linkjoin, PHP_URL_SCHEME);
    if (!filter_var($linkjoin, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM channels WHERE link = :link');
    $stmt->bindValue(':link', $link, PDO::PARAM_STR);
    $stmt->execute();
    if ((int) $stmt->fetchColumn() !== 0) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'channel_exists', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('INSERT INTO channels (link, remark, linkjoin) VALUES (:link, :remark, :linkjoin)');
    $stmt->bindValue(':link', $link, PDO::PARAM_STR);
    $stmt->bindValue(':remark', $remark, PDO::PARAM_STR);
    $stmt->bindValue(':linkjoin', $linkjoin, PDO::PARAM_STR);
    $stmt->execute();
    clearSelectCache('channels');

    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['link' => $link]]);
}

function mini_admin_channel_delete(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $actorId = (string) ($ctx['user']['id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_channel_delete', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $link = trim(mini_scalar_str($data, 'link'));
    if ($link === '' || mb_strlen($link) > 200) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT link FROM channels WHERE link = :link LIMIT 1');
    $stmt->bindValue(':link', $link, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('DELETE FROM channels WHERE link = :link');
    $stmt->bindValue(':link', $link, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->rowCount() < 1) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'already_deleted', 'obj' => []]);
        return;
    }

    clearSelectCache('channels');
    logApiRequest($headers, ['link' => $link, 'actor_id' => $actorId], 'admin_channel_delete');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['deleted' => true]]);
    mini_idempotency_store($pdo, $actorId, 'admin_channel_delete', $idemKey, $responseJson);
    echo $responseJson;
}

function mini_admin_report_channel_set(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $actorId = (string) ($ctx['user']['id'] ?? '');
    $channelId = trim(mini_scalar_str($data, 'channel_id'));
    if (preg_match('/^-?\d{1,20}$/', $channelId) !== 1 || $channelId === '0') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT Channel_Report FROM setting LIMIT 1');
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $current = (string) ($row['Channel_Report'] ?? '');

    $adminLang = (string) ($ctx['user']['lang'] ?? 'fa');
    if (!in_array($adminLang, ['fa', 'en', 'ru', 'zh'], true)) { $adminLang = 'fa'; }
    $textbotlang = require __DIR__ . '/../lang/' . $adminLang . '.php';
    if (function_exists('bottext_apply_overrides')) { bottext_apply_overrides($textbotlang, $adminLang); }

    if ($channelId !== $current) {
        $stmt = $pdo->prepare("UPDATE topicid SET idreport = '0'");
        $stmt->execute();
        clearSelectCache('topicid');
    }
    if (!syncReportTopics($channelId, $textbotlang)) {
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'report_channel_failed', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('UPDATE setting SET Channel_Report = :channel_report');
    $stmt->bindValue(':channel_report', $channelId, PDO::PARAM_STR);
    $stmt->execute();
    clearSelectCache('setting');
    clearSelectCache('topicid');
    logApiRequest($headers, ['channel_id' => $channelId, 'actor_id' => $actorId], 'admin_report_channel_set');
    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => ['channel_id' => $channelId, 'topics_synced' => true],
    ]);
}

function mini_admin_account_dto(array $row, string $actorId): array
{
    $id = trim((string) ($row['id_admin'] ?? ''));
    return [
        'id_admin' => $id,
        'rule' => (string) ($row['rule'] ?? ''),
        'is_self' => $id !== '' && $id === trim($actorId),
    ];
}

function mini_admin_accounts_list(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $actorId = (string) ($ctx['user']['id'] ?? '');
    $stmt = $pdo->query('SELECT id_admin, rule FROM admin ORDER BY id_admin');
    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = mini_admin_account_dto($row, $actorId);
    }

    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['items' => $items]]);
}

function mini_admin_account_create(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $actorId = (string) ($ctx['user']['id'] ?? '');
    $idAdmin = trim(mini_scalar_str($data, 'id_admin'));
    if (preg_match('/^[1-9]\d{0,19}$/', $idAdmin) !== 1) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $rule = trim(mini_scalar_str($data, 'rule'));
    if (!in_array($rule, ['administrator', 'Seller', 'support'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT id FROM user WHERE id = :id_admin LIMIT 1');
    $stmt->bindValue(':id_admin', $idAdmin, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->fetchColumn() === false) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    try {
        $actorTrim = trim($actorId);
        $lockAcquired = false;
        if ($idAdmin !== $actorTrim) {
            $lockAcquired = miniapp_user_lock($pdo, $idAdmin, 5);
            if (!$lockAcquired) {
                http_response_code(409);
                echo json_encode(['status' => false, 'msg' => 'busy', 'obj' => []]);
                return;
            }
        }
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id_admin FROM admin FOR UPDATE');
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $existing) {
            if (trim((string) $existing) === $idAdmin) {
                $pdo->rollBack();
                http_response_code(409);
                echo json_encode(['status' => false, 'msg' => 'already_exists', 'obj' => []]);
                return;
            }
        }

        // Bot parity: accounts are created for existing users with an unusable
        // random bcrypt hash; there is no password login for mini-app admins.
        $unusablePasswordHash = password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT);
        $stmt = $pdo->prepare('INSERT INTO admin (id_admin, username, password, rule) VALUES (:id_admin, :username, :password, :rule)');
        $stmt->bindValue(':id_admin', $idAdmin, PDO::PARAM_STR);
        $stmt->bindValue(':username', $idAdmin, PDO::PARAM_STR);
        $stmt->bindValue(':password', $unusablePasswordHash, PDO::PARAM_STR);
        $stmt->bindValue(':rule', $rule, PDO::PARAM_STR);
        $stmt->execute();
        revoke_miniapp_token($pdo, $idAdmin);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_account_create: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    } finally {
        if ($lockAcquired) {
            miniapp_user_unlock($pdo, $idAdmin);
        }
    }

    clearSelectCache('admin');
    logApiRequest($headers, ['id_admin' => $idAdmin, 'rule' => $rule, 'actor_id' => $actorId], 'admin_account_create');
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => mini_admin_account_dto(['id_admin' => $idAdmin, 'rule' => $rule], $actorId)]);
}

function mini_admin_account_update(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $actorId = (string) ($ctx['user']['id'] ?? '');
    $idAdmin = trim(mini_scalar_str($data, 'id_admin'));
    if (preg_match('/^[1-9]\d{0,19}$/', $idAdmin) !== 1) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $rule = trim(mini_scalar_str($data, 'rule'));
    if (!in_array($rule, ['administrator', 'Seller', 'support'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    try {
        $actorTrim = trim($actorId);
        $lockAcquired = false;
        if ($idAdmin !== $actorTrim) {
            $lockAcquired = miniapp_user_lock($pdo, $idAdmin, 5);
            if (!$lockAcquired) {
                http_response_code(409);
                echo json_encode(['status' => false, 'msg' => 'busy', 'obj' => []]);
                return;
            }
        }
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id_admin, rule FROM admin FOR UPDATE');
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $target = null;
        foreach ($rows as $row) {
            if (trim((string) ($row['id_admin'] ?? '')) === $idAdmin) {
                $target = $row;
                break;
            }
        }
        if ($target === null) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }

        $currentRule = (string) ($target['rule'] ?? '');
        if ($idAdmin === trim($actorId) && $rule !== $currentRule) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'cannot_demote_self', 'obj' => []]);
            return;
        }
        if ($currentRule === 'administrator' && $rule !== 'administrator') {
            $administratorCount = 0;
            foreach ($rows as $row) {
                if ((string) ($row['rule'] ?? '') === 'administrator') {
                    $administratorCount++;
                }
            }
            if ($administratorCount <= 1) {
                $pdo->rollBack();
                http_response_code(409);
                echo json_encode(['status' => false, 'msg' => 'last_administrator', 'obj' => []]);
                return;
            }
        }

        if ($rule !== $currentRule) {
            $stmt = $pdo->prepare('UPDATE admin SET rule = :rule WHERE TRIM(id_admin) = :id_admin');
            $stmt->bindValue(':rule', $rule, PDO::PARAM_STR);
            $stmt->bindValue(':id_admin', $idAdmin, PDO::PARAM_STR);
            $stmt->execute();
            revoke_miniapp_token($pdo, $idAdmin);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_account_update: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    } finally {
        if ($lockAcquired) {
            miniapp_user_unlock($pdo, $idAdmin);
        }
    }

    clearSelectCache('admin');
    logApiRequest($headers, ['id_admin' => $idAdmin, 'rule' => $rule, 'actor_id' => $actorId], 'admin_account_update');
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => mini_admin_account_dto(['id_admin' => $idAdmin, 'rule' => $rule], $actorId)]);
}

function mini_admin_account_delete(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $actorId = (string) ($ctx['user']['id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_account_delete', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $idAdmin = trim(mini_scalar_str($data, 'id_admin'));
    if (preg_match('/^[1-9]\d{0,19}$/', $idAdmin) !== 1) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    try {
        $actorTrim = trim($actorId);
        $lockAcquired = false;
        if ($idAdmin !== $actorTrim) {
            $lockAcquired = miniapp_user_lock($pdo, $idAdmin, 5);
            if (!$lockAcquired) {
                http_response_code(409);
                echo json_encode(['status' => false, 'msg' => 'busy', 'obj' => []]);
                return;
            }
        }
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id_admin, rule FROM admin FOR UPDATE');
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $target = null;
        foreach ($rows as $row) {
            if (trim((string) ($row['id_admin'] ?? '')) === $idAdmin) {
                $target = $row;
                break;
            }
        }
        if ($target === null) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }
        if ($idAdmin === trim($actorId)) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'cannot_delete_self', 'obj' => []]);
            return;
        }
        if ((string) ($target['rule'] ?? '') === 'administrator') {
            $administratorCount = 0;
            foreach ($rows as $row) {
                if ((string) ($row['rule'] ?? '') === 'administrator') {
                    $administratorCount++;
                }
            }
            if ($administratorCount <= 1) {
                $pdo->rollBack();
                http_response_code(409);
                echo json_encode(['status' => false, 'msg' => 'last_administrator', 'obj' => []]);
                return;
            }
        }

        $stmt = $pdo->prepare('DELETE FROM admin WHERE TRIM(id_admin) = :id_admin');
        $stmt->bindValue(':id_admin', $idAdmin, PDO::PARAM_STR);
        $stmt->execute();
        if ($stmt->rowCount() !== 1) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'already_deleted', 'obj' => []]);
            return;
        }
        revoke_miniapp_token($pdo, $idAdmin);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_account_delete: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    } finally {
        if ($lockAcquired) {
            miniapp_user_unlock($pdo, $idAdmin);
        }
    }

    clearSelectCache('admin');
    logApiRequest($headers, ['id_admin' => $idAdmin, 'actor_id' => $actorId], 'admin_account_delete');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['deleted' => true]]);
    mini_idempotency_store($pdo, $actorId, 'admin_account_delete', $idemKey, $responseJson);
    echo $responseJson;
}

function mini_admin_shop_switch_map(): array
{
    return [
        'globalsale' => ['store' => 'shopSetting', 'name' => 'statusglobalsale', 'on' => 'onglobalsale', 'off' => 'offglobalsale', 'default_on' => false],
        'discount_code_entry' => ['store' => 'shopSetting', 'name' => 'statusdiscountcode', 'on' => 'ondiscountcode', 'off' => 'offdiscountcode', 'default_on' => true],
        'extra_volume' => ['store' => 'shopSetting', 'name' => 'statusextra', 'on' => 'onextra', 'off' => 'offextra', 'default_on' => false],
        'direct_buy' => ['store' => 'shopSetting', 'name' => 'statusdirectpabuy', 'on' => 'ondirectbuy', 'off' => 'offdirectbuy', 'default_on' => false],
        'time_extra' => ['store' => 'shopSetting', 'name' => 'statustimeextra', 'on' => 'ontimeextraa', 'off' => 'offtimeextraa', 'default_on' => false],
        'disorder_report' => ['store' => 'shopSetting', 'name' => 'statusdisorder', 'on' => 'ondisorder', 'off' => 'offdisorder', 'default_on' => false],
        'change_service_status' => ['store' => 'shopSetting', 'name' => 'statuschangeservice', 'on' => 'onstatus', 'off' => 'offstatus', 'default_on' => false],
        'show_price' => ['store' => 'shopSetting', 'name' => 'statusshowprice', 'on' => 'onshowprice', 'off' => 'offshowprice', 'default_on' => false],
        'show_config' => ['store' => 'shopSetting', 'name' => 'configshow', 'on' => 'onconfig', 'off' => 'offconfig', 'default_on' => false],
        'refund_button' => ['store' => 'shopSetting', 'name' => 'backserviecstatus', 'on' => 'on', 'off' => 'off', 'default_on' => false],
        'general_category' => ['store' => 'setting', 'name' => 'statuscategorygenral', 'on' => 'oncategorys', 'off' => 'offcategorys', 'default_on' => false],
        'category_time' => ['store' => 'setting', 'name' => 'statuscategory', 'on' => 'oncategory', 'off' => 'offcategory', 'default_on' => false],
    ];
}

function mini_admin_shop_setting_write(PDO $pdo, string $name, string $value): void
{
    $stmt = $pdo->prepare('SELECT value FROM shopSetting WHERE Namevalue = :namevalue LIMIT 1');
    $stmt->bindValue(':namevalue', $name, PDO::PARAM_STR);
    $stmt->execute();
    $exists = $stmt->fetchColumn() !== false;
    if ($exists) {
        $stmt = $pdo->prepare('UPDATE shopSetting SET value = :value WHERE Namevalue = :namevalue');
    } else {
        $stmt = $pdo->prepare('INSERT INTO shopSetting (Namevalue, value) VALUES (:namevalue, :value)');
    }
    $stmt->bindValue(':value', $value, PDO::PARAM_STR);
    $stmt->bindValue(':namevalue', $name, PDO::PARAM_STR);
    $stmt->execute();
    clearSelectCache('shopSetting');
    $cache = &getShopSettingCache();
    $cache[$name] = $value;
}

function mini_admin_shop_settings_dto(array $settingRow, array $shopValues): array
{
    $rawPercent = $shopValues['globalsalepercent'] ?? '0';
    $percent = normalize_non_negative_amount($rawPercent);
    if ($percent === null) {
        $percent = 0;
    }
    if ($percent > 100) {
        $percent = 100;
    }
    $result = ['globalsale_percent' => $percent];
    foreach (mini_admin_shop_switch_map() as $key => $def) {
        if ($def['store'] === 'shopSetting') {
            $stored = $shopValues[$def['name']] ?? null;
            $result[$key] = $stored === null ? (bool) $def['default_on'] : ((string) $stored === $def['on']);
        } else {
            $result[$key] = (string) ($settingRow[$def['name']] ?? '') === $def['on'];
        }
    }
    return $result;
}

function mini_admin_shop_settings_read(PDO $pdo): ?array
{
    $stmt = $pdo->prepare('SELECT statuscategorygenral, statuscategory FROM setting LIMIT 1');
    $stmt->execute();
    $settingRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($settingRow)) {
        return null;
    }
    $stmt = $pdo->prepare("SELECT Namevalue, value FROM shopSetting WHERE Namevalue IN ('statusglobalsale', 'globalsalepercent', 'statusdiscountcode', 'statusextra', 'statusdirectpabuy', 'statustimeextra', 'statusdisorder', 'statuschangeservice', 'statusshowprice', 'configshow', 'backserviecstatus')");
    $stmt->execute();
    $shopValues = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $shopValues[(string) ($row['Namevalue'] ?? '')] = (string) ($row['value'] ?? '');
    }
    return mini_admin_shop_settings_dto($settingRow, $shopValues);
}

function mini_admin_shop_settings_get(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $snapshot = mini_admin_shop_settings_read($pdo);
    if ($snapshot === null) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => $snapshot]);
}

function mini_admin_shop_settings_set(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $actorId = (string) ($ctx['user']['id'] ?? '');
    $switchMap = mini_admin_shop_switch_map();
    $key = trim(mini_scalar_str($data, 'key'));
    $logValue = null;
    if ($key === 'globalsale_percent') {
        $percent = normalize_non_negative_amount($data['value'] ?? null);
        if ($percent === null || $percent > 100) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        mini_admin_shop_setting_write($pdo, 'globalsalepercent', (string) $percent);
        $logValue = $percent;
    } else {
        $def = $switchMap[$key] ?? null;
        if ($def === null) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        if (!array_key_exists('value', $data) || !is_scalar($data['value'])) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $valueRaw = $data['value'];
        if (is_string($valueRaw) && trim($valueRaw) === '') {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $enabled = filter_var($valueRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($enabled === null) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $storedValue = $enabled ? $def['on'] : $def['off'];
        if ($def['store'] === 'shopSetting') {
            mini_admin_shop_setting_write($pdo, $def['name'], $storedValue);
        } else {
            $column = $def['name'];
            $stmt = $pdo->prepare("UPDATE setting SET {$column} = :value");
            $stmt->bindValue(':value', $storedValue, PDO::PARAM_STR);
            $stmt->execute();
            clearSelectCache('setting');
        }
        $logValue = $enabled;
    }
    logApiRequest($headers, ['key' => $key, 'value' => $logValue, 'actor_id' => $actorId], 'admin_shop_settings_set');
    $snapshot = mini_admin_shop_settings_read($pdo);
    if ($snapshot === null) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => $snapshot]);
}

function mini_admin_deposit_limit_map(): array
{
    return [
        'daily_limit' => 'dailydepositlimit',
        'wallet_limit' => 'maxwalletbalance',
        'balance_min' => 'minbalance',
        'balance_max' => 'maxbalance',
    ];
}

function mini_admin_deposit_group_values($rawValue): array
{
    if (is_array($rawValue)) {
        return $rawValue;
    }
    if (is_string($rawValue)) {
        $decoded = json_decode($rawValue, true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }
    $scalar = normalize_non_negative_amount($rawValue);
    return $scalar === null ? [] : ['allusers' => $scalar];
}

function mini_admin_deposit_paysetting_write(PDO $pdo, string $name, string $value): void
{
    $stmt = $pdo->prepare('UPDATE PaySetting SET ValuePay = :value WHERE NamePay = :namepay');
    $stmt->bindValue(':value', $value, PDO::PARAM_STR);
    $stmt->bindValue(':namepay', $name, PDO::PARAM_STR);
    $stmt->execute();
    clearSelectCache('PaySetting');
}

function mini_admin_deposit_settings_dto(array $settingRow, array $payRows): array
{
    $autoconfirmCart = (string) ($payRows['autoconfirmcart'] ?? 'offauto') === 'onauto';
    $autoconfirmMax = normalize_non_negative_amount($payRows['autoconfirmmax'] ?? '0');
    if ($autoconfirmMax === null) {
        $autoconfirmMax = 0;
    }
    if ($autoconfirmMax > 2147483647) {
        $autoconfirmMax = 2147483647;
    }
    $minutes = normalize_non_negative_amount($settingRow['timeauto_not_verify'] ?? '0');
    if ($minutes === null) {
        $minutes = 0;
    }
    if ($minutes > 2147483647) {
        $minutes = 2147483647;
    }
    $excluded = [];
    $decoded = json_decode((string) ($payRows['Exception_auto_cart'] ?? ''), true);
    if (is_array($decoded)) {
        foreach ($decoded as $entry) {
            if (!is_scalar($entry)) {
                continue;
            }
            $candidate = trim((string) $entry);
            if (preg_match('/^\d{1,20}$/', $candidate) === 1) {
                $excluded[] = $candidate;
            }
        }
        $excluded = array_values(array_unique($excluded));
    }
    $limitKeys = mini_admin_deposit_limit_map();
    $limits = [];
    foreach ($limitKeys as $apiKey => $storageName) {
        $raw = (string) ($payRows[$storageName] ?? '');
        if ($raw === '' && $storageName === 'minbalance') {
            $raw = '20000';
        }
        if ($raw === '' && $storageName === 'maxbalance') {
            $raw = '1000000';
        }
        $roleValues = [];
        foreach (['f', 'n', 'n2', 'allusers'] as $role) {
            $value = resolve_group_limit($raw, $role, 0);
            $value = $value === null ? 0 : (int) $value;
            if ($value > 2147483647) {
                $value = 2147483647;
            }
            $roleValues[$role] = $value;
        }
        $limits[$apiKey] = $roleValues;
    }
    return [
        'autoconfirm_cart' => $autoconfirmCart,
        'autoconfirm_max' => $autoconfirmMax,
        'autoconfirm_minutes' => $minutes,
        'excluded_user_ids' => $excluded,
        'daily_limit' => $limits['daily_limit'],
        'wallet_limit' => $limits['wallet_limit'],
        'balance_min' => $limits['balance_min'],
        'balance_max' => $limits['balance_max'],
    ];
}

function mini_admin_deposit_settings_read(PDO $pdo): ?array
{
    $stmt = $pdo->prepare('SELECT timeauto_not_verify FROM setting LIMIT 1');
    $stmt->execute();
    $settingRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($settingRow)) {
        return null;
    }
    $stmt = $pdo->prepare("SELECT NamePay, ValuePay FROM PaySetting WHERE NamePay IN ('autoconfirmcart', 'autoconfirmmax', 'Exception_auto_cart', 'dailydepositlimit', 'maxwalletbalance', 'minbalance', 'maxbalance')");
    $stmt->execute();
    $payRows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $payRows[(string) ($row['NamePay'] ?? '')] = (string) ($row['ValuePay'] ?? '');
    }
    return mini_admin_deposit_settings_dto($settingRow, $payRows);
}

function mini_admin_deposit_settings_get(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $snapshot = mini_admin_deposit_settings_read($pdo);
    if ($snapshot === null) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => $snapshot]);
}

function mini_admin_deposit_settings_set(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $actorId = (string) ($ctx['user']['id'] ?? '');
    $key = trim(mini_scalar_str($data, 'key'));
    if (!in_array($key, ['autoconfirm_cart', 'autoconfirm_max', 'autoconfirm_minutes', 'exclusion_add', 'exclusion_remove', 'daily_limit', 'wallet_limit', 'balance_min', 'balance_max'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $logMeta = ['key' => $key];
    $limitMap = mini_admin_deposit_limit_map();

    if ($key === 'autoconfirm_cart') {
        if (!array_key_exists('value', $data) || !is_scalar($data['value'])) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $valueRaw = $data['value'];
        if (is_string($valueRaw) && trim($valueRaw) === '') {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $autoconfirm = filter_var($valueRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($autoconfirm === null) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $storedValue = $autoconfirm ? 'onauto' : 'offauto';
        mini_admin_deposit_paysetting_write($pdo, 'autoconfirmcart', $storedValue);
        $logMeta['value'] = $autoconfirm;
    } elseif (in_array($key, ['autoconfirm_max', 'autoconfirm_minutes'], true)) {
        $amountRaw = $data['value'] ?? null;
        $amount = normalize_non_negative_amount($amountRaw);
        if ($amount === null || $amount > 2147483647) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        if ($key === 'autoconfirm_max') {
            mini_admin_deposit_paysetting_write($pdo, 'autoconfirmmax', (string) $amount);
        } else {
            $stmt = $pdo->prepare('UPDATE setting SET timeauto_not_verify = :value');
            $stmt->bindValue(':value', (string) $amount, PDO::PARAM_STR);
            $stmt->execute();
            clearSelectCache('setting');
        }
        $logMeta['value'] = $amount;
    } elseif (isset($limitMap[$key])) {
        $amountRaw = $data['value'] ?? null;
        $amount = normalize_non_negative_amount($amountRaw);
        if ($amount === null || $amount > 2147483647) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $role = trim(mini_scalar_str($data, 'role'));
        if (!in_array($role, ['f', 'n', 'n2', 'allusers'], true)) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $limitName = $limitMap[$key];
        $stmt = $pdo->prepare('SELECT ValuePay FROM PaySetting WHERE NamePay = :namepay LIMIT 1');
        $stmt->bindValue(':namepay', $limitName, PDO::PARAM_STR);
        $stmt->execute();
        $rawCurrent = $stmt->fetchColumn();
        $values = mini_admin_deposit_group_values($rawCurrent === false ? '' : (string) $rawCurrent);
        if ($role === 'allusers') {
            foreach (['f', 'n', 'n2'] as $allRole) {
                $values[$allRole] = $amount;
            }
            $values['allusers'] = $amount;
        } else {
            $values[$role] = $amount;
        }
        mini_admin_deposit_paysetting_write($pdo, $limitName, (string) json_encode($values));
        $logMeta['role'] = $role;
        $logMeta['value'] = $amount;
    } else {
        $targetUserId = trim(mini_scalar_str($data, 'value'));
        if (preg_match('/^[1-9]\d{0,19}$/', $targetUserId) !== 1) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $stmt = $pdo->prepare('SELECT id FROM user WHERE id = :target_user_id LIMIT 1');
        $stmt->bindValue(':target_user_id', $targetUserId, PDO::PARAM_STR);
        $stmt->execute();
        if ($stmt->fetchColumn() === false) {
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }
        $stmt = $pdo->prepare('SELECT ValuePay FROM PaySetting WHERE NamePay = :namepay LIMIT 1');
        $stmt->bindValue(':namepay', 'Exception_auto_cart', PDO::PARAM_STR);
        $stmt->execute();
        $rawList = $stmt->fetchColumn();
        $list = [];
        if ($rawList !== false) {
            $decodedList = json_decode((string) $rawList, true);
            if (is_array($decodedList)) {
                foreach ($decodedList as $entry) {
                    if (!is_scalar($entry)) {
                        continue;
                    }
                    $candidate = trim((string) $entry);
                    if ($candidate !== '') {
                        $list[] = $candidate;
                    }
                }
            }
        }
        if ($key === 'exclusion_add') {
            if (!in_array($targetUserId, $list, true)) {
                $list[] = $targetUserId;
            }
        } else {
            $kept = [];
            foreach ($list as $entry) {
                if ($entry !== $targetUserId) {
                    $kept[] = $entry;
                }
            }
            $list = $kept;
        }
        $list = array_values(array_unique($list));
        mini_admin_deposit_paysetting_write($pdo, 'Exception_auto_cart', (string) json_encode($list));
        $logMeta['target_user_id'] = $targetUserId;
    }

    $logMeta['actor_id'] = $actorId;
    logApiRequest($headers, $logMeta, 'admin_deposit_settings_set');
    $snapshot = mini_admin_deposit_settings_read($pdo);
    if ($snapshot === null) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => $snapshot]);
}

function mini_admin_card_item(string $cardNumber, string $namecard): array
{
    $digits = trim($cardNumber);
    // Legacy bot-added rows may be shorter than 6 digits; never round-trip a
    // full value through the hint when there is no room for a last-4 suffix.
    $last4 = strlen($digits) > 4 ? substr($digits, -4) : '';
    return ['ref' => hash('sha256', $digits), 'hint' => '••••' . $last4, 'namecard' => $namecard];
}

function mini_admin_card_settings_dto(array $settingRow, array $payRows, array $cards): array
{
    $supportUsername = (string) ($payRows['CartDirect'] ?? '@cart');
    $supportId = (string) ($settingRow['id_support'] ?? '');
    $offlinePv = (string) ($payRows['Cartstatuspv'] ?? 'offcardpv') === 'oncardpv';
    $showcardRaw = (string) ($settingRow['showcard'] ?? '1');
    if ($showcardRaw === '') {
        $showcardRaw = '1';
    }
    $showcard = $showcardRaw === '1';
    $minRaw = (string) ($payRows['minbalancecart'] ?? '20000');
    if ($minRaw === '') {
        $minRaw = '20000';
    }
    $cardMin = [];
    foreach (['f', 'n', 'n2', 'allusers'] as $role) {
        $value = resolve_group_limit($minRaw, $role, 0);
        $value = $value === null ? 0 : (int) $value;
        if ($value > 2147483647) {
            $value = 2147483647;
        }
        $cardMin[$role] = $value;
    }
    $maxRaw = (string) ($payRows['maxbalancecart'] ?? '1000000');
    if ($maxRaw === '') {
        $maxRaw = '1000000';
    }
    $cardMax = normalize_non_negative_amount($maxRaw);
    if ($cardMax === null) {
        $cardMax = 0;
    }
    if ($cardMax > 2147483647) {
        $cardMax = 2147483647;
    }
    return [
        'cards' => $cards,
        'support_username' => $supportUsername,
        'support_id' => $supportId,
        'offline_pv' => $offlinePv,
        'showcard' => $showcard,
        'card_min' => $cardMin,
        'card_max' => $cardMax,
    ];
}

function mini_admin_card_settings_read(PDO $pdo): ?array
{
    $stmt = $pdo->prepare('SELECT id_support, showcard FROM setting LIMIT 1');
    $stmt->execute();
    $settingRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($settingRow)) {
        return null;
    }
    $stmt = $pdo->prepare("SELECT NamePay, ValuePay FROM PaySetting WHERE NamePay IN ('CartDirect', 'Cartstatuspv', 'minbalancecart', 'maxbalancecart')");
    $stmt->execute();
    $payRows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $payRows[(string) ($row['NamePay'] ?? '')] = (string) ($row['ValuePay'] ?? '');
    }
    $stmt = $pdo->prepare('SELECT cardnumber, namecard FROM card_number ORDER BY namecard ASC, cardnumber ASC');
    $stmt->execute();
    $cards = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $cardNumber = (string) ($row['cardnumber'] ?? '');
        if (trim($cardNumber) === '') {
            continue;
        }
        $cards[] = mini_admin_card_item($cardNumber, (string) ($row['namecard'] ?? ''));
    }
    return mini_admin_card_settings_dto($settingRow, $payRows, $cards);
}

function mini_admin_card_settings_get(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $snapshot = mini_admin_card_settings_read($pdo);
    if ($snapshot === null) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => $snapshot]);
}

function mini_admin_card_add(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $actorId = (string) ($ctx['user']['id'] ?? '');
    $cardNumber = trim(mini_scalar_str($data, 'card_number'));
    if (preg_match('/^\d{6,32}$/', $cardNumber) !== 1) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $namecard = trim(mini_scalar_str($data, 'namecard'));
    if ($namecard === '' || strlen($namecard) > 1000) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $stmt = $pdo->prepare('SELECT cardnumber FROM card_number WHERE cardnumber = :cardnumber LIMIT 1');
    $stmt->bindValue(':cardnumber', $cardNumber, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->fetchColumn() !== false) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'card_exists', 'obj' => []]);
        return;
    }
    try {
        $stmt = $pdo->prepare('INSERT INTO card_number (cardnumber, namecard) VALUES (:cardnumber, :namecard)');
        $stmt->bindValue(':cardnumber', $cardNumber, PDO::PARAM_STR);
        $stmt->bindValue(':namecard', $namecard, PDO::PARAM_STR);
        $stmt->execute();
    } catch (Throwable $e) {
        if ($e instanceof PDOException && (string) $e->getCode() === '23000') {
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'card_exists', 'obj' => []]);
            return;
        }
        error_log('admin_card_add: database error');
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    }
    clearSelectCache('card_number');
    $card = mini_admin_card_item($cardNumber, $namecard);
    logApiRequest($headers, ['card_ref' => $card['ref'], 'actor_id' => $actorId], 'admin_card_add');
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => $card]);
}

function mini_admin_card_delete(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $actorId = (string) ($ctx['user']['id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_card_delete', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $cardRef = trim(mini_scalar_str($data, 'card_ref'));
    if (preg_match('/^[a-f0-9]{64}$/', $cardRef) !== 1) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT cardnumber FROM card_number FOR UPDATE');
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $target = null;
        foreach ($rows as $row) {
            $storedNumber = (string) ($row['cardnumber'] ?? '');
            if (hash_equals(hash('sha256', trim($storedNumber)), $cardRef)) {
                $target = $storedNumber;
                break;
            }
        }
        if ($target === null) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }

        $stmt = $pdo->prepare('DELETE FROM card_number WHERE cardnumber = :cardnumber');
        $stmt->bindValue(':cardnumber', $target, PDO::PARAM_STR);
        $stmt->execute();
        if ($stmt->rowCount() !== 1) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'already_deleted', 'obj' => []]);
            return;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_card_delete: database error');
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    }

    clearSelectCache('card_number');
    logApiRequest($headers, ['card_ref' => $cardRef, 'actor_id' => $actorId], 'admin_card_delete');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['deleted' => true]]);
    mini_idempotency_store($pdo, $actorId, 'admin_card_delete', $idemKey, $responseJson);
    echo $responseJson;
}

function mini_admin_card_settings_set(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $actorId = (string) ($ctx['user']['id'] ?? '');
    $key = trim(mini_scalar_str($data, 'key'));
    if (!in_array($key, ['support_username', 'support_id', 'offline_pv', 'card_min', 'card_max'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $logMeta = ['key' => $key];
    if ($key === 'support_username') {
        $supportUsername = trim(mini_scalar_str($data, 'value'));
        if (preg_match('/^@?[A-Za-z0-9_]{1,64}$/', $supportUsername) !== 1) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        mini_admin_deposit_paysetting_write($pdo, 'CartDirect', $supportUsername);
        $logMeta['value'] = $supportUsername;
    } elseif ($key === 'support_id') {
        $supportId = trim(mini_scalar_str($data, 'value'));
        if (preg_match('/^@?[A-Za-z0-9_]{1,64}$/', $supportId) !== 1) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $stmt = $pdo->prepare('UPDATE setting SET id_support = :value');
        $stmt->bindValue(':value', $supportId, PDO::PARAM_STR);
        $stmt->execute();
        clearSelectCache('setting');
        $logMeta['value'] = $supportId;
    } elseif ($key === 'offline_pv') {
        if (!array_key_exists('value', $data) || !is_scalar($data['value'])) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $valueRaw = $data['value'];
        if (is_string($valueRaw) && trim($valueRaw) === '') {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $enabled = filter_var($valueRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($enabled === null) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $storedValue = $enabled ? 'oncardpv' : 'offcardpv';
        mini_admin_deposit_paysetting_write($pdo, 'Cartstatuspv', $storedValue);
        $logMeta['value'] = $enabled;
    } elseif ($key === 'card_min') {
        $amountRaw = $data['value'] ?? null;
        $amount = normalize_non_negative_amount($amountRaw);
        if ($amount === null || $amount > 2147483647) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $role = trim(mini_scalar_str($data, 'role'));
        if (!in_array($role, ['f', 'n', 'n2', 'allusers'], true)) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $stmt = $pdo->prepare('SELECT ValuePay FROM PaySetting WHERE NamePay = :namepay LIMIT 1');
        $stmt->bindValue(':namepay', 'minbalancecart', PDO::PARAM_STR);
        $stmt->execute();
        $rawCurrent = $stmt->fetchColumn();
        $values = mini_admin_deposit_group_values($rawCurrent === false ? '' : (string) $rawCurrent);
        if ($role === 'allusers') {
            foreach (['f', 'n', 'n2'] as $allRole) {
                $values[$allRole] = $amount;
            }
            $values['allusers'] = $amount;
        } else {
            $values[$role] = $amount;
        }
        mini_admin_deposit_paysetting_write($pdo, 'minbalancecart', (string) json_encode($values));
        $logMeta['role'] = $role;
        $logMeta['value'] = $amount;
    } else {
        $amountRaw = $data['value'] ?? null;
        $amount = normalize_non_negative_amount($amountRaw);
        if ($amount === null || $amount > 2147483647) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        mini_admin_deposit_paysetting_write($pdo, 'maxbalancecart', (string) $amount);
        $logMeta['value'] = $amount;
    }

    $logMeta['actor_id'] = $actorId;
    logApiRequest($headers, $logMeta, 'admin_card_settings_set');
    $snapshot = mini_admin_card_settings_read($pdo);
    if ($snapshot === null) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => $snapshot]);
}

function mini_admin_card_showcard_set(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $actorId = (string) ($ctx['user']['id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_card_showcard_set', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    if (!array_key_exists('enabled', $data) || !is_scalar($data['enabled'])) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $enabledRaw = $data['enabled'];
    if (is_string($enabledRaw) && trim($enabledRaw) === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $enabled = filter_var($enabledRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    if ($enabled === null) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $scope = trim(mini_scalar_str($data, 'scope'));
    if (!in_array($scope, ['all', 'non_agents', 'setting_only'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $stored = $enabled ? '1' : '0';

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT showcard FROM setting LIMIT 1 FOR UPDATE');
        $stmt->execute();
        if ($stmt->fetch(PDO::FETCH_ASSOC) === false) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }
        if ($scope === 'all') {
            $stmt = $pdo->prepare('UPDATE user SET cardpayment = :cardpayment');
            $stmt->bindValue(':cardpayment', $stored, PDO::PARAM_STR);
            $stmt->execute();
        } elseif ($scope === 'non_agents') {
            $stmt = $pdo->prepare("UPDATE user SET cardpayment = :cardpayment WHERE agent = 'f'");
            $stmt->bindValue(':cardpayment', $stored, PDO::PARAM_STR);
            $stmt->execute();
        }
        $stmt = $pdo->prepare('UPDATE setting SET showcard = :value');
        $stmt->bindValue(':value', $stored, PDO::PARAM_STR);
        $stmt->execute();
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_card_showcard_set: database error');
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    }

    clearSelectCache('setting');
    clearSelectCache('user');
    logApiRequest($headers, ['enabled' => $enabled, 'scope' => $scope, 'actor_id' => $actorId], 'admin_card_showcard_set');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['showcard' => $enabled, 'scope' => $scope]]);
    mini_idempotency_store($pdo, $actorId, 'admin_card_showcard_set', $idemKey, $responseJson);
    echo $responseJson;
}

function mini_admin_user_card_visibility(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_user_card_visibility', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $targetUserId = mini_scalar_int($data, 'target_user_id', 0);
    if ($targetUserId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    if (!array_key_exists('enabled', $data) || !is_scalar($data['enabled'])) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $enabledRaw = $data['enabled'];
    if (is_string($enabledRaw) && trim($enabledRaw) === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $enabled = filter_var($enabledRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    if ($enabled === null) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $targetId = (string) $targetUserId;
    $stored = $enabled ? '1' : '0';

    $stmt = $pdo->prepare('SELECT id FROM user WHERE id = :target_user_id LIMIT 1');
    $stmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->fetchColumn() === false) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('UPDATE user SET cardpayment = :cardpayment WHERE id = :target_user_id');
    $stmt->bindValue(':cardpayment', $stored, PDO::PARAM_STR);
    $stmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->rowCount() !== 1) {
        // Race guard: no CLIENT_FOUND_ROWS is configured, so rowCount 0 with a
        // live row means the value was already set; only a vanished row is 404.
        $checkStmt = $pdo->prepare('SELECT id FROM user WHERE id = :target_user_id LIMIT 1');
        $checkStmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
        $checkStmt->execute();
        if ($checkStmt->fetchColumn() === false) {
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }
    }
    clearSelectCache('user');
    logApiRequest($headers, ['target_user_id' => $targetId, 'enabled' => $enabled, 'actor_id' => $actorId], 'admin_user_card_visibility');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['cardpayment' => $enabled]]);
    mini_idempotency_store($pdo, $actorId, 'admin_user_card_visibility', $idemKey, $responseJson);
    echo $responseJson;
}

function mini_admin_user_card_visibility_batch(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $actorId = (string) ($ctx['user']['id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_user_card_visibility_batch', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    // Enable-only, mirroring the admin chat batch flow: ids that no longer
    // resolve to a user row are reported as skipped, the rest are enabled.
    $raw = trim(mini_scalar_str($data, 'user_ids'));
    if ($raw === '' || strlen($raw) > 4000) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $parts = preg_split('/[\s,]+/', $raw);
    if (!is_array($parts)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $ids = [];
    foreach ($parts as $part) {
        $candidate = trim((string) $part);
        if ($candidate === '') {
            continue;
        }
        if (preg_match('/^[1-9]\d{0,19}$/', $candidate) !== 1) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $ids[] = $candidate;
    }
    $ids = array_values(array_unique($ids));
    if ($ids === [] || count($ids) > 200) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $updated = [];
    $skipped = [];
    try {
        $pdo->beginTransaction();
        $selectStmt = $pdo->prepare('SELECT id FROM user WHERE id = :target_user_id FOR UPDATE');
        $updateStmt = $pdo->prepare('UPDATE user SET cardpayment = :cardpayment WHERE id = :target_user_id');
        foreach ($ids as $targetId) {
            $selectStmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
            $selectStmt->execute();
            if ($selectStmt->fetchColumn() === false) {
                $skipped[] = $targetId;
                continue;
            }
            $updateStmt->bindValue(':cardpayment', '1', PDO::PARAM_STR);
            $updateStmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
            $updateStmt->execute();
            $updated[] = $targetId;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_user_card_visibility_batch: database error');
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    }

    clearSelectCache('user');
    logApiRequest($headers, ['updated_count' => count($updated), 'skipped_count' => count($skipped), 'actor_id' => $actorId], 'admin_user_card_visibility_batch');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['updated' => $updated, 'skipped' => $skipped]]);
    mini_idempotency_store($pdo, $actorId, 'admin_user_card_visibility_batch', $idemKey, $responseJson);
    echo $responseJson;
}

function mini_admin_test_limits_dto(array $row): array
{
    $defaultLimit = normalize_non_negative_amount($row['limit_usertest_all'] ?? '');
    if ($defaultLimit === null) {
        $defaultLimit = 0;
    }
    if ($defaultLimit > 2147483647) {
        $defaultLimit = 2147483647;
    }
    return ['default_limit' => $defaultLimit];
}

function mini_admin_test_limits_get(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT limit_usertest_all FROM setting LIMIT 1');
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    $snapshot = mini_admin_test_limits_dto($row);
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => $snapshot]);
}

function mini_admin_test_limits_set(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $actorId = (string) ($ctx['user']['id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_test_limits_set', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $key = trim(mini_scalar_str($data, 'key'));
    if ($key !== 'default_limit') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $value = normalize_non_negative_amount($data['value'] ?? null);
    if ($value === null || $value > 2147483647) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT limit_usertest_all FROM setting LIMIT 1 FOR UPDATE');
        $stmt->execute();
        if ($stmt->fetchColumn() === false) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }
        $stmt = $pdo->prepare('UPDATE user SET limit_usertest = :value');
        $stmt->bindValue(':value', (string) $value, PDO::PARAM_STR);
        $stmt->execute();
        $stmt = $pdo->prepare('UPDATE setting SET limit_usertest_all = :value');
        $stmt->bindValue(':value', (string) $value, PDO::PARAM_STR);
        $stmt->execute();
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_test_limits_set: database error');
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    }

    clearSelectCache('setting');
    clearSelectCache('user');
    logApiRequest($headers, ['value' => $value, 'actor_id' => $actorId], 'admin_test_limits_set');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => mini_admin_test_limits_dto(['limit_usertest_all' => (string) $value])]);
    mini_idempotency_store($pdo, $actorId, 'admin_test_limits_set', $idemKey, $responseJson);
    echo $responseJson;
}

function mini_admin_user_test_limit(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_user_test_limit', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $targetUserId = mini_scalar_int($data, 'target_user_id', 0);
    if ($targetUserId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $limit = normalize_non_negative_amount($data['limit'] ?? null);
    if ($limit === null || $limit > 2147483647) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $targetId = (string) $targetUserId;

    $stmt = $pdo->prepare('SELECT id FROM user WHERE id = :target_user_id LIMIT 1');
    $stmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->fetchColumn() === false) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('UPDATE user SET limit_usertest = :limit WHERE id = :target_user_id');
    $stmt->bindValue(':limit', (string) $limit, PDO::PARAM_STR);
    $stmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->rowCount() !== 1) {
        $checkStmt = $pdo->prepare('SELECT id FROM user WHERE id = :target_user_id LIMIT 1');
        $checkStmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
        $checkStmt->execute();
        if ($checkStmt->fetchColumn() === false) {
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }
    }
    clearSelectCache('user');
    logApiRequest($headers, ['target_user_id' => $targetId, 'limit' => $limit, 'actor_id' => $actorId], 'admin_user_test_limit');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['limit' => $limit]]);
    mini_idempotency_store($pdo, $actorId, 'admin_user_test_limit', $idemKey, $responseJson);
    echo $responseJson;
}

function mini_admin_change_location_limits_dto(array $row): array
{
    $decoded = json_decode((string) ($row['limitnumber'] ?? ''), true);
    if (!is_array($decoded)) {
        $decoded = [];
    }
    $free = normalize_non_negative_amount($decoded['free'] ?? null);
    $all = normalize_non_negative_amount($decoded['all'] ?? null);
    if ($free === null) {
        $free = 100;
    }
    if ($all === null) {
        $all = 100;
    }
    if ($free > 2147483647) {
        $free = 2147483647;
    }
    if ($all > 2147483647) {
        $all = 2147483647;
    }
    return ['free' => $free, 'all' => $all];
}

function mini_admin_change_location_limits_read(PDO $pdo): ?array
{
    $stmt = $pdo->prepare('SELECT limitnumber FROM setting LIMIT 1');
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? mini_admin_change_location_limits_dto($row) : null;
}

function mini_admin_change_location_limits_get(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $snapshot = mini_admin_change_location_limits_read($pdo);
    if ($snapshot === null) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => $snapshot]);
}

function mini_admin_change_location_limits_set(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $actorId = (string) ($ctx['user']['id'] ?? '');
    $key = trim(mini_scalar_str($data, 'key'));
    if (!in_array($key, ['free', 'all'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $value = normalize_non_negative_amount($data['value'] ?? null);
    if ($value === null || $value > 2147483647) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT limitnumber FROM setting LIMIT 1 FOR UPDATE');
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }
        $decoded = json_decode((string) ($row['limitnumber'] ?? ''), true);
        if (!is_array($decoded)) {
            $decoded = [];
        }
        $decoded[$key] = $value;
        $stmt = $pdo->prepare('UPDATE setting SET limitnumber = :value');
        $stmt->bindValue(':value', json_encode($decoded), PDO::PARAM_STR);
        $stmt->execute();
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_change_location_limits_set: database error');
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    }

    clearSelectCache('setting');
    logApiRequest($headers, ['key' => $key, 'value' => $value, 'actor_id' => $actorId], 'admin_change_location_limits_set');
    $snapshot = mini_admin_change_location_limits_read($pdo);
    if ($snapshot === null) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => $snapshot]);
}

function mini_admin_user_location_limit_reset(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_user_location_limit_reset', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("UPDATE user SET limitchangeloc = '0'");
        $stmt->execute();
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_user_location_limit_reset: database error');
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    }

    clearSelectCache('user');
    logApiRequest($headers, ['actor_id' => $actorId], 'admin_user_location_limit_reset');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['reset' => true]]);
    mini_idempotency_store($pdo, $actorId, 'admin_user_location_limit_reset', $idemKey, $responseJson);
    echo $responseJson;
}

function mini_admin_rewards_int($value): int
{
    $amount = normalize_non_negative_amount($value);
    if ($amount === null) {
        $amount = 0;
    }
    if ($amount > 2147483647) {
        $amount = 2147483647;
    }
    return $amount;
}

function mini_admin_rewards_settings_dto(array $settingRow, array $affiliateRow): array
{
    $lotteryPrizes = json_decode((string) ($settingRow['Lottery_prize'] ?? ''), true);
    if (!is_array($lotteryPrizes)) {
        $lotteryPrizes = [];
    }
    $referral = json_decode((string) ($settingRow['referral_rewards'] ?? ''), true);
    if (!is_array($referral)) {
        $referral = [];
    }
    return [
        'lottery_enabled' => (string) ($settingRow['scorestatus'] ?? '0') === '1',
        'lottery_agent_enabled' => (string) ($settingRow['Lotteryagent'] ?? '0') === '1',
        'lottery_prize_one' => mini_admin_rewards_int($lotteryPrizes['one'] ?? 0),
        'lottery_prize_two' => mini_admin_rewards_int($lotteryPrizes['tow'] ?? 0),
        'lottery_prize_three' => mini_admin_rewards_int($lotteryPrizes['theree'] ?? 0),
        'wheel_first_purchase_enabled' => (string) ($settingRow['statusfirstwheel'] ?? '0') === '1',
        'wheel_agent_enabled' => (string) ($settingRow['wheelagent'] ?? '0') === '1',
        'wheel_dice_enabled' => (string) ($settingRow['Dice'] ?? '0') === '1',
        'wheel_prize' => mini_admin_rewards_int($settingRow['wheelـluck_price'] ?? '0'),
        'affiliate_commission_enabled' => (string) ($affiliateRow['status_commission'] ?? '') === 'oncommission',
        'affiliate_first_buy_enabled' => (string) ($affiliateRow['porsant_one_buy'] ?? '') === 'on_buy_porsant',
        'affiliate_start_gift_enabled' => (string) ($affiliateRow['Discount'] ?? '') === 'onDiscountaffiliates',
        'affiliate_commission_percent' => mini_admin_rewards_int($settingRow['affiliatespercentage'] ?? '0'),
        'affiliate_start_gift_amount' => mini_admin_rewards_int($affiliateRow['price_Discount'] ?? '0'),
        'affiliate_referral_enabled' => (string) ($referral['status'] ?? 'off') === 'on',
        'affiliate_referral_threshold' => mini_admin_rewards_int($referral['threshold'] ?? 0),
        'affiliate_referral_volume' => mini_admin_rewards_int($referral['volume'] ?? 0),
        'affiliate_referral_time' => mini_admin_rewards_int($referral['time'] ?? 0),
        'affiliate_banner_media' => (string) ($affiliateRow['id_media'] ?? ''),
        'affiliate_banner_text' => (string) ($affiliateRow['description'] ?? ''),
    ];
}

function mini_admin_rewards_settings_read(PDO $pdo): ?array
{
    $stmt = $pdo->prepare('SELECT scorestatus, Lotteryagent, Lottery_prize, statusfirstwheel, wheelagent, Dice, wheelـluck_price, affiliatespercentage, referral_rewards FROM setting LIMIT 1');
    $stmt->execute();
    $settingRow = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt = $pdo->prepare('SELECT status_commission, porsant_one_buy, Discount, price_Discount, id_media, description FROM affiliates LIMIT 1');
    $stmt->execute();
    $affiliateRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($settingRow) || !is_array($affiliateRow)) { return null; }
    return mini_admin_rewards_settings_dto($settingRow, $affiliateRow);
}

function mini_admin_rewards_settings_get(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $snapshot = mini_admin_rewards_settings_read($pdo);
    if ($snapshot === null) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => $snapshot]);
}

function mini_admin_rewards_settings_set(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');
    $key = trim(mini_scalar_str($data, 'key'));

    $allowedKeys = ['lottery_enabled', 'lottery_agent_enabled', 'lottery_prize_one', 'lottery_prize_two', 'lottery_prize_three', 'wheel_first_purchase_enabled', 'wheel_agent_enabled', 'wheel_dice_enabled', 'wheel_prize', 'affiliate_commission_enabled', 'affiliate_first_buy_enabled', 'affiliate_start_gift_enabled', 'affiliate_commission_percent', 'affiliate_start_gift_amount', 'affiliate_referral_enabled', 'affiliate_referral_threshold', 'affiliate_referral_volume', 'affiliate_referral_time', 'affiliate_banner_media', 'affiliate_banner_text'];
    $boolMap = [
        'lottery_enabled' => ['table' => 'setting', 'column' => 'scorestatus', 'on' => '1', 'off' => '0'],
        'lottery_agent_enabled' => ['table' => 'setting', 'column' => 'Lotteryagent', 'on' => '1', 'off' => '0'],
        'wheel_first_purchase_enabled' => ['table' => 'setting', 'column' => 'statusfirstwheel', 'on' => '1', 'off' => '0'],
        'wheel_agent_enabled' => ['table' => 'setting', 'column' => 'wheelagent', 'on' => '1', 'off' => '0'],
        'wheel_dice_enabled' => ['table' => 'setting', 'column' => 'Dice', 'on' => '1', 'off' => '0'],
        'affiliate_commission_enabled' => ['table' => 'affiliates', 'column' => 'status_commission', 'on' => 'oncommission', 'off' => 'offcommission'],
        'affiliate_first_buy_enabled' => ['table' => 'affiliates', 'column' => 'porsant_one_buy', 'on' => 'on_buy_porsant', 'off' => 'off_buy_porsant'],
        'affiliate_start_gift_enabled' => ['table' => 'affiliates', 'column' => 'Discount', 'on' => 'onDiscountaffiliates', 'off' => 'offDiscountaffiliates'],
    ];
    $scalarMap = [
        'wheel_prize' => ['table' => 'setting', 'column' => 'wheelـluck_price', 'max' => 2147483647],
        'affiliate_commission_percent' => ['table' => 'setting', 'column' => 'affiliatespercentage', 'max' => 100],
        'affiliate_start_gift_amount' => ['table' => 'affiliates', 'column' => 'price_Discount', 'max' => 2147483647],
    ];
    $prizeKeys = ['lottery_prize_one' => 'one', 'lottery_prize_two' => 'tow', 'lottery_prize_three' => 'theree'];
    $referralIntKeys = ['affiliate_referral_threshold' => 'threshold', 'affiliate_referral_volume' => 'volume', 'affiliate_referral_time' => 'time'];

    if (!in_array($key, $allowedKeys, true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $enabled = null;
    $logValue = null;
    if (isset($boolMap[$key]) || $key === 'affiliate_referral_enabled') {
        if (!array_key_exists('value', $data) || !is_scalar($data['value'])) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $enabledRaw = $data['value'];
        if (is_string($enabledRaw) && trim($enabledRaw) === '') {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $enabled = filter_var($enabledRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($enabled === null) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $logValue = $enabled;
    } elseif (isset($scalarMap[$key]) || isset($prizeKeys[$key]) || isset($referralIntKeys[$key])) {
        $amount = normalize_non_negative_amount($data['value'] ?? null);
        $max = isset($scalarMap[$key]) ? $scalarMap[$key]['max'] : (int) (in_array($key, ['affiliate_commission_percent'], true) ? 100 : 2147483647);
        if ($amount === null || $amount > $max) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $logValue = $amount;
    } else {
        if (!array_key_exists('value', $data) || !is_scalar($data['value'])) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $text = trim((string) $data['value']);
        if ($key === 'affiliate_banner_media') {
            if (mb_strlen($text) > 300) {
                http_response_code(422);
                echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
                return;
            }
        } else {
            if (mb_strlen($text) > 1024) {
                http_response_code(422);
                echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
                return;
            }
        }
        $logValue = $text;
    }

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT scorestatus, Lotteryagent, Lottery_prize, statusfirstwheel, wheelagent, Dice, wheelـluck_price, affiliatespercentage, referral_rewards FROM setting LIMIT 1 FOR UPDATE');
        $stmt->execute();
        $settingRow = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt = $pdo->prepare('SELECT status_commission, porsant_one_buy, Discount, price_Discount, id_media, description FROM affiliates LIMIT 1 FOR UPDATE');
        $stmt->execute();
        $affiliateRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($settingRow) || !is_array($affiliateRow)) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }
        if (isset($boolMap[$key])) {
            $def = $boolMap[$key];
            $stored = $enabled ? $def['on'] : $def['off'];
            $stmt = $pdo->prepare("UPDATE {$def['table']} SET {$def['column']} = :value");
            $stmt->bindValue(':value', $stored, PDO::PARAM_STR);
            $stmt->execute();
        } elseif (isset($scalarMap[$key])) {
            $def = $scalarMap[$key];
            $stmt = $pdo->prepare("UPDATE {$def['table']} SET {$def['column']} = :value");
            $stmt->bindValue(':value', (string) $amount, PDO::PARAM_STR);
            $stmt->execute();
        } elseif (isset($prizeKeys[$key]) || isset($referralIntKeys[$key]) || $key === 'affiliate_referral_enabled') {
            $isReferral = $key === 'affiliate_referral_enabled' || isset($referralIntKeys[$key]);
            $lockedColumn = $isReferral ? 'referral_rewards' : 'Lottery_prize';
            $decoded = json_decode((string) ($settingRow[$lockedColumn] ?? ''), true);
            if (!is_array($decoded)) {
                $decoded = [];
            }
            $member = $prizeKeys[$key] ?? $referralIntKeys[$key] ?? 'status';
            $amount = $key === 'affiliate_referral_enabled' ? ($enabled ? 'on' : 'off') : $logValue;
            $decoded[$member] = $amount;
            $stmt = $pdo->prepare($isReferral ? 'UPDATE setting SET referral_rewards = :value' : 'UPDATE setting SET Lottery_prize = :value');
            $stmt->bindValue(':value', json_encode($decoded), PDO::PARAM_STR);
            $stmt->execute();
        } else {
            $stmt = $pdo->prepare($key === 'affiliate_banner_media' ? 'UPDATE affiliates SET id_media = :value' : 'UPDATE affiliates SET description = :value');
            $stmt->bindValue(':value', $logValue, PDO::PARAM_STR);
            $stmt->execute();
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_rewards_settings_set: database error');
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    }

    clearSelectCache('setting');
    clearSelectCache('affiliates');
    logApiRequest($headers, ['key' => $key, 'value' => $logValue, 'actor_id' => $actorId], 'admin_rewards_settings_set');
    $snapshot = mini_admin_rewards_settings_read($pdo);
    if ($snapshot === null) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => $snapshot]);
}

function mini_admin_smart_rule_summary(array $row): array
{
    return [
        'id' => (int) ($row['id'] ?? 0),
        'title' => (string) ($row['title'] ?? ''),
        'segment' => (string) ($row['segment'] ?? ''),
        'segment_param' => (int) ($row['segment_param'] ?? 0),
        'frequency' => (string) ($row['frequency'] ?? 'once'),
        'active' => ((int) ($row['active'] ?? 0)) === 1,
        'last_run' => (int) ($row['last_run'] ?? 0),
        'last_count' => (int) ($row['last_count'] ?? 0),
    ];
}

function mini_admin_smart_rule_dto(array $row, int $targets, int $sentRecent, int $sentTotal): array
{
    return array_merge(mini_admin_smart_rule_summary($row), ['message' => (string) ($row['message'] ?? ''), 'button' => (string) ($row['button'] ?? 'none'), 'targets' => $targets, 'sent_recent' => $sentRecent, 'sent_total' => $sentTotal]);
}

function mini_admin_smart_rule_fetch(PDO $pdo, int $ruleId): ?array
{
    $stmt = $pdo->prepare('SELECT id, title, segment, segment_param, message, button, frequency, active, last_run, last_count FROM message_rules WHERE id = :rule_id LIMIT 1');
    $stmt->bindValue(':rule_id', $ruleId, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

function mini_admin_smart_rules_list(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT id, title, segment, segment_param, frequency, active, last_run, last_count FROM message_rules ORDER BY id DESC');
    $stmt->execute();
    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = mini_admin_smart_rule_summary($row);
    }
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['items' => $items]]);
}

function mini_admin_smart_rule_detail(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $ruleId = mini_scalar_int($data, 'rule_id', 0);
    if ($ruleId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $row = mini_admin_smart_rule_fetch($pdo, $ruleId);
    if ($row === null) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $segment = (string) ($row['segment'] ?? '');
    $segmentParam = (int) ($row['segment_param'] ?? 0);
    $params = [];
    $where = smart_segment_query($segment, $segmentParam, $params);
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM user u WHERE {$where}");
    $countStmt->execute($params);
    $targets = (int) $countStmt->fetchColumn();

    $interval = smart_rule_frequency_seconds((string) ($row['frequency'] ?? 'once'));
    $window = $interval === PHP_INT_MAX ? 0 : time() - $interval;
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM message_rule_sent WHERE rule_id = ? AND (? = 0 OR sent_at > ?)');
    $stmt->execute([$ruleId, $window, $window]);
    $sentRecent = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM message_rule_sent WHERE rule_id = :rule_id');
    $stmt->bindValue(':rule_id', $ruleId, PDO::PARAM_INT);
    $stmt->execute();
    $sentTotal = (int) $stmt->fetchColumn();

    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => mini_admin_smart_rule_dto($row, $targets, $sentRecent, $sentTotal)]);
}

function mini_admin_smart_rule_create(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $segment = trim(mini_scalar_str($data, 'segment'));
    if (!in_array($segment, smart_rule_segments(), true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $segmentParam = mini_scalar_int($data, 'segment_param', 0);
    if ($segmentParam < 0 || $segmentParam > 2147483647) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    if (!in_array($segment, ['away', 'active', 'power'], true)) { $segmentParam = 0; }
    $message = trim(mini_scalar_str($data, 'message'));
    if ($message === '' || mb_strlen($message) > 4096) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $button = trim(mini_scalar_str($data, 'button', 'none'));
    if (!in_array($button, ['none', 'buy', 'start', 'usertestbtn', 'helpbtn', 'affiliatesbtn', 'addbalance'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $frequency = trim(mini_scalar_str($data, 'frequency', 'once'));
    if (!in_array($frequency, ['once', 'daily', 'weekly', 'monthly'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $title = mb_substr($segment . ($segmentParam > 0 ? ' (' . $segmentParam . ')' : ''), 0, 200);

    $now = time();
    try {
        smart_msg_ensure_tables();
        $stmt = $pdo->prepare('INSERT INTO message_rules (title, segment, segment_param, message, button, frequency, active, last_run, last_count, created_at, updated_at) VALUES (:title, :segment, :segment_param, :message, :button, :frequency, 1, 0, 0, :created_at, :updated_at)');
        $stmt->bindValue(':title', $title, PDO::PARAM_STR);
        $stmt->bindValue(':segment', $segment, PDO::PARAM_STR);
        $stmt->bindValue(':segment_param', $segmentParam, PDO::PARAM_INT);
        $stmt->bindValue(':message', $message, PDO::PARAM_STR);
        $stmt->bindValue(':button', $button, PDO::PARAM_STR);
        $stmt->bindValue(':frequency', $frequency, PDO::PARAM_STR);
        $stmt->bindValue(':created_at', $now, PDO::PARAM_INT);
        $stmt->bindValue(':updated_at', $now, PDO::PARAM_INT);
        $stmt->execute();
        $ruleId = (int) $pdo->lastInsertId();
    } catch (Throwable $e) {
        error_log('admin_smart_rule_create: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    }

    clearSelectCache('message_rules');
    logApiRequest($headers, ['rule_id' => $ruleId, 'segment' => $segment, 'segment_param' => $segmentParam, 'frequency' => $frequency, 'actor_id' => $actorId], 'admin_smart_rule_create');
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => mini_admin_smart_rule_summary(['id' => $ruleId, 'title' => $title, 'segment' => $segment, 'segment_param' => $segmentParam, 'frequency' => $frequency, 'active' => 1, 'last_run' => 0, 'last_count' => 0])]);
}

function mini_admin_smart_rule_toggle(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $ruleId = mini_scalar_int($data, 'rule_id', 0);
    if ($ruleId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    if (!array_key_exists('active', $data) || !is_scalar($data['active'])) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $activeRaw = $data['active'];
    if (is_string($activeRaw) && trim($activeRaw) === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $active = filter_var($activeRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    if ($active === null) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $row = mini_admin_smart_rule_fetch($pdo, $ruleId);
    if ($row === null) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('UPDATE message_rules SET active = :active, updated_at = :updated_at WHERE id = :rule_id');
    $stmt->bindValue(':active', $active ? 1 : 0, PDO::PARAM_INT);
    $stmt->bindValue(':updated_at', time(), PDO::PARAM_INT);
    $stmt->bindValue(':rule_id', $ruleId, PDO::PARAM_INT);
    $stmt->execute();

    clearSelectCache('message_rules');
    logApiRequest($headers, ['rule_id' => $ruleId, 'active' => $active, 'actor_id' => $actorId], 'admin_smart_rule_toggle');
    $row['active'] = $active ? 1 : 0;
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => mini_admin_smart_rule_summary($row)]);
}

function mini_admin_smart_rule_run(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_smart_rule_run', $idemKey);
    if ($idem['state'] === 'replay') {
        // Only successful runs are stored, so a replay is always a 200.
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $ruleId = mini_scalar_int($data, 'rule_id', 0);
    if ($ruleId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $row = mini_admin_smart_rule_fetch($pdo, $ruleId);
    if ($row === null) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $manualQueuePath = __DIR__ . '/../cronbot/users.json';
    $queuePath = __DIR__ . '/../cronbot/smart_queue.json';
    $infoPath = __DIR__ . '/../cronbot/smart_info';
    // Best-effort single-flight guard: the cron makes the same check-then-act
    // read, so a cross-admin race can still slip one run through (accepted).
    if (is_file($manualQueuePath)) {
        $manualQueue = json_decode((string) @file_get_contents($manualQueuePath), true);
        if (is_array($manualQueue) && count($manualQueue) > 0) {
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'queue_busy', 'obj' => []]);
            return;
        }
    }
    if (is_file($queuePath)) {
        $smartQueue = json_decode((string) @file_get_contents($queuePath), true);
        if (is_array($smartQueue) && count($smartQueue) > 0) {
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'queue_busy', 'obj' => []]);
            return;
        }
    }

    // Same candidate/window/batch math as cronbot/smartmessage.php phase 2:
    // this only hands the batch to the existing drain, it never sends itself.
    $segment = (string) ($row['segment'] ?? '');
    $segmentParam = (int) ($row['segment_param'] ?? 0);
    $candidates = smart_segment_users($segment, $segmentParam, 500);

    $interval = smart_rule_frequency_seconds((string) ($row['frequency'] ?? 'once'));
    $window = $interval === PHP_INT_MAX ? 0 : time() - $interval;
    $sentStmt = $pdo->prepare('SELECT id_user FROM message_rule_sent WHERE rule_id = ? AND (? = 0 OR sent_at > ?)');
    $sentStmt->execute([$ruleId, $window, $window]);
    $already = array_map('strval', $sentStmt->fetchAll(PDO::FETCH_COLUMN));

    $batch = [];
    foreach ($candidates as $candidate) {
        $uid = (string) ($candidate['id'] ?? '');
        if ($uid !== '' && !in_array($uid, $already, true)) {
            $batch[] = $uid;
        }
    }
    $batch = array_slice($batch, 0, 200);
    $queued = count($batch);
    if ($queued > 0) {
        $info = json_encode(['rule_id' => $ruleId, 'message' => (string) ($row['message'] ?? ''), 'button' => (string) ($row['button'] ?? 'none')]);
        if (@file_put_contents($queuePath, json_encode($batch)) === false || @file_put_contents($infoPath, $info) === false) {
            @unlink($queuePath);
            @unlink($infoPath);
            http_response_code(500);
            echo json_encode(['status' => false, 'msg' => 'queue_failed', 'obj' => []]);
            return;
        }
        $stmt = $pdo->prepare('UPDATE message_rules SET last_run = :last_run, last_count = 0 WHERE id = :rule_id');
        $stmt->bindValue(':last_run', time(), PDO::PARAM_INT);
        $stmt->bindValue(':rule_id', $ruleId, PDO::PARAM_INT);
        $stmt->execute();
        clearSelectCache('message_rules');
    }

    logApiRequest($headers, ['rule_id' => $ruleId, 'queued' => $queued, 'actor_id' => $actorId], 'admin_smart_rule_run');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['queued' => $queued]]);
    mini_idempotency_store($pdo, $actorId, 'admin_smart_rule_run', $idemKey, $responseJson);
    echo $responseJson;
}

function mini_admin_smart_rule_delete(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_smart_rule_delete', $idemKey);
    if ($idem['state'] === 'replay') {
        // Only successful deletes are stored, so a replay is always a 200.
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $ruleId = mini_scalar_int($data, 'rule_id', 0);
    if ($ruleId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $row = mini_admin_smart_rule_fetch($pdo, $ruleId);
    if ($row === null) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('DELETE FROM message_rule_sent WHERE rule_id = :rule_id');
        $stmt->bindValue(':rule_id', $ruleId, PDO::PARAM_INT);
        $stmt->execute();
        $stmt = $pdo->prepare('DELETE FROM message_rules WHERE id = :rule_id');
        $stmt->bindValue(':rule_id', $ruleId, PDO::PARAM_INT);
        $stmt->execute();
        if ($stmt->rowCount() < 1) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'already_deleted', 'obj' => []]);
            return;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_smart_rule_delete: database error');
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    }

    $queuePath = __DIR__ . '/../cronbot/smart_queue.json';
    $infoPath = __DIR__ . '/../cronbot/smart_info';
    $infoNow = json_decode((string) @file_get_contents($infoPath), true);
    if (is_array($infoNow) && (int) ($infoNow['rule_id'] ?? 0) === $ruleId) {
        @unlink($queuePath);
        @unlink($infoPath);
    }

    clearSelectCache('message_rules');
    clearSelectCache('message_rule_sent');
    logApiRequest($headers, ['rule_id' => $ruleId, 'actor_id' => $actorId], 'admin_smart_rule_delete');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['deleted' => true]]);
    mini_idempotency_store($pdo, $actorId, 'admin_smart_rule_delete', $idemKey, $responseJson);
    echo $responseJson;
}

// Support departments: list/create/delete only. No update surface is exposed
// (the bot flow only adds and removes departments), and delete deliberately has
// no in-use guard (preflight decision; see the Phase 2D1 plan).
function mini_admin_department_dto(array $row): array
{
    return [
        'id' => (int) ($row['id'] ?? 0),
        'idsupport' => (string) ($row['idsupport'] ?? ''),
        'name' => (string) ($row['name_departman'] ?? ''),
    ];
}

function mini_admin_departments_list(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT id, idsupport, name_departman FROM departman ORDER BY id ASC');
    $stmt->execute();
    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = mini_admin_department_dto($row);
    }
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['items' => $items]]);
}

function mini_admin_department_create(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $idsupport = trim(mini_scalar_str($data, 'idsupport'));
    if (preg_match('/^\d{1,20}$/', $idsupport) !== 1) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $name = trim(mini_scalar_str($data, 'name'));
    if ($name === '' || mb_strlen($name) > 600) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $stmt = $pdo->prepare('SELECT id FROM departman WHERE name_departman = :name LIMIT 1');
    $stmt->bindValue(':name', $name, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->fetchColumn() !== false) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'department_exists', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('INSERT INTO departman (idsupport, name_departman) VALUES (:idsupport, :name)');
    $stmt->bindValue(':idsupport', $idsupport, PDO::PARAM_STR);
    $stmt->bindValue(':name', $name, PDO::PARAM_STR);
    $stmt->execute();
    $departmentId = (int) $pdo->lastInsertId();

    clearSelectCache('departman');
    logApiRequest($headers, ['department_id' => $departmentId, 'actor_id' => $actorId], 'admin_department_create');
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => mini_admin_department_dto(['id' => $departmentId, 'idsupport' => $idsupport, 'name_departman' => $name])]);
}

function mini_admin_department_delete(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_department_delete', $idemKey);
    if ($idem['state'] === 'replay') {
        // Only successful deletes are stored, so a replay is always a 200.
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $departmentId = mini_scalar_int($data, 'department_id', 0);
    if ($departmentId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $stmt = $pdo->prepare('SELECT id FROM departman WHERE id = :department_id LIMIT 1');
    $stmt->bindValue(':department_id', $departmentId, PDO::PARAM_INT);
    $stmt->execute();
    if ($stmt->fetchColumn() === false) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('DELETE FROM departman WHERE id = :department_id');
    $stmt->bindValue(':department_id', $departmentId, PDO::PARAM_INT);
    $stmt->execute();
    if ($stmt->rowCount() < 1) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'already_deleted', 'obj' => []]);
        return;
    }

    clearSelectCache('departman');
    logApiRequest($headers, ['department_id' => $departmentId, 'actor_id' => $actorId], 'admin_department_delete');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['deleted' => true]]);
    mini_idempotency_store($pdo, $actorId, 'admin_department_delete', $idemKey, $responseJson);
    echo $responseJson;
}

function mini_admin_broadcast_paths(): array
{
    return [
        'manual_queue' => __DIR__ . '/../cronbot/users.json',
        'manual_info' => __DIR__ . '/../cronbot/info',
        'smart_queue' => __DIR__ . '/../cronbot/smart_queue.json',
        'smart_info' => __DIR__ . '/../cronbot/smart_info',
    ];
}

function mini_admin_broadcast_meta(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT code_panel, name_panel FROM marzban_panel ORDER BY display_order, id');
    $stmt->execute();
    $panels = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $panels[] = ['code' => (string) ($row['code_panel'] ?? ''), 'name' => (string) ($row['name_panel'] ?? '')];
    }

    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => [
        'types' => ['sendmessage', 'xdaynotmessage', 'unpinmessage'],
        'audiences' => ['all', 'customer', 'nonecustomer'],
        'agents' => ['all', 'f', 'n', 'n2'],
        'buttons' => ['none', 'buy', 'start', 'usertestbtn', 'helpbtn', 'affiliatesbtn', 'addbalance'],
        'panels' => $panels,
        'max_message_length' => 4096,
        'max_days' => 3650,
    ]]);
}

function mini_admin_broadcast_status(array $data, string $method): void
{
    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $paths = mini_admin_broadcast_paths();
    $manualRows = is_file($paths['manual_queue']) ? json_decode((string) @file_get_contents($paths['manual_queue']), true) : [];
    $manualCount = is_array($manualRows) ? count($manualRows) : 0;
    $manualInfo = is_file($paths['manual_info']) ? json_decode((string) @file_get_contents($paths['manual_info']), true) : [];
    $manualType = is_array($manualInfo) ? (string) ($manualInfo['type'] ?? '') : '';
    if (!in_array($manualType, ['sendmessage', 'forwardmessage', 'xdaynotmessage', 'unpinmessage'], true)) {
        $manualType = '';
    }
    $smartRows = is_file($paths['smart_queue']) ? json_decode((string) @file_get_contents($paths['smart_queue']), true) : [];
    $smartCount = is_array($smartRows) ? count($smartRows) : 0;
    $smartInfo = is_file($paths['smart_info']) ? json_decode((string) @file_get_contents($paths['smart_info']), true) : [];
    $smartRuleId = is_array($smartInfo) ? (int) ($smartInfo['rule_id'] ?? 0) : 0;

    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => [
        'manual_active' => $manualCount > 0,
        'manual_type' => $manualType,
        'manual_remaining' => $manualCount,
        'smart_active' => $smartCount > 0,
        'smart_rule_id' => $smartRuleId,
        'smart_remaining' => $smartCount,
    ]]);
}

/**
 * Validate broadcast targeting input. Returns null on anything invalid so the
 * caller answers 422 instead of silently widening to the default audience.
 */
function mini_admin_broadcast_normalize(array $data): ?array
{
    $type = trim(mini_scalar_str($data, 'type'));
    if (!in_array($type, ['sendmessage', 'xdaynotmessage', 'unpinmessage'], true)) {
        return null;
    }
    $audience = trim(mini_scalar_str($data, 'audience', 'all'));
    $agent = trim(mini_scalar_str($data, 'agent', 'all'));
    $panelCode = trim(mini_scalar_str($data, 'panel_code', 'all'));
    $days = mini_scalar_int($data, 'days', 0);
    // mini_scalar_str falls back to the default for arrays, and here the
    // default is the widest target: reject non-scalar input explicitly.
    foreach (['audience', 'agent', 'panel_code'] as $targetKey) {
        if (array_key_exists($targetKey, $data) && !is_scalar($data[$targetKey])) {
            return null;
        }
    }
    if ($type === 'unpinmessage') {
        return ['type' => $type, 'audience' => 'all', 'agent' => 'all', 'panel_code' => 'all', 'days' => 0];
    }
    if (!in_array($audience, ['all', 'customer', 'nonecustomer'], true)) {
        return null;
    }
    if (!in_array($agent, ['all', 'f', 'n', 'n2'], true)) {
        return null;
    }
    if ($panelCode === '') {
        $panelCode = 'all';
    }
    if ($type === 'xdaynotmessage') {
        if ($days < 1 || $days > 3650) {
            return null;
        }
    } else {
        $days = 0;
    }
    return ['type' => $type, 'audience' => $audience, 'agent' => $agent, 'panel_code' => $panelCode, 'days' => $days];
}

/**
 * Resolve the targeted user ids the same way the bot's startaction branches do.
 * Returns null when a requested panel cannot be resolved, so a customer send is
 * never widened to every customer by a missing/empty panel name.
 */
function mini_admin_broadcast_recipients(PDO $pdo, array $filters): ?array
{
    $type = (string) ($filters['type'] ?? '');
    $audience = (string) ($filters['audience'] ?? 'all');
    $agent = (string) ($filters['agent'] ?? 'all');
    $panelCode = (string) ($filters['panel_code'] ?? 'all');
    $days = (int) ($filters['days'] ?? 0);

    $panelName = '';
    if ($type !== 'unpinmessage' && $audience === 'customer' && $panelCode !== '' && $panelCode !== 'all') {
        $stmt = $pdo->prepare('SELECT name_panel FROM marzban_panel WHERE code_panel = :code LIMIT 1');
        $stmt->bindValue(':code', $panelCode, PDO::PARAM_STR);
        $stmt->execute();
        $panelNameValue = $stmt->fetchColumn();
        if ($panelNameValue === false || trim((string) $panelNameValue) === '') {
            return null;
        }
        $panelName = (string) $panelNameValue;
    }

    $conditions = ["u.User_Status = 'Active'"];
    $params = [];
    if ($type !== 'unpinmessage') {
        if ($agent !== 'all') {
            $conditions[] = 'u.agent = :agent';
            $params[':agent'] = $agent;
        }
        if ($audience === 'customer') {
            $conditions[] = 'EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = u.id)';
            if ($panelName !== '') {
                $conditions[] = 'EXISTS (SELECT 1 FROM invoice i2 WHERE i2.id_user = u.id AND i2.Service_location = :location)';
                $params[':location'] = $panelName;
            }
        } elseif ($audience === 'nonecustomer') {
            $conditions[] = 'NOT EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = u.id)';
        }
        if ($type === 'xdaynotmessage') {
            $conditions[] = 'u.last_message_time < :time';
            $params[':time'] = time() - ($days * 86400);
        }
    }

    $sql = 'SELECT u.id FROM user u WHERE ' . implode(' AND ', $conditions) . ' ORDER BY u.id ASC';
    $stmt = $pdo->prepare($sql);
    foreach ($params as $name => $value) {
        $stmt->bindValue($name, $value, $name === ':time' ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Dry-run: count targeted recipients without queueing, sending, or writing. */
function mini_admin_broadcast_preview(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $filters = mini_admin_broadcast_normalize($data);
    if ($filters === null) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $rows = mini_admin_broadcast_recipients($pdo, $filters);
    if ($rows === null) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['count' => count($rows)]]);
}

/**
 * Queue a manual broadcast for the cron consumer. Validates targeting and the
 * composer payload, refuses while either bulk queue is active, then hands the
 * batch to cronbot/sendmessage.php; it never sends in-request.
 */
function mini_admin_broadcast_send(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_broadcast_send', $idemKey);
    if ($idem['state'] === 'replay') {
        // Only successful queue handoffs are stored, so a replay is always a 200.
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $filters = mini_admin_broadcast_normalize($data);
    if ($filters === null) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $type = $filters['type'];
    $message = '';
    $button = 'none';
    $pin = false;
    if ($type !== 'unpinmessage') {
        $message = mini_scalar_str($data, 'message');
        $messageLength = function_exists('mb_strlen') ? mb_strlen($message) : strlen($message);
        if (trim($message) === '' || $messageLength > 4096 || preg_match('//u', $message) !== 1) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $button = trim(mini_scalar_str($data, 'button', 'none'));
        if (!in_array($button, ['none', 'buy', 'start', 'usertestbtn', 'helpbtn', 'affiliatesbtn', 'addbalance'], true)) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        if (array_key_exists('pin', $data)) {
            $pinRaw = $data['pin'];
            if (!is_scalar($pinRaw) || (is_string($pinRaw) && trim($pinRaw) === '')) {
                http_response_code(422);
                echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
                return;
            }
            $pinParsed = filter_var($data['pin'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($pinParsed === null) {
                http_response_code(422);
                echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
                return;
            }
            $pin = $pinParsed;
        }
    }

    $paths = mini_admin_broadcast_paths();
    // Serialize producers on a lock file so the busy check and the two-file
    // handoff below cannot interleave with another miniapp send.
    $lockHandle = @fopen($paths['manual_queue'] . '.lock', 'c');
    if ($lockHandle === false || !@flock($lockHandle, LOCK_EX)) {
        if (is_resource($lockHandle)) {
            @fclose($lockHandle);
        }
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'queue_failed', 'obj' => []]);
        return;
    }

    try {
        // Fail closed: an existing queue we cannot decode, or a pending info
        // file, may still be draining and must never be overwritten.
        if (is_file($paths['manual_queue']) || is_file($paths['manual_info'])) {
            $manualQueue = is_file($paths['manual_queue']) ? json_decode((string) @file_get_contents($paths['manual_queue']), true) : [];
            if (is_file($paths['manual_info']) || !is_array($manualQueue) || count($manualQueue) > 0) {
                http_response_code(409);
                echo json_encode(['status' => false, 'msg' => 'queue_busy', 'obj' => []]);
                return;
            }
        }
        if (is_file($paths['smart_queue']) || is_file($paths['smart_info'])) {
            $smartQueue = is_file($paths['smart_queue']) ? json_decode((string) @file_get_contents($paths['smart_queue']), true) : [];
            if (is_file($paths['smart_info']) || !is_array($smartQueue) || count($smartQueue) > 0) {
                http_response_code(409);
                echo json_encode(['status' => false, 'msg' => 'queue_busy', 'obj' => []]);
                return;
            }
        }

        $rows = mini_admin_broadcast_recipients($pdo, $filters);
        if ($rows === null) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $ids = [];
        foreach ($rows as $row) {
            $uid = (string) ($row['id'] ?? '');
            if ($uid !== '') {
                $ids[] = $uid;
            }
        }
        $queued = count($ids);
        if ($queued === 0) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'no_recipients', 'obj' => []]);
            return;
        }

        $queuePayload = json_encode($rows);
        if ($type !== 'unpinmessage' && strpos($message, '{') !== false) {
            $queuePayload = smart_render_messages_for($ids, $message);
        }
        $info = ['id_admin' => (int) $actorId, 'type' => $type, 'id_message' => 0];
        if ($type !== 'unpinmessage') {
            $info['message'] = $message;
            $info['pingmessage'] = $pin ? 'yes' : 'no';
            $info['btnmessage'] = $button;
        }
        $infoJson = json_encode($info);
        // A failed encode must never reach file_put_contents: false is written
        // as a 0-byte file that still "succeeds" and would be stored as a 200.
        if (!is_string($queuePayload) || $queuePayload === '' || !is_string($infoJson) || $infoJson === '') {
            http_response_code(500);
            echo json_encode(['status' => false, 'msg' => 'queue_failed', 'obj' => []]);
            return;
        }
        $queueTmp = $paths['manual_queue'] . '.tmp';
        $infoTmp = $paths['manual_info'] . '.tmp';
        $queueWritten = @file_put_contents($queueTmp, $queuePayload);
        $infoWritten = @file_put_contents($infoTmp, $infoJson);
        if ($queueWritten !== strlen($queuePayload) || $infoWritten !== strlen($infoJson)) {
            @unlink($queueTmp);
            @unlink($infoTmp);
            http_response_code(500);
            echo json_encode(['status' => false, 'msg' => 'queue_failed', 'obj' => []]);
            return;
        }
        // Commit the queue first: a cron tick that sees rows without info
        // aborts without dequeuing, whereas info without rows sends "done".
        if (!@rename($queueTmp, $paths['manual_queue'])) {
            @unlink($queueTmp);
            @unlink($infoTmp);
            http_response_code(500);
            echo json_encode(['status' => false, 'msg' => 'queue_failed', 'obj' => []]);
            return;
        }
        if (!@rename($infoTmp, $paths['manual_info'])) {
            // Only the queue this attempt just committed is removed.
            @unlink($infoTmp);
            @unlink($paths['manual_queue']);
            http_response_code(500);
            echo json_encode(['status' => false, 'msg' => 'queue_failed', 'obj' => []]);
            return;
        }

        logApiRequest($headers, ['type' => $type, 'audience' => $filters['audience'], 'agent' => $filters['agent'], 'panel' => $filters['panel_code'], 'days' => $filters['days'], 'queued' => $queued, 'actor_id' => $actorId], 'admin_broadcast_send');
        $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['queued' => $queued]]);
        mini_idempotency_store($pdo, $actorId, 'admin_broadcast_send', $idemKey, $responseJson);
        echo $responseJson;
    } finally {
        @flock($lockHandle, LOCK_UN);
        @fclose($lockHandle);
    }
}

/** Stop the shared manual bulk queue; a cancel stops the next tick, not sends already in flight. */
function mini_admin_broadcast_cancel(array $data, string $method): void
{
    global $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $paths = mini_admin_broadcast_paths();
    $cancelled = false;
    if (is_file($paths['manual_queue']) || is_file($paths['manual_info'])) {
        @unlink($paths['manual_queue']);
        @unlink($paths['manual_info']);
        $cancelled = true;
    }
    logApiRequest($headers, ['cancelled' => $cancelled, 'actor_id' => $actorId], 'admin_broadcast_cancel');
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['cancelled' => $cancelled]]);
}

/** Stop the smart-messaging queue; mirrors the bot's smcancel. */
function mini_admin_smart_cancel(array $data, string $method): void
{
    global $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $paths = mini_admin_broadcast_paths();
    $cancelled = false;
    if (is_file($paths['smart_queue']) || is_file($paths['smart_info'])) {
        @unlink($paths['smart_queue']);
        @unlink($paths['smart_info']);
        $cancelled = true;
    }
    logApiRequest($headers, ['cancelled' => $cancelled, 'actor_id' => $actorId], 'admin_smart_cancel');
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['cancelled' => $cancelled]]);
}

/**
 * admin_user_channel_exempt clones confirmchannel- (admin.php:8884-8892):
 * it exempts one user from the forced-join gate by setting
 * user.joinchannel='active'. The bot answers alreadyVerified when the value
 * is already active; the API reports changed=false instead of writing.
 * Monotonic: there is no un-exempt branch (channel_check re-evaluates).
 */
function mini_admin_user_channel_exempt(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_user_channel_exempt', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $targetUserId = mini_scalar_int($data, 'target_user_id', 0);
    if ($targetUserId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $targetId = (string) $targetUserId;

    $stmt = $pdo->prepare('SELECT id, joinchannel FROM user WHERE id = :target_user_id LIMIT 1');
    $stmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
    $stmt->execute();
    $targetRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($targetRow)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $changed = false;
    if ((string) ($targetRow['joinchannel'] ?? '') !== 'active') {
        $stmt = $pdo->prepare("UPDATE user SET joinchannel = 'active' WHERE id = :target_user_id AND (joinchannel IS NULL OR joinchannel <> 'active')");
        $stmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
        $stmt->execute();
        $changed = $stmt->rowCount() === 1;
        if (!$changed) {
            // Race guard: a concurrent writer may have set it active, or the
            // row may have vanished; only a vanished row is a 404.
            $checkStmt = $pdo->prepare('SELECT id FROM user WHERE id = :target_user_id LIMIT 1');
            $checkStmt->bindValue(':target_user_id', $targetId, PDO::PARAM_STR);
            $checkStmt->execute();
            if ($checkStmt->fetchColumn() === false) {
                http_response_code(404);
                echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
                return;
            }
        }
        if ($changed) {
            clearSelectCache('user');
        }
    }
    logApiRequest($headers, ['target_user_id' => $targetId, 'actor_id' => $actorId], 'admin_user_channel_exempt');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['joinchannel' => 'active', 'changed' => $changed]]);
    mini_idempotency_store($pdo, $actorId, 'admin_user_channel_exempt', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * Grouped Active-user counts for the mass-balance read surface.
 * Only Active users are counted (mass balance never touches blocked users);
 * customer = the user has at least one invoice row, mirroring the bot's
 * EXISTS/NOT EXISTS target split (admin.php:2772-2790).
 */
function mini_admin_mass_balance_counts(PDO $pdo): array
{
    $counts = [];
    foreach (['all', 'f', 'n', 'n2'] as $agentKey) {
        $counts[$agentKey] = ['all' => 0, 'customer' => 0, 'notcustomer' => 0];
    }
    $stmt = $pdo->prepare(
        'SELECT t.agent, t.has_invoice, COUNT(*) AS c FROM ('
        . "SELECT u.agent, EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = u.id) AS has_invoice FROM user u WHERE u.User_Status = 'Active'"
        . ') t GROUP BY t.agent, t.has_invoice'
    );
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $agent = (string) ($row['agent'] ?? '');
        $c = (int) ($row['c'] ?? 0);
        $bucket = ((int) ($row['has_invoice'] ?? 0) === 1) ? 'customer' : 'notcustomer';
        $counts['all']['all'] += $c;
        $counts['all'][$bucket] += $c;
        if (array_key_exists($agent, $counts) && $agent !== 'all') {
            $counts[$agent]['all'] += $c;
            $counts[$agent][$bucket] += $c;
        }
    }
    return $counts;
}

/**
 * admin_users_mass_balance_meta exposes the option allow-lists and the
 * previewed Active-user counts for the mass-balance composer. Read-only:
 * no idempotency key, no cache, no writes.
 */
function mini_admin_users_mass_balance_meta(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => [
        'agents' => ['all', 'f', 'n', 'n2'],
        'customer_types' => ['all', 'customer', 'notcustomer'],
        'counts' => mini_admin_mass_balance_counts($pdo),
    ]]);
}

/**
 * Validate the mass-balance composer payload; null maps to 422 invalid.
 * amount is a positive int32 (user.Balance is INT), the selectors are closed
 * allow-lists, and notify is an explicit optional boolean (default false).
 */
function mini_admin_mass_balance_normalize(array $data): ?array
{
    $amount = mini_scalar_int($data, 'amount', 0);
    if ($amount <= 0 || $amount > 2147483647) {
        return null;
    }
    $agent = trim(mini_scalar_str($data, 'agent'));
    if (!in_array($agent, ['all', 'f', 'n', 'n2'], true)) {
        return null;
    }
    $customerType = trim(mini_scalar_str($data, 'customer_type'));
    if (!in_array($customerType, ['all', 'customer', 'notcustomer'], true)) {
        return null;
    }
    $notify = false;
    if (array_key_exists('notify', $data)) {
        $notifyRaw = $data['notify'];
        if (!is_scalar($notifyRaw) || (is_string($notifyRaw) && trim($notifyRaw) === '')) {
            return null;
        }
        $notifyParsed = filter_var($notifyRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($notifyParsed === null) {
            return null;
        }
        $notify = $notifyParsed;
    }
    return ['amount' => $amount, 'agent' => $agent, 'customer_type' => $customerType, 'notify' => $notify];
}

/**
 * One target-condition builder shared by the id select, the overflow count
 * and the balance update: only Active users, optional agent, optional invoice split.
 */
function mini_admin_mass_balance_conditions(string $agent, string $customerType): array
{
    $conditions = ["u.User_Status = 'Active'"];
    $params = [];
    if ($agent !== 'all') {
        $conditions[] = 'u.agent = :agent';
        $params[':agent'] = $agent;
    }
    if ($customerType === 'customer') {
        $conditions[] = 'EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = u.id)';
    } elseif ($customerType === 'notcustomer') {
        $conditions[] = 'NOT EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = u.id)';
    }
    return ['sql' => implode(' AND ', $conditions), 'params' => $params];
}

/**
 * Hand the credited ids to the manual sender (bot parity: gift text in the
 * admin's language). The caller holds the manual-queue lock. Commits
 * queue-then-info via tmp files and returns false on any failure: it must
 * never throw after money moved, so a surprise here is only notified=false.
 */
function mini_admin_mass_balance_queue(array $ids, int $amount, string $actorId): bool
{
    global $textbotlang;
    try {
        $paths = mini_admin_broadcast_paths();
        $message = sprintf((string) ($textbotlang['users']['Balance']['giftFromManagement'] ?? ''), $amount);
        if ($message === '') {
            return false;
        }
        $rows = [];
        foreach ($ids as $id) {
            $rows[] = ['id' => (string) $id];
        }
        $queuePayload = json_encode($rows);
        $info = [
            'id_admin' => (int) $actorId,
            'type' => 'sendmessage',
            'id_message' => 0,
            'message' => $message,
            'pingmessage' => 'no',
            'btnmessage' => 'start',
        ];
        $infoJson = json_encode($info);
        if (!is_string($queuePayload) || $queuePayload === '' || !is_string($infoJson) || $infoJson === '') {
            return false;
        }
        $queueTmp = $paths['manual_queue'] . '.tmp';
        $infoTmp = $paths['manual_info'] . '.tmp';
        $queueWritten = @file_put_contents($queueTmp, $queuePayload);
        $infoWritten = @file_put_contents($infoTmp, $infoJson);
        if ($queueWritten !== strlen($queuePayload) || $infoWritten !== strlen($infoJson)) {
            @unlink($queueTmp);
            @unlink($infoTmp);
            return false;
        }
        // Commit the queue first: a tick that sees rows without info aborts
        // without dequeuing, whereas info without rows sends "done".
        if (!@rename($queueTmp, $paths['manual_queue'])) {
            @unlink($queueTmp);
            @unlink($infoTmp);
            return false;
        }
        if (!@rename($infoTmp, $paths['manual_info'])) {
            @unlink($infoTmp);
            @unlink($paths['manual_queue']);
            return false;
        }
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * admin_users_mass_balance credits every Active target in one transaction:
 * id select FOR UPDATE, overflow pre-check, bulk update, row-count guard.
 * The optional manual-queue handoff runs after commit and never fails the
 * request once money moved (a 500 there would invite a double-credit retry).
 */
function mini_admin_users_mass_balance(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_users_mass_balance', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $filters = mini_admin_mass_balance_normalize($data);
    if ($filters === null) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $amount = $filters['amount'];
    $agent = $filters['agent'];
    $customerType = $filters['customer_type'];
    $notify = $filters['notify'];
    $target = mini_admin_mass_balance_conditions($agent, $customerType);

    $lockHandle = null;
    $notified = false;
    try {
        if ($notify) {
            $paths = mini_admin_broadcast_paths();
            // Serialize producers on the shared lock file (2D2 discipline) so
            // the busy check and the handoff cannot interleave with a send.
            $lockHandle = @fopen($paths['manual_queue'] . '.lock', 'c');
            if ($lockHandle === false || !@flock($lockHandle, LOCK_EX)) {
                http_response_code(500);
                echo json_encode(['status' => false, 'msg' => 'queue_failed', 'obj' => []]);
                return;
            }
            if (is_file($paths['manual_queue']) || is_file($paths['manual_info'])) {
                http_response_code(409);
                echo json_encode(['status' => false, 'msg' => 'queue_busy', 'obj' => []]);
                return;
            }
        }

        $pdo->beginTransaction();
        // FOR UPDATE takes the row locks the later UPDATE needs: the plain
        // SELECT/COUNT are snapshot reads, so without them a concurrent credit
        // could overflow the column or swap target members while keeping
        // count($idList) === $updated. Rows inserted after the lock are still
        // caught by the row-count guard below.
        $stmt = $pdo->prepare('SELECT id FROM user u WHERE ' . $target['sql'] . ' ORDER BY u.id ASC FOR UPDATE');
        foreach ($target['params'] as $paramKey => $paramValue) {
            $stmt->bindValue($paramKey, $paramValue, PDO::PARAM_STR);
        }
        $stmt->execute();
        $ids = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $idList = array_map(static fn ($row) => (string) $row['id'], $ids);
        if ($idList === []) {
            $pdo->rollBack();
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'no_recipients', 'obj' => []]);
            return;
        }

        $maxAfter = 2147483647 - $amount;
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM user u WHERE ' . $target['sql'] . ' AND u.Balance > :max_after');
        foreach ($target['params'] as $paramKey => $paramValue) {
            $stmt->bindValue($paramKey, $paramValue, PDO::PARAM_STR);
        }
        $stmt->bindValue(':max_after', $maxAfter, PDO::PARAM_INT);
        $stmt->execute();
        if ((int) $stmt->fetchColumn() > 0) {
            $pdo->rollBack();
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'overflow', 'obj' => []]);
            return;
        }

        $stmt = $pdo->prepare('UPDATE user u SET Balance = Balance + :amount WHERE ' . $target['sql']);
        $stmt->bindValue(':amount', $amount, PDO::PARAM_INT);
        foreach ($target['params'] as $paramKey => $paramValue) {
            $stmt->bindValue($paramKey, $paramValue, PDO::PARAM_STR);
        }
        $stmt->execute();
        $updated = $stmt->rowCount();
        if ($updated !== count($idList)) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'conflict', 'obj' => []]);
            return;
        }
        $pdo->commit();
        clearSelectCache('user');

        if ($notify) {
            $notified = mini_admin_mass_balance_queue($idList, $amount, $actorId);
        }
        // Post-commit: a logging surprise must never become a 500 after money
        // moved; the generic message never carries the exception or SQL.
        try {
            logApiRequest($headers, ['amount' => $amount, 'agent' => $agent, 'customer_type' => $customerType, 'affected' => $updated, 'notified' => $notified, 'actor_id' => $actorId], 'admin_users_mass_balance');
        } catch (Throwable $e) {
            error_log('admin_users_mass_balance: audit failed');
        }
        $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['affected' => $updated, 'amount' => $amount, 'agent' => $agent, 'customer_type' => $customerType, 'notified' => $notified]]);
        mini_idempotency_store($pdo, $actorId, 'admin_users_mass_balance', $idemKey, $responseJson);
        echo $responseJson;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_users_mass_balance: transaction failed');
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
    } finally {
        if (is_resource($lockHandle)) {
            @flock($lockHandle, LOCK_UN);
            @fclose($lockHandle);
        }
    }
}

/**
 * admin_receipt_delete hard-deletes one pending main-bot receipt
 * (Payment_report row) behind the admin gate. The bot UI offers delete only
 * on waiting rows, so paid rows are refused with 409 settled and every other
 * non-waiting status with 409 conflict (terminal/held rows keep their review
 * history and go through reject/refund). The conditional DELETE re-checks
 * bottype and status so a concurrent settle can never remove a paid receipt;
 * a lost race re-reads and answers 404/409. The Telegram receipt file is not
 * touched: deleting the row only drops the local reference.
 */
function mini_admin_receipt_delete(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_receipt_delete', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $receiptId = trim(mini_scalar_str($data, 'receipt_id'));
    if ($receiptId === '' || preg_match('/^[A-Za-z0-9_]{1,80}$/', $receiptId) !== 1) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT id_order, id_user, price, payment_Status, bottype FROM Payment_report WHERE id_order = :receipt_id LIMIT 1');
    $stmt->bindValue(':receipt_id', $receiptId, PDO::PARAM_STR);
    $stmt->execute();
    $payment = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($payment)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    if (!admin_payment_is_main_bot($payment)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $statusLower = strtolower(trim((string) ($payment['payment_Status'] ?? '')));
    if ($statusLower === 'paid') {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'settled', 'obj' => []]);
        return;
    }
    if ($statusLower !== 'waiting') {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'conflict', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare("DELETE FROM Payment_report WHERE id_order = :receipt_id AND (bottype IS NULL OR bottype = '') AND payment_Status = 'waiting'");
    $stmt->bindValue(':receipt_id', $receiptId, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->rowCount() !== 1) {
        // Race guard: the row was settled, handed to an agent bot or removed
        // between the read and the conditional delete.
        $checkStmt = $pdo->prepare('SELECT payment_Status FROM Payment_report WHERE id_order = :receipt_id LIMIT 1');
        $checkStmt->bindValue(':receipt_id', $receiptId, PDO::PARAM_STR);
        $checkStmt->execute();
        $current = $checkStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($current)) {
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }
        $currentLower = strtolower(trim((string) ($current['payment_Status'] ?? '')));
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => $currentLower === 'paid' ? 'settled' : 'conflict', 'obj' => []]);
        return;
    }
    clearSelectCache('Payment_report');
    logApiRequest($headers, ['receipt_id' => $receiptId, 'amount' => (int) ($payment['price'] ?? 0), 'target_user_id' => (string) ($payment['id_user'] ?? ''), 'status' => $statusLower, 'actor_id' => $actorId, 'result' => 'deleted'], 'admin_receipt_delete');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['receipt_id' => $receiptId, 'deleted' => true]]);
    mini_idempotency_store($pdo, $actorId, 'admin_receipt_delete', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * admin_import_requests folds the bot's importlist/importdetail_ branches
 * (admin.php:11368-11414) into one read: the pending subscription-import
 * review queue, newest first, capped at the bot's 50 rows. The bot reads whole
 * rows; this projects an explicit DTO only. sub_url is included because a URL
 * import can only be reviewed by its URL - it is administrator-gated and is
 * never logged, audited or replayed.
 */
function mini_admin_import_requests(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT id, id_user, username, panel_name, sub_username, sub_url, remaining_traffic, remaining_days, created_at FROM import_request WHERE status = :status ORDER BY id DESC LIMIT 50');
    $stmt->bindValue(':status', 'pending', PDO::PARAM_STR);
    $stmt->execute();
    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = [
            'id' => (int) ($row['id'] ?? 0),
            'user_id' => (string) ($row['id_user'] ?? ''),
            'username' => (string) ($row['username'] ?? ''),
            'panel_name' => (string) ($row['panel_name'] ?? ''),
            'sub_username' => (string) ($row['sub_username'] ?? ''),
            'sub_url' => (string) ($row['sub_url'] ?? ''),
            'remaining_traffic' => (string) ($row['remaining_traffic'] ?? ''),
            'remaining_days' => (string) ($row['remaining_days'] ?? ''),
            'created_at' => (int) ($row['created_at'] ?? 0),
        ];
    }
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['items' => $items, 'count' => count($items)]]);
}

/**
 * admin_import_decide owns the importapprove_/importdeny_ callbacks
 * (admin.php:11356-11367) as one keyed decision. The panel re-check,
 * invoice/service_other creation, status marking and user notification stay in
 * the shared importSubApprove()/importSubDeny() helpers - this handler only
 * validates, locks, delegates, verifies, audits and stores. The row is locked
 * FOR UPDATE so two administrators cannot decide the same request
 * concurrently; the transaction covers the helper's writes.
 */
function mini_admin_import_decide(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_import_decide', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $importId = mini_scalar_int($data, 'import_id', 0);
    $decision = trim(mini_scalar_str($data, 'decision'));
    if ($importId <= 0 || !in_array($decision, ['approve', 'deny'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id, status FROM import_request WHERE id = :import_id LIMIT 1 FOR UPDATE');
        $stmt->bindValue(':import_id', $importId, PDO::PARAM_INT);
        $stmt->execute();
        $importRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($importRow)) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }
        if ((string) ($importRow['status'] ?? '') !== 'pending') {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'conflict', 'obj' => []]);
            return;
        }
        if ($decision === 'approve') {
            importSubApprove($importId, (int) $actorId);
        } else {
            importSubDeny($importId, (int) $actorId);
        }
        $stmt = $pdo->prepare('SELECT status FROM import_request WHERE id = :import_id LIMIT 1');
        $stmt->bindValue(':import_id', $importId, PDO::PARAM_INT);
        $stmt->execute();
        $resultStatus = (string) ($stmt->fetchColumn() ?: '');
        if ($resultStatus !== 'approved' && $resultStatus !== 'denied') {
            throw new RuntimeException('decision left the row undecided');
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_import_decide: decision failed');
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    }

    logApiRequest($headers, ['import_id' => $importId, 'decision' => $decision, 'result_status' => $resultStatus, 'actor_id' => $actorId], 'admin_import_decide');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['import_id' => $importId, 'decision' => $decision, 'status' => $resultStatus]]);
    mini_idempotency_store($pdo, $actorId, 'admin_import_decide', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * admin_manual_configs_list folds the bot's manualsell inventory screens
 * (admin.php:7549-7636, 7809-7842) into one panel-scoped read. The deliverable
 * config text is never returned: the DTO carries record identity and state only.
 */
function mini_admin_manual_configs_list(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    [$page, $limit] = mini_history_pagination($data, 10, 50);
    $offset = ($page - 1) * $limit;
    $panelName = trim(htmlspecialchars_decode(mini_scalar_str($data, 'panel_name'), ENT_QUOTES));
    if (strlen($panelName) > 200) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT name_panel, code_panel, status FROM marzban_panel WHERE type = :type ORDER BY display_order, id');
    $stmt->bindValue(':type', 'Manualsale', PDO::PARAM_STR);
    $stmt->execute();
    $panels = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $panelRow) {
        $panels[] = mini_admin_panel_option($panelRow);
    }

    $items = [];
    $products = [];
    $total = 0;
    $pages = 0;
    if ($panelName !== '') {
        $stmt = $pdo->prepare('SELECT code_panel FROM marzban_panel WHERE name_panel = :panel_name AND type = :type LIMIT 1');
        $stmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
        $stmt->bindValue(':type', 'Manualsale', PDO::PARAM_STR);
        $stmt->execute();
        $panelCode = $stmt->fetchColumn();
        if (!is_string($panelCode) || $panelCode === '') {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }

        $stmt = $pdo->prepare('SELECT COUNT(*) FROM manualsell WHERE codepanel = :codepanel');
        $stmt->bindValue(':codepanel', $panelCode, PDO::PARAM_STR);
        $stmt->execute();
        $total = (int) $stmt->fetchColumn();
        $pages = $total > 0 ? (int) ceil($total / $limit) : 0;

        $stmt = $pdo->prepare('SELECT id, namerecord, codeproduct, username, status FROM manualsell WHERE codepanel = :codepanel ORDER BY id DESC LIMIT :limit OFFSET :offset');
        $stmt->bindValue(':codepanel', $panelCode, PDO::PARAM_STR);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $items[] = [
                'id' => (int) ($row['id'] ?? 0),
                'name' => (string) ($row['namerecord'] ?? ''),
                'product_code' => (string) ($row['codeproduct'] ?? ''),
                'status' => (string) ($row['status'] ?? ''),
                'sold' => trim((string) ($row['username'] ?? '')) !== '' || (string) ($row['status'] ?? '') === 'selled',
            ];
        }

        $stmt = $pdo->prepare("SELECT code_product, name_product FROM product WHERE Location = :panel_name OR Location = '/all' ORDER BY display_order, id");
        $stmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $productRow) {
            $products[] = [
                'code' => (string) ($productRow['code_product'] ?? ''),
                'name' => (string) ($productRow['name_product'] ?? ''),
            ];
        }
    }

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'panels' => $panels,
            'panel_name' => $panelName,
            'items' => $items,
            'products' => $products,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ],
    ]);
}

/**
 * admin_manual_config_add replaces the bot's addConfig wizard
 * (admin.php:7549-7607): one POST carries the panel, the product and the raw
 * config text, and parseConfigs() splits it into named records. Every record
 * becomes one manualsell row inside a transaction. Keyed because the insert
 * has no natural unique constraint and a retried submit must not double stock.
 */
function mini_admin_manual_config_add(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_manual_config_add', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    // POST strings arrive HTML-escaped from the global sanitizer; the panel,
    // product and config text are matched or stored in their raw form.
    $panelName = trim(htmlspecialchars_decode(mini_scalar_str($data, 'panel_name'), ENT_QUOTES));
    $productCode = trim(htmlspecialchars_decode(mini_scalar_str($data, 'product_code'), ENT_QUOTES));
    $configsRaw = htmlspecialchars_decode(mini_scalar_str($data, 'configs'), ENT_QUOTES);
    if ($panelName === '' || strlen($panelName) > 200 || $productCode === '' || strlen($productCode) > 100 || trim($configsRaw) === '' || strlen($configsRaw) > 200000) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $stmt = $pdo->prepare('SELECT code_panel FROM marzban_panel WHERE name_panel = :panel_name AND type = :type LIMIT 1');
    $stmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
    $stmt->bindValue(':type', 'Manualsale', PDO::PARAM_STR);
    $stmt->execute();
    $panelCode = $stmt->fetchColumn();
    if (!is_string($panelCode) || $panelCode === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $stmt = $pdo->prepare("SELECT code_product FROM product WHERE code_product = :code_product AND (Location = :panel_name OR Location = '/all') LIMIT 1");
    $stmt->bindValue(':code_product', $productCode, PDO::PARAM_STR);
    $stmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->fetchColumn() === false) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $parsed = parseConfigs($configsRaw);
    if (!is_array($parsed) || $parsed === [] || count($parsed) > 100) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    foreach ($parsed as $record) {
        $recordName = trim((string) ($record['name'] ?? ''));
        $nameLength = function_exists('mb_strlen') ? mb_strlen($recordName) : strlen($recordName);
        $recordContent = (string) ($record['config'] ?? '');
        if ($recordName === '' || $nameLength > 200 || $recordContent === '' || strlen($recordContent) > 60000) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
    }

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('INSERT INTO manualsell (codepanel, namerecord, contentrecord, status, codeproduct) VALUES (:codepanel, :namerecord, :contentrecord, :status, :codeproduct)');
        $inserted = 0;
        foreach ($parsed as $record) {
            $stmt->bindValue(':codepanel', $panelCode, PDO::PARAM_STR);
            $stmt->bindValue(':namerecord', trim((string) ($record['name'] ?? '')), PDO::PARAM_STR);
            $stmt->bindValue(':contentrecord', (string) ($record['config'] ?? ''), PDO::PARAM_STR);
            $stmt->bindValue(':status', 'active', PDO::PARAM_STR);
            $stmt->bindValue(':codeproduct', $productCode, PDO::PARAM_STR);
            $stmt->execute();
            $inserted++;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_manual_config_add: insert failed');
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    }

    logApiRequest($headers, ['panel_name' => $panelName, 'product_code' => $productCode, 'inserted' => $inserted, 'actor_id' => $actorId], 'admin_manual_config_add');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['inserted' => $inserted]]);
    mini_idempotency_store($pdo, $actorId, 'admin_manual_config_add', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * admin_manual_config_delete owns the bot's getnameremove branch
 * (admin.php:7631-7636) for one record addressed by id. The row is locked
 * FOR UPDATE and a record already attached to a sold service is refused: the
 * Manualsale driver serves that customer's subscription from this row.
 */
function mini_admin_manual_config_delete(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_manual_config_delete', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $configId = mini_scalar_int($data, 'config_id', 0);
    if ($configId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id, username, status FROM manualsell WHERE id = :config_id LIMIT 1 FOR UPDATE');
        $stmt->bindValue(':config_id', $configId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }
        if (trim((string) ($row['username'] ?? '')) !== '' || (string) ($row['status'] ?? '') === 'selled') {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'conflict', 'obj' => []]);
            return;
        }
        $stmt = $pdo->prepare('DELETE FROM manualsell WHERE id = :config_id');
        $stmt->bindValue(':config_id', $configId, PDO::PARAM_INT);
        $stmt->execute();
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_manual_config_delete: delete failed');
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    }

    logApiRequest($headers, ['config_id' => $configId, 'result' => 'deleted', 'actor_id' => $actorId], 'admin_manual_config_delete');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['deleted' => true]]);
    mini_idempotency_store($pdo, $actorId, 'admin_manual_config_delete', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * admin_manual_config_update replaces the bot's editConfig/getcontentedit
 * branches (admin.php:7809-7842) for one record addressed by id: the stored
 * config text is replaced, never returned. Same locked sold guard as delete.
 */
function mini_admin_manual_config_update(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_manual_config_update', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $configId = mini_scalar_int($data, 'config_id', 0);
    $content = htmlspecialchars_decode(mini_scalar_str($data, 'content'), ENT_QUOTES);
    if ($configId <= 0 || trim($content) === '' || strlen($content) > 60000) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id, username, status FROM manualsell WHERE id = :config_id LIMIT 1 FOR UPDATE');
        $stmt->bindValue(':config_id', $configId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }
        if (trim((string) ($row['username'] ?? '')) !== '' || (string) ($row['status'] ?? '') === 'selled') {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'conflict', 'obj' => []]);
            return;
        }
        $stmt = $pdo->prepare('UPDATE manualsell SET contentrecord = :contentrecord WHERE id = :config_id');
        $stmt->bindValue(':contentrecord', $content, PDO::PARAM_STR);
        $stmt->bindValue(':config_id', $configId, PDO::PARAM_INT);
        $stmt->execute();
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_manual_config_update: update failed');
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    }

    logApiRequest($headers, ['config_id' => $configId, 'result' => 'updated', 'actor_id' => $actorId], 'admin_manual_config_update');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['updated' => true]]);
    mini_idempotency_store($pdo, $actorId, 'admin_manual_config_update', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * admin_manual_order_meta feeds the manual-sale form (bot wizard steps
 * admin.php:6548-6603): the administrator enters a target customer id, picks a
 * panel and one of that panel's products, and this read returns the customer
 * summary, both pickers and the exact price with the customer's own discount.
 * Nothing is charged here.
 */
function mini_admin_manual_order_meta(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $targetUserId = mini_scalar_int($data, 'target_user_id', 0);
    $panelName = trim(htmlspecialchars_decode(mini_scalar_str($data, 'panel_name'), ENT_QUOTES));
    $productId = mini_scalar_int($data, 'product_id', 0);
    if (strlen($panelName) > 200) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT name_panel, code_panel, status, type FROM marzban_panel ORDER BY display_order, id');
    $stmt->execute();
    $panels = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $panelRow) {
        $panels[] = [
            'name' => (string) ($panelRow['name_panel'] ?? ''),
            'code' => (string) ($panelRow['code_panel'] ?? ''),
            'status' => (string) ($panelRow['status'] ?? ''),
            'type' => (string) ($panelRow['type'] ?? ''),
        ];
    }

    $user = null;
    $userRow = null;
    if ($targetUserId > 0) {
        $stmt = $pdo->prepare('SELECT id, username, Balance, agent, maxbuyagent, pricediscount FROM user WHERE id = :target_user_id LIMIT 1');
        $stmt->bindValue(':target_user_id', (string) $targetUserId, PDO::PARAM_STR);
        $stmt->execute();
        $userRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($userRow)) {
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }
        $user = [
            'id' => (string) ($userRow['id'] ?? ''),
            'username' => (string) ($userRow['username'] ?? ''),
            'balance' => (int) ($userRow['Balance'] ?? 0),
        ];
    }

    $products = [];
    if ($panelName !== '') {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM marzban_panel WHERE name_panel = :panel_name');
        $stmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
        $stmt->execute();
        if ((int) $stmt->fetchColumn() === 0) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $stmt = $pdo->prepare("SELECT id, code_product, name_product, price_product, Volume_constraint, Service_time FROM product WHERE Location = :panel_name OR Location = '/all' ORDER BY display_order, id");
        $stmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $productRow) {
            $products[] = [
                'id' => (int) ($productRow['id'] ?? 0),
                'code' => (string) ($productRow['code_product'] ?? ''),
                'name' => (string) ($productRow['name_product'] ?? ''),
                'price' => (int) ($productRow['price_product'] ?? 0),
                'volume' => (int) ($productRow['Volume_constraint'] ?? 0),
                'service_time' => (int) ($productRow['Service_time'] ?? 0),
            ];
        }
    }

    $price = null;
    $canPay = null;
    if (is_array($userRow) && $productId > 0 && $panelName !== '') {
        $stmt = $pdo->prepare("SELECT id, code_product, name_product, price_product, Volume_constraint, Service_time FROM product WHERE id = :product_id AND (Location = :panel_name OR Location = '/all') LIMIT 1");
        $stmt->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $stmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
        $stmt->execute();
        $productRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($productRow)) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $price = admin_order_price($userRow, $productRow);
        $minBalance = ((string) ($userRow['agent'] ?? 'f')) === 'n2'
            ? ((int) ($userRow['maxbuyagent'] ?? 0) !== 0 ? -(int) $userRow['maxbuyagent'] : PHP_INT_MIN)
            : 0;
        $canPay = ((int) ($userRow['Balance'] ?? 0) - $price) >= $minBalance;
    }

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'user' => $user,
            'panels' => $panels,
            'panel_name' => $panelName,
            'products' => $products,
            'price' => $price,
            'can_pay' => $canPay,
        ],
    ]);
}

/**
 * admin_manual_order_create collapses the bot's five-step manual-order wizard
 * (admin.php:6548-6733) into one keyed POST. The product owns volume, time and
 * the base price; the price is always recomputed server-side with the
 * customer's own discount, never taken from the client. The wallet charge and
 * the invoice insert share one transaction with the panel call: a panel
 * failure rolls all of them back, so a customer is never charged for a service
 * that was not created. Notifications run after the commit and are
 * best-effort; the idempotent success envelope is stored first.
 */
function mini_admin_manual_order_create(array $data, string $method): void
{
    global $pdo, $headers, $ManagePanel, $setting, $textbotlang, $buyreport;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_manual_order_create', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $targetUserId = mini_scalar_int($data, 'target_user_id', 0);
    $panelName = trim(htmlspecialchars_decode(mini_scalar_str($data, 'panel_name'), ENT_QUOTES));
    $productId = mini_scalar_int($data, 'product_id', 0);
    $username = strtolower(trim(htmlspecialchars_decode(mini_scalar_str($data, 'username'), ENT_QUOTES)));
    $mode = trim(mini_scalar_str($data, 'mode'));
    $expectedPrice = mini_scalar_int($data, 'expected_price', -1);
    $note = trim(htmlspecialchars_decode(mini_scalar_str($data, 'note'), ENT_QUOTES));
    $noteLength = function_exists('mb_strlen') ? mb_strlen($note) : strlen($note);
    if ($targetUserId <= 0 || $panelName === '' || strlen($panelName) > 200 || $productId <= 0
        || !preg_match('/^[a-z0-9_]{3,32}$/', $username)
        || !in_array($mode, ['pay', 'free'], true)
        || $expectedPrice < 0
        || $noteLength > 500) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT id, username, Balance, agent, maxbuyagent, pricediscount FROM user WHERE id = :target_user_id LIMIT 1');
    $stmt->bindValue(':target_user_id', (string) $targetUserId, PDO::PARAM_STR);
    $stmt->execute();
    $owner = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($owner)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT name_panel, code_panel, type, config, sublink, inboundid FROM marzban_panel WHERE name_panel = :panel_name LIMIT 1');
    $stmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
    $stmt->execute();
    $panel = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($panel)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare("SELECT id, code_product, name_product, price_product, Volume_constraint, Service_time FROM product WHERE id = :product_id AND (Location = :panel_name OR Location = '/all') LIMIT 1");
    $stmt->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $stmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
    $stmt->execute();
    $product = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($product)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $productCode = (string) ($product['code_product'] ?? '');

    $stmt = $pdo->prepare('SELECT 1 FROM invoice WHERE BINARY username = :username LIMIT 1');
    $stmt->bindValue(':username', $username, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->fetchColumn() !== false) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'username_exists', 'obj' => []]);
        return;
    }

    $orderPrice = admin_order_price($owner, $product);
    if ($orderPrice !== $expectedPrice) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'price_changed', 'obj' => []]);
        return;
    }

    // Never charge for a panel identity that already exists: an invoice would
    // be attached to a service this sale did not create.
    try {
        $panelUser = $ManagePanel->DataUser($panelName, $username);
    } catch (Throwable $e) {
        error_log('admin_manual_order_create: panel check failed');
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'panel_failed', 'obj' => []]);
        return;
    }
    if (is_array($panelUser) && (string) ($panelUser['status'] ?? '') !== 'Unsuccessful' && trim((string) ($panelUser['username'] ?? '')) !== '') {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'panel_user_exists', 'obj' => []]);
        return;
    }

    $invoiceId = bin2hex(random_bytes(16));
    $charged = 0;
    $balanceAfter = (int) ($owner['Balance'] ?? 0);
    $invoicePrice = 0;
    $lockedOwner = $owner;
    $DataUserOut = null;
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id, username, Balance, agent, maxbuyagent, pricediscount FROM user WHERE id = :target_user_id FOR UPDATE');
        $stmt->bindValue(':target_user_id', (string) $targetUserId, PDO::PARAM_STR);
        $stmt->execute();
        $lockedOwner = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($lockedOwner)) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }
        $balanceBefore = (int) ($lockedOwner['Balance'] ?? 0);
        $orderPrice = admin_order_price($lockedOwner, $product);
        if ($orderPrice !== $expectedPrice) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'price_changed', 'obj' => []]);
            return;
        }
        if ((string) ($panel['type'] ?? '') === 'Manualsale') {
            // The driver picks a random active inventory row and still reports
            // a username when none exists; re-check under the customer lock so
            // a concurrent sale cannot consume the last row unnoticed.
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM manualsell WHERE codepanel = :codepanel AND status = 'active' AND codeproduct = :codeproduct");
            $stmt->bindValue(':codepanel', (string) ($panel['code_panel'] ?? ''), PDO::PARAM_STR);
            $stmt->bindValue(':codeproduct', $productCode, PDO::PARAM_STR);
            $stmt->execute();
            if ((int) $stmt->fetchColumn() === 0) {
                $pdo->rollBack();
                http_response_code(409);
                echo json_encode(['status' => false, 'msg' => 'no_inventory', 'obj' => []]);
                return;
            }
        }
        if ($mode === 'pay' && $orderPrice > 0) {
            if (!deductBalance($lockedOwner, $orderPrice)) {
                $pdo->rollBack();
                http_response_code(422);
                echo json_encode(['status' => false, 'msg' => 'insufficient_balance', 'obj' => []]);
                return;
            }
            $charged = $orderPrice;
            $balanceAfter = $balanceBefore - $charged;
            log_balance_change($targetUserId, -$charged, $balanceBefore, $balanceAfter, 'manual', 'manual order', $actorId, '');
        } else {
            $balanceAfter = $balanceBefore;
        }

        $invoicePrice = $mode === 'pay' ? $orderPrice : 0;
        $notifctions = json_encode(['volume' => false, 'time' => false]);
        $stmt = $pdo->prepare('INSERT INTO invoice (id_user, id_invoice, username, time_sell, Service_location, name_product, price_product, Volume, Service_time, Status, note, notifctions) VALUES (:id_user, :id_invoice, :username, :time_sell, :Service_location, :name_product, :price_product, :Volume, :Service_time, :Status, :note, :notifctions)');
        $stmt->execute([
            ':id_user' => (string) $targetUserId,
            ':id_invoice' => $invoiceId,
            ':username' => $username,
            ':time_sell' => (string) time(),
            ':Service_location' => $panelName,
            ':name_product' => (string) ($product['name_product'] ?? ''),
            ':price_product' => (string) $invoicePrice,
            ':Volume' => (string) ($product['Volume_constraint'] ?? ''),
            ':Service_time' => (string) ($product['Service_time'] ?? ''),
            ':Status' => 'active',
            ':note' => $note !== '' ? $note : null,
            ':notifctions' => $notifctions,
        ]);

        $serviceTime = intval($product['Service_time'] ?? 0);
        $datac = [
            'expire' => $serviceTime === 0 ? 0 : strtotime(date('Y-m-d H:i:s', strtotime('+' . $serviceTime . 'days'))),
            'data_limit' => intval($product['Volume_constraint'] ?? 0) * pow(1024, 3),
            'from_id' => $targetUserId,
            'username' => '',
            'type' => 'add order by admin',
        ];
        try {
            $DataUserOut = $ManagePanel->createUser($panelName, $productCode, $username, $datac);
        } catch (Throwable $e) {
            $pdo->rollBack();
            error_log('admin_manual_order_create: panel create failed');
            http_response_code(502);
            echo json_encode(['status' => false, 'msg' => 'panel_failed', 'obj' => []]);
            return;
        }
        if (!is_array($DataUserOut) || strcasecmp(trim((string) ($DataUserOut['username'] ?? '')), $username) !== 0) {
            $pdo->rollBack();
            error_log('admin_manual_order_create: panel identity mismatch');
            http_response_code(502);
            echo json_encode(['status' => false, 'msg' => 'panel_failed', 'obj' => []]);
            return;
        }
        if ((string) ($panel['type'] ?? '') === 'Manualsale') {
            // A concurrent sale can still consume the last row between the
            // check above and the driver claim: confirm the row this order
            // depends on was actually marked sold for this identity.
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM manualsell WHERE codepanel = :codepanel AND codeproduct = :codeproduct AND username = :username AND status = 'selled'");
            $stmt->bindValue(':codepanel', (string) ($panel['code_panel'] ?? ''), PDO::PARAM_STR);
            $stmt->bindValue(':codeproduct', $productCode, PDO::PARAM_STR);
            $stmt->bindValue(':username', $username, PDO::PARAM_STR);
            $stmt->execute();
            if ((int) $stmt->fetchColumn() === 0) {
                $pdo->rollBack();
                error_log('admin_manual_order_create: inventory not consumed');
                http_response_code(409);
                echo json_encode(['status' => false, 'msg' => 'no_inventory', 'obj' => []]);
                return;
            }
        }
        if (in_array((string) ($panel['type'] ?? ''), ['Manualsale', 'ibsng', 'mikrotik'], true)) {
            $stmt = $pdo->prepare('UPDATE invoice SET user_info = :user_info WHERE id_invoice = :id_invoice');
            $stmt->bindValue(':user_info', (string) ($DataUserOut['subscription_url'] ?? ''), PDO::PARAM_STR);
            $stmt->bindValue(':id_invoice', $invoiceId, PDO::PARAM_STR);
            $stmt->execute();
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_manual_order_create: order failed');
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    }

    // Best-effort like the per-request audit: a failed supplemental log must
    // never skip the replay store below a committed order.
    try {
        logApiRequest($headers, [
            'target_user_id' => (string) $targetUserId,
            'panel_name' => $panelName,
            'product_code' => $productCode,
            'mode' => $mode,
            'charged' => $charged,
            'actor_id' => $actorId,
        ], 'admin_manual_order_create');
    } catch (Throwable $e) {
        error_log('admin_manual_order_create: audit failed');
    }

    $responseJson = json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'username' => (string) $DataUserOut['username'],
            'mode' => $mode,
            'price' => $orderPrice,
            'charged' => $charged,
            'balance_after' => $balanceAfter,
        ],
    ]);
    mini_idempotency_store($pdo, $actorId, 'admin_manual_order_create', $idemKey, $responseJson);

    // The order is committed: notification failures are logged, never turned
    // into an error the administrator would retry.
    try {
        $Shoppinginfo = json_encode([
            'inline_keyboard' => [
                [['text' => $textbotlang['users']['help']['btninlinebuy'], 'callback_data' => 'helpbtn']],
            ],
        ]);
        $outputConfigLink = (string) ($panel['sublink'] ?? '') === 'onsublink' ? (string) ($DataUserOut['subscription_url'] ?? '') : '';
        $config = '';
        if ((string) ($panel['config'] ?? '') === 'onconfig' && is_array($DataUserOut['configs'] ?? null)) {
            foreach ($DataUserOut['configs'] as $link) {
                $config .= "\n" . $link;
            }
        }
        $afterPay = (string) ($textbotlang['textbot']['afterPay'] ?? '');
        if ((string) ($panel['type'] ?? '') === 'Manualsale') {
            $afterPay = (string) ($textbotlang['textbot']['manual'] ?? $afterPay);
        }
        if ((string) ($panel['type'] ?? '') === 'WGDashboard') {
            $afterPay = (string) ($textbotlang['textbot']['wgDashboard'] ?? $afterPay);
        }
        if (in_array((string) ($panel['type'] ?? ''), ['ibsng', 'mikrotik'], true)) {
            $afterPay = (string) ($textbotlang['textbot']['afterPayIbsng'] ?? $afterPay);
        }
        $displayTime = intval($product['Service_time'] ?? 0) === 0 ? ($textbotlang['users']['status']['unlimited'] ?? '') : (string) ($product['Service_time'] ?? '');
        $displayVolume = intval($product['Volume_constraint'] ?? 0) === 0 ? ($textbotlang['users']['status']['unlimited'] ?? '') : (string) ($product['Volume_constraint'] ?? '');
        $caption = str_replace('{username}', '<code>' . (string) $DataUserOut['username'] . '</code>', $afterPay);
        $caption = str_replace('{name_service}', htmlspecialchars((string) ($product['name_product'] ?? ''), ENT_QUOTES), $caption);
        $caption = str_replace('{location}', htmlspecialchars($panelName, ENT_QUOTES), $caption);
        $caption = str_replace('{day}', $displayTime, $caption);
        $caption = str_replace('{volume}', $displayVolume, $caption);
        $caption = str_replace('{config}', '<code>' . htmlspecialchars($outputConfigLink, ENT_QUOTES) . '</code>', $caption);
        $caption = str_replace('{links}', htmlspecialchars($config, ENT_QUOTES), $caption);
        $caption = str_replace('{links2}', htmlspecialchars($outputConfigLink, ENT_QUOTES), $caption);
        if (in_array((string) ($panel['type'] ?? ''), ['Manualsale', 'ibsng', 'mikrotik'], true)) {
            $caption = str_replace('{password}', htmlspecialchars((string) ($DataUserOut['subscription_url'] ?? ''), ENT_QUOTES), $caption);
        }
        $gigabytesLabel = (string) ($textbotlang['Admin']['unit']['gigabytes'] ?? '');
        if (intval($product['Volume_constraint'] ?? 0) === 0 && $gigabytesLabel !== '') {
            $caption = str_replace($gigabytesLabel, '', $caption);
        }
        sendMessageService($panel, $DataUserOut['configs'] ?? null, $outputConfigLink, (string) $DataUserOut['username'], $Shoppinginfo, $caption, $invoiceId, $targetUserId, __DIR__ . '/../images.jpg', wireguard: $DataUserOut['wireguard'] ?? []);

        $ownerName = !empty($lockedOwner['username']) && $lockedOwner['username'] != 'none' ? '@' . htmlspecialchars((string) $lockedOwner['username']) : '';
        $reportText = sprintf(
            $textbotlang['Admin']['addorder']['orderReport'],
            $mode === 'pay' ? $textbotlang['Admin']['addorder']['orderModePaid'] : $textbotlang['Admin']['addorder']['orderModeFree'],
            $targetUserId,
            $ownerName,
            htmlspecialchars($username),
            htmlspecialchars($panelName),
            htmlspecialchars((string) ($product['name_product'] ?? '')),
            number_format($invoicePrice),
            $actorId
        );
        sendReport($reportText, $setting['Channel_Report'], $buyreport);
    } catch (Throwable $e) {
        error_log('admin_manual_order_create: notification failed');
    }

    echo $responseJson;
}

/**
 * Phase 2D5 account transfer: frozen literal allow-list of the user-owned
 * reference tables moved by the merge. Only these table/column pairs are ever
 * used as SQL identifiers; every request value is a bound parameter.
 */
function mini_admin_transfer_refs(): array
{
    return [
        'payment_report' => ['Payment_report', 'id_user'],
        'invoice' => ['invoice', 'id_user'],
        'support_message' => ['support_message', 'iduser'],
        'service_other' => ['service_other', 'id_user'],
        'giftcode_consumed' => ['Giftcodeconsumed', 'id_user'],
        'cancel_service' => ['cancel_service', 'id_user'],
        'import_request' => ['import_request', 'id_user'],
        'wheel_list' => ['wheel_list', 'id_user'],
        'balance_log' => ['BalanceLog', 'id_user'],
    ];
}

function mini_admin_transfer_special_refs(): array
{
    return [
        'botsaz' => ['botsaz', 'id_user'],
        'message_rule_sent' => ['message_rule_sent', 'id_user'],
        'user_action_stats' => ['user_action_stats', 'id_user'],
        'reagent_report' => ['reagent_report', 'user_id'],
    ];
}

function mini_admin_transfer_count(PDO $pdo, string $key, string $userId): int
{
    $refs = mini_admin_transfer_refs() + mini_admin_transfer_special_refs();
    if (!isset($refs[$key])) {
        return 0;
    }
    [$table, $column] = $refs[$key];
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE `{$column}` = :user_id");
    $stmt->bindValue(':user_id', $userId, PDO::PARAM_STR);
    $stmt->execute();
    return (int) $stmt->fetchColumn();
}

function mini_admin_transfer_move(PDO $pdo, string $key, string $fromId, string $toId): int
{
    $refs = mini_admin_transfer_refs();
    if (!isset($refs[$key])) {
        return 0;
    }
    [$table, $column] = $refs[$key];
    $stmt = $pdo->prepare("UPDATE `{$table}` SET `{$column}` = :to_id WHERE `{$column}` = :from_id");
    $stmt->bindValue(':to_id', $toId, PDO::PARAM_STR);
    $stmt->bindValue(':from_id', $fromId, PDO::PARAM_STR);
    $stmt->execute();
    return $stmt->rowCount();
}

function mini_admin_transfer_account_dto(PDO $pdo, array $row): array
{
    $userId = (string) ($row['id'] ?? '');

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM invoice WHERE id_user = :id');
    $stmt->bindValue(':id', $userId, PDO::PARAM_STR);
    $stmt->execute();
    $invoices = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM invoice WHERE id_user = :id AND Status = 'active'");
    $stmt->bindValue(':id', $userId, PDO::PARAM_STR);
    $stmt->execute();
    $activeInvoices = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare('SELECT DISTINCT Service_location FROM invoice WHERE id_user = :id AND Service_location IS NOT NULL ORDER BY Service_location LIMIT 50');
    $stmt->bindValue(':id', $userId, PDO::PARAM_STR);
    $stmt->execute();
    $panels = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $panel) {
        $panels[] = (string) $panel;
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM botsaz WHERE id_user = :id');
    $stmt->bindValue(':id', $userId, PDO::PARAM_STR);
    $stmt->execute();
    $botsaz = (int) $stmt->fetchColumn();

    return [
        'id' => $userId,
        'username' => (string) ($row['username'] ?? ''),
        'balance' => (int) ($row['Balance'] ?? 0),
        'agent' => (string) ($row['agent'] ?? ''),
        'user_status' => (string) ($row['User_Status'] ?? ''),
        'register' => (int) ($row['register'] ?? 0),
        'affiliatescount' => (int) ($row['affiliatescount'] ?? 0),
        'invoices' => $invoices,
        'active_invoices' => $activeInvoices,
        'panels' => $panels,
        'botsaz' => $botsaz > 0,
    ];
}

function mini_admin_transfer_plan_hash(array $fromRow, array $toRow, array $counts): string
{
    $pick = static function (array $row): array {
        return [
            (string) ($row['id'] ?? ''),
            (int) ($row['Balance'] ?? 0),
            (string) ($row['agent'] ?? ''),
            (int) ($row['affiliatescount'] ?? 0),
            (string) ($row['checkstatus'] ?? ''),
            (string) ($row['pricediscount'] ?? ''),
            (string) ($row['maxbuyagent'] ?? ''),
            (string) ($row['User_Status'] ?? ''),
        ];
    };
    return hash('sha256', json_encode([
        'v' => '2d5-v1',
        'from' => $pick($fromRow),
        'to' => $pick($toRow),
        'counts' => $counts,
    ]));
}

function mini_admin_transfer_blockers(PDO $pdo, array $fromRow, array $toRow, array $counts): array
{
    $fromId = (string) ($fromRow['id'] ?? '');
    $toId = (string) ($toRow['id'] ?? '');
    $blockers = [];

    if ($fromId === $toId) {
        $blockers[] = 'same_user';
    }
    if (!in_array((string) ($fromRow['agent'] ?? ''), ['f', ''], true)) {
        $blockers[] = 'source_agent';
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM user WHERE affiliates = :from_id');
    $stmt->bindValue(':from_id', $fromId, PDO::PARAM_STR);
    $stmt->execute();
    $referralChildren = (int) $stmt->fetchColumn();
    if ((int) ($fromRow['affiliatescount'] ?? 0) > 0 || $referralChildren > 0) {
        $blockers[] = 'source_referrals';
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM admin WHERE id_admin IN (:from_id, :to_id)');
    $stmt->bindValue(':from_id', $fromId, PDO::PARAM_STR);
    $stmt->bindValue(':to_id', $toId, PDO::PARAM_STR);
    $stmt->execute();
    if ((int) $stmt->fetchColumn() > 0) {
        $blockers[] = 'admin_account';
    }

    if (!in_array((string) ($fromRow['checkstatus'] ?? ''), ['0', ''], true)) {
        $blockers[] = 'source_busy';
    }
    if (!in_array((string) ($toRow['checkstatus'] ?? ''), ['0', ''], true)) {
        $blockers[] = 'target_busy';
    }
    if ((int) ($counts['botsaz']['from'] ?? 0) > 0 && (int) ($counts['botsaz']['to'] ?? 0) > 0) {
        $blockers[] = 'botsaz_conflict';
    }
    if ((int) ($counts['reagent_report']['from'] ?? 0) > 0 && (int) ($counts['reagent_report']['to'] ?? 0) > 0) {
        $blockers[] = 'reagent_conflict';
    }
    if (strlen($toId) > 100) {
        $blockers[] = 'target_id_too_long';
    }
    if (strlen($toId) > 19 || (strlen($toId) === 19 && strcmp($toId, '9223372036854775807') > 0)) {
        $blockers[] = 'target_id_exceeds_bigint';
    }
    $balanceSum = (int) ($fromRow['Balance'] ?? 0) + (int) ($toRow['Balance'] ?? 0);
    if ($balanceSum < -2147483648 || $balanceSum > 2147483647) {
        $blockers[] = 'balance_overflow';
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM Requestagent WHERE id = :from_id');
    $stmt->bindValue(':from_id', $fromId, PDO::PARAM_STR);
    $stmt->execute();
    $requestAgent = (int) $stmt->fetchColumn();
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM agent_login_codes WHERE user_id = :from_id');
    $stmt->bindValue(':from_id', $fromId, PDO::PARAM_STR);
    $stmt->execute();
    $loginCodes = (int) $stmt->fetchColumn();
    if ($requestAgent > 0 || $loginCodes > 0) {
        $blockers[] = 'source_reserved';
    }

    return $blockers;
}

function mini_admin_transfer_warnings(PDO $pdo, array $fromRow, array $toRow, array $counts): array
{
    $fromId = (string) ($fromRow['id'] ?? '');
    $toId = (string) ($toRow['id'] ?? '');
    $warnings = [];

    if ((int) ($fromRow['Balance'] ?? 0) !== 0) {
        $warnings[] = 'source_balance_nonzero';
    }
    if ((string) ($fromRow['User_Status'] ?? '') === 'block') {
        $warnings[] = 'source_blocked';
    }
    if ((string) ($toRow['User_Status'] ?? '') === 'block') {
        $warnings[] = 'target_blocked';
    }
    if ((string) ($fromRow['pricediscount'] ?? '') !== (string) ($toRow['pricediscount'] ?? '')
        || (string) ($fromRow['maxbuyagent'] ?? '') !== (string) ($toRow['maxbuyagent'] ?? '')) {
        $warnings[] = 'profile_discarded';
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM invoice a JOIN invoice b ON a.Service_location = b.Service_location AND a.username = b.username WHERE a.id_user = :from_id AND b.id_user = :to_id');
    $stmt->bindValue(':from_id', $fromId, PDO::PARAM_STR);
    $stmt->bindValue(':to_id', $toId, PDO::PARAM_STR);
    $stmt->execute();
    if ((int) $stmt->fetchColumn() > 0) {
        $warnings[] = 'shared_panel_username';
    }
    if ((int) ($counts['botsaz']['from'] ?? 0) > 0 && (int) ($counts['botsaz']['to'] ?? 0) === 0) {
        $warnings[] = 'botsaz_moved';
    }

    return $warnings;
}

function mini_admin_transfer_state(PDO $pdo, string $fromId, string $toId): ?array
{
    $stmt = $pdo->prepare('SELECT id, username, Balance, agent, User_Status, register, affiliatescount, checkstatus, pricediscount, maxbuyagent FROM user WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $fromId, PDO::PARAM_STR);
    $stmt->execute();
    $fromRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($fromRow)) {
        return null;
    }

    $stmt = $pdo->prepare('SELECT id, username, Balance, agent, User_Status, register, affiliatescount, checkstatus, pricediscount, maxbuyagent FROM user WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $toId, PDO::PARAM_STR);
    $stmt->execute();
    $toRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($toRow)) {
        return null;
    }

    $counts = [];
    foreach (array_keys(mini_admin_transfer_refs() + mini_admin_transfer_special_refs()) as $key) {
        $counts[$key] = [
            'from' => mini_admin_transfer_count($pdo, (string) $key, $fromId),
            'to' => mini_admin_transfer_count($pdo, (string) $key, $toId),
        ];
    }
    $blockers = mini_admin_transfer_blockers($pdo, $fromRow, $toRow, $counts);
    $warnings = mini_admin_transfer_warnings($pdo, $fromRow, $toRow, $counts);

    return [
        'from_row' => $fromRow,
        'to_row' => $toRow,
        'from' => mini_admin_transfer_account_dto($pdo, $fromRow),
        'to' => mini_admin_transfer_account_dto($pdo, $toRow),
        'counts' => $counts,
        'blockers' => $blockers,
        'warnings' => $warnings,
        'plan' => mini_admin_transfer_plan_hash($fromRow, $toRow, $counts),
    ];
}

function mini_admin_user_transfer_preview(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $fromId = trim(mini_scalar_str($data, 'from_user_id'));
    $toId = trim(mini_scalar_str($data, 'to_user_id'));
    if (!preg_match('/^[1-9]\d{0,99}$/', $fromId) || !preg_match('/^[1-9]\d{0,99}$/', $toId)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $state = mini_admin_transfer_state($pdo, $fromId, $toId);
    if ($state === null) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'from' => $state['from'],
            'to' => $state['to'],
            'counts' => $state['counts'],
            'blockers' => $state['blockers'],
            'warnings' => $state['warnings'],
            'plan' => $state['plan'],
            'can_transfer' => $state['blockers'] === [],
        ],
    ]);
}

/**
 * Phase 2D5 account transfer write: absorb the source account into the target.
 * The destructive merge runs in one transaction: both user rows are locked in
 * sorted id order (deadlock-free), the plan token and blockers are re-derived
 * under the locks, the reference matrix is moved/merged, the conserved source
 * balance is credited to the target with a BalanceLog row, and the source row
 * is deleted last. The response is built before commit and only stored and
 * echoed after the commit succeeds.
 */
function mini_admin_user_transfer(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_user_transfer', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $fromId = trim(mini_scalar_str($data, 'from_user_id'));
    $toId = trim(mini_scalar_str($data, 'to_user_id'));
    $confirmId = trim(mini_scalar_str($data, 'confirm_user_id'));
    $expectedPlan = trim(mini_scalar_str($data, 'expected_plan'));
    if (!preg_match('/^[1-9]\d{0,99}$/', $fromId)
        || !preg_match('/^[1-9]\d{0,99}$/', $toId)
        || $confirmId !== $fromId
        || !preg_match('/^[a-f0-9]{64}$/', $expectedPlan)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $state = mini_admin_transfer_state($pdo, $fromId, $toId);
    if ($state === null) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    if ($state['blockers'] !== []) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'transfer_blocked', 'obj' => []]);
        return;
    }
    if (!hash_equals($state['plan'], $expectedPlan)) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'state_changed', 'obj' => []]);
        return;
    }

    $lockIds = [$fromId, $toId];
    sort($lockIds, SORT_STRING);
    $pdo->beginTransaction();
    try {
        foreach ($lockIds as $lockId) {
            $stmt = $pdo->prepare('SELECT id FROM user WHERE id = :id FOR UPDATE');
            $stmt->bindValue(':id', $lockId, PDO::PARAM_STR);
            $stmt->execute();
            if ($stmt->fetchColumn() === false) {
                $pdo->rollBack();
                http_response_code(404);
                echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
                return;
            }
        }
        $locked = mini_admin_transfer_state($pdo, $fromId, $toId);
        if ($locked === null) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }
        if ($locked['blockers'] !== []) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'transfer_blocked', 'obj' => []]);
            return;
        }
        if (!hash_equals($locked['plan'], $expectedPlan)) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'state_changed', 'obj' => []]);
            return;
        }

        $balanceMoved = (int) ($locked['from_row']['Balance'] ?? 0);
        $toBefore = (int) ($locked['to_row']['Balance'] ?? 0);
        $balanceAfter = $toBefore + $balanceMoved;
        // Per-table Moved record: every frozen key starts at zero and is set
        // from the actual operation result; balance_log is filled by the
        // generic move above, so the new merge entry is never counted.
        $moved = array_fill_keys(array_keys(mini_admin_transfer_refs() + mini_admin_transfer_special_refs()), 0);

        foreach (array_keys(mini_admin_transfer_refs()) as $refKey) {
            $moved[$refKey] = mini_admin_transfer_move($pdo, (string) $refKey, $fromId, $toId);
        }

        // botsaz holds one panel identity per user; the botsaz_conflict blocker
        // guarantees the target has none, so a plain reassignment is exact.
        $stmt = $pdo->prepare('UPDATE botsaz SET id_user = :to_id WHERE id_user = :from_id');
        $stmt->bindValue(':to_id', $toId, PDO::PARAM_STR);
        $stmt->bindValue(':from_id', $fromId, PDO::PARAM_STR);
        $stmt->execute();
        $moved['botsaz'] = $stmt->rowCount();

        // message_rule_sent is keyed by (rule_id, id_user): insert-ignore keeps
        // an existing target row, then the remaining source rows are dropped.
        $stmt = $pdo->prepare('INSERT IGNORE INTO message_rule_sent (rule_id, id_user, sent_at) SELECT rule_id, :to_id, sent_at FROM message_rule_sent WHERE id_user = :from_id');
        $stmt->bindValue(':to_id', $toId, PDO::PARAM_STR);
        $stmt->bindValue(':from_id', $fromId, PDO::PARAM_STR);
        $stmt->execute();

        $stmt = $pdo->prepare('DELETE FROM message_rule_sent WHERE id_user = :from_id');
        $stmt->bindValue(':from_id', $fromId, PDO::PARAM_STR);
        $stmt->execute();
        $moved['message_rule_sent'] = $stmt->rowCount();

        // user_action_stats is keyed by (id_user, kind, value): merge counters
        // and keep the target's non-empty label and non-null last_used.
        $stmt = $pdo->prepare("INSERT INTO user_action_stats (id_user, kind, value, label, counter, last_used) SELECT :to_id, kind, value, label, counter, last_used FROM user_action_stats WHERE id_user = :from_id ON DUPLICATE KEY UPDATE counter = user_action_stats.counter + VALUES(counter), label = COALESCE(NULLIF(user_action_stats.label, ''), VALUES(label)), last_used = COALESCE(user_action_stats.last_used, VALUES(last_used))");
        $stmt->bindValue(':to_id', $toId, PDO::PARAM_STR);
        $stmt->bindValue(':from_id', $fromId, PDO::PARAM_STR);
        $stmt->execute();

        $stmt = $pdo->prepare('DELETE FROM user_action_stats WHERE id_user = :from_id');
        $stmt->bindValue(':from_id', $fromId, PDO::PARAM_STR);
        $stmt->execute();
        $moved['user_action_stats'] = $stmt->rowCount();

        // reagent_report.user_id is BIGINT: bind an int inside the signed
        // 64-bit range so MySQL never compares through a lossy double. An id
        // beyond BIGINT cannot own a row, so no move is needed for it.
        if (strlen($fromId) <= 18 || (strlen($fromId) === 19 && strcmp($fromId, '9223372036854775807') <= 0)) {
            $stmt = $pdo->prepare('UPDATE reagent_report SET user_id = :to_id WHERE user_id = :from_id');
            $stmt->bindValue(':to_id', (int) $toId, PDO::PARAM_INT);
            $stmt->bindValue(':from_id', (int) $fromId, PDO::PARAM_INT);
            $stmt->execute();
            $moved['reagent_report'] = $stmt->rowCount();
        }

        $stmt = $pdo->prepare('UPDATE user SET Balance = :balance WHERE id = :to_id');
        $stmt->bindValue(':balance', $balanceAfter, PDO::PARAM_INT);
        $stmt->bindValue(':to_id', $toId, PDO::PARAM_STR);
        $stmt->execute();

        if ($balanceMoved !== 0) {
            log_balance_change($toId, $balanceMoved, $toBefore, $balanceAfter, 'transfer', 'account transfer from ' . $fromId, $actorId, strlen($fromId) <= 80 ? $fromId : '');
        }

        // Delete the absorbed source row last: losing it to a concurrent
        // writer must abort the whole merge, never commit a partial move.
        $stmt = $pdo->prepare('DELETE FROM user WHERE id = :from_id');
        $stmt->bindValue(':from_id', $fromId, PDO::PARAM_STR);
        $stmt->execute();
        $sourceDeleted = $stmt->rowCount() === 1;
        if (!$sourceDeleted) {
            throw new RuntimeException('source row was not deleted');
        }

        $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => [
            'from_user_id' => $fromId, 'to_user_id' => $toId,
            'balance_moved' => $balanceMoved, 'balance_after' => $balanceAfter, 'moved' => $moved,
        ]]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_user_transfer: transfer failed');
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    }

    clearSelectCache('user');
    logApiRequest($headers, ['from_user_id' => $fromId, 'to_user_id' => $toId, 'balance_moved' => $balanceMoved, 'moved_rows' => array_sum($moved), 'actor_id' => $actorId], 'admin_user_transfer');
    mini_idempotency_store($pdo, $actorId, 'admin_user_transfer', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * Non-secret panel row allow-list for the admin panels tab. Credential
 * columns are never read or returned; the username method is normalized to
 * its canonical key exactly as username generation reads it.
 */
function mini_admin_panel_dto(array $row): array
{
    return [
        'id' => (int) ($row['id'] ?? 0),
        'name' => (string) ($row['name_panel'] ?? ''),
        'code' => (string) ($row['code_panel'] ?? ''),
        'type' => (string) ($row['type'] ?? ''),
        'agent' => (string) ($row['agent'] ?? ''),
        'status' => (string) ($row['status'] ?? ''),
        'method_username' => usernameMethodKey((string) ($row['MethodUsername'] ?? '')),
        'namecustom' => (string) ($row['namecustom'] ?? ''),
    ];
}

/** Methods whose bot wizard asks for a namecustom prefix (admin.php:3057-3067). */
function mini_admin_username_needs_namecustom(string $method): bool
{
    return in_array($method, ['customTextRandom', 'customTextSequential', 'agentCustomTextSequential', 'usernameSequential'], true);
}

function mini_admin_panels_list(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT id, name_panel, code_panel, type, agent, status, MethodUsername, namecustom FROM marzban_panel ORDER BY display_order, id');
    $stmt->execute();
    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = mini_admin_panel_dto($row);
    }
    $methods = usernameMethodKeys();
    $namecustomMethods = array_values(array_filter($methods, 'mini_admin_username_needs_namecustom'));

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => ['items' => $items, 'methods' => $methods, 'namecustom_methods' => $namecustomMethods, 'panel_types' => PanelRegistry::types()],
    ]);
}

/**
 * Set one panel's username generation method and optional namecustom prefix
 * (admin.php:3046-3078). This is a pure marzban_panel settings write: no
 * panel driver call, no Telegram call, no transaction and no idempotency key
 * (the per-admin request lock serializes mutations, and the write converges).
 */
function mini_admin_panel_username_method_set(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $panelName = trim(htmlspecialchars_decode(mini_scalar_str($data, 'panel_name'), ENT_QUOTES));
    $methodKey = trim(mini_scalar_str($data, 'method_username'));
    $namecustom = trim(mini_scalar_str($data, 'namecustom'));
    if ($panelName === '' || strlen($panelName) > 200 || !in_array($methodKey, usernameMethodKeys(), true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    if ($namecustom !== '' && preg_match('/^\w{3,32}$/', $namecustom) !== 1) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    if ($namecustom === '' && mini_admin_username_needs_namecustom($methodKey)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT name_panel FROM marzban_panel WHERE name_panel = :panel_name LIMIT 1');
    $stmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->fetchColumn() === false) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    if ($namecustom !== '') {
        $stmt = $pdo->prepare('UPDATE marzban_panel SET MethodUsername = :method, namecustom = :namecustom WHERE name_panel = :panel_name');
        $stmt->bindValue(':namecustom', $namecustom, PDO::PARAM_STR);
    } else {
        $stmt = $pdo->prepare('UPDATE marzban_panel SET MethodUsername = :method WHERE name_panel = :panel_name');
    }
    $stmt->bindValue(':method', $methodKey, PDO::PARAM_STR);
    $stmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->rowCount() !== 1) {
        $stmt = $pdo->prepare('SELECT name_panel FROM marzban_panel WHERE name_panel = :panel_name LIMIT 1');
        $stmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
        $stmt->execute();
        if ($stmt->fetchColumn() === false) {
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }
    }

    clearSelectCache('marzban_panel');
    $stmt = $pdo->prepare('SELECT id, name_panel, code_panel, type, agent, status, MethodUsername, namecustom FROM marzban_panel WHERE name_panel = :panel_name LIMIT 1');
    $stmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    logApiRequest($headers, ['panel_name' => $panelName, 'method_username' => $methodKey, 'namecustom_set' => $namecustom !== '', 'actor_id' => $actorId], 'admin_panel_username_method_set');
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => mini_admin_panel_dto($row)]);
}

/** Public sales-bot fields for one representative: never the token or webhook secret. */
function mini_admin_agent_bot_public(PDO $pdo, string $agentId): array
{
    $stmt = $pdo->prepare("SELECT username, (webhook_secret <> '') AS webhook_configured FROM botsaz WHERE id_user = :agent_id ORDER BY id ASC LIMIT 1");
    $stmt->bindValue(':agent_id', $agentId, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return [
        'exists' => is_array($row),
        'username' => is_array($row) ? (string) ($row['username'] ?? '') : '',
        'webhook_configured' => is_array($row) && (int) ($row['webhook_configured'] ?? 0) === 1,
    ];
}

/** M13 allow-list for one representative row; the bot array comes from the public helper. */
function mini_admin_agent_summary(array $row, array $bot): array
{
    $referrer = trim((string) ($row['affiliates'] ?? ''));
    return [
        'user_id' => (string) ($row['id'] ?? ''),
        'username' => (string) ($row['username'] ?? ''),
        'role' => (string) ($row['agent'] ?? ''),
        'user_status' => (string) ($row['User_Status'] ?? ''),
        'balance' => (int) ($row['Balance'] ?? 0),
        'discount' => (int) ($row['pricediscount'] ?? 0),
        'credit_cap' => (int) ($row['maxbuyagent'] ?? 0),
        'expire' => ($row['expire'] ?? null) === null ? null : (int) $row['expire'],
        'register' => (int) ($row['register'] ?? 0),
        'namecustom' => (string) ($row['namecustom'] ?? ''),
        'bot' => $bot,
        'affiliates' => [
            'referrer_id' => ($referrer === '' || $referrer === '0') ? null : $referrer,
            'count' => (int) ($row['affiliatescount'] ?? 0),
        ],
    ];
}

/** Sales aggregate for one representative's bot: orders, distinct customers and paid volume. */
function mini_admin_agent_sales_stats(PDO $pdo, string $agentId): array
{
    $stmt = $pdo->prepare("SELECT COUNT(*) AS orders, COUNT(DISTINCT i.id_user) AS customers, COALESCE(SUM(CAST(NULLIF(i.price_product, '') AS SIGNED)), 0) AS paid_sum FROM invoice i JOIN botsaz b ON i.bottype = b.bot_token WHERE b.id_user = :agent_id");
    $stmt->bindValue(':agent_id', $agentId, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $stats = ['customers' => 0, 'orders' => 0, 'paid_sum' => 0];
    if (is_array($row)) {
        $stats['customers'] = (int) ($row['customers'] ?? 0);
        $stats['orders'] = (int) ($row['orders'] ?? 0);
        $stats['paid_sum'] = (int) ($row['paid_sum'] ?? 0);
    }
    return $stats;
}

/** Admin detail DTO for one representative: the summary plus limits, bot settings, queue, codes and sales. */
function mini_admin_agent_detail_dto(PDO $pdo, array $row): array
{
    $agentId = (string) ($row['id'] ?? '');

    $stmt = $pdo->prepare("SELECT username, (webhook_secret <> '') AS webhook_configured, setting, hide_panel FROM botsaz WHERE id_user = :agent_id ORDER BY id ASC LIMIT 1");
    $stmt->bindValue(':agent_id', $agentId, PDO::PARAM_STR);
    $stmt->execute();
    $botRow = $stmt->fetch(PDO::FETCH_ASSOC);
    $botExists = is_array($botRow);
    $bot = [
        'exists' => $botExists,
        'username' => $botExists ? (string) ($botRow['username'] ?? '') : '',
        'webhook_configured' => $botExists && (int) ($botRow['webhook_configured'] ?? 0) === 1,
    ];
    $dto = mini_admin_agent_summary($row, $bot);

    $setting = $botExists ? mini_agent_setting_decode($botRow['setting'] ?? '') : [];
    $hiddenPanels = [];
    $decodedHidden = $botExists ? json_decode((string) ($botRow['hide_panel'] ?? ''), true) : [];
    if (is_array($decodedHidden)) {
        foreach (array_slice($decodedHidden, 0, 200) as $hiddenPanel) {
            if (is_string($hiddenPanel) && $hiddenPanel !== '') {
                $hiddenPanels[] = $hiddenPanel;
            }
        }
    }
    $limits = agent_sale_limits_get($agentId, $pdo);
    $dto['sale_limits'] = [
        'min' => (int) ($limits['min'] ?? 0),
        'max' => (int) ($limits['max'] ?? 0),
        'period' => (string) ($limits['period'] ?? 'none'),
        'cap' => (int) ($limits['cap'] ?? 0),
        'floor' => (int) ($limits['floor'] ?? 0),
        'current' => (int) ($limits['current'] ?? 0),
        'remaining' => ($limits['remaining'] ?? null) === null ? null : (int) $limits['remaining'],
    ];
    $dto['bot_settings'] = [
        'exists' => $bot['exists'],
        'username' => $bot['username'],
        'webhook_configured' => $bot['webhook_configured'],
        'prices' => mini_agent_prices_public($setting),
        'hidden_panels' => $hiddenPanels,
    ];

    $stmt = $pdo->prepare('SELECT id, status, type, time, Description FROM Requestagent WHERE id = :agent_id ORDER BY time DESC LIMIT 1');
    $stmt->bindValue(':agent_id', $agentId, PDO::PARAM_STR);
    $stmt->execute();
    $requestRow = $stmt->fetch(PDO::FETCH_ASSOC);
    $dto['request'] = is_array($requestRow) ? [
        'id' => (string) ($requestRow['id'] ?? ''),
        'status' => (string) ($requestRow['status'] ?? ''),
        'type' => (string) ($requestRow['type'] ?? ''),
        'time' => (string) ($requestRow['time'] ?? ''),
        'description' => (string) ($requestRow['Description'] ?? ''),
    ] : null;

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM agent_login_codes WHERE user_id = :agent_id AND used_at IS NULL AND expires_at > :now');
    $stmt->bindValue(':agent_id', $agentId, PDO::PARAM_STR);
    $stmt->bindValue(':now', time(), PDO::PARAM_INT);
    $stmt->execute();
    $dto['login_codes'] = ['active' => (int) $stmt->fetchColumn()];

    $dto['stats'] = $botExists
        ? mini_admin_agent_sales_stats($pdo, $agentId)
        : ['customers' => 0, 'orders' => 0, 'paid_sum' => 0];

    return $dto;
}

function mini_admin_agents_list(array $data, string $method): void
{
    global $pdo, $setting;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    [$page, $limit] = mini_history_pagination($data, 20, 50);
    $offset = ($page - 1) * $limit;
    $q = trim(mini_scalar_str($data, 'q'));
    if (mb_strlen($q) > 64) {
        $q = mb_substr($q, 0, 64);
    }
    $agent = trim(mini_scalar_str($data, 'agent'));
    $status = trim(mini_scalar_str($data, 'status'));
    if (
        !in_array($agent, ['', 'all', 'n', 'n2'], true)
        || !in_array($status, ['', 'all', 'Active', 'block'], true)
    ) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $clauses = ["agent IN ('n', 'n2')"];
    $params = [];
    if ($q !== '') {
        $qPattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';
        $clauses[] = "(username LIKE :q_name ESCAPE '!' OR id LIKE :q_id ESCAPE '!')";
        $params[':q_name'] = $qPattern;
        $params[':q_id'] = $qPattern;
    }
    if ($agent !== '' && $agent !== 'all') {
        $clauses[] = 'agent = :agent';
        $params[':agent'] = $agent;
    }
    if ($status !== '' && $status !== 'all') {
        $clauses[] = 'User_Status = :status';
        $params[':status'] = $status;
    }
    $whereSql = ' WHERE ' . implode(' AND ', $clauses);

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM user{$whereSql}");
    foreach ($params as $name => $value) {
        $stmt->bindValue($name, $value, PDO::PARAM_STR);
    }
    $stmt->execute();
    $total = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT id, username, Balance, agent, User_Status, pricediscount, maxbuyagent, expire, register, namecustom, affiliates, affiliatescount FROM user{$whereSql} ORDER BY register DESC, id ASC LIMIT :limit OFFSET :offset");
    foreach ($params as $name => $value) {
        $stmt->bindValue($name, $value, PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = mini_admin_agent_summary($row, mini_admin_agent_bot_public($pdo, (string) ($row['id'] ?? '')));
    }

    $stmt = $pdo->prepare("SELECT COUNT(*) AS total, COALESCE(SUM(agent = 'n'), 0) AS normal, COALESCE(SUM(agent = 'n2'), 0) AS senior, COALESCE(SUM(Balance), 0) AS balance FROM user WHERE agent IN ('n', 'n2')");
    $stmt->execute();
    $statsRow = $stmt->fetch(PDO::FETCH_ASSOC);
    $statsRow = is_array($statsRow) ? $statsRow : [];
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM Requestagent WHERE status = 'waiting'");
    $stmt->execute();
    $pendingRequests = (int) $stmt->fetchColumn();

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'page' => $page,
            'limit' => $limit,
            'total' => $total,
            'total_pages' => $total > 0 ? (int) ceil($total / $limit) : 0,
            'global_floor' => (int) ($setting['agent_floor_global'] ?? 0),
            'stats' => [
                'total' => (int) ($statsRow['total'] ?? 0),
                'normal' => (int) ($statsRow['normal'] ?? 0),
                'senior' => (int) ($statsRow['senior'] ?? 0),
                'pending_requests' => $pendingRequests,
                'total_balance' => (int) ($statsRow['balance'] ?? 0),
            ],
            'items' => $items,
        ],
    ]);
}

function mini_admin_agent_detail(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $targetUserId = mini_scalar_int($data, 'target_user_id', 0);
    if ($targetUserId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT id, username, Balance, agent, User_Status, pricediscount, maxbuyagent, expire, register, namecustom, affiliates, affiliatescount FROM user WHERE id = :target_user_id LIMIT 1');
    $stmt->bindValue(':target_user_id', (string) $targetUserId, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    if (!in_array((string) ($row['agent'] ?? ''), ['n', 'n2'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'not_agent', 'obj' => []]);
        return;
    }

    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => mini_admin_agent_detail_dto($pdo, $row)]);
}

/**
 * Strict bounded integer request field.
 *
 * mini_scalar_int() alone would turn '5.5' or 'abc' into a number, so the raw
 * value must already be an int or an all-digit string before it is cast.
 * Returns null when the field is absent or invalid; callers check presence
 * with array_key_exists() first.
 */
function mini_admin_int_field(array $data, string $key, int $min, int $max): ?int
{
    if (!array_key_exists($key, $data)) {
        return null;
    }
    $raw = $data[$key];
    if (!is_int($raw) && !(is_string($raw) && $raw !== '' && ctype_digit($raw))) {
        return null;
    }
    $value = mini_scalar_int($data, $key, $min);
    return ($value >= $min && $value <= $max) ? $value : null;
}

/**
 * admin_agent_update: the §B allow-list for one representative's user row and
 * sales-bot JSON. The target is locked and re-checked before any write; every
 * field is validated first, then applied as prepared fixed-column updates.
 */
function mini_admin_agent_update(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $target = mini_scalar_int($data, 'target_user_id', 0);
    if ($target <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $fields = ['discount', 'credit_cap', 'expire_days', 'namecustom', 'bot_pricevolume', 'bot_pricetime', 'bot_minpricevolume', 'bot_minpricetime', 'hidden_panels'];
    $anyField = false;
    foreach ($fields as $field) {
        if (array_key_exists($field, $data)) {
            $anyField = true;
            break;
        }
    }
    if (!$anyField) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $targetId = (string) $target;
    $fail = static function (string $msg, int $code, array $obj = []) use ($pdo): void {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code($code);
        echo json_encode(['status' => false, 'msg' => $msg, 'obj' => $obj]);
    };

    $changed = [];
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id, agent FROM user WHERE id = :target FOR UPDATE');
        $stmt->bindValue(':target', $targetId, PDO::PARAM_STR);
        $stmt->execute();
        $locked = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($locked)) {
            $fail('not_found', 404);
            return;
        }
        if (!in_array((string) ($locked['agent'] ?? ''), ['n', 'n2'], true)) {
            $fail('not_agent', 422);
            return;
        }

        // Validate every requested field before the first write.
        $writes = [];
        if (array_key_exists('discount', $data)) {
            $discount = mini_admin_int_field($data, 'discount', 0, 100);
            if ($discount === null) {
                $fail('invalid', 422);
                return;
            }
            $writes['discount'] = $discount;
            $changed['discount'] = true;
        }
        if (array_key_exists('credit_cap', $data)) {
            $creditCap = mini_admin_int_field($data, 'credit_cap', 0, 2147483647);
            if ($creditCap === null) {
                $fail('invalid', 422);
                return;
            }
            $writes['credit_cap'] = $creditCap;
            $changed['credit_cap'] = true;
        }
        if (array_key_exists('expire_days', $data)) {
            $expireDays = mini_admin_int_field($data, 'expire_days', 0, 36500);
            if ($expireDays === null) {
                $fail('invalid', 422);
                return;
            }
            $writes['expire_days'] = $expireDays === 0 ? null : time() + $expireDays * 86400;
            $changed['expire_days'] = true;
        }
        if (array_key_exists('namecustom', $data)) {
            $namecustom = mini_scalar_str($data, 'namecustom');
            if (strcasecmp($namecustom, 'none') === 0 || !mini_agent_namecustom_valid($namecustom)) {
                $fail('invalid', 422);
                return;
            }
            $writes['namecustom'] = $namecustom;
            $changed['namecustom'] = true;
        }

        $priceUpdates = [];
        $hidePanels = null;
        $needsBot = array_key_exists('hidden_panels', $data);
        foreach (mini_agent_price_keys() as $priceKey) {
            if (array_key_exists('bot_' . $priceKey, $data)) {
                $needsBot = true;
            }
        }
        if ($needsBot) {
            // The bot row is locked in the same transaction so the JSON read
            // and merge cannot lose a concurrent bot write.
            $stmt = $pdo->prepare('SELECT id, setting, hide_panel FROM botsaz WHERE id_user = :target ORDER BY id ASC LIMIT 1 FOR UPDATE');
            $stmt->bindValue(':target', $targetId, PDO::PARAM_STR);
            $stmt->execute();
            $botRow = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($botRow)) {
                $fail('bot_not_found', 404);
                return;
            }
            foreach (mini_agent_price_keys() as $priceKey) {
                $field = 'bot_' . $priceKey;
                if (!array_key_exists($field, $data)) {
                    continue;
                }
                $value = mini_admin_int_field($data, $field, 0, 2147483647);
                if ($value === null) {
                    $fail('invalid', 422);
                    return;
                }
                $priceUpdates[$priceKey] = $value;
                $changed[$field] = true;
            }
            if ($priceUpdates !== []) {
                $setting = mini_agent_prices_merge(mini_agent_setting_decode($botRow['setting'] ?? ''), $priceUpdates);
                if (mini_agent_price_below_min($setting)) {
                    $fail('price_below_min', 422);
                    return;
                }
            }
            if (array_key_exists('hidden_panels', $data)) {
                $panels = $data['hidden_panels'];
                if (!is_array($panels) || count($panels) > 200) {
                    $fail('invalid', 422);
                    return;
                }
                $hidePanels = [];
                foreach ($panels as $panelName) {
                    if (!is_string($panelName) || $panelName === '' || mb_strlen($panelName) > 100) {
                        $fail('invalid', 422);
                        return;
                    }
                    if (!in_array($panelName, $hidePanels, true)) {
                        $hidePanels[] = $panelName;
                    }
                }
                if ($hidePanels !== []) {
                    $placeholders = implode(', ', array_fill(0, count($hidePanels), '?'));
                    // DISTINCT: name_panel is not unique, so duplicate rows must not mask a missing name.
                    $stmt = $pdo->prepare("SELECT COUNT(DISTINCT name_panel) FROM marzban_panel WHERE name_panel IN ({$placeholders})");
                    $stmt->execute($hidePanels);
                    if ((int) $stmt->fetchColumn() !== count($hidePanels)) {
                        $fail('invalid', 422);
                        return;
                    }
                }
                $changed['hidden_panels'] = true;
            }
        }

        // Fixed-column writes only: column names come from this server-side map.
        $userSql = [
            'discount' => 'UPDATE user SET pricediscount = ? WHERE id = ?',
            'credit_cap' => 'UPDATE user SET maxbuyagent = ? WHERE id = ?',
            'expire_days' => 'UPDATE user SET expire = ? WHERE id = ?',
            'namecustom' => 'UPDATE user SET namecustom = ? WHERE id = ?',
        ];
        foreach ($writes as $field => $value) {
            $stmt = $pdo->prepare($userSql[$field]);
            $stmt->execute([$value, $targetId]);
        }
        if ($priceUpdates !== []) {
            $encoded = json_encode($setting, JSON_UNESCAPED_UNICODE);
            if ($encoded === false) {
                $fail('invalid', 422);
                return;
            }
            $stmt = $pdo->prepare('UPDATE botsaz SET setting = ? WHERE id = ?');
            $stmt->execute([$encoded, (int) $botRow['id']]);
        }
        if ($hidePanels !== null) {
            $encoded = json_encode($hidePanels, JSON_UNESCAPED_UNICODE);
            if ($encoded === false) {
                $fail('invalid', 422);
                return;
            }
            $stmt = $pdo->prepare('UPDATE botsaz SET hide_panel = ? WHERE id = ?');
            $stmt->execute([$encoded, (int) $botRow['id']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_agent_update: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    }

    clearSelectCache('user');
    clearSelectCache('botsaz');
    logApiRequest($headers, ['target_user_id' => $targetId, 'fields' => array_keys($changed), 'actor_id' => $actorId], 'admin_agent_update');
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['changed' => array_keys($changed)]]);
}

/**
 * admin_agent_sale_limits_set: one representative's min/max/period/cap on the
 * user row. Period and numbers are validated before the transaction; the row
 * is locked, merged with the stored limits, and guarded against a cap below
 * the turnover already made in the active period.
 */
function mini_admin_agent_sale_limits_set(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $target = mini_scalar_int($data, 'target_user_id', 0);
    if ($target <= 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $provided = [];
    foreach (['min', 'max', 'cap', 'floor'] as $field) {
        if (!array_key_exists($field, $data)) {
            continue;
        }
        $value = mini_admin_int_field($data, $field, 0, 2147483647);
        if ($value === null) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $provided[$field] = $value;
    }
    if (array_key_exists('period', $data)) {
        $period = strtolower(trim(mini_scalar_str($data, 'period')));
        if (!in_array($period, ['none', 'daily', 'monthly'], true)) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $provided['period'] = $period;
    }
    if ($provided === []) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $targetId = (string) $target;
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id, agent, minperiodwarn, minperiodcheck FROM user WHERE id = ? FOR UPDATE');
        $stmt->execute([$targetId]);
        $locked = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($locked)) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }
        if (!in_array((string) ($locked['agent'] ?? ''), ['n', 'n2'], true)) {
            $pdo->rollBack();
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'not_agent', 'obj' => []]);
            return;
        }

        $stored = agent_sale_limits_get($targetId, $pdo);
        $limits = [
            'min' => (int) ($stored['min'] ?? 0),
            'max' => (int) ($stored['max'] ?? 0),
            'period' => (string) ($stored['period'] ?? 'none'),
            'cap' => (int) ($stored['cap'] ?? 0),
            'floor' => (int) ($stored['floor'] ?? 0),
        ];
        foreach ($provided as $field => $value) {
            $limits[$field] = $value;
        }

        if ($limits['min'] > 0 && $limits['max'] > 0 && $limits['max'] < $limits['min']) {
            $pdo->rollBack();
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'max_below_min', 'obj' => []]);
            return;
        }
        if ($limits['period'] !== 'none' && $limits['cap'] > 0) {
            $current = agent_sale_current_total($targetId, $limits['period'], $pdo);
            if ($limits['cap'] < $current) {
                $pdo->rollBack();
                http_response_code(422);
                echo json_encode(['status' => false, 'msg' => 'cap_below_current', 'obj' => ['current' => $current]]);
                return;
            }
        }
        if ($limits['floor'] > 0 && $limits['cap'] > 0 && $limits['floor'] > $limits['cap']) {
            $pdo->rollBack();
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'floor_above_cap', 'obj' => []]);
            return;
        }

        // Restart the markers only when the floor or the period really changed:
        // a client resending unchanged values must not reset them.
        $markerInput = [];
        if (array_key_exists('floor', $provided) && (int) $provided['floor'] !== (int) ($stored['floor'] ?? 0)) {
            $markerInput['floor'] = $provided['floor'];
        }
        if (array_key_exists('period', $provided) && (string) $provided['period'] !== (string) ($stored['period'] ?? 'none')) {
            $markerInput['period'] = $provided['period'];
        }
        $markers = agent_sale_floor_next_markers($markerInput, $locked, $limits['period'], $limits['floor']);

        $stmt = $pdo->prepare('UPDATE user SET minsaleagent = ?, maxsaleagent = ?, saleperiodagent = ?, salecapagent = ?, minperiodagent = ?, minperiodwarn = ?, minperiodcheck = ? WHERE id = ?');
        $stmt->execute([$limits['min'], $limits['max'], $limits['period'], $limits['cap'], $limits['floor'], $markers['warn'], $markers['check'], $targetId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_agent_sale_limits_set: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    }

    clearSelectCache('user');
    $saved = agent_sale_limits_get($targetId, $pdo);
    $response = [
        'min' => (int) ($saved['min'] ?? 0),
        'max' => (int) ($saved['max'] ?? 0),
        'period' => (string) ($saved['period'] ?? 'none'),
        'cap' => (int) ($saved['cap'] ?? 0),
        'floor' => (int) ($saved['floor'] ?? 0),
        'current' => (int) ($saved['current'] ?? 0),
        'remaining' => ($saved['remaining'] ?? null) === null ? null : (int) $saved['remaining'],
    ];
    logApiRequest($headers, ['target_user_id' => $targetId, 'min' => $response['min'], 'max' => $response['max'], 'period' => $response['period'], 'cap' => $response['cap'], 'floor' => $response['floor'], 'actor_id' => $actorId], 'admin_agent_sale_limits_set');
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => $response]);
}

/**
 * admin_agent_role_set: promote a user to representative (n/n2) or remove the
 * role (f). The target row is locked and its current role re-checked inside the
 * transaction; removal resets the financial fields and deletes the pending
 * representative request, while the sales bot row is left untouched. Keyed
 * because the write changes access and the response must replay.
 */
function mini_admin_agent_role_set(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $target = mini_scalar_int($data, 'target_user_id', 0);
    $role = strtolower(trim(mini_scalar_str($data, 'role')));
    if ($target <= 0 || !in_array($role, ['f', 'n', 'n2'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $targetId = (string) $target;
    if ($role === 'f' && mini_scalar_int($data, 'confirm_user_id', 0) !== $target) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_agent_role_set', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $fail = static function (string $msg, int $code) use ($pdo): void {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code($code);
        echo json_encode(['status' => false, 'msg' => $msg, 'obj' => []]);
    };

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id, agent FROM user WHERE id = :target FOR UPDATE');
        $stmt->bindValue(':target', $targetId, PDO::PARAM_STR);
        $stmt->execute();
        $locked = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($locked)) {
            $fail('not_found', 404);
            return;
        }
        $currentRole = (string) ($locked['agent'] ?? '');
        $botExists = false;
        if ($role === 'f') {
            $bot = mini_admin_agent_bot_public($pdo, $targetId);
            $botExists = (bool) ($bot['exists'] ?? false);
        }

        if ($currentRole === $role) {
            $pdo->commit();
            $obj = ['role' => $role, 'changed' => false];
        } elseif ($role === 'f') {
            // Full reset: the bot's removeagent_ branch clears four fields; the
            // sale limits go too so a leftover cap cannot block the next buy.
            $stmt = $pdo->prepare("UPDATE user SET agent = 'f', pricediscount = '0', maxbuyagent = '0', expire = NULL, minsaleagent = 0, maxsaleagent = 0, saleperiodagent = 'none', salecapagent = 0, minperiodagent = 0, minperiodwarn = '', minperiodcheck = '' WHERE id = ?");
            $stmt->execute([$targetId]);
            $stmt = $pdo->prepare('DELETE FROM Requestagent WHERE id = ?');
            $stmt->execute([$targetId]);
            $pdo->commit();
            $obj = [
                'role' => 'f',
                'changed' => true,
                'reset' => ['discount', 'credit_cap', 'expire', 'sale_limits', 'request'],
                'bot_exists' => $botExists,
            ];
        } else {
            $stmt = $pdo->prepare('UPDATE user SET agent = :role, expire = NULL WHERE id = :target');
            $stmt->execute([':role' => $role, ':target' => $targetId]);
            $stmt = $pdo->prepare("UPDATE Requestagent SET status = 'accept', type = :type WHERE id = :target AND status = 'waiting'");
            $stmt->execute([':type' => $role, ':target' => $targetId]);
            $requestReviewed = $stmt->rowCount() === 1;
            $pdo->commit();
            $obj = ['role' => $role, 'changed' => true, 'request_reviewed' => $requestReviewed];
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_agent_role_set: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    }

    clearSelectCache('user');
    clearSelectCache('Requestagent');
    $audit = ['target_user_id' => $targetId, 'role' => $role, 'changed' => $obj['changed'], 'actor_id' => $actorId];
    if ($role === 'f') {
        $audit['bot_exists'] = $botExists;
    } else {
        $audit['request_reviewed'] = $obj['request_reviewed'] ?? false;
    }
    logApiRequest($headers, $audit, 'admin_agent_role_set');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => $obj]);
    mini_idempotency_store($pdo, $actorId, 'admin_agent_role_set', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * admin_agent_requests_list: the representative approval queue, paged and
 * filtered by status. Explicit columns only; the applicant Description is
 * returned as plain text for the client to render.
 */
function mini_admin_agent_requests_list(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $status = trim(mini_scalar_str($data, 'status'));
    if ($status === '') {
        $status = 'waiting';
    }
    if (!in_array($status, ['waiting', 'accept', 'reject', 'all'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    [$page, $limit] = mini_history_pagination($data, 20, 50);
    $offset = ($page - 1) * $limit;
    $whereSql = $status === 'all' ? '' : ' WHERE status = :status';

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM Requestagent' . $whereSql);
    if ($status !== 'all') {
        $stmt->bindValue(':status', $status, PDO::PARAM_STR);
    }
    $stmt->execute();
    $total = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare('SELECT id, username, time, Description, status, type FROM Requestagent' . $whereSql . ' ORDER BY time DESC, id DESC LIMIT :limit OFFSET :offset');
    if ($status !== 'all') {
        $stmt->bindValue(':status', $status, PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = [
            'id' => (string) ($row['id'] ?? ''),
            'username' => (string) ($row['username'] ?? ''),
            'time' => (string) ($row['time'] ?? ''),
            'description' => (string) ($row['Description'] ?? ''),
            'status' => (string) ($row['status'] ?? ''),
            'type' => (string) ($row['type'] ?? ''),
        ];
    }

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'page' => $page,
            'limit' => $limit,
            'total' => $total,
            'total_pages' => $total > 0 ? (int) ceil($total / $limit) : 0,
            'items' => $items,
        ],
    ]);
}

/**
 * admin_agent_request_decide: approve or reject one representative request.
 * The request row is locked and its status re-checked; the conditional UPDATE
 * is the double-decision guard and the agentreqprice refund runs once, inside
 * the same transaction, on reject. Keyed because money moves.
 */
function mini_admin_agent_request_decide(array $data, string $method): void
{
    global $pdo, $headers, $setting;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $requestId = mini_admin_int_field($data, 'request_id', 1, PHP_INT_MAX);
    $decision = strtolower(trim(mini_scalar_str($data, 'decision')));
    $type = strtolower(trim(mini_scalar_str($data, 'type')));
    if (
        $requestId === null
        || !in_array($decision, ['accept', 'reject'], true)
        || ($decision === 'accept' && !in_array($type, ['n', 'n2'], true))
    ) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    if ($decision === 'reject') {
        $type = '';
    }
    $requestIdStr = (string) $requestId;

    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_agent_request_decide', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $fail = static function (string $msg, int $code) use ($pdo): void {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code($code);
        echo json_encode(['status' => false, 'msg' => $msg, 'obj' => []]);
    };

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id, status FROM Requestagent WHERE id = ? FOR UPDATE');
        $stmt->execute([$requestIdStr]);
        $locked = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($locked)) {
            $fail('not_found', 404);
            return;
        }
        if (in_array((string) ($locked['status'] ?? ''), ['reject', 'accept'], true)) {
            $fail('already_reviewed', 409);
            return;
        }

        if ($decision === 'reject') {
            $stmt = $pdo->prepare("UPDATE Requestagent SET status = 'reject' WHERE id = ? AND status NOT IN ('reject', 'accept')");
            $stmt->execute([$requestIdStr]);
            if ($stmt->rowCount() !== 1) {
                $fail('already_reviewed', 409);
                return;
            }
            // Refund the applicant once, inside the lock; the balance UPDATE
            // is itself atomic and a price of 0 is a no-op.
            $stmt = $pdo->prepare('SELECT id FROM user WHERE id = :target FOR UPDATE');
            $stmt->bindValue(':target', $requestIdStr, PDO::PARAM_STR);
            $stmt->execute();
            $refunded = (int) ($setting['agentreqprice'] ?? 0);
            addBalance($requestIdStr, $refunded);
            $pdo->commit();
            $obj = ['decision' => 'reject', 'refunded' => $refunded];
        } else {
            $stmt = $pdo->prepare("UPDATE Requestagent SET status = 'accept', type = :type WHERE id = :request_id AND status NOT IN ('reject', 'accept')");
            $stmt->execute([':type' => $type, ':request_id' => $requestIdStr]);
            if ($stmt->rowCount() !== 1) {
                $fail('already_reviewed', 409);
                return;
            }
            $stmt = $pdo->prepare('UPDATE user SET agent = :type, expire = NULL WHERE id = :target');
            $stmt->execute([':type' => $type, ':target' => $requestIdStr]);
            $pdo->commit();
            $obj = ['decision' => 'accept', 'type' => $type];
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_agent_request_decide: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    }

    clearSelectCache('Requestagent');
    clearSelectCache('user');
    logApiRequest($headers, [
        'request_id' => $requestIdStr,
        'decision' => $decision,
        'type' => $type,
        'refunded' => $obj['refunded'] ?? 0,
        'actor_id' => $actorId,
    ], 'admin_agent_request_decide');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => $obj]);
    mini_idempotency_store($pdo, $actorId, 'admin_agent_request_decide', $idemKey, $responseJson);
    echo $responseJson;
}

/** Kinds accepted by admin_export_create (panel/export.php datasets + summary). */
function mini_admin_export_kinds(): array
{
    return ['payments', 'users', 'invoices', 'summary'];
}

/**
 * The three tabular panel export datasets, copied verbatim from
 * panel/export.php:8-36. The 50k cap of panel/export.php:6 is baked into
 * every query; headers are the panel's header row.
 */
function mini_admin_export_tables(): array
{
    return [
        'payments' => [
            'title' => 'Payments',
            'query' => "SELECT id_order, id_user, price, payment_Status, Payment_Method, time, id_invoice, bottype FROM Payment_report ORDER BY time DESC LIMIT 50000",
            'headers' => ['id_order', 'id_user', 'price', 'status', 'method', 'time', 'id_invoice', 'bot'],
        ],
        'users' => [
            'title' => 'Users',
            'query' => "SELECT id, username, namecustom, Balance, User_Status, agent, register, limit_usertest FROM user ORDER BY register DESC LIMIT 50000",
            'headers' => ['id', 'username', 'name', 'balance', 'status', 'role', 'register', 'usertest_limit'],
        ],
        'invoices' => [
            'title' => 'Orders',
            'query' => "SELECT id_invoice, id_user, username, Service_location, time_sell, name_product, price_product, Volume, Service_time, Status, refral, auto_extend, id_payment FROM invoice ORDER BY time_sell DESC LIMIT 50000",
            'headers' => ['id_invoice', 'id_user', 'username', 'location', 'time_sell', 'product', 'price', 'volume', 'service_time', 'status', 'referral', 'auto_extend', 'id_payment'],
        ],
    ];
}

/** Panel row formatters (panel/export.php:18-23, 29-34). */
function mini_admin_export_format_row(string $kind, array $row): array
{
    if ($kind === 'users') {
        $register = $row['register'] ?? '';
        $row['register'] = is_numeric($register) ? date('Y/m/d H:i', (int) $register) : (string) $register;
        $row['Balance'] = (string) (int) $row['Balance'];
    } elseif ($kind === 'invoices') {
        $timeSell = $row['time_sell'] ?? '';
        $row['time_sell'] = is_numeric($timeSell) ? date('Y/m/d H:i', (int) $timeSell) : (string) $timeSell;
        $row['price_product'] = (string) (int) $row['price_product'];
    }
    return $row;
}

/** Formula neutralization for tabular cells (panel/export.php:111-123). */
function mini_admin_export_neutralize_row(array $row): array
{
    $safe = [];
    foreach ($row as $cell) {
        if (is_string($cell) && $cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $cell = "'" . $cell;
        }
        $safe[] = $cell;
    }
    return $safe;
}

/**
 * Summary dataset of panel/export.php:50-95: aggregate stats plus the two
 * GROUP BY count tables. Unlike the panel, a failing query is not swallowed:
 * the caller turns it into a 502 so no partial workbook is delivered (T2).
 */
function mini_admin_export_summary(PDO $pdo): array
{
    $today = strtotime('today');
    $activeStatuses = "('active','end_of_time','end_of_volume','sendedwarn','send_on_hold')";

    $stats = [];
    $stats['Total users'] = (int) $pdo->query('SELECT COUNT(*) FROM user')->fetchColumn();
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM user WHERE CAST(register AS UNSIGNED) >= ?');
    $stmt->execute([$today]);
    $stats['Users today'] = (int) $stmt->fetchColumn();
    $stats['Total revenue'] = number_format((int) $pdo->query("SELECT COALESCE(SUM(price_product),0) FROM invoice WHERE Status IN $activeStatuses")->fetchColumn());
    $stats['Active now'] = (int) $pdo->query("SELECT COUNT(*) FROM invoice WHERE Status='active'")->fetchColumn();
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(price_product),0) FROM invoice WHERE Status IN $activeStatuses AND CAST(time_sell AS UNSIGNED) >= ?");
    $stmt->execute([$today]);
    $stats['Revenue today'] = number_format((int) $stmt->fetchColumn());
    $stats['Pending payments'] = (int) $pdo->query("SELECT COUNT(*) FROM Payment_report WHERE payment_Status='waiting'")->fetchColumn();

    $groups = [];
    foreach ([
        'Orders' => "SELECT COALESCE(Status, 'unknown') AS status, COUNT(*) AS total FROM invoice GROUP BY Status",
        'Payments' => "SELECT COALESCE(payment_Status, 'unknown') AS status, COUNT(*) AS total FROM Payment_report GROUP BY payment_Status",
    ] as $title => $query) {
        $groups[$title] = $pdo->query($query)->fetchAll(PDO::FETCH_ASSOC);
    }

    return ['stats' => $stats, 'groups' => $groups];
}

/**
 * Build one export workbook and write it to a temp .xlsx path.
 * Returns ['path' => string, 'rows' => int]; throws on any failure and
 * removes its own temp file before rethrowing. The caller owns the file on
 * success and must unlink it after delivery.
 */
function mini_admin_export_workbook(PDO $pdo, string $kind): array
{
    $path = '';
    try {
        if (!class_exists(\PhpOffice\PhpSpreadsheet\Spreadsheet::class)) {
            throw new RuntimeException('export writer unavailable');
        }
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $rows = 0;
        if ($kind === 'summary') {
            $sheet->setTitle('Summary');
            $summary = mini_admin_export_summary($pdo);
            $line = 1;
            foreach ($summary['stats'] as $label => $value) {
                $sheet->fromArray([$label, $value], null, "A$line");
                $line++;
                $rows++;
            }
            foreach ($summary['groups'] as $title => $groupRows) {
                $line++;
                $sheet->fromArray([$title], null, "A$line");
                $sheet->getStyle("A$line")->getFont()->setBold(true);
                $line++;
                $sheet->fromArray(['status', 'total'], null, "A$line");
                $line++;
                foreach ($groupRows as $groupRow) {
                    $sheet->fromArray([$groupRow['status'] ?? 'unknown', (int) ($groupRow['total'] ?? 0)], null, "A$line");
                    $line++;
                    $rows++;
                }
            }
        } else {
            $tables = mini_admin_export_tables();
            $export = $tables[$kind];
            $sheet->setTitle($export['title']);
            $sheet->fromArray($export['headers'], null, 'A1');
            foreach ($pdo->query($export['query'])->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $sheet->fromArray(mini_admin_export_neutralize_row(mini_admin_export_format_row($kind, $row)), null, 'A' . ($rows + 2));
                $rows++;
            }
            $lastCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($export['headers']));
            $sheet->getStyle("A1:{$lastCol}1")->getFont()->setBold(true);
        }
        $tempBase = tempnam(sys_get_temp_dir(), 'mirza_export_');
        if ($tempBase === false) {
            throw new RuntimeException('export temp file');
        }
        $path = $tempBase . '.xlsx';
        unlink($tempBase);
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet))->save($path);
        return ['path' => $path, 'rows' => $rows];
    } catch (Throwable $e) {
        if ($path !== '' && is_file($path)) {
            unlink($path);
        }
        throw $e;
    }
}

/**
 * XLSX export trigger (T2): builds one of the four panel export datasets
 * with PhpSpreadsheet and sends it as a Telegram document to the acting
 * administrator. The miniapp envelope never carries file bytes; the temp
 * file is deleted on success and on failure, and nothing is stored.
 */
function mini_admin_export_create(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_export_create', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $kind = trim(mini_scalar_str($data, 'kind'));
    if (!in_array($kind, mini_admin_export_kinds(), true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $path = '';
    $rows = 0;
    try {
        $built = mini_admin_export_workbook($pdo, $kind);
        $path = $built['path'];
        $rows = $built['rows'];
        $sent = sendDocument($actorId, $path, "Export {$kind} ({$rows} rows)");
        if (!is_array($sent) || ($sent['ok'] ?? false) !== true) {
            throw new RuntimeException('export send failed');
        }
    } catch (Throwable $e) {
        error_log('admin_export_create: export failed');
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'export_failed', 'obj' => []]);
        return;
    } finally {
        if ($path !== '' && is_file($path)) {
            unlink($path);
        }
    }

    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['sent' => true, 'kind' => $kind, 'rows' => $rows]]);
    logApiRequest($headers, ['kind' => $kind, 'rows' => $rows, 'actor_id' => $actorId], 'admin_export_create');
    mini_idempotency_store($pdo, $actorId, 'admin_export_create', $idemKey, $responseJson);
    echo $responseJson;
}

/** Cron time settings editable from the miniapp (admin.php cron steps). */
function mini_admin_cron_times_fields(): array
{
    return [
        'cronvolumere' => 'cronvolumere',
        'on_hold_day' => 'on_hold_day',
        'removedayc' => 'removedayc',
        'volumewarn' => 'volumewarn',
        'balance_value_alert' => 'balance_value_alert',
    ];
}

/** Five-key integer DTO for the cron time settings. */
function mini_admin_cron_times_dto(array $row): array
{
    $times = [];
    foreach (mini_admin_cron_times_fields() as $key => $column) {
        $times[$key] = (int) ($row[$column] ?? 0);
    }
    return $times;
}

/**
 * Cron dashboard DTO, mirroring cronStatusMenu() (keyboard.php:572-613) as
 * structured data instead of localized text. Reads the dispatcher state file
 * and the five time settings; never returns the per-job error text (it can
 * carry SQL or paths), the cron operator secret or the curl dispatcher
 * command. Ages are clamped; a corrupt or half-written state file falls back
 * to an empty status.
 */
function mini_admin_cron_status_dto(array $settingRow, string $domainHosts): array
{
    require_once __DIR__ . '/../cronbot/jobs.php';

    $statusFile = dirname(__DIR__) . '/storage/cron_status.json';
    $raw = @file_get_contents($statusFile);
    $cronStatus = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($cronStatus)) {
        $cronStatus = [];
    }

    $now = time();
    $dispatcher = isset($cronStatus['dispatcher']) && is_numeric($cronStatus['dispatcher'])
        ? (int) $cronStatus['dispatcher']
        : null;
    $running = $dispatcher !== null && $now - $dispatcher <= 180;

    $jobs = [];
    foreach (mirza_cron_jobs() as $job) {
        $schedule = (string) ($job['schedule'] ?? '');
        $parts = preg_split('/\s+/', trim($schedule)) ?: [];
        $minute = $parts[0] ?? '*';
        $hour = $parts[1] ?? '*';
        $interval = str_starts_with($hour, '*/')
            ? (int) substr($hour, 2) * 60
            : (str_starts_with($minute, '*/') ? (int) substr($minute, 2) : 1);
        $interval = max(1, $interval);

        $last = $cronStatus['jobs'][$job['job']] ?? null;
        $lastRun = is_array($last) && isset($last['time']) && is_numeric($last['time']) ? (int) $last['time'] : null;
        $failed = is_array($last) && !empty($last['error']);
        if ($job['job'] === 'lottery' && (string) ($settingRow['scorestatus'] ?? '') !== '1') {
            $state = 'disabled';
        } elseif ($lastRun === null) {
            $state = 'never';
        } elseif ($failed) {
            $state = 'error';
        } elseif ($now - $lastRun <= $interval * 120 + 120) {
            $state = 'ok';
        } else {
            $state = 'stale';
        }

        $jobs[] = [
            'job' => (string) $job['job'],
            'title' => (string) ($job['title'] ?? ''),
            'schedule' => $schedule,
            'interval_minutes' => $interval,
            'last_run' => $lastRun,
            'ago_seconds' => $lastRun === null ? null : max(0, $now - $lastRun),
            'failed' => $failed,
            'state' => $state,
        ];
    }

    return [
        'dispatcher' => [
            'last_run' => $dispatcher,
            'running' => $running,
            'ago_seconds' => $dispatcher === null ? null : max(0, $now - $dispatcher),
        ],
        'jobs' => $jobs,
        'runtime' => [
            'php_cli' => isset($cronStatus['php_cli']) && is_scalar($cronStatus['php_cli']) ? (string) $cronStatus['php_cli'] : null,
            'pdo_mysql' => isset($cronStatus['pdo_mysql']) ? (bool) $cronStatus['pdo_mysql'] : null,
        ],
        'command' => $running ? null : mirza_cron_dispatcher_command($domainHosts),
        'times' => mini_admin_cron_times_dto($settingRow),
    ];
}

/** Cron dashboard read (admin.php:7369-7370: cronStatusMenu render). */
function mini_admin_cron_status(array $data, string $method): void
{
    global $pdo, $domainhosts;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $stmt = $pdo->query('SELECT scorestatus, cronvolumere, on_hold_day, removedayc, volumewarn, balance_value_alert FROM setting LIMIT 1');
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => mini_admin_cron_status_dto($row, (string) ($domainhosts ?? ''))]);
}

/**
 * Cron fix (A3): exactly activecron() (admin.php:7372-7377). The helper has
 * no return value, so the response is the refreshed dashboard DTO and makes
 * no success claim about the host cron state - the bot likewise re-renders
 * the status menu after the call.
 */
function mini_admin_cron_fix(array $data, string $method): void
{
    global $pdo, $headers, $domainhosts;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    activecron();

    $stmt = $pdo->query('SELECT scorestatus, cronvolumere, on_hold_day, removedayc, volumewarn, balance_value_alert FROM setting LIMIT 1');
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    logApiRequest($headers, ['actor_id' => $actorId], 'admin_cron_fix');
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => mini_admin_cron_status_dto($row, (string) ($domainhosts ?? ''))]);
}

/**
 * Update the five cron time settings with one prepared per-column UPDATE
 * each (M14; bot steps admin.php:6409-6442, 7043-7062). daywarn is absent on
 * purpose: it is an agent warning setting owned by admin_agents_*.
 */
function mini_admin_cron_times_set(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $fields = mini_admin_cron_times_fields();
    $provided = [];
    foreach ($fields as $key => $column) {
        if (!array_key_exists($key, $data)) {
            continue;
        }
        $raw = $data[$key];
        if (!(is_string($raw) || is_int($raw)) || preg_match('/^\d{1,10}$/', trim((string) $raw)) !== 1) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $value = (int) trim((string) $raw);
        if ($value > 2147483647) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $provided[$key] = $value;
    }
    if ($provided === []) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    foreach ($provided as $key => $value) {
        $column = $fields[$key];
        $stmt = $pdo->prepare("UPDATE setting SET {$column} = :value");
        $stmt->bindValue(':value', (string) $value, PDO::PARAM_STR);
        $stmt->execute();
    }
    clearSelectCache('setting');

    $stmt = $pdo->query('SELECT cronvolumere, on_hold_day, removedayc, volumewarn, balance_value_alert FROM setting LIMIT 1');
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    logApiRequest($headers, ['fields' => array_keys($provided), 'actor_id' => $actorId], 'admin_cron_times_set');
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => mini_admin_cron_times_dto($row)]);
}

/**
 * Write-only panel credential fields (spec §B.3; inventory §I.17). Key and
 * marzban_panel column are identical by design, so this map is the only
 * source of column names for the masked read and the set action.
 */
function mini_admin_panel_credential_fields(): array
{
    return [
        'url_panel' => 'url_panel',
        'username_panel' => 'username_panel',
        'password_panel' => 'password_panel',
        'secret_code' => 'secret_code',
    ];
}

/** Last-4 mask for a stored secret, mirroring mini_admin_card_item(). */
function mini_admin_secret_hint(string $value): string
{
    $trimmed = trim($value);
    // Character-based so a multibyte secret can never be split mid-sequence
    // (an invalid UTF-8 hint would make json_encode() return false).
    $last4 = mb_strlen($trimmed) > 4 ? mb_substr($trimmed, -4) : '';
    return '••••' . $last4;
}

/**
 * Panel URL hint: host only, never userinfo, path or query (§B.3:
 * "userinfo stripped to ••••@host"). A URL without a parsable host is fully
 * masked.
 */
function mini_admin_panel_url_hint(string $url): string
{
    $host = parse_url(trim($url), PHP_URL_HOST);
    return is_string($host) && $host !== '' ? '••••@' . $host : '••••';
}

/**
 * Masked credential read DTO for one panel: every field is
 * {configured, hint}; raw values never leave the builder.
 */
function mini_admin_panel_credentials_dto(array $row): array
{
    $fields = [];
    foreach (mini_admin_panel_credential_fields() as $key => $column) {
        $value = (string) ($row[$column] ?? '');
        $configured = trim($value) !== '';
        $fields[$key] = [
            'configured' => $configured,
            'hint' => !$configured ? '' : ($column === 'url_panel' ? mini_admin_panel_url_hint($value) : mini_admin_secret_hint($value)),
        ];
    }
    return [
        'panel_name' => (string) ($row['name_panel'] ?? ''),
        'fields' => $fields,
    ];
}

/** Read one panel's write-only credentials as {configured, hint} per field. */
function mini_admin_panel_credentials_get(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $panelName = trim(htmlspecialchars_decode(mini_scalar_str($data, 'panel_name'), ENT_QUOTES));
    if ($panelName === '' || strlen($panelName) > 200) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT name_panel, url_panel, username_panel, password_panel, secret_code FROM marzban_panel WHERE name_panel = :panel_name LIMIT 1');
    $stmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => mini_admin_panel_credentials_dto($row)]);
}

/**
 * Write one panel's credentials (spec §B.3): per allow-listed field,
 * clear_<field> wins and ignores the submitted value; empty/absent keeps;
 * a mask-prefixed value is rejected. One prepared UPDATE per field, never a
 * request-derived column.
 */
function mini_admin_panel_credentials_set(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $panelName = trim(htmlspecialchars_decode(mini_scalar_str($data, 'panel_name'), ENT_QUOTES));
    if ($panelName === '' || strlen($panelName) > 200) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $fields = mini_admin_panel_credential_fields();
    $writes = [];
    $cleared = [];
    foreach ($fields as $key => $column) {
        if (filter_var($data['clear_' . $key] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $writes[$column] = null;
            $cleared[] = $key;
            continue;
        }
        if (!array_key_exists($key, $data)) {
            continue;
        }
        $raw = $data[$key];
        if (!is_string($raw) && !is_int($raw) && !is_float($raw)) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $value = (string) $raw;
        if (trim($value) === '') {
            continue;
        }
        if (str_starts_with(trim($value), '••••')) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        if ($column === 'url_panel') {
            $value = normalizePanelUrl($value);
            if ($value === '' || strlen($value) > 2000 || filter_var($value, FILTER_VALIDATE_URL) === false) {
                http_response_code(422);
                echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
                return;
            }
        } elseif ($column === 'username_panel') {
            $value = trim($value);
            if (strlen($value) > 200) {
                http_response_code(422);
                echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
                return;
            }
        } elseif ($column === 'password_panel') {
            if (strlen($value) > 65535) {
                http_response_code(422);
                echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
                return;
            }
        } else {
            $value = trim($value);
            if (strlen($value) > 200) {
                http_response_code(422);
                echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
                return;
            }
        }
        $writes[$column] = $value;
    }

    $stmt = $pdo->prepare('SELECT name_panel FROM marzban_panel WHERE name_panel = :panel_name LIMIT 1');
    $stmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->fetchColumn() === false) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    foreach ($writes as $column => $value) {
        $stmt = $pdo->prepare("UPDATE marzban_panel SET {$column} = :value WHERE name_panel = :panel_name");
        if ($value === null) {
            $stmt->bindValue(':value', null, PDO::PARAM_NULL);
        } else {
            $stmt->bindValue(':value', $value, PDO::PARAM_STR);
        }
        $stmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
        $stmt->execute();
    }
    if (array_intersect(array_keys($writes), ['url_panel', 'username_panel', 'password_panel']) !== []) {
        $stmt = $pdo->prepare('UPDATE marzban_panel SET datelogin = NULL WHERE name_panel = :panel_name');
        $stmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
        $stmt->execute();
    }
    clearSelectCache('marzban_panel');

    if ($writes !== []) {
        logApiRequest($headers, ['panel_name' => $panelName, 'fields' => array_keys($writes), 'cleared' => $cleared, 'actor_id' => $actorId], 'admin_panel_credentials_set');
    }

    $stmt = $pdo->prepare('SELECT name_panel, url_panel, username_panel, password_panel, secret_code FROM marzban_panel WHERE name_panel = :panel_name LIMIT 1');
    $stmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => mini_admin_panel_credentials_dto($row)]);
}

/**
 * Credential shape the bot add-panel wizard asks for per driver type
 * (admin.php:801-837): none, URL only, URL + token, or URL + username + password.
 */
function mini_admin_panel_type_credentials(string $type): string
{
    if ($type === 'Manualsale') {
        return 'none';
    }
    if ($type === 'hiddify') {
        return 'url';
    }
    if (in_array($type, ['WGDashboard', 'x-ui_single', 'mirza_agent', 'rebecca', 'nexora', 'wg_mate'], true)) {
        return 'token';
    }
    if (in_array($type, ['marzban', 'marzneshin', 'ibsng', 'mikrotik'], true)) {
        return 'user_pass';
    }
    return 'none';
}

/**
 * Admin detail DTO for one panel: the non-secret summary plus operational
 * settings, masked credentials, read-only prices and stored inbound/proxy
 * presence. Raw credential columns never leave this builder.
 */
function mini_admin_panel_detail_dto(array $row): array
{
    $prices = [];
    foreach (['priceextravolume', 'pricecustomvolume', 'pricecustomtime', 'priceextratime', 'mainvolume', 'maxvolume', 'maintime', 'maxtime', 'customvolume'] as $priceColumn) {
        $prices[$priceColumn] = json_decode((string) ($row[$priceColumn] ?? ''), true);
    }
    $storedInbounds = json_decode((string) ($row['inbounds'] ?? ''), true);

    return array_merge(mini_admin_panel_dto($row), [
        'display_order' => (int) ($row['display_order'] ?? 0),
        'sublink' => (string) ($row['sublink'] ?? ''),
        'config' => (string) ($row['config'] ?? ''),
        'conecton' => (string) ($row['conecton'] ?? ''),
        'TestAccount' => (string) ($row['TestAccount'] ?? ''),
        'limit_panel' => (string) ($row['limit_panel'] ?? ''),
        'Methodextend' => (string) ($row['Methodextend'] ?? ''),
        'status_extend' => (string) ($row['status_extend'] ?? ''),
        'subvip' => (string) ($row['subvip'] ?? ''),
        'changeloc' => (string) ($row['changeloc'] ?? ''),
        'version_panel' => (string) ($row['version_panel'] ?? ''),
        'on_hold_test' => (string) ($row['on_hold_test'] ?? ''),
        'import_sub_status' => (string) ($row['import_sub_status'] ?? ''),
        'extravol_status' => (string) ($row['extravol_status'] ?? ''),
        'extratime_status' => (string) ($row['extratime_status'] ?? ''),
        'time_usertest' => (string) ($row['time_usertest'] ?? ''),
        'val_usertest' => (string) ($row['val_usertest'] ?? ''),
        'inboundstatus' => (string) ($row['inboundstatus'] ?? ''),
        'linksubx_configured' => trim((string) ($row['linksubx'] ?? '')) !== '',
        'credentials' => mini_admin_panel_credentials_dto($row)['fields'],
        'prices' => $prices,
        'inbounds' => ['stored_count' => is_array($storedInbounds) ? count($storedInbounds) : 0],
        'proxies_configured' => trim((string) ($row['proxies'] ?? '')) !== '',
    ]);
}

/**
 * admin_panel_create: add one panel with the bot wizard's defaults
 * (finishAddPanel(), function.php:4258-4306). The credential shape follows the
 * driver type; the initial credential values are written once inside the fixed
 * INSERT and never returned, hinted or logged (spec §B.3).
 */
function mini_admin_panel_create(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $name = trim(htmlspecialchars_decode(mini_scalar_str($data, 'name'), ENT_QUOTES));
    $nameLength = function_exists('mb_strlen') ? mb_strlen($name) : strlen($name);
    if ($name === '' || $nameLength > 100 || containsHtmlMarkup($name)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM marzban_panel WHERE name_panel = :name');
    $stmt->bindValue(':name', $name, PDO::PARAM_STR);
    $stmt->execute();
    if ((int) $stmt->fetchColumn() !== 0) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'name_taken', 'obj' => []]);
        return;
    }

    $type = trim(mini_scalar_str($data, 'type'));
    if (!in_array($type, PanelRegistry::types(), true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $credentialShape = mini_admin_panel_type_credentials($type);

    $urlStored = null;
    $usernameStored = null;
    $passwordStored = null;
    if ($credentialShape !== 'none') {
        $url = normalizePanelUrl(mini_scalar_str($data, 'url'));
        if ($url === '' || strlen($url) > 2000 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $urlStored = $url;
    }
    if ($credentialShape === 'user_pass') {
        $username = trim(mini_scalar_str($data, 'username'));
        if ($username === '' || strlen($username) > 200) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $usernameStored = $username;
    }
    if ($credentialShape === 'user_pass' || $credentialShape === 'token') {
        $password = mini_scalar_str($data, 'password');
        if ($password === '' || strlen($password) > 65535) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $passwordStored = $password;
    }

    // An explicitly sent agent must never degrade to "all": only an absent key
    // means the default. An empty/blank id is rejected.
    $agent = 'all';
    if (array_key_exists('agent', $data)) {
        $agent = trim(mini_scalar_str($data, 'agent'));
        if ($agent === '') {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
    }
    if ($agent !== 'all') {
        if (strlen($agent) > 200) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $stmt = $pdo->prepare('SELECT agent FROM user WHERE id = :agent_id LIMIT 1');
        $stmt->bindValue(':agent_id', $agent, PDO::PARAM_STR);
        $stmt->execute();
        $agentRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($agentRow) || !in_array((string) ($agentRow['agent'] ?? ''), ['n', 'n2'], true)) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
    }

    $status = trim(mini_scalar_str($data, 'status', 'active'));
    if ($status === '') {
        $status = 'active';
    }
    if (!in_array($status, ['active', 'disable'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $namecustom = array_key_exists('namecustom', $data) ? trim(mini_scalar_str($data, 'namecustom')) : 'vpn';
    $namecustomLength = function_exists('mb_strlen') ? mb_strlen($namecustom) : strlen($namecustom);
    if ($namecustomLength > 100) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $methodKey = trim(mini_scalar_str($data, 'method_username', 'numericIdRandom'));
    if ($methodKey === '') {
        $methodKey = 'numericIdRandom';
    }
    if (!in_array($methodKey, usernameMethodKeys(), true) || (mini_admin_username_needs_namecustom($methodKey) && $namecustom === '')) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $versionPanel = trim(mini_scalar_str($data, 'version_panel', '0'));
    if ($versionPanel === '') {
        $versionPanel = '0';
    }
    if (!in_array($versionPanel, ['0', '1'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $importSubStatus = trim(mini_scalar_str($data, 'import_sub_status', 'onimportsub'));
    if ($importSubStatus === '') {
        $importSubStatus = 'onimportsub';
    }
    if (!in_array($importSubStatus, ['onimportsub', 'offimportsub'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $defaultPrice = json_encode(['f' => '4000', 'n' => '4000', 'n2' => '4000']);
    $defaultMain = json_encode(['f' => '1', 'n' => '1', 'n2' => '1']);
    $defaultMax = json_encode(['f' => '1000', 'n' => '1000', 'n2' => '1000']);
    $panelData = [
        'code_panel' => bin2hex(random_bytes(3)),
        'name_panel' => $name,
        'sublink' => 'onsublink',
        'config' => 'offconfig',
        'MethodUsername' => $methodKey,
        'TestAccount' => 'ONTestAccount',
        'status' => $status,
        'limit_panel' => 'unlimited',
        'namecustom' => $namecustom,
        'Methodextend' => 'resetVolumeTime',
        'type' => $type,
        'conecton' => 'offconecton',
        'inboundid' => '1',
        'agent' => $agent,
        'inbound_deactive' => '1',
        'inboundstatus' => 'offinbounddisable',
        'url_panel' => $urlStored,
        'linksubx' => $urlStored,
        'username_panel' => $usernameStored,
        'password_panel' => $passwordStored,
        'time_usertest' => '1',
        'val_usertest' => '100',
        'priceextravolume' => $defaultPrice,
        'priceextratime' => $defaultPrice,
        'pricecustomvolume' => $defaultPrice,
        'pricecustomtime' => $defaultPrice,
        'mainvolume' => $defaultMain,
        'maxvolume' => $defaultMax,
        'maintime' => $defaultMain,
        'maxtime' => $defaultMax,
        'status_extend' => 'on_extend',
        'subvip' => 'offsubvip',
        'changeloc' => 'offchangeloc',
        'customvolume' => json_encode(['f' => '0', 'n' => '0', 'n2' => '0']),
        'on_hold_test' => '1',
        'version_panel' => $versionPanel,
        'import_sub_status' => $importSubStatus,
    ];

    $columns = array_keys($panelData);
    $stmt = $pdo->prepare('INSERT INTO marzban_panel (' . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')');
    foreach ($panelData as $column => $value) {
        if ($value === null) {
            $stmt->bindValue(':' . $column, null, PDO::PARAM_NULL);
        } else {
            $stmt->bindValue(':' . $column, (string) $value, PDO::PARAM_STR);
        }
    }
    $stmt->execute();
    $panelId = (int) $pdo->lastInsertId();

    $stmt = $pdo->prepare('UPDATE marzban_panel SET display_order = id WHERE id = :panel_id');
    $stmt->bindValue(':panel_id', $panelId, PDO::PARAM_INT);
    $stmt->execute();
    clearSelectCache('marzban_panel');

    $stmt = $pdo->prepare('SELECT id, name_panel, code_panel, type, agent, status, MethodUsername, namecustom FROM marzban_panel WHERE id = :panel_id LIMIT 1');
    $stmt->bindValue(':panel_id', $panelId, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    logApiRequest($headers, ['panel_id' => $panelId, 'type' => $type, 'actor_id' => $actorId], 'admin_panel_create');
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => mini_admin_panel_dto($row)]);
}

/**
 * admin_panel_update: non-secret panel settings only. Credentials keep their
 * write-only pair; every written column comes from $writableColumns, and a
 * rename moves invoice and product locations in the same transaction
 * (admin.php:3386-3388).
 */
function mini_admin_panel_update(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $panelId = mini_admin_int_field($data, 'panel_id', 1, 2147483647);
    if ($panelId === null) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $writableColumns = [
        'status' => 'status',
        'agent' => 'agent',
        'display_order' => 'display_order',
        'Methodextend' => 'Methodextend',
        'TestAccount' => 'TestAccount',
        'limit_panel' => 'limit_panel',
        'sublink' => 'sublink',
        'config' => 'config',
        'conecton' => 'conecton',
        'linksubx' => 'linksubx',
        'inboundstatus' => 'inboundstatus',
        'time_usertest' => 'time_usertest',
        'val_usertest' => 'val_usertest',
        'status_extend' => 'status_extend',
        'subvip' => 'subvip',
        'changeloc' => 'changeloc',
        'version_panel' => 'version_panel',
        'on_hold_test' => 'on_hold_test',
        'extravol_status' => 'extravol_status',
        'extratime_status' => 'extratime_status',
        'import_sub_status' => 'import_sub_status',
    ];

    $updates = [];
    $changed = [];
    $newName = null;

    if (array_key_exists('name', $data)) {
        $newName = trim(htmlspecialchars_decode(mini_scalar_str($data, 'name'), ENT_QUOTES));
        $nameLength = function_exists('mb_strlen') ? mb_strlen($newName) : strlen($newName);
        if ($newName === '' || $nameLength > 100 || containsHtmlMarkup($newName)) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $changed[] = 'name';
    }

    $enumFields = [
        'status' => ['active', 'disable'],
        'TestAccount' => ['ONTestAccount', 'OFFTestAccount'],
        'sublink' => ['onsublink', 'offsublink'],
        'config' => ['onconfig', 'offconfig'],
        'conecton' => ['onconecton', 'offconecton'],
        'inboundstatus' => ['oninbounddisable', 'offinbounddisable'],
        'status_extend' => ['on_extend', 'off_extend'],
        'subvip' => ['onsubvip', 'offsubvip'],
        'changeloc' => ['onchangeloc', 'offchangeloc'],
        'version_panel' => ['0', '1'],
        'on_hold_test' => ['0', '1'],
        'extravol_status' => ['onextravol', 'offextravol'],
        'extratime_status' => ['onextratime', 'offextratime'],
        'import_sub_status' => ['onimportsub', 'offimportsub'],
    ];
    foreach ($enumFields as $field => $allowed) {
        if (!array_key_exists($field, $data)) {
            continue;
        }
        $value = trim(mini_scalar_str($data, $field));
        if (!in_array($value, $allowed, true)) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $updates[$field] = $value;
        $changed[] = $field;
    }

    if (array_key_exists('agent', $data)) {
        $value = trim(mini_scalar_str($data, 'agent'));
        if ($value === '' || strlen($value) > 200) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        if ($value !== 'all') {
            $stmt = $pdo->prepare('SELECT agent FROM user WHERE id = :agent_id LIMIT 1');
            $stmt->bindValue(':agent_id', $value, PDO::PARAM_STR);
            $stmt->execute();
            $agentRow = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($agentRow) || !in_array((string) ($agentRow['agent'] ?? ''), ['n', 'n2'], true)) {
                http_response_code(422);
                echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
                return;
            }
        }
        $updates['agent'] = $value;
        $changed[] = 'agent';
    }

    foreach (['display_order', 'time_usertest', 'val_usertest'] as $field) {
        if (!array_key_exists($field, $data)) {
            continue;
        }
        $value = mini_admin_int_field($data, $field, 0, 2147483647);
        if ($value === null) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $updates[$field] = $value;
        $changed[] = $field;
    }

    if (array_key_exists('Methodextend', $data)) {
        $value = trim(mini_scalar_str($data, 'Methodextend'));
        if (!in_array($value, extendMethodKeys(), true)) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $updates['Methodextend'] = $value;
        $changed[] = 'Methodextend';
    }

    if (array_key_exists('limit_panel', $data)) {
        $rawLimit = trim(mini_scalar_str($data, 'limit_panel'));
        if ($rawLimit === 'unlimited' || $rawLimit === 'unlimted') {
            $updates['limit_panel'] = 'unlimited';
        } elseif ($rawLimit !== '' && ctype_digit($rawLimit) && strlen($rawLimit) <= 10 && (int) $rawLimit <= 2147483647) {
            $updates['limit_panel'] = (string) (int) $rawLimit;
        } else {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $changed[] = 'limit_panel';
    }

    if (array_key_exists('linksubx', $data)) {
        $value = trim(mini_scalar_str($data, 'linksubx'));
        if ($value !== '') {
            $value = normalizePanelUrl($value);
            if (strlen($value) > 1000 || filter_var($value, FILTER_VALIDATE_URL) === false) {
                http_response_code(422);
                echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
                return;
            }
        }
        $updates['linksubx'] = $value;
        $changed[] = 'linksubx';
    }

    foreach ($updates as $column => $value) {
        if (!in_array($column, $writableColumns, true)) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
    }
    if ($updates === [] && $newName === null) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id, name_panel FROM marzban_panel WHERE id = :panel_id FOR UPDATE');
        $stmt->bindValue(':panel_id', $panelId, PDO::PARAM_INT);
        $stmt->execute();
        $locked = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($locked)) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }
        $oldName = (string) ($locked['name_panel'] ?? '');
        if ($newName !== null && $newName !== $oldName) {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM marzban_panel WHERE name_panel = :name AND id <> :panel_id');
            $stmt->bindValue(':name', $newName, PDO::PARAM_STR);
            $stmt->bindValue(':panel_id', $panelId, PDO::PARAM_INT);
            $stmt->execute();
            if ((int) $stmt->fetchColumn() !== 0) {
                $pdo->rollBack();
                http_response_code(409);
                echo json_encode(['status' => false, 'msg' => 'name_taken', 'obj' => []]);
                return;
            }
            $stmt = $pdo->prepare('UPDATE invoice SET Service_location = :new WHERE Service_location = :old');
            $stmt->bindValue(':new', $newName, PDO::PARAM_STR);
            $stmt->bindValue(':old', $oldName, PDO::PARAM_STR);
            $stmt->execute();
            $stmt = $pdo->prepare('UPDATE product SET Location = :new WHERE Location = :old');
            $stmt->bindValue(':new', $newName, PDO::PARAM_STR);
            $stmt->bindValue(':old', $oldName, PDO::PARAM_STR);
            $stmt->execute();
            $stmt = $pdo->prepare('UPDATE marzban_panel SET name_panel = :new WHERE id = :id');
            $stmt->bindValue(':new', $newName, PDO::PARAM_STR);
            $stmt->bindValue(':id', $panelId, PDO::PARAM_INT);
            $stmt->execute();
        }
        foreach ($updates as $column => $value) {
            $stmt = $pdo->prepare("UPDATE marzban_panel SET {$column} = :value WHERE id = :panel_id");
            $stmt->bindValue(':value', $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
            $stmt->bindValue(':panel_id', $panelId, PDO::PARAM_INT);
            $stmt->execute();
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    }

    clearSelectCache('marzban_panel');
    $stmt = $pdo->prepare('SELECT id, name_panel, code_panel, type, agent, status, MethodUsername, namecustom, display_order, sublink, config, conecton, TestAccount, limit_panel, Methodextend, status_extend, subvip, changeloc, version_panel, on_hold_test, import_sub_status, extravol_status, extratime_status, time_usertest, val_usertest, inboundstatus, linksubx, url_panel, username_panel, password_panel, secret_code, priceextravolume, pricecustomvolume, pricecustomtime, priceextratime, mainvolume, maxvolume, maintime, maxtime, customvolume, inbounds, proxies FROM marzban_panel WHERE id = :panel_id LIMIT 1');
    $stmt->bindValue(':panel_id', $panelId, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    logApiRequest($headers, ['panel_id' => $panelId, 'fields' => $changed, 'actor_id' => $actorId], 'admin_panel_update');
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => mini_admin_panel_detail_dto($row)]);
}

/**
 * admin_panel_detail: read one panel's full detail DTO by id. Read-only: no
 * writes and no audit, and credentials stay masked through the shared DTO
 * builder (the explicit SELECT includes the credential columns it masks).
 */
function mini_admin_panel_detail(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $panelId = mini_admin_int_field($data, 'panel_id', 1, 2147483647);
    if ($panelId === null) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT id, name_panel, code_panel, type, agent, status, MethodUsername, namecustom, display_order, sublink, config, conecton, TestAccount, limit_panel, Methodextend, status_extend, subvip, changeloc, version_panel, on_hold_test, import_sub_status, extravol_status, extratime_status, time_usertest, val_usertest, inboundstatus, linksubx, url_panel, username_panel, password_panel, secret_code, priceextravolume, pricecustomvolume, pricecustomtime, priceextratime, mainvolume, maxvolume, maintime, maxtime, customvolume, inbounds, proxies FROM marzban_panel WHERE id = :panel_id LIMIT 1');
    $stmt->bindValue(':panel_id', $panelId, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => mini_admin_panel_detail_dto($row)]);
}

/**
 * admin_panel_delete: hard-delete one panel after a typed name confirmation.
 * Invoices keep the panel name as billing history, so a referenced panel is
 * refused with 409 and nothing changes; products are disabled, never deleted;
 * the last active panel is protected. Mirrors admin.php:3514-3560.
 */
function mini_admin_panel_delete(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $panelId = mini_admin_int_field($data, 'panel_id', 1, 2147483647);
    $confirmName = trim(htmlspecialchars_decode(mini_scalar_str($data, 'confirm_name'), ENT_QUOTES));
    if ($panelId === null || $confirmName === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_panel_delete', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $panelName = '';
    $productsDisabled = 0;
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id, name_panel, status FROM marzban_panel WHERE id = :panel_id FOR UPDATE');
        $stmt->bindValue(':panel_id', $panelId, PDO::PARAM_INT);
        $stmt->execute();
        $locked = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($locked)) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
            return;
        }
        $panelName = (string) ($locked['name_panel'] ?? '');
        if ($confirmName !== $panelName) {
            $pdo->rollBack();
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'confirm_mismatch', 'obj' => []]);
            return;
        }

        // Billing history wins: an invoice reference blocks the delete inside
        // the transaction so a concurrent insert cannot slip in.
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM invoice WHERE Service_location = :panel_name');
        $stmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
        $stmt->execute();
        $invoiceRefs = (int) $stmt->fetchColumn();
        if ($invoiceRefs > 0) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['status' => false, 'msg' => 'panel_in_use', 'obj' => ['invoices' => $invoiceRefs]]);
            return;
        }

        if ((string) ($locked['status'] ?? '') === 'active') {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM marzban_panel WHERE status = 'active'");
            $stmt->execute();
            if ((int) $stmt->fetchColumn() === 1) {
                $pdo->rollBack();
                http_response_code(409);
                echo json_encode(['status' => false, 'msg' => 'last_active_panel', 'obj' => []]);
                return;
            }
        }

        $stmt = $pdo->prepare("UPDATE product SET status_product = 'disable' WHERE Location = :panel_name");
        $stmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
        $stmt->execute();
        $productsDisabled = $stmt->rowCount();

        $stmt = $pdo->prepare('DELETE FROM marzban_panel WHERE id = :panel_id');
        $stmt->bindValue(':panel_id', $panelId, PDO::PARAM_INT);
        $stmt->execute();
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin_panel_delete: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['status' => false, 'msg' => 'error', 'obj' => []]);
        return;
    }

    clearSelectCache('marzban_panel');
    clearSelectCache('product');
    logApiRequest($headers, ['panel_id' => $panelId, 'panel_name' => $panelName, 'products_disabled' => $productsDisabled, 'actor_id' => $actorId], 'admin_panel_delete');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['deleted' => true, 'products_disabled' => $productsDisabled]]);
    mini_idempotency_store($pdo, $actorId, 'admin_panel_delete', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * admin_panel_inbounds_get: the stored inbound selection plus the live Marzban
 * catalogue. Only protocol/tag pairs are exposed; proxies contents (which can
 * hold protocol secrets) never leave the driver, and a failed live call
 * degrades to the stored data instead of failing the request.
 */
function mini_admin_panel_inbounds_get(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $panelName = trim(htmlspecialchars_decode(mini_scalar_str($data, 'panel_name'), ENT_QUOTES));
    if ($panelName === '' || strlen($panelName) > 200) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT name_panel, type, inbounds FROM marzban_panel WHERE name_panel = :panel_name LIMIT 1');
    $stmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $storedInbounds = json_decode((string) ($row['inbounds'] ?? ''), true);
    $type = (string) ($row['type'] ?? '');
    $liveSupported = $type === 'marzban';
    $available = null;
    if ($liveSupported) {
        try {
            $live = getinbounds((string) $row['name_panel']);
        } catch (Throwable $e) {
            // The stored selection is still useful: a failed live call must not
            // turn the read into a 502.
            error_log('admin_panel_inbounds_get: ' . $e->getMessage());
            $live = null;
        }
        if (is_array($live)) {
            $available = [];
            foreach (['vless', 'vmess', 'trojan', 'shadowsocks'] as $protocol) {
                $entries = $live[$protocol] ?? null;
                if (!is_array($entries)) {
                    continue;
                }
                $kept = 0;
                foreach ($entries as $entry) {
                    if (!is_array($entry) || !isset($entry['tag']) || !is_scalar($entry['tag'])) {
                        continue;
                    }
                    $available[] = ['protocol' => $protocol, 'tag' => (string) $entry['tag']];
                    if (++$kept >= 200) {
                        break;
                    }
                }
            }
        }
    }

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'panel_name' => (string) $row['name_panel'],
            'type' => $type,
            'inbounds' => is_array($storedInbounds) ? $storedInbounds : null,
            'live_supported' => $liveSupported,
            'available' => $available,
        ],
    ]);
}

/**
 * admin_panel_inbounds_clear: drop the stored inbound selection so the panel
 * falls back to its own defaults. Proxies (protocol credentials) stay: unlike
 * the token API, "clear inbound selection" is not "clear every credential".
 */
function mini_admin_panel_inbounds_clear(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $panelName = trim(htmlspecialchars_decode(mini_scalar_str($data, 'panel_name'), ENT_QUOTES));
    if ($panelName === '' || strlen($panelName) > 200) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_panel_inbounds_clear', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $stmt = $pdo->prepare('SELECT name_panel FROM marzban_panel WHERE name_panel = :panel_name LIMIT 1');
    $stmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->fetchColumn() === false) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('UPDATE marzban_panel SET inbounds = NULL WHERE name_panel = :panel_name');
    $stmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
    $stmt->execute();
    clearSelectCache('marzban_panel');

    logApiRequest($headers, ['panel_name' => $panelName, 'actor_id' => $actorId], 'admin_panel_inbounds_clear');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['cleared' => true]]);
    mini_idempotency_store($pdo, $actorId, 'admin_panel_inbounds_clear', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * admin_panel_delete_options: read-only preflight for the panel delete sheet.
 * Every field has a server source: the panel row, the shared reference
 * inventory, time-based liveness, one reachability probe and the local pair
 * matrix. No write, no audit, no idempotency key.
 */
function mini_admin_panel_delete_options(array $data, string $method): void
{
    global $pdo, $ManagePanel;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $panelId = mini_admin_int_field($data, 'panel_id', 1, 2147483647);
    if ($panelId === null) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT id, name_panel, code_panel, type, status FROM marzban_panel WHERE id = :panel_id LIMIT 1');
    $stmt->bindValue(':panel_id', $panelId, PDO::PARAM_INT);
    $stmt->execute();
    $panel = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($panel)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    $panelName = (string) ($panel['name_panel'] ?? '');

    // Last active guard: the same predicate as the delete engine.
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM marzban_panel WHERE status = 'active'");
    $stmt->execute();
    $lastActiveGuard = strtolower((string) ($panel['status'] ?? '')) === 'active' && (int) $stmt->fetchColumn() === 1;

    $inventory = panelDeleteReferenceInventory($pdo, $panelName);

    // Chunked liveness read: only the columns the time predicate needs, in
    // id order, never the whole invoice table at once.
    $now = time();
    $liveByTime = 0;
    $firstUsername = '';
    $after = null;
    do {
        $sql = 'SELECT id_invoice, username, id_user, time_sell, Service_time, Volume, Status FROM invoice WHERE Service_location = :panel_name';
        if ($after !== null) {
            $sql .= ' AND id_invoice > :after';
        }
        $sql .= ' ORDER BY id_invoice ASC LIMIT 500';
        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
        if ($after !== null) {
            $stmt->bindValue(':after', $after, PDO::PARAM_STR);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            if ($firstUsername === '') {
                $firstUsername = (string) ($row['username'] ?? '');
            }
            if (panelDeleteInvoiceLiveByTime($row, $now)) {
                $liveByTime++;
            }
            $after = (string) ($row['id_invoice'] ?? '');
        }
    } while (count($rows) === 500);

    // Reachability: one DataUser probe on one invoice username. No invoices
    // means nothing to migrate, so the source counts as reachable.
    $invoices = (int) ($inventory['invoices'] ?? 0);
    $reachable = true;
    if ($invoices > 0) {
        // Without a username there is nothing to probe: stay conservative.
        $reachable = false;
        if ($firstUsername !== '') {
            try {
                $panelUser = $ManagePanel->DataUser($panelName, $firstUsername);
                $reachable = is_array($panelUser) && (string) ($panelUser['status'] ?? '') !== 'Unsuccessful';
            } catch (Throwable $e) {
                error_log('admin_panel_delete_options: DataUser failed: ' . $e->getMessage());
            }
        }
    }
    $trafficUnknown = !$reachable && $invoices > 0;

    // Target matrix is local and pure: no HTTP call per target.
    $targets = [];
    $stmt = $pdo->prepare("SELECT id, name_panel, code_panel, type, status, inbounds FROM marzban_panel WHERE status = 'active' AND id <> :panel_id ORDER BY display_order, id");
    $stmt->bindValue(':panel_id', $panelId, PDO::PARAM_INT);
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $target) {
        [$pairOk, $pairReason] = panelMigratePairAllowed($panel, $target);
        $targets[] = [
            'code' => (string) ($target['code_panel'] ?? ''),
            'name' => (string) ($target['name_panel'] ?? ''),
            'type' => (string) ($target['type'] ?? ''),
            'pair_ok' => (bool) $pairOk,
            'reason' => (string) $pairReason,
        ];
    }

    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'panel' => [
                'id' => (int) ($panel['id'] ?? $panelId),
                'name' => $panelName,
                'type' => (string) ($panel['type'] ?? ''),
                'status' => (string) ($panel['status'] ?? ''),
            ],
            'invoices' => $invoices,
            'live_by_time' => $liveByTime,
            'reachable' => $reachable,
            'traffic_unknown' => $trafficUnknown,
            'pending_payments' => (int) ($inventory['payment_pending'] ?? 0) + (int) ($inventory['payment_pending_invoice'] ?? 0) + (int) ($inventory['service_other_pending'] ?? 0),
            'busy' => (int) ($inventory['migrate_claims_active'] ?? 0) + (int) ($inventory['migrate_target_active'] ?? 0),
            'last_active_guard' => $lastActiveGuard,
            'backup_writable' => panelDeleteBackupWritable(),
            'migrate' => [
                'enabled' => mini_admin_panel_migrate_enabled($pdo),
                'targets' => $targets,
            ],
        ],
    ]);
}

/**
 * admin_panel_backup_delete: delete one panel through the shared engine,
 * which guards, backs every removed row up and deletes in one transaction.
 * The engine owns every decision; this handler only gates, validates, maps
 * its code to HTTP and audits the non-secret outcome.
 */
function mini_admin_panel_backup_delete(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $panelId = mini_admin_int_field($data, 'panel_id', 1, 2147483647);
    $confirmName = trim(htmlspecialchars_decode(mini_scalar_str($data, 'confirm_name'), ENT_QUOTES));
    $forceLive = filter_var($data['force_live'] ?? false, FILTER_VALIDATE_BOOLEAN);
    if ($panelId === null || $confirmName === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_panel_backup_delete', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    // Read for the audit line only: the engine locks the row and re-checks
    // the name, and never trusts this value.
    $stmt = $pdo->prepare('SELECT name_panel FROM marzban_panel WHERE id = :panel_id LIMIT 1');
    $stmt->bindValue(':panel_id', $panelId, PDO::PARAM_INT);
    $stmt->execute();
    $panelName = (string) ($stmt->fetchColumn() ?: '');

    $result = panelDeleteExecute($pdo, $panelId, $confirmName, $actorId, $forceLive);
    $code = (string) ($result['code'] ?? 'error');
    if ($code !== 'ok') {
        $status = 500;
        if ($code === 'not_found') {
            $status = 404;
        } elseif ($code === 'confirm_mismatch' || $code === 'invalid') {
            $status = 422;
        } elseif (in_array($code, ['last_active_panel', 'panel_busy', 'pending_payments', 'live_services_remain'], true)) {
            $status = 409;
        }
        http_response_code($status);
        echo json_encode(['status' => false, 'msg' => $code, 'obj' => (array) ($result['obj'] ?? [])]);
        return;
    }

    $obj = (array) ($result['obj'] ?? []);
    $counts = (array) ($obj['counts'] ?? []);
    logApiRequest($headers, [
        'panel_id' => $panelId,
        'panel_name' => $panelName,
        'invoices' => (int) ($counts['invoices'] ?? 0),
        'service_other' => (int) ($counts['service_other'] ?? 0),
        'backup_file' => (string) ($obj['backup_file'] ?? ''),
        'products_disabled' => (int) ($counts['products_disabled'] ?? 0),
        'actor_id' => $actorId,
    ], 'admin_panel_backup_delete');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => $obj]);
    mini_idempotency_store($pdo, $actorId, 'admin_panel_backup_delete', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * admin_panel_migrate_live: one keyed batch of live-service migrations for a
 * panel that is about to be deleted. It migrates only - it never deletes rows -
 * and delegates every decision (target validation, pair rules, liveness,
 * per-item phase/reason) to the shared batch engine, so nothing here
 * reimplements the migrator. The busy pre-check mirrors the delete engine's
 * fresh-claim predicate: a concurrent migration or renewal is never
 * double-processed, and a stale claim (older than CLAIM_TTL) does not block.
 */
function mini_admin_panel_migrate_live(array $data, string $method): void
{
    global $pdo, $headers, $ManagePanel;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    if (!mini_admin_panel_migrate_enabled($pdo)) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'migrate_disabled', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $panelId = mini_admin_int_field($data, 'panel_id', 1, 2147483647);
    $targetCode = mini_admin_panel_migrate_str($data, 'target_code');
    $confirmName = mini_admin_panel_migrate_str($data, 'confirm_name');
    $cursor = mini_admin_panel_migrate_str($data, 'next_cursor');
    $batchId = mini_admin_panel_migrate_str($data, 'batch_id');
    if (
        $panelId === null
        || $targetCode === '' || strlen($targetCode) > 200
        || $confirmName === ''
        || strlen($cursor) > 200
        || ($batchId !== '' && !preg_match('/^[a-f0-9]{32}$/', $batchId))
    ) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_panel_migrate_live', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $stmt = $pdo->prepare('SELECT name_panel FROM marzban_panel WHERE id = :panel_id LIMIT 1');
    $stmt->bindValue(':panel_id', $panelId, PDO::PARAM_INT);
    $stmt->execute();
    $panelName = (string) ($stmt->fetchColumn() ?: '');
    if ($panelName === '') {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    if ($confirmName !== $panelName) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'confirm_mismatch', 'obj' => []]);
        return;
    }

    // Busy pre-check: exactly the delete engine's fresh-claim predicate, in
    // both directions (a claim on this panel's invoices, or another panel's
    // migration already targeting it). Older claims are reclaimable.
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM invoice WHERE (Service_location = :panel_name_source OR migrate_target = :panel_name_target) AND migrate_state IS NOT NULL AND migrate_claimed_at IS NOT NULL AND migrate_claimed_at >= :stale_claim');
    $stmt->bindValue(':panel_name_source', $panelName, PDO::PARAM_STR);
    $stmt->bindValue(':panel_name_target', $panelName, PDO::PARAM_STR);
    $stmt->bindValue(':stale_claim', time() - PanelMigrator::CLAIM_TTL, PDO::PARAM_INT);
    $stmt->execute();
    $busy = (int) $stmt->fetchColumn();
    if ($busy > 0) {
        http_response_code(409);
        echo json_encode(['status' => false, 'msg' => 'panel_busy', 'obj' => ['invoices' => $busy]]);
        return;
    }

    $result = panelDeleteMigrateBatch(
        $pdo,
        mini_admin_panel_migrate_migrator($pdo, $actorId),
        $ManagePanel,
        $panelId,
        $targetCode,
        $actorId,
        ['batch_id' => $batchId, 'next_cursor' => $cursor],
        mini_admin_panel_migrate_batch_size(),
        mini_admin_panel_migrate_flag($data, 'same_server_confirmed'),
        mini_admin_panel_migrate_flag($data, 'rebuild_from_invoice')
    );
    $code = (string) ($result['code'] ?? 'ok');
    if ($code === 'not_found') {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    if ($code === 'target_disabled' || $code === 'pair_blocked') {
        http_response_code(422);
        $obj = [];
        if ($code === 'pair_blocked') {
            $obj['reason'] = (string) ($result['reason'] ?? '');
        }
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => $obj]);
        return;
    }
    // 502 only when the source could not be read and nothing was processed;
    // a partial batch keeps its per-item report in a 200, with reachable false
    // and code source_unreachable so the client stops instead of finishing.
    if ($code === 'source_unreachable' && (int) ($result['processed'] ?? 0) === 0) {
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'source_unreachable', 'obj' => []]);
        return;
    }

    $items = [];
    foreach ((array) ($result['items'] ?? []) as $item) {
        if (!is_array($item)) {
            continue;
        }
        $items[] = mini_admin_panel_migrate_item_dto((string) ($item['id_invoice'] ?? ''), $item);
    }
    $obj = [
        'batch_id' => (string) ($result['batch_id'] ?? $batchId),
        'next_cursor' => (string) ($result['next_cursor'] ?? ''),
        'batch_size' => (int) ($result['batch_size'] ?? mini_admin_panel_migrate_batch_size()),
        'processed' => (int) ($result['processed'] ?? 0),
        'migrated' => (int) ($result['migrated'] ?? 0),
        'skipped' => (int) ($result['skipped'] ?? 0),
        'failed' => (int) ($result['failed'] ?? 0),
        'remaining' => (int) ($result['remaining'] ?? 0),
        'reachable' => (bool) ($result['reachable'] ?? true),
        'code' => $code,
        'items' => $items,
    ];
    logApiRequest($headers, [
        'panel_id' => $panelId,
        'target_code' => $targetCode,
        'batch_id' => $obj['batch_id'],
        'processed' => $obj['processed'],
        'migrated' => $obj['migrated'],
        'failed' => $obj['failed'],
        'actor_id' => $actorId,
    ], 'admin_panel_migrate_live');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => $obj]);
    mini_idempotency_store($pdo, $actorId, 'admin_panel_migrate_live', $idemKey, $responseJson);
    echo $responseJson;
}

/**
 * Write-only gateway credential fields (spec §B.3; inventory §I.17). The
 * outer key is the gateway id accepted by the actions; the inner key and the
 * stored NamePay are identical by design, so this map is the only source
 * of field names for the masked read and the set action.
 */
function mini_admin_gateway_credential_fields(): array
{
    return [
        'variza' => [
            'variza_api_token' => 'variza_api_token',
            'variza_webhook_secret' => 'variza_webhook_secret',
        ],
    ];
}

/**
 * Masked credential DTO for one gateway: every field is {configured, hint}.
 * The seeded '0' sentinel means "not configured" - both runtime consumers
 * treat '' and '0' alike - so a fresh install never claims a secret is set.
 * Raw values never leave this builder.
 */
function mini_admin_gateway_credentials_dto(string $gateway, array $values): array
{
    $fields = [];
    foreach (mini_admin_gateway_credential_fields()[$gateway] as $field => $namePay) {
        $value = (string) ($values[$namePay] ?? '');
        $trimmed = trim($value);
        $configured = $trimmed !== '' && $trimmed !== '0';
        $fields[$field] = [
            'configured' => $configured,
            'hint' => $configured ? mini_admin_secret_hint($value) : '',
        ];
    }
    return ['gateway' => $gateway, 'fields' => $fields];
}

/**
 * Read one gateway family's write-only credentials from PaySetting. Only the
 * catalog's allow-listed NamePay rows are selected; the placeholders are
 * built from that map, never from request input.
 */
function mini_admin_gateway_credentials_read(PDO $pdo, string $gateway): array
{
    $names = array_values(mini_admin_gateway_credential_fields()[$gateway]);
    $placeholders = implode(', ', array_fill(0, count($names), '?'));
    $stmt = $pdo->prepare("SELECT NamePay, ValuePay FROM PaySetting WHERE NamePay IN ({$placeholders})");
    $stmt->execute($names);
    $values = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $values[(string) ($row['NamePay'] ?? '')] = (string) ($row['ValuePay'] ?? '');
    }
    return mini_admin_gateway_credentials_dto($gateway, $values);
}

/**
 * Write one allow-listed PaySetting credential. The bot's own save is a plain
 * UPDATE; on installations that predate this gateway the row can be missing
 * (db/tables seeds only on create), so insert it defensively - the same
 * pattern as panel/settings.php. The NamePay always comes from the catalog,
 * never from request input.
 */
function mini_admin_gateway_credential_write(PDO $pdo, string $namePay, string $value): void
{
    $stmt = $pdo->prepare('UPDATE PaySetting SET ValuePay = :value WHERE NamePay = :namepay');
    $stmt->bindValue(':value', $value, PDO::PARAM_STR);
    $stmt->bindValue(':namepay', $namePay, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->rowCount() > 0) {
        return;
    }
    $check = $pdo->prepare('SELECT COUNT(*) FROM PaySetting WHERE NamePay = :namepay');
    $check->bindValue(':namepay', $namePay, PDO::PARAM_STR);
    $check->execute();
    if ((int) $check->fetchColumn() > 0) {
        return;
    }
    $insert = $pdo->prepare('INSERT IGNORE INTO PaySetting (NamePay, ValuePay) VALUES (:namepay, :value)');
    $insert->bindValue(':namepay', $namePay, PDO::PARAM_STR);
    $insert->bindValue(':value', $value, PDO::PARAM_STR);
    $insert->execute();
}

/** Read one gateway family's write-only credentials as {configured, hint}. */
function mini_admin_gateway_credentials_get(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $gateway = trim(mini_scalar_str($data, 'gateway_name'));
    if ($gateway === '' || strlen($gateway) > 50 || !isset(mini_admin_gateway_credential_fields()[$gateway])) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => mini_admin_gateway_credentials_read($pdo, $gateway)]);
}

/**
 * Write one gateway family's credentials (spec §B.3): per allow-listed field,
 * clear_<field> wins and ignores the submitted value; empty/absent keeps; a
 * mask-prefixed value is rejected. PaySetting.ValuePay is NOT NULL, so a
 * clear stores '' (the runtime "unset" value), never SQL NULL.
 */
function mini_admin_gateway_credentials_set(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $gateway = trim(mini_scalar_str($data, 'gateway_name'));
    if ($gateway === '' || strlen($gateway) > 50 || !isset(mini_admin_gateway_credential_fields()[$gateway])) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $writes = [];
    $cleared = [];
    foreach (mini_admin_gateway_credential_fields()[$gateway] as $field => $namePay) {
        if (filter_var($data['clear_' . $field] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $writes[$namePay] = '';
            $cleared[] = $field;
            continue;
        }
        if (!array_key_exists($field, $data)) {
            continue;
        }
        $raw = $data[$field];
        if (!is_string($raw) && !is_int($raw) && !is_float($raw)) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $value = trim((string) $raw);
        if ($value === '') {
            continue;
        }
        if (str_starts_with($value, '••••')) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        if (strlen($value) > 4096) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $writes[$namePay] = $value;
    }

    foreach ($writes as $namePay => $value) {
        mini_admin_gateway_credential_write($pdo, $namePay, $value);
    }
    if ($writes !== []) {
        clearSelectCache('PaySetting');
        logApiRequest($headers, ['gateway' => $gateway, 'fields' => array_keys($writes), 'cleared' => $cleared, 'actor_id' => $actorId], 'admin_gateway_credentials_set');
    }

    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => mini_admin_gateway_credentials_read($pdo, $gateway)]);
}

/**
 * Agent-bot credential inventory (spec §B.3; inventory §I.17). A list, not a
 * field => column map, because the column names are the field names. Only
 * mini_admin_agent_credential_write_fields() accepts a write in this slice.
 */
function mini_admin_agent_credential_fields(): array
{
    return ['bot_token', 'webhook_secret'];
}

/**
 * Fields this slice accepts on write. bot_token is inventory-only: replacing
 * it re-provisions the bot (getme, vpnbot config, invoice.bottype), owned by
 * 2E4 agent-bot management.
 */
function mini_admin_agent_credential_write_fields(): array
{
    return ['webhook_secret'];
}

/**
 * One agent bot's masked credential inventory: every field is
 * {configured, hint}. Raw bot_token/webhook_secret values never leave this
 * builder. botsaz has no '0' sentinel; '' is unset (as in mini_agent_overview).
 */
function mini_admin_agent_credentials_dto(array $row): array
{
    $fields = [];
    foreach (mini_admin_agent_credential_fields() as $column) {
        $value = (string) ($row[$column] ?? '');
        $configured = trim($value) !== '';
        $fields[$column] = [
            'configured' => $configured,
            'hint' => $configured ? mini_admin_secret_hint($value) : '',
        ];
    }
    return [
        'agent_id' => (string) ($row['id_user'] ?? ''),
        'bot_username' => (string) ($row['username'] ?? ''),
        'fields' => $fields,
    ];
}

/**
 * Every agent bot's write-only credentials as {configured, hint}. Columns come
 * from the inventory map; the 500 cap is defensive (no pagination yet).
 */
function mini_admin_agent_credentials_read(PDO $pdo): array
{
    $stmt = $pdo->prepare('SELECT id_user, username, bot_token, webhook_secret FROM botsaz ORDER BY id ASC LIMIT 500');
    $stmt->execute();
    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = mini_admin_agent_credentials_dto($row);
    }
    return ['items' => $items];
}

/** Read every agent bot's write-only credentials as {configured, hint}. */
function mini_admin_agent_credentials_get(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => mini_admin_agent_credentials_read($pdo)]);
}

/**
 * Write one agent bot's credentials (spec §B.3): clear_<field> wins and
 * ignores the submitted value; empty/absent keeps; a mask-prefixed value is
 * rejected. bot_token is inventory-only (a token replacement re-provisions the
 * bot), so it is refused rather than silently ignored. A new webhook secret is
 * pushed to Telegram; on failure the previous secret is restored so the
 * still-registered webhook keeps verifying. A clear stores '' and self-heals
 * on the next request through ensureAgentWebhookSecret().
 */
function mini_admin_agent_credentials_set(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $agentId = trim(mini_scalar_str($data, 'agent_id'));
    if ($agentId === '' || strlen($agentId) > 200 || !ctype_digit($agentId)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT id, id_user, username, bot_token, webhook_secret FROM botsaz WHERE id_user = :agent_id ORDER BY id ASC LIMIT 1');
    $stmt->bindValue(':agent_id', $agentId, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }

    if (array_key_exists('bot_token', $data) || array_key_exists('clear_bot_token', $data)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $writes = [];
    $cleared = [];
    foreach (mini_admin_agent_credential_write_fields() as $field) {
        if (filter_var($data['clear_' . $field] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $writes[$field] = '';
            $cleared[] = $field;
            continue;
        }
        if (!array_key_exists($field, $data)) {
            continue;
        }
        $raw = $data[$field];
        if (!is_string($raw) && !is_int($raw) && !is_float($raw)) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $value = trim((string) $raw);
        if ($value === '') {
            continue;
        }
        if (str_starts_with($value, '••••')) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        if (strlen($value) > 200) {
            http_response_code(422);
            echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
            return;
        }
        $writes[$field] = $value;
    }

    if ($writes !== []) {
        $oldSecret = (string) ($row['webhook_secret'] ?? '');
        $newSecret = (string) $writes['webhook_secret'];
        // Address the row by primary key: botsaz.id_user is not unique.
        $stmt = $pdo->prepare('UPDATE botsaz SET webhook_secret = :secret WHERE id = :id');
        $stmt->bindValue(':secret', $newSecret, PDO::PARAM_STR);
        $stmt->bindValue(':id', (int) $row['id'], PDO::PARAM_INT);
        $stmt->execute();
        clearSelectCache('botsaz');
        if ($newSecret !== '') {
            $hook = setAgentWebhook((string) $row['bot_token'], (string) $row['id_user'], (string) $row['username'], $newSecret);
            if (!is_array($hook) || empty($hook['ok'])) {
                // Telegram still holds the old URL, so restore the old secret -
                // unless a concurrent save already replaced it (the condition).
                $restore = $pdo->prepare('UPDATE botsaz SET webhook_secret = :secret WHERE id = :id AND webhook_secret = :expected');
                $restore->bindValue(':secret', $oldSecret, PDO::PARAM_STR);
                $restore->bindValue(':id', (int) $row['id'], PDO::PARAM_INT);
                $restore->bindValue(':expected', $newSecret, PDO::PARAM_STR);
                $restore->execute();
                clearSelectCache('botsaz');
                http_response_code(502);
                echo json_encode(['status' => false, 'msg' => 'webhook_failed', 'obj' => []]);
                return;
            }
        }
        logApiRequest($headers, ['agent_id' => (string) $row['id_user'], 'fields' => array_keys($writes), 'cleared' => $cleared, 'actor_id' => $actorId], 'admin_agent_credentials_set');
    }

    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => mini_admin_agent_credentials_read($pdo)]);
}

/**
 * The 13 semantic button keys of the main menu, in menu order. This is the
 * only source of accepted button texts for the keyboard editor.
 */
function mini_admin_keyboard_catalog(): array
{
    return [
        'text_sell', 'text_extend', 'text_usertest', 'text_wheel_luck',
        'text_Purchased_services', 'accountwallet', 'text_affiliates',
        'text_Tariff_list', 'text_support', 'text_help',
        'text_agentpanel', 'text_requestagent', 'text_importsub',
    ];
}

/** Catalog key to lang textbot key, mirroring keyboard.php and api/keyboard.php. */
function mini_admin_keyboard_label_keys(): array
{
    return [
        'text_sell' => 'sell',
        'text_extend' => 'extend',
        'text_usertest' => 'userTest',
        'text_wheel_luck' => 'wheelLuck',
        'text_Purchased_services' => 'purchasedServices',
        'accountwallet' => 'accountWallet',
        'text_affiliates' => 'affiliates',
        'text_Tariff_list' => 'tariffList',
        'text_support' => 'support',
        'text_help' => 'help',
        'text_agentpanel' => 'agentPanel',
        'text_requestagent' => 'requestAgent',
        'text_importsub' => 'importSub',
    ];
}

/**
 * Display labels for the catalog in one of the four bot languages, resolved
 * exactly as the rendered menu resolves them (lang file + overrides). An
 * unknown lang falls back to fa here; the GET handler rejects it with 422.
 */
function mini_admin_keyboard_labels(string $lang): array
{
    if (!in_array($lang, ['fa', 'en', 'ru', 'zh'], true)) {
        $lang = 'fa';
    }
    $langData = require __DIR__ . '/../lang/' . $lang . '.php';
    if (is_array($langData)) {
        bottext_apply_overrides($langData, $lang);
    } else {
        $langData = [];
    }
    $labels = [];
    foreach (mini_admin_keyboard_label_keys() as $key => $textKey) {
        $label = $langData['textbot'][$textKey] ?? '';
        $labels[$key] = is_string($label) && $label !== '' ? $label : $key;
    }
    return $labels;
}

/** Structural caps of the keyboard layout; far above the 13-button reality. */
function mini_admin_keyboard_limits(): array
{
    return ['max_rows' => 13, 'max_buttons_per_row' => 8, 'max_buttons' => 32, 'max_json_bytes' => 4096];
}

/**
 * Defensive decode of a stored keyboard document. Invalid JSON never throws:
 * it yields an empty layout with valid=false so the editor can overwrite it.
 * Top-level keys other than keyboard and extra keys of retained buttons (for
 * example style) are preserved.
 */
function mini_admin_keyboard_decode(string $raw): array
{
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return ['rows' => [], 'extras' => [], 'button_extras' => [], 'valid' => false];
    }
    $layout = $decoded['keyboard'] ?? null;
    $rows = [];
    $buttonExtras = [];
    $seen = [];
    foreach (is_array($layout) ? $layout : [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $texts = [];
        foreach ($row as $button) {
            if (!is_array($button) || !isset($button['text']) || !is_string($button['text']) || $button['text'] === '') {
                continue;
            }
            $text = $button['text'];
            $texts[] = $text;
            if (!isset($seen[$text])) {
                $seen[$text] = true;
                $extra = $button;
                unset($extra['text']);
                if ($extra !== []) {
                    $buttonExtras[$text] = $extra;
                }
            }
        }
        if ($texts !== []) {
            $rows[] = $texts;
        }
    }
    $extras = $decoded;
    unset($extras['keyboard']);
    return [
        'rows' => $rows,
        'extras' => $extras,
        'button_extras' => $buttonExtras,
        'valid' => is_array($layout),
    ];
}

/** Canonical default layout: the setting seed, not api/settings.php's drifted constant. */
function mini_admin_keyboard_default_rows(): array
{
    $definition = require __DIR__ . '/../db/tables/setting.php';
    return mini_admin_keyboard_decode((string) ($definition['seedOnCreate'][0]['keyboardmain'] ?? ''))['rows'];
}

/**
 * Read DTO for the keyboard editor: the stored structure only. No other
 * setting column and no credential ever enters it.
 */
function mini_admin_keyboard_dto(array $row, string $lang): array
{
    $decoded = mini_admin_keyboard_decode((string) ($row['keyboardmain'] ?? ''));
    $labels = mini_admin_keyboard_labels($lang);
    $known = [];
    $catalog = [];
    foreach (mini_admin_keyboard_catalog() as $key) {
        $known[$key] = true;
        $catalog[] = ['key' => $key, 'label' => (string) ($labels[$key] ?? $key)];
    }
    $rows = [];
    $legacy = [];
    foreach ($decoded['rows'] as $rowTexts) {
        $kept = [];
        foreach ($rowTexts as $text) {
            if (isset($known[$text])) {
                $kept[] = $text;
            } else {
                $legacy[$text] = $text;
            }
        }
        if ($kept !== []) {
            $rows[] = $kept;
        }
    }
    return [
        'rows' => $rows,
        'legacy' => array_values($legacy),
        'catalog' => $catalog,
        'defaults' => mini_admin_keyboard_default_rows(),
        'limits' => mini_admin_keyboard_limits(),
        'valid' => $decoded['valid'],
        'inline_mode' => (string) ($row['inlinebtnmain'] ?? '') === 'oninline',
    ];
}

/** Read the keyboard-relevant setting columns; null when the single row is absent. */
function mini_admin_keyboard_read(PDO $pdo, string $lang): ?array
{
    $stmt = $pdo->prepare('SELECT keyboardmain, inlinebtnmain FROM setting LIMIT 1');
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? mini_admin_keyboard_dto($row, $lang) : null;
}

/**
 * Validate a submitted keyboard layout: a non-empty list of non-empty rows of
 * unique catalog keys within every structural cap. Returns the normalized
 * list<list<string>> or null; arbitrary text is never accepted.
 */
function mini_admin_keyboard_validate($input): ?array
{
    $limits = mini_admin_keyboard_limits();
    if (!is_array($input) || $input === [] || !array_is_list($input) || count($input) > $limits['max_rows']) {
        return null;
    }
    $catalog = mini_admin_keyboard_catalog();
    $seen = [];
    $total = 0;
    $rows = [];
    foreach ($input as $row) {
        if (!is_array($row) || $row === [] || !array_is_list($row) || count($row) > $limits['max_buttons_per_row']) {
            return null;
        }
        $buttons = [];
        foreach ($row as $button) {
            if (!is_string($button) || !in_array($button, $catalog, true) || isset($seen[$button])) {
                return null;
            }
            $seen[$button] = true;
            $total++;
            $buttons[] = $button;
        }
        $rows[] = $buttons;
    }
    return $total > $limits['max_buttons'] ? null : $rows;
}

/** Read the keyboard editor DTO in one bot language; reads are never audited. */
function admin_keyboard_get(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $lang = trim(mini_scalar_str($data, 'lang'));
    if ($lang === '') {
        $lang = 'fa';
    }
    if (!in_array($lang, ['fa', 'en', 'ru', 'zh'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $keyboard = mini_admin_keyboard_read($pdo, $lang);
    if ($keyboard === null) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => $keyboard]);
}

/**
 * Replace the main-menu keyboard with a validated layout. Only
 * setting.keyboardmain is written, by one literal prepared statement; the
 * persisted document keeps unknown top-level keys and the extra keys (style
 * and so on) of retained buttons. The audit carries counts and the actor id,
 * never the layout text or an encoded payload.
 */
function admin_keyboard_set(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $lang = trim(mini_scalar_str($data, 'lang'));
    if ($lang === '') {
        $lang = 'fa';
    }
    if (!in_array($lang, ['fa', 'en', 'ru', 'zh'], true)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $stmt = $pdo->prepare('SELECT keyboardmain FROM setting LIMIT 1');
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    $decoded = mini_admin_keyboard_decode((string) ($row['keyboardmain'] ?? ''));
    $limits = mini_admin_keyboard_limits();
    $rows = mini_admin_keyboard_validate($data['keyboard'] ?? null);
    if ($rows === null) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $layout = [];
    $total = 0;
    foreach ($rows as $rowTexts) {
        $rowLayout = [];
        foreach ($rowTexts as $text) {
            $button = ['text' => $text];
            if (isset($decoded['button_extras'][$text]) && is_array($decoded['button_extras'][$text])) {
                $button += $decoded['button_extras'][$text];
            }
            $rowLayout[] = $button;
            $total++;
        }
        $layout[] = $rowLayout;
    }
    $layoutJson = json_encode($layout, JSON_UNESCAPED_UNICODE);
    if ($layoutJson === false || strlen($layoutJson) > $limits['max_json_bytes']) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $payload = $decoded['extras'];
    $payload['keyboard'] = $layout;
    $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if ($encoded === false || strlen($encoded) > $limits['max_json_bytes']) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $stmt = $pdo->prepare('UPDATE setting SET keyboardmain = :keyboardmain');
    $stmt->bindValue(':keyboardmain', $encoded, PDO::PARAM_STR);
    $stmt->execute();
    clearSelectCache('setting');
    logApiRequest($headers, ['rows' => count($rows), 'buttons' => $total, 'actor_id' => $actorId], 'admin_keyboard_set');
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => mini_admin_keyboard_read($pdo, $lang) ?? []]);
}

/** Panel-migrate gate: read-only setting probe; any failure keeps the tool off. */
function mini_admin_panel_migrate_enabled(PDO $pdo): bool
{
    try {
        $stmt = $pdo->prepare('SELECT panel_migrate_status FROM setting LIMIT 1');
        $stmt->execute();
        return ((string) ($stmt->fetchColumn() ?? '0')) === '1';
    } catch (Throwable $e) {
        return false;
    }
}

function mini_admin_panel_migrate_batch_size(): int
{
    return 20;
}

function mini_admin_panel_migrate_panel_dto(array $row): array
{
    return [
        'name' => (string) ($row['name_panel'] ?? ''),
        'code' => (string) ($row['code_panel'] ?? ''),
        'type' => (string) ($row['type'] ?? ''),
        'status' => (string) ($row['status'] ?? ''),
    ];
}

function mini_admin_panel_migrate_panels(PDO $pdo): array
{
    $stmt = $pdo->prepare('SELECT name_panel, code_panel, type, status FROM marzban_panel ORDER BY display_order, id');
    $stmt->execute();
    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = mini_admin_panel_migrate_panel_dto($row);
    }
    return $items;
}

function mini_admin_panel_migrate_status_dto(bool $enabled, array $panels): array
{
    return [
        'enabled' => $enabled,
        'batch_size' => mini_admin_panel_migrate_batch_size(),
        'panels' => $panels,
    ];
}

/** Read-only migrate status: gate state, batch size and the non-secret panel picker. */
function admin_panel_migrate_status(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => mini_admin_panel_migrate_status_dto(mini_admin_panel_migrate_enabled($pdo), mini_admin_panel_migrate_panels($pdo))]);
}

/** Migrate POST fields were HTML-escaped by sanitize_recursive: decode and trim. */
function mini_admin_panel_migrate_str(array $data, string $key): string
{
    return trim(htmlspecialchars_decode(mini_scalar_str($data, $key), ENT_QUOTES));
}

function mini_admin_panel_migrate_flag(array $data, string $key): bool
{
    $value = $data[$key] ?? null;
    return is_scalar($value) && filter_var($value, FILTER_VALIDATE_BOOLEAN);
}

/** One migrated invoice, reduced to the frozen non-secret field set. */
function mini_admin_panel_migrate_item_dto(string $idInvoice, array $result): array
{
    return [
        'id_invoice' => $idInvoice,
        'phase' => (string) ($result['phase'] ?? ''),
        'reason' => (string) ($result['reason'] ?? ''),
        'ok' => !empty($result['ok']),
        'source_removed' => !empty($result['source_removed']),
    ];
}

/** Engine reason -> [HTTP status, stable envelope message]. */
function mini_admin_panel_migrate_failure(string $reason): array
{
    if ($reason === 'invoice_not_found') {
        return [404, 'not_found'];
    }
    if ($reason === 'in_progress') {
        return [409, 'conflict'];
    }
    if (in_array($reason, [
        'incompatible_pair',
        'manualsale_blocked',
        'unsupported_type',
        'target_no_inbounds',
        'target_disabled',
        'on_hold_blocked',
        'status_blocked',
        'same_server_requires_confirm',
    ], true)) {
        return [422, 'invalid'];
    }
    return [502, 'migrate_failed'];
}

/** Build the shipped engine with the panel-style notifier, reporting to the acting admin. */
function mini_admin_panel_migrate_migrator(PDO $pdo, string $actorId): PanelMigrator
{
    global $ManagePanel;

    $logger = static function ($message): void {
        error_log('miniapp panel_migrate: ' . (is_string($message) ? $message : 'operation failed'));
    };
    $notifier = static function (array $payload) use ($actorId): void {
        try {
            $lang = 'fa';
            if (!empty($payload['id_user'])) {
                $userRow = select("user", "lang", "id", $payload['id_user'], "select");
                if (is_array($userRow) && !empty($userRow['lang']) && is_file(dirname(__DIR__) . '/lang/' . $userRow['lang'] . '.php')) {
                    $lang = (string) $userRow['lang'];
                }
            }
            $texts = languagechange(dirname(__DIR__), $lang);
            $template = (string) ($texts['users']['panelMigrated']['notice'] ?? '');
            if ($template !== '' && !empty($payload['id_user'])) {
                $remaining = !empty($payload['remaining_bytes'])
                    ? formatBytes((int) $payload['remaining_bytes'])
                    : (string) ($texts['common']['labels']['unlimitedShort'] ?? '—');
                $expiry = !empty($payload['expire']) ? locale_date((int) $payload['expire']) : (string) ($texts['users']['status']['unlimited'] ?? '—');
                $message = sprintf($template, (string) ($payload['to_panel'] ?? ''), $remaining, $expiry, (string) ($payload['subscription_url'] ?? ''));
                sendmessage($payload['id_user'], $message, null, 'HTML');
            }
            $adminTexts = languagechange(dirname(__DIR__), 'fa');
            $reportTemplate = (string) ($adminTexts['panel']['panelMigrateReportLine'] ?? '');
            if ($reportTemplate !== '') {
                $remaining = !empty($payload['remaining_bytes']) ? formatBytes((int) $payload['remaining_bytes']) : '—';
                $expiry = !empty($payload['expire']) ? date('Y/m/d', (int) $payload['expire']) : '—';
                sendmessage($actorId, sprintf($reportTemplate, (string) ($payload['username'] ?? ''), (string) ($payload['to_panel'] ?? ''), $remaining, $expiry), null, 'HTML');
            }
        } catch (Throwable $e) {
            error_log('miniapp panel_migrate notify failed: ' . $e->getMessage());
        }
    };

    return new PanelMigrator($ManagePanel, $pdo, $logger, $notifier);
}

/** Migrate one invoice: gated, keyed, metadata-only audit, store-then-echo. */
function admin_panel_migrate_single(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    if (!mini_admin_panel_migrate_enabled($pdo)) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'migrate_disabled', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_panel_migrate_single', $idemKey);
    if ($idem['state'] === 'replay') {
        // Only successful migrations are stored, so a replay is always a 200.
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $idInvoice = mini_admin_panel_migrate_str($data, 'id_invoice');
    $targetCode = mini_admin_panel_migrate_str($data, 'target_code');
    if ($idInvoice === '' || strlen($idInvoice) > 200 || $targetCode === '' || strlen($targetCode) > 200) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $sameServer = mini_admin_panel_migrate_flag($data, 'same_server_confirmed');
    $token = bin2hex(random_bytes(16));
    $result = mini_admin_panel_migrate_migrator($pdo, $actorId)->migrate($idInvoice, $targetCode, $actorId, $token, ['same_server_confirmed' => $sameServer]);
    $item = mini_admin_panel_migrate_item_dto($idInvoice, $result);
    if (!$item['ok']) {
        [$httpStatus, $code] = mini_admin_panel_migrate_failure($item['reason']);
        http_response_code($httpStatus);
        echo json_encode(['status' => false, 'msg' => $code, 'obj' => $item]);
        return;
    }
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => $item]);
    logApiRequest($headers, ['id_invoice' => $idInvoice, 'target_code' => $targetCode, 'phase' => $item['phase'], 'actor_id' => $actorId], 'admin_panel_migrate_single');
    mini_idempotency_store($pdo, $actorId, 'admin_panel_migrate_single', $idemKey, $responseJson);
    echo $responseJson;
}

/** Resolve a migrate pair: distinct, existing codes; returns the source panel name or null. */
function mini_admin_panel_migrate_pair_source(PDO $pdo, string $fromCode, string $toCode): ?string
{
    if ($fromCode === '' || $toCode === '' || $fromCode === $toCode) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT name_panel FROM marzban_panel WHERE code_panel = :from_code LIMIT 1');
    $stmt->bindValue(':from_code', $fromCode, PDO::PARAM_STR);
    $stmt->execute();
    $sourceName = $stmt->fetchColumn();
    if (!is_string($sourceName) || $sourceName === '') {
        return null;
    }
    $stmt = $pdo->prepare('SELECT 1 FROM marzban_panel WHERE code_panel = :to_code LIMIT 1');
    $stmt->bindValue(':to_code', $toCode, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->fetchColumn() === false) {
        return null;
    }
    return $sourceName;
}

/** Read-only bulk preview: counts plus the first 200 planned rows; no key, no writes. */
function admin_panel_migrate_bulk_dry_run(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    if (!mini_admin_panel_migrate_enabled($pdo)) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'migrate_disabled', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $fromCode = mini_admin_panel_migrate_str($data, 'from_code');
    $toCode = mini_admin_panel_migrate_str($data, 'to_code');
    $rebuild = mini_admin_panel_migrate_flag($data, 'rebuild_from_invoice');
    if (mini_admin_panel_migrate_pair_source($pdo, $fromCode, $toCode) === null) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $dry = mini_admin_panel_migrate_migrator($pdo, $actorId)->bulkDryRun($fromCode, $toCode, $rebuild);
    $items = is_array($dry['items'] ?? null) ? $dry['items'] : [];
    echo json_encode([
        'status' => true,
        'msg' => 'Successful',
        'obj' => [
            'eligible' => (int) ($dry['eligible'] ?? 0),
            'blocked_incompatible' => (int) ($dry['blocked_incompatible'] ?? 0),
            'blocked_status' => (int) ($dry['blocked_status'] ?? 0),
            'source_unreachable' => (int) ($dry['source_unreachable'] ?? 0),
            'duplicate_on_target' => (int) ($dry['duplicate_on_target'] ?? 0),
            'items_total' => count($items),
            'items' => array_slice($items, 0, 200),
        ],
    ]);
}

/** One keyed 20-row migration batch: cursor continuation, stable batch id, store-then-echo. */
function admin_panel_migrate_bulk_run(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    if (!mini_admin_panel_migrate_enabled($pdo)) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'migrate_disabled', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_panel_migrate_bulk_run', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $fromCode = mini_admin_panel_migrate_str($data, 'from_code');
    $toCode = mini_admin_panel_migrate_str($data, 'to_code');
    $sourceName = mini_admin_panel_migrate_pair_source($pdo, $fromCode, $toCode);
    if ($sourceName === null) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $cursor = mini_admin_panel_migrate_str($data, 'next_cursor');
    $batchId = mini_admin_panel_migrate_str($data, 'batch_id');
    if (strlen($cursor) > 200 || ($batchId !== '' && !preg_match('/^[a-f0-9]{32}$/', $batchId))) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $rebuild = mini_admin_panel_migrate_flag($data, 'rebuild_from_invoice');
    $sameServer = mini_admin_panel_migrate_flag($data, 'same_server_confirmed');

    $stmt = $pdo->prepare('SELECT id_invoice FROM invoice WHERE Service_location = :source ORDER BY time_sell ASC, id_invoice ASC');
    $stmt->bindValue(':source', $sourceName, PDO::PARAM_STR);
    $stmt->execute();
    $ids = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN, 0) as $id) {
        $ids[] = (string) $id;
    }
    $start = 0;
    if ($cursor !== '') {
        $pos = array_search($cursor, $ids, true);
        $start = $pos === false ? 0 : $pos + 1;
    }
    $batch = array_slice($ids, $start, mini_admin_panel_migrate_batch_size());
    $nextCursor = count($ids) > $start + mini_admin_panel_migrate_batch_size() ? (string) end($batch) : '';
    if ($batchId === '') {
        $batchId = bin2hex(random_bytes(16));
    }

    $migrator = mini_admin_panel_migrate_migrator($pdo, $actorId);
    $results = [];
    $done = 0;
    $failed = 0;
    foreach ($batch as $idInvoice) {
        $result = $migrator->migrate($idInvoice, $toCode, $actorId, bin2hex(random_bytes(16)), [
            'rebuild_from_invoice' => $rebuild,
            'same_server_confirmed' => $sameServer,
            'batch_id' => $batchId,
        ]);
        $item = mini_admin_panel_migrate_item_dto($idInvoice, $result);
        if ($item['ok']) {
            $done++;
        } else {
            $failed++;
        }
        $results[] = $item;
    }

    $batchResponse = [
        'batch_id' => $batchId,
        'next_cursor' => $nextCursor,
        'batch_size' => mini_admin_panel_migrate_batch_size(),
        'processed' => count($results),
        'done' => $done,
        'failed' => $failed,
        'auto_rebuild' => 0,
        'results' => $results,
    ];
    logApiRequest($headers, ['batch_id' => $batchId, 'from_code' => $fromCode, 'to_code' => $toCode, 'processed' => count($results), 'done' => $done, 'failed' => $failed, 'actor_id' => $actorId], 'admin_panel_migrate_bulk_run');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => $batchResponse]);
    mini_idempotency_store($pdo, $actorId, 'admin_panel_migrate_bulk_run', $idemKey, $responseJson);
    echo $responseJson;
}

/** Whether a panel code exists; the retry target must be a real panel. */
function mini_admin_panel_migrate_panel_exists(PDO $pdo, string $code): bool
{
    $stmt = $pdo->prepare('SELECT 1 FROM marzban_panel WHERE code_panel = :code LIMIT 1');
    $stmt->bindValue(':code', $code, PDO::PARAM_STR);
    $stmt->execute();
    return $stmt->fetchColumn() !== false;
}

/**
 * The frozen retry scan: the latest panel_migrate audit row per invoice of one
 * batch, skipping the terminal phases, with the original token reused and the
 * rebuild flag derived from source_removed. A batch id filter is mandatory -
 * without it the latest row of every invoice ever migrated would be retried.
 */
function mini_admin_panel_migrate_retry_items(PDO $pdo, string $batchId): array
{
    $stmt = $pdo->prepare("SELECT value FROM service_other WHERE type = 'panel_migrate' ORDER BY id ASC");
    $stmt->execute();
    $lastByInvoice = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $decoded = json_decode((string) ($row['value'] ?? ''), true);
        if (!is_array($decoded) || $batchId === '' || (string) ($decoded['batch'] ?? '') !== $batchId) {
            continue;
        }
        // Latest attempt per invoice wins, so a crashed 'started' row is
        // retried just like a terminal failure.
        $lastByInvoice[(string) ($decoded['id_invoice'] ?? '')] = $decoded;
    }
    $items = [];
    foreach ($lastByInvoice as $id => $entry) {
        $phase = (string) ($entry['phase'] ?? '');
        if ($phase === 'done' || $phase === 'done_source_orphan') {
            continue;
        }
        if ($id === '') {
            continue;
        }
        $items[] = [
            'id_invoice' => $id,
            'token' => (string) ($entry['token'] ?? ''),
            'rebuild' => !empty($entry['source_removed']),
        ];
    }
    return $items;
}

/** Retry the failed rows of one prior batch: keyed, per-item engine calls, store-then-echo. */
function admin_panel_migrate_bulk_retry(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }
    if (!mini_admin_panel_migrate_enabled($pdo)) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'migrate_disabled', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');

    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $idem = mini_idempotency_claim($pdo, $actorId, 'admin_panel_migrate_bulk_retry', $idemKey);
    if ($idem['state'] === 'replay') {
        http_response_code(200);
        echo $idem['response'];
        return;
    }

    $batchId = mini_admin_panel_migrate_str($data, 'batch_id');
    $toCode = mini_admin_panel_migrate_str($data, 'to_code');
    if (!preg_match('/^[a-f0-9]{32}$/', $batchId) || !mini_admin_panel_migrate_panel_exists($pdo, $toCode)) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $rebuild = mini_admin_panel_migrate_flag($data, 'rebuild_from_invoice');
    $sameServer = mini_admin_panel_migrate_flag($data, 'same_server_confirmed');

    $items = mini_admin_panel_migrate_retry_items($pdo, $batchId);
    $migrator = mini_admin_panel_migrate_migrator($pdo, $actorId);
    $results = [];
    $done = 0;
    $failed = 0;
    $autoRebuild = 0;
    foreach ($items as $item) {
        $itemRebuild = $rebuild || !empty($item['rebuild']);
        if ($itemRebuild && !$rebuild) {
            $autoRebuild++;
        }
        $token = $item['token'] !== '' ? $item['token'] : bin2hex(random_bytes(16));
        $result = $migrator->migrate($item['id_invoice'], $toCode, $actorId, $token, [
            'rebuild_from_invoice' => $itemRebuild,
            'same_server_confirmed' => $sameServer,
            'batch_id' => $batchId,
        ]);
        $dto = mini_admin_panel_migrate_item_dto($item['id_invoice'], $result);
        if ($dto['ok']) {
            $done++;
        } else {
            $failed++;
        }
        $results[] = $dto;
    }

    $batchResponse = [
        'batch_id' => $batchId,
        'next_cursor' => '',
        'batch_size' => mini_admin_panel_migrate_batch_size(),
        'processed' => count($results),
        'done' => $done,
        'failed' => $failed,
        'auto_rebuild' => $autoRebuild,
        'results' => $results,
    ];
    logApiRequest($headers, ['batch_id' => $batchId, 'to_code' => $toCode, 'processed' => count($results), 'done' => $done, 'failed' => $failed, 'auto_rebuild' => $autoRebuild, 'actor_id' => $actorId], 'admin_panel_migrate_bulk_retry');
    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => $batchResponse]);
    mini_idempotency_store($pdo, $actorId, 'admin_panel_migrate_bulk_retry', $idemKey, $responseJson);
    echo $responseJson;
}

/** Trimmed, HTML-decoded scalar string (the POST body was sanitized by sanitize_recursive). */
function mini_admin_node_str(array $data, string $key): string
{
    return trim(htmlspecialchars_decode(mini_scalar_str($data, $key), ENT_QUOTES));
}

/** The selected panel row, explicit non-secret columns only. */
function mini_admin_node_panel(PDO $pdo, string $panelName): ?array
{
    $stmt = $pdo->prepare('SELECT name_panel, code_panel, type, status FROM marzban_panel WHERE name_panel = :panel_name LIMIT 1');
    $stmt->bindValue(':panel_name', $panelName, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

/** Positive node id from a decimal scalar; 0 means invalid. */
function mini_admin_node_id(array $data): int
{
    $raw = $data['node_id'] ?? null;
    if (!is_scalar($raw)) {
        return 0;
    }
    $clean = trim((string) $raw);
    if (preg_match('/^\d{1,18}$/', $clean) !== 1) {
        return 0;
    }
    $id = (int) $clean;
    return $id > 0 ? $id : 0;
}

/**
 * Normalize a raw panel response (CurlRequest shape: status/body[/error]).
 * ok = 2xx without a transport error; gone = HTTP 404; data = decoded array.
 */
function mini_admin_node_call(array $response): array
{
    $status = isset($response['status']) && is_numeric($response['status']) ? (int) $response['status'] : 0;
    $error = is_scalar($response['error'] ?? null) ? trim((string) $response['error']) : '';
    $decoded = json_decode(is_string($response['body'] ?? null) ? $response['body'] : '', true);
    return [
        'ok' => $error === '' && $status >= 200 && $status < 300,
        'gone' => $status === 404,
        'status' => $status,
        'data' => is_array($decoded) ? $decoded : [],
    ];
}

/** Node rows from either {"nodes": [...]} or a bare list; rows without an id are skipped. */
function mini_admin_node_rows(array $payload): array
{
    $rows = isset($payload['nodes']) && is_array($payload['nodes']) ? $payload['nodes'] : $payload;
    $items = [];
    foreach ($rows as $row) {
        if (is_array($row) && isset($row['id'])) {
            $items[] = $row;
        }
    }
    return $items;
}

/** Non-secret list row allow-list. */
function mini_admin_node_summary_dto(array $row): array
{
    return [
        'id' => (int) ($row['id'] ?? 0),
        'name' => (string) ($row['name'] ?? ''),
        'address' => (string) ($row['address'] ?? ''),
        'status' => (string) ($row['status'] ?? ''),
        'message' => (string) ($row['message'] ?? ''),
        'usage_coefficient' => (float) ($row['usage_coefficient'] ?? 0),
        'xray_version' => (string) ($row['xray_version'] ?? ($row['core_version'] ?? '')),
    ];
}

/** Admin node list: the selected Marzban panel's nodes, summary fields only. */
function admin_nodes_list(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $panelName = mini_admin_node_str($data, 'panel_name');
    if ($panelName === '' || strlen($panelName) > 200) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $panel = mini_admin_node_panel($pdo, $panelName);
    if ($panel === null) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    if ((string) ($panel['type'] ?? '') !== 'marzban') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $call = mini_admin_node_call(Get_Nodes($panelName));
    if (!$call['ok']) {
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'panel_error', 'obj' => []]);
        return;
    }
    $nodes = [];
    foreach (mini_admin_node_rows($call['data']) as $row) {
        $nodes[] = mini_admin_node_summary_dto($row);
    }
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['panel_name' => $panelName, 'nodes' => $nodes]]);
}

/** Non-secret detail allow-list; usage values are passed in already normalized. */
function mini_admin_node_detail_dto(array $row, int $uplink, int $downlink, bool $usageAvailable): array
{
    return [
        'id' => (int) ($row['id'] ?? 0),
        'name' => (string) ($row['name'] ?? ''),
        'address' => (string) ($row['address'] ?? ''),
        'port' => (int) ($row['port'] ?? 0),
        'api_port' => (int) ($row['api_port'] ?? 0),
        'status' => (string) ($row['status'] ?? ''),
        'message' => (string) ($row['message'] ?? ''),
        'usage_coefficient' => (float) ($row['usage_coefficient'] ?? 0),
        'xray_version' => (string) ($row['xray_version'] ?? ''),
        'core_version' => (string) ($row['core_version'] ?? ''),
        'uplink' => $uplink,
        'downlink' => $downlink,
        'usage_total' => $uplink + $downlink,
        'usage_available' => $usageAvailable,
    ];
}

/**
 * Uplink/downlink for one node: the node row's lifetime counters when present,
 * otherwise the panel usage endpoint (bot behaviour). A usage failure yields
 * zeroes with usage_available=false instead of failing the whole detail read.
 * @return array{0:int,1:int,2:bool}
 */
function mini_admin_node_usage(string $panelName, int $nodeId, array $node): array
{
    if (isset($node['uplink'])) {
        return [(int) ($node['lifetime_uplink'] ?? $node['uplink']), (int) ($node['lifetime_downlink'] ?? $node['downlink']), true];
    }
    $call = mini_admin_node_call(Get_usage_Nodes($panelName));
    if (!$call['ok']) {
        return [0, 0, false];
    }
    $rows = isset($call['data']['usages']) && is_array($call['data']['usages']) ? $call['data']['usages'] : $call['data'];
    foreach ($rows as $row) {
        if (is_array($row) && (int) ($row['node_id'] ?? 0) === $nodeId) {
            return [(int) ($row['uplink'] ?? 0), (int) ($row['downlink'] ?? 0), true];
        }
    }
    return [0, 0, false];
}

/** Admin node detail: one Marzban node's non-secret fields plus usage. */
function admin_node_detail(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'GET') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be GET', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $panelName = mini_admin_node_str($data, 'panel_name');
    if ($panelName === '' || strlen($panelName) > 200) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $panel = mini_admin_node_panel($pdo, $panelName);
    if ($panel === null) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    if ((string) ($panel['type'] ?? '') !== 'marzban') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $nodeId = mini_admin_node_id($data);
    if ($nodeId === 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $call = mini_admin_node_call(Get_Node($panelName, (string) $nodeId));
    if ($call['gone']) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    if (!$call['ok']) {
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'panel_error', 'obj' => []]);
        return;
    }
    $node = $call['data'];
    if (!isset($node['id'])) {
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'panel_error', 'obj' => []]);
        return;
    }
    [$uplink, $downlink, $usageAvailable] = mini_admin_node_usage($panelName, $nodeId, $node);
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => mini_admin_node_detail_dto($node, $uplink, $downlink, $usageAvailable)]);
}

/**
 * Allow-listed node changes from the request; null = invalid input, [] = none.
 * Only name/address/usage_coefficient are writable - never the id or api_port.
 */
function mini_admin_node_changes(array $data): ?array
{
    $changes = [];
    if (array_key_exists('name', $data)) {
        $name = mini_admin_node_str($data, 'name');
        if ($name === '' || strlen($name) > 200) {
            return null;
        }
        $changes['name'] = $name;
    }
    if (array_key_exists('address', $data)) {
        $address = mini_admin_node_str($data, 'address');
        if ($address === '' || strlen($address) > 255) {
            return null;
        }
        $changes['address'] = $address;
    }
    if (array_key_exists('usage_coefficient', $data)) {
        $raw = $data['usage_coefficient'];
        if (!is_scalar($raw) || !is_numeric($raw)) {
            return null;
        }
        $coefficient = (float) $raw;
        if ($coefficient < 0 || $coefficient > 1000000 || !is_finite($coefficient)) {
            return null;
        }
        $changes['usage_coefficient'] = $coefficient;
    }
    return $changes;
}

/** Admin node update: allow-listed fields only, applied to an existing Marzban node. */
function admin_node_update(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $panelName = mini_admin_node_str($data, 'panel_name');
    if ($panelName === '' || strlen($panelName) > 200) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $panel = mini_admin_node_panel($pdo, $panelName);
    if ($panel === null) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    if ((string) ($panel['type'] ?? '') !== 'marzban') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $nodeId = mini_admin_node_id($data);
    if ($nodeId === 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $exists = mini_admin_node_call(Get_Node($panelName, (string) $nodeId));
    if ($exists['gone']) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    if (!$exists['ok']) {
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'panel_error', 'obj' => []]);
        return;
    }
    $changes = mini_admin_node_changes($data);
    if ($changes === null || $changes === []) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $result = Modifyuser_node($panelName, (string) $nodeId, $changes);
    if (!is_array($result) || !isset($result['id'])) {
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'panel_error', 'obj' => []]);
        return;
    }
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['updated' => true]]);
}

function admin_node_delete(array $data, string $method): void
{
    global $pdo, $headers;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $panelName = mini_admin_node_str($data, 'panel_name');
    if ($panelName === '' || strlen($panelName) > 200) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $panel = mini_admin_node_panel($pdo, $panelName);
    if ($panel === null) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    if ((string) ($panel['type'] ?? '') !== 'marzban') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $nodeId = mini_admin_node_id($data);
    if ($nodeId === 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $idemKey = mini_idempotency_key($data);
    if ($idemKey === '') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'idempotency_key_required', 'obj' => []]);
        return;
    }
    $actorId = (string) ($ctx['user']['id'] ?? '');
    $claim = mini_idempotency_claim($pdo, $actorId, 'admin_node_delete', $idemKey);
    if ($claim['state'] === 'replay') {
        echo $claim['response'];
        return;
    }

    $call = mini_admin_node_call(removenode($panelName, (string) $nodeId));
    if (!$call['ok'] && !$call['gone']) {
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'panel_error', 'obj' => []]);
        return;
    }

    $responseJson = json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['deleted' => true]]);
    logApiRequest($headers, ['panel_name' => $panelName, 'node_id' => $nodeId, 'panel_status' => $call['status'], 'actor_id' => $actorId], 'admin_node_delete');
    mini_idempotency_store($pdo, $actorId, 'admin_node_delete', $idemKey, $responseJson);
    echo $responseJson;
}

function admin_node_reconnect(array $data, string $method): void
{
    global $pdo;

    if ($method !== 'POST') {
        echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST', 'obj' => []]);
        return;
    }
    $ctx = mini_admin_context();
    if (!$ctx) {
        http_response_code(403);
        echo json_encode(['status' => false, 'msg' => 'not_admin', 'obj' => []]);
        return;
    }
    if (($ctx['user']['User_Status'] ?? '') == 'block') {
        http_response_code(402);
        echo json_encode(['status' => false, 'msg' => 'user blocked', 'obj' => []]);
        return;
    }

    $panelName = mini_admin_node_str($data, 'panel_name');
    if ($panelName === '' || strlen($panelName) > 200) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $panel = mini_admin_node_panel($pdo, $panelName);
    if ($panel === null) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    if ((string) ($panel['type'] ?? '') !== 'marzban') {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }
    $nodeId = mini_admin_node_id($data);
    if ($nodeId === 0) {
        http_response_code(422);
        echo json_encode(['status' => false, 'msg' => 'invalid', 'obj' => []]);
        return;
    }

    $call = mini_admin_node_call(reconnect_node($panelName, (string) $nodeId));
    if ($call['gone']) {
        http_response_code(404);
        echo json_encode(['status' => false, 'msg' => 'not_found', 'obj' => []]);
        return;
    }
    if (!$call['ok']) {
        http_response_code(502);
        echo json_encode(['status' => false, 'msg' => 'panel_error', 'obj' => []]);
        return;
    }
    echo json_encode(['status' => true, 'msg' => 'Successful', 'obj' => ['reconnected' => true]]);
}

match ($action) {
    'invoices' => mini_invoices($data, $method),
    'service' => mini_service($data, $method),
    'user_info' => mini_user_info($data, $method),
    'countries' => mini_countries($data, $method),
    'categories' => mini_categories($data, $method),
    'time_ranges' => mini_time_ranges($data, $method),
    'services' => mini_services($data, $method),
    'custom_price' => mini_custom_price($data, $method),
    'purchase' => mini_purchase($data, $method),
    'renew' => mini_renew($data, $method),
    'auto_extend_preview' => mini_auto_extend_preview($data, $method),
    'auto_extend_set' => mini_auto_extend_set($data, $method),
    'auto_extend_off' => mini_auto_extend_off($data, $method),
    'extra_options' => mini_extra_options($data, $method),
    'extra_purchase' => mini_extra_purchase($data, $method),
    'service_toggle' => mini_service_toggle($data, $method),
    'edit_note' => mini_edit_note($data, $method),
    'report_issue' => mini_report_issue($data, $method),
    'delete_expired' => mini_delete_expired($data, $method),
    'delete_service' => mini_delete_service($data, $method),
    'change_link' => mini_change_link($data, $method),
    'feature_status' => mini_feature_status($data, $method),
    'import_options' => mini_import_options($data, $method),
    'import_submit' => mini_import_submit($data, $method),
    'ticket_status' => mini_ticket_status($data, $method),
    'channel_check' => mini_channel_check($data, $method),
    'terms' => mini_terms($data, $method),
    'terms_accept' => mini_terms_accept($data, $method),
    'usertest' => mini_usertest($data, $method),
    'wallet_topup' => mini_wallet_topup($data, $method),
    'order_status' => mini_order_status($data, $method),
    'order_history' => mini_order_history($data, $method),
    'payment_history' => mini_payment_history($data, $method),
    'agent_overview' => mini_agent_overview($data, $method),
    'agent_stats' => mini_agent_stats($data, $method),
    'agent_deposits' => mini_agent_deposits($data, $method),
    'agent_customers' => mini_agent_customers($data, $method),
    'agent_customer' => mini_agent_customer($data, $method),
    'agent_naming_get' => mini_agent_naming_get($data, $method),
    'agent_naming_set' => mini_agent_naming_set($data, $method),
    'agent_prices_get' => mini_agent_prices_get($data, $method),
    'agent_prices_set' => mini_agent_prices_set($data, $method),
    'admin_stats_overview' => mini_admin_stats_overview($data, $method),
    'admin_users_list' => mini_admin_users_list($data, $method),
    'admin_user_detail' => mini_admin_user_detail($data, $method),
    'admin_user_payments' => mini_admin_user_payments($data, $method),
    'admin_user_balance_log' => mini_admin_user_balance_log($data, $method),
    'admin_user_balance_adjust' => mini_admin_user_balance_adjust($data, $method),
    'admin_balance_manual_credit' => mini_admin_balance_manual_credit($data, $method),
    'admin_user_block' => mini_admin_user_block($data, $method),
    'admin_user_verify' => mini_admin_user_verify($data, $method),
    'admin_user_confirm_phone' => mini_admin_user_confirm_phone($data, $method),
    'admin_user_affiliates_remove' => mini_admin_user_affiliates_remove($data, $method),
    'admin_user_location_limit' => mini_admin_user_location_limit($data, $method),
    'admin_user_hide_panel' => mini_admin_user_hide_panel($data, $method),
    'admin_user_send_message' => mini_admin_user_send_message($data, $method),
    'admin_services_list' => mini_admin_services_list($data, $method),
    'admin_service_detail' => mini_admin_service_detail($data, $method),
    'admin_service_extend' => mini_admin_service_extend($data, $method),
    'admin_service_disable' => mini_admin_service_disable($data, $method),
    'admin_service_remove' => mini_admin_service_remove($data, $method),
    'admin_service_remove_refund' => mini_admin_service_remove_refund($data, $method),
    'admin_service_hard_delete' => mini_admin_service_hard_delete($data, $method),
    'admin_remove_requests' => mini_admin_remove_requests($data, $method),
    'admin_remove_request_decide' => mini_admin_remove_request_decide($data, $method),
    'admin_receipts_list' => mini_admin_receipts_list($data, $method),
    'admin_receipt_media' => mini_admin_receipt_media($data, $method),
    'admin_receipt_confirm' => mini_admin_receipt_confirm($data, $method),
    'admin_receipt_reject' => mini_admin_receipt_reject($data, $method),
    'admin_receipt_override' => mini_admin_receipt_override($data, $method),
    'admin_receipt_refund_held' => mini_admin_receipt_refund_held($data, $method),
    'admin_products_list' => mini_admin_products_list($data, $method),
    'admin_product_detail' => mini_admin_product_detail($data, $method),
    'admin_product_create' => mini_admin_product_create($data, $method),
    'admin_product_update' => mini_admin_product_update($data, $method),
    'admin_product_delete' => mini_admin_product_delete($data, $method),
    'admin_product_toggle' => mini_admin_product_toggle($data, $method),
    'admin_products_group_price' => mini_admin_products_group_price($data, $method),
    'admin_categories_list' => mini_admin_categories_list($data, $method),
    'admin_category_create' => mini_admin_category_create($data, $method),
    'admin_category_update' => mini_admin_category_update($data, $method),
    'admin_category_delete' => mini_admin_category_delete($data, $method),
    'admin_giftcodes_list' => mini_admin_giftcodes_list($data, $method),
    'admin_giftcodes_detail' => mini_admin_giftcodes_detail($data, $method),
    'admin_giftcodes_create' => mini_admin_giftcodes_create($data, $method),
    'admin_giftcodes_delete' => mini_admin_giftcodes_delete($data, $method),
    'admin_discounts_list' => mini_admin_discounts_list($data, $method),
    'admin_discounts_detail' => mini_admin_discounts_detail($data, $method),
    'admin_discounts_create' => mini_admin_discounts_create($data, $method),
    'admin_discounts_update' => mini_admin_discounts_update($data, $method),
    'admin_discounts_delete' => mini_admin_discounts_delete($data, $method),
    'admin_tickets_list' => mini_admin_tickets_list($data, $method),
    'admin_ticket_detail' => mini_admin_ticket_detail($data, $method),
    'admin_ticket_reply' => mini_admin_ticket_reply($data, $method),
    'admin_ticket_close' => mini_admin_ticket_close($data, $method),
    'admin_settings_get' => mini_admin_settings_get($data, $method),
    'admin_settings_set' => mini_admin_settings_set($data, $method),
    'admin_advanced_settings_get' => mini_admin_advanced_settings_get($data, $method),
    'admin_advanced_settings_set' => mini_admin_advanced_settings_set($data, $method),
    'admin_bot_texts_get' => mini_admin_bot_texts_get($data, $method),
    'admin_bot_texts_set' => mini_admin_bot_texts_set($data, $method),
    'admin_articles_list' => mini_admin_articles_list($data, $method),
    'admin_article_detail' => mini_admin_article_detail($data, $method),
    'admin_article_create' => mini_admin_article_create($data, $method),
    'admin_article_update' => mini_admin_article_update($data, $method),
    'admin_article_delete' => mini_admin_article_delete($data, $method),
    'admin_app_buttons_list' => mini_admin_app_buttons_list($data, $method),
    'admin_app_button_create' => mini_admin_app_button_create($data, $method),
    'admin_app_button_update' => mini_admin_app_button_update($data, $method),
    'admin_app_button_delete' => mini_admin_app_button_delete($data, $method),
    'admin_channels_list' => mini_admin_channels_list($data, $method),
    'admin_channel_create' => mini_admin_channel_create($data, $method),
    'admin_channel_delete' => mini_admin_channel_delete($data, $method),
    'admin_report_channel_set' => mini_admin_report_channel_set($data, $method),
    'admin_accounts_list' => mini_admin_accounts_list($data, $method),
    'admin_account_create' => mini_admin_account_create($data, $method),
    'admin_account_update' => mini_admin_account_update($data, $method),
    'admin_account_delete' => mini_admin_account_delete($data, $method),
    'admin_shop_settings_get' => mini_admin_shop_settings_get($data, $method),
    'admin_shop_settings_set' => mini_admin_shop_settings_set($data, $method),
    'admin_deposit_settings_get' => mini_admin_deposit_settings_get($data, $method),
    'admin_deposit_settings_set' => mini_admin_deposit_settings_set($data, $method),
    'admin_card_settings_get' => mini_admin_card_settings_get($data, $method),
    'admin_card_add' => mini_admin_card_add($data, $method),
    'admin_card_delete' => mini_admin_card_delete($data, $method),
    'admin_card_settings_set' => mini_admin_card_settings_set($data, $method),
    'admin_card_showcard_set' => mini_admin_card_showcard_set($data, $method),
    'admin_user_card_visibility' => mini_admin_user_card_visibility($data, $method),
    'admin_user_card_visibility_batch' => mini_admin_user_card_visibility_batch($data, $method),
    'admin_test_limits_get' => mini_admin_test_limits_get($data, $method),
    'admin_test_limits_set' => mini_admin_test_limits_set($data, $method),
    'admin_user_test_limit' => mini_admin_user_test_limit($data, $method),
    'admin_change_location_limits_get' => mini_admin_change_location_limits_get($data, $method),
    'admin_change_location_limits_set' => mini_admin_change_location_limits_set($data, $method),
    'admin_user_location_limit_reset' => mini_admin_user_location_limit_reset($data, $method),
    'admin_rewards_settings_get' => mini_admin_rewards_settings_get($data, $method),
    'admin_rewards_settings_set' => mini_admin_rewards_settings_set($data, $method),
    'admin_smart_rules_list' => mini_admin_smart_rules_list($data, $method),
    'admin_smart_rule_detail' => mini_admin_smart_rule_detail($data, $method),
    'admin_smart_rule_create' => mini_admin_smart_rule_create($data, $method),
    'admin_smart_rule_toggle' => mini_admin_smart_rule_toggle($data, $method),
    'admin_smart_rule_run' => mini_admin_smart_rule_run($data, $method),
    'admin_smart_rule_delete' => mini_admin_smart_rule_delete($data, $method),
    'admin_departments_list' => mini_admin_departments_list($data, $method),
    'admin_department_create' => mini_admin_department_create($data, $method),
    'admin_department_delete' => mini_admin_department_delete($data, $method),
    'admin_broadcast_meta' => mini_admin_broadcast_meta($data, $method),
    'admin_broadcast_status' => mini_admin_broadcast_status($data, $method),
    'admin_broadcast_preview' => mini_admin_broadcast_preview($data, $method),
    'admin_broadcast_send' => mini_admin_broadcast_send($data, $method),
    'admin_broadcast_cancel' => mini_admin_broadcast_cancel($data, $method),
    'admin_smart_cancel' => mini_admin_smart_cancel($data, $method),
    'admin_user_channel_exempt' => mini_admin_user_channel_exempt($data, $method),
    'admin_users_mass_balance_meta' => mini_admin_users_mass_balance_meta($data, $method),
    'admin_users_mass_balance' => mini_admin_users_mass_balance($data, $method),
    'admin_receipt_delete' => mini_admin_receipt_delete($data, $method),
    'admin_import_requests' => mini_admin_import_requests($data, $method),
    'admin_import_decide' => mini_admin_import_decide($data, $method),
    'admin_manual_configs_list' => mini_admin_manual_configs_list($data, $method),
    'admin_manual_config_add' => mini_admin_manual_config_add($data, $method),
    'admin_manual_config_delete' => mini_admin_manual_config_delete($data, $method),
    'admin_manual_config_update' => mini_admin_manual_config_update($data, $method),
    'admin_manual_order_meta' => mini_admin_manual_order_meta($data, $method),
    'admin_manual_order_create' => mini_admin_manual_order_create($data, $method),
    'admin_user_transfer_preview' => mini_admin_user_transfer_preview($data, $method),
    'admin_user_transfer' => mini_admin_user_transfer($data, $method),
    'admin_panels_list' => mini_admin_panels_list($data, $method),
    'admin_panel_username_method_set' => mini_admin_panel_username_method_set($data, $method),
    'admin_export_create' => mini_admin_export_create($data, $method),
    'admin_cron_status' => mini_admin_cron_status($data, $method),
    'admin_cron_fix' => mini_admin_cron_fix($data, $method),
    'admin_cron_times_set' => mini_admin_cron_times_set($data, $method),
    'admin_panel_credentials_get' => mini_admin_panel_credentials_get($data, $method),
    'admin_panel_credentials_set' => mini_admin_panel_credentials_set($data, $method),
    'admin_panel_create' => mini_admin_panel_create($data, $method),
    'admin_panel_update' => mini_admin_panel_update($data, $method),
    'admin_panel_detail' => mini_admin_panel_detail($data, $method),
    'admin_panel_delete' => mini_admin_panel_delete($data, $method),
    'admin_panel_inbounds_get' => mini_admin_panel_inbounds_get($data, $method),
    'admin_panel_inbounds_clear' => mini_admin_panel_inbounds_clear($data, $method),
    'admin_panel_delete_options' => mini_admin_panel_delete_options($data, $method),
    'admin_panel_backup_delete' => mini_admin_panel_backup_delete($data, $method),
    'admin_panel_migrate_live' => mini_admin_panel_migrate_live($data, $method),
    'admin_gateway_credentials_get' => mini_admin_gateway_credentials_get($data, $method),
    'admin_gateway_credentials_set' => mini_admin_gateway_credentials_set($data, $method),
    'admin_agent_credentials_get' => mini_admin_agent_credentials_get($data, $method),
    'admin_agent_credentials_set' => mini_admin_agent_credentials_set($data, $method),
    'admin_agents_list' => mini_admin_agents_list($data, $method),
    'admin_agent_detail' => mini_admin_agent_detail($data, $method),
    'admin_agent_update' => mini_admin_agent_update($data, $method),
    'admin_agent_sale_limits_set' => mini_admin_agent_sale_limits_set($data, $method),
    'admin_agent_role_set' => mini_admin_agent_role_set($data, $method),
    'admin_agent_requests_list' => mini_admin_agent_requests_list($data, $method),
    'admin_agent_request_decide' => mini_admin_agent_request_decide($data, $method),
    'admin_keyboard_get' => admin_keyboard_get($data, $method),
    'admin_keyboard_set' => admin_keyboard_set($data, $method),
    'admin_panel_migrate_status' => admin_panel_migrate_status($data, $method),
    'admin_panel_migrate_single' => admin_panel_migrate_single($data, $method),
    'admin_panel_migrate_bulk_dry_run' => admin_panel_migrate_bulk_dry_run($data, $method),
    'admin_panel_migrate_bulk_run' => admin_panel_migrate_bulk_run($data, $method),
    'admin_panel_migrate_bulk_retry' => admin_panel_migrate_bulk_retry($data, $method),
    'admin_nodes_list' => admin_nodes_list($data, $method),
    'admin_node_detail' => admin_node_detail($data, $method),
    'admin_node_update' => admin_node_update($data, $method),
    'admin_node_delete' => admin_node_delete($data, $method),
    'admin_node_reconnect' => admin_node_reconnect($data, $method),
    'logout' => mini_logout($data, $method),
    default => sendJsonResponse(false, "Action Invalid", []),
};

