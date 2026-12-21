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

/**
 * Trusted reverse-proxy allow-list shared by the web panel and the API.
 * The $TRUSTED_PROXY_IPS global (panel config) wins; otherwise the
 * MIRZA_TRUSTED_PROXY_IPS environment variable (or the matching $_SERVER
 * entry) is used. Empty = never trust X-Forwarded-For.
 */
function trusted_proxy_ips(): array
{
    global $TRUSTED_PROXY_IPS;
    if (is_array($TRUSTED_PROXY_IPS ?? null) && $TRUSTED_PROXY_IPS !== []) {
        return array_values(array_filter(array_map('strval', $TRUSTED_PROXY_IPS), static fn($v) => trim((string) $v) !== ''));
    }
    $env = getenv('MIRZA_TRUSTED_PROXY_IPS');
    if (!is_string($env) || trim($env) === '') {
        $env = (string) ($_SERVER['MIRZA_TRUSTED_PROXY_IPS'] ?? '');
    }
    if (trim($env) === '') {
        return [];
    }
    return preg_split('/[\s,]+/', trim($env), -1, PREG_SPLIT_NO_EMPTY) ?: [];
}

/**
 * Client-IP resolution shared by the web panel and the API: X-Forwarded-For
 * is honored only when REMOTE_ADDR is a trusted proxy. The right-most
 * untrusted hop wins; a malformed chain fails closed to REMOTE_ADDR; an
 * all-trusted chain keeps the left-most hop instead of collapsing every
 * client into one bucket. Never trusts XFF blindly.
 */
function client_ip_from_trusted_proxies(): string
{
    $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    $trusted = trusted_proxy_ips();
    if ($remote === '' || !$trusted) {
        return $remote;
    }
    $isTrusted = false;
    foreach ($trusted as $proxy) {
        if (panel_ip_in_cidr($remote, (string) $proxy)) {
            $isTrusted = true;
            break;
        }
    }
    if (!$isTrusted) {
        return $remote;
    }
    $xff = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
    if (!is_string($xff) || trim($xff) === '') {
        return $remote;
    }
    $chain = preg_split('/[\s,]+/', trim($xff), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    for ($i = count($chain) - 1; $i >= 0; $i--) {
        $candidate = trim($chain[$i]);
        if (@inet_pton($candidate) === false) {
            // A malformed hop means the chain cannot be trusted; never walk
            // further left into values the client could have supplied.
            return $remote;
        }
        $candidateTrusted = false;
        foreach ($trusted as $proxy) {
            if (panel_ip_in_cidr($candidate, (string) $proxy)) {
                $candidateTrusted = true;
                break;
            }
        }
        if (!$candidateTrusted) {
            return $candidate;
        }
    }
    // Every hop (including the edge) is a trusted proxy: the left-most entry
    // is the closest thing to the client we have.
    return $chain[0] ?? $remote;
}
