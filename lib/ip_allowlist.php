<?php
/**
 * Shared IP allow-list helpers. Pure functions (no session, DB or globals),
 * used by the web panel (panel/inc/config.php) and the miniapp admin
 * security settings (api/miniapp.php via function.php).
 */
function panel_ip_in_cidr(string $ip, string $entry): bool
{
    $ip = trim($ip);
    $entry = trim($entry);
    if ($ip === '' || $entry === '') {
        return false;
    }

    $bits = null;
    if (str_contains($entry, '/')) {
        [$entry, $bitsRaw] = explode('/', $entry, 2);
        if (!ctype_digit($bitsRaw)) {
            return false;
        }
        $bits = (int) $bitsRaw;
    }

    $ipBin = @inet_pton($ip);
    $netBin = @inet_pton(trim($entry));
    if ($ipBin === false || $netBin === false) {
        return false;
    }

    // Dual-stack servers report IPv4 clients as ::ffff:a.b.c.d. Treat that as
    // plain IPv4 so IPv4 allow-list entries and trusted proxies still match.
    $mappedPrefix = "\0\0\0\0\0\0\0\0\0\0\xff\xff";
    if (strlen($ipBin) === 16 && str_starts_with($ipBin, $mappedPrefix)) {
        $ipBin = substr($ipBin, 12);
    }
    if (strlen($netBin) === 16 && str_starts_with($netBin, $mappedPrefix) && ($bits === null || $bits >= 96)) {
        $netBin = substr($netBin, 12);
        if ($bits !== null) {
            $bits -= 96;
        }
    }
    if (strlen($ipBin) !== strlen($netBin)) {
        return false;
    }

    $maxBits = strlen($ipBin) * 8;
    if ($bits === null) {
        $bits = $maxBits;
    }
    if ($bits > $maxBits) {
        return false;
    }

    $fullBytes = intdiv($bits, 8);
    if ($fullBytes > 0 && strncmp($ipBin, $netBin, $fullBytes) !== 0) {
        return false;
    }
    $remaining = $bits % 8;
    if ($remaining === 0) {
        return true;
    }
    $mask = (0xFF << (8 - $remaining)) & 0xFF;
    return (ord($ipBin[$fullBytes]) & $mask) === (ord($netBin[$fullBytes]) & $mask);
}

function panel_valid_ip_entry(string $entry): bool
{
    $entry = trim($entry);
    if ($entry === '') {
        return false;
    }
    $bits = null;
    if (str_contains($entry, '/')) {
        [$entry, $bitsRaw] = explode('/', $entry, 2);
        if (!ctype_digit($bitsRaw)) {
            return false;
        }
        $bits = (int) $bitsRaw;
    }
    $packed = @inet_pton(trim($entry));
    if ($packed === false) {
        return false;
    }
    return $bits === null || $bits <= strlen($packed) * 8;
}

function panel_ip_allowed(string $ip, string $list): bool
{
    $entries = preg_split('/[\s,]+/', trim($list), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if (!$entries) {
        return true;
    }
    foreach ($entries as $entry) {
        if (panel_ip_in_cidr($ip, $entry)) {
            return true;
        }
    }
    return false;
}
