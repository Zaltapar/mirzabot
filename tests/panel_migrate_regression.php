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
    $pdo->exec("CREATE TABLE product (id INTEGER PRIMARY KEY AUTOINCREMENT, code_product TEXT, name_product TEXT, Location TEXT, agent TEXT, inbounds TEXT, proxies TEXT, data_limit_reset TEXT, status_product TEXT, one_buy_status TEXT)");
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

/* ================================================================== *
 * Task 5: migrate() hardening (cases 5, 6, 7, 10, 11, 12, 13)
 * ================================================================== */

echo "== migrate hardening ==\n";

if (!$pmEngineLoaded || !method_exists('PanelMigrator', 'migrate')) {
    check('migrate() hardening present', false, 'PanelMigrator::migrate missing');
} else {
    // Case 5: resume — target pre-created by same token, no second create.
    $sc = pmScenario(['tgtUser' => ['data_limit' => 75161927680, 'expire' => 1893456000, 'used_traffic' => 0]]);
    pmInsert($sc['pdo'], 'service_other', [
        'id_user' => '42', 'username' => 'aliceuser', 'type' => 'panel_migrate', 'time' => date('Y/m/d H:i:s'),
        'price' => '0', 'status' => '',
        'value' => json_encode(['phase' => 'started', 'token' => 'tok-case5', 'id_invoice' => 'INV1']),
        'id_payment' => 'PAY1',
    ]);
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-case5');
    check('case5 resume done with zero creates', ($res['phase'] ?? '') === 'done' && $sc['fake']->countCalls('createUser') === 0, json_encode($res) . ' creates=' . $sc['fake']->countCalls('createUser'));
    check('case5 invoice moved, source removed', (pmInvoice($sc['pdo'], 'INV1')['Service_location'] ?? '') === 'Panel B' && !isset($sc['fake']->users['Panel A']['aliceuser']));

    // Case 6 (Review Focus #3a): verify mismatch -> target cleanup once.
    $sc = pmScenario();
    $sc['fake']->createLimitOverride = 999;
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-case6');
    check('case6 verify_failed_cleaned', ($res['phase'] ?? '') === 'verify_failed_cleaned', json_encode($res));
    check('case6 target cleanup RemoveUser exactly once', $sc['fake']->countCalls('RemoveUser', 'Panel B') === 1);
    check('case6 target user gone, source intact', !isset($sc['fake']->users['Panel B']['aliceuser']) && isset($sc['fake']->users['Panel A']['aliceuser']));
    check('case6 invoice unchanged + claim released', (pmInvoice($sc['pdo'], 'INV1')['Service_location'] ?? '') === 'Panel A' && (pmInvoice($sc['pdo'], 'INV1')['migrate_token'] ?? null) === null);

    // Case 11 (Review Focus #3b): token stolen between verify and switch.
    $sc = pmScenario();
    $sc['fake']->onCreate = static function ($fake, $panelName, $username) use ($sc): void {
        $sc['pdo']->prepare("UPDATE invoice SET migrate_token = 'tok-thief' WHERE id_invoice = 'INV1'")->execute();
    };
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-case11');
    check('case11 verify_failed_cleaned on switch token loss', ($res['phase'] ?? '') === 'verify_failed_cleaned', json_encode($res));
    check('case11 our target copy cleaned exactly once', $sc['fake']->countCalls('RemoveUser', 'Panel B') === 1 && !isset($sc['fake']->users['Panel B']['aliceuser']));
    $inv11 = pmInvoice($sc['pdo'], 'INV1');
    check('case11 source still authoritative', ($inv11['Service_location'] ?? '') === 'Panel A' && isset($sc['fake']->users['Panel A']['aliceuser']));
    check('case11 thief token not cleared by our finally', ($inv11['migrate_token'] ?? '') === 'tok-thief');

    // Case 7: disabled source -> target disabled with exactly one toggle.
    $sc = pmScenario(['srcUser' => ['status' => 'disabled']]);
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-case7');
    check('case7 disabled source done', ($res['phase'] ?? '') === 'done', json_encode($res));
    check('case7 exactly one Change_status call', $sc['fake']->countCalls('Change_status') === 1);
    check('case7 target ends disabled', (($sc['fake']->users['Panel B']['aliceuser']['status'] ?? '') === 'disabled'));

    // Case 7b: toggle failure -> cleanup like verify failure.
    $sc = pmScenario(['srcUser' => ['status' => 'disabled']]);
    $sc['fake']->changeStatusShouldFail = true;
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-case7b');
    check('case7b toggle failure cleaned', ($res['phase'] ?? '') === 'verify_failed_cleaned', json_encode($res));
    check('case7b target removed once, source intact', $sc['fake']->countCalls('RemoveUser', 'Panel B') === 1 && isset($sc['fake']->users['Panel A']['aliceuser']) && !isset($sc['fake']->users['Panel B']['aliceuser']));

    // Case 7c: limited source is not force-toggled.
    $sc = pmScenario(['srcUser' => ['status' => 'limited', 'data_limit' => 107374182400, 'used_traffic' => 107374182400]]);
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-case7c');
    check('case7c limited source done without toggle', ($res['phase'] ?? '') === 'done' && $sc['fake']->countCalls('Change_status') === 0, json_encode($res) . ' toggles=' . $sc['fake']->countCalls('Change_status'));

    // Case 10 (Review Focus #5): contention + expired claim reclaim.
    $sc = pmScenario();
    $sc['pdo']->prepare("UPDATE invoice SET migrate_state = 'migrating', migrate_token = 'tok-other', migrate_claimed_at = ? WHERE id_invoice = 'INV1'")->execute([time()]);
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-case10');
    check('case10 second actor in_progress', ($res['ok'] ?? true) === false && ($res['reason'] ?? '') === 'in_progress', json_encode($res));
    check('case10 zero panel writes while claimed', $sc['fake']->countCalls('createUser') === 0 && $sc['fake']->countCalls('RemoveUser') === 0);
    check('case10 other claim untouched', (pmInvoice($sc['pdo'], 'INV1')['migrate_token'] ?? '') === 'tok-other');
    $sc['pdo']->prepare("UPDATE invoice SET migrate_claimed_at = ? WHERE id_invoice = 'INV1'")->execute([time() - 601]);
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-case10b');
    check('case10 expired claim reclaimable', ($res['phase'] ?? '') === 'done', json_encode($res));

    // Case 12 (Review Focus #4): source-remove fails after switch -> no rollback.
    $sc = pmScenario();
    $sc['fake']->removeFailPanels = ['Panel A'];
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-case12');
    check('case12 done_source_orphan ok', ($res['ok'] ?? false) === true && ($res['phase'] ?? '') === 'done_source_orphan', json_encode($res));
    check('case12 invoice stays on target', (pmInvoice($sc['pdo'], 'INV1')['Service_location'] ?? '') === 'Panel B');
    check('case12 target live, source orphan remains only on old panel', isset($sc['fake']->users['Panel B']['aliceuser']));
    check('case12 audit done_source_orphan', (pmLastAudit($sc['pdo'])['_json']['phase'] ?? '') === 'done_source_orphan');

    // Case 13: same URL + same type -> rebind only.
    $sc = pmScenario([
        'tgtPanel' => ['url_panel' => 'https://a.example'],
        'tgtUser' => ['data_limit' => 107374182400, 'expire' => 1893456000, 'used_traffic' => 32212254720],
    ]);
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-case13');
    check('case13 rebind done', ($res['phase'] ?? '') === 'done', json_encode($res));
    check('case13 zero create/remove calls', $sc['fake']->countCalls('createUser') === 0 && $sc['fake']->countCalls('RemoveUser') === 0, json_encode($sc['fake']->calls));
    check('case13 invoice switched to target row', (pmInvoice($sc['pdo'], 'INV1')['Service_location'] ?? '') === 'Panel B');

    // Same URL, different type: blocked without explicit confirmation.
    $sc = pmScenario([
        'tgtPanel' => ['url_panel' => 'https://a.example', 'type' => 'x-ui_single', 'inbounds' => '{"1":"inbound-a"}'],
    ]);
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-case13b');
    check('same-url diff-type blocked without confirm', ($res['ok'] ?? true) === false && ($res['reason'] ?? '') === 'same_server_requires_confirm', json_encode($res));
    check('same-url diff-type blocked with zero writes', $sc['fake']->countCalls('createUser') === 0 && $sc['fake']->countCalls('RemoveUser') === 0);

    // Same URL, different type, confirmed: remove-first order.
    $sc = pmScenario([
        'tgtPanel' => ['url_panel' => 'https://a.example', 'type' => 'x-ui_single', 'inbounds' => '{"1":"inbound-a"}'],
    ]);
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-case13c', ['same_server_confirmed' => true]);
    check('same-url diff-type confirmed done', ($res['phase'] ?? '') === 'done', json_encode($res));
    $removeIdx = null;
    $createIdx = null;
    foreach ($sc['fake']->calls as $i => $c) {
        if ($c[0] === 'RemoveUser' && ($c[1] ?? '') === 'Panel A' && $removeIdx === null) {
            $removeIdx = $i;
        }
        if ($c[0] === 'createUser' && $createIdx === null) {
            $createIdx = $i;
        }
    }
    check('same-url diff-type removes source before create', $removeIdx !== null && $createIdx !== null && $removeIdx < $createIdx, json_encode($sc['fake']->calls));
}

/* ================================================================== *
 * Task 6: cron guards (case 14)
 * ================================================================== */

echo "== cron guards ==\n";

$autoextendSrc = src('cronbot/autoextend.php');
$cleanupSrc = src('cronbot/cleanup_unused.php');
check('autoextend selection skips claimed invoices', strpos($autoextendSrc, 'migrate_state IS NULL') !== false);
$autoProcessPos = strpos($autoextendSrc, 'function autoExtendProcess');
$autoProcessSegment = $autoProcessPos === false ? '' : substr($autoextendSrc, $autoProcessPos, 2500);
check('autoExtendProcess re-reads migrate_state guard', strpos($autoProcessSegment, 'migrate_state') !== false);
check('cleanup candidate query skips claimed invoices', strpos($cleanupSrc, "COALESCE(migrate_state") !== false || strpos($cleanupSrc, 'migrate_state IS NULL') !== false);
$siblingPos = strpos($cleanupSrc, 'function cleanupUnusedLiveSiblingCount');
$siblingSegment = $siblingPos === false ? '' : substr($cleanupSrc, $siblingPos, 1500);
check('cleanup sibling check treats claimed rows as live', strpos($siblingSegment, 'migrate_state IS NOT NULL') !== false);

// Behavioral: a claimed invoice returns from autoExtendProcess with no DataUser call.
$GLOBALS['pm_cron_fresh_invoice'] = null;
$GLOBALS['pm_cron_panel'] = pmPanelRow();
if (!function_exists('select')) {
    function select($table, $field, $whereField = null, $whereValue = null, $type = 'select', $options = [])
    {
        if ($table === 'invoice') {
            return $GLOBALS['pm_cron_fresh_invoice'] ?? false;
        }
        if ($table === 'marzban_panel') {
            return $GLOBALS['pm_cron_panel'] ?? false;
        }
        if ($table === 'user') {
            return ['id' => 7, 'Balance' => 1000000, 'agent' => 'f', 'lang' => 'fa'];
        }
        if ($table === 'setting') {
            return ['daywarn' => '2', 'Channel_Report' => '@report'];
        }
        return false;
    }
}
if (!function_exists('update')) {
    function update($table, $field, $newValue, $whereField = null, $whereValue = null)
    {
        return true;
    }
}
if (!function_exists('sendmessage')) {
    function sendmessage($chat_id, $text, $keyboard = null, $parse_mode = null, $bot_token = null)
    {
        return true;
    }
}
if (!function_exists('telegram')) {
    function telegram($method, $datas = [], $token = null)
    {
        return true;
    }
}
if (!function_exists('languagechange')) {
    function languagechange($dir = null, $lang = 'fa')
    {
        return ['users' => ['extend' => [], 'customSellVolume' => ['title' => 'Custom']], 'textbot' => []];
    }
}
if (!function_exists('bustPanelDataCache')) {
    function bustPanelDataCache($panelName, $username)
    {
    }
}
if (!function_exists('clearSelectCache')) {
    function clearSelectCache($table = null)
    {
    }
}
if (!function_exists('applyGlobalSale')) {
    function applyGlobalSale($price)
    {
        return (float) $price;
    }
}
if (!function_exists('deductBalance')) {
    function deductBalance($user, $price)
    {
        return true;
    }
}
if (!function_exists('addBalance')) {
    function addBalance($id, $price)
    {
        return true;
    }
}
if (!function_exists('extendMethodKey')) {
    function extendMethodKey($value, $default = 'resetVolumeTime')
    {
        return $value;
    }
}

if (!defined('AUTOEXTEND_TEST_MODE')) {
    define('AUTOEXTEND_TEST_MODE', true);
}
if (!defined('CLEANUP_UNUSED_TEST_MODE')) {
    define('CLEANUP_UNUSED_TEST_MODE', true);
}
require_once __DIR__ . '/../cronbot/autoextend.php';
require_once __DIR__ . '/../cronbot/cleanup_unused.php';

if (function_exists('autoExtendProcess')) {
    $GLOBALS['pdo'] = pmNewStore();
    $claimCheckInvoice = pmInvoiceRow(['auto_extend' => '1']);
    $GLOBALS['pm_cron_fresh_invoice'] = array_merge($claimCheckInvoice, ['migrate_state' => 'migrating', 'migrate_token' => 'tok-x']);
    $fakeCronPanel = new FakeMigratePanel();
    $fakeCronPanel->users['Panel A']['aliceuser'] = ['status' => 'active', 'username' => 'aliceuser', 'data_limit' => 100, 'expire' => time() + 100, 'used_traffic' => 99];
    autoExtendProcess($claimCheckInvoice, $fakeCronPanel, 0, time(), 3 * 86400);
    check('case14 claimed invoice: autoExtendProcess makes no DataUser call', $fakeCronPanel->countCalls('DataUser') === 0, json_encode($fakeCronPanel->calls));
} else {
    check('case14 autoExtendProcess available', false);
}

if (function_exists('cleanupUnusedLiveSiblingCount')) {
    $sibPdo = pmNewStore();
    pmInsert($sibPdo, 'invoice', pmInvoiceRow([
        'id_invoice' => 'INV-DISABLED', 'username' => 'shareduser', 'Service_location' => 'Panel A',
        'Status' => 'disabled', 'migrate_state' => 'migrating', 'migrate_token' => 'tok-sib',
    ]));
    $sibCount = cleanupUnusedLiveSiblingCount($sibPdo, 'shareduser', 'Panel A', 'INV-OTHER');
    check('case14 claimed disabled sibling counts as live', $sibCount === 1, 'count=' . var_export($sibCount, true));
} else {
    check('case14 cleanupUnusedLiveSiblingCount available', false);
}

/* ================================================================== *
 * Task 7: web UI single mode + settings toggle + nav/links/labels
 * ================================================================== */

echo "== web UI wiring ==\n";

$panelMigratePage = src('panel/panel_migrate.php');
check('panel_migrate.php page exists', $panelMigratePage !== '');
check('panel_migrate.php includes panel config', strpos($panelMigratePage, "inc/config.php") !== false);
check('panel_migrate.php requires administrator auth', strpos($panelMigratePage, 'require_auth()') !== false);
check('panel_migrate.php checks CSRF on POST', strpos($panelMigratePage, 'csrf_check_post()') !== false);
check('panel_migrate.php reads panel_migrate_status server-side', strpos($panelMigratePage, 'panel_migrate_status') !== false);
check('panel_migrate.php shows disabled notice when toggle off', strpos($panelMigratePage, 'panelMigrateDisabled') !== false);
$togglePos = strpos($panelMigratePage, 'panel_migrate_status');
$migrateCallPos = strpos($panelMigratePage, '->migrate(');
$previewCallPos = strpos($panelMigratePage, '->preview(');
check('toggle check precedes engine calls in page', $togglePos !== false && $migrateCallPos !== false && $togglePos < $migrateCallPos && $previewCallPos !== false && $togglePos < $previewCallPos);
check('panel_migrate.php goes through PanelMigrator', strpos($panelMigratePage, 'PanelMigrator') !== false && strpos($panelMigratePage, 'new ManagePanel') !== false);
check('nav links panel_migrate.php', strpos(src('panel/inc/layout_head.php'), 'panel_migrate.php') !== false);
check('invoice list links to panel_migrate.php?id_invoice=', strpos(src('panel/invoice.php'), 'panel_migrate.php?id_invoice=') !== false);
check('service.php typeMap has panel_migrate label', strpos(src('panel/service.php'), "'panel_migrate'") !== false);
$settingsSrc7 = src('panel/settings.php');
check('settings has save_panel_migrate handler', strpos($settingsSrc7, 'save_panel_migrate') !== false);
check('settings handler writes panel_migrate_status via UPDATE setting', strpos($settingsSrc7, 'UPDATE setting SET panel_migrate_status = ?') !== false);
check('settings panel_migrate handler verifies CSRF', strpos(substr($settingsSrc7, (int) strpos($settingsSrc7, 'save_panel_migrate'), 1200), 'csrf_check_post()') !== false);

/* ================================================================== *
 * Task 8: bulk rescue mode (case 15) + final static layer
 * ================================================================== */

echo "== bulk dry-run / rebuild / batches ==\n";

if (!$pmEngineLoaded || !method_exists('PanelMigrator', 'bulkDryRun')) {
    check('bulkDryRun() exists', false, 'PanelMigrator::bulkDryRun missing');
} else {
    // Mixed store: eligible, blocked-status, source-unreachable, duplicate.
    $pdo = pmNewStore();
    $fake = new FakeMigratePanel();
    $GLOBALS['pm_notices'] = [];
    $GLOBALS['pm_logs'] = [];
    pmInsert($pdo, 'marzban_panel', pmPanelRow());
    pmInsert($pdo, 'marzban_panel', pmPanelRow(['code_panel' => 'PB', 'name_panel' => 'Panel B', 'url_panel' => 'https://b.example']));
    pmInsert($pdo, 'product', ['code_product' => 'PROD1', 'name_product' => 'Prod One', 'Location' => '/all', 'agent' => 'f', 'inbounds' => null, 'data_limit_reset' => 'no_reset']);
    $seedBulkInvoice = static function (string $id, string $username, array $over = []) use ($pdo): void {
        pmInsert($pdo, 'invoice', pmInvoiceRow(array_merge(['id_invoice' => $id, 'username' => $username], $over)));
    };
    $seedBulkInvoice('INV-A', 'useralpha');
    $seedBulkInvoice('INV-B', 'userbravo', ['Status' => 'removetime']);
    $seedBulkInvoice('INV-C', 'usercharlie');
    $seedBulkInvoice('INV-D', 'userdelta');
    $fake->users['Panel A']['useralpha'] = ['status' => 'active', 'username' => 'useralpha', 'data_limit' => 107374182400, 'expire' => 1893456000, 'used_traffic' => 0];
    $fake->users['Panel A']['userbravo'] = ['status' => 'active', 'username' => 'userbravo', 'data_limit' => 107374182400, 'expire' => 1893456000, 'used_traffic' => 0];
    // INV-C deliberately has no source user (dead source for that service).
    $fake->users['Panel A']['userdelta'] = ['status' => 'active', 'username' => 'userdelta', 'data_limit' => 107374182400, 'expire' => 1893456000, 'used_traffic' => 0];
    $fake->users['Panel B']['userdelta'] = ['status' => 'active', 'username' => 'userdelta', 'data_limit' => 5, 'expire' => 5, 'used_traffic' => 0];
    $bulkSc = ['pdo' => $pdo, 'fake' => $fake];

    $fake->resetCalls();
    $dry = pmMigrator($bulkSc)->bulkDryRun('PA', 'PB', false);
    check('case15 dry counts exact', ($dry['eligible'] ?? null) === 1 && ($dry['blocked_status'] ?? null) === 1 && ($dry['source_unreachable'] ?? null) === 1 && ($dry['duplicate_on_target'] ?? null) === 1 && ($dry['blocked_incompatible'] ?? null) === 0, json_encode($dry));
    check('case15 dry-run zero create/remove calls', $fake->countCalls('createUser') === 0 && $fake->countCalls('RemoveUser') === 0);
    check('case15 dry-run items carry reasons', count($dry['items'] ?? []) === 4);

    $dryRebuild = pmMigrator($bulkSc)->bulkDryRun('PA', 'PB', true);
    check('case15 rebuild dry-run counts dead source eligible', ($dryRebuild['eligible'] ?? null) === 2 && ($dryRebuild['source_unreachable'] ?? null) === 0, json_encode($dryRebuild));
    $rebuildItem = null;
    foreach (($dryRebuild['items'] ?? []) as $item) {
        if (($item['id_invoice'] ?? '') === 'INV-C') {
            $rebuildItem = $item;
        }
    }
    check('case15 rebuild item listed eligible-for-rebuild', $rebuildItem !== null && ($rebuildItem['reason'] ?? '') === 'rebuild_from_invoice', json_encode($rebuildItem));

    // Rebuild migrate: audit carries rebuilt_from_invoice + null used + batch.
    $res = pmMigrator($bulkSc)->migrate('INV-C', 'PB', 'admin1', 'tok-rebuild', ['rebuild_from_invoice' => true, 'batch_id' => 'batch-1']);
    check('rebuild migrate done', ($res['phase'] ?? '') === 'done', json_encode($res));
    $rebuiltUser = $fake->users['Panel B']['usercharlie'] ?? null;
    check('rebuild limit from invoice Volume GB', $rebuiltUser !== null && ($rebuiltUser['data_limit'] ?? null) === 107374182400, json_encode($rebuiltUser));
    $rebuildAudit = pmLastAudit($pdo);
    check('rebuild audit flags', ($rebuildAudit['_json']['rebuilt_from_invoice'] ?? null) === true && array_key_exists('used_traffic_bytes', $rebuildAudit['_json'] ?? []) && $rebuildAudit['_json']['used_traffic_bytes'] === null && ($rebuildAudit['_json']['batch'] ?? '') === 'batch-1' && ($rebuildAudit['_json']['batch_mode'] ?? null) === true, json_encode($rebuildAudit));

    // Batch isolation: a failed item never stops the next item.
    $fake->createShouldFail = true;
    $resFail = pmMigrator($bulkSc)->migrate('INV-A', 'PB', 'admin1', 'tok-iso1', ['batch_id' => 'batch-1']);
    $fake->createShouldFail = false;
    $resOk = pmMigrator($bulkSc)->migrate('INV-A', 'PB', 'admin1', 'tok-iso2', ['batch_id' => 'batch-1']);
    check('batch isolation: first create_failed, retry done', ($resFail['phase'] ?? '') === 'create_failed' && ($resOk['phase'] ?? '') === 'done', json_encode([$resFail, $resOk]));
}

$engineSrcFinal = src('panels/PanelMigrator.php');
check('engine has no direct adduser( calls', strpos($engineSrcFinal, 'adduser(') === false);
check('engine has no direct addClient( calls', strpos($engineSrcFinal, 'addClient(') === false);
check('panel page wires bulkDryRun', strpos(src('panel/panel_migrate.php'), 'bulkDryRun') !== false);
check('panel page has bulk mode', strpos(src('panel/panel_migrate.php'), 'mode=bulk') !== false);

/* ================================================================== *
 * Post-review fixes (Gemini findings 1-4)
 * ================================================================== */

echo "== post-review fixes ==\n";

if (!$pmEngineLoaded || !method_exists('PanelMigrator', 'migrate')) {
    check('post-review fixes present', false, 'migrate missing');
} else {
    // F1: unlimited-time rebuild (Service_time 0) must stay expire=0, not now.
    $sc = pmScenario([
        'noSrcUser' => true,
        'invoice' => ['Service_time' => '0', 'Volume' => '10'],
    ]);
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-f1', ['rebuild_from_invoice' => true]);
    $f1User = $sc['fake']->users['Panel B']['aliceuser'] ?? null;
    check('F1 unlimited-time rebuild keeps expire 0', ($res['phase'] ?? '') === 'done' && $f1User !== null && (int) ($f1User['expire'] ?? -1) === 0, json_encode([$res, $f1User]));

    // F2: exhausted finite plan must stay finite (1 byte), never unlimited 0.
    $sc = pmScenario(['srcUser' => ['status' => 'limited', 'data_limit' => 107374182400, 'used_traffic' => 107374182400]]);
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-f2');
    $f2User = $sc['fake']->users['Panel B']['aliceuser'] ?? null;
    check('F2 exhausted finite plan stays finite', ($res['phase'] ?? '') === 'done' && $f2User !== null && (int) ($f2User['data_limit'] ?? -1) === 1, json_encode([$res, $f2User]));

    // F3: trailing slash difference still counts as same URL (rebind-only).
    $sc = pmScenario([
        'tgtPanel' => ['url_panel' => 'https://a.example/'],
        'tgtUser' => ['data_limit' => 107374182400, 'expire' => 1893456000, 'used_traffic' => 32212254720],
    ]);
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-f3');
    check('F3 trailing-slash same URL rebinds', ($res['phase'] ?? '') === 'done' && $sc['fake']->countCalls('createUser') === 0 && $sc['fake']->countCalls('RemoveUser') === 0, json_encode($res));

    // F4: confirmed same-server failure after source removal flags recovery.
    $sc = pmScenario([
        'tgtPanel' => ['url_panel' => 'https://a.example', 'type' => 'x-ui_single', 'inbounds' => '{"1":"inbound-a"}'],
    ]);
    $sc['fake']->createShouldFail = true;
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-f4', ['same_server_confirmed' => true]);
    check('F4 failure after source removal is flagged', ($res['phase'] ?? '') === 'create_failed' && ($res['source_removed'] ?? null) === true, json_encode($res));

    // F2b: unlimited (limit 0) still stays 0 (no clamp regression).
    $sc = pmScenario(['srcUser' => ['data_limit' => 0, 'used_traffic' => 12345]]);
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-f2b');
    $f2bUser = $sc['fake']->users['Panel B']['aliceuser'] ?? null;
    check('F2b unlimited stays 0', ($res['phase'] ?? '') === 'done' && $f2bUser !== null && (int) ($f2bUser['data_limit'] ?? -1) === 0, json_encode([$res, $f2bUser]));
}

foreach (['fa', 'en', 'ru', 'zh'] as $langCode) {
    check("{$langCode} has panelMigrateSourceRemovedWarning key", strpos(src("lang/{$langCode}.php"), "'panelMigrateSourceRemovedWarning' =>") !== false);
}
check('page surfaces source-removed recovery warning', strpos(src('panel/panel_migrate.php'), 'panelMigrateSourceRemovedWarning') !== false);

// __APPEND__

echo "\n----------------------------------------\n";
echo "Passed: {$passed}  Failed: {$failures}\n";
exit($failures === 0 ? 0 : 1);
