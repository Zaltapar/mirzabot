<?php
/**
 * Shared miniapp token and per-user lock primitives.
 *
 * The lock name is the contract shared with the API/bot request pipelines
 * ("mirza_user_<id>") so a privilege change can serialize with the target's
 * in-flight requests. Tokens are opaque bearer values stored on the user row:
 * revoking means clearing both columns, and the value is never returned here.
 */

function miniapp_user_lock(PDO $pdo, string $userId, int $timeoutSeconds = 0): bool
{
    if ($userId === '') {
        return false;
    }
    $stmt = $pdo->prepare('SELECT GET_LOCK(?, ?)');
    $stmt->execute(['mirza_user_' . $userId, max(0, $timeoutSeconds)]);
    return (int) $stmt->fetchColumn() === 1;
}

function miniapp_user_unlock(PDO $pdo, string $userId): void
{
    if ($userId === '') {
        return;
    }
    try {
        $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $stmt->execute(['mirza_user_' . $userId]);
    } catch (Throwable $e) {
        error_log('miniapp_user_unlock: ' . $e->getMessage());
    }
}

function revoke_miniapp_token(PDO $pdo, string $userId): bool
{
    if ($userId === '') {
        return false;
    }
    $stmt = $pdo->prepare('UPDATE user SET token = NULL, token_expires_at = NULL WHERE id = ?');
    $stmt->execute([$userId]);
    return $stmt->rowCount() > 0;
}
