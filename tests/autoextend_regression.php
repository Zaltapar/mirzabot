<?php
/**
 * Standalone regression suite for the auto-renew defects.
 *
 * Run from the repo root:  php tests/autoextend_regression.php
 *
 * The harness defines the two test-mode constants before including the
 * production files. Those files declare their functions/classes at compile
 * time but skip their app bootstrap, so the real production code is exercised
 * against in-memory stubs (no database, no Telegram API, no network).
 */

define('AUTOEXTEND_TEST_MODE', true);
define('PANELS_TEST_MODE', true);

$GLOBALS['TEST'] = [
    'rows' => [],
    'setting' => ['daywarn' => '2', 'Channel_Report' => '@report'],
    'faLang' => ['users' => ['customSellVolume' => ['title' => 'Custom']]],
    'productsByCode' => [],
    'productsByName' => [],
    'productsBySpec' => [],
    'updates' => [],
    'select_calls' => [],
    'reports' => [],
    'messages' => [],
    'adds' => [],
    'pdo_sql' => [],
    'pdo_execs' => [],
    'deduct_ok' => true,
    'deducts' => [],
    'global_sale_percent' => 0,
];

/* ------------------------------------------------------------------ *
 * Stubs for the application bootstrap dependencies
 * ------------------------------------------------------------------ */

class BasePanelDriver
{
    const UNSUPPORTED = '__UNSUPPORTED__';
}

class PanelRegistry
{
    public static $driver = null;

    public static function driver($type, $ctx = null)
    {
        return self::$driver;
    }
}

class FakePanelDriver
{
    public $live = null;
    public $extendResult = null;
    public $readCalls = 0;
    public $extendCalls = 0;

    public function read($vars)
    {
        $this->readCalls++;
        return $this->live;
    }

    public function extendService($vars)
    {
        $this->extendCalls++;
        return $this->extendResult;
    }

    public function resetUsage($vars)
    {
        return ['status' => true, 'msg' => 'ok'];
    }

    public function create($vars) { return BasePanelDriver::UNSUPPORTED; }
    public function revokeSub($vars) { return BasePanelDriver::UNSUPPORTED; }
    public function remove($vars) { return BasePanelDriver::UNSUPPORTED; }
    public function modify($vars) { return BasePanelDriver::UNSUPPORTED; }
    public function changeStatus($vars) { return BasePanelDriver::UNSUPPORTED; }
    public function extraVolume($vars) { return BasePanelDriver::UNSUPPORTED; }
    public function extraTime($vars) { return BasePanelDriver::UNSUPPORTED; }
}

class FakeStatement
{
    private $sql;
    private $params = [];

    public function __construct($sql)
    {
        $this->sql = $sql;
    }

    public function execute($params = [])
    {
        $this->params = $params;
        $GLOBALS['TEST']['pdo_execs'][] = [$this->sql, $params];
        return true;
    }

    public function fetch($mode = null)
    {
        if (stripos($this->sql, 'FROM product') !== false) {
            if (isset($this->params[':c'])) {
                return $GLOBALS['TEST']['productsByCode'][$this->params[':c']] ?? false;
            }
            if (isset($this->params[':n'])) {
                return $GLOBALS['TEST']['productsByName'][$this->params[':n']] ?? false;
            }
            if (isset($this->params[':t'])) {
                $key = $this->params[':t'] . '|' . $this->params[':v'];
                return $GLOBALS['TEST']['productsBySpec'][$key] ?? false;
            }
        }
        return false;
    }
}

class FakePdo
{
    public function prepare($sql)
    {
        $GLOBALS['TEST']['pdo_sql'][] = $sql;
        $throwOn = (string) ($GLOBALS['TEST']['throw_on_sql'] ?? '');
        if ($throwOn !== '' && stripos($sql, $throwOn) !== false) {
            throw new RuntimeException('forced database failure for: ' . $throwOn);
        }
        return new FakeStatement($sql);
    }
}

$GLOBALS['pdo'] = new FakePdo();

function select($table, $field, $whereField = null, $whereValue = null, $type = 'select', $options = [])
{
    $GLOBALS['TEST']['select_calls'][] = [$table, $field, $whereField, $whereValue];
    if ($table === 'setting') {
        return $GLOBALS['TEST']['setting'];
    }
    $rows = $GLOBALS['TEST']['rows'][$table] ?? [];
    if ($whereField === null) {
        return $rows ? array_values($rows)[0] : false;
    }
    foreach ($rows as $row) {
        if (array_key_exists($whereField, $row) && (string) $row[$whereField] === (string) $whereValue) {
            return $row;
        }
    }
    return false;
}

function update($table, $field, $newValue, $whereField = null, $whereValue = null)
{
    $throwOn = (string) ($GLOBALS['TEST']['throw_on_sql'] ?? '');
    if ($throwOn !== '' && stripos($table . '.' . $field, $throwOn) !== false) {
        throw new RuntimeException('forced database failure for: ' . $throwOn);
    }
    $GLOBALS['TEST']['updates'][] = [$table, $field, $newValue, $whereField, $whereValue];
    if ($whereField === null || !isset($GLOBALS['TEST']['rows'][$table])) {
        return;
    }
    // Iterate the real array by reference so writes persist between runs.
    foreach ($GLOBALS['TEST']['rows'][$table] as &$row) {
        if (array_key_exists($whereField, $row) && (string) $row[$whereField] === (string) $whereValue) {
            $row[$field] = $newValue;
        }
    }
    unset($row);
}

function clearSelectCache($table = null) {}
function bustPanelDataCache($panelName, $username) {}

function telegram($method, $datas = [], $token = null)
{
    $GLOBALS['TEST']['reports'][] = $datas;
    return true;
}

function sendmessage($chat_id, $text, $keyboard = null, $parse_mode = null, $bot_token = null)
{
    $GLOBALS['TEST']['messages'][] = ['chat_id' => $chat_id, 'text' => $text];
    return true;
}

function languagechange($dir, $lang)
{
    $keys = [
        'autoRenewPanelGone', 'autoRenewPanelDown', 'autoRenewProductGone',
        'autoRenewNotFound', 'autoRenewPriceHold', 'autoRenewBalanceLow',
        'autoRenewExtendFailed', 'autoRenewDisabled', 'autoRenewSuccess',
        'autoRenewPriceNote', 'autoRenewRecharged', 'autoRenewReasonBalance',
        'autoRenewReasonPanel', 'autoRenewReasonConfig',
        'autoRenewTechRetry', 'autoRenewTechExpired', 'autoRenewReasonBot',
    ];
    $extend = [];
    foreach ($keys as $key) {
        $extend[$key] = '{key:' . $key . '} username={username} reason={reason}';
    }
    return [
        'users' => [
            'extend' => $extend,
            'customSellVolume' => ['title' => 'Custom'],
        ],
        'textbot' => ['purchasedServices' => 'Purchased services'],
    ];
}

function deductBalance($user, $price)
{
    $GLOBALS['TEST']['deducts'][] = $price;
    return $GLOBALS['TEST']['deduct_ok'];
}

// function.php is not loaded in this harness; mirror the shared global-sale
// helper with a configurable percentage so the charge path stays testable.
function applyGlobalSale($price)
{
    $percent = max(0, min(100, (int) ($GLOBALS['TEST']['global_sale_percent'] ?? 0)));
    if ($percent <= 0) {
        return (int) round((float) $price);
    }
    return (int) max(0, round((float) $price - ((float) $price * $percent) / 100));
}

// function.php is not loaded in this harness; mirror the shared percentage
// discount helper so lib/autoextend price helpers use the same formula
// (function.php:762-777).
function applyDiscountPercent($price, $percent)
{
    $price = (float) $price;
    $percent = (float) $percent;
    if ($price <= 0) { return 0; }
    if ($percent <= 0) { return (int) round($price); }
    if ($percent > 100) { $percent = 100; }
    return (int) max(0, round($price - ($price * $percent) / 100));
}

function addBalance($id, $price)
{
    $GLOBALS['TEST']['adds'][] = [$id, $price];
    return true;
}

function extendMethodKey($value, $default = 'resetVolumeTime')
{
    return $value;
}

/* ------------------------------------------------------------------ *
 * Load the real production code under test
 * ------------------------------------------------------------------ */

require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../cronbot/autoextend.php';

/* ------------------------------------------------------------------ *
 * Fixtures / helpers
 * ------------------------------------------------------------------ */

function resetTest(): void
{
    $GLOBALS['TEST']['rows'] = [
        'marzban_panel' => [],
        'product' => [],
        'user' => [],
        'invoice' => [],
        'topicid' => [['report' => 'reportcron', 'idreport' => 0]],
    ];
    $GLOBALS['TEST']['setting'] = ['daywarn' => '2', 'Channel_Report' => '@report'];
    $GLOBALS['setting'] = $GLOBALS['TEST']['setting'];
    $GLOBALS['TEST']['productsByCode'] = [];
    $GLOBALS['TEST']['productsByName'] = [];
    $GLOBALS['TEST']['productsBySpec'] = [];
    $GLOBALS['TEST']['updates'] = [];
    $GLOBALS['TEST']['select_calls'] = [];
    $GLOBALS['TEST']['reports'] = [];
    $GLOBALS['TEST']['messages'] = [];
    $GLOBALS['TEST']['adds'] = [];
    $GLOBALS['TEST']['pdo_sql'] = [];
    $GLOBALS['TEST']['pdo_execs'] = [];
    $GLOBALS['TEST']['throw_on_sql'] = '';
    $GLOBALS['TEST']['deduct_ok'] = true;
    $GLOBALS['TEST']['deducts'] = [];
    $GLOBALS['TEST']['global_sale_percent'] = 0;
    PanelRegistry::$driver = new FakePanelDriver();
}

function mkPanel(array $overrides = []): array
{
    return array_merge([
        'name_panel' => 'p1',
        'code_panel' => 'CP1',
        'type' => 'marzban',
        'version_panel' => '2',
        'status' => 'active',
        'Methodextend' => 'addTimeVolumeNextMonth',
        'inboundid' => 1,
        'inbounds' => '{}',
        'pricecustomvolume' => json_encode(['f' => 1000]),
        'pricecustomtime' => json_encode(['f' => 5000]),
    ], $overrides);
}

function mkProduct(array $overrides = []): array
{
    return array_merge([
        'code_product' => 'PROD1',
        'name_product' => 'Prod One',
        'price_product' => '0',
        'Volume_constraint' => '10',
        'Service_time' => '30',
        'inbounds' => null,
        'status_product' => 'active',
    ], $overrides);
}

function mkUser(array $overrides = []): array
{
    return array_merge([
        'id' => 7,
        'Balance' => 1000000,
        'agent' => 'f',
        'lang' => 'fa',
    ], $overrides);
}

function mkInvoice(array $overrides = []): array
{
    return array_merge([
        'id_invoice' => 'INV1',
        'id_user' => 7,
        'username' => 'alice',
        'Service_location' => 'p1',
        'price_product' => '0',
        'Volume' => '10',
        'Service_time' => '30',
        'code_product' => 'PROD1',
        'name_product' => 'Prod One',
        'auto_extend' => '1',
        'auto_extend_msg_at' => 0,
        'auto_extend_spec' => null,
        'auto_extend_retries' => 1,
        'auto_extend_attempts' => 0,
        'auto_extend_last_attempt' => 0,
        'auto_extend_tech_started_at' => 0,
        'auto_extend_next_retry_at' => 0,
        'time_cron' => 0,
        'Status' => 'active',
        'bottype' => null,
        'notifctions' => json_encode(['volume' => false, 'time' => false]),
    ], $overrides);
}

function mkLive(array $overrides = []): array
{
    // Default fixture is renewal-eligible under the 1-hour time threshold.
    return array_merge([
        'status' => 'active',
        'expire' => time() + 1800,
        'data_limit' => 10737418240,
        'used_traffic' => 1024,
    ], $overrides);
}

function setupWorking(array $invoiceOverrides = [], array $liveOverrides = []): array
{
    resetTest();
    $panel = mkPanel();
    $product = mkProduct();
    $invoice = mkInvoice($invoiceOverrides);
    $GLOBALS['TEST']['rows']['marzban_panel'][$panel['name_panel']] = $panel;
    $GLOBALS['TEST']['rows']['product'][$product['code_product']] = $product;
    $GLOBALS['TEST']['rows']['user'][7] = mkUser();
    $GLOBALS['TEST']['rows']['invoice']['INV1'] = $invoice;
    $GLOBALS['TEST']['productsByCode'][$product['code_product']] = $product;
    PanelRegistry::$driver->live = mkLive($liveOverrides);
    PanelRegistry::$driver->extendResult = ['status' => true, 'msg' => 'ok'];
    return $invoice;
}

function currentInvoice(): array
{
    return $GLOBALS['TEST']['rows']['invoice']['INV1'];
}

function persistSpec(string $spec): void
{
    $GLOBALS['TEST']['rows']['invoice']['INV1']['auto_extend_spec'] = $spec;
}

function runProcess(array $invoice, int $daywarn = 2): void
{
    // The window argument is retained for backwards compatibility; the new
    // threshold logic relies on fixed 100MB / 1-hour constants instead.
    $window = max(1, $daywarn) * 86400;
    autoExtendProcess($invoice, new ManagePanel(), $window, time(), 3 * 86400);
}

function extendCalls(): int
{
    return PanelRegistry::$driver->extendCalls;
}

function messagesContaining(string $needle): int
{
    $n = 0;
    foreach ($GLOBALS['TEST']['messages'] as $m) {
        if (strpos($m['text'], $needle) !== false) {
            $n++;
        }
    }
    return $n;
}

function reportsContaining(string $needle): int
{
    $n = 0;
    foreach ($GLOBALS['TEST']['reports'] as $r) {
        if (strpos((string) ($r['text'] ?? ''), $needle) !== false) {
            $n++;
        }
    }
    return $n;
}

/* ------------------------------------------------------------------ *
 * Tiny assertion runner
 * ------------------------------------------------------------------ */

$passed = 0;
$failed = [];

function check(string $name, bool $condition): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "  PASS  $name\n";
    } else {
        $failed[] = $name;
        echo "  FAIL  $name\n";
    }
}

function section(string $title): void
{
    echo "\n[$title]\n";
}

echo "=== auto-renew regression suite ===\n";
echo "PHP " . PHP_VERSION . "\n";

/* ------------------------------------------------------------------ *
 * (a) Local lookup mismatch must not produce "data not found"
 * ------------------------------------------------------------------ */

section('(a) panel/product lookup mismatch');

resetTest();
$resolvedPanel = mkPanel(['code_panel' => 'REAL_CODE']);
$resolvedProduct = mkProduct(['code_product' => 'REAL_PROD']);
$GLOBALS['TEST']['rows']['invoice']['INV1'] = mkInvoice(['username' => 'alice', 'code_product' => 'REAL_PROD']);
$GLOBALS['TEST']['rows']['marzban_panel']['p1'] = $resolvedPanel;
PanelRegistry::$driver->live = mkLive();
PanelRegistry::$driver->extendResult = ['status' => true, 'msg' => 'ok'];

$extendResult = (new ManagePanel())->extend(
    'addTimeVolumeNextMonth', '10', '30', 'alice', 'STALE_PROD', 'STALE_CODE',
    $resolvedPanel, $resolvedProduct
);
check(
    'extend() succeeds with pre-resolved panel/product despite stale identifiers',
    is_array($extendResult) && !empty($extendResult['status'])
);
check(
    'extend() does not return "data not found" for pre-resolved data',
    !(is_array($extendResult) && strpos((string) ($extendResult['msg'] ?? ''), 'data not found') !== false)
);
$panelRelookups = array_filter($GLOBALS['TEST']['select_calls'], function ($c) {
    return $c[0] === 'marzban_panel' && $c[2] === 'code_panel';
});
check('extend() skips the code_panel re-lookup when a resolved panel is supplied', count($panelRelookups) === 0);

/* ------------------------------------------------------------------ *
 * (b) Report throttle + bounded retry + explicit error classification
 * ------------------------------------------------------------------ */

section('(b) report throttle / bounded retries');

setupWorking();
persistSpec(json_encode(['price_lock' => 1, 'renew_report_at' => time() - 60]));
autoExtendReport(currentInvoice(), 'recent failure', 'p1', 3 * 86400);
check('autoExtendReport() throttles a repeated report inside the window', count($GLOBALS['TEST']['reports']) === 0);
persistSpec(json_encode(['price_lock' => 1, 'renew_report_at' => time() - 4 * 86400]));
autoExtendReport(currentInvoice(), 'stale report', 'p1', 3 * 86400);
check('autoExtendReport() sends once the window has elapsed', count($GLOBALS['TEST']['reports']) === 1);

setupWorking();
PanelRegistry::$driver->extendResult = ['status' => false, 'msg' => 'temporary panel error'];
for ($i = 0; $i < 4; $i++) {
    runProcess(currentInvoice());
}
$techExtendLoopInv = currentInvoice();
check('transient extend failures keep auto-renew enabled', (string) $techExtendLoopInv['auto_extend'] === '1');
check('transient extend failures do not consume attempts or last attempt', (int) $techExtendLoopInv['auto_extend_attempts'] === 0 && (int) $techExtendLoopInv['auto_extend_last_attempt'] === 0);
check('transient extend failures start technical state and schedule retry', (int) $techExtendLoopInv['auto_extend_tech_started_at'] > 0 && (int) $techExtendLoopInv['auto_extend_next_retry_at'] > (int) $techExtendLoopInv['auto_extend_tech_started_at']);
check('transient extend failures send exactly one first-failure notice and no disable notice', messagesContaining('autoRenewTechRetry') === 1 && messagesContaining('autoRenewDisabled') === 0);
check('transient extend failures report localized technical label at most once', reportsContaining('خطای فنی') === 1 && reportsContaining('تمدید ناموفق') === 0 && reportsContaining('panel extend failed') === 0 && count($GLOBALS['TEST']['reports']) <= 1);

setupWorking();
PanelRegistry::$driver->extendResult = ['status' => false, 'msg' => 'data not found'];
runProcess(currentInvoice());
check('deterministic config error disables auto-renew immediately', currentInvoice()['auto_extend'] === '0');
check('deterministic config error is explicitly labelled in Persian', reportsContaining('خطای پیکربندی') >= 1);
check('deterministic config error no longer uses the English "config error" label', reportsContaining('config error') === 0);

setupWorking(['auto_extend_attempts' => 1, 'auto_extend_last_attempt' => 12345]);
PanelRegistry::$driver->live = ['status' => 'Unsuccessful', 'msg' => 'Connection timed out'];
runProcess(currentInvoice());
$outageInv = currentInvoice();
check('transient panel outage does not disable auto-renew', (string) $outageInv['auto_extend'] === '1');
check('transient panel outage starts technical state without consuming a try', (int) $outageInv['auto_extend_tech_started_at'] > 0 && (int) $outageInv['auto_extend_next_retry_at'] > 0 && (int) $outageInv['auto_extend_attempts'] === 1 && (int) $outageInv['auto_extend_last_attempt'] === 12345);
check('transient panel outage sends one technical retry notice, not panel-down business notice', messagesContaining('autoRenewTechRetry') === 1 && messagesContaining('autoRenewPanelDown') === 0);

/* ------------------------------------------------------------------ *
 * (c) No premature renewals
 * ------------------------------------------------------------------ */

section('(c) premature renewals');

setupWorking([], ['status' => 'active', 'data_limit' => 0, 'used_traffic' => 999999999, 'expire' => time() + 100 * 86400]);
runProcess(currentInvoice());
check('unlimited data_limit is not treated as volume depletion', extendCalls() === 0);

setupWorking([], ['status' => 'active', 'expire' => 'garbage', 'data_limit' => 10737418240, 'used_traffic' => 1]);
$threw = false;
try {
    runProcess(currentInvoice());
} catch (Throwable $e) {
    $threw = true;
}
check('non-numeric expire does not throw', !$threw);
check('non-numeric expire does not trigger a renewal', extendCalls() === 0);

setupWorking([], ['status' => 'active', 'expire' => time() + 100 * 86400, 'data_limit' => 10737418240, 'used_traffic' => 1]);
runProcess(currentInvoice());
check('a service 100 days from expiry is not renewed', extendCalls() === 0);

foreach (['user not found', 'Panel Not Found'] as $notFoundMsg) {
    setupWorking();
    PanelRegistry::$driver->live = ['status' => 'Unsuccessful', 'msg' => $notFoundMsg];
    runProcess(currentInvoice());
    check("case-insensitive '$notFoundMsg' is treated as deterministic and disables", currentInvoice()['auto_extend'] === '0');
}

resetTest();
$panel = mkPanel();
$staleSpecInvoice = mkInvoice([
    'code_product' => 'OLD',
    'auto_extend_spec' => json_encode(['code_product' => 'STALE', 'volume' => 10, 'days' => 30, 'price_lock' => 1]),
]);
$resolved = autoExtendResolveProduct($staleSpecInvoice, mkUser(), $panel);
check(
    'stale reserved code_product falls back to volume/days pricing',
    is_array($resolved)
    && ($resolved['code_product'] ?? '') === 'custom_volume'
    && abs((float) ($resolved['price_product'] ?? 0) - 160000.0) < 0.01
);

setupWorking([], ['expire' => time() + 1800]);
persistSpec(json_encode(['price_lock' => 1, 'renew_fail_count' => 1]));
PanelRegistry::$driver->extendResult = ['status' => false, 'msg' => 'timeout'];
runProcess(currentInvoice());
PanelRegistry::$driver->extendResult = ['status' => true, 'msg' => 'ok'];
runProcess(currentInvoice());
$meta = json_decode((string) currentInvoice()['auto_extend_spec'], true);
check('a successful renewal clears the consecutive failure count', (int) ($meta['renew_fail_count'] ?? 0) === 0);

/* ------------------------------------------------------------------ *
 * (d) Every notify key used by production must exist in the lang files
 * ------------------------------------------------------------------ */

section('(d) autoExtendNotify() keys exist in locale files');

$autoextendSrc = (string) file_get_contents(__DIR__ . '/../cronbot/autoextend.php');
preg_match_all('/autoExtendNotify\(\s*\$invoice\s*,\s*\'([A-Za-z0-9_]+)\'/', $autoextendSrc, $keyMatches);
$notifyKeys = array_values(array_unique($keyMatches[1]));
check('found autoExtendNotify() key literals in production source', count($notifyKeys) >= 8);

$autoRenewLocales = [];
foreach (glob(__DIR__ . '/../lang/*.php') as $localeFile) {
    $localeSrc = (string) file_get_contents($localeFile);
    if (preg_match('/autoRenewExtendFailed\'\s*=>/', $localeSrc)) {
        $autoRenewLocales[] = [basename($localeFile), $localeSrc];
    }
}
check('found locale files defining auto-renew notifications', count($autoRenewLocales) >= 1);

foreach ($autoRenewLocales as [$localeName, $localeSrc]) {
    foreach ($notifyKeys as $notifyKey) {
        check(
            "$localeName defines notify key '$notifyKey'",
            (bool) preg_match('/\'' . preg_quote($notifyKey, '/') . '\'\s*=>/', $localeSrc)
        );
    }
}

setupWorking();
autoExtendNotify(currentInvoice(), 'autoRenewKeyThatDoesNotExist', ['{username}' => 'alice'], 0, true);
$lastMessage = end($GLOBALS['TEST']['messages']);
check(
    'a missing notify key still sends a non-empty message',
    is_array($lastMessage) && trim((string) $lastMessage['text']) !== ''
);

/* ------------------------------------------------------------------ *
 * (e) New renewal thresholds: 100MB volume OR 1 hour time
 * ------------------------------------------------------------------ */

section('(e) renewal thresholds (100MB / 1 hour)');

check(
    'AUTOEXTEND_VOLUME_THRESHOLD_BYTES is 104857600 (100MB)',
    defined('AUTOEXTEND_VOLUME_THRESHOLD_BYTES') && AUTOEXTEND_VOLUME_THRESHOLD_BYTES === 104857600
);
check(
    'AUTOEXTEND_TIME_THRESHOLD_SECONDS is 3600 (1 hour)',
    defined('AUTOEXTEND_TIME_THRESHOLD_SECONDS') && AUTOEXTEND_TIME_THRESHOLD_SECONDS === 3600
);

// 1 GB limit with exactly 100MB left: renew even though the service is active
// and its expiry is months away (volume must not require limited/expired status).
setupWorking([], [
    'status' => 'active',
    'data_limit' => 1073741824,
    'used_traffic' => 1073741824 - 104857600,
    'expire' => time() + 100 * 86400,
]);
runProcess(currentInvoice());
check('100MB remaining renews an active service with a distant expiry', extendCalls() === 1);

setupWorking([], [
    'status' => 'active',
    'data_limit' => 1073741824,
    'used_traffic' => 1073741824 - 104857601,
    'expire' => time() + 100 * 86400,
]);
runProcess(currentInvoice());
check('more than 100MB remaining does not renew via volume', extendCalls() === 0);

setupWorking([], ['status' => 'active', 'expire' => time() + 1800, 'data_limit' => 10737418240, 'used_traffic' => 1]);
runProcess(currentInvoice());
check('30 minutes remaining renews the service', extendCalls() === 1);

setupWorking([], ['status' => 'active', 'expire' => time() + 7200, 'data_limit' => 10737418240, 'used_traffic' => 1]);
runProcess(currentInvoice());
check('two hours remaining does not renew via time', extendCalls() === 0);

setupWorking([], ['status' => 'active', 'expire' => time() - 60, 'data_limit' => 10737418240, 'used_traffic' => 1]);
runProcess(currentInvoice());
check('an already-expired service is renewed', extendCalls() === 1);

/* ------------------------------------------------------------------ *
 * (e2) global sale is part of the charge and the price lock
 * ------------------------------------------------------------------ */

section('(e2) global sale in auto-renew');

setupWorking();
$GLOBALS['TEST']['global_sale_percent'] = 25;
$GLOBALS['TEST']['rows']['product']['PROD1']['price_product'] = '100000';
$GLOBALS['TEST']['productsByCode']['PROD1']['price_product'] = '100000';
$GLOBALS['TEST']['rows']['invoice']['INV1']['price_product'] = '75000';
persistSpec(json_encode(['price_lock' => 1]));
runProcess(currentInvoice());
check('auto-renew deducts the sale-adjusted price the picker showed', (float) end($GLOBALS['TEST']['deducts']) === 75000.0);

setupWorking();
$GLOBALS['TEST']['global_sale_percent'] = 25;
$GLOBALS['TEST']['rows']['product']['PROD1']['price_product'] = '100000';
$GLOBALS['TEST']['productsByCode']['PROD1']['price_product'] = '100000';
$GLOBALS['TEST']['rows']['invoice']['INV1']['price_product'] = '70000';
persistSpec(json_encode(['price_lock' => 0]));
runProcess(currentInvoice());
check(
    'price lock compares the sale-adjusted price with the last paid price',
    extendCalls() === 0 && count($GLOBALS['TEST']['deducts']) === 0
);

setupWorking(['code_product' => 'customvolume', 'Volume' => '10', 'Service_time' => '30']);
$GLOBALS['TEST']['global_sale_percent'] = 25;
runProcess(currentInvoice());
check('custom-volume auto-renew applies the sale exactly once', (float) end($GLOBALS['TEST']['deducts']) === 120000.0);

// Plan 2 Task 14: the cron charge must match the shared effective price
// (global sale then the per-user pricediscount) and a successful renewal must
// restore the invoice status under a guard.
setupWorking();
$GLOBALS['TEST']['global_sale_percent'] = 25;
$GLOBALS['TEST']['rows']['user'][7]['pricediscount'] = '10';
$GLOBALS['TEST']['rows']['product']['PROD1']['price_product'] = '100000';
$GLOBALS['TEST']['productsByCode']['PROD1']['price_product'] = '100000';
$GLOBALS['TEST']['rows']['invoice']['INV1']['price_product'] = '0';
persistSpec(json_encode(['price_lock' => 1]));
runProcess(currentInvoice());
check('cron charges sale + pricediscount exactly once', (float) end($GLOBALS['TEST']['deducts']) === 67500.0);
check('successful renewal writes a guarded active status',
    strpos(implode("\n", $GLOBALS['TEST']['pdo_sql']), "UPDATE invoice SET Status='active' WHERE id_invoice=? AND (Status IS NULL OR LOWER(Status) NOT IN ('removebyuser','removebyadmin'))") !== false);
setupWorking(['code_product' => 'customvolume', 'Volume' => '10', 'Service_time' => '30']);
$GLOBALS['TEST']['global_sale_percent'] = 25;
$GLOBALS['TEST']['rows']['user'][7]['pricediscount'] = '10';
runProcess(currentInvoice());
check('custom-volume cron charge applies sale then discount once', (float) end($GLOBALS['TEST']['deducts']) === 108000.0);
setupWorking();
$GLOBALS['TEST']['global_sale_percent'] = 25;
$GLOBALS['TEST']['rows']['user'][7]['pricediscount'] = '10';
$GLOBALS['TEST']['rows']['product']['PROD1']['price_product'] = '100000';
$GLOBALS['TEST']['productsByCode']['PROD1']['price_product'] = '100000';
$GLOBALS['TEST']['rows']['invoice']['INV1']['price_product'] = '60000';
persistSpec(json_encode(['price_lock' => 0]));
runProcess(currentInvoice());
check('price lock compares the discounted price against invoice.price_product', extendCalls() === 0 && count($GLOBALS['TEST']['deducts']) === 0);

/* ------------------------------------------------------------------ *
 * (f) 5-minute schedule and 4-minute selection gate
 * ------------------------------------------------------------------ */

section('(f) cron schedule / selection gate');

$jobsSrc = (string) file_get_contents(__DIR__ . '/../cronbot/jobs.php');
check(
    'autoextend job runs every 5 minutes',
    (bool) preg_match("/'job'\s*=>\s*'autoextend'\s*,\s*'schedule'\s*=>\s*'\*\/5 \* \* \* \*'/", $jobsSrc)
);

$autoextendSrc2 = (string) file_get_contents(__DIR__ . '/../cronbot/autoextend.php');
check('selection still gates on time_cron', strpos($autoextendSrc2, '(time_cron <= :t OR time_cron IS NULL)') !== false);
check('selection uses a 4-minute window (now - 240)', strpos($autoextendSrc2, '$now - 240') !== false);
check('the old 26-minute window (now - 1600) is gone', strpos($autoextendSrc2, '$now - 1600') === false);
check(
    'autoextend claims the invoice with a conditional atomic update honoring retry gate',
    strpos($autoextendSrc2, "UPDATE invoice SET time_cron = ? WHERE id_invoice = ? AND (time_cron IS NULL OR time_cron <= ?) AND (auto_extend_next_retry_at = 0 OR auto_extend_next_retry_at <= ?)") !== false
);
check(
    'the claim uses the same 4-minute cutoff and honors next_retry_at',
    strpos($autoextendSrc2, '$claimStmt->execute([$now, $invoice[\'id_invoice\'], $now - 240, $now]);') !== false
);
check(
    'selection honors next_retry_at and binds :now_retry',
    strpos($autoextendSrc2, "(auto_extend_next_retry_at = 0 OR auto_extend_next_retry_at <= :now_retry)") !== false
    && strpos($autoextendSrc2, "\$stmt->execute([':t' => \$now - 240, ':now_retry' => \$now, ':stale_claim' => \$now - PanelMigrator::CLAIM_TTL]);") !== false
);
$techSelBase = strpos($autoextendSrc2, "SELECT * FROM invoice WHERE auto_extend = '1'");
$techTimeGate = strpos($autoextendSrc2, '(time_cron <= :t OR time_cron IS NULL)');
$techRetryGate = strpos($autoextendSrc2, "(auto_extend_next_retry_at = 0 OR auto_extend_next_retry_at <= :now_retry)");
$techClaimGate = strpos($autoextendSrc2, "(migrate_state IS NULL OR migrate_claimed_at IS NULL OR migrate_claimed_at < :stale_claim)");
check(
    'selection keeps time_cron and fresh migrate-claim guards around the retry predicate',
    $techSelBase !== false && $techTimeGate !== false && $techRetryGate !== false && $techClaimGate !== false
    && $techTimeGate > $techSelBase && $techRetryGate > $techTimeGate && $techClaimGate > $techRetryGate
);
$claimStart = strpos($autoextendSrc2, '$claimStmt->execute');
$processStart = strpos($autoextendSrc2, 'autoExtendProcess($invoice');
check(
    'the claim runs before autoExtendProcess()',
    $claimStart !== false && $processStart !== false && $claimStart < $processStart
);
$claimBranch = substr($autoextendSrc2, $claimStart === false ? 0 : $claimStart, 500);
check(
    'a lost claim skips the invoice',
    strpos($claimBranch, '$claimStmt->rowCount() !== 1') !== false && strpos($claimBranch, 'continue;') !== false
);
check(
    'the old unconditional time_cron update is gone',
    strpos($autoextendSrc2, 'update("invoice", "time_cron", $now') === false
);
check('AUTOEXTEND_MAX_WINDOW_DAYS clamp is gone', strpos($autoextendSrc2, 'AUTOEXTEND_MAX_WINDOW_DAYS') === false);
// run.php includes job scripts in the dispatcher's variable scope; reusing
// $cronStatus here would overwrite the state written to storage/cron_status.json.
check(
    'autoextend does not clobber the dispatcher $cronStatus variable',
    strpos($autoextendSrc2, '$cronStatus') === false
);

/* ------------------------------------------------------------------ *
 * (g) Persian report-channel text
 * ------------------------------------------------------------------ */

section('(g) Persian report text');

$hasReportHelper = function_exists('autoExtendReportTranslate');
check(
    'helper translates a full report line (result + suffix) to Persian',
    $hasReportHelper
        && autoExtendReportTranslate("🔁 [AutoExtend] renewed at 110000 — service 'alice' (panel: p1, user: 7)")
            === "🔁 [AutoExtend] تمدید شد با مبلغ 110000 — سرویس «alice» (پنل: p1, کاربر: 7)"
);
check('helper translates data not found', $hasReportHelper && autoExtendReportTranslate('data not found') === 'داده یافت نشد');
check(
    'helper translates the local config error message',
    $hasReportHelper
        && autoExtendReportTranslate('local config error: panel or product mapping missing')
            === 'خطای پیکربندی محلی: نقشه پنل یا محصول یافت نشد'
);
check('helper translates unknown', $hasReportHelper && autoExtendReportTranslate('unknown') === 'نامشخص');

setupWorking();
autoExtendReport(currentInvoice(), 'renewed at 110000', 'p1', 0);
$reportText = (string) ($GLOBALS['TEST']['reports'][0]['text'] ?? '');
check('report keeps the 🔁 [AutoExtend] prefix', strpos($reportText, '🔁 [AutoExtend]') === 0);
check('report says "تمدید شد" instead of "renewed at"', strpos($reportText, 'تمدید شد') !== false);
check('report keeps the dynamic price 110000', strpos($reportText, '110000') !== false);
check('report uses the Persian context suffix', strpos($reportText, 'سرویس «alice» (پنل: p1, کاربر: 7)') !== false);
check('report drops the English context suffix', strpos($reportText, "service 'alice'") === false);

setupWorking();
autoExtendReport(currentInvoice(), 'renew failed (2/3): unknown', 'p1', 0);
$reportText = (string) ($GLOBALS['TEST']['reports'][0]['text'] ?? '');
check('report keeps the dynamic attempt count 2/3', strpos($reportText, '2/3') !== false);
check('report translates the failure label', strpos($reportText, 'تمدید ناموفق') !== false);
check('report translates the unknown error', strpos($reportText, 'نامشخص') !== false);

setupWorking();
autoExtendReport(currentInvoice(), 'price rose 1000 -> 2000 Toman; held by price-lock policy', 'p1', 0);
$reportText = (string) ($GLOBALS['TEST']['reports'][0]['text'] ?? '');
check('report keeps both dynamic prices', strpos($reportText, '1000') !== false && strpos($reportText, '2000') !== false);
check('report translates the price-rise label', strpos($reportText, 'قیمت از') !== false);

/* ------------------------------------------------------------------ *
 * (h) Retry budget: clamp, attempts, stop at cap, reset on success
 * ------------------------------------------------------------------ */

section('(h) retry budget');

check('a stored retry count is clamped to the hard cap of 2', autoExtendRetryLimit(['auto_extend_retries' => 9]) === 2);
check('a negative stored retry count clamps to 0', autoExtendRetryLimit(['auto_extend_retries' => -3]) === 0);
check('a missing retry count defaults to 1', autoExtendRetryLimit(['id_invoice' => 'X']) === 1);
check(
    'stored retry counts 0/1/2 are kept as-is',
    autoExtendRetryLimit(['auto_extend_retries' => '0']) === 0
    && autoExtendRetryLimit(['auto_extend_retries' => '1']) === 1
    && autoExtendRetryLimit(['auto_extend_retries' => '2']) === 2
);

// Shared price helpers moved to lib/autoextend.php: the effective price
// applies the global sale only once, then the percentage discount.
$GLOBALS['TEST']['global_sale_percent'] = 0;
check('effective price without sale or discount', autoExtendEffectivePrice(100000, false, 0) === 100000.0);
$GLOBALS['TEST']['global_sale_percent'] = 25;
check('effective price applies the sale once', autoExtendEffectivePrice(100000, false, 0) === 75000.0);
check('effective price applies the discount after the sale', autoExtendEffectivePrice(100000, false, 10) === 67500.0);
check('effective price skips the sale when already applied', autoExtendEffectivePrice(100000, true, 10) === 90000.0);
$GLOBALS['TEST']['global_sale_percent'] = 0;

// One retry: the second failure exhausts the budget. Panel-disabled is a
// business failure, so it still exercises the attempt budget now that
// transient panel errors are classified as technical.
setupWorking(['auto_extend_retries' => 1]);
$GLOBALS['TEST']['rows']['marzban_panel']['p1']['status'] = 'disabled';
runProcess(currentInvoice());
check('a failed renewal increments auto_extend_attempts', (int) currentInvoice()['auto_extend_attempts'] === 1);
check('auto-renew stays on while a retry remains', (string) currentInvoice()['auto_extend'] === '1');
runProcess(currentInvoice());
check('the retry budget stops at retries + 1 attempts', (int) currentInvoice()['auto_extend_attempts'] === 2);
check('auto-renew is disabled once the retry budget is exhausted', (string) currentInvoice()['auto_extend'] === '0');
check('the exhaustion notice is sent exactly once', messagesContaining('autoRenewDisabled') === 1);
runProcess(currentInvoice());
check(
    'a disabled invoice is not processed again',
    (int) currentInvoice()['auto_extend_attempts'] === 2 && messagesContaining('autoRenewDisabled') === 1
);

// Zero retries: the first failure disables.
setupWorking(['auto_extend_retries' => 0]);
$GLOBALS['TEST']['rows']['marzban_panel']['p1']['status'] = 'disabled';
runProcess(currentInvoice());
check(
    'zero retries disables auto-renew after the first failure',
    (string) currentInvoice()['auto_extend'] === '0' && (int) currentInvoice()['auto_extend_attempts'] === 1
);

// A stored value above the hard cap must still behave like 2.
setupWorking(['auto_extend_retries' => 5]);
$GLOBALS['TEST']['rows']['marzban_panel']['p1']['status'] = 'disabled';
runProcess(currentInvoice());
runProcess(currentInvoice());
check(
    'a stored value above the cap still allows only the capped retries',
    (string) currentInvoice()['auto_extend'] === '1' && (int) currentInvoice()['auto_extend_attempts'] === 2
);
runProcess(currentInvoice());
check(
    'the hard cap disables after 2 retries (3 attempts)',
    (string) currentInvoice()['auto_extend'] === '0' && (int) currentInvoice()['auto_extend_attempts'] === 3
);

// A success resets the counter.
setupWorking(['auto_extend_retries' => 2, 'auto_extend_attempts' => 2]);
PanelRegistry::$driver->extendResult = ['status' => true, 'msg' => 'ok'];
runProcess(currentInvoice());
check('a successful renewal resets attempts to 0', (int) currentInvoice()['auto_extend_attempts'] === 0);

// A balance failure stores its reason so a later recharge can be detected.
setupWorking(['auto_extend_retries' => 2]);
$GLOBALS['TEST']['productsByCode']['PROD1']['price_product'] = '100000';
$GLOBALS['TEST']['rows']['product']['PROD1']['price_product'] = '100000';
$GLOBALS['TEST']['rows']['user'][7]['Balance'] = 10;
$GLOBALS['TEST']['deduct_ok'] = false;
runProcess(currentInvoice());
$metaAfterBalance = json_decode((string) currentInvoice()['auto_extend_spec'], true);
check('a balance failure increments attempts', (int) currentInvoice()['auto_extend_attempts'] === 1);
check('a balance failure records its reason category', ($metaAfterBalance['renew_fail_reason'] ?? '') === 'balance');
check('no recharge hint is sent while the wallet is still short', messagesContaining('autoRenewRecharged') === 0);

// Recharge before the next attempt: hint once, then the retry succeeds.
$GLOBALS['TEST']['rows']['user'][7]['Balance'] = 1000000;
$GLOBALS['TEST']['deduct_ok'] = true;
PanelRegistry::$driver->extendResult = ['status' => true, 'msg' => 'ok'];
runProcess(currentInvoice());
check('a recharge before the next attempt sends the retry hint', messagesContaining('autoRenewRecharged') === 1);
check('the successful retry resets attempts', (int) currentInvoice()['auto_extend_attempts'] === 0);

// The hint is deduped per retry episode.
setupWorking(['auto_extend_attempts' => 1]);
persistSpec(json_encode(['price_lock' => 1, 'renew_fail_reason' => 'balance']));
$hintInvoice = currentInvoice();
$hintUser = mkUser();
autoExtendMaybeRechargeHint($hintInvoice, $hintUser, 100000.0);
autoExtendMaybeRechargeHint($hintInvoice, $hintUser, 100000.0);
check('the recharge hint is not repeated for the same retry episode', messagesContaining('autoRenewRecharged') === 1);

/* ------------------------------------------------------------------ *
 * (h2) Retry budget expires after 24h + post-renewal exceptions
 * ------------------------------------------------------------------ */

section('(h2) retry budget window / post-renewal exceptions');

check('the attempt window is 24h', defined('AUTOEXTEND_ATTEMPT_WINDOW') && AUTOEXTEND_ATTEMPT_WINDOW === 86400);

setupWorking(['auto_extend_retries' => 1, 'auto_extend_attempts' => 1, 'auto_extend_last_attempt' => time() - 90000]);
$GLOBALS['TEST']['rows']['marzban_panel']['p1']['status'] = 'disabled';
runProcess(currentInvoice());
check('an attempt older than 24h starts a new retry episode', (int) currentInvoice()['auto_extend_attempts'] === 1);
check('the stale episode does not disable auto-renew', currentInvoice()['auto_extend'] === '1');
check('the failure records a fresh last-attempt timestamp', (int) currentInvoice()['auto_extend_last_attempt'] >= time() - 5);

setupWorking(['auto_extend_retries' => 1, 'auto_extend_attempts' => 1, 'auto_extend_last_attempt' => time() - 60]);
$GLOBALS['TEST']['rows']['marzban_panel']['p1']['status'] = 'disabled';
runProcess(currentInvoice());
check('an attempt within 24h keeps the same episode', (int) currentInvoice()['auto_extend_attempts'] === 2);
check('the same episode still disables at the cap', currentInvoice()['auto_extend'] === '0');

// A panel outage starts a technical retry episode without consuming a try.
$techOutageSeededLast = time() - 90000;
setupWorking(['auto_extend_retries' => 1, 'auto_extend_attempts' => 1, 'auto_extend_last_attempt' => $techOutageSeededLast]);
PanelRegistry::$driver->live = ['status' => 'Unsuccessful', 'msg' => 'Connection timed out'];
runProcess(currentInvoice());
$techOutageInv = currentInvoice();
check('a panel outage starts technical state without consuming or resetting attempts/last', (string) $techOutageInv['auto_extend'] === '1' && (int) $techOutageInv['auto_extend_attempts'] === 1 && (int) $techOutageInv['auto_extend_last_attempt'] === $techOutageSeededLast && (int) $techOutageInv['auto_extend_tech_started_at'] > 0 && (int) $techOutageInv['auto_extend_next_retry_at'] > 0);

// Exception AFTER the panel accepted the renewal: not a failed attempt.
setupWorking(['auto_extend_retries' => 0, 'auto_extend_tech_started_at' => time() - 50, 'auto_extend_next_retry_at' => time() + 300]);
$GLOBALS['TEST']['throw_on_sql'] = 'INSERT INTO service_other';
runProcess(currentInvoice());
check('the panel renewal still happened', extendCalls() === 1);
check('a post-renewal exception does not increment attempts', (int) currentInvoice()['auto_extend_attempts'] === 0);
check('a post-renewal exception does not disable auto-renew', currentInvoice()['auto_extend'] === '1');
check('no false balance-not-deducted notice is sent', messagesContaining('autoRenewExtendFailed') === 0);
check('no disable notice is sent after a successful renewal', messagesContaining('autoRenewDisabled') === 0);
check('no refund is issued after a successful renewal', count($GLOBALS['TEST']['adds']) === 0);
check('the post-renewal failure is still reported', reportsContaining('post-processing failed') >= 1);
check('a post-renewal exception clears technical retry state best-effort', (int) currentInvoice()['auto_extend_tech_started_at'] === 0 && (int) currentInvoice()['auto_extend_next_retry_at'] === 0);

/* ------------------------------------------------------------------ *
 * (h3) Technical-failure wrapper, redaction, report labels
 * ------------------------------------------------------------------ */

section('(h3) technical failure wrapper');

check('redaction masks URL userinfo', strpos(autoExtendRedactErrorText('https://user:pass@panel.example/api failed'), 'user:pass') === false && strpos(autoExtendRedactErrorText('https://user:pass@panel.example/api failed'), 'https://[redacted]@') !== false);
check('redaction masks Bearer tokens', strpos(autoExtendRedactErrorText('Bearer abcDEF123'), 'abcDEF123') === false && strpos(autoExtendRedactErrorText('Bearer abcDEF123'), 'Bearer [redacted]') !== false);
check('redaction masks Telegram bot-token shapes', strpos(autoExtendRedactErrorText('123456789:ABCDEFGHIJKLMNOP'), '123456789:ABCDEFGHIJKLMNOP') === false && strpos(autoExtendRedactErrorText('123456789:ABCDEFGHIJKLMNOP'), '[redacted]') !== false);
check('redaction truncates error summaries to 300 characters', strlen(autoExtendRedactErrorText(str_repeat('a', 500))) === 300);

setupWorking();
check('autoExtendReasonLabel maps bot to autoRenewReasonBot', strpos(autoExtendReasonLabel(currentInvoice(), 'bot'), 'autoRenewReasonBot') !== false);

setupWorking(['auto_extend_attempts' => 1, 'auto_extend_last_attempt' => 12345, 'auto_extend_msg_at' => time() - 10]);
$techBefore = time();
autoExtendHandleTechnicalFailure(currentInvoice(), 'temporary panel error https://user:pass@panel.example Bearer tok123 123456789:ABCDEFGHIJKLMNOP', 3 * 86400, 'p1', 'panel');
$techAfter = time();
$techInv = currentInvoice();
$techStarted = (int) $techInv['auto_extend_tech_started_at'];
$techNext = (int) $techInv['auto_extend_next_retry_at'];
$techTick = intdiv($techStarted, 300) * 300;
check('first technical failure sets started_at in the current second', $techStarted >= $techBefore && $techStarted <= $techAfter);
check('first technical failure schedules 3-5 cron runs ahead and stays within expiry tick', $techNext % 300 === 0 && $techNext >= $techTick + 900 && $techNext <= $techTick + 1500 && $techNext <= $techStarted + 86400 + 300);
check('first technical failure leaves attempts and last_attempt untouched', (int) $techInv['auto_extend_attempts'] === 1 && (int) $techInv['auto_extend_last_attempt'] === 12345);
check('first technical failure keeps auto_extend enabled', (string) $techInv['auto_extend'] === '1');
check('first technical failure sends exactly one forced notice with username and localized reason', messagesContaining('autoRenewTechRetry') === 1 && count($GLOBALS['TEST']['messages']) === 1 && messagesContaining('username=alice') >= 1 && messagesContaining('autoRenewReasonPanel') >= 1);
check('first technical failure never puts raw error or secrets in the user notice', messagesContaining('temporary panel error') === 0 && messagesContaining('tok123') === 0 && messagesContaining('pass@') === 0);
check('first technical failure updates auto_extend_msg_at despite recent msg_at', (int) $techInv['auto_extend_msg_at'] >= $techBefore);
check('first technical failure reports localized retrying label with redaction', count($GLOBALS['TEST']['reports']) === 1 && reportsContaining('خطای فنی') === 1 && reportsContaining('تلاش مجدد خودکار') === 1 && reportsContaining('[redacted]') >= 1 && reportsContaining('pass@') === 0 && reportsContaining('tok123') === 0 && reportsContaining('123456789:ABCDEFGHIJKLMNOP') === 0);

$techTestStarted = time() - 100;
setupWorking(['auto_extend_attempts' => 2, 'auto_extend_last_attempt' => 777, 'auto_extend_tech_started_at' => $techTestStarted, 'auto_extend_next_retry_at' => 1, 'auto_extend_msg_at' => time() - 10]);
persistSpec(json_encode(['renew_report_at' => time() - 60]));
autoExtendHandleTechnicalFailure(currentInvoice(), 'network timeout', 3 * 86400, 'p1', 'panel');
$techRepeatInv = currentInvoice();
check('repeat technical failure keeps started_at and advances next_retry_at', (int) $techRepeatInv['auto_extend_tech_started_at'] === $techTestStarted && (int) $techRepeatInv['auto_extend_next_retry_at'] > time() && (int) $techRepeatInv['auto_extend_next_retry_at'] % 300 === 0);
check('repeat technical failure leaves attempts and last_attempt untouched', (int) $techRepeatInv['auto_extend_attempts'] === 2 && (int) $techRepeatInv['auto_extend_last_attempt'] === 777);
check('repeat technical failure sends no user notice at all', count($GLOBALS['TEST']['messages']) === 0);
check('repeat technical failure report is suppressed by renew_report_at throttle', count($GLOBALS['TEST']['reports']) === 0);

setupWorking();
autoExtendHandleTechnicalFailure(currentInvoice(), 'first failure', 3 * 86400, 'p1', 'panel');
$firstReportCount = count($GLOBALS['TEST']['reports']);
$episodeStarted = (int) currentInvoice()['auto_extend_tech_started_at'];
autoExtendHandleTechnicalFailure(currentInvoice(), 'second failure', 3 * 86400, 'p1', 'panel');
check('one episode sends one user notice across repeated failures', messagesContaining('autoRenewTechRetry') === 1);
check('one episode keeps started_at and throttles repeated admin reports', (int) currentInvoice()['auto_extend_tech_started_at'] === $episodeStarted && $firstReportCount === 1 && count($GLOBALS['TEST']['reports']) === 1);

$expiredTechStarted = time() - 86400;
setupWorking(['auto_extend_attempts' => 2, 'auto_extend_last_attempt' => 123, 'auto_extend_tech_started_at' => $expiredTechStarted, 'auto_extend_next_retry_at' => 1, 'auto_extend_msg_at' => time() - 10]);
persistSpec(json_encode(['renew_report_at' => time() - 60]));
autoExtendHandleTechnicalFailure(currentInvoice(), 'still down', 3 * 86400, 'p1', 'panel');
$expiredTechInv = currentInvoice();
check('24h technical failure disables auto-renew and clears tech columns', (string) $expiredTechInv['auto_extend'] === '0' && (int) $expiredTechInv['auto_extend_tech_started_at'] === 0 && (int) $expiredTechInv['auto_extend_next_retry_at'] === 0);
check('24h technical failure never consumes a try or changes last_attempt', (int) $expiredTechInv['auto_extend_attempts'] === 2 && (int) $expiredTechInv['auto_extend_last_attempt'] === 123);
check('24h technical failure sends one forced expired notice without disable-attempt notice', count($GLOBALS['TEST']['messages']) === 1 && messagesContaining('autoRenewTechExpired') === 1 && messagesContaining('autoRenewDisabled') === 0 && messagesContaining('username=alice') >= 1);
check('24h technical failure updates msg_at', (int) $expiredTechInv['auto_extend_msg_at'] >= time() - 5);
check('24h technical failure sends one unthrottled terminal report', count($GLOBALS['TEST']['reports']) === 1 && reportsContaining('تمدید خودکار پس از ۲۴ ساعت خطای فنی غیرفعال شد') === 1);
$messagesBeforeExpiredSkip = count($GLOBALS['TEST']['messages']);
$reportsBeforeExpiredSkip = count($GLOBALS['TEST']['reports']);
runProcess(currentInvoice());
check('expired technical invoice is skipped on later runs', (int) currentInvoice()['auto_extend_attempts'] === 2 && (int) currentInvoice()['auto_extend_tech_started_at'] === 0 && count($GLOBALS['TEST']['messages']) === $messagesBeforeExpiredSkip && count($GLOBALS['TEST']['reports']) === $reportsBeforeExpiredSkip && extendCalls() === 0);

setupWorking(['auto_extend_tech_started_at' => time() - 86401]);
autoExtendHandleTechnicalFailure(currentInvoice(), 'still down', 3 * 86400, 'p1', 'panel');
check('technical failure past the 24h boundary also expires and clears state', (string) currentInvoice()['auto_extend'] === '0' && (int) currentInvoice()['auto_extend_tech_started_at'] === 0 && (int) currentInvoice()['auto_extend_next_retry_at'] === 0);

setupWorking();
autoExtendHandleTechnicalFailure(currentInvoice(), 'exception: boom', 3 * 86400, 'p1', 'bot');
check('bot technical failure uses localized bot reason label and report reason', messagesContaining('autoRenewTechRetry') === 1 && messagesContaining('autoRenewReasonBot') >= 1 && reportsContaining('(bot)') === 1);

check('report translate maps technical failure labels', strpos(autoExtendReportTranslate('technical failure (panel): timeout; retrying automatically'), 'خطای فنی') !== false && strpos(autoExtendReportTranslate('technical failure (panel): timeout; retrying automatically'), 'تلاش مجدد خودکار') !== false && strpos(autoExtendReportTranslate('technical failure (panel): timeout; retry scheduled'), 'تلاش مجدد زمان‌بندی شد') !== false && strpos(autoExtendReportTranslate('auto-renew disabled after 24h technical failure (panel): timeout'), 'تمدید خودکار پس از ۲۴ ساعت خطای فنی غیرفعال شد') !== false);

setupWorking();
$GLOBALS['TEST']['throw_on_sql'] = 'invoice.auto_extend_tech_started_at';
$techBookkeepingThrew = false;
try {
    autoExtendHandleTechnicalFailure(currentInvoice(), 'exception: boom', 3 * 86400, 'p1', 'bot');
} catch (Throwable $e) {
    $techBookkeepingThrew = strpos($e->getMessage(), 'forced database failure') !== false;
}
check('bookkeeping DB failure propagates without consuming a try', $techBookkeepingThrew && (int) currentInvoice()['auto_extend_attempts'] === 0 && (int) currentInvoice()['auto_extend_last_attempt'] === 0);

/* ------------------------------------------------------------------ *
 * (h4) Technical state clears on business/config/success paths
 * ------------------------------------------------------------------ */

section('(h4) technical state clears on business/config/success');

setupWorking(['auto_extend_tech_started_at' => time() - 50, 'auto_extend_next_retry_at' => time() + 300]);
autoExtendHandleFailure(currentInvoice(), 'panel disabled', false, 3 * 86400, 'p1', 'panel', 'panelDown');
$businessClearInv = currentInvoice();
check('business failure clears technical columns while consuming an attempt', (int) $businessClearInv['auto_extend_tech_started_at'] === 0 && (int) $businessClearInv['auto_extend_next_retry_at'] === 0 && (int) $businessClearInv['auto_extend_attempts'] === 1 && (int) $businessClearInv['auto_extend_last_attempt'] > 0);

setupWorking(['auto_extend_tech_started_at' => time() - 50, 'auto_extend_next_retry_at' => time() + 300]);
$GLOBALS['TEST']['productsByCode']['PROD1']['price_product'] = '100000';
$GLOBALS['TEST']['rows']['product']['PROD1']['price_product'] = '100000';
$GLOBALS['TEST']['rows']['user'][7]['Balance'] = 10;
$GLOBALS['TEST']['deduct_ok'] = false;
runProcess(currentInvoice());
$balanceClearInv = currentInvoice();
$balanceClearMeta = json_decode((string) $balanceClearInv['auto_extend_spec'], true);
check('balance failure clears technical state and records balance attempt', (int) $balanceClearInv['auto_extend_tech_started_at'] === 0 && (int) $balanceClearInv['auto_extend_next_retry_at'] === 0 && (int) $balanceClearInv['auto_extend_attempts'] === 1 && ($balanceClearMeta['renew_fail_reason'] ?? '') === 'balance');

setupWorking(['auto_extend_tech_started_at' => time() - 50, 'auto_extend_next_retry_at' => time() + 300]);
$GLOBALS['TEST']['rows']['marzban_panel']['p1']['status'] = 'disabled';
runProcess(currentInvoice());
$panelDisabledClearInv = currentInvoice();
check('panel-disabled failure stays business and clears technical state', (string) $panelDisabledClearInv['auto_extend'] === '1' && (int) $panelDisabledClearInv['auto_extend_attempts'] === 1 && (int) $panelDisabledClearInv['auto_extend_tech_started_at'] === 0 && (int) $panelDisabledClearInv['auto_extend_next_retry_at'] === 0);

setupWorking(['auto_extend_tech_started_at' => time() - 50, 'auto_extend_next_retry_at' => time() + 300]);
PanelRegistry::$driver->extendResult = ['status' => false, 'msg' => 'data not found'];
runProcess(currentInvoice());
$configClearInv = currentInvoice();
check('config extend error disables immediately and clears technical state', (string) $configClearInv['auto_extend'] === '0' && (int) $configClearInv['auto_extend_attempts'] === 1 && (int) $configClearInv['auto_extend_tech_started_at'] === 0 && (int) $configClearInv['auto_extend_next_retry_at'] === 0);

$configDisableCases = [
    'panel removed' => static function (): void {
        unset($GLOBALS['TEST']['rows']['marzban_panel']['p1']);
    },
    'panel not found' => static function (): void {
        PanelRegistry::$driver->live = ['status' => 'Unsuccessful', 'msg' => 'Panel Not Found'];
    },
    'user not found' => static function (): void {
        PanelRegistry::$driver->live = ['status' => 'Unsuccessful', 'msg' => 'user not found'];
    },
    'product gone' => static function (): void {
        $GLOBALS['TEST']['productsByCode'] = [];
        $GLOBALS['TEST']['productsByName'] = [];
        $GLOBALS['TEST']['productsBySpec'] = [];
    },
];
foreach ($configDisableCases as $configCaseLabel => $configCaseSetup) {
    setupWorking(['auto_extend_attempts' => 2, 'auto_extend_last_attempt' => 123, 'auto_extend_tech_started_at' => time() - 50, 'auto_extend_next_retry_at' => time() + 300]);
    $configCaseSetup();
    runProcess(currentInvoice());
    $configCaseInv = currentInvoice();
    check(
        "$configCaseLabel disables and clears technical state without changing attempts",
        (string) $configCaseInv['auto_extend'] === '0'
        && (int) $configCaseInv['auto_extend_tech_started_at'] === 0
        && (int) $configCaseInv['auto_extend_next_retry_at'] === 0
        && (int) $configCaseInv['auto_extend_attempts'] === 2
        && (int) $configCaseInv['auto_extend_last_attempt'] === 123
    );
}

setupWorking([
    'auto_extend_retries' => 2,
    'auto_extend_attempts' => 2,
    'auto_extend_last_attempt' => 123,
    'auto_extend_tech_started_at' => time() - 50,
    'auto_extend_next_retry_at' => time() + 300,
    'auto_extend_spec' => json_encode(['price_lock' => 1, 'renew_fail_reason' => 'balance', 'renew_fail_count' => 2, 'renew_fail_at' => 123, 'recharge_hint_attempts' => 2]),
]);
PanelRegistry::$driver->extendResult = ['status' => true, 'msg' => 'ok'];
runProcess(currentInvoice());
$successClearInv = currentInvoice();
$successClearMeta = json_decode((string) $successClearInv['auto_extend_spec'], true);
check('successful renewal clears attempts, last_attempt, technical columns and failure meta', (int) $successClearInv['auto_extend_attempts'] === 0 && (int) $successClearInv['auto_extend_last_attempt'] === 0 && (int) $successClearInv['auto_extend_tech_started_at'] === 0 && (int) $successClearInv['auto_extend_next_retry_at'] === 0 && !isset($successClearMeta['renew_fail_reason']) && !isset($successClearMeta['renew_fail_count']) && !isset($successClearMeta['renew_fail_at']) && !isset($successClearMeta['recharge_hint_attempts']) && extendCalls() === 1);

setupWorking(['auto_extend_tech_started_at' => time() - 50, 'auto_extend_next_retry_at' => time() + 300]);
$GLOBALS['TEST']['throw_on_sql'] = 'INSERT INTO service_other';
runProcess(currentInvoice());
$postRenewClearInv = currentInvoice();
check('post-renewal exception clears technical columns best-effort', extendCalls() === 1 && (int) $postRenewClearInv['auto_extend_tech_started_at'] === 0 && (int) $postRenewClearInv['auto_extend_next_retry_at'] === 0 && (int) $postRenewClearInv['auto_extend_attempts'] === 0 && (string) $postRenewClearInv['auto_extend'] === '1' && reportsContaining('post-processing failed') >= 1);

setupWorking(['auto_extend_tech_started_at' => time() - 90000, 'auto_extend_next_retry_at' => 5, 'auto_extend_retries' => 2]);
$GLOBALS['TEST']['productsByCode']['PROD1']['price_product'] = '100000';
$GLOBALS['TEST']['rows']['product']['PROD1']['price_product'] = '100000';
$GLOBALS['TEST']['rows']['user'][7]['Balance'] = 10;
$GLOBALS['TEST']['deduct_ok'] = false;
runProcess(currentInvoice());
check('business failure clears stale tech state', (int) currentInvoice()['auto_extend_tech_started_at'] === 0 && (int) currentInvoice()['auto_extend_next_retry_at'] === 0 && (string) currentInvoice()['auto_extend'] === '1');

/* ------------------------------------------------------------------ *
 * (h5) Technical classification behavior at cron call sites
 * ------------------------------------------------------------------ */

section('(h5) technical classification at cron call sites');

setupWorking(['auto_extend_attempts' => 2, 'auto_extend_last_attempt' => 12345, 'auto_extend_msg_at' => time() - 10]);
PanelRegistry::$driver->live = ['status' => 'Unsuccessful', 'msg' => 'Connection timed out Bearer secret-token'];
$dataUserTechBefore = time();
runProcess(currentInvoice());
$dataUserTechInv = currentInvoice();
check('DataUser transient failure keeps auto-renew enabled with pre-existing attempts intact', (string) $dataUserTechInv['auto_extend'] === '1' && (int) $dataUserTechInv['auto_extend_attempts'] === 2 && (int) $dataUserTechInv['auto_extend_last_attempt'] === 12345);
check('DataUser transient failure starts technical state and aligned retry schedule', (int) $dataUserTechInv['auto_extend_tech_started_at'] >= $dataUserTechBefore && (int) $dataUserTechInv['auto_extend_next_retry_at'] % 300 === 0 && (int) $dataUserTechInv['auto_extend_next_retry_at'] > $dataUserTechBefore && (int) $dataUserTechInv['auto_extend_msg_at'] >= $dataUserTechBefore);
check('DataUser transient failure sends one forced notice without raw error or secret', count($GLOBALS['TEST']['messages']) === 1 && messagesContaining('autoRenewTechRetry') === 1 && messagesContaining('Connection timed out') === 0 && messagesContaining('secret-token') === 0);
check('DataUser transient failure report is localized, redacted and throttled once', count($GLOBALS['TEST']['reports']) === 1 && reportsContaining('خطای فنی') === 1 && reportsContaining('secret-token') === 0 && reportsContaining('[redacted]') === 1);

setupWorking(['auto_extend_retries' => 0, 'auto_extend_attempts' => 0]);
$GLOBALS['TEST']['rows']['product']['PROD1']['price_product'] = '100000';
$GLOBALS['TEST']['productsByCode']['PROD1']['price_product'] = '100000';
PanelRegistry::$driver->extendResult = ['status' => false, 'msg' => 'temporary panel error'];
runProcess(currentInvoice());
$extendTechInv = currentInvoice();
check('extend transient failure refunds before technical classification', count($GLOBALS['TEST']['adds']) === 1 && (float) $GLOBALS['TEST']['adds'][0][1] === 100000.0);
check('extend transient failure stays enabled without consuming a try even with zero retries configured', (string) $extendTechInv['auto_extend'] === '1' && (int) $extendTechInv['auto_extend_attempts'] === 0 && (int) $extendTechInv['auto_extend_tech_started_at'] > 0 && (int) $extendTechInv['auto_extend_next_retry_at'] > 0);

$repeatSeededStarted = time() - 100;
setupWorking(['auto_extend_tech_started_at' => $repeatSeededStarted, 'auto_extend_next_retry_at' => 1, 'auto_extend_msg_at' => time() - 10, 'auto_extend_attempts' => 2, 'auto_extend_last_attempt' => 555]);
persistSpec(json_encode(['renew_report_at' => time() - 60]));
PanelRegistry::$driver->live = ['status' => 'Unsuccessful', 'msg' => 'Connection timed out'];
runProcess(currentInvoice());
$repeatProcessInv = currentInvoice();
check('repeat process technical failure keeps started_at and advances aligned next_retry_at', (int) $repeatProcessInv['auto_extend_tech_started_at'] === $repeatSeededStarted && (int) $repeatProcessInv['auto_extend_next_retry_at'] > time() && (int) $repeatProcessInv['auto_extend_next_retry_at'] % 300 === 0);
check('repeat process technical failure leaves attempts/last untouched', (int) $repeatProcessInv['auto_extend_attempts'] === 2 && (int) $repeatProcessInv['auto_extend_last_attempt'] === 555);
check('repeat process technical failure sends no user notice and respects report throttle', count($GLOBALS['TEST']['messages']) === 0 && count($GLOBALS['TEST']['reports']) === 0);

setupWorking(['auto_extend_attempts' => 2, 'auto_extend_last_attempt' => 123, 'auto_extend_tech_started_at' => time() - 86400, 'auto_extend_next_retry_at' => 1, 'auto_extend_msg_at' => time() - 10]);
persistSpec(json_encode(['renew_report_at' => time() - 60]));
PanelRegistry::$driver->live = ['status' => 'Unsuccessful', 'msg' => 'Connection timed out'];
runProcess(currentInvoice());
$expiredProcessInv = currentInvoice();
check('process technical failure at 24h disables, clears tech state and preserves attempts/last', (string) $expiredProcessInv['auto_extend'] === '0' && (int) $expiredProcessInv['auto_extend_tech_started_at'] === 0 && (int) $expiredProcessInv['auto_extend_next_retry_at'] === 0 && (int) $expiredProcessInv['auto_extend_attempts'] === 2 && (int) $expiredProcessInv['auto_extend_last_attempt'] === 123);
check('process 24h expiry sends one forced expired notice and one terminal report', count($GLOBALS['TEST']['messages']) === 1 && messagesContaining('autoRenewTechExpired') === 1 && messagesContaining('autoRenewDisabled') === 0 && count($GLOBALS['TEST']['reports']) === 1 && reportsContaining('تمدید خودکار پس از ۲۴ ساعت خطای فنی غیرفعال شد') === 1);
runProcess($expiredProcessInv);
check('disabled technical invoice is not processed on later cron runs', count($GLOBALS['TEST']['messages']) === 1 && count($GLOBALS['TEST']['reports']) === 1 && extendCalls() === 0 && (int) currentInvoice()['auto_extend_attempts'] === 2);

$catchPos = strpos($autoextendSrc2, '} catch (Throwable $e) {');
$catchEndPos = strpos($autoextendSrc2, 'function autoExtendProcess', $catchPos === false ? 0 : $catchPos);
$outerCatchSrc = ($catchPos !== false && $catchEndPos !== false) ? substr($autoextendSrc2, $catchPos, $catchEndPos - $catchPos) : '';
check('outer cron Throwable routes to technical handler with bot reason', $outerCatchSrc !== '' && strpos($outerCatchSrc, "autoExtendHandleTechnicalFailure(\$current, 'exception: ' . \$e->getMessage(), \$throttleSeconds, (string) (\$current['Service_location'] ?? ''), 'bot');") !== false && strpos($outerCatchSrc, 'autoExtendHandleFailure(') === false);
check('outer cron technical bookkeeping stays inside inner try/catch with log', $outerCatchSrc !== '' && strpos($outerCatchSrc, 'catch (Throwable $e2)') !== false && strpos($outerCatchSrc, "'mirza autoextend: failure bookkeeping failed: '") !== false);

$silentBase = ['auto_extend_attempts' => 2, 'auto_extend_last_attempt' => 555, 'auto_extend_tech_started_at' => time() - 50, 'auto_extend_next_retry_at' => time() + 300];
setupWorking($silentBase, ['status' => 'active', 'expire' => time() + 100 * 86400, 'data_limit' => 10737418240, 'used_traffic' => 1]);
runProcess(currentInvoice());
$notDueInv = currentInvoice();
check('not-due silent path leaves attempts and technical state untouched', (int) $notDueInv['auto_extend_attempts'] === 2 && (int) $notDueInv['auto_extend_last_attempt'] === 555 && (int) $notDueInv['auto_extend_tech_started_at'] === $silentBase['auto_extend_tech_started_at'] && (int) $notDueInv['auto_extend_next_retry_at'] === $silentBase['auto_extend_next_retry_at'] && count($GLOBALS['TEST']['messages']) === 0 && count($GLOBALS['TEST']['reports']) === 0);

setupWorking($silentBase);
unset($GLOBALS['TEST']['rows']['user'][7]);
runProcess(currentInvoice());
$missingUserInv = currentInvoice();
check('missing-user silent path leaves attempts, technical state and notifications untouched', (int) $missingUserInv['auto_extend_attempts'] === 2 && (int) $missingUserInv['auto_extend_last_attempt'] === 555 && (int) $missingUserInv['auto_extend_tech_started_at'] === $silentBase['auto_extend_tech_started_at'] && (int) $missingUserInv['auto_extend_next_retry_at'] === $silentBase['auto_extend_next_retry_at'] && count($GLOBALS['TEST']['messages']) === 0 && count($GLOBALS['TEST']['reports']) === 0);

setupWorking(array_merge($silentBase, ['price_product' => '70000']), ['status' => 'active', 'expire' => time() + 1800, 'data_limit' => 10737418240, 'used_traffic' => 1]);
$GLOBALS['TEST']['rows']['product']['PROD1']['price_product'] = '100000';
$GLOBALS['TEST']['productsByCode']['PROD1']['price_product'] = '100000';
persistSpec(json_encode(['price_lock' => 0]));
runProcess(currentInvoice());
$priceHoldInv = currentInvoice();
check('price-hold silent path leaves attempts and technical state untouched', (int) $priceHoldInv['auto_extend_attempts'] === 2 && (int) $priceHoldInv['auto_extend_last_attempt'] === 555 && (int) $priceHoldInv['auto_extend_tech_started_at'] === $silentBase['auto_extend_tech_started_at'] && (int) $priceHoldInv['auto_extend_next_retry_at'] === $silentBase['auto_extend_next_retry_at'] && messagesContaining('autoRenewTechRetry') === 0 && messagesContaining('autoRenewDisabled') === 0);

setupWorking(['auto_extend_tech_started_at' => time() - 90000, 'auto_extend_next_retry_at' => 5, 'auto_extend_retries' => 2]);
$GLOBALS['TEST']['rows']['marzban_panel']['p1']['status'] = 'disabled';
runProcess(currentInvoice());
check('a business failure clears stale technical state before a later episode', (int) currentInvoice()['auto_extend_tech_started_at'] === 0 && (int) currentInvoice()['auto_extend_next_retry_at'] === 0 && (string) currentInvoice()['auto_extend'] === '1' && (int) currentInvoice()['auto_extend_attempts'] === 1);
$GLOBALS['TEST']['rows']['marzban_panel']['p1']['status'] = 'active';
$freshTechBefore = time();
PanelRegistry::$driver->live = ['status' => 'Unsuccessful', 'msg' => 'Connection timed out'];
runProcess(currentInvoice());
$freshTechInv = currentInvoice();
check('subsequent technical failure starts a fresh 24h episode', (int) $freshTechInv['auto_extend_tech_started_at'] >= $freshTechBefore && (int) $freshTechInv['auto_extend_next_retry_at'] > $freshTechBefore && (string) $freshTechInv['auto_extend'] === '1' && (int) $freshTechInv['auto_extend_attempts'] === 1);

check('retry-policy comment documents technical-vs-business policy', strpos($autoextendSrc2, 'Panel outages do count as') === false && strpos($autoextendSrc2, 'technical failures') !== false);

/* ------------------------------------------------------------------ *
 * (i) Setup asks for the retry budget (static checks)
 * ------------------------------------------------------------------ */

section('(i) setup asks for the retry budget');

$indexSrc = (string) file_get_contents(__DIR__ . '/../index.php');
$functionSrc = (string) file_get_contents(__DIR__ . '/../function.php');
$invoiceSchemaSrc = (string) file_get_contents(__DIR__ . '/../db/tables/invoice.php');

check('index.php handles the autoextretry callback', strpos($indexSrc, "preg_match('/^autoextretry_([0-2])_(\\w+)/'") !== false);
check(
    'the retry question is asked after the price policy',
    strpos($indexSrc, 'promptAutoExtendRetries') !== false
    && strpos($indexSrc, 'autoextprice_') < strpos($indexSrc, 'autoextretry_')
);
check('function.php defines the retry prompt', strpos($functionSrc, 'function promptAutoExtendRetries') !== false);
check(
    'function.php offers 0, 1 and 2 retries',
    strpos($functionSrc, 'autoextretry_0_') !== false
    && strpos($functionSrc, 'autoextretry_1_') !== false
    && strpos($functionSrc, 'autoextretry_2_') !== false
);
check('function.php persists the retry budget', strpos($functionSrc, 'auto_extend_retries') !== false);
check('function.php resets attempts when auto-renew is enabled', strpos($functionSrc, 'auto_extend_attempts') !== false);
check(
    'invoice schema declares the retry column with default 1',
    strpos($invoiceSchemaSrc, "['auto_extend_retries', '1', 'INT NOT NULL DEFAULT 1']") !== false
);
check(
    'invoice schema declares the attempts column with default 0',
    strpos($invoiceSchemaSrc, "['auto_extend_attempts', '0', 'INT NOT NULL DEFAULT 0']") !== false
);
check(
    'invoice schema declares the last-attempt column',
    strpos($invoiceSchemaSrc, "['auto_extend_last_attempt', '0', 'INT NOT NULL DEFAULT 0']") !== false
);

$migrationPath = __DIR__ . '/../db/migrations/021_invoice_auto_extend_numeric.php';
$migrationSrc = is_file($migrationPath) ? (string) file_get_contents($migrationPath) : '';
check('migration 021 exists', $migrationSrc !== '');
check(
    'migration 021 declares retries as INT default 1',
    strpos($migrationSrc, "'auto_extend_retries' => ['INT NOT NULL DEFAULT 1'") !== false
);
check(
    'migration 021 declares attempts as INT default 0',
    strpos($migrationSrc, "'auto_extend_attempts' => ['INT NOT NULL DEFAULT 0'") !== false
);
check(
    'migration 021 declares last attempt as INT default 0',
    strpos($migrationSrc, "'auto_extend_last_attempt' => ['INT NOT NULL DEFAULT 0'") !== false
);
check(
    'migration 021 repairs lazily-created VARCHAR columns',
    strpos($migrationSrc, 'information_schema.COLUMNS') !== false
    && strpos($migrationSrc, 'MODIFY') !== false
);
check(
    'migration 021 resets corrupt values before converting the type',
    strpos($migrationSrc, ':reset') !== false
    && strpos($migrationSrc, ':modify') !== false
    && strpos($migrationSrc, ':reset') < strpos($migrationSrc, ':modify')
);
check(
    'autoextend reads/writes the last-attempt timestamp',
    strpos($autoextendSrc2, 'auto_extend_last_attempt') !== false
    && strpos($autoextendSrc2, 'AUTOEXTEND_ATTEMPT_WINDOW') !== false
);

$techSchemaSrc = (string) file_get_contents(__DIR__ . '/../db/tables/invoice.php');
check(
    'invoice schema declares tech started column default 0',
    strpos($techSchemaSrc, "['auto_extend_tech_started_at', '0', 'INT NOT NULL DEFAULT 0']") !== false
);
check(
    'invoice schema declares next retry column default 0',
    strpos($techSchemaSrc, "['auto_extend_next_retry_at', '0', 'INT NOT NULL DEFAULT 0']") !== false
);
$techMigrationPath = __DIR__ . '/../db/migrations/030_invoice_auto_extend_tech_retry.php';
$techMigrationSrc = is_file($techMigrationPath) ? (string) file_get_contents($techMigrationPath) : '';
check('migration 030 exists', $techMigrationSrc !== '');
check(
    'migration 030 closure signature + tableExists guard',
    strpos($techMigrationSrc, 'return static function (PDO $pdo, Schema $schema): void') !== false
    && strpos($techMigrationSrc, "\$schema->tableExists('invoice')") !== false
);
check(
    'migration 030 has guarded idempotent ADD COLUMN for both tech columns',
    strpos($techMigrationSrc, 'auto_extend_tech_started_at') !== false
    && strpos($techMigrationSrc, 'auto_extend_next_retry_at') !== false
    && strpos($techMigrationSrc, "\$schema->hasColumn('invoice', \$column)") !== false
    && substr_count($techMigrationSrc, 'ALTER TABLE `invoice` ADD COLUMN') === 1
    && strpos($techMigrationSrc, '`$column` INT NOT NULL DEFAULT 0') !== false
    && strpos($techMigrationSrc, '[db:migration:invoice_auto_extend_tech_retry:$scope]') !== false
);
$ciWorkflowSrc = (string) file_get_contents(__DIR__ . '/../.github/workflows/ci.yml');
check(
    'CI schema health asserts both technical retry columns',
    strpos($ciWorkflowSrc, '"auto_extend_tech_started_at"') !== false
    && strpos($ciWorkflowSrc, '"auto_extend_next_retry_at"') !== false
);

// #14: a successful manual renewal clears the auto-renew retry episode.
$resetHelperAt = strpos($functionSrc, 'function resetAutoExtendRetryBudget');
$resetHelper = $resetHelperAt === false ? '' : substr($functionSrc, $resetHelperAt, 1400);
check('function.php defines the retry-budget reset helper', $resetHelper !== '');
check(
    'the helper clears attempts and the last-attempt marker',
    strpos($resetHelper, 'update("invoice", "auto_extend_attempts", "0"') !== false
    && strpos($resetHelper, 'update("invoice", "auto_extend_last_attempt", "0"') !== false
);
check(
    'the helper is guarded on the columns existing',
    strpos($resetHelper, "array_key_exists('auto_extend_attempts'") !== false
    && strpos($resetHelper, "array_key_exists('auto_extend_last_attempt'") !== false
);
$manualRenewAt = strpos($indexSrc, 'update("invoice", "Status", "active", "id_invoice", $id_invoice);');
$manualRenewWindow = $manualRenewAt === false ? '' : substr($indexSrc, $manualRenewAt, 500);
check(
    'index.php resets the episode after a successful manual renewal',
    $manualRenewWindow !== '' && strpos($manualRenewWindow, 'resetAutoExtendRetryBudget($id_invoice, $nameloc)') !== false
);
$reconcileAt = strpos($functionSrc, 'update("service_other", "status", "paid", "id", $service_order[\'id\']);');
$reconcileWindow = $reconcileAt === false ? '' : substr($functionSrc, $reconcileAt, 500);
check(
    'function.php resets the episode after a reconciled manual renewal',
    $reconcileWindow !== '' && strpos($reconcileWindow, 'resetAutoExtendRetryBudget(') !== false
);

foreach (['fa', 'en', 'ru', 'zh'] as $localeName) {
    $localeSrc = (string) file_get_contents(__DIR__ . '/../lang/' . $localeName . '.php');
    check("$localeName asks how many retries", strpos($localeSrc, 'autoRenewRetriesAsk') !== false);
    check("$localeName explains the retry after the first recharge", strpos($localeSrc, 'autoRenewRetriesNote') !== false);
}
foreach (['fa', 'en', 'ru', 'zh'] as $localeName) {
    $localeSrc = (string) file_get_contents(__DIR__ . '/../lang/' . $localeName . '.php');
    $disabledAt = strpos($localeSrc, "'autoRenewDisabled'");
    $disabledBlock = $disabledAt === false ? '' : substr($localeSrc, $disabledAt, 600);
    check(
        "$localeName exhaustion notice includes {attempts} and {reason}",
        strpos($disabledBlock, '{attempts}') !== false && strpos($disabledBlock, '{reason}') !== false
    );
    check("$localeName defines the recharge hint", strpos($localeSrc, 'autoRenewRecharged') !== false);
    check("$localeName defines the balance reason", strpos($localeSrc, 'autoRenewReasonBalance') !== false);
    check("$localeName defines the panel reason", strpos($localeSrc, 'autoRenewReasonPanel') !== false);
    check("$localeName defines the config reason", strpos($localeSrc, 'autoRenewReasonConfig') !== false);
}
$faSrc = (string) file_get_contents(__DIR__ . '/../lang/fa.php');
check('fa explains that renewal retries after the first wallet recharge', strpos($faSrc, 'پس از اولین شارژ کیف پول') !== false);

$techLocaleKeys = ['autoRenewTechRetry', 'autoRenewTechExpired', 'autoRenewReasonBot'];
foreach (['fa', 'en', 'ru', 'zh'] as $techLocaleName) {
    $techLocaleSrc = (string) file_get_contents(__DIR__ . '/../lang/' . $techLocaleName . '.php');
    foreach ($techLocaleKeys as $techLocaleKey) {
        check(
            "$techLocaleName defines $techLocaleKey",
            (bool) preg_match('/\'' . preg_quote($techLocaleKey, '/') . '\'\s*=>/', $techLocaleSrc)
        );
    }
    foreach (['autoRenewTechRetry', 'autoRenewTechExpired'] as $techNoticeKey) {
        $techKeyAt = strpos($techLocaleSrc, "'" . $techNoticeKey . "' =>");
        $techKeyBlock = $techKeyAt === false ? '' : substr($techLocaleSrc, $techKeyAt, 420);
        check(
            "$techLocaleName $techNoticeKey has {username} and {reason} placeholders and no raw error placeholder",
            $techKeyBlock !== ''
            && strpos($techKeyBlock, '{username}') !== false
            && strpos($techKeyBlock, '{reason}') !== false
            && strpos($techKeyBlock, '{error}') === false
            && strpos($techKeyBlock, '{err}') === false
        );
    }
    $techExpiredAt = strpos($techLocaleSrc, "'autoRenewTechExpired' =>");
    // mb_strcut keeps the 500-byte window without splitting a multibyte character; preg_match with /u returns false on invalid UTF-8.
    $techExpiredBlock = $techExpiredAt === false ? '' : mb_strcut($techLocaleSrc, $techExpiredAt, 500);
    check(
        "$techLocaleName expiry template tells the user to contact support",
        $techExpiredBlock !== '' && preg_match('/(support|پشتیبانی|поддержк|客服)/ui', $techExpiredBlock) === 1
    );
}
check('no ar bot dictionary exists (ar falls back to fa)', !is_file(__DIR__ . '/../lang/ar.php'));
check(
    'autoExtendUserTexts keeps the ar/fa file-exists fallback',
    strpos($autoextendSrc2, "in_array(\$lang, ['fa', 'en', 'ar', 'ru', 'zh'], true)") !== false
    && strpos($autoextendSrc2, "file_exists(__DIR__ . '/../lang/' . \$lang . '.php')") !== false
);

/* ------------------------------------------------------------------ *
 * (j) Technical retry scheduling constants/helper
 * ------------------------------------------------------------------ */

section('(j) technical retry scheduling');

check('AUTOEXTEND_TECH_RETRY_WINDOW is 86400', defined('AUTOEXTEND_TECH_RETRY_WINDOW') && AUTOEXTEND_TECH_RETRY_WINDOW === 86400);
check('AUTOEXTEND_TECH_RETRY_MIN_RUNS is 3', defined('AUTOEXTEND_TECH_RETRY_MIN_RUNS') && AUTOEXTEND_TECH_RETRY_MIN_RUNS === 3);
check('AUTOEXTEND_TECH_RETRY_MAX_RUNS is 5', defined('AUTOEXTEND_TECH_RETRY_MAX_RUNS') && AUTOEXTEND_TECH_RETRY_MAX_RUNS === 5);
check('AUTOEXTEND_TECH_CRON_INTERVAL is 300', defined('AUTOEXTEND_TECH_CRON_INTERVAL') && AUTOEXTEND_TECH_CRON_INTERVAL === 300);
check('scheduler run 3 aligns to the third future cron tick', autoExtendTechNextRetryAt(1700000250, 0, 3) === 1700001000);
check('scheduler run 4 aligns to the fourth future cron tick', autoExtendTechNextRetryAt(1700000250, 0, 4) === 1700001300);
check('scheduler run 5 aligns to the fifth future cron tick', autoExtendTechNextRetryAt(1700000250, 0, 5) === 1700001600);
check('scheduler treats a tick-aligned now consistently', autoExtendTechNextRetryAt(1700000100, 0, 3) === 1700001000);
check('scheduler treats the last second of a tick consistently', autoExtendTechNextRetryAt(1700000399, 0, 3) === 1700001000);
check('scheduler random default stays within 3..5 runs', in_array(autoExtendTechNextRetryAt(1700000250, 0, null), [1700001000, 1700001300, 1700001600], true));
check('scheduler clamps runs above 5', autoExtendTechNextRetryAt(1700000250, 0, 99) === 1700001600);
check('scheduler clamps runs below 3', autoExtendTechNextRetryAt(1700000250, 0, -5) === 1700001000);
check('scheduler clamps a retry to the expiry tick', autoExtendTechNextRetryAt(1700086200, 1700000200, 3) === 1700086800);
check('scheduler does not clamp a retry before the expiry tick', autoExtendTechNextRetryAt(1700000250, 1700000200, 3) === 1700001000);

$techResetAt = strpos($functionSrc, 'function resetAutoExtendRetryBudget');
$techResetSlice = $techResetAt === false ? '' : substr($functionSrc, $techResetAt, 1800);
check('reset helper clears technical retry columns', $techResetSlice !== '' && strpos($techResetSlice, 'update("invoice", "auto_extend_tech_started_at", "0"') !== false && strpos($techResetSlice, 'update("invoice", "auto_extend_next_retry_at", "0"') !== false);
check('reset helper guards technical columns with array_key_exists', $techResetSlice !== '' && strpos($techResetSlice, "array_key_exists('auto_extend_tech_started_at', \$invoiceRow)") !== false && strpos($techResetSlice, "array_key_exists('auto_extend_next_retry_at', \$invoiceRow)") !== false);
$techResetDocAt = strpos($functionSrc, "/**\n * Start a fresh auto-renew retry episode");
$techResetDocSlice = $techResetDocAt === false ? '' : substr($functionSrc, $techResetDocAt, 2200);
check('reset helper docblock references migration 030', $techResetDocSlice !== '' && strpos($techResetDocSlice, 'migration 030') !== false);
$techSaveSpecAt = strpos($functionSrc, 'function saveAutoExtendSpec');
$techUnsupportedAt = strpos($functionSrc, 'function autoExtendUnsupportedReason');
$techSaveSpecSlice = ($techSaveSpecAt !== false && $techUnsupportedAt !== false && $techUnsupportedAt > $techSaveSpecAt) ? substr($functionSrc, $techSaveSpecAt, $techUnsupportedAt - $techSaveSpecAt) : '';
check('saveAutoExtendSpec clears both technical columns owner-pinned', $techSaveSpecSlice !== '' && strpos($techSaveSpecSlice, 'update("invoice", "auto_extend_tech_started_at", "0", "id_invoice", $idInvoice, "id_user", $ownerId);') !== false && strpos($techSaveSpecSlice, 'update("invoice", "auto_extend_next_retry_at", "0", "id_invoice", $idInvoice, "id_user", $ownerId);') !== false && substr_count($techSaveSpecSlice, '"id_user", $ownerId') === 6);
check('bot auto-renew off clears both technical columns', strpos($indexSrc, 'update("invoice", "auto_extend_tech_started_at", "0", "id_invoice", $id_invoice);') !== false && strpos($indexSrc, 'update("invoice", "auto_extend_next_retry_at", "0", "id_invoice", $id_invoice);') !== false);

/* ------------------------------------------------------------------ *
 * Result
 * ------------------------------------------------------------------ */

echo "\n----------------------------------------\n";
echo "Passed: $passed   Failed: " . count($failed) . "\n";
if ($failed) {
    echo "\nFAILED ASSERTIONS:\n";
    foreach ($failed as $name) {
        echo "  - $name\n";
    }
    echo "\nRESULT: RED (regressions reproduced)\n";
    exit(1);
}
echo "\nRESULT: GREEN (all regressions fixed)\n";
exit(0);
