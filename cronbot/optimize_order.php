<?php
require_once __DIR__ . '/guard.php';
mirza_cron_guard_or_exit();

chdir(__DIR__);
ini_set('error_log', 'error_log');
date_default_timezone_set('Asia/Tehran');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../function.php';
$setting = select("setting", "*");
$textbotlang = languagechange();

$stmt = $pdo->prepare("DELETE FROM invoice WHERE Status IN ('unpaid', 'Unsuccessful') AND CAST(time_sell AS UNSIGNED) < :olderThan AND NOT EXISTS (SELECT 1 FROM Payment_report pr WHERE pr.id_order = invoice.id_payment AND pr.payment_Status IN ('Unpaid', 'waiting'))");
$stmt->execute([':olderThan' => time() - 86400]);
$deletedInvoices = $stmt->rowCount();

$stmt = $pdo->prepare("DELETE FROM service_other WHERE status = 'unpaid' AND time < :olderThan AND NOT EXISTS (SELECT 1 FROM Payment_report pr WHERE pr.id_order = service_other.id_payment AND pr.payment_Status IN ('Unpaid', 'waiting'))");
$stmt->execute([':olderThan' => date('Y/m/d H:i:s', time() - 86400)]);
$deletedInvoices += $stmt->rowCount();

$stmt = $pdo->prepare("DELETE FROM logs_api WHERE time < :olderThan");
$stmt->execute([':olderThan' => date('Y/m/d H:i:s', time() - 7 * 86400)]);
$deletedLogs = $stmt->rowCount();

$stmt = $pdo->prepare("DELETE FROM callback_token WHERE created_at < :olderThan");
$stmt->execute([':olderThan' => date('Y/m/d H:i:s', time() - 7 * 86400)]);

// Browser-login diagnostics and one-time stores (OIDC redirect flow).
// widget_verify_log/widget_audit are append-only audit trails: keep 30 days
// so a login complaint can still be investigated long after it happened.
// widget_oauth_state/widget_oidc_bridge/widget_replay are ephemeral (10 min
// / 10 min / token-exp): purge anything expired, not just on next read, so
// an abandoned login never leaves rows behind. rate_limits is the fixed-
// window journal: drop windows older than a day (the longest window is 300s).
// Every prune is isolated: a not-yet-migrated install must not break the
// invoice/log cleanup above.
$now = time();
foreach ([
    'widget_verify_log' => ["DELETE FROM widget_verify_log WHERE time < ?", [date('Y/m/d H:i:s', $now - 30 * 86400)]],
    'widget_audit' => ["DELETE FROM widget_audit WHERE time < ?", [date('Y/m/d H:i:s', $now - 30 * 86400)]],
    'widget_oauth_state' => ['DELETE FROM widget_oauth_state WHERE expires_at <= ?', [$now]],
    'widget_oidc_bridge' => ['DELETE FROM widget_oidc_bridge WHERE expires_at <= ?', [$now]],
    'widget_replay' => ['DELETE FROM widget_replay WHERE expires_at <= ?', [$now]],
    'rate_limits' => ['DELETE FROM rate_limits WHERE window_start < ?', [$now - 86400]],
] as $pruneTable => [$pruneSql, $pruneArgs]) {
    try {
        $stmt = $pdo->prepare($pruneSql);
        $stmt->execute($pruneArgs);
        $deletedLogs += $stmt->rowCount();
    } catch (Throwable $e) {
        error_log("optimize_order prune failed ($pruneTable): " . $e->getMessage());
    }
}

if (($deletedInvoices > 0 || $deletedLogs > 0) && !isTelegramChatIdEmpty($setting['Channel_Report'] ?? '')) {
    telegram('sendmessage', [
        'chat_id' => $setting['Channel_Report'],
        'message_thread_id' => select("topicid", "idreport", "report", "otherreport", "select")['idreport'],
        'text' => sprintf($textbotlang['Admin']['report']['autoCleanup'], $deletedInvoices, $deletedLogs),
        'parse_mode' => "HTML",
    ]);
}
