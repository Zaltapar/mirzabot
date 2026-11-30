<?php
/**
 * Static regression checks for the agent sale-limit and deposit schema.
 * No DB required. Run from the repo root:
 *
 *   php tests/schema_limits_regression.php
 */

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
check('BalanceLog has user/time index', strpos($balanceLog, 'idx_balancelog_user_time') !== false);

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

echo "\n" . ($failures === 0 ? 'PASS' : "FAILURES: {$failures}") . "\n";
exit($failures === 0 ? 0 : 1);
