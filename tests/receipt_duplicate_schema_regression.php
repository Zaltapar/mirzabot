<?php
/**
 * Static regression checks for the receipt duplicate-detection schema
 * (Payment_report receipt_* columns, migration 029, declarative indexes).
 * No DB required. Run from the repo root:
 *
 *   php tests/receipt_duplicate_schema_regression.php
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

$columns = [
    'receipt_type' => 'VARCHAR(10) NULL',
    'receipt_fp_status' => 'VARCHAR(16) NULL',
    'receipt_file_unique_id' => 'VARCHAR(191) NULL',
    'receipt_file_id' => 'VARCHAR(512) NULL',
    'receipt_sha256' => 'CHAR(64) NULL',
    'receipt_phash' => 'CHAR(16) NULL',
    'receipt_phash_algo' => 'VARCHAR(32) NULL',
    'receipt_phash_version' => 'VARCHAR(16) NULL',
    'receipt_text_hash' => 'CHAR(64) NULL',
    'receipt_text_preview' => 'VARCHAR(512) NULL',
    'receipt_duplicate_of_order_id' => 'VARCHAR(80) NULL',
    'receipt_duplicate_match_type' => 'VARCHAR(20) NULL',
    'receipt_duplicate_distance' => 'INT NULL',
    'receipt_duplicate_detected_at' => 'VARCHAR(200) NULL',
    'receipt_duplicate_override_by' => 'VARCHAR(64) NULL',
    'receipt_duplicate_override_at' => 'VARCHAR(200) NULL',
    'receipt_ocr_hash' => 'CHAR(64) NULL',
];

echo "== Payment_report receipt_* columns ==\n";
$paymentReport = src('db/tables/Payment_report.php');
check('db/tables/Payment_report.php is readable', $paymentReport !== '');
foreach ($columns as $column => $type) {
    $declaration = columnDeclaration($paymentReport, $column);
    check("Payment_report.php declares {$column}", $declaration !== '');
    check("Payment_report.{$column} uses {$type}", strpos($declaration, "'{$type}'") !== false, $declaration);
}
$declarativeOnlyColumns = [
    'receipt_ocr_text' => 'MEDIUMTEXT NULL',
    'receipt_ocr_preview' => 'VARCHAR(512) NULL',
    'receipt_ocr_meta' => 'VARCHAR(1024) NULL',
    'receipt_ocr_status' => 'VARCHAR(16) NULL',
];
foreach ($declarativeOnlyColumns as $column => $type) {
    $declaration = columnDeclaration($paymentReport, $column);
    check("Payment_report.php declares {$column}", $declaration !== '');
    check("Payment_report.{$column} uses {$type}", strpos($declaration, "'{$type}'") !== false, $declaration);
}
$createStart = strpos($paymentReport, "'create' => <<<SQL");
$createEnd = $createStart === false ? false : strpos($paymentReport, 'SQL,', $createStart);
$createBody = ($createStart === false || $createEnd === false)
    ? ''
    : substr($paymentReport, $createStart, $createEnd - $createStart);
check('receipt_* columns are not added to the create body', $createBody !== '' && strpos($createBody, 'receipt_') === false);
check(
    'dec_not_confirmed is unchanged in the create body',
    strpos($createBody, 'dec_not_confirmed TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,') !== false
);
check(
    'dec_not_confirmed is not declared as an added column',
    columnDeclaration($paymentReport, 'dec_not_confirmed') === ''
);

echo "\n== migration 029 ==\n";
$migration = src('db/migrations/029_receipt_duplicate_detection.php');
check('migration 029 exists', $migration !== '');
check(
    'migration 029 returns static function (PDO $pdo, Schema $schema)',
    strpos($migration, 'static function (PDO $pdo, Schema $schema)') !== false
);
$migrationCodeForGuard = preg_replace('#/\*.*?\*/#s', '', $migration) ?? '';
$migrationCodeForGuard = preg_replace('/^\s*\/\/.*$/m', '', $migrationCodeForGuard) ?? '';
check(
    'migration 029 has no SHOW COLUMNS placeholder guard (MySQL rejects prepared LIKE ?)',
    strpos($migrationCodeForGuard, 'SHOW COLUMNS') === false
        && strpos($migrationCodeForGuard, 'SHOW COLUMNS FROM Payment_report LIKE ?') === false
);
check(
    'migration 029 uses INFORMATION_SCHEMA.COLUMNS existence guard',
    strpos($migration, 'INFORMATION_SCHEMA.COLUMNS') !== false
        && strpos($migration, 'TABLE_SCHEMA = DATABASE()') !== false
        && strpos($migration, "TABLE_NAME = ?") !== false
        && strpos($migration, "COLUMN_NAME = ?") !== false
);
check(
    'migration 029 adds a column only when absent',
    strpos($migration, 'if (!$exists)') !== false
        && strpos($migration, 'ALTER TABLE Payment_report ADD') !== false
);
$versionValue = trim(src('version'));
check(
    'version file is a non-empty semver (x.y.z)',
    $versionValue !== '' && preg_match('/^\d+\.\d+\.\d+$/', $versionValue) === 1,
    $versionValue
);
check('migration 029 skips cleanly when Payment_report is absent', strpos($migration, "\$schema->tableExists('Payment_report')") !== false);
check(
    'migration 029 uses scoped error_log like 028',
    strpos($migration, "error_log(\"[db:migration:receipt_duplicate_detection:\$scope] \"") !== false
);
check('migration 029 builds ALTER TABLE ... ADD statements', strpos($migration, 'ALTER TABLE Payment_report ADD') !== false);
foreach ($columns as $column => $type) {
    check("migration 029 maps {$column} => {$type}", strpos($migration, "'{$column}' => '{$type}'") !== false);
}
$migrationCode = preg_replace('#/\*.*?\*/#s', '', $migration) ?? '';
$migrationCode = preg_replace('/^\s*\/\/.*$/m', '', $migrationCode) ?? '';
check(
    'migration 029 has no UNIQUE constraint on any receipt_ column',
    preg_match('/\bUNIQUE\b/i', $migrationCode) === 0
);

echo "\n== declarative indexes ==\n";
$indexes = src('db/indexes.php');
check('db/indexes.php is readable', $indexes !== '');
foreach ([
    "['Payment_report', 'idx_payreport_receipt_file_unique', '`receipt_file_unique_id`']",
    "['Payment_report', 'idx_payreport_receipt_file_id', '`receipt_file_id`(100)']",
    "['Payment_report', 'idx_payreport_receipt_sha256', '`receipt_sha256`']",
    "['Payment_report', 'idx_payreport_receipt_text_hash', '`receipt_text_hash`']",
    "['Payment_report', 'idx_payreport_receipt_phash', '`receipt_phash`']",
    "['Payment_report', 'idx_payreport_receipt_phash_algover', '`receipt_phash_algo`, `receipt_phash_version`']",
    "['Payment_report', 'idx_payreport_receipt_ocr_hash', '`receipt_ocr_hash`']",
] as $entry) {
    check("indexes.php declares {$entry}", strpos($indexes, $entry) !== false);
}
$receiptIndexUnique = false;
foreach (preg_split('/\R/', $indexes) as $line) {
    if (strpos($line, 'idx_payreport_receipt_') !== false && strpos($line, 'true') !== false) {
        $receiptIndexUnique = true;
    }
}
check('no receipt index carries the unique (true) flag', !$receiptIndexUnique);

echo "\n== lib/receipt_dedupe.php (Task 3) ==\n";
$libDedupe = src('lib/receipt_dedupe.php');
check('lib/receipt_dedupe.php is readable', $libDedupe !== '');
check('lib never references dec_not_confirmed', strpos($libDedupe, 'dec_not_confirmed') === false);
check('lib introduces no UNIQUE constraint', preg_match('/\bUNIQUE\b/i', $libDedupe) === 0);

$settingSchema = src('db/tables/setting.php');
check(
    'setting.php declares the OCR toggle with a safe default',
    columnDeclaration($settingSchema, 'ocr_enabled') !== ''
    && strpos(columnDeclaration($settingSchema, 'ocr_enabled'), "'0'") !== false
);

echo "\n" . ($failures === 0 ? 'PASS' : 'FAIL') . " ({$passed} passed, {$failures} failed)\n";
exit($failures === 0 ? 0 : 1);
