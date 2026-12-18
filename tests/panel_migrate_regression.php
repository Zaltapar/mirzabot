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

// The panel_migrate schema must stay owned by 022: no OTHER migration may
// declare the feature's columns (later migrations may merely mention
// panel_migrate in comments, e.g. to record number allocation).
$migrationFiles = glob($repoRoot . '/db/migrations/*.php') ?: [];
$pmMigrationOwners = [];
foreach ($migrationFiles as $f) {
    $content = (string) @file_get_contents($f);
    if (strpos($content, "\$run('invoice.migrate_state'") !== false || strpos($content, "\$run('setting.panel_migrate_status'") !== false) {
        $pmMigrationOwners[] = basename($f);
    }
}
check('panel_migrate schema is owned by migration 022 only', $pmMigrationOwners === ['022_panel_migrate.php'], 'owners: ' . implode(',', $pmMigrationOwners));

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
    'panelMigrateSourceRemovedWarning', 'panelMigrateRetryRebuildNote',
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
    // I-6: hook fired inside DataUser so a test can reclaim the claim while a
    // driver call is "in flight".
    public $onDataUser = null;
    // R4: when true, RemoveUser on a missing user fails with "user not found"
    // (like a real panel) instead of the default unconditional success.
    public $removeStrict = false;
    // R1: usleep() at the start of every DataUser call, to space out the
    // keep-alive claim touches so they are observable mid-flight.
    public $sleepMicroseconds = 0;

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
        if ($this->sleepMicroseconds > 0) {
            usleep($this->sleepMicroseconds);
        }
        if (is_callable($this->onDataUser)) {
            ($this->onDataUser)($this, $name_panel, $username);
        }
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
        if ($this->removeStrict && !isset($this->users[$name_panel][$username])) {
            return ['status' => 'Unsuccessful', 'msg' => 'user not found'];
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
    $pdo->exec("CREATE TABLE invoice (id_invoice TEXT PRIMARY KEY, id_user TEXT, username TEXT, Service_location TEXT, time_sell TEXT, name_product TEXT, price_product TEXT, Volume TEXT, Service_time TEXT, uuid TEXT, note TEXT, user_info TEXT, bottype TEXT, refral TEXT, time_cron TEXT, notifctions TEXT, Status TEXT, id_payment TEXT, payable_amount TEXT, code_product TEXT, auto_extend TEXT, auto_extend_tech_started_at INTEGER DEFAULT 0, auto_extend_next_retry_at INTEGER DEFAULT 0, migrate_state TEXT, migrate_token TEXT, migrate_target TEXT, migrate_claimed_at INTEGER)");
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
        'auto_extend_tech_started_at' => 0, 'auto_extend_next_retry_at' => 0,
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
    // With the claim re-check after every driver call, the loss is detected
    // immediately: the migration aborts before the switch and does NOT
    // delete the target copy, because the new claim owner may already be
    // working on the same username - removing panel state we can no longer
    // prove is ours is worse than a visible, admin-removable orphan (the
    // next attempt reports duplicate_on_target instead of destroying data).
    $sc = pmScenario();
    $sc['fake']->onCreate = static function ($fake, $panelName, $username) use ($sc): void {
        $sc['pdo']->prepare("UPDATE invoice SET migrate_token = 'tok-thief' WHERE id_invoice = 'INV1'")->execute();
    };
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-case11');
    check('case11 claim_lost aborts before the switch', ($res['phase'] ?? '') === 'blocked_ineligible' && ($res['reason'] ?? '') === 'claim_lost', json_encode($res));
    check('case11 target copy NOT deleted under a lost claim (no unowned panel writes)', $sc['fake']->countCalls('RemoveUser', 'Panel B') === 0);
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
$engineSrcTtl = src('panels/PanelMigrator.php');
check('engine defines shared CLAIM_TTL = 600', strpos($engineSrcTtl, 'public const CLAIM_TTL = 600;') !== false);
check('engine defines claimIsActive fresh-claim predicate', strpos($engineSrcTtl, 'public static function claimIsActive(') !== false);
check('engine claim UPDATE reclaims stale/legacy claims (portable predicate)', strpos($engineSrcTtl, 'migrate_state IS NULL OR migrate_claimed_at IS NULL OR migrate_claimed_at < ?') !== false && strpos($engineSrcTtl, 'now - self::CLAIM_TTL') !== false);
check('engine keep-alive touchClaim exists', strpos($engineSrcTtl, 'private function touchClaim(') !== false);
check('engine caps the driver HTTP timeout below CLAIM_TTL', strpos($engineSrcTtl, 'public const DRIVER_TIMEOUT_MS = 30000;') !== false);
check('driver timeout cap leaves ample headroom under the claim TTL', PanelMigrator::DRIVER_TIMEOUT_MS * 10 <= PanelMigrator::CLAIM_TTL * 1000);
check('migrate() caps and restores $request_exec_timeout', strpos($engineSrcTtl, "\$GLOBALS['request_exec_timeout'] = \$cappedTimeout;") !== false && strpos($engineSrcTtl, "\$GLOBALS['request_exec_timeout'] = \$prevRequestTimeout;") !== false);
check('post-call claim re-check aborts on a reclaimed claim', strpos($engineSrcTtl, 'private function assertClaimHeld(') !== false && strpos($engineSrcTtl, 'throw new PanelMigrateClaimLostException(') !== false && strpos($engineSrcTtl, 'class PanelMigrateClaimLostException extends RuntimeException') !== false);
check('autoextend shares the engine claim TTL', strpos($autoextendSrc, 'PanelMigrator::CLAIM_TTL') !== false && strpos($autoextendSrc, 'panels/PanelMigrator.php') !== false);
check('autoextend selection skips only FRESH claims (TTL-aware)', strpos($autoextendSrc, 'migrate_state IS NULL OR migrate_claimed_at IS NULL OR migrate_claimed_at < :stale_claim') !== false);
$autoProcessPos = strpos($autoextendSrc, 'function autoExtendProcess');
$autoProcessEnd = $autoProcessPos === false ? false : strpos($autoextendSrc, "\nfunction ", $autoProcessPos + 10);
$autoProcessSegment = $autoProcessPos === false ? '' : substr($autoextendSrc, $autoProcessPos, ($autoProcessEnd === false ? strlen($autoextendSrc) : $autoProcessEnd) - $autoProcessPos);
check('autoExtendProcess guard is TTL-aware (claimIsActive)', strpos($autoProcessSegment, 'PanelMigrator::claimIsActive') !== false);
check('autoExtendProcess takes the claim atomically + releases in finally', strpos($autoProcessSegment, 'migrate_state IS NULL OR migrate_claimed_at IS NULL OR migrate_claimed_at < ?') !== false && strpos($autoProcessSegment, 'autoExtendReleaseClaim') !== false);
check('cleanup candidate query skips only FRESH claims (TTL-aware)', strpos($cleanupSrc, 'migrate_state IS NULL OR migrate_claimed_at IS NULL OR migrate_claimed_at < :stale_claim') !== false && strpos($cleanupSrc, 'PanelMigrator::CLAIM_TTL') !== false && strpos($cleanupSrc, 'panels/PanelMigrator.php') !== false);
$siblingPos = strpos($cleanupSrc, 'function cleanupUnusedLiveSiblingCount');
$siblingSegment = $siblingPos === false ? '' : substr($cleanupSrc, $siblingPos, 1500);
check('cleanup sibling check counts only FRESH claims as live', strpos($siblingSegment, 'migrate_state IS NOT NULL AND migrate_claimed_at IS NOT NULL AND migrate_claimed_at >= ?') !== false);
check('cleanup revalidate is TTL-aware (claimIsActive)', strpos($cleanupSrc, 'PanelMigrator::claimIsActive($fresh, time())') !== false);
check('cleanup destructive step is claim-gated (atomic claim + release)', strpos($cleanupSrc, "UPDATE invoice SET migrate_state = 'migrating', migrate_token = ?, migrate_claimed_at = ?") !== false && strpos($cleanupSrc, 'cleanupUnusedReleaseClaim') !== false);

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
if (!function_exists('applyDiscountPercent')) {
    function applyDiscountPercent($price, $percent)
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
    // A FRESH claim (within the shared CLAIM_TTL) still blocks auto-renew.
    $GLOBALS['pm_cron_fresh_invoice'] = array_merge($claimCheckInvoice, ['migrate_state' => 'migrating', 'migrate_token' => 'tok-x', 'migrate_claimed_at' => time()]);
    pmInsert($GLOBALS['pdo'], 'invoice', $GLOBALS['pm_cron_fresh_invoice']);
    $fakeCronPanel = new FakeMigratePanel();
    $fakeCronPanel->users['Panel A']['aliceuser'] = ['status' => 'active', 'username' => 'aliceuser', 'data_limit' => 100, 'expire' => time() + 100, 'used_traffic' => 99];
    autoExtendProcess($claimCheckInvoice, $fakeCronPanel, 0, time(), 3 * 86400);
    check('case14 fresh claim: autoExtendProcess makes no DataUser call', $fakeCronPanel->countCalls('DataUser') === 0, json_encode($fakeCronPanel->calls));
    $row14 = pmInvoice($GLOBALS['pdo'], 'INV1');
    check('case14 fresh claim left intact (skipped before claiming)', ($row14['migrate_state'] ?? null) === 'migrating' && ($row14['migrate_token'] ?? null) === 'tok-x', json_encode($row14));
} else {
    check('case14 autoExtendProcess available', false);
}

if (function_exists('cleanupUnusedLiveSiblingCount')) {
    $sibPdo = pmNewStore();
    pmInsert($sibPdo, 'invoice', pmInvoiceRow([
        'id_invoice' => 'INV-DISABLED', 'username' => 'shareduser', 'Service_location' => 'Panel A',
        'Status' => 'disabled', 'migrate_state' => 'migrating', 'migrate_token' => 'tok-sib', 'migrate_claimed_at' => time(),
    ]));
    $sibCount = cleanupUnusedLiveSiblingCount($sibPdo, 'shareduser', 'Panel A', 'INV-OTHER');
    check('case14 fresh-claim disabled sibling counts as live', $sibCount === 1, 'count=' . var_export($sibCount, true));
    // A STALE claim no longer protects the sibling (crashed worker, R1).
    $sibPdo->prepare("UPDATE invoice SET migrate_claimed_at = ? WHERE id_invoice = 'INV-DISABLED'")->execute([time() - (PanelMigrator::CLAIM_TTL + 1)]);
    $sibCountStale = cleanupUnusedLiveSiblingCount($sibPdo, 'shareduser', 'Panel A', 'INV-OTHER');
    check('case14 stale-claim sibling no longer counts as live', $sibCountStale === 0, 'count=' . var_export($sibCountStale, true));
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

// __APPEND__ removed — post-review fix tests (R1-R5) follow.

/* ================================================================== *
 * Post-review fix R1: stale-claim TTL symmetry (shared CLAIM_TTL)
 * ================================================================== */

echo "== R1 stale-claim TTL symmetry ==\n";

if ($pmEngineLoaded) {
    // R1a: a STALE claim (crashed worker: SIGKILL/PHP fatal skipped the
    // engine's finally) no longer blocks auto-renew — autoextend reclaims it
    // atomically, processes, and releases it.
    $GLOBALS['pdo'] = pmNewStore();
    $staleInvoice = pmInvoiceRow(['auto_extend' => '1', 'migrate_state' => 'migrating', 'migrate_token' => 'tok-stale', 'migrate_claimed_at' => time() - (PanelMigrator::CLAIM_TTL + 1)]);
    pmInsert($GLOBALS['pdo'], 'invoice', $staleInvoice);
    $GLOBALS['pm_cron_fresh_invoice'] = $staleInvoice;
    $fakeR1a = new FakeMigratePanel();
    $fakeR1a->users['Panel A']['aliceuser'] = ['status' => 'active', 'username' => 'aliceuser', 'data_limit' => 100, 'expire' => time() + 100, 'used_traffic' => 99];
    autoExtendProcess($staleInvoice, $fakeR1a, 0, time(), 3 * 86400);
    check('R1a stale claim: autoextend reclaims + processes (DataUser called)', $fakeR1a->countCalls('DataUser') === 1, json_encode($fakeR1a->calls));
    $rowR1a = pmInvoice($GLOBALS['pdo'], 'INV1');
    check('R1a autoextend released its claim after processing', ($rowR1a['migrate_state'] ?? null) === null && ($rowR1a['migrate_token'] ?? null) === null && ($rowR1a['migrate_claimed_at'] ?? null) === null, json_encode($rowR1a));

    // R1b: a legacy claim without a timestamp counts as long-expired.
    $GLOBALS['pdo'] = pmNewStore();
    $legacyInvoice = pmInvoiceRow(['auto_extend' => '1', 'migrate_state' => 'migrating', 'migrate_token' => 'tok-legacy', 'migrate_claimed_at' => null]);
    pmInsert($GLOBALS['pdo'], 'invoice', $legacyInvoice);
    $GLOBALS['pm_cron_fresh_invoice'] = $legacyInvoice;
    $fakeR1b = new FakeMigratePanel();
    $fakeR1b->users['Panel A']['aliceuser'] = ['status' => 'active', 'username' => 'aliceuser', 'data_limit' => 100, 'expire' => time() + 100, 'used_traffic' => 99];
    autoExtendProcess($legacyInvoice, $fakeR1b, 0, time(), 3 * 86400);
    check('R1b legacy claim (no timestamp): autoextend reclaims it', $fakeR1b->countCalls('DataUser') === 1, json_encode($fakeR1b->calls));
    check('R1b claim released after processing', (pmInvoice($GLOBALS['pdo'], 'INV1')['migrate_state'] ?? null) === null);

    // R1c: the engine reclaims a legacy stuck claim too (COALESCE predicate).
    $sc = pmScenario();
    $sc['pdo']->prepare("UPDATE invoice SET migrate_state = 'migrating', migrate_token = 'tok-stuck' WHERE id_invoice = 'INV1'")->execute();
    $resR1c = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-r1c');
    check('R1c legacy stuck claim is reclaimable by the engine', ($resR1c['phase'] ?? '') === 'done', json_encode($resR1c));

    // R1d: keep-alive — a live migration refreshes its claim before every
    // panel call, so a competing migrate() started mid-flight sees a FRESH
    // claim and backs off (never a mid-flight reclaim of a foreign claim).
    $sc = pmScenario();
    $sc['fake']->sleepMicroseconds = 2000000; // 2s per DataUser call
    $sc['fake']->onCreate = static function ($fake, $panelName, $username) use ($sc): void {
        $GLOBALS['pm_r1d_competing'] = pmMigrator($sc)->migrate('INV1', 'PB', 'admin2', 'tok-r1d-compete');
    };
    $resR1d = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-r1d');
    $competing = $GLOBALS['pm_r1d_competing'] ?? null;
    unset($GLOBALS['pm_r1d_competing']);
    check('R1d first migration finishes done', ($resR1d['ok'] ?? false) === true && ($resR1d['phase'] ?? '') === 'done', json_encode($resR1d));
    check('R1d competing migrate blocked mid-flight (in_progress)', is_array($competing) && ($competing['reason'] ?? '') === 'in_progress' && ($competing['ok'] ?? true) === false, json_encode($competing));
    check('R1d claim released after completion', (pmInvoice($sc['pdo'], 'INV1')['migrate_state'] ?? null) === null);

    // R1e (I-6): a driver call that outlives CLAIM_TTL can lose the claim to
    // another worker. The post-call re-check must abort instead of writing
    // under the new owner, and the finally must not release the thief's claim.
    $sc = pmScenario();
    $reclaimed = false;
    $sc['fake']->onDataUser = static function ($fake, $panelName, $username) use ($sc, &$reclaimed): void {
        if ($reclaimed) {
            return;
        }
        $reclaimed = true;
        $sc['pdo']->prepare("UPDATE invoice SET migrate_token = 'tok-thief', migrate_claimed_at = ? WHERE id_invoice = 'INV1'")->execute([time()]);
    };
    $resR1e = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-r1e');
    $rowR1e = pmInvoice($sc['pdo'], 'INV1');
    check('R1e lost claim aborts before any target write',
        ($resR1e['phase'] ?? '') === 'blocked_ineligible' && ($resR1e['reason'] ?? '') === 'claim_lost'
        && $sc['fake']->countCalls('createUser') === 0, json_encode($resR1e));
    check('R1e lost claim is not released from under the new owner',
        ($rowR1e['migrate_token'] ?? null) === 'tok-thief' && ($rowR1e['migrate_state'] ?? null) === 'migrating', json_encode($rowR1e));
}

/* ================================================================== *
 * Post-review fix R2: verify-target quantization band
 * (±max(10% of expected, 1 MiB floor))
 * ================================================================== */

echo "== R2 verify-target quantization band ==\n";

if ($pmEngineLoaded) {
    $expected = 75161927680; // 70 GiB remaining in the standard scenario

    // Exact equality still passes (fake panel returns exact values).
    $sc = pmScenario();
    $sc['fake']->createLimitOverride = $expected;
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-r2-exact');
    check('R2 exact limit passes verify', ($res['phase'] ?? '') === 'done', json_encode($res));

    // Downward quantization: panel rounds 70 GiB -> 64 GiB (whole-GB step).
    $sc = pmScenario();
    $sc['fake']->createLimitOverride = 64 * 1073741824; // 64 GiB
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-r2-down');
    $r2User = $sc['fake']->users['Panel B']['aliceuser'] ?? null;
    check('R2 quantized-down limit (64GiB for 70GiB) passes verify', ($res['phase'] ?? '') === 'done' && $r2User !== null && ($r2User['data_limit'] ?? null) === 64 * 1073741824, json_encode([$res, $r2User]));

    // Upward quantization: 70 GiB -> 72 GiB.
    $sc = pmScenario();
    $sc['fake']->createLimitOverride = 72 * 1073741824; // 72 GiB
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-r2-up');
    check('R2 quantized-up limit (72GiB for 70GiB) passes verify', ($res['phase'] ?? '') === 'done', json_encode($res));

    // 1 MiB floor for small remainders: expected 5 MiB, panel quantizes to 4 MiB.
    $sc = pmScenario(['srcUser' => ['data_limit' => 104857600, 'used_traffic' => 99614720]]); // remaining = 5242880 (5 MiB)
    $sc['fake']->createLimitOverride = 4194304; // 4 MiB
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-r2-mib');
    check('R2 small-limit 1MiB floor quantization passes', ($res['phase'] ?? '') === 'done', json_encode($res));

    // Band edge pinned exactly: expected - band accepted, one byte past rejected.
    $band = max((int) round($expected * 0.10), 1048576); // 7516192768
    $sc = pmScenario();
    $sc['fake']->createLimitOverride = $expected - $band;
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-r2-edge-ok');
    check('R2 band lower edge accepted (expected - max(10%, 1MiB))', ($res['phase'] ?? '') === 'done', json_encode($res));
    $sc = pmScenario();
    $sc['fake']->createLimitOverride = $expected - $band - 1;
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-r2-edge-bad');
    check('R2 one byte past the band edge is rejected + target cleaned once', ($res['phase'] ?? '') === 'verify_failed_cleaned' && $sc['fake']->countCalls('RemoveUser', 'Panel B') === 1 && isset($sc['fake']->users['Panel A']['aliceuser']), json_encode($res));
}

/* ================================================================== *
 * Post-review fix R3: uuid/user_info nulling on switch is required
 * ================================================================== */

echo "== R3 uuid/user_info nulling ==\n";

if ($pmEngineLoaded) {
    // The standard scenario invoice carries uuid '{"proxy":"x"}' + user_info
    // '{}'; after a done migration both must be null (the target user was
    // created without proxy settings, and the only user_info reader —
    // WGDashboard — is unreachable for migrated invoices).
    $sc = pmScenario();
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-r3');
    $invR3 = pmInvoice($sc['pdo'], 'INV1');
    check('R3 migrated invoice has uuid + user_info nulled', ($res['phase'] ?? '') === 'done' && ($invR3['uuid'] ?? null) === null && ($invR3['user_info'] ?? null) === null, json_encode([$res, $invR3]));
    $engineSrcR3 = src('panels/PanelMigrator.php');
    $switchPos = strpos($engineSrcR3, 'uuid = NULL, user_info = NULL');
    $switchSeg = $switchPos === false ? '' : substr($engineSrcR3, $switchPos - 1600, 1600);
    check('R3 nulling is documented with the reader analysis (WGDashboard/Marzban)', $switchPos !== false && strpos($switchSeg, 'WGDashboard') !== false && strpos($switchSeg, 'Marzban') !== false);
}

/* ================================================================== *
 * Post-review fix R4: bulk retry after source removal
 * ================================================================== */

echo "== R4 bulk retry after source removal ==\n";

if ($pmEngineLoaded) {
    // R4a: first confirmed same-server attempt removes the source, then the
    // create fails -> the audit row must flag source_removed.
    $sc = pmScenario([
        'tgtPanel' => ['url_panel' => 'https://a.example', 'type' => 'x-ui_single', 'inbounds' => '{"1":"inbound-a"}'],
    ]);
    $sc['fake']->createShouldFail = true;
    $res1 = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-r4', ['same_server_confirmed' => true, 'batch_id' => 'batch-r4']);
    check('R4a failed same-server attempt flags source_removed', ($res1['phase'] ?? '') === 'create_failed' && ($res1['source_removed'] ?? null) === true, json_encode($res1));
    $r4Audit = pmLastAudit($sc['pdo']);
    check('R4a audit row carries source_removed for the retry path', ($r4Audit['_json']['source_removed'] ?? null) === true, json_encode($r4Audit['_json'] ?? null));
    check('R4a source user removed by the first attempt', !isset($sc['fake']->users['Panel A']['aliceuser']));

    // R4b: the retry (what bulk_retry now auto-engages) runs with
    // rebuild_from_invoice=true against real panel semantics (a missing user
    // makes RemoveUser fail): the idempotent re-read lets it complete.
    $sc['fake']->createShouldFail = false;
    $sc['fake']->removeStrict = true;
    $sc['fake']->resetCalls();
    $res2 = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-r4', ['same_server_confirmed' => true, 'rebuild_from_invoice' => true, 'batch_id' => 'batch-r4']);
    $r4User = $sc['fake']->users['Panel B']['aliceuser'] ?? null;
    check('R4b retry with rebuild completes after source removal', ($res2['phase'] ?? '') === 'done' && $r4User !== null && ($r4User['data_limit'] ?? null) === 107374182400, json_encode([$res2, $r4User]));
    check('R4b retry makes exactly one source RemoveUser call', $sc['fake']->countCalls('RemoveUser', 'Panel A') === 1);
    check('R4b invoice switched to target on retry', (pmInvoice($sc['pdo'], 'INV1')['Service_location'] ?? '') === 'Panel B');

    // R4c: a retry WITHOUT rebuild still fails source_unreadable — the
    // constraint the UI surfaces and auto-engages.
    $sc2 = pmScenario([
        'tgtPanel' => ['url_panel' => 'https://a.example', 'type' => 'x-ui_single', 'inbounds' => '{"1":"inbound-a"}'],
    ]);
    unset($sc2['fake']->users['Panel A']['aliceuser']);
    $sc2['fake']->removeStrict = true;
    $res3 = pmMigrator($sc2)->migrate('INV1', 'PB', 'admin1', 'tok-r4c', ['same_server_confirmed' => true, 'batch_id' => 'batch-r4']);
    check('R4c retry without rebuild fails source_unreadable (rebuild required)', ($res3['phase'] ?? '') === 'source_unreadable', json_encode($res3));

    // UI: the bulk retry path reads source_removed from the last audit row,
    // auto-engages rebuild per item, and surfaces the constraint in i18n.
    $pmPageSrc = src('panel/panel_migrate.php');
    check('R4 bulk retry reads source_removed from the last audit', strpos($pmPageSrc, "\$pmLastData['source_removed']") !== false);
    check('R4 bulk retry auto-engages rebuild per item', strpos($pmPageSrc, "\$pmBulkRebuild || !empty(\$pmFailedInfo['rebuild'])") !== false && strpos($pmPageSrc, "'rebuild_from_invoice' => \$pmItemRebuild") !== false);
    check('R4 retry UI surfaces the auto-rebuild constraint', strpos($pmPageSrc, 'panelMigrateRetryRebuildNote') !== false && strpos($pmPageSrc, '$pmBulkAutoRebuild') !== false);
    foreach (['fa', 'en', 'ru', 'zh'] as $langCode) {
        check("{$langCode} has panelMigrateRetryRebuildNote key", strpos(src("lang/{$langCode}.php"), "'panelMigrateRetryRebuildNote' =>") !== false);
    }
}

/* ================================================================== *
 * Post-review fix R5: panel IP allow-list (verified non-issue)
 * ================================================================== */

echo "== R5 IP allow-list ==\n";

$pmConfigSrc = src('panel/inc/config.php');
check('R5 panel IP allow-list enforced at config load (403 + exit, before auth)', strpos($pmConfigSrc, 'panel_ip_allowed(panel_client_ip()') !== false && strpos($pmConfigSrc, 'http_response_code(403)') !== false);
check('R5 panel_migrate page loads the enforcing config first', strpos(src('panel/panel_migrate.php'), "require_once __DIR__ . '/inc/config.php';") !== false);

/* ================================================================== *
 * Backend paranoid review fixes (BP-F1 audit status, BP-F2 band floor)
 * ================================================================== */

echo "== BP-F1 audit status invisible to cleanup_unused ==\n";

if ($pmEngineLoaded) {
    // Writer side: after a real migration attempt the panel_migrate audit
    // row must carry a TERMINAL status (a member of the cleanup's
    // CLEANUP_UNUSED_TERMINAL_OTHER_STATUSES set), never the pre-fix '',
    // which cleanup's pending-count check reads as a pending payment.
    $sc = pmScenario();
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-bp-f1');
    $audit = pmLastAudit($sc['pdo']);
    check('BP-F1 audit row status is the terminal "done"', ($res['phase'] ?? '') === 'done' && (string) ($audit['status'] ?? '') === 'done', json_encode($audit));
    check('BP-F1 "done" is a terminal other-status for cleanup_unused', in_array('done', CLEANUP_UNUSED_TERMINAL_OTHER_STATUSES, true) && cleanupUnusedOtherStatusIsTerminal('done'));

    // Both sides, real SQLite: with the new audit row in place, the exact
    // pending-count predicate of cleanupUnusedRevalidate finds ZERO pending
    // rows for the migrated service — the audit row never changes cleanup
    // eligibility for an otherwise-eligible expired service.
    $bpTerminal = CLEANUP_UNUSED_TERMINAL_OTHER_STATUSES;
    $bpPlaceholders = implode(',', array_fill(0, count($bpTerminal), '?'));
    $bpStmt = $sc['pdo']->prepare("SELECT COUNT(*) FROM service_other WHERE username = ? AND LOWER(COALESCE(status, '')) NOT IN ($bpPlaceholders)");
    $bpStmt->execute(array_merge(['aliceuser'], $bpTerminal));
    $bpPending = (int) $bpStmt->fetchColumn();
    check('BP-F1 new audit row leaves the cleanup pending count at 0', $bpPending === 0, 'pending=' . $bpPending);

    // A FAILED attempt must not exempt the service either: the audit row is
    // terminal regardless of the attempt outcome (the phase is in `value`).
    $scFail = pmScenario();
    $scFail['fake']->createShouldFail = true;
    $resFail = pmMigrator($scFail)->migrate('INV1', 'PB', 'admin1', 'tok-bp-f1-fail');
    $auditFail = pmLastAudit($scFail['pdo']);
    check('BP-F1 failed-attempt audit row is terminal too', ($resFail['phase'] ?? '') === 'create_failed' && (string) ($auditFail['status'] ?? '') === 'done', json_encode($auditFail));
}

echo "== BP-F2 band-floor guard (unlimited target rejected) ==\n";

if ($pmEngineLoaded) {
    // exhausted-1-byte: source plan clamped to 1 byte remaining; the target
    // panel quantizes the requested limit down to 0 (=unlimited on every
    // driver). Pre-fix the 1 MiB band floor accepted the unlimited copy;
    // now it must be rejected and the target user cleaned up.
    $sc = pmScenario(['srcUser' => ['status' => 'limited', 'data_limit' => 107374182400, 'used_traffic' => 107374182399]]);
    $sc['fake']->createLimitOverride = 0; // target quantized to 0 = unlimited
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-bp-f2-exhausted');
    $bpUser = $sc['fake']->users['Panel B']['aliceuser'] ?? null;
    check('BP-F2 exhausted-1-byte: unlimited (0) target rejected, cleaned once', ($res['phase'] ?? '') === 'verify_failed_cleaned' && $sc['fake']->countCalls('RemoveUser', 'Panel B') === 1 && $bpUser === null && isset($sc['fake']->users['Panel A']['aliceuser']), json_encode($res));
    $bpInv = pmInvoice($sc['pdo'], 'INV1');
    check('BP-F2 exhausted-1-byte: invoice unchanged, claim released', ($bpInv['Service_location'] ?? '') === 'Panel A' && ($bpInv['migrate_token'] ?? null) === null, json_encode($bpInv));

    // small-remaining-quantized-up: expected 0.5 MiB (below the floor), the
    // panel rounds up to its 1 MiB granularity. A POSITIVE quantized limit
    // within the band must still pass — the guard must not over-reject.
    $sc = pmScenario(['srcUser' => ['data_limit' => 1048576, 'used_traffic' => 524288]]); // remaining = 524288
    $sc['fake']->createLimitOverride = 1048576; // 1 MiB
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-bp-f2-quant');
    $bpUser = $sc['fake']->users['Panel B']['aliceuser'] ?? null;
    check('BP-F2 small-remaining quantized up to 1 MiB passes', ($res['phase'] ?? '') === 'done' && $bpUser !== null && ($bpUser['data_limit'] ?? null) === 1048576, json_encode([$res, $bpUser]));

    // Boundary: expected exactly 1 MiB (band lower edge is exactly 0) with a
    // target quantized to 0 must still be rejected.
    $sc = pmScenario(['srcUser' => ['data_limit' => 2097152, 'used_traffic' => 1048576]]); // remaining = 1048576
    $sc['fake']->createLimitOverride = 0;
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-bp-f2-bound');
    check('BP-F2 exactly-1MiB remaining: 0 target rejected', ($res['phase'] ?? '') === 'verify_failed_cleaned', json_encode($res));

    // Normal band case: with 10 MiB remaining the plain band (±1 MiB,
    // lower edge 9 MiB) already excludes 0 — the guard does not tighten
    // or loosen the band away from its floor.
    $sc = pmScenario(['srcUser' => ['data_limit' => 10485760, 'used_traffic' => 0]]);
    $sc['fake']->createLimitOverride = 0;
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-bp-f2-band-zero');
    check('BP-F2 normal band: 0 target below the band rejected', ($res['phase'] ?? '') === 'verify_failed_cleaned', json_encode($res));
    $sc = pmScenario(['srcUser' => ['data_limit' => 10485760, 'used_traffic' => 0]]);
    $sc['fake']->createLimitOverride = 9437184; // 9 MiB = expected - 1 MiB band
    $res = pmMigrator($sc)->migrate('INV1', 'PB', 'admin1', 'tok-bp-f2-band-edge');
    check('BP-F2 normal band: expected - band edge still accepted', ($res['phase'] ?? '') === 'done', json_encode($res));
}

/* ================================================================== *
 * 024 legacy backfill: pre-F1 panel_migrate audit rows (status = '')
 * ================================================================== */

echo "== 024 legacy audit backfill ==\n";

$migration024 = src('db/migrations/024_service_other_migrate_audit_backfill.php');
check('migration 024 exists', $migration024 !== '');
check(
    'migration 024 is a closure returning void (021/022 style)',
    strpos($migration024, 'return static function (PDO $pdo, Schema $schema): void') !== false
);
check(
    'migration 024 rewrites exactly the legacy panel_migrate rows to "done"',
    strpos($migration024, "UPDATE `service_other` SET `status` = 'done' WHERE `type` = 'panel_migrate' AND `status` = ''") !== false
);

$migrationFiles024 = glob($repoRoot . '/db/migrations/*.php') ?: [];
sort($migrationFiles024);
// Registered the same way as 022/023: just a file in db/migrations/ —
// Schema::runMigrations (wired from db/bootstrap.php) globs the directory
// and runs every closure in sorted order.
//
// This used to pin "024 is the LAST migration" — that pin went stale when
// later browser-mode migrations (025) landed. The registration guarantee
// that matters is "024 is present and sorts right after 023"; it must not
// break every time a new migration is added.
$migrationBases024 = array_map('basename', $migrationFiles024);
$pos024 = array_search('024_service_other_migrate_audit_backfill.php', $migrationBases024);
$prevMigration024 = ($pos024 !== false && $pos024 > 0) ? $migrationBases024[$pos024 - 1] : '';
check(
    'migration 024 is registered (in the sorted db/migrations glob, right after 023)',
    $pos024 !== false && $prevMigration024 === '023_browser_login_widget_replay.php',
    "pos=" . var_export($pos024, true) . " prev={$prevMigration024}"
);
check(
    'db/bootstrap.php wires the migrations directory into bootstrap',
    strpos(src('db/bootstrap.php'), "runMigrations(__DIR__ . '/migrations')") !== false
);

// Behavioral layer: run the REAL migration closure against an in-memory
// SQLite store. The production Schema::loadCatalog() queries
// information_schema (absent in SQLite), so the closure's `Schema $schema`
// type hint binds to this test double; db/Schema.php is not required
// anywhere else in this test process.
if (!class_exists('Schema')) {
    class Schema
    {
        public function __construct(private PDO $pdo) {}

        public function tableExists(string $table): bool
        {
            $stmt = $this->pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
            $stmt->execute([$table]);
            return (bool) $stmt->fetchColumn();
        }
    }
}

function pmRunMigration024(PDO $pdo): void
{
    $migration = require __DIR__ . '/../db/migrations/024_service_other_migrate_audit_backfill.php';
    $migration($pdo, new Schema($pdo));
}

// No-op when clean: a row that is already terminal and a row of ANOTHER type
// with status '' must survive the migration untouched.
$clean = pmNewStore();
pmInsert($clean, 'service_other', ['id_user' => 'u1', 'username' => 'aliceuser', 'value' => '{}', 'time' => '2026/12/09 00:00:00', 'price' => '0', 'type' => 'panel_migrate', 'status' => 'done', 'id_payment' => 'p1']);
pmInsert($clean, 'service_other', ['id_user' => 'u2', 'username' => 'bobuser', 'value' => '{}', 'time' => '2026/12/09 00:00:00', 'price' => '0', 'type' => 'other_type', 'status' => '', 'id_payment' => 'p2']);
pmRunMigration024($clean);
$cleanStates = $clean->query("SELECT status FROM service_other WHERE type = 'panel_migrate'")->fetchAll(PDO::FETCH_COLUMN);
$cleanOther = $clean->query("SELECT status FROM service_other WHERE type = 'other_type'")->fetchColumn();
check(
    '024 is a no-op when clean (terminal rows and other types untouched)',
    $cleanStates === ['done'] && $cleanOther === '',
    json_encode([$cleanStates, $cleanOther])
);

// Legacy backfill: a pre-F1 row (type = 'panel_migrate', status = '') is
// rewritten to the terminal 'done', and a second run changes nothing.
$legacy = pmNewStore();
pmInsert($legacy, 'service_other', ['id_user' => 'u1', 'username' => 'aliceuser', 'value' => '{}', 'time' => '2026/12/09 00:00:00', 'price' => '0', 'type' => 'panel_migrate', 'status' => '', 'id_payment' => 'p1']);
pmRunMigration024($legacy);
$statusAfter = $legacy->query("SELECT status FROM service_other WHERE type = 'panel_migrate'")->fetchColumn();
pmRunMigration024($legacy); // idempotency: the second run must be a no-op
$statusAfter2 = $legacy->query("SELECT status FROM service_other WHERE type = 'panel_migrate'")->fetchColumn();
check(
    '024 backfills the legacy row to "done" and is idempotent',
    $statusAfter === 'done' && $statusAfter2 === 'done',
    json_encode([$statusAfter, $statusAfter2])
);

echo "\n----------------------------------------\n";
echo "Passed: {$passed}  Failed: {$failures}\n";
exit($failures === 0 ? 0 : 1);
