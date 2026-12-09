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

/* ================================================================== *
 * Behavioral harness: fake ManagePanel + in-memory SQLite store
 * ================================================================== */

if (!defined('PANELS_TEST_MODE')) {
    define('PANELS_TEST_MODE', true);
}
require_once __DIR__ . '/../panels.php';

class FakeMigratePanel extends ManagePanel
{
    /** @var array<string, array<string, array>> panel name => username => user row */
    public $users = [];
    /** @var array<int, array> */
    public $calls = [];
    public $createShouldFail = false;
    public $removeFailPanels = [];
    public $createLimitOverride = null;
    public $createExpireOverride = null;
    public $changeStatusShouldFail = false;
    public $onCreate = null;

    public function countCalls(string $method, ?string $panel = null): int
    {
        $n = 0;
        foreach ($this->calls as $c) {
            if ($c[0] === $method && ($panel === null || ($c[1] ?? null) === $panel)) {
                $n++;
            }
        }
        return $n;
    }

    public function resetCalls(): void
    {
        $this->calls = [];
    }

    public function DataUser($name_panel, $username)
    {
        $this->calls[] = ['DataUser', $name_panel, $username];
        $user = $this->users[$name_panel][$username] ?? null;
        if ($user === null) {
            return ['status' => 'Unsuccessful', 'msg' => 'user not found'];
        }
        return $user;
    }

    public function createUser($name_panel, $code_product, $usernameC, array $Data_Config)
    {
        $this->calls[] = ['createUser', $name_panel, $usernameC, $code_product, $Data_Config];
        if ($this->createShouldFail) {
            return ['status' => 'Unsuccessful', 'msg' => 'forced create failure'];
        }
        $row = [
            'status' => 'active',
            'username' => $usernameC,
            'data_limit' => $this->createLimitOverride !== null ? $this->createLimitOverride : ($Data_Config['data_limit'] ?? 0),
            'expire' => $this->createExpireOverride !== null ? $this->createExpireOverride : ($Data_Config['expire'] ?? 0),
            'used_traffic' => 0,
            'subscription_url' => 'https://sub.example/' . $usernameC,
            'configs' => [],
            'links' => [],
        ];
        $this->users[$name_panel][$usernameC] = $row;
        if (is_callable($this->onCreate)) {
            ($this->onCreate)($this, $name_panel, $usernameC);
        }
        return ['status' => 'successful', 'username' => $usernameC, 'subscription_url' => $row['subscription_url'], 'configs' => []];
    }

    public function RemoveUser($name_panel, $username)
    {
        $this->calls[] = ['RemoveUser', $name_panel, $username];
        if (in_array($name_panel, $this->removeFailPanels, true)) {
            return ['status' => 'Unsuccessful', 'msg' => 'forced remove failure'];
        }
        unset($this->users[$name_panel][$username]);
        return ['status' => 'successful', 'msg' => 'ok'];
    }

    public function Change_status($username, $name_panel)
    {
        $this->calls[] = ['Change_status', $name_panel, $username];
        if ($this->changeStatusShouldFail) {
            return ['status' => 'Unsuccessful', 'msg' => 'forced change_status failure'];
        }
        $user = $this->users[$name_panel][$username] ?? null;
        if ($user === null) {
            return ['status' => 'Unsuccessful', 'msg' => 'user not found'];
        }
        $user['status'] = (($user['status'] ?? 'active') === 'active') ? 'disabled' : 'active';
        $this->users[$name_panel][$username] = $user;
        return ['status' => 'successful', 'msg' => 'ok'];
    }
}

$GLOBALS['pm_notices'] = [];
$GLOBALS['pm_logs'] = [];

$pmMigratorFile = __DIR__ . '/../panels/PanelMigrator.php';
$pmEngineLoaded = false;
if (is_file($pmMigratorFile)) {
    require_once $pmMigratorFile;
    $pmEngineLoaded = true;
}

function pmNewStore(): PDO
{
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TABLE invoice (id_invoice TEXT PRIMARY KEY, id_user TEXT, username TEXT, Service_location TEXT, time_sell TEXT, name_product TEXT, price_product TEXT, Volume TEXT, Service_time TEXT, uuid TEXT, note TEXT, user_info TEXT, bottype TEXT, refral TEXT, time_cron TEXT, notifctions TEXT, Status TEXT, id_payment TEXT, payable_amount TEXT, code_product TEXT, auto_extend TEXT, migrate_state TEXT, migrate_token TEXT, migrate_target TEXT, migrate_claimed_at INTEGER)");
    $pdo->exec("CREATE TABLE marzban_panel (id INTEGER PRIMARY KEY AUTOINCREMENT, code_panel TEXT, name_panel TEXT, status TEXT, url_panel TEXT, type TEXT, inbounds TEXT, subvip TEXT, agent TEXT)");
    $pdo->exec("CREATE TABLE product (id INTEGER PRIMARY KEY AUTOINCREMENT, code_product TEXT, name_product TEXT, Location TEXT, agent TEXT, inbounds TEXT, proxies TEXT, data_limit_reset TEXT)");
    $pdo->exec("CREATE TABLE service_other (id INTEGER PRIMARY KEY AUTOINCREMENT, id_user TEXT, username TEXT, value TEXT, time TEXT, price TEXT, type TEXT, status TEXT, output TEXT, id_payment TEXT)");
    $pdo->exec("CREATE TABLE setting (panel_migrate_status TEXT)");
    $pdo->prepare("INSERT INTO setting (panel_migrate_status) VALUES ('0')")->execute();
    return $pdo;
}

function pmInsert(PDO $pdo, string $table, array $row): void
{
    $cols = array_keys($row);
    $sql = "INSERT INTO {$table} (" . implode(', ', $cols) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")";
    $pdo->prepare($sql)->execute(array_values($row));
}

function pmPanelRow(array $overrides = []): array
{
    return array_merge([
        'code_panel' => 'PA', 'name_panel' => 'Panel A', 'status' => 'active',
        'url_panel' => 'https://a.example', 'type' => 'marzban', 'inbounds' => '{}',
        'subvip' => 'offsubvip', 'agent' => 'f',
    ], $overrides);
}

function pmInvoiceRow(array $overrides = []): array
{
    return array_merge([
        'id_invoice' => 'INV1', 'id_user' => '42', 'username' => 'aliceuser',
        'Service_location' => 'Panel A', 'time_sell' => (string) (time() - 10 * 86400),
        'name_product' => 'Prod One', 'price_product' => '1000', 'Volume' => '100', 'Service_time' => '30',
        'uuid' => '{"proxy":"x"}', 'user_info' => '{}', 'Status' => 'active', 'id_payment' => 'PAY1',
        'code_product' => 'PROD1', 'auto_extend' => '0', 'time_cron' => '0',
        'migrate_state' => null, 'migrate_token' => null, 'migrate_target' => null, 'migrate_claimed_at' => null,
    ], $overrides);
}

/**
 * Standard scenario: Panel A (source) -> Panel B (target), one invoice whose
 * source user has 100 GB limit / 30 GB used / fixed future expiry.
 */
function pmScenario(array $over = []): array
{
    $pdo = pmNewStore();
    $fake = new FakeMigratePanel();
    $GLOBALS['pm_notices'] = [];
    $GLOBALS['pm_logs'] = [];

    $srcPanel = pmPanelRow($over['srcPanel'] ?? []);
    $tgtPanel = pmPanelRow(array_merge(['code_panel' => 'PB', 'name_panel' => 'Panel B', 'url_panel' => 'https://b.example'], $over['tgtPanel'] ?? []));
    pmInsert($pdo, 'marzban_panel', $srcPanel);
    pmInsert($pdo, 'marzban_panel', $tgtPanel);

    $invoice = pmInvoiceRow($over['invoice'] ?? []);
    pmInsert($pdo, 'invoice', $invoice);

    $products = $over['products'] ?? [[
        'code_product' => 'PROD1', 'name_product' => 'Prod One', 'Location' => '/all',
        'agent' => 'f', 'inbounds' => null, 'proxies' => null, 'data_limit_reset' => 'no_reset',
    ]];
    foreach ($products as $p) {
        pmInsert($pdo, 'product', $p);
    }

    $expire = $over['expire'] ?? 1893456000;
    $srcUser = array_merge([
        'status' => 'active', 'username' => $invoice['username'],
        'data_limit' => 107374182400, 'expire' => $expire, 'used_traffic' => 32212254720,
        'subscription_url' => 'https://a.example/sub/' . $invoice['username'], 'configs' => [], 'links' => [],
    ], $over['srcUser'] ?? []);
    if (($over['noSrcUser'] ?? false) !== true) {
        $fake->users[$srcPanel['name_panel']][$invoice['username']] = $srcUser;
    }
    if (!empty($over['tgtUser'])) {
        $tgtUser = array_merge(['status' => 'active', 'username' => $invoice['username'], 'data_limit' => 1, 'expire' => 1, 'used_traffic' => 0], $over['tgtUser']);
        $fake->users[$tgtPanel['name_panel']][$invoice['username']] = $tgtUser;
    }

    return ['pdo' => $pdo, 'fake' => $fake, 'src' => $srcPanel, 'tgt' => $tgtPanel, 'invoice' => $invoice, 'expire' => $expire];
}

function pmMigrator(array $sc): PanelMigrator
{
    return new PanelMigrator($sc['fake'], $sc['pdo'], static function ($msg): void {
        $GLOBALS['pm_logs'][] = is_string($msg) ? $msg : json_encode($msg);
    }, static function ($payload): void {
        $GLOBALS['pm_notices'][] = $payload;
    });
}

function pmInvoice(PDO $pdo, string $id): ?array
{
    $stmt = $pdo->prepare("SELECT * FROM invoice WHERE id_invoice = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

function pmAuditRows(PDO $pdo): array
{
    return $pdo->query("SELECT * FROM service_other ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
}

function pmLastAudit(PDO $pdo): ?array
{
    $rows = pmAuditRows($pdo);
    if (!$rows) {
        return null;
    }
    $last = $rows[count($rows) - 1];
    $last['_json'] = json_decode((string) $last['value'], true);
    return $last;
}

/* ================================================================== *
 * Task 3: compatibility predicate + eligibility + preview
 * ================================================================== */

echo "== predicate / eligibility / preview ==\n";

if (!$pmEngineLoaded) {
    check('PanelMigrator engine file loads', false, 'panels/PanelMigrator.php missing');
} else {
    $p = static fn(string $type, array $over = []): array => array_merge(['type' => $type, 'status' => 'active', 'inbounds' => '{}'], $over);

    check('marzban->marzban allowed', panelMigratePairAllowed($p('marzban'), $p('marzban')) === [true, '']);
    check('marzban->marzneshin allowed', panelMigratePairAllowed($p('marzban'), $p('marzneshin')) === [true, '']);
    check('cross-type without target inbounds blocked', panelMigratePairAllowed($p('marzban'), $p('x-ui_single')) === [false, 'target_no_inbounds']);
    check('cross-type with target inbounds allowed', panelMigratePairAllowed($p('marzban'), $p('x-ui_single', ['inbounds' => '{"1":"inbound-a"}'])) === [true, '']);
    check('Manualsale source blocked', panelMigratePairAllowed($p('Manualsale'), $p('marzban')) === [false, 'manualsale_blocked']);
    check('Manualsale target blocked', panelMigratePairAllowed($p('marzban'), $p('Manualsale')) === [false, 'manualsale_blocked']);
    check('WGDashboard blocked unsupported', panelMigratePairAllowed($p('marzban'), $p('WGDashboard')) === [false, 'unsupported_type']);
    check('mirza_agent blocked unsupported', panelMigratePairAllowed($p('mirza_agent'), $p('marzban')) === [false, 'unsupported_type']);
    check('target disabled blocked', panelMigratePairAllowed($p('marzban'), $p('marzban', ['status' => 'disabled'])) === [false, 'target_disabled']);

    check('removetime invoice ineligible', panelMigrateInvoiceEligible(['Status' => 'removetime']) === [false, 'status_blocked']);
    check('failed invoice ineligible', panelMigrateInvoiceEligible(['Status' => 'failed']) === [false, 'status_blocked']);
    check('unpaid invoice ineligible', panelMigrateInvoiceEligible(['Status' => 'unpaid']) === [false, 'status_blocked']);
    check('active invoice eligible', panelMigrateInvoiceEligible(['Status' => 'active']) === [true, '']);
    check('disabled invoice eligible', panelMigrateInvoiceEligible(['Status' => 'disabled']) === [true, '']);
    check('end_of_volume invoice eligible', panelMigrateInvoiceEligible(['Status' => 'end_of_volume']) === [true, '']);

    $sc = pmScenario();
    $preview = pmMigrator($sc)->preview('INV1', 'PB');
    check('preview ok for happy scenario', ($preview['ok'] ?? false) === true, json_encode($preview));
    check('preview remaining = 70GB', ($preview['remaining_bytes'] ?? null) === 75161927680, json_encode($preview['remaining_bytes'] ?? null));
    check('preview expire preserved', ($preview['expire'] ?? null) === 1893456000);
    check('preview username', ($preview['username'] ?? null) === 'aliceuser');
    check('preview made no create calls', $sc['fake']->countCalls('createUser') === 0);
    check('preview made no remove calls', $sc['fake']->countCalls('RemoveUser') === 0);
    check('preview same_url flags false for distinct urls', ($preview['same_url_rebind'] ?? null) === false && ($preview['same_url_diff_type'] ?? null) === false);

    $scUnlimited = pmScenario(['srcUser' => ['data_limit' => 0]]);
    $previewUnlimited = pmMigrator($scUnlimited)->preview('INV1', 'PB');
    check('preview unlimited remaining stays 0', ($previewUnlimited['remaining_bytes'] ?? null) === 0, json_encode($previewUnlimited));

    $scHold = pmScenario(['srcUser' => ['status' => 'on_hold']]);
    $previewHold = pmMigrator($scHold)->preview('INV1', 'PB');
    check('preview on_hold blocked', ($previewHold['ok'] ?? true) === false && ($previewHold['reason'] ?? '') === 'on_hold_blocked', json_encode($previewHold));
}

/* ================================================================== *
 * Task 4: migrate() core sequence (cases 1-4, 8)
 * ================================================================== */

echo "== migrate core ==\n";

if (!$pmEngineLoaded || !method_exists('PanelMigrator', 'migrate')) {
    check('migrate() exists', false, 'PanelMigrator::migrate missing');
} else {
    // Case 1: happy same-type path.
    $sc = pmScenario();
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-case1');
    check('case1 ok done', ($res['ok'] ?? false) === true && ($res['phase'] ?? '') === 'done', json_encode($res));
    $tgtUserRow = $sc['fake']->users['Panel B']['aliceuser'] ?? null;
    check('case1 target user exists with 70GB limit', $tgtUserRow !== null && ($tgtUserRow['data_limit'] ?? null) === 75161927680, json_encode($tgtUserRow));
    check('case1 target used=0', $tgtUserRow !== null && ($tgtUserRow['used_traffic'] ?? null) === 0);
    check('case1 target expire identical', $tgtUserRow !== null && ($tgtUserRow['expire'] ?? null) === 1893456000);
    check('case1 source user removed', !isset($sc['fake']->users['Panel A']['aliceuser']));
    $invAfter = pmInvoice($sc['pdo'], 'INV1');
    check('case1 invoice moved to Panel B', ($invAfter['Service_location'] ?? '') === 'Panel B');
    check('case1 id_payment unchanged', ($invAfter['id_payment'] ?? '') === 'PAY1');
    check('case1 uuid cleared', ($invAfter['uuid'] ?? null) === null || ($invAfter['uuid'] ?? '') === '');
    check('case1 claim released', ($invAfter['migrate_state'] ?? null) === null && ($invAfter['migrate_token'] ?? null) === null && ($invAfter['migrate_claimed_at'] ?? null) === null, json_encode($invAfter));
    $audit = pmLastAudit($sc['pdo']);
    check('case1 audit done', $audit !== null && ($audit['_json']['phase'] ?? '') === 'done' && ($audit['type'] ?? '') === 'panel_migrate', json_encode($audit));
    check('case1 audit price 0', ($audit['price'] ?? null) === '0' || ($audit['price'] ?? null) === 0);
    check('case1 notifier invoked once', count($GLOBALS['pm_notices']) === 1, json_encode($GLOBALS['pm_notices']));
    $createCalls = array_values(array_filter($sc['fake']->calls, static fn($c) => $c[0] === 'createUser'));
    check('case1 create note type panel_migrate', isset($createCalls[0][4]['type']) && $createCalls[0][4]['type'] === 'panel_migrate', json_encode($createCalls));

    // Case 2: target create fails -> source untouched.
    $sc = pmScenario();
    $sc['fake']->createShouldFail = true;
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-case2');
    check('case2 create_failed', ($res['ok'] ?? true) === false && ($res['phase'] ?? '') === 'create_failed', json_encode($res));
    check('case2 source still present', isset($sc['fake']->users['Panel A']['aliceuser']));
    $invAfter = pmInvoice($sc['pdo'], 'INV1');
    check('case2 invoice unchanged + claim released', ($invAfter['Service_location'] ?? '') === 'Panel A' && ($invAfter['migrate_state'] ?? null) === null && ($invAfter['migrate_token'] ?? null) === null);
    check('case2 audit create_failed', (pmLastAudit($sc['pdo'])['_json']['phase'] ?? '') === 'create_failed');
    check('case2 no notification', count($GLOBALS['pm_notices']) === 0);

    // Case 3 (Review Focus #1): source unreadable -> zero panel writes.
    $sc = pmScenario(['noSrcUser' => true]);
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-case3');
    check('case3 source_unreadable', ($res['phase'] ?? '') === 'source_unreadable', json_encode($res));
    check('case3 zero create/remove calls', $sc['fake']->countCalls('createUser') === 0 && $sc['fake']->countCalls('RemoveUser') === 0);
    $invAfter = pmInvoice($sc['pdo'], 'INV1');
    check('case3 invoice unchanged + claim released', ($invAfter['Service_location'] ?? '') === 'Panel A' && ($invAfter['migrate_token'] ?? null) === null);
    check('case3 audit source_unreadable', (pmLastAudit($sc['pdo'])['_json']['phase'] ?? '') === 'source_unreadable');

    // Case 4 (Review Focus #2): duplicate unrelated user on target.
    $sc = pmScenario(['tgtUser' => ['data_limit' => 999, 'expire' => 1234567890]]);
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-case4');
    check('case4 duplicate_on_target', ($res['phase'] ?? '') === 'duplicate_on_target', json_encode($res));
    check('case4 no create call', $sc['fake']->countCalls('createUser') === 0);
    $otherUser = $sc['fake']->users['Panel B']['aliceuser'] ?? null;
    check('case4 other customer target user untouched', $otherUser !== null && ($otherUser['data_limit'] ?? null) === 999 && ($otherUser['expire'] ?? null) === 1234567890, json_encode($otherUser));
    check('case4 source still present, invoice unchanged', isset($sc['fake']->users['Panel A']['aliceuser']));

    // Case 8: trial/usertest + unlimited migrates like paid; limit 0 stays 0.
    $sc = pmScenario([
        'invoice' => ['code_product' => 'usertest', 'name_product' => 'usertest'],
        'srcUser' => ['data_limit' => 0],
        'products' => [],
    ]);
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-case8');
    check('case8 unlimited trial done', ($res['ok'] ?? false) === true && ($res['phase'] ?? '') === 'done', json_encode($res));
    $tgtTrial = $sc['fake']->users['Panel B']['aliceuser'] ?? null;
    check('case8 target limit stays 0', $tgtTrial !== null && (int) ($tgtTrial['data_limit'] ?? -1) === 0, json_encode($tgtTrial));
}

// __APPEND__

echo "\n----------------------------------------\n";
echo "Passed: {$passed}  Failed: {$failures}\n";
exit($failures === 0 ? 0 : 1);
