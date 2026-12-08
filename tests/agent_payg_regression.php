<?php
/**
 * Regression tests for PAYG representative settlement (cronbot/agent_payg.php).
 *
 * Static source guards plus behavioral checks with temp wallet directories.
 * Run from the repo root:  php tests/agent_payg_regression.php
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

/**
 * Extract one top-level function with the PHP tokenizer, so production code
 * can be evaluated without bootstrapping config.php (which needs a database).
 * Braces inside strings or comments cannot confuse a token-based scan.
 */
function function_body(string $source, string $name): string
{
    $tokens = token_get_all($source);
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        if (!is_array($token) || $token[0] !== T_FUNCTION) {
            continue;
        }
        for ($j = $i + 1; $j < $count; $j++) {
            $next = $tokens[$j];
            if (is_array($next) && in_array($next[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            if (!is_array($next) || $next[0] !== T_STRING || $next[1] !== $name) {
                break;
            }
            $out = 'function ' . $name;
            $depth = 0;
            for ($k = $j + 1; $k < $count; $k++) {
                $part = $tokens[$k];
                $out .= is_array($part) ? $part[1] : $part;
                if ($part === '{' || (is_array($part) && in_array($part[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                    $depth++;
                } elseif ($part === '}') {
                    $depth--;
                    if ($depth === 0) {
                        return $out;
                    }
                }
            }

            return '';
        }
    }

    return '';
}

function rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . '/' . $entry;
        if (is_dir($path) && !is_link($path)) {
            rrmdir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

function write_wallet(string $vpnbotRoot, string $instance, string $customerId, $balance, bool $createFile = true): string
{
    $dir = $vpnbotRoot . '/' . $instance . '/data/' . $customerId;
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    $file = $dir . '/' . $customerId . '.json';
    if ($createFile) {
        file_put_contents($file, json_encode(['Balance' => $balance]));
    }

    return $file;
}

function wallet_balance(string $file): ?int
{
    $raw = @file_get_contents($file);
    $decoded = $raw === false ? null : json_decode($raw, true);

    return is_array($decoded) && isset($decoded['Balance']) ? (int) $decoded['Balance'] : null;
}

// ---------------------------------------------------------------- bootstrap

define('AGENT_PAYG_TEST_MODE', true);
require_once $root . '/cronbot/agent_payg.php';

$functionsSrc = src($root . '/function.php');
$walletFn = function_body($functionsSrc, 'wallet_json_update');
if ($walletFn === '') {
    check('wallet_json_update exists in function.php', false);
} else {
    eval($walletFn);
}

// Stubs for the database/bot layer used by payg_settle_rep().
$GLOBALS['payg_test'] = [
    'users' => [],
    'credits' => [],
    'logs' => [],
];

class PaygFakeStmt
{
    private string $sql;
    private $last = 1;
    private int $rowCount = 0;

    public function __construct(string $sql)
    {
        $this->sql = $sql;
    }

    public function execute($params = []): bool
    {
        $this->rowCount = 0;
        if (strpos($this->sql, 'GET_LOCK') !== false || strpos($this->sql, 'RELEASE_LOCK') !== false) {
            $this->last = 1; // the lock is always available in the harness

            return true;
        }
        if (strpos($this->sql, 'SELECT 1 FROM user WHERE id = ?') !== false) {
            $this->last = isset($GLOBALS['payg_test']['users'][(string) ($params[0] ?? '')]) ? 1 : false;

            return true;
        }
        if (strpos($this->sql, 'UPDATE user SET Balance = Balance + ? WHERE id = ?') !== false) {
            if (!empty($GLOBALS['payg_test']['credit_throws'])) {
                throw new RuntimeException('database unavailable');
            }
            $userId = (string) ($params[1] ?? '');
            if (empty($GLOBALS['payg_test']['credit_missing']) && isset($GLOBALS['payg_test']['users'][$userId])) {
                $GLOBALS['payg_test']['credits'][] = [$userId, (int) ($params[0] ?? 0)];
                $this->rowCount = 1;
            }

            return true;
        }

        return true;
    }

    public function fetchColumn()
    {
        return $this->last;
    }

    public function rowCount(): int
    {
        return $this->rowCount;
    }
}

class PaygFakePdo
{
    public function prepare($sql)
    {
        return new PaygFakeStmt((string) $sql);
    }
}

function clearSelectCache($table = null): void
{
}

$GLOBALS['pdo'] = new PaygFakePdo();

function select($table, $field, $whereField = null, $whereValue = null, $type = 'select', $options = [])
{
    if ($table === 'user') {
        return $GLOBALS['payg_test']['users'][(string) $whereValue] ?? false;
    }

    return false;
}

function addBalance($userId, $amount)
{
    if (!empty($GLOBALS['payg_test']['credit_throws'])) {
        throw new RuntimeException('database unavailable');
    }
    $GLOBALS['payg_test']['credits'][] = [(string) $userId, (int) $amount];
}

function log_balance_change(string $userId, int $amount, int $before, int $after, string $source, string $reason = '', string $actorId = '0', string $refId = ''): void
{
    $GLOBALS['payg_test']['logs'][] = [$userId, $amount, $before, $after, $source, $reason, $actorId, $refId];
}

// ---------------------------------------------------------------- static

$paygSrc = src($root . '/cronbot/agent_payg.php');
$jobsSrc = src($root . '/cronbot/jobs.php');

check('cron job is registered every 10 minutes', strpos($jobsSrc, "'job' => 'agent_payg'") !== false && strpos($jobsSrc, "'schedule' => '*/10 * * * *'") !== false);
check('feature defaults to off', strpos($paygSrc, "getPaySettingValue('statuspayg', 'offpayg')") !== false);
check('minimum balance defaults to 0', strpos($paygSrc, "getPaySettingValue('paygminbalance', 0)") !== false);
check('notifications default to on', strpos($paygSrc, "getPaySettingValue('paygnotify', 'onpayg')") !== false);
check('enabled check happens before the rep loop', strpos($paygSrc, "getPaySettingValue('statuspayg'") < strpos($paygSrc, 'foreach ($paygReps'));
check('uses a per-rep GET_LOCK guard with a short wait', strpos($paygSrc, 'GET_LOCK') !== false && strpos($paygSrc, "'mirza_user_'") !== false && strpos($paygSrc, 'GET_LOCK(?, 3)') !== false);
check('the rep lock is explicitly released', strpos($paygSrc, 'RELEASE_LOCK') !== false);
check('the rep row is verified before taking money', strpos($paygSrc, 'SELECT 1 FROM user WHERE id = ?') !== false);
check('the rep credit is a checked UPDATE', strpos($paygSrc, 'UPDATE user SET Balance = Balance + ? WHERE id = ?') !== false && strpos($paygSrc, 'rowCount() === 1') !== false && strpos($paygSrc, 'addBalance(') === false);
check('a failed credit restores the taken wallet amounts', strpos($paygSrc, 'payg_restore_wallets($summary[\'takes\'])') !== false);
check('wallet helper uses an exclusive flock', strpos($walletFn, 'flock($handle, LOCK_EX | LOCK_NB)') !== false && strpos($walletFn, 'LOCK_UN') !== false);
check('wallet helper re-reads under the lock', strpos($walletFn, 'stream_get_contents($handle)') !== false);
check('wallet helper has a checked write', strpos($walletFn, 'ftruncate') !== false && strpos($walletFn, 'fflush') !== false && strpos($walletFn, 'strlen($encoded)') !== false);
check('wallet helper never deletes files', strpos($walletFn, 'unlink') === false);
check('settlement logs through log_balance_change', strpos($paygSrc, 'log_balance_change(') !== false && strpos($paygSrc, "'payg_settlement'") !== false);
check('settlement supports --dry-run', strpos($paygSrc, "'--dry-run'") !== false);
check('rep wallet path validates ids', strpos($paygSrc, "'/^[0-9]{1,20}$/D'") !== false);
check('instance dir is confined with realpath', strpos($paygSrc, 'realpath($vpnbotRoot)') !== false && strpos($paygSrc, 'payg_path_within') !== false);

// ---------------------------------------------------------------- settings

check('unset status is off', payg_setting_enabled(null) === false && payg_setting_enabled('offpayg') === false);
check('explicit on enables', payg_setting_enabled('onpayg') === true && payg_setting_enabled('on') === true);
check('unknown value stays off', payg_setting_enabled('maybe') === false);
check('needed amount only for under-min balances', payg_needed_amount(100, 0) === 0 && payg_needed_amount(-5000, 0) === 5000 && payg_needed_amount(-100, 50) === 150);
check('invalid ids and usernames rejected', payg_valid_id('12/34') === null && payg_valid_id('') === null && payg_valid_id('123') === '123' && payg_valid_username('../x') === null && payg_valid_username('agent_bot') === 'agent_bot');

// ---------------------------------------------------------------- wallet helper

$tmp = sys_get_temp_dir() . '/payg-test-' . getmypid() . '-' . bin2hex(random_bytes(4));
mkdir($tmp, 0777, true);

$helperWallet = $tmp . '/helper.json';
file_put_contents($helperWallet, json_encode(['Balance' => 10, 'Note' => 'keep']));
$helperResult = wallet_json_update($helperWallet, static function (array $wallet): array {
    $wallet['Balance'] = $wallet['Balance'] - 3;

    return $wallet;
});
check('wallet helper writes a valid update', $helperResult['ok'] === true && wallet_balance($helperWallet) === 7);
check('wallet helper preserves other keys', (json_decode((string) file_get_contents($helperWallet), true)['Note'] ?? '') === 'keep');

$beforeCorrupt = '{not json';
file_put_contents($helperWallet, $beforeCorrupt);
$corruptResult = wallet_json_update($helperWallet, static function (array $wallet): array {
    $wallet['Balance'] = 0;

    return $wallet;
});
check('corrupt wallet is rejected and left untouched', $corruptResult['ok'] === false && file_get_contents($helperWallet) === $beforeCorrupt);

$beforeThrow = json_encode(['Balance' => 5]);
file_put_contents($helperWallet, $beforeThrow);
$throwResult = wallet_json_update($helperWallet, static function (array $wallet): array {
    throw new RuntimeException('boom');
});
check('throwing mutation is reported and leaves the file intact', $throwResult['ok'] === false && file_get_contents($helperWallet) === $beforeThrow);

$missingResult = wallet_json_update($tmp . '/missing.json', static fn(array $wallet): array => $wallet);
check('missing wallet is not created', $missingResult['ok'] === false && !is_file($tmp . '/missing.json'));

// A held lock must fail cleanly after the bounded retry, not hang or truncate.
$lockedWallet = $tmp . '/locked.json';
file_put_contents($lockedWallet, json_encode(['Balance' => 50]));
$lockedHandle = fopen($lockedWallet, 'r+');
flock($lockedHandle, LOCK_EX | LOCK_NB);
$lockedResult = wallet_json_update($lockedWallet, static function (array $wallet): array {
    $wallet['Balance'] = 0;

    return $wallet;
});
flock($lockedHandle, LOCK_UN);
fclose($lockedHandle);
check('a held lock is skipped without corrupting the wallet', $lockedResult['ok'] === false && $lockedResult['error'] === 'flock failed' && wallet_balance($lockedWallet) === 50);

check('grouped minimum balances parse strictly', payg_parse_int('10,000') === 10000 && payg_parse_int('-500') === -500 && payg_parse_int('junk') === 0);

// ---------------------------------------------------------------- path confinement

$vpnRoot = $tmp . '/vpnbot';
mkdir($vpnRoot . '/42agentbot/data', 0777, true);
mkdir($tmp . '/outside/9999', 0777, true);
file_put_contents($tmp . '/outside/9999/9999.json', json_encode(['Balance' => 999999]));

check('valid instance data dir resolves', payg_resolve_instance_data_dir($vpnRoot, '42', 'agentbot') === realpath($vpnRoot . '/42agentbot/data'));
check('traversal username is rejected', payg_resolve_instance_data_dir($vpnRoot, '42', '../43evil') === null);
check('traversal rep id is rejected', payg_resolve_instance_data_dir($vpnRoot, '42/../42', 'agentbot') === null);
check('unknown instance is rejected', payg_resolve_instance_data_dir($vpnRoot, '43', 'agentbot') === null);

@symlink($vpnRoot . '/42agentbot', $vpnRoot . '/44evilbot');
check('symlinked instance cannot masquerade as another rep', payg_resolve_instance_data_dir($vpnRoot, '44', 'evilbot') === null);

@symlink($tmp . '/outside', $vpnRoot . '/42agentbot/data/9999');
$confinedWallets = payg_list_wallets(realpath($vpnRoot . '/42agentbot/data'));
$ids = array_column($confinedWallets, 'id');
check('symlinked customer dir outside the data dir is not listed', !in_array('9999', $ids, true));

// ---------------------------------------------------------------- settlement math

write_wallet($vpnRoot, '42agentbot', '1001', 3000);
write_wallet($vpnRoot, '42agentbot', '2002', 4000);
$GLOBALS['payg_test']['users']['42'] = ['id' => '42', 'Balance' => -5000];
$GLOBALS['payg_test']['credits'] = [];
$GLOBALS['payg_test']['logs'] = [];

$settled = payg_settle_rep('42', 0, $vpnRoot, 'agentbot');

check('debt 5000 is fully settled', $settled['taken'] === 5000 && $settled['needed'] === 5000 && $settled['remaining'] === 0);
check('wallets are taken in descending balance order', count($settled['takes']) === 2 && $settled['takes'][0]['id'] === '2002' && $settled['takes'][0]['taken'] === 4000 && $settled['takes'][1]['id'] === '1001' && $settled['takes'][1]['taken'] === 1000);
check('the second wallet keeps its remainder', wallet_balance($vpnRoot . '/42agentbot/data/1001/1001.json') === 2000);
check('the first wallet is drained to zero, never below', wallet_balance($vpnRoot . '/42agentbot/data/2002/2002.json') === 0);
check('rep is credited exactly the taken amount', $GLOBALS['payg_test']['credits'] === [['42', 5000]]);
check('balance log records before/after and source', ($GLOBALS['payg_test']['logs'][0] ?? []) === ['42', 5000, -5000, 0, 'payg_settlement', 'Settled from sales-bot customer wallets', '0', '']);
check('wallet files are never deleted', is_file($vpnRoot . '/42agentbot/data/1001/1001.json') && is_file($vpnRoot . '/42agentbot/data/2002/2002.json'));

// Never take more than the debt: 5000 available, only 1000 owed.
$vpnCap = $tmp . '/vpn-cap';
write_wallet($vpnCap, '42agentbot', '3003', 5000);
$GLOBALS['payg_test']['users']['42'] = ['id' => '42', 'Balance' => -1000];
$GLOBALS['payg_test']['credits'] = [];
$GLOBALS['payg_test']['logs'] = [];
$capped = payg_settle_rep('42', 0, $vpnCap, 'agentbot');
check('take is capped at the debt', $capped['taken'] === 1000 && wallet_balance($vpnCap . '/42agentbot/data/3003/3003.json') === 4000);
check('capped settlement still credits the rep', $GLOBALS['payg_test']['credits'] === [['42', 1000]]);

// Not under the minimum: nothing happens.
$GLOBALS['payg_test']['users']['42'] = ['id' => '42', 'Balance' => 100];
$GLOBALS['payg_test']['credits'] = [];
$GLOBALS['payg_test']['logs'] = [];
$noop = payg_settle_rep('42', 0, $vpnRoot, 'agentbot');
check('a rep at or above the minimum is skipped', $noop['skipped'] === true && $noop['taken'] === 0 && $GLOBALS['payg_test']['credits'] === []);

// Corrupt and missing wallets are skipped, valid ones still settle.
$vpnCorrupt = $tmp . '/vpn-corrupt';
write_wallet($vpnCorrupt, '42agentbot', '4004', 700);
$corruptFile = $vpnCorrupt . '/42agentbot/data/4004/4004.json';
file_put_contents($corruptFile, '{broken');
write_wallet($vpnCorrupt, '42agentbot', '5005', 900, false); // directory only, no json
write_wallet($vpnCorrupt, '42agentbot', '7007', 1000);
$GLOBALS['payg_test']['users']['42'] = ['id' => '42', 'Balance' => -1000];
$GLOBALS['payg_test']['credits'] = [];
$GLOBALS['payg_test']['logs'] = [];
$withCorrupt = payg_settle_rep('42', 0, $vpnCorrupt, 'agentbot');
check('corrupt wallet is skipped, not written', file_get_contents($corruptFile) === '{broken');
check('settlement continues past a corrupt wallet', $withCorrupt['taken'] === 1000 && $withCorrupt['wallets'] === 1 && $GLOBALS['payg_test']['credits'] === [['42', 1000]]);

// Dry run: identical plan, zero writes.
$vpnDry = $tmp . '/vpn-dry';
write_wallet($vpnDry, '42agentbot', '6006', 2500);
write_wallet($vpnDry, '42agentbot', '7007', 3000);
$GLOBALS['payg_test']['users']['42'] = ['id' => '42', 'Balance' => -2000];
$GLOBALS['payg_test']['credits'] = [];
$GLOBALS['payg_test']['logs'] = [];
$beforeDry = [
    '6006' => file_get_contents($vpnDry . '/42agentbot/data/6006/6006.json'),
    '7007' => file_get_contents($vpnDry . '/42agentbot/data/7007/7007.json'),
];
$dry = payg_settle_rep('42', 0, $vpnDry, 'agentbot', true);
$afterDry = [
    '6006' => file_get_contents($vpnDry . '/42agentbot/data/6006/6006.json'),
    '7007' => file_get_contents($vpnDry . '/42agentbot/data/7007/7007.json'),
];
check('dry run plans the settlement', $dry['dry_run'] === true && $dry['taken'] === 2000 && $dry['wallets'] === 1);
check('dry run performs no writes', $beforeDry === $afterDry);
check('dry run does not credit or log', $GLOBALS['payg_test']['credits'] === [] && $GLOBALS['payg_test']['logs'] === []);

// Higher minimum: only the shortfall is settled (200 + 800 = 1000).
$vpnMin = $tmp . '/vpn-min';
write_wallet($vpnMin, '42agentbot', '9009', 5000);
$GLOBALS['payg_test']['users']['42'] = ['id' => '42', 'Balance' => 200];
$GLOBALS['payg_test']['credits'] = [];
$GLOBALS['payg_test']['logs'] = [];
$minSettled = payg_settle_rep('42', 1000, $vpnMin, 'agentbot');
check('minimum target settles only the shortfall', $minSettled['taken'] === 800 && $minSettled['needed'] === 800 && wallet_balance($vpnMin . '/42agentbot/data/9009/9009.json') === 4200);
check('minimum target credits the shortfall', $GLOBALS['payg_test']['credits'] === [['42', 800]]);

// A failed rep credit refunds the wallets instead of losing the money.
$vpnCredit = $tmp . '/vpn-credit';
write_wallet($vpnCredit, '42agentbot', '8008', 1000);
$GLOBALS['payg_test']['users']['42'] = ['id' => '42', 'Balance' => -1000];
$GLOBALS['payg_test']['credits'] = [];
$GLOBALS['payg_test']['logs'] = [];
$GLOBALS['payg_test']['credit_throws'] = true;
$creditFailed = payg_settle_rep('42', 0, $vpnCredit, 'agentbot');
$GLOBALS['payg_test']['credit_throws'] = false;
check('failed rep credit refunds the wallets', $creditFailed['credit_failed'] === true && $creditFailed['refunded'] === true && wallet_balance($vpnCredit . '/42agentbot/data/8008/8008.json') === 1000);
check('failed rep credit is not logged as settled', $GLOBALS['payg_test']['logs'] === [] && $creditFailed['ok'] === false);

// A credit UPDATE that matches no row is just as fatal as an exception.
$GLOBALS['payg_test']['credits'] = [];
$GLOBALS['payg_test']['logs'] = [];
$GLOBALS['payg_test']['credit_missing'] = true;
$creditNoRow = payg_settle_rep('42', 0, $vpnCredit, 'agentbot');
$GLOBALS['payg_test']['credit_missing'] = false;
check('a credit that updates no row refunds the wallets', $creditNoRow['credit_failed'] === true && $creditNoRow['refunded'] === true && wallet_balance($vpnCredit . '/42agentbot/data/8008/8008.json') === 1000);
check('a credit that updates no row is not logged', $GLOBALS['payg_test']['logs'] === [] && $GLOBALS['payg_test']['credits'] === []);

// No customer balance at all: log and skip, no credit.
$GLOBALS['payg_test']['users']['42'] = ['id' => '42', 'Balance' => -500];
$GLOBALS['payg_test']['credits'] = [];
$emptyVpn = $tmp . '/empty-vpnbot';
mkdir($emptyVpn . '/42agentbot/data', 0777, true);
$empty = payg_settle_rep('42', 0, $emptyVpn, 'agentbot');
check('a rep without customer wallets is skipped', $empty['skipped'] === true && $empty['taken'] === 0 && $GLOBALS['payg_test']['credits'] === []);

rrmdir($tmp);

echo $fail === 0 ? "\nALL PASS\n" : "\n" . $fail . " FAILURE(S)\n";
exit($fail === 0 ? 0 : 1);
