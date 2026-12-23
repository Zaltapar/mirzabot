<?php
/**
 * Static regression checks for the agent sale-limit and deposit schema.
 * No DB required. Run from the repo root:
 *
 *   php tests/schema_limits_regression.php
 */

require_once __DIR__ . '/../lib/amounts.php';

$repoRoot = dirname(__DIR__);
$failures = 0;
$passed = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures, $passed;
    if ($ok) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failures++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
    }
}

function src(string $relativePath): string
{
    global $repoRoot;
    $content = @file_get_contents($repoRoot . '/' . $relativePath);
    return $content === false ? '' : $content;
}

function columnDeclaration(string $source, string $column): string
{
    foreach (preg_split('/\R/', $source) as $line) {
        if (preg_match('/\[\s*[\'"]' . preg_quote($column, '/') . '[\'"]\s*,/', $line) === 1) {
            return trim($line);
        }
    }
    return '';
}

echo "== user sale-limit columns ==\n";
$user = src('db/tables/user.php');
foreach ([
    'minsaleagent' => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
    'maxsaleagent' => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
    'salecapagent' => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
    'saleperiodagent' => "VARCHAR(10) NOT NULL DEFAULT 'none'",
    'minperiodagent' => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
    'minperiodwarn' => "VARCHAR(20) NOT NULL DEFAULT ''",
    'minperiodcheck' => "VARCHAR(20) NOT NULL DEFAULT ''",
] as $column => $type) {
    $declaration = columnDeclaration($user, $column);
    check("user.php declares {$column}", $declaration !== '');
    check("user.{$column} uses {$type}", strpos($declaration, $type) !== false, $declaration);
}

echo "\n== Payment_report purpose ==\n";
$paymentReport = src('db/tables/Payment_report.php');
$purpose = columnDeclaration($paymentReport, 'purpose');
check('Payment_report.php declares purpose', $purpose !== '');
check('Payment_report.purpose is VARCHAR(10) NULL', strpos($purpose, 'VARCHAR(10) NULL') !== false, $purpose);

echo "\n== table registration ==\n";
$tables = src('db/tables.php');
check('db/tables.php registers BalanceLog', strpos($tables, "'BalanceLog'") !== false || strpos($tables, '"BalanceLog"') !== false);

echo "\n== BalanceLog table ==\n";
$balanceLog = src('db/tables/BalanceLog.php');
check('db/tables/BalanceLog.php exists', $balanceLog !== '');

$idUser = '';
$amount = '';
$balanceBefore = '';
$balanceAfter = '';
foreach (preg_split('/\R/', $balanceLog) as $line) {
    if (preg_match('/^\s*id_user\s+/i', $line)) {
        $idUser = trim($line);
    } elseif (preg_match('/^\s*amount\s+/i', $line)) {
        $amount = trim($line);
    } elseif (preg_match('/^\s*balance_before\s+/i', $line)) {
        $balanceBefore = trim($line);
    } elseif (preg_match('/^\s*balance_after\s+/i', $line)) {
        $balanceAfter = trim($line);
    }
}
check('BalanceLog.id_user is VARCHAR(200)', preg_match('/^id_user\s+VARCHAR\(200\)\s+NOT NULL,?$/i', $idUser) === 1, $idUser);
check('BalanceLog.id_user is not INT', preg_match('/\bINT\b/i', $idUser) === 0, $idUser);
check('BalanceLog.amount is BIGINT NOT NULL', preg_match('/^amount\s+BIGINT\s+NOT NULL,?$/i', $amount) === 1, $amount);
check('BalanceLog.balance_before is BIGINT', preg_match('/^balance_before\s+BIGINT\s+NOT NULL,?$/i', $balanceBefore) === 1, $balanceBefore);
check('BalanceLog.balance_after is BIGINT', preg_match('/^balance_after\s+BIGINT\s+NOT NULL,?$/i', $balanceAfter) === 1, $balanceAfter);
check('BalanceLog index is exactly (id_user(100), created_at)', strpos($balanceLog, 'KEY idx_balancelog_user_time (id_user(100), created_at)') !== false);

echo "\n== declarative indexes ==\n";
$indexes = src('db/indexes.php');
check('indexes.php declares invoice bottype/time prefix index', strpos($indexes, "['invoice', 'idx_invoice_bottype_time', '`bottype`(64), `time_sell`(32)']") !== false);
check('indexes.php declares Payment_report user/time prefix index', strpos($indexes, "['Payment_report', 'idx_payreport_user_time', '`id_user`(100), `time`(32)']") !== false);
check('indexes.php declares Payment_report purpose index', strpos($indexes, "['Payment_report', 'idx_payreport_purpose', '`purpose`']") !== false);

echo "\n== PaySetting seeds ==\n";
$paySetting = src('db/tables/PaySetting.php');
check('PaySetting seeds dailydepositlimit', strpos($paySetting, "'dailydepositlimit' => '{\"f\":\"0\",\"n\":\"0\",\"n2\":\"0\"}'") !== false);
check('PaySetting seeds maxwalletbalance', strpos($paySetting, "'maxwalletbalance' => '{\"f\":\"0\",\"n\":\"0\",\"n2\":\"0\"}'") !== false);
check('PaySetting seeds autoconfirmmax', strpos($paySetting, "'autoconfirmmax' => '0'") !== false);

echo "\n== migration 020 ==\n";
$migration = src('db/migrations/020_agent_sale_and_deposit_settings.php');
check('migration 020 exists', $migration !== '');
foreach ([
    'minbalance',
    'maxbalance',
    'dailydepositlimit',
    'maxwalletbalance',
    'autoconfirmmax',
    'purpose',
    'ALTER TABLE',
    'uniq_payreport_order',
    'idx_invoice_bottype_time',
    'idx_payreport_user_time',
    'idx_payreport_purpose',
] as $needle) {
    check("migration 020 mentions {$needle}", strpos($migration, $needle) !== false);
}
check('duplicate id_order scan uses prepare/execute', strpos($migration, '$stmt = $pdo->prepare("SELECT COUNT(*) FROM (SELECT `id_order`') !== false);

echo "\n== migration 031 period sales floor ==\n";
$migration031 = src('db/migrations/031_agent_period_sale_floor.php');
check('migration 031 exists', $migration031 !== '');
foreach ([
    'minperiodagent',
    'minperiodwarn',
    'minperiodcheck',
    'ALTER TABLE',
    'BIGINT UNSIGNED NOT NULL DEFAULT 0',
] as $needle) {
    check("migration 031 mentions {$needle}", strpos($migration031, $needle) !== false);
}

echo "\n== migration 005 PaySetting normalization ==\n";
$migration005 = src('db/migrations/005_paysetting_defaults.php');
check('migration 005 exists', $migration005 !== '');
check(
    'migration 005 loads the amounts helper',
    strpos($migration005, "require_once __DIR__ . '/../../lib/amounts.php';") !== false
);
check(
    'migration 005 normalizes both minbalance and maxbalance',
    strpos($migration005, "foreach (['minbalance' => 20000, 'maxbalance' => 1000000]") !== false
);
check(
    'migration 005 uses the shared group-limit normalizer',
    strpos($migration005, 'normalize_group_limit_map($raw') !== false
);
check(
    'migration 005 no longer keeps the isset(f) overwrite guard',
    strpos($migration005, "isset(\$balance['f'])") === false
);
check(
    'migration 005 keeps the urlpaymenttron cleanup',
    strpos($migration005, "DELETE FROM PaySetting WHERE NamePay = 'urlpaymenttron'") !== false
);

$migration005Cases = [
    '005 allusers-only preserves 50000' => ['{"allusers":"50000"}', 50000, 50000, 50000],
    '005 explicit role beats allusers fallback' => ['{"f":"70000","allusers":"50000"}', 70000, 50000, 50000],
    '005 Persian scalar preserves 50000' => ['۵۰۰۰۰', 50000, 50000, 50000],
    '005 comma scalar preserves 50000' => ['50,000', 50000, 50000, 50000],
];
foreach ($migration005Cases as $label => [$raw, $expectedF, $expectedN, $expectedN2]) {
    $map = normalize_group_limit_map($raw, ['f', 'n', 'n2'], 20000);
    check(
        $label,
        ($map['f'] ?? null) === (string) $expectedF
        && ($map['n'] ?? null) === (string) $expectedN
        && ($map['n2'] ?? null) === (string) $expectedN2,
        json_encode($map, JSON_UNESCAPED_UNICODE)
    );
}
$migration005AllUsers = normalize_group_limit_map('{"f":"70000","allusers":"50000"}', ['f', 'n', 'n2'], 20000);
check(
    '005 preserves the allusers key after normalization',
    ($migration005AllUsers['allusers'] ?? null) === '50000'
    && ($migration005AllUsers['f'] ?? null) === '70000'
);

echo "\n== legacy scalar normalization ==\n";
$legacyScalars = [
    '50000' => 50000,
    '050000' => 50000,
    '۵۰۰۰۰' => 50000,
    '50,000' => 50000,
];
foreach ($legacyScalars as $legacyRaw => $expected) {
    $legacyDecoded = json_decode((string) $legacyRaw, true);
    $legacyScalar = $legacyDecoded === null ? (string) $legacyRaw : $legacyDecoded;
    $legacyNormalized = normalize_non_negative_amount($legacyScalar);
    check("legacy scalar {$legacyRaw} normalizes to {$expected}", $legacyNormalized === $expected, var_export($legacyNormalized, true));
}
$normalizeStart = strpos($migration, 'Normalize legacy values');
$normalizeBlock = $normalizeStart === false ? '' : substr($migration, $normalizeStart, 2200);
check('migration loads the amounts helper', strpos($migration, "require_once __DIR__ . '/../../lib/amounts.php';") !== false);
check('migration uses the shared group-limit normalizer', strpos($normalizeBlock, 'normalize_group_limit_map(') !== false);
check(
    'migration does not hardcode a fallback before checking allusers',
    strpos($normalizeBlock, '$data[$key] = $fallback;') === false
);

echo "\n== allusers / partial-role migration fallback ==\n";
$groupCases = [
    'allusers only keeps 50000' => ['{"allusers":"50000"}', 50000, 50000, 50000],
    'partial roles inherit the configured value' => ['{"f":"100000"}', 100000, 100000, 100000],
    'partial roles preserve explicit values' => ['{"f":"30000","n":"50000"}', 30000, 50000, 30000],
    'allusers fills missing roles before existing roles' => ['{"allusers":"70000","f":"30000"}', 30000, 70000, 70000],
    'malformed json recovers the configured number' => ['{"f":"۵۰,۰۰۰"', 50000, 50000, 50000],
    'scalar persian digits are preserved' => ['۵۰,۰۰۰', 50000, 50000, 50000],
    'scalar comma amount is preserved' => ['50,000', 50000, 50000, 50000],
    'zeros are meaningful limits' => ['{"allusers":"0","f":"50000"}', 50000, 0, 0],
];
foreach ($groupCases as $label => [$raw, $expectedF, $expectedN, $expectedN2]) {
    $map = normalize_group_limit_map($raw, ['f', 'n', 'n2'], 20000);
    check(
        $label,
        ($map['f'] ?? null) === (string) $expectedF
        && ($map['n'] ?? null) === (string) $expectedN
        && ($map['n2'] ?? null) === (string) $expectedN2,
        json_encode($map, JSON_UNESCAPED_UNICODE)
    );
}
$partial = normalize_group_limit_map('{"f":"100000"}', ['f', 'n', 'n2'], 20000);
check(
    'partial-role JSON never falls back to the 20000 default',
    resolve_group_limit(json_encode($partial, JSON_UNESCAPED_UNICODE), 'n', 20000) === 100000
);
$allUsers = normalize_group_limit_map('{"allusers":"50000"}', ['f', 'n', 'n2'], 20000);
check(
    'allusers-only JSON resolves n to 50000',
    resolve_group_limit(json_encode($allUsers, JSON_UNESCAPED_UNICODE), 'n', 20000) === 50000
);

echo "\n== migration 018 id_payment widen ==\n";
$migration018 = src('db/migrations/018_id_payment_widen.php');
check('migration 018 exists', $migration018 !== '');
$parentWidenPos = strpos($migration018, "'Payment_report:widen'");
$childWidenPos = strpos($migration018, '"$table:widen"');
check(
    'migration 018 widens the parent id_order before the child id_payment',
    $parentWidenPos !== false && $childWidenPos !== false && $parentWidenPos < $childWidenPos
);
check(
    'migration 018 re-checks the parent length before widening a child',
    strpos($migration018, '(int) ($parent[\'CHARACTER_MAXIMUM_LENGTH\'] ?? 0) < 80') !== false
);
$widenRunPos = strpos($migration018, '$widened = $run(');
$widenFailureBlock = $widenRunPos === false ? '' : substr($migration018, $widenRunPos, 800);
check(
    'migration 018 re-adds the foreign key when the child widen fails',
    strpos($widenFailureBlock, 'if (!$widened)') !== false
    && strpos($widenFailureBlock, '$ensureForeignKey($table, $fkName);') !== false
);
check(
    'migration 018 verifies the foreign key after re-adding it',
    strpos($migration018, 'if (!$foreignKeyExists($table, $fkName)) {') !== false
    && strpos($migration018, 'does not exist after re-adding it') !== false
);

echo "\n== global representative sales floor setting ==\n";
$settingTable = src('db/tables/setting.php');
$globalFloorDeclaration = columnDeclaration($settingTable, 'agent_floor_global');
check('setting.php declares agent_floor_global', $globalFloorDeclaration !== '');
check(
    'setting.agent_floor_global is BIGINT UNSIGNED NOT NULL DEFAULT 0',
    strpos($globalFloorDeclaration, 'BIGINT UNSIGNED NOT NULL DEFAULT 0') !== false,
    $globalFloorDeclaration
);
check(
    'the fresh-install setting table declares agent_floor_global',
    strpos($settingTable, 'agent_floor_global BIGINT UNSIGNED NOT NULL DEFAULT 0') !== false
);
$migration032 = src('db/migrations/032_agent_global_sales_floor.php');
check('migration 032 exists', $migration032 !== '');
check('migration 032 is guarded by an existence check (re-run is a no-op)', strpos($migration032, 'if (!$columnExists(') !== false);
foreach (['agent_floor_global', 'ALTER TABLE', 'setting', 'BIGINT UNSIGNED NOT NULL DEFAULT 0'] as $needle) {
    check("migration 032 mentions {$needle}", strpos($migration032, $needle) !== false);
}

echo "\n" . ($failures === 0 ? 'PASS' : "FAILURES: {$failures}") . "\n";
exit($failures === 0 ? 0 : 1);
