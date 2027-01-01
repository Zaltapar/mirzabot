<?php
/**
 * Regression tests for the representative period sales floor cron
 * (cronbot/agentfloor.php).
 *
 * Static source guards plus behavioral checks with a fake PDO.
 * Run from the repo root:  php tests/agent_floor_regression.php
 */

$root = dirname(__DIR__);
$fail = 0;

function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $name . "\n";
    if (!$ok) {
        $fail++;
    }
}

function src(string $path): string
{
    $content = @file_get_contents($path);

    return $content === false ? '' : $content;
}

// The first run must fail cleanly (one [FAIL], exit 1) instead of dying on a
// require fatal, so the test doubles as the TDD red step for the new cron.
if (!is_file($root . '/cronbot/agentfloor.php')) {
    check('cronbot/agentfloor.php exists', false);
    exit(1);
}

define('AGENT_FLOOR_TEST_MODE', true);
require_once $root . '/lib/amounts.php';
require_once $root . '/agent_sale_limits.php';

// ------------------------------------------------------------- fake DB layer

class AgentFloorFakeStmt
{
    private string $sql;
    /** @var array<string, mixed> */
    private array $bound = [];

    public function __construct(string $sql)
    {
        $this->sql = $sql;
    }

    #[\ReturnTypeWillChange]
    public function bindValue($param, $value, $type = PDO::PARAM_STR)
    {
        $this->bound[(string) $param] = $value;

        return true;
    }

    #[\ReturnTypeWillChange]
    public function execute($params = null): bool
    {
        $GLOBALS['floor_test']['sql'][] = $this->sql;
        $GLOBALS['floor_test']['exec'][] = [$this->sql, is_array($params) ? $params : []];

        return true;
    }

    #[\ReturnTypeWillChange]
    public function fetchColumn()
    {
        if (strpos($this->sql, 'SELECT bot_token FROM botsaz') !== false) {
            return $GLOBALS['floor_test']['bot_token'];
        }
        if (strpos($this->sql, 'SUM(price_product)') !== false) {
            return $GLOBALS['floor_test']['totals'][$this->bound[':start']] ?? 0;
        }
        if (strpos($this->sql, 'FROM service_other') !== false) {
            $key = $this->bound[':start_dt'] ?? '';
            return $GLOBALS['floor_test']['extension_totals'][$key] ?? 0;
        }

        return false;
    }

    #[\ReturnTypeWillChange]
    public function rowCount(): int
    {
        if (strpos($this->sql, 'UPDATE user SET agent =') !== false) {
            return $GLOBALS['floor_test']['claim_wins'] ? 1 : 0;
        }
        if (strpos($this->sql, 'minperiodcheck') !== false) {
            return (int) $GLOBALS['floor_test']['check_wins'];
        }
        if (strpos($this->sql, 'minperiodwarn') !== false) {
            return (int) $GLOBALS['floor_test']['warn_wins'];
        }

        return 0;
    }
}

/**
 * PDO double: the parent constructor is never called, so the overridden
 * transaction methods keep the real (uninitialized) ones from throwing.
 */
class AgentFloorFakePdo extends PDO
{
    private int $depth = 0;

    public function __construct()
    {
    }

    #[\ReturnTypeWillChange]
    public function prepare($sql, $options = [])
    {
        return new AgentFloorFakeStmt((string) $sql);
    }

    public function beginTransaction(): bool
    {
        $this->depth++;
        $GLOBALS['floor_test']['tx'][] = 'begin';

        return true;
    }

    public function commit(): bool
    {
        $this->depth--;
        $GLOBALS['floor_test']['tx'][] = 'commit';

        return true;
    }

    public function rollBack(): bool
    {
        $this->depth--;
        $GLOBALS['floor_test']['tx'][] = 'rollback';

        return true;
    }

    public function inTransaction(): bool
    {
        return $this->depth > 0;
    }
}

// ------------------------------------------------------------ bot/Db stubs

function select($table, $field, $whereField = null, $whereValue = null, $type = 'select', $options = [])
{
    if ($table === 'user' && $field === 'lang') {
        return ['lang' => $GLOBALS['floor_test']['lang']];
    }

    return [];
}

function languagechange($path_dir = null, string $lang = 'fa')
{
    $GLOBALS['floor_test']['languagechange'][] = $lang;

    return [
        'users' => [
            'agent' => [
                'floorWarningNotice' => 'warning current=%s floor=%s',
                'floorDemotedNotice' => 'demoted previous=%s floor=%s',
            ],
        ],
        'Admin' => [
            'reportgroup' => [
                'agentFloorGroupChanged' => 'changed id=%s username=%s floor=%s previous=%s',
            ],
        ],
    ];
}

function sendmessage($chat_id, $text, $keyboard = null, $parse_mode = null, $bot_token = null)
{
    $GLOBALS['floor_test']['notices'][] = [$chat_id, $text];
    if (!empty($GLOBALS['floor_test']['notice_throws'])) {
        throw new RuntimeException('telegram is down');
    }
}

function telegram($method, $datas = [], $token = null, $allowEmojiFallback = true)
{
    $GLOBALS['floor_test']['telegram'][] = [$method, $datas];
}

function clearSelectCache($table = null)
{
    $GLOBALS['floor_test']['cache_cleared'][] = $table;
}

function floor_defaults(): array
{
    return [
        'totals' => [],
        'extension_totals' => [],
        'claim_wins' => true,
        'check_wins' => 1,
        'warn_wins' => 1,
        'lang' => 'fa',
        'bot_token' => 'TESTBOT',
        'notice_throws' => false,
        'sql' => [],
        'exec' => [],
        'notices' => [],
        'telegram' => [],
        'languagechange' => [],
        'cache_cleared' => [],
        'tx' => [],
    ];
}

function floor_scenario(array $overrides = []): void
{
    $GLOBALS['floor_test'] = array_merge(floor_defaults(), $overrides);
    $GLOBALS['pdo'] = new AgentFloorFakePdo();
}

function floor_sql(string $needle): array
{
    return array_values(array_filter(
        $GLOBALS['floor_test']['sql'],
        static fn (string $sql): bool => strpos($sql, $needle) !== false
    ));
}

function floor_exec_params(string $needle): array
{
    foreach ($GLOBALS['floor_test']['exec'] as [$sql, $params]) {
        if (strpos($sql, $needle) !== false) {
            return $params;
        }
    }

    return [];
}

function floor_row(array $overrides = []): array
{
    return array_merge([
        'id' => '42',
        'username' => 'rep42',
        'agent' => 'n',
        'saleperiodagent' => 'daily',
        'minperiodagent' => 100000,
        'minperiodwarn' => '',
        'minperiodcheck' => '',
    ], $overrides);
}

floor_scenario();
require $root . '/cronbot/agentfloor.php';

// -------------------------------------------------------------- static pins

$jobsSrc = src($root . '/cronbot/jobs.php');
check(
    'jobs.php registers agentfloor every 10 minutes',
    strpos($jobsSrc, "['job' => 'agentfloor', 'schedule' => '*/10 * * * *'") !== false
);

$cronSrc = src($root . '/cronbot/agentfloor.php');
check('cron uses the shared guard', strpos($cronSrc, 'mirza_cron_guard_or_exit()') !== false);
check(
    'cron scans active-floor and global-floor representatives',
    strpos($cronSrc, "agent IN ('n','n2')") !== false
    && strpos($cronSrc, "saleperiodagent IN ('daily', 'monthly')") !== false
    && strpos($cronSrc, 'minperiodagent > 0') !== false
    && strpos($cronSrc, 'minperiodagent = 0') !== false
    && strpos($cronSrc, ':global_floor') !== false
    && strpos($cronSrc, "bindValue(':global_floor'") !== false
);
check(
    'cron resolves the effective floor and keys markers by its period',
    strpos($cronSrc, 'agent_sale_effective_floor(') !== false
    && strpos($cronSrc, "agentfloor_period_state((string) \$effective['period']") !== false
    && strpos($cronSrc, "\$state['source'] = \$effective['source']") !== false
);
check(
    'cron claims the demotion with a won-claim predicate',
    strpos($cronSrc, "WHERE id = ? AND agent IN ('n','n2')") !== false
);
check('cron deletes the pending request', strpos($cronSrc, 'DELETE FROM Requestagent WHERE id = ?') !== false);
check('cron never deletes the sales bot', strpos($cronSrc, 'DELETE FROM botsaz') === false);
check('cron has no SELECT *', strpos($cronSrc, 'SELECT *') === false);
check('cron has no legacy update() call', strpos($cronSrc, 'update(') === false);

foreach (['fa', 'en', 'ru', 'zh'] as $locale) {
    $langSrc = src($root . '/lang/' . $locale . '.php');
    check(
        'lang/' . $locale . '.php carries the floor demotion copy',
        strpos($langSrc, 'floorDemotedNotice') !== false
        && strpos($langSrc, 'agentFloorGroupChanged') !== false
    );
    check(
        'lang/' . $locale . '.php carries the floor warning copy',
        strpos($langSrc, 'floorWarningNotice') !== false
    );
}

// ------------------------------------------------------------- pure decision

$base = ['minperiodagent' => 100000, 'saleperiodagent' => 'daily', 'minperiodwarn' => '', 'minperiodcheck' => ''];
$state = ['current_key' => 'daily:2026-12-22', 'previous_key' => 'daily:2026-12-21', 'elapsed_ratio' => 0.6];

$d = agentfloor_decide($base, $state, 50000, 40000);
check('demotes when the ended period missed the floor', $d['demote'] === true);
$d = agentfloor_decide(array_merge($base, ['minperiodcheck' => 'daily:2026-12-21']), $state, 50000, 40000);
check('never re-evaluates a checked window', $d['demote'] === false && $d['mark'] === '');
$d = agentfloor_decide($base, $state, 50000, 150000);
check('records the checked window when the floor was met', $d['demote'] === false && $d['mark'] === 'daily:2026-12-21');
$d = agentfloor_decide($base, $state, 90000, 150000);
check('warns below the floor after halfway', $d['warn'] === true && $d['warn_key'] === 'daily:2026-12-22');
$d = agentfloor_decide(array_merge($base, ['minperiodwarn' => 'daily:2026-12-22']), $state, 90000, 150000);
check('warns once per window', $d['warn'] === false);
$d = agentfloor_decide($base, array_merge($state, ['elapsed_ratio' => 0.2]), 90000, 150000);
check('does not warn before halfway', $d['warn'] === false);
$d = agentfloor_decide($base, $state, 150000, 40000);
check('demotion wins over a warning', $d['demote'] === true && $d['warn'] === false);
$d = agentfloor_decide(array_merge($base, ['minperiodagent' => 0]), $state, 0, 0);
check('a zero floor is dormant', $d['demote'] === false && $d['warn'] === false);
$d = agentfloor_decide(array_merge($base, ['saleperiodagent' => 'none']), $state, 0, 0);
check('no period means no floor', $d['demote'] === false && $d['warn'] === false);

$globalState = array_merge($state, ['source' => 'global']);
$d = agentfloor_decide($base, $globalState, 0, 40000);
check('an uninitialized global marker is marked, never demoted', $d['demote'] === false && $d['mark'] === 'daily:2026-12-21');
$d = agentfloor_decide(array_merge($base, ['minperiodcheck' => 'daily:2026-12-21']), $globalState, 0, 40000);
check('a checked global window is not re-evaluated', $d['demote'] === false && $d['mark'] === '');
$d = agentfloor_decide($base, array_merge($state, ['source' => 'rep']), 0, 40000);
check('a rep floor keeps the shipped empty-marker demotion', $d['demote'] === true);

$monthNow = (new DateTimeImmutable('2027-03-01 05:00:00', new DateTimeZone('Asia/Tehran')))->getTimestamp();
$monthState = agentfloor_period_state('monthly', $monthNow);
check(
    'monthly state uses the just-ended month',
    $monthState['previous_key'] === 'monthly:2027-02' && $monthState['current_key'] === 'monthly:2027-03'
);
check('monthly state is barely elapsed on the 1st', $monthState['elapsed_ratio'] < 0.01);

// ------------------------------------------------------------ apply behavior

$tz = new DateTimeZone('Asia/Tehran');
$nowDate = new DateTimeImmutable('2026-12-22 12:00:00', $tz);
$now = $nowDate->getTimestamp();
[$currentStart] = sale_period_bounds('daily', 'Asia/Tehran', $nowDate);
[$previousStart] = sale_previous_period_bounds('daily', 'Asia/Tehran', $nowDate);
$totalsBelow = [$previousStart => 40000, $currentStart => 50000];

floor_scenario(['totals' => $totalsBelow, 'lang' => 'en']);
$summary = agentfloor_apply_rep(floor_row(), $now, $GLOBALS['pdo'], 'report-chat', '42');
check('apply demotes a rep below the ended floor', ($summary['demoted'] ?? null) === true);
$demotionSql = floor_sql('UPDATE user SET agent =');
check(
    'apply records one demotion reset',
    count($demotionSql) === 1
    && strpos($demotionSql[0], "agent = 'f'") !== false
    && strpos($demotionSql[0], 'minperiodagent = 0') !== false
);
check('apply deletes the pending request once', count(floor_sql('DELETE FROM Requestagent')) === 1);
check(
    'apply sends one agent notice',
    count($GLOBALS['floor_test']['notices']) === 1
    && (string) $GLOBALS['floor_test']['notices'][0][0] === '42'
);
check(
    'apply reports to the admin channel and topic',
    count($GLOBALS['floor_test']['telegram']) === 1
    && $GLOBALS['floor_test']['telegram'][0][0] === 'sendmessage'
    && $GLOBALS['floor_test']['telegram'][0][1]['chat_id'] === 'report-chat'
    && $GLOBALS['floor_test']['telegram'][0][1]['message_thread_id'] === '42'
);
check(
    'apply uses the rep locale for the notice',
    in_array('en', $GLOBALS['floor_test']['languagechange'], true)
);
check('apply commits the demotion transaction', $GLOBALS['pdo']->inTransaction() === false);

floor_scenario(['totals' => $totalsBelow, 'claim_wins' => false]);
$summary = agentfloor_apply_rep(floor_row(), $now, $GLOBALS['pdo'], 'report-chat', '42');
check(
    'a lost claim records no delete, notice or report',
    ($summary['demoted'] ?? null) === false
    && count(floor_sql('DELETE FROM Requestagent')) === 0
    && count($GLOBALS['floor_test']['notices']) === 0
    && count($GLOBALS['floor_test']['telegram']) === 0
    && $GLOBALS['pdo']->inTransaction() === false
);

floor_scenario(['totals' => [$previousStart => 150000, $currentStart => 150000]]);
$summary = agentfloor_apply_rep(floor_row(), $now, $GLOBALS['pdo'], 'report-chat', '42');
check(
    'a met floor records the checked window instead of demoting',
    ($summary['demoted'] ?? null) === false
    && count(floor_sql('UPDATE user SET minperiodcheck')) === 1
    && count(floor_sql('DELETE FROM Requestagent')) === 0
    && count($GLOBALS['floor_test']['notices']) === 0
    && count($GLOBALS['floor_test']['telegram']) === 0
);

$totalsWarning = [$previousStart => 150000, $currentStart => 90000];
$todayKey = sale_period_key('daily', $currentStart, 'Asia/Tehran');

floor_scenario(['totals' => $totalsWarning, 'warn_wins' => true, 'lang' => 'en']);
$summary = agentfloor_apply_rep(floor_row(), $now, $GLOBALS['pdo'], 'report-chat', '42');
$warnSql = floor_sql('minperiodwarn <>');
check('apply warns a rep below the current floor', ($summary['warned'] ?? null) === true);
check(
    'apply claims the warning with a conditional marker',
    count($warnSql) === 1
    && strpos($warnSql[0], 'UPDATE user SET minperiodwarn = ?') !== false
    && strpos($warnSql[0], "agent IN ('n','n2')") !== false
);
check(
    'apply sends one floor warning with the current and floor numbers',
    count($GLOBALS['floor_test']['notices']) === 1
    && (string) $GLOBALS['floor_test']['notices'][0][0] === '42'
    && strpos((string) $GLOBALS['floor_test']['notices'][0][1], 'current=90,000') !== false
    && strpos((string) $GLOBALS['floor_test']['notices'][0][1], 'floor=100,000') !== false
);

floor_scenario(['totals' => $totalsWarning, 'warn_wins' => true, 'lang' => 'en']);
$summary = agentfloor_apply_rep(floor_row(['minperiodwarn' => $todayKey]), $now, $GLOBALS['pdo'], 'report-chat', '42');
check(
    'apply never warns twice in the same window',
    ($summary['warned'] ?? null) === false
    && count(floor_sql('minperiodwarn <>')) === 0
    && count($GLOBALS['floor_test']['notices']) === 0
);

floor_scenario(['totals' => $totalsWarning, 'warn_wins' => false, 'lang' => 'en']);
$summary = agentfloor_apply_rep(floor_row(), $now, $GLOBALS['pdo'], 'report-chat', '42');
check(
    'a lost warning claim sends no notice',
    ($summary['warned'] ?? null) === false
    && count(floor_sql('minperiodwarn <>')) === 1
    && count($GLOBALS['floor_test']['notices']) === 0
);

floor_scenario(['totals' => $totalsBelow, 'notice_throws' => true]);
$previousErrorLog = ini_set('error_log', '/dev/null');
$summary = agentfloor_apply_rep(floor_row(), $now, $GLOBALS['pdo'], 'report-chat', '42');
if ($previousErrorLog !== false) {
    ini_set('error_log', $previousErrorLog);
}
check(
    'a failed notice still leaves the demotion and sends the report',
    ($summary['demoted'] ?? null) === true
    && count($GLOBALS['floor_test']['telegram']) === 1
);

// Extension-only sales (no invoice turnover) must count toward the floor so a
// rep is not wrongfully demoted or warned. service_other stores Y/m/d H:i:s.
$previousStartDt = (new DateTimeImmutable('@' . $previousStart))->setTimezone($tz)->format('Y/m/d H:i:s');
$currentStartDt = (new DateTimeImmutable('@' . $currentStart))->setTimezone($tz)->format('Y/m/d H:i:s');
floor_scenario([
    'totals' => [$previousStart => 0, $currentStart => 0],
    'extension_totals' => [$previousStartDt => 150000, $currentStartDt => 150000],
]);
$summary = agentfloor_apply_rep(floor_row(), $now, $GLOBALS['pdo'], 'report-chat', '42');
check(
    'extension-only previous-period sales prevent wrongful demotion (floor met)',
    ($summary['demoted'] ?? null) === false
    && $summary['previous'] === 150000
    && count(floor_sql('UPDATE user SET minperiodcheck')) === 1
    && count(floor_sql('DELETE FROM Requestagent')) === 0
);

floor_scenario([
    'totals' => [$previousStart => 150000, $currentStart => 0],
    'extension_totals' => [$previousStartDt => 0, $currentStartDt => 120000],
]);
$summary = agentfloor_apply_rep(floor_row(), $now, $GLOBALS['pdo'], 'report-chat', '42');
check(
    'extension-only current-period sales prevent wrongful floor warning',
    ($summary['warned'] ?? null) === false
    && $summary['current'] === 120000
    && count($GLOBALS['floor_test']['notices']) === 0
);

// A period-less rep inherits the global floor as a monthly window.
$monthNowDate = new DateTimeImmutable('2026-12-22 12:00:00', $tz);
$monthNow = $monthNowDate->getTimestamp();
[$monthCurrentStart] = sale_period_bounds('monthly', 'Asia/Tehran', $monthNowDate);
[$monthPreviousStart] = sale_previous_period_bounds('monthly', 'Asia/Tehran', $monthNowDate);
$monthPreviousKey = sale_period_key('monthly', $monthPreviousStart, 'Asia/Tehran');

floor_scenario(['totals' => [$monthPreviousStart => 40000, $monthCurrentStart => 50000], 'lang' => 'en']);
$summary = agentfloor_apply_rep(floor_row(['minperiodagent' => 0, 'saleperiodagent' => 'none', 'minperiodcheck' => 'monthly:2026-10']), $monthNow, $GLOBALS['pdo'], 'report-chat', '42', 100000);
check(
    'the global floor applies to a rep without one',
    ($summary['demoted'] ?? null) === true && ($summary['floor'] ?? 0) === 100000 && ($summary['source'] ?? '') === 'global'
);

floor_scenario(['totals' => [$monthPreviousStart => 150000, $monthCurrentStart => 150000]]);
$summary = agentfloor_apply_rep(floor_row(['minperiodagent' => 0, 'saleperiodagent' => 'none']), $monthNow, $GLOBALS['pdo'], 'report-chat', '42', 100000);
check(
    'a period-less rep under the global floor marks the monthly window',
    ($summary['demoted'] ?? null) === false
    && floor_exec_params('UPDATE user SET minperiodcheck')[0] === $monthPreviousKey
);

floor_scenario(['totals' => [$monthPreviousStart => 150000, $monthCurrentStart => 150000]]);
$summary = agentfloor_apply_rep(floor_row(['minperiodagent' => 200000, 'saleperiodagent' => 'monthly']), $monthNow, $GLOBALS['pdo'], 'report-chat', '42', 100000);
check(
    'a rep floor overrides the global floor',
    ($summary['demoted'] ?? null) === true && ($summary['floor'] ?? 0) === 200000 && ($summary['source'] ?? '') === 'rep'
);

floor_scenario();
$summary = agentfloor_apply_rep(floor_row(['minperiodagent' => 0]), $now, $GLOBALS['pdo'], 'report-chat', '42', 0);
check(
    'no rep and no global floor does nothing',
    ($summary['skipped'] ?? null) === true && floor_sql('UPDATE user') === [] && $GLOBALS['floor_test']['notices'] === []
);

floor_scenario();
$summary = agentfloor_apply_rep(floor_row(['minperiodagent' => 100000, 'saleperiodagent' => 'none']), $now, $GLOBALS['pdo'], 'report-chat', '42', 50000);
check(
    'a rep floor with no period stays dormant under a global floor',
    ($summary['skipped'] ?? null) === true && floor_sql('UPDATE user') === []
);

// ------------------------------------------------------------------- verdict

if ($fail === 0) {
    echo "PASS\n";
    exit(0);
}

echo 'FAIL: ' . $fail . " check(s)\n";
exit(1);
