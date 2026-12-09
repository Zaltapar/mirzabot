<?php

/**
 * Standalone website (browser mode) schema: the default-off
 * `setting.browser_login_enabled` master toggle, the optional
 * `setting.browser_login_bot_username` Login Widget override, and the
 * single-use `widget_replay` store for Telegram Login Widget payloads.
 *
 * Migration number 023: 022 is owned by the parallel panel_migrate work
 * (022_panel_migrate.php); 023 was verified next-free with
 * `ls db/migrations/` at implementation time (2026-12-09).
 *
 * Idempotent: information_schema guards before each ALTER TABLE and a
 * SHOW INDEX guard before the pruning index; running twice is a no-op.
 */
return static function (PDO $pdo, Schema $schema): void {
    if (!$schema->tableExists('setting')) {
        return;
    }

    $columnExists = static function (string $column) use ($pdo): bool {
        $stmt = $pdo->prepare(
            "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'setting' AND COLUMN_NAME = ? LIMIT 1"
        );
        $stmt->execute([$column]);

        return (bool) $stmt->fetch();
    };
    $run = static function (string $scope, string $sql) use ($pdo): void {
        try {
            $pdo->exec($sql);
        } catch (Throwable $e) {
            error_log("[db:migration:browser_login_widget_replay:$scope] " . $e->getMessage());
        }
    };

    $definitions = [
        // column => SQL type (defaults are applied at read time via the
        // `?? '0'` / `?? ''` pattern in api/miniapp.php, panel/settings.php
        // and api/widget_verify.php, so bare NULL columns are safe)
        'browser_login_enabled' => "VARCHAR(10) DEFAULT '0'",
        'browser_login_bot_username' => "VARCHAR(100) DEFAULT ''",
    ];

    foreach ($definitions as $column => $definition) {
        if (!$columnExists($column)) {
            $run($column . ':add', "ALTER TABLE `setting` ADD COLUMN `$column` $definition");
        }
    }

    $run('widget_replay:create', 'CREATE TABLE IF NOT EXISTS `widget_replay` (`hash` CHAR(64) NOT NULL, `expires_at` INT NOT NULL, PRIMARY KEY (`hash`))');

    $indexStmt = $pdo->prepare("SHOW INDEX FROM `widget_replay` WHERE KEY_NAME = 'idx_widget_replay_expires'");
    $indexStmt->execute();
    if (!$indexStmt->fetch()) {
        $run('widget_replay:index', 'CREATE INDEX idx_widget_replay_expires ON `widget_replay` (`expires_at`)');
    }
};
