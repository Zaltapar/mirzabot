<?php
// Pure auto-renew helpers: no app bootstrap, no globals at load time.
// Required by function.php and by cronbot/autoextend.php before its
// AUTOEXTEND_TEST_MODE early return, so the regression harness loads it too.

const AUTOEXTEND_MAX_RETRIES = 2;
const AUTOEXTEND_DEFAULT_RETRIES = 1;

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
