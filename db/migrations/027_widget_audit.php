<?php

/**
 * Standalone website (browser mode): silent diagnostic trail for the OIDC
 * login flow. The login card instruments its own lifecycle (boot / button
 * click / widget-callback payload shape / fetch outcome) and posts short
 * events to /api/widget_audit; this table is where a "login does nothing"
 * report gets its answer. Created here (like 023/025 browser-mode tables)
 * because it is not part of db/tables.php's canonical table list.
 *
 * Migration number 027: 026 is the widget_verify_log audit table; 027 was
 * verified next-free with `ls db/migrations/` at implementation time
 * (2026-12-10).
 *
 * Idempotent: CREATE TABLE IF NOT EXISTS + SHOW INDEX guard; running twice
 * is a no-op. No secrets ever land here (events are lifecycle labels +
 * 200-char detail caps, no id_tokens).
 */
return static function (PDO $pdo, Schema $schema): void {
    $run = static function (string $scope, string $sql) use ($pdo): void {
        try {
            $pdo->exec($sql);
        } catch (Throwable $e) {
            error_log("[db:migration:widget_audit:$scope] " . $e->getMessage());
        }
    };

    $run('widget_audit:create',
        "CREATE TABLE IF NOT EXISTS `widget_audit` (" .
        "`id` INT AUTO_INCREMENT PRIMARY KEY, " .
        "`time` DATETIME NOT NULL, " .
        "`event` VARCHAR(20) NOT NULL, " .
        "`detail` VARCHAR(255) NOT NULL, " .
        "`ip` VARCHAR(64) NOT NULL, " .
        "INDEX idx_widget_audit_time (time)" .
        ")"
    );

    $indexStmt = $pdo->prepare("SHOW INDEX FROM `widget_audit` WHERE KEY_NAME = 'idx_widget_audit_time'");
    $indexStmt->execute();
    if ($indexStmt->fetch() === false) {
        $run('widget_audit:index', "CREATE INDEX idx_widget_audit_time ON `widget_audit` (`time`)");
    }
};
