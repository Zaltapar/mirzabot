<?php

return static function (PDO $pdo, Schema $schema): void {
    $run = static function (string $scope, string $sql) use ($pdo): void {
        try {
            $pdo->exec($sql);
        } catch (Throwable $e) {
            error_log("[db:migration:agent_period_sale_floor:$scope] " . $e->getMessage());
        }
    };
    $columnExists = static function (string $table, string $column) use ($pdo): bool {
        $stmt = $pdo->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1");
        $stmt->execute([$table, $column]);
        return (bool) $stmt->fetchColumn();
    };

    // Schema::apply() normally adds these columns from db/tables/user.php before
    // migrations run. This batch ALTER is the fallback for installs where the
    // migration is applied on its own.
    if (!$schema->tableExists('user')) {
        return;
    }

    $definitions = [
        'minperiodagent' => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
        'minperiodwarn' => "VARCHAR(20) NOT NULL DEFAULT ''",
        'minperiodcheck' => "VARCHAR(20) NOT NULL DEFAULT ''",
    ];
    $missing = [];
    foreach ($definitions as $column => $definition) {
        if (!$columnExists('user', $column)) {
            $missing[] = "ADD COLUMN `$column` $definition";
        }
    }
    if ($missing !== []) {
        $run('user:columns', 'ALTER TABLE `user` ' . implode(', ', $missing));
    }
};
