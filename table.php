<?php

// Maintenance entrypoint (schema migrations + webhook re-set): CLI is always
// allowed; web requires the shared cron secret (MIRZA_CRON_SECRET env var or
// $cron_secret in config.php, see cronbot/guard.php). The guard runs BEFORE
// db/bootstrap.php because the bootstrap itself applies migrations.
require_once __DIR__ . '/cronbot/guard.php';
mirza_cron_guard_or_exit();

require_once __DIR__ . '/db/bootstrap.php';

foreach (['Marzban.php', 'marzneshin.php', 'hiddify.php', 'ibsng.php', 'mikrotik.php', 'mirza_agent.php', 'nexora.php', 'Rebecca.php', 'WGDashboard.php', 'wg_mate.php', 'x-ui_single.php', 'alireza_single.php', 's_ui.php'] as $oldPanelFile) {
    if (is_file(__DIR__ . '/' . $oldPanelFile)) {
        @unlink(__DIR__ . '/' . $oldPanelFile);
    }
}

global $domainhosts;

$setting = select("setting", "*");
if (intval($setting['Channel_Report'] ?? 0) != 0) {
    syncReportTopics($setting['Channel_Report'], languagechange());
}

$webhookSecret = ensureWebhookSecret();

telegram('setWebhook', [
    'url' => "https://$domainhosts/index.php?secret={$webhookSecret['secret']}",
]);
