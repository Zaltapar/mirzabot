<?php
/**
 * Regression suite for panel_migrate (admin panel-to-panel rescue migration).
 *
 * Two layers (spec §10):
 *  - static wiring checks (migration, tables, lang keys, panel page, crons),
 *  - behavioral checks running the real PanelMigrator against a fake
 *    ManagePanel subclass and an in-memory SQLite store (no DB/network).
 *
 * Run from the repo root:
 *   docker run --rm -v "$PWD":/app -w /app php:8.2-cli php tests/panel_migrate_regression.php
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$repoRoot = dirname(__DIR__);
$failures = 0;
$passed = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures, $passed;
    if ($ok) {
        $passed++;
        echo "[PASS] {$name}\n";
        return;
    }
    $failures++;
    echo "[FAIL] {$name}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
}

function src(string $relativePath): string
{
    global $repoRoot;
    $content = @file_get_contents($repoRoot . '/' . $relativePath);
    return $content === false ? '' : $content;
}

/* ================================================================== *
 * Task 1: schema — migration 022 + table declarations
 * ================================================================== */

echo "== schema (migration 022) ==\n";

$migration022 = src('db/migrations/022_panel_migrate.php');
check('migration 022 exists', $migration022 !== '');
foreach (['migrate_state', 'migrate_token', 'migrate_target', 'migrate_claimed_at', 'panel_migrate_status'] as $col) {
    check("migration 022 declares {$col}", strpos($migration022, $col) !== false);
}
check('migration 022 is a closure returning void (021 style)', strpos($migration022, 'return static function (PDO $pdo, Schema $schema): void') !== false);
check('migration 022 defaults panel_migrate_status to 0 (off)', strpos($migration022, "panel_migrate_status") !== false && strpos($migration022, "'0'") !== false);

$invoiceTable = src('db/tables/invoice.php');
foreach (['migrate_state', 'migrate_token', 'migrate_target', 'migrate_claimed_at'] as $col) {
    check("invoice table declares {$col}", strpos($invoiceTable, $col) !== false);
}

$settingTable = src('db/tables/setting.php');
check(
    'setting table declares panel_migrate_status default 0',
    strpos($settingTable, "['panel_migrate_status', '0', 'VARCHAR(10)']") !== false
);

$migrationFiles = glob($repoRoot . '/db/migrations/*.php') ?: [];
$has023 = false;
foreach ($migrationFiles as $f) {
    if (strpos(basename($f), '023_') === 0) {
        $has023 = true;
    }
}
check('no 023_* migration yet (022 is next after 021)', !$has023);

/* ================================================================== *
 * Task 2: i18n keys in all four languages
 * ================================================================== */

echo "== i18n ==\n";

$panelMigrateKeys = [
    'panelMigrateTitle', 'panelMigrateSubtitle', 'panelMigrateSingle', 'panelMigrateBulk',
    'panelMigrateTargetPanel', 'panelMigrateSourcePanel', 'panelMigrateInvoiceLabel',
    'panelMigratePreviewUsername', 'panelMigratePreviewRemainingVolume', 'panelMigratePreviewExpiry',
    'panelMigratePreviewSourceStatus', 'panelMigratePreviewTargetProduct',
    'panelMigrateConfirm', 'panelMigrateConfirmText', 'panelMigrateSameServer',
    'panelMigrateRebuildFromInvoice', 'panelMigrateDryRun', 'panelMigrateRun',
    'panelMigrateRetryFailed', 'panelMigrateDone', 'panelMigrateDoneSourceOrphan',
    'panelMigrateFailed', 'panelMigrateInProgress', 'panelMigrateDisabled',
    'panelMigrateReasonIncompatiblePair', 'panelMigrateReasonManualsaleBlocked',
    'panelMigrateReasonUnsupportedType', 'panelMigrateReasonTargetNoInbounds',
    'panelMigrateReasonSourceUnreadable', 'panelMigrateReasonDuplicateOnTarget',
    'panelMigrateReasonOnHoldBlocked', 'panelMigrateReasonStatusBlocked',
    'panelMigrateReasonTargetDisabled', 'panelMigrateReasonSameServerRequiresConfirm',
    'panelMigrateReportLine', 'panelMigrateCustomerNotice', 'panelServiceMigrateLabel',
    'panelMigrateSettingTitle', 'panelMigrateSettingSaved', 'panelMigrateSettingLabel',
    'panelMigrateBatchProgress', 'panelMigrateRunBatch',
];
foreach (['fa', 'en', 'ru', 'zh'] as $langCode) {
    $langSrc = src("lang/{$langCode}.php");
    $missing = [];
    foreach ($panelMigrateKeys as $k) {
        if (strpos($langSrc, "'{$k}' =>") === false) {
            $missing[] = $k;
        }
    }
    check("{$langCode} has every panelMigrate panel key", $missing === [], 'missing: ' . implode(',', $missing));
    check("{$langCode} has users panelMigrated notice", strpos($langSrc, "'panelMigrated' =>") !== false);
    $noticePos = strpos($langSrc, "'panelMigrated' =>");
    $noticeBlock = $noticePos === false ? '' : substr($langSrc, $noticePos, 800);
    check("{$langCode} panelMigrated notice has %s placeholders", substr_count($noticeBlock, '%s') >= 4, 'block: ' . substr($noticeBlock, 0, 120));
}

// __APPEND__

echo "\n----------------------------------------\n";
echo "Passed: {$passed}  Failed: {$failures}\n";
exit($failures === 0 ? 0 : 1);
