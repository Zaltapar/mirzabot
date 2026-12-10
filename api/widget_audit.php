<?php

// POST /api/widget_audit - silent diagnostic trail for the browser login
// flow (v1.10.4). The login card instruments its own lifecycle (button
// click, widget callback payload shape, fetch outcome) and drops a short
// event here so a silent hand-back failure is server-visible. NOT a trust
// boundary: no tokens are accepted or issued, events are capped at 200
// chars, and the per-IP rate limit mirrors the widget endpoint's.

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../lib/rate_limit.php';
require_once __DIR__ . '/utils.php';

header('Content-Type: application/json; charset=utf-8');
date_default_timezone_set('Asia/Tehran');

$setting = select("setting", "*");
if ((string) ($setting['browser_login_enabled'] ?? '0') !== '1') {
    http_response_code(403);
    echo json_encode(['status' => false, 'msg' => 'feature off']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => false, 'msg' => 'Method invalid; must be POST']);
    exit;
}

// Origin must match the install domain (same-origin only; no CORS ever).
$expectedHost = parse_url('//' . $domainhosts, PHP_URL_HOST) ?: $domainhosts;
$origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
if ($origin === '') {
    $origin = (string) ($_SERVER['HTTP_REFERER'] ?? '');
}
$originHost = parse_url($origin, PHP_URL_HOST) ?: '';
if ($originHost === '' || strcasecmp($originHost, $expectedHost) !== 0) {
    http_response_code(403);
    echo json_encode(['status' => false, 'msg' => 'Origin invalid']);
    exit;
}

$ipLimit = rate_limit_check($pdo, 'widget_audit_ip', 'ip:' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 120, 60);
if (!$ipLimit['allowed']) {
    http_response_code(429);
    echo json_encode(['status' => false, 'msg' => 'Too many requests', 'retry_after' => $ipLimit['retry_after']]);
    exit;
}

$body = json_decode(file_get_contents('php://input') ?: '', true);
$event = is_scalar($body['event'] ?? null) ? (string) $body['event'] : '';
$detail = is_scalar($body['detail'] ?? null) ? (string) $body['detail'] : '';
$allowedEvents = ['click', 'callback', 'fetch', 'error', 'boot', 'message'];
if (!in_array($event, $allowedEvents, true)) {
    http_response_code(400);
    echo json_encode(['status' => false, 'msg' => 'unknown event']);
    exit;
}

try {
    $stmt = $pdo->prepare("INSERT INTO widget_audit (time, event, detail, ip) VALUES (?, ?, ?, ?)");
    $stmt->execute([date('Y/m/d H:i:s'), $event, mb_substr($detail, 0, 200), $_SERVER['REMOTE_ADDR'] ?? '']);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['status' => false, 'msg' => 'storage unavailable']);
    exit;
}

http_response_code(202);
echo json_encode(['status' => true]);
