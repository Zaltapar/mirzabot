<?php

/**
 * Standalone website (browser mode) schema: the OIDC Login Widget client
 * credentials. `setting.oidc_client_id` is public (feature_status exposes it
 * to the widget script tag); `setting.oidc_client_secret` is server-side
 * only (JWT verification is public-key based; the secret is reserved for
 * future token-exchange work and is never sent to the browser).
 *
 * Migration number 025: 024 is owned by the service_other audit backfill
 * (024_service_other_migrate_audit_backfill.php); 025 was verified
 * next-free with `ls db/migrations/` at implementation time (2026-12-09).
 *
 * Idempotent: information_schema guard before the ALTER; running twice is a
 * no-op. Bare NULL columns are safe: readers use the `?? ''` pattern
 * (api/miniapp.php, api/widget_verify.php, panel/settings.php).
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
            error_log("[db:migration:browser_login_oidc:$scope] " . $e->getMessage());
        }
    };

    $definitions = [
        'oidc_client_id' => "VARCHAR(20) NULL",
        'oidc_client_secret' => "VARCHAR(200) NULL",
    ];

    foreach ($definitions as $column => $definition) {
        if (!$columnExists($column)) {
            $run($column . ':add', "ALTER TABLE `setting` ADD COLUMN `$column` $definition");
        }
    }
};
