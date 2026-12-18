<?php
// Pure auto-renew helpers: no app bootstrap, no globals at load time.
// Required by function.php and by cronbot/autoextend.php before its
// AUTOEXTEND_TEST_MODE early return, so the regression harness loads it too.

const AUTOEXTEND_MAX_RETRIES = 2;
const AUTOEXTEND_DEFAULT_RETRIES = 1;
const AUTOEXTEND_TECH_RETRY_WINDOW = 86400;   // 24h from first technical failure
const AUTOEXTEND_TECH_RETRY_MIN_RUNS = 3;     // 3rd cron run after current run
const AUTOEXTEND_TECH_RETRY_MAX_RUNS = 5;     // 5th cron run after current run
const AUTOEXTEND_TECH_CRON_INTERVAL = 300;    // matches */5 cronbot/jobs.php

/**
 * Effective retry budget for an invoice. Missing/legacy values fall back to the
 * default (1) and the stored value is always clamped to the hard cap (2), so a
 * manually edited or corrupted row can never retry indefinitely.
 */
function autoExtendRetryLimit($invoice): int
{
    $stored = $invoice['auto_extend_retries'] ?? null;
    if ($stored === null || $stored === '') {
        return AUTOEXTEND_DEFAULT_RETRIES;
    }
    return max(0, min(AUTOEXTEND_MAX_RETRIES, (int) $stored));
}

function autoExtendEffectivePrice(float $base, bool $saleApplied, $priceDiscountPercent): float
{
    $price = $saleApplied ? $base : (float) applyGlobalSale($base);
    return (float) applyDiscountPercent($price, (float) $priceDiscountPercent);
}

function autoExtendCustomPriceFromPanel($panel, $agent, int $volumeGb, int $days): ?float
{
    $priceper = json_decode((string) ($panel['pricecustomvolume'] ?? ''), true);
    $timeper = json_decode((string) ($panel['pricecustomtime'] ?? ''), true);
    if (!is_array($priceper) || !isset($priceper[$agent]) || !is_array($timeper) || !isset($timeper[$agent])) {
        return null;
    }
    $price = ($volumeGb * (float) $priceper[$agent]) + ($days * (float) $timeper[$agent]);
    return (float) applyGlobalSale($price);
}

/**
 * Earliest epoch second the next technical retry may run: the 3rd-5th
 * cron tick after the current run's tick, clamped to the first cron tick
 * at/after the 24h expiry so the final expiry check is never skipped.
 * $runs is injectable for deterministic tests; null picks random 3..5.
 */
function autoExtendTechNextRetryAt(int $now, int $startedAt, ?int $runs = null): int
{
    if ($runs === null) {
        $runs = random_int(AUTOEXTEND_TECH_RETRY_MIN_RUNS, AUTOEXTEND_TECH_RETRY_MAX_RUNS);
    }
    $runs = max(AUTOEXTEND_TECH_RETRY_MIN_RUNS, min(AUTOEXTEND_TECH_RETRY_MAX_RUNS, $runs));
    $tick = intdiv($now, AUTOEXTEND_TECH_CRON_INTERVAL) * AUTOEXTEND_TECH_CRON_INTERVAL;
    $next = $tick + ($runs * AUTOEXTEND_TECH_CRON_INTERVAL);
    if ($startedAt > 0) {
        $expiry = $startedAt + AUTOEXTEND_TECH_RETRY_WINDOW;
        $expiryTick = intdiv($expiry + AUTOEXTEND_TECH_CRON_INTERVAL - 1, AUTOEXTEND_TECH_CRON_INTERVAL)
            * AUTOEXTEND_TECH_CRON_INTERVAL;
        $next = min($next, $expiryTick);
    }
    return $next;
}
