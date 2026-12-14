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

require_once __DIR__ . '/guard.php';
mirza_cron_guard_or_exit();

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

// Statuses that mean the service is still owned by a live or renewable invoice
// (the set used by autoextend, the panels and the miniapp). end_of_time and
// end_of_volume are renewable, so a sibling in those states must protect the
// shared panel user just like an active one. disabled/expired states are not
// included: nothing will renew those.
const CLEANUP_UNUSED_LIVE_STATUSES = [
    'active',
    'sendedwarn',
    'send_on_hold',
    'end_of_time',
    'end_of_volume',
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
 * used_traffic == 0 is NOT proof of "never used": panels reset traffic
 * monthly (and ResetUserDataUsage exists), so a zero counter can hide years of
 * real usage. With zero traffic we still require one of the fresh evidence
 * sources above; time_sell and service_other times only act as lower bounds.
 */
function cleanupUnusedLastActivity(array $invoice, ?array $live, ?array $cachedRow, ?int $lastOtherActivity, int $now, int $days): ?int
{
    $candidates = [];
    $proof = [];

    $usedTraffic = is_array($live) ? ($live['used_traffic'] ?? null) : null;
    $zeroTraffic = is_numeric($usedTraffic) && (float) $usedTraffic === 0.0;

    if ($zeroTraffic) {
        // Only a lower bound: a recent sale/extension must still block cleanup,
        // but an old one cannot prove inactivity on its own.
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

    if (!$proof) {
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
        $sent = sendmessage($invoice['id_user'] ?? '', $message, null, 'HTML', $invoice['bottype'] ?? null);
    } catch (Throwable $e) {
        error_log('mirza cleanup_unused: notify failed for invoice ' . (string) ($invoice['id_invoice'] ?? '?') . ': ' . $e->getMessage());
        return false;
    }
    // sendmessage() returns Telegram's ['ok' => bool] (the regression harness may
    // return a plain bool). Persist the marker only after a successful send, so a
    // failed notice is retried on the next run instead of being lost forever.
    $sentOk = is_array($sent) ? (bool) ($sent['ok'] ?? false) : $sent !== false;
    if (!$sentOk) {
        error_log('mirza cleanup_unused: notify not delivered for invoice ' . (string) ($invoice['id_invoice'] ?? '?'));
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
 * Number of other invoices for the same service that are still live or
 * renewable. A FRESH panel_migrate claim (within PanelMigrator::CLAIM_TTL)
 * counts as live too; a stale claim (crashed worker) no longer protects the
 * shared panel user. Returns null when the check itself failed (caller must
 * skip).
 */
function cleanupUnusedLiveSiblingCount($pdo, string $username, string $panelName, string $id, int $now = 0): ?int
{
    if ($now <= 0) {
        $now = time();
    }
    try {
        $liveStatuses = CLEANUP_UNUSED_LIVE_STATUSES;
        $placeholders = implode(',', array_fill(0, count($liveStatuses), '?'));
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM invoice WHERE username = ? AND Service_location = ? AND id_invoice != ?"
            . " AND (LOWER(COALESCE(Status, '')) IN ($placeholders)"
            . " OR (migrate_state IS NOT NULL AND migrate_claimed_at IS NOT NULL AND migrate_claimed_at >= ?))"
        );
        $stmt->execute(array_merge([$username, $panelName, $id], $liveStatuses, [$now - PanelMigrator::CLAIM_TTL]));

        return (int) $stmt->fetchColumn();
    } catch (Throwable $e) {
        error_log('mirza cleanup_unused: sibling check failed: ' . $e->getMessage());

        return null;
    }
}

/**
 * Re-read an invoice immediately before destructive work and confirm it still
 * matches the batch criteria. Returns the fresh row, or null when it changed
 * (renewed, re-enabled, reassigned) and must not be touched.
 *
 * This closes the window between the batch SELECT and the panel removal: the
 * row may have been renewed by the user or by autoextend in between.
 */
function cleanupUnusedRevalidate($pdo, array $invoice): ?array
{
    $id = trim((string) ($invoice['id_invoice'] ?? ''));
    $idUser = (string) ($invoice['id_user'] ?? '');
    $username = trim((string) ($invoice['username'] ?? ''));
    $panelName = trim((string) ($invoice['Service_location'] ?? ''));
    if ($id === '' || $username === '' || $panelName === '') {
        return null;
    }

    try {
        $stmt = $pdo->prepare("SELECT * FROM invoice WHERE id_invoice = ? LIMIT 1");
        $stmt->execute([$id]);
        $fresh = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($fresh)) {
            return null;
        }
        if ((string) ($fresh['id_user'] ?? '') !== $idUser) {
            return null;
        }
        // Reassignment must never let us remove the panel user of another service.
        if (trim((string) ($fresh['username'] ?? '')) !== $username) {
            return null;
        }
        if (trim((string) ($fresh['Service_location'] ?? '')) !== $panelName) {
            return null;
        }
        if (!cleanupUnusedStatusAllowed($fresh['Status'] ?? '')) {
            return null;
        }
        if ((string) ($fresh['auto_extend'] ?? '0') === '1') {
            return null;
        }
        // R1: a panel_migrate claim owns this invoice only while it is FRESH
        // (within the shared PanelMigrator::CLAIM_TTL); never race a live
        // migration by removing its panel user, but a stale claim (crashed
        // worker) no longer blocks us.
        if (PanelMigrator::claimIsActive($fresh, time())) {
            return null;
        }
        // A pending payment for this service means the invoice may still become
        // paid: leave it (and its panel user) alone.
        $terminal = CLEANUP_UNUSED_TERMINAL_OTHER_STATUSES;
        $placeholders = implode(',', array_fill(0, count($terminal), '?'));
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM service_other WHERE username = ? AND LOWER(COALESCE(status, '')) NOT IN ($placeholders)");
        $stmt->execute(array_merge([$username], $terminal));
        if ((int) $stmt->fetchColumn() > 0) {
            return null;
        }
        // A sibling may have become live since the batch check; removing the
        // shared panel user would destroy it. Unknown count (query error) = skip.
        $siblings = cleanupUnusedLiveSiblingCount($pdo, $username, $panelName, $id);
        if ($siblings === null || $siblings > 0) {
            return null;
        }

        return $fresh;
    } catch (Throwable $e) {
        error_log('mirza cleanup_unused: revalidation failed for invoice ' . $id . ': ' . $e->getMessage());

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
 * Release cleanup's own claim on an invoice (token-scoped, so it can never
 * clear a claim a later migration took over). Best-effort: a failure only
 * leaves the claim to expire on its own after PanelMigrator::CLAIM_TTL.
 */
function cleanupUnusedReleaseClaim(string $idInvoice, string $token): void
{
    global $pdo;
    if ($token === '') {
        return;
    }
    try {
        $stmt = $pdo->prepare("UPDATE invoice SET migrate_state = NULL, migrate_token = NULL, migrate_claimed_at = NULL WHERE id_invoice = ? AND migrate_token = ?");
        $stmt->execute([$idInvoice, $token]);
    } catch (Throwable $e) {
        error_log('mirza cleanup_unused: claim release failed for invoice ' . $idInvoice . ': ' . $e->getMessage());
    }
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
    // Auto-renew owns this invoice: it may be renewed at any moment, so the
    // cleanup must never remove its panel user.
    if ((string) ($invoice['auto_extend'] ?? '0') === '1') {
        return cleanupUnusedSkip($invoice, 'auto-renew is enabled');
    }
    if ($panelName === '') {
        return cleanupUnusedSkip($invoice, 'panel location missing');
    }

    // A second, still-live invoice for the same service would be destroyed by
    // removing the shared panel user. Unknown count (query error) = skip.
    $siblings = cleanupUnusedLiveSiblingCount($pdo, $username, $panelName, $id, $now);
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

    // Re-read before doing anything visible (including the notice): the batch
    // snapshot can be minutes old and the invoice may have been renewed,
    // re-enabled or reassigned in the meantime.
    $fresh = cleanupUnusedRevalidate($pdo, $invoice);
    if ($fresh === null) {
        return cleanupUnusedSkip($invoice, 'invoice changed since selection');
    }
    $invoice = array_merge($invoice, $fresh);
    $id = trim((string) ($invoice['id_invoice'] ?? $id));
    $username = trim((string) ($invoice['username'] ?? $username));
    $panelName = trim((string) ($invoice['Service_location'] ?? $panelName));
    $idUser = (string) ($invoice['id_user'] ?? '');

    $notified = false;
    if (!empty($settings['notify']) && cleanupUnusedNotifyMarker($invoice) === 0) {
        $notified = cleanupUnusedNotify($invoice, $inactiveDays, $now);
    }

    // Re-check immediately before the destructive step: sending the notice
    // (and the panel read before it) may have taken a while.
    $fresh = cleanupUnusedRevalidate($pdo, $invoice);
    if ($fresh === null) {
        return cleanupUnusedSkip($invoice, 'invoice changed since selection');
    }
    $invoice = array_merge($invoice, $fresh);
    $id = trim((string) ($invoice['id_invoice'] ?? $id));
    $username = trim((string) ($invoice['username'] ?? $username));
    $panelName = trim((string) ($invoice['Service_location'] ?? $panelName));
    $idUser = (string) ($invoice['id_user'] ?? '');

    if ($dryRun) {
        // Unreachable by construction (the dry-run branch returns above). Keep
        // it as a hard assertion: a dry run must never reach a destructive step.
        throw new RuntimeException('dry-run reached the destructive removal step');
    }

    // R1: claim the invoice atomically (same stale-claim predicate the
    // migration engine and autoextend use, shared TTL) so a migration that
    // reclaims this row between the re-check and our panel removal wins, and
    // we back off instead of deleting the service it just took over.
    $cleanupClaimToken = bin2hex(random_bytes(8));
    $cleanupClaimOwned = false;
    try {
        $cleanupClaimStmt = $pdo->prepare(
            "UPDATE invoice SET migrate_state = 'migrating', migrate_token = ?, migrate_claimed_at = ?"
            . " WHERE id_invoice = ? AND (migrate_state IS NULL OR migrate_claimed_at IS NULL OR migrate_claimed_at < ?)"
        );
        $cleanupClaimStmt->execute([$cleanupClaimToken, $now, $id, $now - PanelMigrator::CLAIM_TTL]);
        try {
            $cleanupClaimOwned = ($cleanupClaimStmt->rowCount() === 1);
        } catch (Throwable $e) {
            // Test seams whose statement object has no rowCount(): keep the
            // legacy behavior (proceed) instead of fataling the whole run.
            $cleanupClaimOwned = true;
        }
    } catch (Throwable $e) {
        error_log('mirza cleanup_unused: claim failed for invoice ' . $id . ': ' . $e->getMessage());
        $cleanupClaimOwned = false;
    }
    if (!$cleanupClaimOwned) {
        return cleanupUnusedSkip($invoice, 'migration claimed the invoice before removal');
    }

    try {
        $remove = $panelObj->RemoveUser($panelName, $username);
        if (!cleanupUnusedRemovalSucceeded($remove)) {
            return cleanupUnusedSkip($invoice, 'panel removal failed: ' . cleanupUnusedResultMessage($remove));
        }

        try {
            // Conditional delete: if the row stopped matching the batch criteria
            // between the re-check and here, delete nothing instead of destroying a
            // renewed invoice. Status is normalized exactly like the eligibility
            // check, and username/id_user pin the row we removed from the panel.
            $allowed = CLEANUP_UNUSED_ALLOWED_STATUSES;
            $allowedPlaceholders = implode(',', array_fill(0, count($allowed), '?'));
            $stmt = $pdo->prepare(
                "DELETE FROM invoice WHERE id_invoice = ? AND username = ? AND id_user = ?"
                . " AND LOWER(TRIM(COALESCE(Status, ''))) IN ($allowedPlaceholders) AND COALESCE(auto_extend, '0') <> '1'"
            );
            $stmt->execute(array_merge([$id, $username, $idUser], $allowed));
            if ((int) $stmt->rowCount() !== 1) {
                error_log('mirza cleanup_unused: invoice ' . $id . ' changed during removal; panel user ' . $username . ' was removed but the invoice was kept');
                return [
                    'action' => 'skipped',
                    'id_invoice' => $id,
                    'username' => $username,
                    'panel' => $panelName,
                    'inactive_days' => $inactiveDays,
                    'notified' => $notified,
                    'reason' => 'invoice changed before delete',
                ];
            }

            // User-scoped purge: a same-named service on another panel/user must
            // never lose its payment bookkeeping.
            $terminal = CLEANUP_UNUSED_TERMINAL_OTHER_STATUSES;
            $placeholders = implode(',', array_fill(0, count($terminal), '?'));
            $stmt = $pdo->prepare("DELETE FROM service_other WHERE username = ? AND id_user = ? AND LOWER(COALESCE(status, '')) IN ($placeholders)");
            $stmt->execute(array_merge([$username, $idUser], $terminal));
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
    } finally {
        cleanupUnusedReleaseClaim($id, $cleanupClaimToken);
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

// The shared panel_migrate claim predicate lives with the migration engine.
// The file is pure definitions (class + helper functions, no side effects), so
// it is loaded in every mode — production and the regression harness alike.
require_once __DIR__ . '/../panels/PanelMigrator.php';

// Test seam: tests/cleanup_unused_regression.php defines CLEANUP_UNUSED_TEST_MODE
// before including this file. Named functions above are still declared, but the
// cron bootstrap and the database loop are skipped.
if (defined('CLEANUP_UNUSED_TEST_MODE')) {
    return;
}

// Capture the invocation path BEFORE chdir(__DIR__): a relative $argv[0]
// ("cronbot/cleanup_unused.php") no longer resolves from the cronbot directory,
// which used to silently turn the documented --dry-run into a real deletion run.
$cleanupInvocation = PHP_SAPI === 'cli' && isset($argv[0]) ? (string) $argv[0] : '';
$cleanupInvocationReal = $cleanupInvocation !== '' ? realpath($cleanupInvocation) : false;

chdir(__DIR__);
ini_set('error_log', 'error_log');
date_default_timezone_set('Asia/Tehran');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../function.php';

$cleanupDirectRun = PHP_SAPI === 'cli' && $cleanupInvocation !== '' && (
    ($cleanupInvocationReal !== false && $cleanupInvocationReal === realpath(__FILE__))
    || ($cleanupInvocationReal === false && basename($cleanupInvocation) === basename(__FILE__))
);
// --dry-run always wins, even when the invocation path cannot be resolved:
// asking for a dry run must never cause real deletions.
$cleanupDryRun = in_array('--dry-run', array_slice($argv ?? [], 1), true);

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
    . " AND COALESCE(auto_extend, '0') <> '1'"
    . " AND (migrate_state IS NULL OR migrate_claimed_at IS NULL OR migrate_claimed_at < :stale_claim)"
    . " AND username IS NOT NULL AND username != ''";
if ($cleanupCursor !== '') {
    $cleanupSql .= " AND id_invoice > :cursor";
}
$cleanupSql .= " ORDER BY id_invoice ASC LIMIT " . CLEANUP_UNUSED_MAX_PER_RUN;
$cleanupStmt = $pdo->prepare($cleanupSql);
// R1: a stale claim (crashed migration worker) stops blocking cleanup after
// the shared CLAIM_TTL; only a FRESH claim protects the row.
$cleanupStmt->bindValue(':stale_claim', $cleanupNow - PanelMigrator::CLAIM_TTL, PDO::PARAM_INT);
if ($cleanupCursor !== '') {
    $cleanupStmt->bindValue(':cursor', $cleanupCursor, PDO::PARAM_STR);
}
$cleanupStmt->execute();
$cleanupRows = $cleanupStmt->fetchAll(PDO::FETCH_ASSOC);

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

// Persist the cursor only after the batch was processed: a crash mid-batch then
// re-processes rows (safe) instead of skipping them forever. The old code saved
// it before processing, so any fatal error lost a whole page of invoices.
if (!$cleanupDryRun) {
    $cleanupCursorDir = dirname($cleanupCursorFile);
    if (!is_dir($cleanupCursorDir) && !@mkdir($cleanupCursorDir, 0775, true) && !is_dir($cleanupCursorDir)) {
        error_log('mirza cleanup_unused: cursor directory is not writable: ' . $cleanupCursorDir);
    } else {
        $cleanupNextCursor = count($cleanupRows) < CLEANUP_UNUSED_MAX_PER_RUN
            ? ''
            : (string) ($cleanupRows[count($cleanupRows) - 1]['id_invoice'] ?? '');
        if (@file_put_contents($cleanupCursorFile, json_encode(['last_id' => $cleanupNextCursor])) === false) {
            error_log('mirza cleanup_unused: failed to persist cursor to ' . $cleanupCursorFile);
        }
    }
}

// Runtime assertion: --dry-run must perform zero removals and zero deletes.
// If this ever trips, abort loudly instead of reporting a successful dry run.
if ($cleanupDryRun && ($cleanupSummary['deleted'] > 0 || $cleanupSummary['notified'] > 0)) {
    fwrite(STDERR, "cleanup_unused: FATAL: dry-run performed destructive actions (deleted=" . $cleanupSummary['deleted'] . ", notified=" . $cleanupSummary['notified'] . ")\n");
    exit(2);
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
