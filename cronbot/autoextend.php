<?php
// Retry policy: technical failures (panel/network/bot outages) are retried
// every 3-5 cron runs for up to 24h without consuming the business attempt
// budget. Non-technical business/config failures keep a per-episode attempt
// budget that resets when the last attempt is older than
// AUTOEXTEND_ATTEMPT_WINDOW; deterministic config errors disable immediately
// and a disabled panel counts as an attempt (AUTOEXTEND_MAX_RETRIES is the
// hard cap).
require_once __DIR__ . '/guard.php';
mirza_cron_guard_or_exit();
require_once __DIR__ . '/../lib/autoextend.php';

const AUTOEXTEND_ATTEMPT_WINDOW = 86400; // 24h
const AUTOEXTEND_VOLUME_THRESHOLD_BYTES = 104857600; // 100MB of traffic left
const AUTOEXTEND_TIME_THRESHOLD_SECONDS = 3600; // 1 hour to expiry
const AUTOEXTEND_REPORT_THROTTLE = 259200; // 3 days

// The panel_migrate claim TTL (PanelMigrator::CLAIM_TTL) and the shared
// fresh-claim predicate live with the migration engine. The file is pure
// definitions (class + helper functions, no side effects), so it is loaded in
// every mode — production and the regression harness alike.
require_once __DIR__ . '/../panels/PanelMigrator.php';

// Test seam: the regression harness defines AUTOEXTEND_TEST_MODE before including
// this file. Named functions below are still declared, but the cron bootstrap and
// the database loop are skipped. Production runs are unaffected.
if (defined('AUTOEXTEND_TEST_MODE')) {
    return;
}
chdir(__DIR__);
ini_set('error_log', 'error_log');
date_default_timezone_set('Asia/Tehran');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../function.php';

$setting = select("setting", "*");
// This script is included in the dispatcher's variable scope, so never reuse
// its own status variable name here: run.php persists that state to
// storage/cron_status.json in its finally block.
$autoextendToggle = json_decode((string) $setting['cron_status'], true) ?: [];
if (($autoextendToggle['autoextend'] ?? true) === false) {
    // return (not exit) so the shared cron dispatcher keeps running other jobs.
    return;
}

$ManagePanel = new ManagePanel();
$faLang = languagechange(dirname(__DIR__), 'fa');
$now = time();
$throttleSeconds = AUTOEXTEND_REPORT_THROTTLE;

// The selection gate must be shorter than the 5-minute cron cadence, otherwise
// every other run would skip services that were just processed. This column is
// shared with NoticationsService, so the narrower window stays local to this job.
// R1: a migrate claim blocks auto-renew only while it is FRESH (within
// PanelMigrator::CLAIM_TTL). A claim left by a crashed migration worker
// (SIGKILL/PHP fatal skip the engine's finally block) goes stale after the
// TTL and the invoice becomes renewable again instead of blocked forever.
// Technical-retry backoff is a separate gate: auto_extend_next_retry_at = 0
// means no episode, otherwise the row waits until that tick. time_cron keeps
// its claim/notification-dedupe meaning and is not repurposed for backoff.
$stmt = $pdo->prepare("SELECT * FROM invoice WHERE auto_extend = '1' AND Status IN ('active', 'sendedwarn', 'send_on_hold', 'end_of_time', 'end_of_volume') AND (time_cron <= :t OR time_cron IS NULL) AND (auto_extend_next_retry_at = 0 OR auto_extend_next_retry_at <= :now_retry) AND (migrate_state IS NULL OR migrate_claimed_at IS NULL OR migrate_claimed_at < :stale_claim) ORDER BY time_sell ASC LIMIT 50");
$stmt->execute([':t' => $now - 240, ':now_retry' => $now, ':stale_claim' => $now - PanelMigrator::CLAIM_TTL]);
$invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Claim each row atomically. Setting time_cron to $now makes the row newer
// than the 4-minute selection window, so a concurrent dispatcher's claim
// misses and it skips the invoice instead of charging it twice. The retry gate
// is re-checked here too: a row rescheduled between selection and claim loses
// the race and is skipped instead of being renewed early.
$claimStmt = $pdo->prepare("UPDATE invoice SET time_cron = ? WHERE id_invoice = ? AND (time_cron IS NULL OR time_cron <= ?) AND (auto_extend_next_retry_at = 0 OR auto_extend_next_retry_at <= ?)");
foreach ($invoices as $invoice) {
    $claimStmt->execute([$now, $invoice['id_invoice'], $now - 240, $now]);
    if ($claimStmt->rowCount() !== 1) {
        continue;
    }
    clearSelectCache('invoice');
    try {
        // Legacy window argument: retained for the regression harness only;
        // eligibility now uses the fixed threshold constants below.
        autoExtendProcess($invoice, $ManagePanel, 0, $now, $throttleSeconds);
    } catch (Throwable $e) {
        error_log('mirza autoextend: invoice ' . $invoice['id_invoice'] . ': ' . $e->getMessage());
        try {
            // Re-read the row: the snapshot may be stale if the exception was
            // thrown after a successful renewal/reset. An unexpected exception
            // is a technical bot-side failure: it starts/continues the 24h
            // retry episode instead of consuming a business attempt.
            $current = select("invoice", "*", "id_invoice", $invoice['id_invoice'], "select");
            if ($current && (string) ($current['auto_extend'] ?? '1') === '1') {
                autoExtendHandleTechnicalFailure($current, 'exception: ' . $e->getMessage(), $throttleSeconds, (string) ($current['Service_location'] ?? ''), 'bot');
            }
        } catch (Throwable $e2) {
            error_log('mirza autoextend: failure bookkeeping failed: ' . $e2->getMessage());
        }
    }
}

function autoExtendProcess($invoice, $panelObj, int $windowSeconds, int $now, int $throttleSeconds): void
{
    global $pdo;
    // $windowSeconds is retained only for signature compatibility with the
    // regression harness. The old daywarn window clamp is gone; eligibility is
    // decided by the fixed thresholds below.
    // A copy of a row that was already disabled (e.g. exhausted retries in a
    // previous run) must not renew or notify again.
    if ((string) ($invoice['auto_extend'] ?? '1') !== '1') {
        return;
    }

    // panel_migrate claim guard (TTL-aware, R1): a claim is active only while
    // migrate_state is set AND migrate_claimed_at is within the shared
    // PanelMigrator::CLAIM_TTL. A claim left by a crashed migration worker
    // (SIGKILL/PHP fatal skip the engine's finally block) goes stale after
    // the TTL, so it can never block auto-renew indefinitely. Re-read after
    // panel resolution so a claim taken between selection and processing
    // wins silently.
    if (PanelMigrator::claimIsActive($invoice, $now)) {
        return;
    }
    $freshInvoice = select("invoice", "*", "id_invoice", $invoice['id_invoice'], "select");
    if (is_array($freshInvoice) && PanelMigrator::claimIsActive($freshInvoice, $now)) {
        return;
    }

    // Take the claim atomically with the exact stale-claim predicate the
    // migration engine uses, so a migration that grabs the invoice between
    // the guard and now wins and we back off instead of racing it (a raced
    // renewal would charge the customer for traffic a migration then moves
    // to another panel). The claim is released in the finally below.
    $autoClaimToken = bin2hex(random_bytes(8));
    $autoClaimOwned = false;
    try {
        $autoClaimStmt = $pdo->prepare(
            "UPDATE invoice SET migrate_state = 'migrating', migrate_token = ?, migrate_claimed_at = ?"
            . " WHERE id_invoice = ? AND (migrate_state IS NULL OR migrate_claimed_at IS NULL OR migrate_claimed_at < ?)"
        );
        $autoClaimStmt->execute([$autoClaimToken, $now, $invoice['id_invoice'], $now - PanelMigrator::CLAIM_TTL]);
        try {
            $autoClaimOwned = ($autoClaimStmt->rowCount() === 1);
        } catch (Throwable $e) {
            // Test seams whose statement object has no rowCount(): keep the
            // legacy behavior (proceed) instead of fataling the whole run.
            $autoClaimOwned = true;
        }
    } catch (Throwable $e) {
        error_log('mirza autoextend: claim failed for invoice ' . (string) ($invoice['id_invoice'] ?? '?') . ': ' . $e->getMessage());
        $autoClaimOwned = false;
    }
    if (!$autoClaimOwned) {
        return;
    }
    try {
        $panel = select("marzban_panel", "*", "name_panel", $invoice['Service_location'], "select");
        if (!$panel) {
            autoExtendNotify($invoice, 'autoRenewPanelGone', ['{username}' => $invoice['username']], $throttleSeconds);
            autoExtendReport($invoice, 'config error: panel removed', $invoice['Service_location'], $throttleSeconds);
            update("invoice", "auto_extend", "0", "id_invoice", $invoice['id_invoice']);
            update("invoice", "auto_extend_tech_started_at", "0", "id_invoice", $invoice['id_invoice']);
            update("invoice", "auto_extend_next_retry_at", "0", "id_invoice", $invoice['id_invoice']);
            return;
        }
        if ($panel['status'] == "disabled") {
            autoExtendHandleFailure($invoice, 'panel disabled', false, $throttleSeconds, $panel['name_panel'], 'panel', 'panelDown');
            return;
        }
        $user = select("user", "*", "id", $invoice['id_user'], "select");
        if (!$user) {
            return;
        }
        $live = $panelObj->DataUser($panel['name_panel'], $invoice['username']);
        if (!is_array($live) || ($live['status'] ?? '') == "Unsuccessful") {
            $liveMsg = is_array($live) ? (string) ($live['msg'] ?? '') : '';
            if (stripos($liveMsg, 'panel not found') !== false) {
                // Deterministic: the panel mapping is gone, retrying cannot help.
                autoExtendNotify($invoice, 'autoRenewPanelGone', ['{username}' => $invoice['username']], $throttleSeconds);
                autoExtendReport($invoice, 'config error: panel not found', $panel['name_panel'], $throttleSeconds);
                update("invoice", "auto_extend", "0", "id_invoice", $invoice['id_invoice']);
                update("invoice", "auto_extend_tech_started_at", "0", "id_invoice", $invoice['id_invoice']);
                update("invoice", "auto_extend_next_retry_at", "0", "id_invoice", $invoice['id_invoice']);
            } elseif (stripos($liveMsg, 'user not found') !== false) {
                // Panels report this with differing casing ("User not found",
                // "user not found"); match case-insensitively and stop retrying.
                autoExtendNotify($invoice, 'autoRenewPanelGone', ['{username}' => $invoice['username']], $throttleSeconds);
                autoExtendReport($invoice, 'config error: service missing on panel', $panel['name_panel'], $throttleSeconds);
                update("invoice", "auto_extend", "0", "id_invoice", $invoice['id_invoice']);
                update("invoice", "auto_extend_tech_started_at", "0", "id_invoice", $invoice['id_invoice']);
                update("invoice", "auto_extend_next_retry_at", "0", "id_invoice", $invoice['id_invoice']);
            } else {
                // Transient panel/network failure: a technical failure. It is
                // retried for up to 24h without consuming the business
                // attempt budget.
                autoExtendHandleTechnicalFailure($invoice, $liveMsg !== '' ? $liveMsg : 'panel read failed', $throttleSeconds, $panel['name_panel'], 'panel');
            }
            return;
        }
        // Renew when EITHER condition holds:
        //  - at most 100MB of traffic is left on a positive (non-unlimited)
        //    limit, regardless of the service status (it can still be
        //    'active'), OR
        //  - the service expires within 1 hour (already-expired values
        //    included).
        $dataLimit = $live['data_limit'] ?? null;
        $usedTraffic = $live['used_traffic'] ?? null;
        $lowVolume = is_numeric($dataLimit) && (float) $dataLimit > 0
            && is_numeric($usedTraffic)
            && ((float) $dataLimit - (float) $usedTraffic) <= AUTOEXTEND_VOLUME_THRESHOLD_BYTES;
        $expireRaw = $live['expire'] ?? null;
        // Non-numeric/missing expire must not be subtracted: PHP 8 throws on
        // arithmetic with non-numeric strings, and 0 would look permanently
        // expired.
        $lowTime = is_numeric($expireRaw)
            && ((float) $expireRaw - $now) <= AUTOEXTEND_TIME_THRESHOLD_SECONDS;
        if (!$lowVolume && !$lowTime) {
            return;
        }
        $product = autoExtendResolveProduct($invoice, $user, $panel);
        if ($product === 'gone') {
            autoExtendNotify($invoice, 'autoRenewProductGone', ['{username}' => $invoice['username']], $throttleSeconds);
            autoExtendReport($invoice, 'config error: product no longer in shop', $panel['name_panel'], $throttleSeconds);
            update("invoice", "auto_extend", "0", "id_invoice", $invoice['id_invoice']);
            update("invoice", "auto_extend_tech_started_at", "0", "id_invoice", $invoice['id_invoice']);
            update("invoice", "auto_extend_next_retry_at", "0", "id_invoice", $invoice['id_invoice']);
            return;
        }
        if ($product === null) {
            autoExtendHandleFailure($invoice, 'could not resolve product', true, $throttleSeconds, $panel['name_panel'], 'config');
            return;
        }
        // Charge the same effective price the auto-renew picker showed: the
        // shared helper applies the global sale (unless the custom-volume
        // resolver already applied it and marked the result) and then the
        // per-user pricediscount, exactly like the picker and manual renew.
        $price = autoExtendEffectivePrice((float) $product['price_product'], !empty($product['sale_applied']), $user['pricediscount'] ?? 0);
        $reservedSpec = json_decode((string) ($invoice['auto_extend_spec'] ?? ''), true);
        $renewAtAnyPrice = is_array($reservedSpec) ? (int) ($reservedSpec['price_lock'] ?? 1) === 1 : true;
        $oldPrice = (float) $invoice['price_product'];
        if (!$renewAtAnyPrice && $oldPrice > 0 && $price > $oldPrice + 0.009) {
            $lastMsg = (int) ($invoice['auto_extend_msg_at'] ?? 0);
            $throttled = $lastMsg > 0 && (time() - $lastMsg) < $throttleSeconds;
            autoExtendNotify($invoice, 'autoRenewPriceHold', [
                '{username}' => $invoice['username'],
                '{old}' => number_format($oldPrice, 0),
                '{new}' => number_format($price, 0),
            ], $throttleSeconds);
            if (!$throttled) {
                autoExtendReport($invoice, 'price rose ' . number_format($oldPrice, 0) . ' -> ' . number_format($price, 0) . ' Toman; held by price-lock policy', $panel['name_panel'], $throttleSeconds);
            }
            return;
        }
        autoExtendMaybeRechargeHint($invoice, $user, $price);
        if ($price > 0 && !deductBalance($user, $price)) {
            autoExtendHandleFailure($invoice, 'insufficient wallet balance', false, $throttleSeconds, $panel['name_panel'], 'balance', 'balanceLow', [
                '{need}' => number_format($price, 0),
                '{have}' => number_format((float) $user['Balance'], 0),
            ]);
            return;
        }
        // Pass the already-resolved rows so ManagePanel::extend() does not
        // repeat the panel/product lookups with potentially stale codes.
        try {
            $extend = $panelObj->extend($panel['Methodextend'], $product['Volume_constraint'], $product['Service_time'], $invoice['username'], $product['code_product'], $panel['code_panel'], $panel, $product);
        } catch (Throwable $e) {
            // A panel driver exception is a technical failure, not an uncaught
            // crash: refund below and route it through the 24h retry episode.
            $extend = ['status' => false, 'msg' => 'exception: ' . $e->getMessage()];
        }
        if (!is_array($extend) || empty($extend['status'])) {
            if ($price > 0) {
                addBalance($user['id'], $price);
            }
            $rawMsg = is_array($extend) ? ($extend['msg'] ?? 'unknown') : 'unknown';
            $errMsg = is_scalar($rawMsg) ? (string) $rawMsg : json_encode($rawMsg, JSON_UNESCAPED_UNICODE);
            $configError = autoExtendIsConfigError($errMsg);
            if ($configError) {
                autoExtendHandleFailure($invoice, $errMsg, true, $throttleSeconds, $panel['name_panel'], 'config');
            } else {
                autoExtendHandleTechnicalFailure($invoice, $errMsg, $throttleSeconds, $panel['name_panel'], 'panel');
            }
            return;
        }
        // The renewal itself succeeded from here on. Post-processing
        // (bookkeeping, service_other row, user message, report) must never be
        // mistaken for a failed renewal: an exception here is logged and
        // reported, but it does not consume a retry, does not disable
        // auto-renew and must not tell the user that the balance was not
        // deducted.
        try {
            autoExtendFinishRenewal($invoice, $panel, $product, $price, $extend, $live);
        } catch (Throwable $e) {
            error_log('mirza autoextend: invoice ' . $invoice['id_invoice'] . ' renewed but post-processing failed: ' . $e->getMessage());
            try {
                update("invoice", "auto_extend_attempts", "0", "id_invoice", $invoice['id_invoice']);
                update("invoice", "auto_extend_last_attempt", "0", "id_invoice", $invoice['id_invoice']);
                update("invoice", "auto_extend_tech_started_at", "0", "id_invoice", $invoice['id_invoice']);
                update("invoice", "auto_extend_next_retry_at", "0", "id_invoice", $invoice['id_invoice']);
            } catch (Throwable $e2) {
                error_log('mirza autoextend: could not reset attempts after a successful renewal: ' . $e2->getMessage());
            }
            try {
                autoExtendReport($invoice, 'renewed but post-processing failed: ' . $e->getMessage(), $panel['name_panel'], 0);
            } catch (Throwable $e2) {
                error_log('mirza autoextend: could not report the post-renewal failure: ' . $e2->getMessage());
            }
        }
    } finally {
        autoExtendReleaseClaim((string) ($invoice['id_invoice'] ?? ''), $autoClaimToken);
    }
}

/**
 * Release the autoextend's own claim on an invoice (token-scoped, so it can
 * never clear a claim a later migration took over). Best-effort: a failure
 * only leaves the claim to expire on its own after PanelMigrator::CLAIM_TTL.
 */
function autoExtendReleaseClaim(string $idInvoice, string $token): void
{
    global $pdo;
    if ($token === '') {
        return;
    }
    try {
        $stmt = $pdo->prepare("UPDATE invoice SET migrate_state = NULL, migrate_token = NULL, migrate_claimed_at = NULL WHERE id_invoice = ? AND migrate_token = ?");
        $stmt->execute([$idInvoice, $token]);
    } catch (Throwable $e) {
        error_log('mirza autoextend: claim release failed for invoice ' . $idInvoice . ': ' . $e->getMessage());
    }
}

/**
 * Everything that happens AFTER the panel accepted the renewal. Kept separate
 * so an exception in any of these steps cannot be booked as a failed attempt.
 */
function autoExtendFinishRenewal(array $invoice, array $panel, array $product, float $price, $extend, array $live): void
{
    global $pdo;
    // A successful renewal resets the consecutive-failure bookkeeping.
    update("invoice", "auto_extend_attempts", "0", "id_invoice", $invoice['id_invoice']);
    update("invoice", "auto_extend_last_attempt", "0", "id_invoice", $invoice['id_invoice']);
    update("invoice", "auto_extend_tech_started_at", "0", "id_invoice", $invoice['id_invoice']);
    update("invoice", "auto_extend_next_retry_at", "0", "id_invoice", $invoice['id_invoice']);
    $meta = autoExtendMeta($invoice);
    unset($meta['renew_fail_count'], $meta['renew_fail_at'], $meta['renew_fail_reason'], $meta['recharge_hint_attempts']);
    autoExtendSaveMeta($invoice, $meta);
    $invoice['auto_extend_spec'] = json_encode($meta, JSON_UNESCAPED_UNICODE);
    $priceChangedLine = '';
    if (abs((float) $invoice['price_product'] - $price) > 0.009) {
        $texts = autoExtendUserTexts($invoice);
        $priceChangedLine = strtr($texts['users']['extend']['autoRenewPriceNote'], ['{old}' => number_format((float) $invoice['price_product'], 0)]);
    }
    update("invoice", "price_product", (string) $price, "id_invoice", $invoice['id_invoice']);
    // A successful renewal restores the invoice to active so the row is no
    // longer selected for removal (end_of_time/end_of_volume). The guard keeps
    // a concurrently deleted or user-cancelled row from being resurrected.
    $statusStmt = $pdo->prepare("UPDATE invoice SET Status='active' WHERE id_invoice=? AND (Status IS NULL OR LOWER(Status) NOT IN ('removebyuser','removebyadmin'))");
    $statusStmt->execute([$invoice['id_invoice']]);
    clearSelectCache('invoice');
    $reservedSpec = json_decode((string) ($invoice['auto_extend_spec'] ?? ''), true);
    if (is_array($reservedSpec) && (isset($reservedSpec['volume']) || !empty($reservedSpec['code_product']))) {
        update("invoice", "Volume", (string) ($product['Volume_constraint'] ?? ''), "id_invoice", $invoice['id_invoice']);
        update("invoice", "Service_time", (string) ($product['Service_time'] ?? ''), "id_invoice", $invoice['id_invoice']);
    }
    $value = json_encode([
        "volumebuy" => $product['Volume_constraint'],
        "Service_time" => $product['Service_time'],
        "oldvolume" => $live['data_limit'] ?? null,
        "oldtime" => $live['expire'] ?? null,
        'code_product' => $product['code_product'],
    ]);
    $pdo->prepare("INSERT INTO service_other (id_user, username, value, type, time, price, output, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")->execute([
        $invoice['id_user'], $invoice['username'], $value, 'extend_user', date('Y/m/d H:i:s'), (string) $price, json_encode($extend, JSON_UNESCAPED_UNICODE), 'paid'
    ]);
    clearSelectCache('invoice');
    bustPanelDataCache($panel['name_panel'], $invoice['username']);
    $texts = autoExtendUserTexts($invoice);
    $msg = strtr($texts['users']['extend']['autoRenewSuccess'], [
        '{username}' => $invoice['username'],
        '{price}' => number_format($price, 0),
        '{pricechanged}' => $priceChangedLine,
    ]);
    $kbLabel = $texts['textbot']['purchasedServices'] ?? '';
    $kb = $kbLabel !== '' ? json_encode(['inline_keyboard' => [[['text' => $kbLabel, 'callback_data' => 'backorder']]]]) : null;
    sendmessage($invoice['id_user'], $msg, $kb, 'HTML', $invoice['bottype'] ?? null);
    // Successes are reported every time; only failure noise is throttled.
    autoExtendReport($invoice, 'renewed at ' . number_format($price, 0), $panel['name_panel'], 0);
}

function autoExtendResolveProduct($invoice, $user, $panel)
{
    global $pdo, $faLang;
    $agent = $user['agent'] ?? 'f';
    $loc = $panel['name_panel'];
    $productFilter = "status_product != 'disable' AND one_buy_status != '1'";
    $reserved = json_decode((string) ($invoice['auto_extend_spec'] ?? ''), true);
    if (is_array($reserved)) {
        if (!empty($reserved['code_product'])) {
            $stmt = $pdo->prepare("SELECT * FROM product WHERE code_product = :c AND (Location = :loc OR Location = '/all') AND (agent = :a OR agent = 'all') AND $productFilter LIMIT 1");
            $stmt->execute([':c' => $reserved['code_product'], ':loc' => $loc, ':a' => $agent]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $row['name_product'] = $reserved['name_product'] ?? $row['name_product'];
                return $row;
            }
        }
        // A stale reserved code_product must not block the volume/days
        // fallback: this was an elseif, so the fallback never ran.
        if (isset($reserved['volume'])) {
            $price = autoExtendCustomPriceFromPanel($panel, $agent, (int) $reserved['volume'], (int) ($reserved['days'] ?? 0));
            if ($price !== null) {
                return [
                    'code_product' => 'custom_volume',
                    'name_product' => $faLang['users']['customSellVolume']['title'] ?? 'Custom',
                    'Volume_constraint' => $reserved['volume'],
                    'Service_time' => $reserved['days'] ?? 0,
                    'price_product' => (string) $price,
                    'sale_applied' => true,
                ];
            }
        }
    }
    $code = trim((string) ($invoice['code_product'] ?? ''));
    if ($code === 'customvolume' || $code === 'custom_volume') {
        $price = autoExtendCustomPriceFromPanel($panel, $agent, (int) $invoice['Volume'], (int) $invoice['Service_time']);
        if ($price === null) {
            return 'gone';
        }
        return [
            'code_product' => 'custom_volume',
            'name_product' => $faLang['users']['customSellVolume']['title'] ?? 'Custom',
            'Volume_constraint' => $invoice['Volume'],
            'Service_time' => $invoice['Service_time'],
            'price_product' => (string) $price,
            'sale_applied' => true,
        ];
    }
    if ($code !== '') {
        $stmt = $pdo->prepare("SELECT * FROM product WHERE code_product = :c AND (Location = :loc OR Location = '/all') AND (agent = :a OR agent = 'all') AND $productFilter LIMIT 1");
        $stmt->execute([':c' => $code, ':loc' => $loc, ':a' => $agent]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: 'gone';
    }
    $stmt = $pdo->prepare("SELECT * FROM product WHERE name_product = :n AND (Location = :loc OR Location = '/all') AND (agent = :a OR agent = 'all') AND $productFilter LIMIT 1");
    $stmt->execute([':n' => $invoice['name_product'], ':loc' => $loc, ':a' => $agent]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        return $row;
    }
    $stmt = $pdo->prepare("SELECT * FROM product WHERE Service_time = :t AND Volume_constraint = :v AND (Location = :loc OR Location = '/all') AND (agent = :a OR agent = 'all') AND $productFilter LIMIT 1");
    $stmt->execute([':t' => $invoice['Service_time'], ':v' => $invoice['Volume'], ':loc' => $loc, ':a' => $agent]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        return $row;
    }
    return 'gone';
}

function autoExtendUserTexts($invoice)
{
    $user = select("user", "lang", "id", $invoice['id_user'], "select");
    $lang = $user['lang'] ?? 'fa';
    if (!in_array($lang, ['fa', 'en', 'ar', 'ru', 'zh'], true) || !file_exists(__DIR__ . '/../lang/' . $lang . '.php')) {
        $lang = 'fa';
    }
    return languagechange(dirname(__DIR__), $lang);
}

/**
 * Retry/report bookkeeping lives inside the auto_extend_spec JSON column.
 * Attempt counters and the retry setting live in their own invoice columns
 * (auto_extend_attempts / auto_extend_retries); existing spec consumers only
 * read their own keys and ignore the extra ones stored here.
 */
function autoExtendMeta($invoice): array
{
    $spec = json_decode((string) ($invoice['auto_extend_spec'] ?? ''), true);
    return is_array($spec) ? $spec : [];
}

function autoExtendSaveMeta($invoice, array $meta): void
{
    update("invoice", "auto_extend_spec", json_encode($meta, JSON_UNESCAPED_UNICODE), "id_invoice", $invoice['id_invoice']);
}

/**
 * Localized reason category shown in the final "auto-renew disabled" notice.
 */
function autoExtendReasonLabel($invoice, string $reason): string
{
    $keys = [
        'balance' => 'autoRenewReasonBalance',
        'panel' => 'autoRenewReasonPanel',
        'config' => 'autoRenewReasonConfig',
        'bot' => 'autoRenewReasonBot',
    ];
    $texts = autoExtendUserTexts($invoice);
    $key = $keys[$reason] ?? $keys['panel'];
    return (string) ($texts['users']['extend'][$key] ?? $reason);
}

/**
 * After a wallet top-up the next cron run may be able to retry a renewal that
 * failed for lack of balance. Tell the user once per retry episode (deduped via
 * the spec JSON) instead of spamming on every run.
 */
function autoExtendMaybeRechargeHint(array &$invoice, $user, float $price): void
{
    $attempts = (int) ($invoice['auto_extend_attempts'] ?? 0);
    if ($attempts < 1 || $price <= 0) {
        return;
    }
    $meta = autoExtendMeta($invoice);
    if ((string) ($meta['renew_fail_reason'] ?? '') !== 'balance') {
        return;
    }
    if ((float) ($user['Balance'] ?? 0) < $price) {
        return;
    }
    if ((int) ($meta['recharge_hint_attempts'] ?? -1) === $attempts) {
        return;
    }
    autoExtendNotify($invoice, 'autoRenewRecharged', [
        '{username}' => $invoice['username'],
        '{price}' => number_format($price, 0),
    ], 0);
    $meta['recharge_hint_attempts'] = $attempts;
    autoExtendSaveMeta($invoice, $meta);
    // Keep the local copy in sync so the failure handling that may follow does
    // not overwrite the dedupe flag with its stale snapshot.
    $invoice['auto_extend_spec'] = json_encode($meta, JSON_UNESCAPED_UNICODE);
}

/**
 * Deterministic configuration problems (bad panel/product mapping) can never
 * be fixed by retrying; everything else is a transient panel/network error.
 */
function autoExtendIsConfigError($msg): bool
{
    $text = is_scalar($msg) ? strtolower((string) $msg) : '';
    foreach (['data not found', 'panel not found', 'product not found', 'local config error'] as $needle) {
        if (strpos($text, $needle) !== false) {
            return true;
        }
    }
    return false;
}

/**
 * Redact secrets from a raw panel/driver error before it is stored or sent to
 * the admin report channel. URL userinfo, Bearer tokens and Telegram
 * bot-token shapes are masked; the summary is trimmed and capped at 300
 * characters. May return '' (callers substitute a fallback label).
 */
function autoExtendRedactErrorText(string $text): string
{
    $text = trim($text);
    $text = (string) preg_replace('#https?://[^@\s/]+@#i', 'https://[redacted]@', $text);
    $text = (string) preg_replace('/\bBearer\s+\S+/i', 'Bearer [redacted]', $text);
    $text = (string) preg_replace('/\d{5,}:[A-Za-z0-9_-]{10,}/', '[redacted]', $text);
    return mb_substr($text, 0, 300);
}

/**
 * Technical (transient panel/network/bot) failure handling: never consumes the
 * business attempt budget. The first failure of an episode starts the 24h
 * retry window, sends one forced notice and schedules the next retry. Repeats
 * only reschedule (no user notice). At/after 24h auto-renew is disabled,
 * the technical state is cleared and a terminal unthrottled report is sent.
 */
function autoExtendHandleTechnicalFailure($invoice, string $errMsg, int $throttleSeconds, string $panelName, string $reason = 'panel'): void
{
    $now = time();
    $startedAt = (int) ($invoice['auto_extend_tech_started_at'] ?? 0);
    $safeErr = autoExtendRedactErrorText($errMsg);
    if ($safeErr === '') {
        $safeErr = 'unknown';
    }
    $params = [
        '{username}' => (string) $invoice['username'],
        '{reason}' => autoExtendReasonLabel($invoice, $reason),
    ];
    if ($startedAt <= 0) {
        update("invoice", "auto_extend_tech_started_at", (string) $now, "id_invoice", $invoice['id_invoice']);
        update("invoice", "auto_extend_next_retry_at", (string) autoExtendTechNextRetryAt($now, $now), "id_invoice", $invoice['id_invoice']);
        // Forced: the episode's first notice must go out even if a recent
        // message set auto_extend_msg_at.
        autoExtendNotify($invoice, 'autoRenewTechRetry', $params, $throttleSeconds, true);
        autoExtendReport($invoice, 'technical failure (' . $reason . '): ' . $safeErr . '; retrying automatically', $panelName, $throttleSeconds);
        return;
    }
    if (($now - $startedAt) < AUTOEXTEND_TECH_RETRY_WINDOW) {
        update("invoice", "auto_extend_next_retry_at", (string) autoExtendTechNextRetryAt($now, $startedAt), "id_invoice", $invoice['id_invoice']);
        // No user notice on repeats: one notice per episode.
        autoExtendReport($invoice, 'technical failure (' . $reason . '): ' . $safeErr . '; retry scheduled', $panelName, $throttleSeconds);
        return;
    }
    update("invoice", "auto_extend", "0", "id_invoice", $invoice['id_invoice']);
    update("invoice", "auto_extend_tech_started_at", "0", "id_invoice", $invoice['id_invoice']);
    update("invoice", "auto_extend_next_retry_at", "0", "id_invoice", $invoice['id_invoice']);
    autoExtendNotify($invoice, 'autoRenewTechExpired', $params, $throttleSeconds, true);
    // Throttle 0: the terminal report is sent once, unthrottled; auto_extend='0'
    // keeps the row out of later runs.
    autoExtendReport($invoice, 'auto-renew disabled after 24h technical failure (' . $reason . '): ' . $safeErr, $panelName, 0);
}

/**
 * Record one failed renewal attempt and decide whether auto-renew may retry.
 *
 * $reason is one of balance|panel|config (used for the final reason category),
 * $retryNotice picks which retry-in-progress message is sent while attempts
 * remain (balanceLow|panelDown|extend).
 */
function autoExtendHandleFailure($invoice, string $errMsg, bool $configError, int $throttleSeconds, string $panelName, string $reason = 'panel', string $retryNotice = 'extend', array $extraParams = []): void
{
    // A business/config failure ends any technical retry episode: the retry
    // backoff must not keep gating a row that just took a normal attempt.
    update("invoice", "auto_extend_tech_started_at", "0", "id_invoice", $invoice['id_invoice']);
    update("invoice", "auto_extend_next_retry_at", "0", "id_invoice", $invoice['id_invoice']);
    $invoice['auto_extend_tech_started_at'] = 0;
    $invoice['auto_extend_next_retry_at'] = 0;
    $meta = autoExtendMeta($invoice);
    // The counter is per failure episode, not lifetime: it only resets on
    // success, when the user re-enables auto-renew, or when the previous
    // attempt is more than 24h old. Without the time window two unrelated
    // transient failures (including panel outages) would disable auto-renew
    // within minutes; with it the configured budget still caps each episode.
    $now = time();
    $lastAttempt = (int) ($invoice['auto_extend_last_attempt'] ?? 0);
    $previousAttempts = (int) ($invoice['auto_extend_attempts'] ?? 0);
    if ($lastAttempt <= 0 || ($now - $lastAttempt) > AUTOEXTEND_ATTEMPT_WINDOW) {
        $previousAttempts = 0;
    }
    $attempts = $previousAttempts + 1;
    update("invoice", "auto_extend_attempts", (string) $attempts, "id_invoice", $invoice['id_invoice']);
    update("invoice", "auto_extend_last_attempt", (string) $now, "id_invoice", $invoice['id_invoice']);
    $invoice['auto_extend_attempts'] = $attempts;
    $invoice['auto_extend_last_attempt'] = $now;

    $meta['renew_fail_reason'] = $reason;

    $retries = autoExtendRetryLimit($invoice);
    // Deterministic config errors are never retried; otherwise a retry is
    // allowed while the attempt count is still within the retry budget.
    $exhausted = $configError || $attempts > $retries;
    autoExtendSaveMeta($invoice, $meta);
    // Keep the local copy in sync so the throttled report does not overwrite
    // the failure bookkeeping we just persisted.
    $invoice['auto_extend_spec'] = json_encode($meta, JSON_UNESCAPED_UNICODE);

    $params = array_merge([
        '{username}' => $invoice['username'],
        '{attempts}' => (string) $attempts,
        '{reason}' => autoExtendReasonLabel($invoice, $reason),
    ], $extraParams);

    if ($exhausted) {
        // Stop the loop: no more cron retries for this invoice.
        update("invoice", "auto_extend", "0", "id_invoice", $invoice['id_invoice']);
        // Force exactly one final notice even if an earlier failure was just
        // notified within the DM throttle window.
        autoExtendNotify($invoice, 'autoRenewDisabled', $params, $throttleSeconds, true);
        $label = $configError
            ? 'config error: '
            : 'renew failed after ' . $attempts . ' attempts: ';
        autoExtendReport($invoice, $label . $errMsg, $panelName, $throttleSeconds);
        return;
    }

    if ($retryNotice === 'balanceLow') {
        autoExtendNotify($invoice, 'autoRenewBalanceLow', $params, $throttleSeconds);
    } elseif ($retryNotice === 'panelDown') {
        autoExtendNotify($invoice, 'autoRenewPanelDown', $params, $throttleSeconds);
    } else {
        autoExtendNotify($invoice, 'autoRenewExtendFailed', $params, $throttleSeconds);
    }
    autoExtendReport(
        $invoice,
        'renew failed (' . $attempts . '/' . ($retries + 1) . '): ' . $errMsg,
        $panelName,
        $throttleSeconds
    );
}

function autoExtendNotify($invoice, $key, array $params, int $throttleSeconds, bool $force = false): void
{
    $last = (int) ($invoice['auto_extend_msg_at'] ?? 0);
    if (!$force && $throttleSeconds > 0 && $last > 0 && (time() - $last) < $throttleSeconds) {
        return;
    }
    $texts = autoExtendUserTexts($invoice);
    $template = $texts['users']['extend'][$key] ?? '';
    if (!is_string($template) || $template === '') {
        // A missing locale key must never turn into an empty Telegram message.
        $template = 'Auto-renewal for your service has changed. Please contact support.';
    }
    $msg = strtr($template, $params);
    sendmessage($invoice['id_user'], $msg, null, 'HTML', $invoice['bottype'] ?? null);
    if ($throttleSeconds > 0) {
        update("invoice", "auto_extend_msg_at", time(), "id_invoice", $invoice['id_invoice']);
    }
}

function autoExtendReport($invoice, $result, $panelName, int $throttleSeconds = AUTOEXTEND_REPORT_THROTTLE): void
{
    global $setting;
    if (empty($setting['Channel_Report'])) {
        return;
    }
    $meta = autoExtendMeta($invoice);
    $last = (int) ($meta['renew_report_at'] ?? 0);
    if ($throttleSeconds > 0 && $last > 0 && (time() - $last) < $throttleSeconds) {
        return;
    }
    $topic = select("topicid", "idreport", "report", "reportcron", "select");
    // Build the line in English first, then translate it in one pass so the
    // result label and the trailing context suffix stay consistent in Persian.
    $english = "🔁 [AutoExtend] " . $result . " — service '" . $invoice['username'] . "' (panel: " . $panelName . ", user: " . $invoice['id_user'] . ")";
    $text = autoExtendReportTranslate($english);
    telegram('sendmessage', [
        'chat_id' => $setting['Channel_Report'],
        'message_thread_id' => $topic['idreport'] ?? 0,
        'text' => $text,
        'parse_mode' => "HTML",
    ]);
    if ($throttleSeconds > 0) {
        $meta['renew_report_at'] = time();
        autoExtendSaveMeta($invoice, $meta);
    }
}

/**
 * Translate a report-channel line into Persian. The 🔁 [AutoExtend] prefix is
 * intentionally left untouched, and dynamic values (prices, attempt counts,
 * username, panel and user id) pass through unchanged. strtr() matches the
 * longest key first, so specific labels win over their shorter prefixes.
 */
function autoExtendReportTranslate(string $text): string
{
    $map = [
        'config error: panel removed' => 'خطای پیکربندی: پنل حذف شد',
        'config error: panel not found' => 'خطای پیکربندی: پنل یافت نشد',
        'config error: service missing on panel' => 'خطای پیکربندی: سرویس در پنل یافت نشد',
        'config error: product no longer in shop' => 'خطای پیکربندی: محصول دیگر در فروشگاه موجود نیست',
        'local config error: panel or product mapping missing' => 'خطای پیکربندی محلی: نقشه پنل یا محصول یافت نشد',
        'local config error' => 'خطای پیکربندی محلی',
        'config error: ' => 'خطای پیکربندی: ',
        'could not resolve product' => 'شناسایی محصول امکانپذیر نبود',
        'price rose ' => 'قیمت از ',
        ' Toman; held by price-lock policy' => ' تومان افزایش یافت؛ تمدید طبق سیاست قفل قیمت متوقف شد',
        ' -> ' => ' به ',
        'renewed at ' => 'تمدید شد با مبلغ ',
        'renew failed after ' => 'تمدید ناموفق پس از ',
        ' attempts: ' => ' تلاش: ',
        'renew failed (' => 'تمدید ناموفق (',
        'auto-renew disabled after 24h technical failure' => 'تمدید خودکار پس از ۲۴ ساعت خطای فنی غیرفعال شد',
        'technical failure' => 'خطای فنی',
        'retrying automatically' => 'تلاش مجدد خودکار',
        'retry scheduled' => 'تلاش مجدد زمان‌بندی شد',
        'data not found' => 'داده یافت نشد',
        'panel not found' => 'پنل یافت نشد',
        'product not found' => 'محصول یافت نشد',
        'unknown' => 'نامشخص',
        " — service '" => " — سرویس «",
        "' (panel: " => "» (پنل: ",
        ", user: " => ", کاربر: ",
    ];
    return strtr($text, $map);
}
