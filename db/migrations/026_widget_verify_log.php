<?php

/**
 * Standalone website (browser mode) schema: audit trail for the OIDC
 * widget_verify login flow. One row per REJECTED attempt (successes are
 * invisible by design - a 200 is not interesting to an admin hunting a
 * "login does nothing" report). The table is created here because, like
 * 023's widget_replay, it is a browser-mode-only artifact not wired into
 * db/tables.php's canonical table list.
 *
 * Migration number 026: 025 is owned by the browser-login OIDC settings
 * (025_browser_login_oidc.php); 026 was verified next-free with
 * `ls db/migrations/` at implementation time (2026-12-10).
 *
 * Idempotent: CREATE TABLE IF NOT EXISTS + SHOW INDEX guard before the
 * index; running twice is a no-op.
 */
return static function (PDO $pdo, Schema $schema): void {
    $run = static function (string $scope, string $sql) use ($pdo): void {
        try {
            $pdo->exec($sql);
        } catch (Throwable $e) {
            error_log("[db:migration:widget_verify_log:$scope] " . $e->getMessage());
        }
    };

    $run('widget_verify_log:create',
        "CREATE TABLE IF NOT EXISTS `widget_verify_log` (" .
        "`id` INT AUTO_INCREMENT PRIMARY KEY, " .
        "`time` DATETIME NOT NULL, " .
        "`event` VARCHAR(120) NOT NULL, " .
        "`status` INT NOT NULL, " .
        "`msg` VARCHAR(255) NOT NULL, " .
        "`token_prefix` VARCHAR(64) NULL, " .
        "`ip` VARCHAR(64) NOT NULL, " .
        "INDEX idx_widget_verify_log_time (time))"
    );

    $indexStmt = $pdo->prepare("SHOW INDEX FROM `widget_verify_log` WHERE KEY_NAME = 'idx_widget_verify_log_time'");
    $indexStmt->execute();
    if ($indexStmt->fetch() === false) {
        $run('widget_verify_log:index', "CREATE INDEX idx_widget_verify_log_time ON `widget_verify_log` (`time`)");
    }
};
