<?php

/**
 * Legacy backfill for pre-F1 panel_migrate audit rows in service_other.
 *
 * Production DBs created before the F1 fix contain audit rows that
 * PanelMigrator::auditInsert wrote with `status` = '' (the pre-fix value).
 * '' is NOT a member of CLEANUP_UNUSED_TERMINAL_OTHER_STATUSES
 * (cronbot/cleanup_unused.php), so the cleanup's pending-count
 * revalidation counts such a row as pending payment bookkeeping and
 * permanently blocks the invoice from cleanup_unused. This migration
 * rewrites exactly those legacy rows (type = 'panel_migrate',
 * status = '') to the terminal 'done' that auditInsert writes today.
 *
 * Migration number 024: 023 is owned by the standalone-website work
 * (023_browser_login_widget_replay.php); 024 was verified next-free with
 * `ls db/migrations/` at implementation time (2026-12-09).
 *
 * Idempotent: the WHERE clause matches only legacy rows; after the first
 * run nothing matches, so re-runs (and fresh installs, where no legacy
 * row exists) are a no-op. Safe to run on every bootstrap.
 */
return static function (PDO $pdo, Schema $schema): void {
    if (!$schema->tableExists('service_other')) {
        return;
    }

    $run = static function (string $scope, string $sql) use ($pdo): void {
        try {
            $pdo->exec($sql);
        } catch (Throwable $e) {
            error_log("[db:migration:service_other_migrate_audit_backfill:$scope] " . $e->getMessage());
        }
    };

    $run(
        'service_other.panel_migrate:backfill_done',
        "UPDATE `service_other` SET `status` = 'done' WHERE `type` = 'panel_migrate' AND `status` = ''"
    );
};
