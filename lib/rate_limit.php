<?php
function rate_limit_check(PDO $pdo, string $bucket, string $identifier, int $maxHits, int $windowSeconds): array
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
        // Fail open: a missing/broken rate-limit table must not take the API
        // down with it (same policy as the mini app expiry check).
        error_log('rate_limit_check: ' . $e->getMessage());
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
