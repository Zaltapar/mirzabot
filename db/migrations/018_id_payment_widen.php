<?php

return static function (PDO $pdo, Schema $schema): void {
    $run = static function (string $scope, string $sql) use ($pdo): bool {
        try {
            $pdo->exec($sql);
            return true;
        } catch (Throwable $e) {
            error_log("[db:migration:id_payment_widen:$scope] " . $e->getMessage());
            return false;
        }
    };
    $columnInfo = static function (string $table, string $column) use ($pdo) {
        $stmt = $pdo->prepare("SELECT CHARACTER_SET_NAME, COLLATION_NAME, CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
        $stmt->execute([$table, $column]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    };
    $indexExists = static function (string $table, string $name) use ($pdo): bool {
        $stmt = $pdo->prepare("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1");
        $stmt->execute([$table, $name]);
        return (bool) $stmt->fetchColumn();
    };
    $foreignKeyExists = static function (string $table, string $name) use ($pdo): bool {
        $stmt = $pdo->prepare("SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = 'FOREIGN KEY' LIMIT 1");
        $stmt->execute([$table, $name]);
        return (bool) $stmt->fetchColumn();
    };
    $ensureForeignKey = static function (string $table, string $fkName) use ($run, $foreignKeyExists): void {
        if ($foreignKeyExists($table, $fkName)) {
            return;
        }
        $run("$table:orphans", "UPDATE `$table` t SET t.id_payment = NULL WHERE t.id_payment IS NOT NULL AND NOT EXISTS (SELECT 1 FROM Payment_report pr WHERE pr.id_order = t.id_payment)");
        $run("$table:foreign_key", "ALTER TABLE `$table` ADD CONSTRAINT `$fkName` FOREIGN KEY (`id_payment`) REFERENCES `Payment_report` (`id_order`) ON DELETE SET NULL ON UPDATE CASCADE");
        if (!$foreignKeyExists($table, $fkName)) {
            error_log("[db:migration:id_payment_widen:$table] ERROR: foreign key `$fkName` does not exist after re-adding it; id_payment integrity is unenforced until it is repaired manually");
        }
    };
    if (!$schema->tableExists('Payment_report')) {
        return;
    }
    $idOrder = $columnInfo('Payment_report', 'id_order');
    if (!$idOrder) {
        return;
    }
    $charset = (string) ($idOrder['CHARACTER_SET_NAME'] ?? 'utf8mb4');
    $collate = (string) ($idOrder['COLLATION_NAME'] ?? 'utf8mb4_unicode_ci');
    $children = ['invoice' => ['idx_invoice_id_payment', 'fk_invoice_payment_report'], 'service_other' => ['idx_serviceother_id_payment', 'fk_service_other_payment_report']];
    foreach ($children as $table => [$indexName, $fkName]) {
        if (!$schema->tableExists($table)) {
            continue;
        }
        $info = $columnInfo($table, 'id_payment');
        if (!$info) {
            continue;
        }
        if ((int) ($info['CHARACTER_MAXIMUM_LENGTH'] ?? 0) !== 80 || $info['COLLATION_NAME'] !== $collate) {
            // MySQL refuses to widen a column that is part of a foreign key.
            // Drop the constraint first, then recreate it after widening.
            if ($foreignKeyExists($table, $fkName)) {
                $run("$table:drop_fk", "ALTER TABLE `$table` DROP FOREIGN KEY `$fkName`");
            }
            // The parent must be at least as wide as the child, otherwise the
            // foreign key cannot be recreated after the child is widened.
            $parent = $columnInfo('Payment_report', 'id_order');
            if (!$parent || (int) ($parent['CHARACTER_MAXIMUM_LENGTH'] ?? 0) < 80) {
                // Widening the referenced column requires dropping every FK
                // that points at it; each child re-adds its own FK below.
                foreach ($children as $childTable => [$childIndexName, $childFkName]) {
                    if ($schema->tableExists($childTable) && $foreignKeyExists($childTable, $childFkName)) {
                        $run("$childTable:drop_fk_for_parent_widen", "ALTER TABLE `$childTable` DROP FOREIGN KEY `$childFkName`");
                    }
                }
                $parentCharset = (string) ($parent['CHARACTER_SET_NAME'] ?? $charset);
                $parentCollate = (string) ($parent['COLLATION_NAME'] ?? $collate);
                if (!$run('Payment_report:widen', "ALTER TABLE `Payment_report` MODIFY `id_order` VARCHAR(80) CHARACTER SET $parentCharset COLLATE $parentCollate NULL")) {
                    error_log("[db:migration:id_payment_widen:Payment_report] ERROR: could not widen Payment_report.id_order before widening $table.id_payment; the foreign key may not be re-creatable");
                }
            }
            $widened = $run("$table:widen", "ALTER TABLE `$table` MODIFY `id_payment` VARCHAR(80) CHARACTER SET $charset COLLATE $collate NULL");
            if (!$widened) {
                // Never leave the foreign key dropped just because the widen failed.
                $ensureForeignKey($table, $fkName);
                continue;
            }
        }
        if (!$indexExists($table, $indexName)) {
            $run("$table:index", "ALTER TABLE `$table` ADD INDEX `$indexName` (`id_payment`)");
        }
        $ensureForeignKey($table, $fkName);
    }
};
