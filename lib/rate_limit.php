<?php
/**
 * Shared rate limiter (fixed-window counters in `rate_limits`).
 *
 * $failClosed=true makes a DB failure reject the request (allowed=false,
 * retry_after=60) instead of failing open. Only the widget auth endpoints
 * opt in; the Telegram verify.php and miniapp public paths keep the
 * historical fail-open policy so a limiter-table blip cannot brick them.
 */
function rate_limit_check(PDO $pdo, string $bucket, string $identifier, int $maxHits, int $windowSeconds, bool $failClosed = false): array
{
    $now = time();
    $windowStart = $now - ($now % max(1, $windowSeconds));
    $hash = hash('sha256', $identifier);
    try {
        $stmt = $pdo->prepare("INSERT INTO rate_limits (bucket, identifier_hash, identifier, window_start, hits)
            VALUES (?, ?, ?, ?, 1)
            ON DUPLICATE KEY UPDATE
                hits = IF(window_start = VALUES(window_start), hits + 1, 1),
                window_start = VALUES(window_start),
                identifier = VALUES(identifier)");
        $stmt->execute([$bucket, $hash, $hash, $windowStart]);
        $row = $pdo->prepare("SELECT hits, window_start FROM rate_limits WHERE bucket = ? AND identifier_hash = ? LIMIT 1");
        $row->execute([$bucket, $hash]);
        $data = $row->fetch(PDO::FETCH_ASSOC) ?: ['hits' => 1, 'window_start' => $windowStart];
    } catch (Throwable $e) {
        // Default policy: fail open — a missing/broken rate-limit table must
        // not take the API down with it (same policy as the mini app expiry
        // check). Auth endpoints pass $failClosed to fail closed instead.
        error_log('rate_limit_check: ' . $e->getMessage());
        if ($failClosed) {
            return [
                'allowed' => false,
                'remaining' => 0,
                'retry_after' => 60,
            ];
        }
        return [
            'allowed' => true,
            'remaining' => max(0, $maxHits),
            'retry_after' => 0,
        ];
    }
    $hits = (int) $data['hits'];
    return [
        'allowed' => $hits <= $maxHits,
        'remaining' => max(0, $maxHits - $hits),
        'retry_after' => max(0, ((int) $data['window_start'] + $windowSeconds) - $now),
    ];
}

function rate_limit_cleanup(PDO $pdo): void
{
    try {
        $pdo->prepare("DELETE FROM rate_limits WHERE window_start < ?")->execute([time() - 86400]);
    } catch (Throwable $e) {
        error_log('rate_limit_cleanup: ' . $e->getMessage());
    }
}

/**
 * Client-IP resolution for api/* rate-limit keys. Mirrors the panel's
 * trusted-proxy logic (panel_client_ip() in panel/inc/config.php): the
 * X-Forwarded-For chain is honored only when REMOTE_ADDR matches an entry
 * of the trusted-proxy allow-list — either the $TRUSTED_PROXY_IPS global
 * (panel config sets it; empty by default) or the same-named environment
 * variable. Without a configured trusted proxy, REMOTE_ADDR is used as-is,
 * so behind an unconfigured CDN/proxy all users share the edge node's
 * bucket — configure TRUSTED_PROXY_IPS (or MIRZA_TRUSTED_PROXY_IPS) with
 * the edge ranges to get per-client buckets. Never trusts XFF blindly.
 */
if (!function_exists('api_ip_in_cidr')) {
    function api_ip_in_cidr(string $ip, string $entry): bool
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
        // Dual-stack servers report IPv4 clients as ::ffff:a.b.c.d. Treat
        // that as plain IPv4 so IPv4 allow-list entries still match.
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
}

if (!function_exists('api_trusted_proxy_ips')) {
    function api_trusted_proxy_ips(): array
    {
        global $TRUSTED_PROXY_IPS;
        if (is_array($TRUSTED_PROXY_IPS ?? null) && $TRUSTED_PROXY_IPS !== []) {
            return array_values(array_filter(array_map('strval', $TRUSTED_PROXY_IPS), static fn($v) => trim($v) !== ''));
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
}

if (!function_exists('api_client_ip')) {
    function api_client_ip(): string
    {
        $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        $trusted = api_trusted_proxy_ips();
        if ($remote === '' || !$trusted) {
            return $remote;
        }
        $isTrusted = false;
        foreach ($trusted as $proxy) {
            if (api_ip_in_cidr($remote, (string) $proxy)) {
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
        // Walk right to left: the right-most untrusted hop is the real client.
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
                if (api_ip_in_cidr($candidate, (string) $proxy)) {
                    $candidateTrusted = true;
                    break;
                }
            }
            if (!$candidateTrusted) {
                return $candidate;
            }
        }
        // Every hop (including the edge) is a trusted proxy: the left-most
        // entry is the closest thing to the client we have. Falling back to
        // $remote here would collapse every client into one bucket.
        return $chain[0] ?? $remote;
    }
}
