<?php

/**
 * The auto-renew retry bookkeeping must be numeric.
 *
 * Older code paths wrote these columns through update(), whose lazy
 * ensureColumnExistsForUpdate() fallback created them as VARCHAR and then
 * copied the first written value into EVERY row. That corrupts the retry
 * budget (all invoices share one value). Schema::apply() now declares the
 * columns with their real types, but installs that already ran the lazy
 * backfill keep the VARCHAR columns, so this migration normalizes them.
 *
 * Idempotent: it inspects information_schema and only alters what is wrong.
 * It runs from db/bootstrap.php (table.php / install) before cron code can
 * write the columns.
 */
return static function (PDO $pdo, Schema $schema): void {
    if (!$schema->tableExists('invoice')) {
        return;
    }

    $columnInfo = static function (string $table, string $column) use ($pdo) {
        $stmt = $pdo->prepare(
            "SELECT DATA_TYPE, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT"
            . " FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?"
        );
        $stmt->execute([$table, $column]);

        return $stmt->fetch(PDO::FETCH_ASSOC);
    };
    $run = static function (string $scope, string $sql) use ($pdo): void {
        try {
            $pdo->exec($sql);
        } catch (Throwable $e) {
            error_log("[db:migration:invoice_auto_extend_numeric:$scope] " . $e->getMessage());
        }
    };

    $definitions = [
        // column => [type, value restored after converting a corrupt VARCHAR]
        'auto_extend_retries' => ['INT NOT NULL DEFAULT 1', '1'],
        'auto_extend_attempts' => ['INT NOT NULL DEFAULT 0', '0'],
        'auto_extend_last_attempt' => ['INT NOT NULL DEFAULT 0', '0'],
    ];

    foreach ($definitions as $column => [$definition, $resetValue]) {
        $info = $columnInfo('invoice', $column);
        if (!$info) {
            $run($column . ':add', "ALTER TABLE `invoice` ADD COLUMN `$column` $definition");
            continue;
        }

        $type = strtolower((string) ($info['DATA_TYPE'] ?? ''));
        if (in_array($type, ['int', 'bigint', 'smallint', 'tinyint', 'mediumint'], true)) {
            continue;
        }

        // A non-numeric type can only come from the lazy backfill, whose values
        // are the first observed value copied to every row: reset them. Reset
        // BEFORE the ALTER: under STRICT_TRANS_TABLES, converting NULL/''/
        // non-numeric VARCHAR values straight to INT NOT NULL would fail and
        // leave the column as VARCHAR.
        $run($column . ':reset', "UPDATE `invoice` SET `$column` = $resetValue");
        $run($column . ':modify', "ALTER TABLE `invoice` MODIFY `$column` $definition");
    }
};
