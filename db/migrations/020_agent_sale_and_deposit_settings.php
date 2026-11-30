<?php

return static function (PDO $pdo, Schema $schema): void {
    $run = static function (string $scope, string $sql) use ($pdo): void {
        try {
            $pdo->exec($sql);
        } catch (Throwable $e) {
            error_log("[db:migration:agent_sale_and_deposit_settings:$scope] " . $e->getMessage());
        }
    };
    $columnExists = static function (string $table, string $column) use ($pdo): bool {
        $stmt = $pdo->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1");
        $stmt->execute([$table, $column]);
        return (bool) $stmt->fetchColumn();
    };
    $indexExists = static function (string $table, string $name) use ($pdo): bool {
        $stmt = $pdo->prepare("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1");
        $stmt->execute([$table, $name]);
        return (bool) $stmt->fetchColumn();
    };

    // Schema::apply() normally adds these columns from db/tables/user.php before
    // migrations run. This batch ALTER is the fallback for installs where the
    // migration is applied on its own.
    if ($schema->tableExists('user')) {
        $definitions = [
            'minsaleagent' => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
            'maxsaleagent' => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
            'saleperiodagent' => "VARCHAR(10) NOT NULL DEFAULT 'none'",
            'salecapagent' => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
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
    }

    if ($schema->tableExists('Payment_report')) {
        if (!$columnExists('Payment_report', 'purpose')) {
            $run('payment_report:purpose', 'ALTER TABLE `Payment_report` ADD COLUMN `purpose` VARCHAR(10) NULL');
        }

        foreach ([
            'idx_payreport_user_time' => 'ALTER TABLE `Payment_report` ADD INDEX `idx_payreport_user_time` (`id_user`(100), `time`(32))',
            'idx_payreport_purpose' => 'ALTER TABLE `Payment_report` ADD INDEX `idx_payreport_purpose` (`purpose`)',
        ] as $name => $sql) {
            if (!$indexExists('Payment_report', $name)) {
                $run("payment_report:$name", $sql);
            }
        }

        if (!$indexExists('Payment_report', 'uniq_payreport_order') && $columnExists('Payment_report', 'id_order')) {
            $duplicates = null;
            try {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM (SELECT `id_order` FROM `Payment_report` WHERE `id_order` IS NOT NULL GROUP BY `id_order` HAVING COUNT(*) > 1) AS `duplicate_orders`");
                $stmt->execute();
                $duplicates = (int) $stmt->fetchColumn();
            } catch (Throwable $e) {
                error_log("[db:migration:agent_sale_and_deposit_settings:payment_report:duplicates] " . $e->getMessage());
            }
            if ($duplicates === 0) {
                $run('payment_report:uniq_payreport_order', 'ALTER TABLE `Payment_report` ADD UNIQUE INDEX `uniq_payreport_order` (`id_order`)');
            } elseif ($duplicates !== null && $duplicates > 0) {
                error_log("[db:migration:agent_sale_and_deposit_settings:payment_report:uniq_payreport_order] skipped: $duplicates duplicate Payment_report.id_order value(s)");
            }
        }
    }

    if ($schema->tableExists('invoice') && !$indexExists('invoice', 'idx_invoice_bottype_time')) {
        if ($columnExists('invoice', 'bottype') && $columnExists('invoice', 'time_sell')) {
            $run('invoice:idx_invoice_bottype_time', 'ALTER TABLE `invoice` ADD INDEX `idx_invoice_bottype_time` (`bottype`(64), `time_sell`(32))');
        }
    }

    if (!$schema->tableExists('PaySetting')) {
        return;
    }

    $fetchSetting = static function (string $name) use ($pdo): ?string {
        $stmt = $pdo->prepare('SELECT `ValuePay` FROM `PaySetting` WHERE `NamePay` = ? LIMIT 1');
        $stmt->execute([$name]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : (string) $value;
    };
    $insertSetting = $pdo->prepare('INSERT INTO `PaySetting` (`NamePay`, `ValuePay`) VALUES (?, ?)');
    $updateSetting = $pdo->prepare('UPDATE `PaySetting` SET `ValuePay` = ? WHERE `NamePay` = ?');

    foreach ([
        'dailydepositlimit' => '{"f":"0","n":"0","n2":"0"}',
        'maxwalletbalance' => '{"f":"0","n":"0","n2":"0"}',
        'autoconfirmmax' => '0',
    ] as $name => $value) {
        try {
            if ($fetchSetting($name) === null) {
                $insertSetting->execute([$name, $value]);
            }
        } catch (Throwable $e) {
            error_log("[db:migration:agent_sale_and_deposit_settings:paysetting:$name] " . $e->getMessage());
        }
    }

    // Normalize legacy scalar values into the role-keyed JSON shape expected by
    // resolve_group_limit(), while preserving any existing role keys.
    foreach (['minbalance' => '20000', 'maxbalance' => '1000000'] as $name => $default) {
        try {
            $raw = $fetchSetting($name);
            if ($raw === null) {
                continue;
            }
            $decoded = json_decode($raw, true);
            $data = is_array($decoded) ? $decoded : [];
            $fallback = $default;
            if (is_int($decoded) || is_float($decoded)) {
                $fallback = (string) $decoded;
            } elseif (is_string($decoded)) {
                $value = trim($decoded);
                if ($value !== '') {
                    $fallback = preg_match('/^[0-9]+$/D', $value) === 1 ? (string) (int) $value : $decoded;
                }
            } elseif ($decoded === null) {
                // Plain legacy scalars such as "050000" are not valid JSON.
                // Cast to int so leading zeros cannot lower the configured amount.
                $value = trim($raw);
                if ($value !== '' && preg_match('/^[0-9]+$/D', $value) === 1) {
                    $fallback = (string) (int) $value;
                }
            }
            $changed = !is_array($decoded);
            foreach (['f', 'n', 'n2'] as $key) {
                if (!array_key_exists($key, $data)) {
                    $data[$key] = $fallback;
                    $changed = true;
                }
            }
            if (!$changed) {
                continue;
            }
            $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded === false) {
                error_log("[db:migration:agent_sale_and_deposit_settings:normalize:$name] json_encode failed");
                continue;
            }
            $updateSetting->execute([$encoded, $name]);
        } catch (Throwable $e) {
            error_log("[db:migration:agent_sale_and_deposit_settings:normalize:$name] " . $e->getMessage());
        }
    }
};
