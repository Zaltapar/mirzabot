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
 * Client-IP resolution for api/* rate-limit keys. The trusted-proxy list and
 * the resolver live in lib/ip_allowlist.php and are shared with the web panel
 * (panel_client_ip()), so both surfaces always agree on the client IP. The
 * allow-list comes from the $TRUSTED_PROXY_IPS global or the
 * MIRZA_TRUSTED_PROXY_IPS environment variable; empty means X-Forwarded-For
 * is never trusted. Never trusts XFF blindly.
 */
require_once __DIR__ . '/ip_allowlist.php';

if (!function_exists('api_ip_in_cidr')) {
    function api_ip_in_cidr(string $ip, string $entry): bool
    {
        return panel_ip_in_cidr($ip, $entry);
    }
}

if (!function_exists('api_trusted_proxy_ips')) {
    function api_trusted_proxy_ips(): array
    {
        return trusted_proxy_ips();
    }
}

if (!function_exists('api_client_ip')) {
    function api_client_ip(): string
    {
        return client_ip_from_trusted_proxies();
    }
}
