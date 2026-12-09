<?php
/**
 * Remove subscriptions that have been unused for N consecutive days.
 *
 * Safety rules (never relax these):
 *  - only terminal/expired invoice statuses are eligible; active, on-hold and
 *    warned services are never touched,
 *  - the panel must be reachable and the service must still exist there,
 *  - there must be positive evidence of at least N days without activity,
 *  - the panel user is removed first; the local invoice is deleted only after
 *    that removal succeeded,
 *  - Payment_report rows are history and are never deleted.
 *
 * CLI: php cronbot/cleanup_unused.php --dry-run
 */

const CLEANUP_UNUSED_ALLOWED_STATUSES = [
    'end_of_time',
    'end_of_volume',
    'disabled',
    'disablebyadmin',
    'removetime',
    'removevolume',
    'failed',
    'unsuccessful',
];

// service_other rows that are safe to drop together with the invoice. Anything
// pending (unpaid/waiting) is left alone so no payment bookkeeping is lost.
const CLEANUP_UNUSED_TERMINAL_OTHER_STATUSES = [
    'paid',
    'failed',
    'expire',
    'expired',
    'removed',
    'done',
    'success',
    'successful',
    'completed',
    'disable',
    'disabled',
    'cancelled',
    'canceled',
];

const CLEANUP_UNUSED_DEFAULT_DAYS = 30;
const CLEANUP_UNUSED_MAX_PER_RUN = 100;

/**
 * Parse a timestamp-ish value coming from a panel snapshot or the database.
 * Returns null for "unknown" markers (online/offline/never), implausible dates
 * (e.g. a Jalali date misread by strtotime) and anything in the future.
 */
function cleanupUnusedParseTime($value, int $now): ?int
{
    if (is_int($value) || is_float($value)) {
        $ts = (int) $value;
    } elseif (is_string($value) && trim($value) !== '' && is_numeric(trim($value))) {
        $ts = (int) trim($value);
    } elseif (is_string($value) && trim($value) !== '') {
        $text = trim($value);
        if (in_array(strtolower($text), ['online', 'offline', 'unknown', 'never', 'none', 'active', 'disabled', 'expired'], true)) {
            return null;
        }
        $parsed = strtotime($text);
        if ($parsed === false) {
            return null;
        }
        $ts = (int) $parsed;
    } else {
        return null;
    }

    if ($ts > 100000000000) {
        // Some panels report milliseconds.
        $ts = intdiv($ts, 1000);
    }
    // Plausibility window: reject negatives, far future and pre-2020 values.
    if ($ts < 1577836800 || $ts > $now + 86400) {
        return null;
    }

    return $ts;
}

function cleanupUnusedStatusAllowed($status): bool
{
    $normalized = strtolower(trim((string) $status));

    return $normalized !== '' && in_array($normalized, CLEANUP_UNUSED_ALLOWED_STATUSES, true);
}

function cleanupUnusedOtherStatusIsTerminal($status): bool
{
    return in_array(strtolower(trim((string) $status)), CLEANUP_UNUSED_TERMINAL_OTHER_STATUSES, true);
}

/**
 * Normalize the administrator settings.
 *  statuscleanup: oncleanup/offcleanup (default off)
 *  cleanupdays:   1..3650 (default 30)
 *  cleanupnotify: oncleanupnotify/offcleanupnotify (default on)
 */
function cleanupUnusedSettings(array $raw): array
{
    $toggle = strtolower(trim((string) ($raw['statuscleanup'] ?? '')));
    $enabled = in_array($toggle, ['on', 'oncleanup', '1', 'true', 'yes', 'enabled', 'active'], true);

    $days = CLEANUP_UNUSED_DEFAULT_DAYS;
    $daysRaw = trim((string) ($raw['cleanupdays'] ?? ''));
    if ($daysRaw !== '' && ctype_digit($daysRaw)) {
        $days = (int) $daysRaw;
    }
    if ($days < 1 || $days > 3650) {
        $days = CLEANUP_UNUSED_DEFAULT_DAYS;
    }

    $notifyRaw = strtolower(trim((string) ($raw['cleanupnotify'] ?? '')));
    $notify = !in_array($notifyRaw, ['off', 'offcleanupnotify', '0', 'false', 'no', 'disabled'], true);

    return ['enabled' => $enabled, 'days' => $days, 'notify' => $notify];
}

function cleanupUnusedIsStale(?int $lastActivity, int $now, int $days): bool
{
    if ($lastActivity === null || $days < 1) {
        return false;
    }

    return ($now - $lastActivity) >= $days * 86400;
}

/**
 * Best-known last activity timestamp for an invoice, or null when inactivity
 * cannot be proven (caller must then skip: never delete blind).
 *
 * Timestamps are lower bounds on last activity, so they only let us *raise*
 * the result. Positive proof of an inactivity window is required whenever the
 * service has ever consumed traffic:
 *  - panel online_at / last_subscription_update / similar snapshot fields,
 *  - a cached panel snapshot at least N days old whose used_traffic still
 *    equals the live value (proves no usage since it was fetched).
 * A zero used_traffic is itself proof that the service was never used, so the
 * invoice time fields are enough in that case.
 */
function cleanupUnusedLastActivity(array $invoice, ?array $live, ?array $cachedRow, ?int $lastOtherActivity, int $now, int $days): ?int
{
    $candidates = [];
    $proof = [];

    $usedTraffic = is_array($live) ? ($live['used_traffic'] ?? null) : null;
    $neverUsed = is_numeric($usedTraffic) && (float) $usedTraffic === 0.0;

    if ($neverUsed) {
        $sell = cleanupUnusedParseTime($invoice['time_sell'] ?? null, $now);
        if ($sell !== null) {
            $candidates[] = $sell;
        }
    }
    if ($lastOtherActivity !== null && $lastOtherActivity > 0) {
        // Extensions are activity, but an old extension must not be mistaken
        // for the last activity when a newer one is unknown.
        $candidates[] = $lastOtherActivity;
    }

    if (is_array($live)) {
        foreach (['online_at', 'last_subscription_update', 'last_online', 'updated_at', 'last_connected', 'last_connection'] as $key) {
            $ts = cleanupUnusedParseTime($live[$key] ?? null, $now);
            if ($ts !== null) {
                $candidates[] = $ts;
                $proof[] = $ts;
            }
        }

        if (is_array($cachedRow) && isset($cachedRow['fetched_at'], $live['used_traffic'])) {
            $cached = $cachedRow['data'] ?? null;
            if (is_string($cached)) {
                $cached = json_decode($cached, true);
            }
            $fetchedAt = (int) $cachedRow['fetched_at'];
            $hasTraffic = is_array($cached) && array_key_exists('used_traffic', $cached);
            $unchanged = $hasTraffic && (string) $cached['used_traffic'] === (string) $live['used_traffic'];
            // Only counts when the snapshot itself is old enough to prove the
            // whole inactivity window.
            if ($unchanged && $fetchedAt > 0 && $fetchedAt <= $now && ($now - $fetchedAt) >= $days * 86400) {
                $candidates[] = $fetchedAt;
                $proof[] = $fetchedAt;
            } elseif ($hasTraffic && !$unchanged) {
                // Traffic changed after the snapshot: usage happened at an
                // unknown recent time, so inactivity cannot be proven.
                $candidates[] = $now;
                $proof[] = $now;
            }
        }
    }

    if (!$neverUsed && !$proof) {
        return null;
    }

    return $candidates ? max($candidates) : null;
}

function cleanupUnusedRemovalSucceeded($result): bool
{
    if (!is_array($result)) {
        return false;
    }
    $status = $result['status'] ?? false;
    if (is_bool($status)) {
        return $status;
    }
    $normalized = strtolower(trim((string) $status));

    return $normalized !== '' && !in_array($normalized, ['unsuccessful', 'false', '0', 'error', 'failed'], true);
}

function cleanupUnusedResultMessage($result): string
{
    if (!is_array($result)) {
        return 'no response';
    }
    $msg = $result['msg'] ?? ($result['message'] ?? '');

    return is_scalar($msg) ? trim((string) $msg) : 'unknown panel error';
}

function cleanupUnusedNotifyMarker(array $invoice): int
{
    $meta = json_decode((string) ($invoice['notifctions'] ?? ''), true);
    if (!is_array($meta)) {
        return 0;
    }

    return max(0, (int) ($meta['cleanup_notified_at'] ?? 0));
}

function cleanupUnusedUserTexts(array $invoice): array
{
    $lang = 'fa';
    $user = select("user", "lang", "id", (string) ($invoice['id_user'] ?? ''), 'select');
    if (is_array($user) && !empty($user['lang'])) {
        $lang = (string) $user['lang'];
    }
    if (!in_array($lang, ['fa', 'en', 'ar', 'ru', 'zh'], true) || !is_file(dirname(__DIR__) . '/lang/' . $lang . '.php')) {
        $lang = 'fa';
    }
    // languagechange() prefers the global $from_id user; make sure a stale
    // value from another cron job cannot override the invoice owner's locale.
    $previous = $GLOBALS['from_id'] ?? null;
    unset($GLOBALS['from_id']);
    try {
        return languagechange(dirname(__DIR__), $lang);
    } finally {
        if ($previous !== null) {
            $GLOBALS['from_id'] = $previous;
        }
    }
}

/**
 * Send the "will be removed" notice once per invoice and persist the marker in
 * the existing notifctions JSON column (no schema change needed).
 */
function cleanupUnusedNotify(array $invoice, int $days, int $now): bool
{
    $texts = cleanupUnusedUserTexts($invoice);
    $template = (string) ($texts['users']['notify']['cleanupUnusedRemoved'] ?? '');
    if ($template === '') {
        $template = 'Your service %s was unused for %s days and will be removed.';
    }
    // The notice is sent with parse_mode HTML, so the username must be escaped.
    $message = sprintf(
        $template,
        htmlspecialchars((string) ($invoice['username'] ?? ''), ENT_QUOTES, 'UTF-8'),
        $days
    );
    try {
        sendmessage($invoice['id_user'] ?? '', $message, null, 'HTML', $invoice['bottype'] ?? null);
    } catch (Throwable $e) {
        error_log('mirza cleanup_unused: notify failed for invoice ' . (string) ($invoice['id_invoice'] ?? '?') . ': ' . $e->getMessage());
        return false;
    }

    $meta = json_decode((string) ($invoice['notifctions'] ?? ''), true);
    if (!is_array($meta)) {
        $meta = [];
    }
    $meta['cleanup_notified_at'] = $now;
    update("invoice", "notifctions", json_encode($meta, JSON_UNESCAPED_UNICODE), "id_invoice", $invoice['id_invoice']);

    return true;
}

/**
 * Number of other invoices for the same service that are not terminal.
 * Returns null when the check itself failed (caller must skip).
 */
function cleanupUnusedLiveSiblingCount($pdo, string $username, string $panelName, string $id): ?int
{
    try {
        $terminal = CLEANUP_UNUSED_ALLOWED_STATUSES;
        $placeholders = implode(',', array_fill(0, count($terminal), '?'));
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM invoice WHERE username = ? AND Service_location = ? AND id_invoice != ?"
            . " AND LOWER(COALESCE(Status, '')) NOT IN ($placeholders)"
        );
        $stmt->execute(array_merge([$username, $panelName, $id], $terminal));

        return (int) $stmt->fetchColumn();
    } catch (Throwable $e) {
        error_log('mirza cleanup_unused: sibling check failed: ' . $e->getMessage());

        return null;
    }
}

function cleanupUnusedSkip(array $invoice, string $reason): array
{
    error_log(
        'mirza cleanup_unused: skip invoice ' . (string) ($invoice['id_invoice'] ?? '?')
        . ' (service ' . (string) ($invoice['username'] ?? '?') . '): ' . $reason
    );

    return [
        'action' => 'skipped',
        'id_invoice' => (string) ($invoice['id_invoice'] ?? ''),
        'username' => (string) ($invoice['username'] ?? ''),
        'panel' => (string) ($invoice['Service_location'] ?? ''),
        'inactive_days' => null,
        'notified' => false,
        'reason' => $reason,
    ];
}

/**
 * Evaluate (and, unless dry-run, execute) one invoice.
 *
 * @return array{action:string,id_invoice:string,username:string,panel:string,inactive_days:?int,notified:bool,reason:string}
 */
function cleanupUnusedProcess(
    array $invoice,
    $panelObj,
    array $settings,
    int $now,
    bool $dryRun = false,
    ?array $cachedRow = null,
    ?int $lastOtherActivity = null
): array {
    global $pdo;

    $id = trim((string) ($invoice['id_invoice'] ?? ''));
    $username = trim((string) ($invoice['username'] ?? ''));
    $panelName = trim((string) ($invoice['Service_location'] ?? ''));
    $status = (string) ($invoice['Status'] ?? '');

    if ($id === '' || $username === '') {
        return cleanupUnusedSkip($invoice, 'missing invoice id or username');
    }
    if (!cleanupUnusedStatusAllowed($status)) {
        return cleanupUnusedSkip($invoice, 'status is not terminal: ' . $status);
    }
    if ($panelName === '') {
        return cleanupUnusedSkip($invoice, 'panel location missing');
    }

    // A second, still-live invoice for the same service would be destroyed by
    // removing the shared panel user. Unknown count (query error) = skip.
    $siblings = cleanupUnusedLiveSiblingCount($pdo, $username, $panelName, $id);
    if ($siblings === null) {
        return cleanupUnusedSkip($invoice, 'sibling check failed');
    }
    if ($siblings > 0) {
        return cleanupUnusedSkip($invoice, 'another invoice still owns this service');
    }

    $live = $panelObj->DataUser($panelName, $username);
    if (!cleanupUnusedRemovalSucceeded($live)) {
        // Unreachable panel: never delete blind.
        return cleanupUnusedSkip($invoice, 'panel unreachable');
    }

    $days = (int) ($settings['days'] ?? CLEANUP_UNUSED_DEFAULT_DAYS);
    if ($days < 1) {
        $days = CLEANUP_UNUSED_DEFAULT_DAYS;
    }
    $lastActivity = cleanupUnusedLastActivity($invoice, $live, $cachedRow, $lastOtherActivity, $now, $days);
    if ($lastActivity === null) {
        return cleanupUnusedSkip($invoice, 'no activity evidence');
    }
    if (!cleanupUnusedIsStale($lastActivity, $now, $days)) {
        $usedDays = max(0, (int) floor(($now - $lastActivity) / 86400));
        return cleanupUnusedSkip($invoice, sprintf('used %d days ago (needs %d)', $usedDays, $days));
    }
    $inactiveDays = max(0, (int) floor(($now - $lastActivity) / 86400));

    if ($dryRun) {
        error_log('mirza cleanup_unused: dry-run would delete invoice ' . $id . ' service ' . $username . ' (inactive ' . $inactiveDays . ' days)');
        return [
            'action' => 'would_delete',
            'id_invoice' => $id,
            'username' => $username,
            'panel' => $panelName,
            'inactive_days' => $inactiveDays,
            'notified' => false,
            'reason' => '',
        ];
    }

    $notified = false;
    if (!empty($settings['notify']) && cleanupUnusedNotifyMarker($invoice) === 0) {
        $notified = cleanupUnusedNotify($invoice, $inactiveDays, $now);
    }

    $remove = $panelObj->RemoveUser($panelName, $username);
    if (!cleanupUnusedRemovalSucceeded($remove)) {
        return cleanupUnusedSkip($invoice, 'panel removal failed: ' . cleanupUnusedResultMessage($remove));
    }

    try {
        $stmt = $pdo->prepare("DELETE FROM invoice WHERE id_invoice = ?");
        $stmt->execute([$id]);

        $terminal = CLEANUP_UNUSED_TERMINAL_OTHER_STATUSES;
        $placeholders = implode(',', array_fill(0, count($terminal), '?'));
        $stmt = $pdo->prepare("DELETE FROM service_other WHERE username = ? AND LOWER(COALESCE(status, '')) IN ($placeholders)");
        $stmt->execute(array_merge([$username], $terminal));
    } catch (Throwable $e) {
        error_log('mirza cleanup_unused: delete failed for invoice ' . $id . ': ' . $e->getMessage());
        return [
            'action' => 'skipped',
            'id_invoice' => $id,
            'username' => $username,
            'panel' => $panelName,
            'inactive_days' => $inactiveDays,
            'notified' => $notified,
            'reason' => 'database delete failed: ' . $e->getMessage(),
        ];
    }

    bustPanelDataCache($panelName, $username);
    error_log(
        'mirza cleanup_unused: deleted invoice ' . $id . ' service ' . $username . ' panel ' . $panelName
        . ' (inactive ' . $inactiveDays . ' days, notified: ' . ($notified ? 'yes' : 'no') . ')'
    );

    return [
        'action' => 'deleted',
        'id_invoice' => $id,
        'username' => $username,
        'panel' => $panelName,
        'inactive_days' => $inactiveDays,
        'notified' => $notified,
        'reason' => '',
    ];
}

/**
 * Cached panel snapshot (if any) for the used_traffic evidence. Cached rows are
 * only evidence, so any failure simply returns null.
 */
function cleanupUnusedCachedRow($pdo, string $panelName, string $username): ?array
{
    if ($panelName === '' || $username === '') {
        return null;
    }
    try {
        $stmt = $pdo->prepare("SELECT data, fetched_at FROM panel_data_cache WHERE cache_key = ? LIMIT 1");
        $stmt->execute([md5($panelName . "\x00" . $username)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    } catch (Throwable $e) {
        return null;
    }
}

function cleanupUnusedLastOtherActivity($pdo, string $username, int $now): ?int
{
    if ($username === '') {
        return null;
    }
    try {
        $stmt = $pdo->prepare("SELECT MAX(time) FROM service_other WHERE username = ?");
        $stmt->execute([$username]);

        return cleanupUnusedParseTime($stmt->fetchColumn(), $now);
    } catch (Throwable $e) {
        return null;
    }
}

// Test seam: tests/cleanup_unused_regression.php defines CLEANUP_UNUSED_TEST_MODE
// before including this file. Named functions above are still declared, but the
// cron bootstrap and the database loop are skipped.
if (defined('CLEANUP_UNUSED_TEST_MODE')) {
    return;
}

chdir(__DIR__);
ini_set('error_log', 'error_log');
date_default_timezone_set('Asia/Tehran');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../function.php';

$cleanupDirectRun = PHP_SAPI === 'cli'
    && isset($argv[0])
    && realpath($argv[0]) === realpath(__FILE__);
$cleanupDryRun = $cleanupDirectRun && in_array('--dry-run', array_slice($argv ?? [], 1), true);

$cleanupSettings = cleanupUnusedSettings([
    'statuscleanup' => getShopSettingValue('statuscleanup', 'offcleanup'),
    'cleanupdays' => getShopSettingValue('cleanupdays', (string) CLEANUP_UNUSED_DEFAULT_DAYS),
    'cleanupnotify' => getShopSettingValue('cleanupnotify', 'oncleanupnotify'),
]);
if (!$cleanupSettings['enabled']) {
    if ($cleanupDirectRun) {
        echo "cleanup_unused: disabled (set statuscleanup=oncleanup in the admin panel)\n";
    }
    // return (not exit): the shared cron dispatcher keeps running other jobs.
    return;
}

$cleanupPanelObj = new ManagePanel();
$cleanupTexts = languagechange();
$cleanupSetting = select("setting", "*");
$cleanupNow = time();

// Keyset pagination: a cursor over id_invoice prevents the oldest skipped
// rows (unreachable panel, no evidence, failed removal) from starving every
// other eligible invoice forever. The cursor wraps once a full pass is done.
$cleanupCursorFile = dirname(__DIR__) . '/storage/cleanup_unused_cursor.json';
$cleanupCursor = '';
$cleanupCursorState = json_decode((string) @file_get_contents($cleanupCursorFile), true);
if (is_array($cleanupCursorState)) {
    $cleanupCursor = trim((string) ($cleanupCursorState['last_id'] ?? ''));
}

$cleanupSql = "SELECT * FROM invoice WHERE Status IN ('end_of_time', 'end_of_volume', 'disabled', 'disablebyadmin', 'removeTime', 'removevolume', 'failed', 'unsuccessful')"
    . " AND username IS NOT NULL AND username != ''";
if ($cleanupCursor !== '') {
    $cleanupSql .= " AND id_invoice > :cursor";
}
$cleanupSql .= " ORDER BY id_invoice ASC LIMIT " . CLEANUP_UNUSED_MAX_PER_RUN;
$cleanupStmt = $pdo->prepare($cleanupSql);
if ($cleanupCursor !== '') {
    $cleanupStmt->bindValue(':cursor', $cleanupCursor, PDO::PARAM_STR);
}
$cleanupStmt->execute();
$cleanupRows = $cleanupStmt->fetchAll(PDO::FETCH_ASSOC);

if (!$cleanupDryRun) {
    if (!is_dir(dirname($cleanupCursorFile))) {
        @mkdir(dirname($cleanupCursorFile), 0775, true);
    }
    $cleanupNextCursor = count($cleanupRows) < CLEANUP_UNUSED_MAX_PER_RUN
        ? ''
        : (string) ($cleanupRows[count($cleanupRows) - 1]['id_invoice'] ?? '');
    @file_put_contents($cleanupCursorFile, json_encode(['last_id' => $cleanupNextCursor]));
}

$cleanupSummary = ['deleted' => 0, 'would_delete' => 0, 'notified' => 0, 'skipped' => 0, 'reasons' => []];
foreach ($cleanupRows as $cleanupInvoice) {
    $cleanupUsername = (string) ($cleanupInvoice['username'] ?? '');
    $cleanupPanelName = (string) ($cleanupInvoice['Service_location'] ?? '');
    $cleanupCached = cleanupUnusedCachedRow($pdo, $cleanupPanelName, $cleanupUsername);
    $cleanupOtherActivity = cleanupUnusedLastOtherActivity($pdo, $cleanupUsername, $cleanupNow);

    try {
        $cleanupResult = cleanupUnusedProcess(
            $cleanupInvoice,
            $cleanupPanelObj,
            $cleanupSettings,
            $cleanupNow,
            $cleanupDryRun,
            $cleanupCached,
            $cleanupOtherActivity
        );
    } catch (Throwable $e) {
        $cleanupResult = cleanupUnusedSkip($cleanupInvoice, 'exception: ' . $e->getMessage());
    }

    if (($cleanupResult['action'] ?? '') === 'deleted') {
        $cleanupSummary['deleted']++;
    } elseif (($cleanupResult['action'] ?? '') === 'would_delete') {
        $cleanupSummary['would_delete']++;
    } else {
        $cleanupSummary['skipped']++;
        $reasonKey = trim((string) strtok((string) ($cleanupResult['reason'] ?? 'unknown'), ':'));
        $cleanupSummary['reasons'][$reasonKey] = ($cleanupSummary['reasons'][$reasonKey] ?? 0) + 1;
    }
    if (!empty($cleanupResult['notified'])) {
        $cleanupSummary['notified']++;
    }

    if ($cleanupDirectRun) {
        if (($cleanupResult['action'] ?? '') === 'would_delete') {
            echo sprintf(
                "[dry-run] would delete invoice %s service %s panel %s (inactive %d days)\n",
                $cleanupResult['id_invoice'],
                $cleanupResult['username'],
                $cleanupResult['panel'],
                (int) $cleanupResult['inactive_days']
            );
        } elseif (($cleanupResult['action'] ?? '') === 'deleted') {
            echo sprintf("[deleted] invoice %s service %s\n", $cleanupResult['id_invoice'], $cleanupResult['username']);
        } elseif (($cleanupResult['action'] ?? '') === 'skipped') {
            echo sprintf("[skip] invoice %s service %s: %s\n", $cleanupResult['id_invoice'], $cleanupResult['username'], $cleanupResult['reason']);
        }
    }
}

if ($cleanupDryRun) {
    if ($cleanupDirectRun) {
        echo sprintf(
            "cleanup_unused dry-run: %d would be deleted, %d skipped (cleanupdays=%d)\n",
            $cleanupSummary['would_delete'],
            $cleanupSummary['skipped'],
            $cleanupSettings['days']
        );
    }
    return;
}

$cleanupReasonLines = '';
foreach ($cleanupSummary['reasons'] as $reason => $count) {
    $cleanupReasonLines .= "\n• " . $reason . ': ' . $count;
}

if (($cleanupSummary['deleted'] > 0 || $cleanupSummary['skipped'] > 0) && !isTelegramChatIdEmpty($cleanupSetting['Channel_Report'] ?? '')) {
    $cleanupTopic = select("topicid", "idreport", "report", "reportcron", "select");
    $cleanupReport = $cleanupTexts['Admin']['report']['cleanupUnused']
        ?? "🧹 Unused subscription cleanup\n\n🗑 Deleted: %s\n📨 Notified: %s\n⏭ Skipped: %s%s";
    $cleanupPayload = [
        'chat_id' => $cleanupSetting['Channel_Report'],
        'text' => sprintf($cleanupReport, $cleanupSummary['deleted'], $cleanupSummary['notified'], $cleanupSummary['skipped'], $cleanupReasonLines),
        'parse_mode' => 'HTML',
    ];
    // Only forum groups accept a topic id; plain groups reject thread 0.
    if ((int) ($cleanupTopic['idreport'] ?? 0) > 0) {
        $cleanupPayload['message_thread_id'] = (int) $cleanupTopic['idreport'];
    }
    telegram('sendmessage', $cleanupPayload);
}

if ($cleanupDirectRun) {
    echo sprintf(
        "cleanup_unused: deleted %d, notified %d, skipped %d (cleanupdays=%d)\n",
        $cleanupSummary['deleted'],
        $cleanupSummary['notified'],
        $cleanupSummary['skipped'],
        $cleanupSettings['days']
    );
}
