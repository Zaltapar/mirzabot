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
 * Recover a single amount from a malformed legacy group setting.
 *
 * Legacy installations sometimes stored JSON with a missing brace or a plain
 * label/value string. Only values that follow a ":" or "=" separator (or a
 * standalone digit run) are considered so role keys such as "n2" are not
 * mistaken for amounts.
 */
function group_limit_recover_amount($rawValue): ?int
{
    if (!is_string($rawValue)) {
        return null;
    }

    $value = str_replace(
        ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹',
         '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'],
        ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9',
         '0', '1', '2', '3', '4', '5', '6', '7', '8', '9'],
        $rawValue
    );

    $separatorPattern = '/(?:[:=]\s*["\']?)([0-9][0-9,٬،\s]*)/u';
    if (preg_match_all($separatorPattern, $value, $matches) > 0) {
        foreach ($matches[1] as $candidate) {
            $amount = normalize_non_negative_amount(trim($candidate));
            if ($amount !== null) {
                return $amount;
            }
        }
    }

    if (preg_match_all('/(?<![A-Za-z0-9_])[0-9][0-9,٬،\s]*/u', $value, $matches) > 0) {
        foreach ($matches[0] as $candidate) {
            $amount = normalize_non_negative_amount(trim($candidate));
            if ($amount !== null) {
                return $amount;
            }
        }
    }

    return null;
}

/**
 * Normalize a role-keyed group setting without lowering configured limits.
 *
 * Missing role keys derive from a valid "allusers" value first, then from the
 * first valid existing role value, then from a scalar/malformed legacy amount,
 * and only then from the supplied default. Existing valid role values are
 * preserved.
 */
function normalize_group_limit_map($rawValue, array $roles = ['f', 'n', 'n2'], ?int $default = null): array
{
    $decoded = is_array($rawValue) ? $rawValue : null;
    if (is_string($rawValue)) {
        $json = json_decode($rawValue, true);
        if (is_array($json)) {
            $decoded = $json;
        }
    }

    $map = is_array($decoded) ? $decoded : [];
    $normalized = [];
    foreach ($roles as $role) {
        $normalized[$role] = null;
        if (!array_key_exists($role, $map)) {
            continue;
        }
        $limit = normalize_non_negative_amount($map[$role]);
        if ($limit !== null) {
            $normalized[$role] = $limit;
        }
    }

    $fallback = null;
    if (is_array($decoded)) {
        if (array_key_exists('allusers', $decoded)) {
            $fallback = normalize_non_negative_amount($decoded['allusers']);
        }
        if ($fallback === null) {
            foreach ($roles as $role) {
                if ($normalized[$role] !== null) {
                    $fallback = $normalized[$role];
                    break;
                }
            }
        }
    } else {
        $fallback = normalize_non_negative_amount($rawValue);
        if ($fallback === null) {
            $fallback = group_limit_recover_amount($rawValue);
        }
    }
    if ($fallback === null && $default !== null) {
        $fallback = max(0, $default);
    }

    foreach ($roles as $role) {
        if ($normalized[$role] !== null) {
            $map[$role] = (string) $normalized[$role];
            continue;
        }
        if ($fallback !== null) {
            $map[$role] = (string) $fallback;
        }
    }

    return $map;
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
function deposit_period_bounds(string $period, string $timezone = 'Asia/Tehran', ?DateTimeImmutable $now = null): array
{
    $tz = new DateTimeZone($timezone);
    $now = $now === null ? new DateTimeImmutable('now', $tz) : $now->setTimezone($tz);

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
function sale_period_bounds(string $period, string $timezone = 'Asia/Tehran', ?DateTimeImmutable $now = null): array
{
    $tz = new DateTimeZone($timezone);
    [$start, $end] = deposit_period_bounds($period, $timezone, $now);

    return [
        (new DateTimeImmutable($start, $tz))->getTimestamp(),
        (new DateTimeImmutable($end, $tz))->getTimestamp(),
    ];
}

/**
 * Return the reporting window that ended just before the current one as
 * Unix timestamps [start, end].
 *
 * The anchor is one second before the current window start, so the existing
 * day/month math in deposit_period_bounds() resolves the previous window
 * without duplicating calendar logic.
 */
function sale_previous_period_bounds(string $period, string $timezone = 'Asia/Tehran', ?DateTimeImmutable $now = null): array
{
    $tz = new DateTimeZone($timezone);
    [$currentStart] = sale_period_bounds($period, $timezone, $now);
    $anchor = (new DateTimeImmutable('@' . ($currentStart - 1)))->setTimezone($tz);

    return sale_period_bounds($period, $timezone, $anchor);
}

/**
 * Name the reporting window containing $timestamp, e.g. "daily:2026-12-22" or
 * "monthly:2026-12". Returns an empty string for an inactive/unknown period.
 */
function sale_period_key(string $period, int $timestamp, string $timezone = 'Asia/Tehran'): string
{
    $period = strtolower(trim($period));
    if (!in_array($period, ['daily', 'monthly'], true)) {
        return '';
    }

    $date = (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone($timezone));

    return $period . ':' . $date->format($period === 'monthly' ? 'Y-m' : 'Y-m-d');
}
