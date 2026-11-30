<?php
/**
 * Shared amount parsing and reporting-period helpers.
 *
 * Amounts arrive from Telegram text, group settings JSON, and panel configs in
 * several numeral systems and with different thousands separators. Normalize
 * them to a plain integer before any arithmetic or database comparison.
 */

/**
 * Normalize a user/config supplied amount to a positive integer.
 *
 * Returns null for empty, malformed, negative, or zero amounts. Zero is only
 * returned when $allowZero is true.
 */
function normalize_amount_input($value, bool $allowZero = false): ?int
{
    if (is_int($value)) {
        $value = (string) $value;
    } elseif (is_float($value)) {
        $value = (string) $value;
    } elseif (!is_string($value)) {
        return null;
    }

    // Persian (U+06F0..U+06F9) and Arabic-Indic (U+0660..U+0669) digits.
    $value = str_replace(
        ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹',
         '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'],
        ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9',
         '0', '1', '2', '3', '4', '5', '6', '7', '8', '9'],
        $value
    );

    // Thousands separators, Arabic comma, ASCII spaces, and bidi marks.
    $value = str_replace(
        [',', '٬', '،', ' ', "\u{200C}", "\u{200E}", "\u{200F}"],
        '',
        $value
    );

    if (!preg_match('/^[0-9]+$/D', $value)) {
        return null;
    }

    $value = ltrim($value, '0');
    if ($value === '') {
        $value = '0';
    }

    if (strlen($value) > 15) {
        return null;
    }

    $amount = (int) $value;
    if ($amount < 0 || (string) $amount !== $value) {
        return null;
    }

    if ($amount === 0 && !$allowZero) {
        return null;
    }

    return $amount;
}

/**
 * Normalize an amount where zero is a meaningful value (for example "no
 * minimum" or "no limit").
 */
function normalize_non_negative_amount($value): ?int
{
    return normalize_amount_input($value, true);
}

/**
 * Resolve a role-specific limit from a group settings value.
 *
 * Group settings are stored either as a JSON object with role keys
 * (f/n/n2/allusers) or as a single scalar amount. Role key wins, then
 * allusers, then the supplied default. Malformed JSON never raises a warning
 * and falls back to the default.
 */
function resolve_group_limit($rawValue, string $role, ?int $default = null): ?int
{
    $decoded = is_array($rawValue) ? $rawValue : null;

    if (is_string($rawValue)) {
        $json = json_decode($rawValue, true);
        if (is_array($json)) {
            $decoded = $json;
        }
    }

    if (is_array($decoded)) {
        foreach ([$role, 'allusers'] as $key) {
            if (!array_key_exists($key, $decoded)) {
                continue;
            }

            $limit = normalize_non_negative_amount($decoded[$key]);
            if ($limit !== null) {
                return $limit;
            }
        }

        return $default;
    }

    $limit = normalize_non_negative_amount($rawValue);

    return $limit ?? $default;
}

/**
 * Return the current deposit reporting window as [start, end] in
 * Y/m/d H:i:s format. Unknown periods fall back to daily.
 */
function deposit_period_bounds(string $period, string $timezone = 'Asia/Tehran'): array
{
    $now = new DateTimeImmutable('now', new DateTimeZone($timezone));

    if (strtolower(trim($period)) === 'monthly') {
        return [
            $now->modify('first day of this month')->format('Y/m/d') . ' 00:00:00',
            $now->modify('last day of this month')->format('Y/m/d') . ' 23:59:59',
        ];
    }

    $today = $now->format('Y/m/d');

    return [
        $today . ' 00:00:00',
        $today . ' 23:59:59',
    ];
}

/**
 * Return the current reporting window as Unix timestamps [start, end].
 */
function sale_period_bounds(string $period, string $timezone = 'Asia/Tehran'): array
{
    $tz = new DateTimeZone($timezone);
    [$start, $end] = deposit_period_bounds($period, $timezone);

    return [
        (new DateTimeImmutable($start, $tz))->getTimestamp(),
        (new DateTimeImmutable($end, $tz))->getTimestamp(),
    ];
}
