<?php
/**
 * Regression guard for the unused-subscription cleanup cron.
 *
 * Two layers:
 *  - static checks that the wiring (job registration, settings, admin UI,
 *    language keys) stays in place,
 *  - behavioral checks that run the real cronbot/cleanup_unused.php helpers
 *    against in-memory panel/database stubs (no DB, no Telegram, no network).
 *
 * Run from the repo root: php tests/cleanup_unused_regression.php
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

function segment(string $source, string $startNeedle, string $endNeedle, int $window = 6000): string
{
    $start = strpos($source, $startNeedle);
    if ($start === false) {
        return '';
    }
    $end = strpos($source, $endNeedle, $start + strlen($startNeedle));
    $length = $end === false ? $window : $end - $start;
    return substr($source, $start, $length);
}

/* ================================================================== *
 * Static checks: wiring stays in place
 * ================================================================== */

echo "== wiring ==\n";

$jobs = src('cronbot/jobs.php');
check('cleanup job is registered', strpos($jobs, "'job' => 'cleanup_unused'") !== false);
check(
    'cleanup job runs daily',
    preg_match("/'job'\\s*=>\\s*'cleanup_unused',\\s*'schedule'\\s*=>\\s*'\\d+ \\d+ \\* \\* \\*'/", $jobs) === 1
);

$shopSettings = src('db/tables/shopSetting.php');
check('cleanup toggle is seeded off by default', strpos($shopSettings, "'statuscleanup' => 'offcleanup'") !== false);
check('cleanup days are seeded to 30', strpos($shopSettings, "'cleanupdays' => '30'") !== false);
check('cleanup notification is seeded on', strpos($shopSettings, "'cleanupnotify' => 'oncleanupnotify'") !== false);

$settingsSrc = src('panel/settings.php');
$cleanupHandler = segment($settingsSrc, "'save_cleanup'", 'save_discount');
check('admin settings expose the cleanup action', strpos($settingsSrc, 'value="save_cleanup"') !== false);
check('cleanup handler verifies CSRF', strpos($cleanupHandler, 'csrf_check_post()') !== false);
check('cleanup handler persists the toggle', strpos($cleanupHandler, "setShopSettingValue('statuscleanup'") !== false);
check('cleanup handler persists the days', strpos($cleanupHandler, "setShopSettingValue('cleanupdays'") !== false);
check('admin page has the days field', strpos($settingsSrc, 'name="cleanup_days"') !== false);
check('admin page is administrator-gated', strpos($settingsSrc, 'require_auth();') !== false);

$fa = src('lang/fa.php');
$en = src('lang/en.php');
check('fa has the customer cleanup notice', strpos($fa, "'cleanupUnusedRemoved'") !== false);
check('en has the customer cleanup notice', strpos($en, "'cleanupUnusedRemoved'") !== false);
check('fa has the admin cleanup report', strpos($fa, "'cleanupUnused' =>") !== false);
check('en has the admin cleanup report', strpos($en, "'cleanupUnused' =>") !== false);

$cron = src('cronbot/cleanup_unused.php');
check('cron supports --dry-run', strpos($cron, "'--dry-run'") !== false);
check('cron removes panel users through ManagePanel', strpos($cron, 'RemoveUser(') !== false);
check('cron never deletes Payment_report history', strpos($cron, 'DELETE FROM Payment_report') === false);
check('cron deletes the invoice only by id after removal', strpos($cron, 'DELETE FROM invoice WHERE id_invoice = ?') !== false);
check('cron filters service_other by username', strpos($cron, 'DELETE FROM service_other WHERE username = ?') !== false);
check(
    'cron paginates instead of starving the oldest rows',
    strpos($cron, 'cleanup_unused_cursor.json') !== false && strpos($cron, 'id_invoice > :cursor') !== false
);

/* ================================================================== *
 * Behavioral harness
 * ================================================================== */

define('CLEANUP_UNUSED_TEST_MODE', true);

$GLOBALS['TEST'] = [
    'updates' => [],
    'messages' => [],
    'pdo_sql' => [],
    'pdo_execs' => [],
    'user_lang' => 'fa',
];

class FakeCleanupStatement
{
    private $sql;

    public function __construct($sql)
    {
        $this->sql = $sql;
    }

    public function execute($params = [])
    {
        $GLOBALS['TEST']['pdo_execs'][] = [$this->sql, $params];
        return true;
    }

    public function fetch($mode = null)
    {
        return false;
    }

    public function fetchColumn()
    {
        if (stripos($this->sql, 'SELECT COUNT(*) FROM invoice') !== false) {
            return $GLOBALS['TEST']['sibling_count'] ?? 0;
        }
        return false;
    }

    public function rowCount()
    {
        return 1;
    }
}

class FakeCleanupPdo
{
    public function prepare($sql)
    {
        $GLOBALS['TEST']['pdo_sql'][] = $sql;
        return new FakeCleanupStatement($sql);
    }
}

$GLOBALS['pdo'] = new FakeCleanupPdo();

class FakeCleanupPanel
{
    public $live = ['status' => 'active', 'used_traffic' => 100, 'online_at' => null];
    public $removeResult = ['status' => true, 'msg' => 'ok'];
    public $removeCalls = 0;
    public $dataCalls = 0;

    public function DataUser($panelName, $username)
    {
        $this->dataCalls++;
        return $this->live;
    }

    public function RemoveUser($panelName, $username)
    {
        $this->removeCalls++;
        return $this->removeResult;
    }
}

function select($table, $field, $whereField = null, $whereValue = null, $type = 'select', $options = [])
{
    if ($table === 'user') {
        return ['lang' => $GLOBALS['TEST']['user_lang']];
    }
    return false;
}

function update($table, $field, $newValue, $whereField = null, $whereValue = null)
{
    $GLOBALS['TEST']['updates'][] = [$table, $field, $newValue, $whereField, $whereValue];
}

function sendmessage($chat_id, $text, $keyboard = null, $parse_mode = null, $bot_token = null)
{
    $GLOBALS['TEST']['messages'][] = ['chat_id' => $chat_id, 'text' => $text];
    return true;
}

function languagechange($dir = null, $lang = 'fa')
{
    return [
        'users' => [
            'notify' => [
                'cleanupUnusedRemoved' => 'SERVICE %s INACTIVE %s DAYS',
            ],
        ],
    ];
}

function bustPanelDataCache($panelName, $username)
{
}

function telegram($method, $datas = [], $token = null)
{
    return true;
}

require_once __DIR__ . '/../cronbot/cleanup_unused.php';

$now = time();

function cleanupInvoice(array $overrides = []): array
{
    global $now;
    return array_merge([
        'id_invoice' => 'INV1',
        'id_user' => '42',
        'username' => 'alice',
        'Service_location' => 'p1',
        'time_sell' => (string) ($now - 120 * 86400),
        'Status' => 'end_of_time',
        'notifctions' => json_encode(['volume' => false, 'time' => false]),
        'bottype' => null,
    ], $overrides);
}

function resetCleanupTest(): void
{
    $GLOBALS['TEST']['updates'] = [];
    $GLOBALS['TEST']['messages'] = [];
    $GLOBALS['TEST']['pdo_sql'] = [];
    $GLOBALS['TEST']['pdo_execs'] = [];
    $GLOBALS['TEST']['user_lang'] = 'fa';
    $GLOBALS['TEST']['sibling_count'] = 0;
}

function cleanupWroteDatabase(): bool
{
    foreach ($GLOBALS['TEST']['pdo_execs'] as $exec) {
        if (preg_match('/^\s*(DELETE|UPDATE|INSERT|REPLACE)/i', $exec[0]) === 1) {
            return true;
        }
    }
    return false;
}

function cleanupDeletedInvoice(): bool
{
    foreach ($GLOBALS['TEST']['pdo_sql'] as $sql) {
        if (stripos($sql, 'DELETE FROM invoice') !== false) {
            return true;
        }
    }
    return false;
}

function cleanupExecSql(string $needle): array
{
    $found = [];
    foreach ($GLOBALS['TEST']['pdo_execs'] as $exec) {
        if (stripos($exec[0], $needle) !== false) {
            $found[] = $exec;
        }
    }
    return $found;
}

$onSettings = cleanupUnusedSettings([
    'statuscleanup' => 'oncleanup',
    'cleanupdays' => '30',
    'cleanupnotify' => 'oncleanupnotify',
]);

/* ================================================================== *
 * Behavioral checks
 * ================================================================== */

echo "\n== status safety ==\n";
check('refuses active rows', !cleanupUnusedStatusAllowed('active'));
check('refuses send_on_hold rows', !cleanupUnusedStatusAllowed('send_on_hold'));
check('refuses sendedwarn rows', !cleanupUnusedStatusAllowed('sendedwarn'));
check('refuses empty status', !cleanupUnusedStatusAllowed(''));
check(
    'accepts the terminal statuses',
    cleanupUnusedStatusAllowed('end_of_time')
    && cleanupUnusedStatusAllowed('end_of_volume')
    && cleanupUnusedStatusAllowed('disabled')
    && cleanupUnusedStatusAllowed('disablebyadmin')
    && cleanupUnusedStatusAllowed('removeTime')
    && cleanupUnusedStatusAllowed('removevolume')
    && cleanupUnusedStatusAllowed('failed')
    && cleanupUnusedStatusAllowed('unsuccessful')
);

echo "\n== settings ==\n";
$defaults = cleanupUnusedSettings([]);
check('cleanup is off by default', $defaults['enabled'] === false);
check('cleanup days default to 30', $defaults['days'] === 30);
check('notification defaults to on', $defaults['notify'] === true);
check('toggle on enables cleanup', cleanupUnusedSettings(['statuscleanup' => 'oncleanup'])['enabled'] === true);
check('toggle off disables cleanup', cleanupUnusedSettings(['statuscleanup' => 'offcleanup'])['enabled'] === false);
check(
    'invalid day values fall back to 30',
    cleanupUnusedSettings(['cleanupdays' => 'abc'])['days'] === 30
    && cleanupUnusedSettings(['cleanupdays' => '0'])['days'] === 30
    && cleanupUnusedSettings(['cleanupdays' => '5000'])['days'] === 30
);
check('notification can be disabled', cleanupUnusedSettings(['cleanupnotify' => 'offcleanupnotify'])['notify'] === false);

echo "\n== N-day rule ==\n";
check('29 days is not enough', !cleanupUnusedIsStale($now - 29 * 86400, $now, 30));
check('exactly N days is enough', cleanupUnusedIsStale($now - 30 * 86400, $now, 30));
check('more than N days is enough', cleanupUnusedIsStale($now - 31 * 86400, $now, 30));
check('unknown activity is never stale', !cleanupUnusedIsStale(null, $now, 30));

resetCleanupTest();
$panel = new FakeCleanupPanel();
$panel->live = ['status' => 'active', 'used_traffic' => 10, 'online_at' => date('Y-m-d H:i:s', $now - 10 * 86400)];
$result = cleanupUnusedProcess(cleanupInvoice(), $panel, $onSettings, $now);
check('recent panel activity blocks cleanup', $result['action'] === 'skipped' && stripos($result['reason'], 'used') !== false);
check('no removal is attempted when recently used', $panel->removeCalls === 0 && !cleanupDeletedInvoice());

resetCleanupTest();
$panel = new FakeCleanupPanel();
$panel->live = ['status' => 'active', 'used_traffic' => 10, 'online_at' => date('Y-m-d H:i:s', $now - 40 * 86400)];
$result = cleanupUnusedProcess(cleanupInvoice(), $panel, $onSettings, $now);
check('deletes after N days of inactivity', $result['action'] === 'deleted' && cleanupDeletedInvoice());

echo "\n== activity evidence ==\n";
resetCleanupTest();
$panel = new FakeCleanupPanel();
$panel->live = ['status' => 'active', 'used_traffic' => 10];
$result = cleanupUnusedProcess(cleanupInvoice(), $panel, $onSettings, $now);
check('time_sell alone is not enough for a used service', $result['action'] === 'skipped' && $result['reason'] === 'no activity evidence');
check('no evidence means no removal', $panel->removeCalls === 0 && !cleanupDeletedInvoice());

resetCleanupTest();
$panel = new FakeCleanupPanel();
$panel->live = ['status' => 'active', 'used_traffic' => 0];
$result = cleanupUnusedProcess(cleanupInvoice(), $panel, $onSettings, $now);
check('a never-used service can expire from time_sell', $result['action'] === 'deleted');

resetCleanupTest();
$panel = new FakeCleanupPanel();
$panel->live = ['status' => 'active', 'used_traffic' => 10];
$cached = ['data' => json_encode(['used_traffic' => 10]), 'fetched_at' => $now - 40 * 86400];
$result = cleanupUnusedProcess(cleanupInvoice(), $panel, $onSettings, $now, false, $cached);
check('an old unchanged snapshot proves inactivity', $result['action'] === 'deleted');

resetCleanupTest();
$panel = new FakeCleanupPanel();
$panel->live = ['status' => 'active', 'used_traffic' => 10];
$cached = ['data' => json_encode(['used_traffic' => 5]), 'fetched_at' => $now - 40 * 86400];
$result = cleanupUnusedProcess(cleanupInvoice(), $panel, $onSettings, $now, false, $cached);
check('traffic since the snapshot blocks cleanup', $result['action'] === 'skipped');

resetCleanupTest();
$panel = new FakeCleanupPanel();
$panel->live = ['status' => 'active', 'used_traffic' => 10, 'last_subscription_update' => date('Y-m-d H:i:s', $now - 3 * 86400)];
$result = cleanupUnusedProcess(cleanupInvoice(), $panel, $onSettings, $now);
check('last_subscription_update blocks cleanup', $result['action'] === 'skipped');

resetCleanupTest();
$panel = new FakeCleanupPanel();
$panel->live = ['status' => 'active', 'used_traffic' => 10];
$cached = ['data' => json_encode(['used_traffic' => 10]), 'fetched_at' => $now - 40 * 86400];
$result = cleanupUnusedProcess(cleanupInvoice(), $panel, $onSettings, $now, false, $cached, $now - 10 * 86400);
check('a recent extension blocks cleanup', $result['action'] === 'skipped');

echo "\n== panel safety ==\n";
resetCleanupTest();
$panel = new FakeCleanupPanel();
$panel->live = ['status' => 'Unsuccessful', 'msg' => 'timeout'];
$result = cleanupUnusedProcess(cleanupInvoice(), $panel, $onSettings, $now);
check('refuses when the panel is unreachable', $result['action'] === 'skipped' && $result['reason'] === 'panel unreachable');
check('unreachable panel means no removal', $panel->removeCalls === 0);
check('unreachable panel means no invoice delete', !cleanupDeletedInvoice());

resetCleanupTest();
$panel = new FakeCleanupPanel();
$panel->live = null;
$result = cleanupUnusedProcess(cleanupInvoice(), $panel, $onSettings, $now);
check('refuses when the panel returns nothing', $result['action'] === 'skipped' && !cleanupDeletedInvoice());

resetCleanupTest();
$panel = new FakeCleanupPanel();
$panel->live = ['status' => 'active', 'used_traffic' => 10, 'online_at' => date('Y-m-d H:i:s', $now - 40 * 86400)];
$panel->removeResult = ['status' => 'Unsuccessful', 'msg' => 'boom'];
$result = cleanupUnusedProcess(cleanupInvoice(), $panel, $onSettings, $now);
check('keeps the invoice when panel removal fails', $result['action'] === 'skipped' && stripos($result['reason'], 'removal failed') !== false);
check('failed removal deletes nothing', !cleanupDeletedInvoice());

resetCleanupTest();
$panel = new FakeCleanupPanel();
$panel->live = ['status' => false, 'msg' => 'error'];
$result = cleanupUnusedProcess(cleanupInvoice(), $panel, $onSettings, $now);
check('a falsy panel status counts as unreachable', $result['action'] === 'skipped' && $result['reason'] === 'panel unreachable');

echo "\n== duplicate service safety ==\n";
resetCleanupTest();
$GLOBALS['TEST']['sibling_count'] = 1;
$panel = new FakeCleanupPanel();
$panel->live = ['status' => 'active', 'used_traffic' => 10, 'online_at' => date('Y-m-d H:i:s', $now - 40 * 86400)];
$result = cleanupUnusedProcess(cleanupInvoice(), $panel, $onSettings, $now);
check('a live sibling invoice blocks removal', $result['action'] === 'skipped' && stripos($result['reason'], 'owns this service') !== false);
check('no panel removal when a live sibling exists', $panel->removeCalls === 0 && !cleanupDeletedInvoice());

echo "\n== notification ==\n";
resetCleanupTest();
$panel = new FakeCleanupPanel();
$panel->live = ['status' => 'active', 'used_traffic' => 10, 'online_at' => date('Y-m-d H:i:s', $now - 40 * 86400)];
$panel->removeResult = ['status' => 'Unsuccessful', 'msg' => 'boom'];
$invoice = cleanupInvoice();
cleanupUnusedProcess($invoice, $panel, $onSettings, $now);
check('customer is notified once before removal', count($GLOBALS['TEST']['messages']) === 1);
check(
    'notice includes service name and days',
    strpos($GLOBALS['TEST']['messages'][0]['text'], 'alice') !== false
    && strpos($GLOBALS['TEST']['messages'][0]['text'], '40') !== false
);
$invoice['notifctions'] = json_encode(['cleanup_notified_at' => $now]);
cleanupUnusedProcess($invoice, $panel, $onSettings, $now);
check('a second run does not notify again', count($GLOBALS['TEST']['messages']) === 1);

resetCleanupTest();
$panel = new FakeCleanupPanel();
$panel->live = ['status' => 'active', 'used_traffic' => 10, 'online_at' => date('Y-m-d H:i:s', $now - 40 * 86400)];
$noNotify = cleanupUnusedSettings(['statuscleanup' => 'oncleanup', 'cleanupdays' => '30', 'cleanupnotify' => 'offcleanupnotify']);
cleanupUnusedProcess(cleanupInvoice(), $panel, $noNotify, $now);
check('notification can be turned off', count($GLOBALS['TEST']['messages']) === 0);

resetCleanupTest();
$panel = new FakeCleanupPanel();
$panel->live = ['status' => 'active', 'used_traffic' => 10, 'online_at' => date('Y-m-d H:i:s', $now - 40 * 86400)];
$panel->removeResult = ['status' => 'Unsuccessful', 'msg' => 'boom'];
cleanupUnusedProcess(cleanupInvoice(['id_invoice' => 'INV2', 'username' => 'a<b&c']), $panel, $onSettings, $now);
check('notice escapes the service name', strpos($GLOBALS['TEST']['messages'][0]['text'], 'a&lt;b&amp;c') !== false);

echo "\n== dry run ==\n";
resetCleanupTest();
$panel = new FakeCleanupPanel();
$panel->live = ['status' => 'active', 'used_traffic' => 10, 'online_at' => date('Y-m-d H:i:s', $now - 40 * 86400)];
$result = cleanupUnusedProcess(cleanupInvoice(), $panel, $onSettings, $now, true);
check('dry run reports what would be deleted', $result['action'] === 'would_delete');
check('dry run does not remove from the panel', $panel->removeCalls === 0);
check('dry run writes no database rows', !cleanupWroteDatabase() && count($GLOBALS['TEST']['updates']) === 0);
check('dry run sends no message', count($GLOBALS['TEST']['messages']) === 0);

echo "\n== linked rows / history ==\n";
resetCleanupTest();
$panel = new FakeCleanupPanel();
$panel->live = ['status' => 'active', 'used_traffic' => 10, 'online_at' => date('Y-m-d H:i:s', $now - 40 * 86400)];
cleanupUnusedProcess(cleanupInvoice(), $panel, $onSettings, $now);
$otherDeletes = cleanupExecSql('DELETE FROM service_other');
check('service_other cleanup runs for the same username', count($otherDeletes) === 1 && $otherDeletes[0][1][0] === 'alice');
check('service_other cleanup only targets terminal statuses', count($otherDeletes) === 1 && !in_array('unpaid', $otherDeletes[0][1], true));
check('unpaid service_other rows are not terminal', !cleanupUnusedOtherStatusIsTerminal('unpaid'));
check('paid service_other rows are terminal', cleanupUnusedOtherStatusIsTerminal('paid'));
check('failed service_other rows are terminal', cleanupUnusedOtherStatusIsTerminal('failed'));
$paymentDeletes = cleanupExecSql('Payment_report');
check('a deletion run never touches Payment_report', count($paymentDeletes) === 0);

echo "\n== result helpers ==\n";
check('successful removal is recognised', cleanupUnusedRemovalSucceeded(['status' => true]) && cleanupUnusedRemovalSucceeded(['status' => 'success']));
check('failed removal is rejected', !cleanupUnusedRemovalSucceeded(['status' => 'Unsuccessful']) && !cleanupUnusedRemovalSucceeded(['status' => false]) && !cleanupUnusedRemovalSucceeded(null));

echo "\n----------------------------------------\n";
echo "Passed: {$passed}  Failed: {$failures}\n";
exit($failures === 0 ? 0 : 1);
