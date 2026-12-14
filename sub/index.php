<?php
ini_set('error_log', 'error_log');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../panels/Api/Marzban.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../lib/rate_limit.php';
$ManagePanel = new ManagePanel();
header('Content-Type: text/plain; charset=utf-8');
// Per-IP enumeration throttle: the /sub/<id_invoice> token is the only
// credential, so cap guesses per client IP (trusted-proxy aware via
// api_client_ip()). Fail-open on limiter DB errors, matching the
// verify/miniapp-public policy; the primary defense is the 32-hex
// token minted at purchase plus the invoice-status gate below.
$subIpLimit = rate_limit_check($pdo, 'sub_ip', 'ip:' . (api_client_ip() ?: 'unknown'), 120, 60);
if (!$subIpLimit['allowed']) {
    http_response_code(429);
    if ((int) ($subIpLimit['retry_after'] ?? 0) > 0) {
        header('Retry-After: ' . (int) $subIpLimit['retry_after']);
    }
    echo "ERROR!";
    exit;
}
$url = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$parts = explode("/sub/", (string) $url);
$token = trim($parts[1] ?? '');
if ($token === '' || !preg_match('/^[a-f0-9]{4,64}$/i', $token)) {
    echo "ERROR!";
    exit;
}
try {
    $nameloc = select("invoice", "*", "id_invoice", $token, "select");
    if (!is_array($nameloc)) {
        echo "ERROR!";
        exit;
    }
    // Invoice-status gate: only paid/active subscriptions serve configs.
    // The allow-list mirrors the codebase's paid/active semantics
    // (revenue/active queries in admin.php, function.php, api/miniapp.php):
    // 'active' plus the paid-but-expired/on-hold states. Expired-but-paid
    // (end_of_time/end_of_volume) tokens still reach the panel below so
    // renewal links keep working; the panel 'Unsuccessful' check further
    // down still gates the traffic header. Unpaid, Unsuccessful, removed,
    // disabled and legacy NULL statuses fail closed with the same
    // indistinguishable ERROR! as an unknown token.
    $invoiceStatus = strtolower(trim((string) ($nameloc['Status'] ?? '')));
    if (!in_array($invoiceStatus, ['active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold'], true)) {
        echo "ERROR!";
        exit;
    }
    $DataUserOut = $ManagePanel->DataUser($nameloc['Service_location'], $nameloc['username']);
    if (
        is_array($DataUserOut)
        && ($DataUserOut['status'] ?? '') !== 'Unsuccessful'
        && (array_key_exists('used_traffic', $DataUserOut) || array_key_exists('data_limit', $DataUserOut) || array_key_exists('expire', $DataUserOut))
    ) {
        $subUsed = is_numeric($DataUserOut['used_traffic'] ?? null) ? max(0, (int) $DataUserOut['used_traffic']) : 0;
        $subTotal = is_numeric($DataUserOut['data_limit'] ?? null) ? max(0, (int) $DataUserOut['data_limit']) : 0;
        $subExpire = 0;
        $subExpireRaw = $DataUserOut['expire'] ?? null;
        if (is_numeric($subExpireRaw)) {
            $subExpire = max(0, (int) $subExpireRaw);
        } elseif (is_string($subExpireRaw) && $subExpireRaw !== '') {
            $subExpireParsed = strtotime($subExpireRaw);
            if ($subExpireParsed !== false) {
                $subExpire = max(0, $subExpireParsed);
            }
        }
        // The panel API exposes combined traffic only, so report it as download.
        header(sprintf('subscription-userinfo: upload=%d; download=%d; total=%d; expire=%d', 0, $subUsed, $subTotal, $subExpire));
    }
    $config = "";
    if (is_array($DataUserOut) && isset($DataUserOut['links']) && is_array($DataUserOut['links'])) {
        foreach ($DataUserOut['links'] as $Links) {
            $config .= $Links . "\r\r";
        }
    }
    echo $config;
} catch (Throwable $e) {
    error_log('sub endpoint error: ' . $e->getMessage());
    echo "Error!";
}
