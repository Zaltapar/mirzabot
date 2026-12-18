<?php

/**
 * Auto-renew technical-failure retry state on invoice.
 *
 * auto_extend_tech_started_at: epoch seconds of the first technical failure
 * of the current technical episode (0 = no technical episode).
 * auto_extend_next_retry_at: earliest epoch second the autoextend cron may
 * process the invoice for retry (0 = no technical backoff gate).
 *
 * Idempotent: columns are added only when missing (Schema catalog check,
 * same guard style as 022), each ALTER wrapped with scoped error logging.
 * No backfill: existing rows default to 0 (legacy behavior).
 */
return static function (PDO $pdo, Schema $schema): void {
    if (!$schema->tableExists('invoice')) {
        return;
    }
    $run = static function (string $scope, callable $fn): void {
        try {
            $fn();
        } catch (Throwable $e) {
            error_log("[db:migration:invoice_auto_extend_tech_retry:$scope] " . $e->getMessage());
        }
    };
    foreach (['auto_extend_tech_started_at', 'auto_extend_next_retry_at'] as $column) {
        $run("invoice.$column", static function () use ($pdo, $schema, $column): void {
            if (!$schema->hasColumn('invoice', $column)) {
                $pdo->exec("ALTER TABLE `invoice` ADD COLUMN `$column` INT NOT NULL DEFAULT 0");
            }
        });
    }
};
