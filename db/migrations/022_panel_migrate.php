<?php

/**
 * panel_migrate claim columns + feature toggle (default OFF).
 *
 * invoice.migrate_* is the migration claim mutex: a claimed row
 * (migrate_state = 'migrating') is invisible to the autoextend and
 * cleanup_unused crons and to a second admin for up to 600 seconds.
 * setting.panel_migrate_status gates the whole admin rescue tool; it
 * defaults to '0' (off) so installs never gain the surface uninvited.
 *
 * Idempotent: columns are only added when missing (Schema catalog check,
 * same guard style as 021). Safe to run on every bootstrap.
 */
return static function (PDO $pdo, Schema $schema): void {
    $run = static function (string $scope, callable $fn): void {
        try {
            $fn();
        } catch (Throwable $e) {
            error_log("[db:migration:panel_migrate:$scope] " . $e->getMessage());
        }
    };

    if ($schema->tableExists('invoice')) {
        $run('invoice.migrate_state', static function () use ($pdo, $schema): void {
            if (!$schema->hasColumn('invoice', 'migrate_state')) {
                $pdo->exec("ALTER TABLE `invoice` ADD COLUMN `migrate_state` VARCHAR(32) NULL");
            }
        });
        $run('invoice.migrate_token', static function () use ($pdo, $schema): void {
            if (!$schema->hasColumn('invoice', 'migrate_token')) {
                $pdo->exec("ALTER TABLE `invoice` ADD COLUMN `migrate_token` VARCHAR(64) NULL");
            }
        });
        $run('invoice.migrate_target', static function () use ($pdo, $schema): void {
            if (!$schema->hasColumn('invoice', 'migrate_target')) {
                $pdo->exec("ALTER TABLE `invoice` ADD COLUMN `migrate_target` VARCHAR(300) NULL");
            }
        });
        $run('invoice.migrate_claimed_at', static function () use ($pdo, $schema): void {
            if (!$schema->hasColumn('invoice', 'migrate_claimed_at')) {
                $pdo->exec("ALTER TABLE `invoice` ADD COLUMN `migrate_claimed_at` INT NULL");
            }
        });
    }

    if ($schema->tableExists('setting')) {
        $run('setting.panel_migrate_status', static function () use ($pdo, $schema): void {
            if (!$schema->hasColumn('setting', 'panel_migrate_status')) {
                $pdo->exec("ALTER TABLE `setting` ADD COLUMN `panel_migrate_status` VARCHAR(10) DEFAULT '0'");
            }
        });
    }
};
