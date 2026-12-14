<?php
require_once __DIR__ . '/guard.php';
mirza_cron_guard_or_exit();

chdir(__DIR__);
ini_set('error_log', 'error_log');
date_default_timezone_set('Asia/Tehran');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../function.php';

/*
 * Disable the bot when the owner has not interacted with it for too long.
 *
 * owner_inactive_days = 0 (default) keeps the job a no-op. Activity is the
 * newest user.last_message_time among the rows whose id matches an admin
 * id_admin (admins talk to the bot through the same user rows, and the web
 * panel records its own activity there too). This intentionally measures
 * inactivity of ALL admin accounts combined: a managed bot is active if any
 * admin is active. When the threshold is exceeded Bot_Status is switched to
 * botstatusoff and reported. This job NEVER sets Bot_Status back on:
 * re-enabling is a manual admin action (the web panel settings page offers it).
 */
(static function (PDO $pdo): void {
    $setting = select("setting", "*");
    $days = (int) ($setting['owner_inactive_days'] ?? 0);
    if ($days <= 0) {
        return; // feature disabled
    }

    if ((string) ($setting['Bot_Status'] ?? '') === 'botstatusoff') {
        return; // already off: nothing to do, and never re-enable here
    }

    $stmt = $pdo->prepare("SELECT MAX(CAST(last_message_time AS UNSIGNED)) FROM user WHERE id IN (SELECT id_admin FROM admin)");
    $stmt->execute();
    $lastActive = (int) ($stmt->fetchColumn() ?: 0);
    if ($lastActive <= 0) {
        // No owner message has ever been recorded: do not guess.
        error_log('mirza cron owner_inactive: no owner activity recorded yet, skipping');
        return;
    }

    $cutoff = time() - ($days * 86400);
    if ($lastActive >= $cutoff) {
        return;
    }

    // A NULL Bot_Status means "not off": match it explicitly, because
    // `NULL <> 'botstatusoff'` is NULL and would update zero rows.
    $update = $pdo->prepare("UPDATE setting SET Bot_Status = ? WHERE Bot_Status IS NULL OR Bot_Status <> ?");
    $update->execute(['botstatusoff', 'botstatusoff']);
    if ($update->rowCount() < 1) {
        return;
    }
    clearSelectCache('setting');

    $inactiveDays = (int) floor((time() - $lastActive) / 86400);
    error_log(sprintf(
        'mirza cron owner_inactive: owner inactive for %d days (threshold %d); Bot_Status set to botstatusoff',
        $inactiveDays,
        $days
    ));

    if (!empty($setting['Channel_Report'])) {
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'text' => sprintf(
                'Owner inactive for %d days (threshold: %d). Bot status was switched off and will not be re-enabled automatically.',
                $inactiveDays,
                $days
            ),
        ]);
    }
})($pdo);
