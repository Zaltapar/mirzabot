<?php

/**
 * Standalone website (browser mode) schema: ephemeral stores for the OIDC
 * redirect login flow (Authorization Code + PKCE), replacing the popup
 * postMessage hand-back.
 *
 *  - `widget_oauth_state` — one row per pending login (state PK,
 *    code_verifier, expires_at); the callback consumes the row (DELETE)
 *    exactly once, so a replayed state cannot be exchanged twice. 10-min
 *    TTL, expired rows pruned on every read/write (prune-on-read).
 *  - `widget_oidc_bridge` — one row per completed login (bridge PK, token,
 *    user_id, expires_at); the SPA exchanges the bridge id exactly once
 *    via api/widget_login.php {action:'bridge'} so the bearer token never
 *    travels in a URL or a JS-readable cookie. 10-min TTL, prune-on-read.
 *
 * Migration number 028: 027 is the widget_audit trail; 028 was verified
 * next-free with `ls db/migrations/` at implementation time (2026-12-12).
 *
 * Idempotent: CREATE TABLE IF NOT EXISTS + SHOW INDEX guards; running
 * twice is a no-op. Like 023/026/027, these browser-mode-only artifacts
 * are not wired into db/tables.php's canonical table list.
 */
return static function (PDO $pdo, Schema $schema): void {
    $run = static function (string $scope, string $sql) use ($pdo): void {
        try {
            $pdo->exec($sql);
        } catch (Throwable $e) {
            error_log("[db:migration:widget_oauth_state:$scope] " . $e->getMessage());
        }
    };

    $run('widget_oauth_state:create',
        "CREATE TABLE IF NOT EXISTS `widget_oauth_state` (" .
        "`state` CHAR(32) NOT NULL, " .
        "`code_verifier` VARCHAR(128) NOT NULL, " .
        "`expires_at` INT NOT NULL, " .
        "PRIMARY KEY (`state`), " .
        "INDEX idx_widget_oauth_state_expires (expires_at))"
    );

    $indexStmt = $pdo->prepare("SHOW INDEX FROM `widget_oauth_state` WHERE KEY_NAME = 'idx_widget_oauth_state_expires'");
    $indexStmt->execute();
    if ($indexStmt->fetch() === false) {
        $run('widget_oauth_state:index', "CREATE INDEX idx_widget_oauth_state_expires ON `widget_oauth_state` (`expires_at`)");
    }

    $run('widget_oidc_bridge:create',
        "CREATE TABLE IF NOT EXISTS `widget_oidc_bridge` (" .
        "`bridge` CHAR(32) NOT NULL, " .
        "`token` VARCHAR(64) NOT NULL, " .
        "`user_id` VARCHAR(32) NOT NULL, " .
        "`expires_at` INT NOT NULL, " .
        "PRIMARY KEY (`bridge`), " .
        "INDEX idx_widget_oidc_bridge_expires (expires_at))"
    );

    $indexStmt = $pdo->prepare("SHOW INDEX FROM `widget_oidc_bridge` WHERE KEY_NAME = 'idx_widget_oidc_bridge_expires'");
    $indexStmt->execute();
    if ($indexStmt->fetch() === false) {
        $run('widget_oidc_bridge:index', "CREATE INDEX idx_widget_oidc_bridge_expires ON `widget_oidc_bridge` (`expires_at`)");
    }
};
