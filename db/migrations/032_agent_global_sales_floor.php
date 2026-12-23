<?php

return static function (PDO $pdo, Schema $schema): void {
    $run = static function (string $scope, string $sql) use ($pdo): void {
        try {
            $pdo->exec($sql);
        } catch (Throwable $e) {
            error_log("[db:migration:agent_global_sales_floor:$scope] " . $e->getMessage());
        }
    };
    $columnExists = static function (string $table, string $column) use ($pdo): bool {
        $stmt = $pdo->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1");
        $stmt->execute([$table, $column]);
        return (bool) $stmt->fetchColumn();
    };

    // Schema::apply() normally adds this column from db/tables/setting.php
    // before migrations run. This ALTER is the fallback for installs where the
    // migration is applied on its own.
    if (!$schema->tableExists('setting')) {
        return;
    }

    if (!$columnExists('setting', 'agent_floor_global')) {
        $run('setting:columns', 'ALTER TABLE `setting` ADD COLUMN `agent_floor_global` BIGINT UNSIGNED NOT NULL DEFAULT 0');
    }
};
