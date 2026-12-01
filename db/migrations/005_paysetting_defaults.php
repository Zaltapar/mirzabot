<?php

require_once __DIR__ . '/../../lib/amounts.php';

return static function (PDO $pdo, Schema $schema): void {
    if (!$schema->tableExists('PaySetting')) {
        return;
    }
    $pdo->exec("DELETE FROM PaySetting WHERE NamePay = 'urlpaymenttron'");

    // Normalize legacy scalar/partial JSON settings without replacing valid
    // role values or lowering an allusers fallback. The old isset(f) guard
    // skipped allusers-only and scalar rows, then overwrote both tables with
    // hardcoded defaults.
    foreach (['minbalance' => 20000, 'maxbalance' => 1000000] as $name => $default) {
        $row = select('PaySetting', 'ValuePay', 'NamePay', $name, 'select');
        if (!is_array($row)) {
            continue;
        }
        $raw = $row['ValuePay'] ?? null;
        $map = normalize_group_limit_map($raw, ['f', 'n', 'n2'], $default);
        $encoded = json_encode($map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false || $encoded === (string) $raw) {
            continue;
        }
        update('PaySetting', 'ValuePay', $encoded, 'NamePay', $name);
    }
};
