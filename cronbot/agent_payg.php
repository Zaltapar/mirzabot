<?php
/**
 * PAYG settlement for representatives.
 *
 * A representative's main wallet (user.Balance) is debited the wholesale
 * price on every sales-bot sale and may go negative. Their customers' money
 * sits in the sales-bot JSON wallets
 * (vpnbot/{id_user}{username}/data/{customer_id}/{customer_id}.json). This
 * periodic job (every 10 minutes) moves money from those customer wallets into
 * the rep's main wallet while it is under the configured minimum.
 *
 * Settings (PaySetting):
 *   statuspayg      on/off, default off
 *   paygminbalance  settle while user.Balance < this, default 0
 *   paygnotify      notify the rep after a settlement, default on
 */

require_once __DIR__ . '/guard.php';
mirza_cron_guard_or_exit();

const PAYG_LOCK_PREFIX = 'mirza_user_';
const PAYG_SOURCE = 'payg_settlement';
const PAYG_REASON = 'Settled from sales-bot customer wallets';

/**
 * Parse an on/off setting value. Anything that is not an explicit "on"
 * spelling is off, so an unset or unknown value can never enable PAYG.
 */
function payg_setting_enabled($value): bool
{
    if (!is_scalar($value)) {
        return false;
    }
    $normalized = strtolower(trim((string) $value));

    return in_array($normalized, ['on', 'onpayg', '1', 'true', 'yes', 'enabled', 'active'], true);
}

function payg_min_balance(): int
{
    return payg_parse_int(getPaySettingValue('paygminbalance', 0));
}

/** Strict integer parse: comma/space grouped numbers are accepted, junk is 0. */
function payg_parse_int($value): int
{
    if (is_int($value)) {
        return $value;
    }
    if (!is_scalar($value)) {
        return 0;
    }
    $raw = str_replace([',', ' '], '', trim((string) $value));

    return preg_match('/^-?[0-9]+$/D', $raw) === 1 ? (int) $raw : 0;
}

/** Amount still needed to reach the minimum; 0 means nothing to settle. */
function payg_needed_amount(int $balance, int $minBalance): int
{
    $needed = $minBalance - $balance;

    return $needed > 0 ? $needed : 0;
}

/** Numeric ids are 1..20 digits, never a path fragment. */
function payg_valid_id($value): ?string
{
    if (!is_scalar($value)) {
        return null;
    }
    $raw = (string) $value;

    return preg_match('/^[0-9]{1,20}$/D', $raw) === 1 ? $raw : null;
}

/** Sales-bot usernames are Telegram usernames: letters, digits, underscore. */
function payg_valid_username($value): ?string
{
    if (!is_scalar($value)) {
        return null;
    }
    $raw = (string) $value;

    return preg_match('/^[A-Za-z0-9_]{1,64}$/D', $raw) === 1 ? $raw : null;
}

/** True when $path is $root itself or a descendant of it (both resolved). */
function payg_path_within(string $path, string $root): bool
{
    $root = rtrim($root, DIRECTORY_SEPARATOR);
    if ($root === '' || $path === '') {
        return false;
    }

    return $path === $root || strncmp($path, $root . DIRECTORY_SEPARATOR, strlen($root) + 1) === 0;
}

/**
 * Resolve the data directory of one rep's sales-bot instance.
 *
 * The instance must be a direct child of the real vpnbot root and the data
 * directory must stay inside that instance, so neither a crafted botsaz row
 * nor a symlink can point the job at another rep's wallets.
 */
function payg_resolve_instance_data_dir(string $vpnbotRoot, $repId, $username): ?string
{
    $repId = payg_valid_id($repId);
    $username = payg_valid_username($username);
    if ($repId === null || $username === null) {
        return null;
    }
    $root = realpath($vpnbotRoot);
    if ($root === false || !is_dir($root)) {
        return null;
    }
    $instanceName = $repId . $username;
    $instance = realpath($root . DIRECTORY_SEPARATOR . $instanceName);
    if ($instance === false || !is_dir($instance)) {
        return null;
    }
    // Reject symlinks that resolve to a different instance or outside the root.
    if (dirname($instance) !== $root || basename($instance) !== $instanceName) {
        return null;
    }
    $data = realpath($instance . DIRECTORY_SEPARATOR . 'data');
    if ($data === false || !is_dir($data)) {
        return null;
    }
    // The data directory must be the instance's own direct child, not a
    // symlink to some other directory that happens to sit under it.
    if (dirname($data) !== $instance || basename($data) !== 'data') {
        return null;
    }

    return $data;
}

/** Read a wallet's Balance without writing anything. */
function payg_read_wallet_balance(string $file): array
{
    if (!is_file($file)) {
        return ['ok' => false, 'balance' => 0, 'error' => 'wallet file missing'];
    }
    $raw = @file_get_contents($file);
    if ($raw === false || trim($raw) === '') {
        return ['ok' => false, 'balance' => 0, 'error' => 'wallet file empty or unreadable'];
    }
    $wallet = json_decode($raw, true);
    if (!is_array($wallet)) {
        return ['ok' => false, 'balance' => 0, 'error' => 'invalid wallet JSON'];
    }
    if (!array_key_exists('Balance', $wallet) || !is_numeric($wallet['Balance'])) {
        return ['ok' => false, 'balance' => 0, 'error' => 'wallet Balance missing or not numeric'];
    }

    return ['ok' => true, 'balance' => (int) $wallet['Balance'], 'error' => ''];
}

/**
 * List the positive-balance customer wallets of one instance, highest first.
 *
 * Only real data/<digits>/<digits>.json files that stay inside the data
 * directory are returned. Corrupt or unreadable wallets are logged and
 * skipped; files are never created or deleted here.
 */
function payg_list_wallets(string $dataDir): array
{
    $wallets = [];
    if (!is_dir($dataDir)) {
        return $wallets;
    }
    $dataDir = realpath($dataDir);
    if ($dataDir === false) {
        return $wallets;
    }
    $handle = @opendir($dataDir);
    if ($handle === false) {
        error_log('payg: could not open data dir ' . $dataDir);

        return $wallets;
    }
    while (($entry = readdir($handle)) !== false) {
        if (payg_valid_id($entry) === null) {
            continue;
        }
        $customerDir = realpath($dataDir . DIRECTORY_SEPARATOR . $entry);
        if ($customerDir === false || !is_dir($customerDir)) {
            continue;
        }
        if (dirname($customerDir) !== $dataDir || basename($customerDir) !== $entry) {
            error_log('payg: skipping wallet dir outside data dir: ' . $entry);
            continue;
        }
        $file = $customerDir . DIRECTORY_SEPARATOR . $entry . '.json';
        $fileReal = realpath($file);
        if ($fileReal === false || !is_file($fileReal)) {
            continue;
        }
        if (dirname($fileReal) !== $customerDir || basename($fileReal) !== $entry . '.json') {
            error_log('payg: skipping wallet file outside customer dir: ' . $file);
            continue;
        }
        $read = payg_read_wallet_balance($fileReal);
        if (!$read['ok']) {
            error_log('payg: skipping wallet ' . $fileReal . ': ' . $read['error']);
            continue;
        }
        if ($read['balance'] <= 0) {
            continue;
        }
        $wallets[] = ['path' => $fileReal, 'id' => $entry, 'balance' => $read['balance']];
    }
    closedir($handle);

    usort($wallets, static function (array $a, array $b): int {
        if ($a['balance'] === $b['balance']) {
            return strcmp($a['id'], $b['id']);
        }

        return $b['balance'] <=> $a['balance'];
    });

    return $wallets;
}

/**
 * Take at most $maxTake from one wallet.
 *
 * The real write re-reads the wallet under an exclusive flock through the
 * shared helper, so a concurrent sales-bot write can never be lost and the
 * wallet balance never goes below zero. In dry-run mode the file is only read.
 *
 * @param int|null $taken Receives the amount actually taken.
 * @return array{ok: bool, error: string}
 */
function payg_take_from_wallet(string $file, int $maxTake, bool $dryRun, ?int &$taken = null): array
{
    $taken = 0;
    if ($maxTake <= 0) {
        return ['ok' => true, 'error' => ''];
    }
    if ($dryRun) {
        $read = payg_read_wallet_balance($file);
        if (!$read['ok']) {
            return ['ok' => false, 'error' => $read['error']];
        }
        $taken = min($maxTake, max(0, $read['balance']));

        return ['ok' => true, 'error' => ''];
    }

    $planned = $maxTake;
    $actual = 0;
    $result = wallet_json_update($file, static function (array $wallet) use ($planned, &$actual): array {
        if (!array_key_exists('Balance', $wallet) || !is_numeric($wallet['Balance'])) {
            return $wallet; // unchanged -> helper skips the write
        }
        $balance = max(0, (int) $wallet['Balance']);
        $actual = min($planned, $balance);
        if ($actual <= 0) {
            return $wallet;
        }
        $wallet['Balance'] = $balance - $actual;

        return $wallet;
    });
    if (!$result['ok']) {
        $actual = 0;
    }
    $taken = $actual;

    return $result;
}

/**
 * Put taken amounts back into their wallets, newest take first.
 *
 * Used only when the rep credit failed after the wallet writes succeeded.
 * Returns whether every refund write landed.
 */
function payg_restore_wallets(array $takes): array
{
    $failed = 0;
    foreach (array_reverse($takes) as $take) {
        $amount = (int) ($take['taken'] ?? 0);
        $path = (string) ($take['path'] ?? '');
        if ($amount <= 0 || $path === '') {
            continue;
        }
        $result = wallet_json_update($path, static function (array $wallet) use ($amount): array {
            $balance = array_key_exists('Balance', $wallet) && is_numeric($wallet['Balance']) ? (int) $wallet['Balance'] : 0;
            $wallet['Balance'] = $balance + $amount;

            return $wallet;
        });
        if (!$result['ok']) {
            $failed++;
            error_log('payg: refund failed for ' . $path . ': ' . $result['error']);
        }
    }

    return ['ok' => $failed === 0, 'failed' => $failed];
}

/** Per-rep guard shared with the bot's own update path. */
function payg_acquire_rep_lock(string $repId): array
{
    global $pdo;
    $name = PAYG_LOCK_PREFIX . $repId;
    if (!is_object($pdo) || !method_exists($pdo, 'prepare')) {
        return ['ok' => true, 'held' => false, 'name' => $name];
    }
    // Short wait instead of 0: a rep busy for a moment is settled in this run
    // rather than being skipped until the next schedule.
    $stmt = $pdo->prepare('SELECT GET_LOCK(?, 3)');
    $stmt->execute([$name]);
    if ((int) $stmt->fetchColumn() !== 1) {
        return ['ok' => false, 'held' => false, 'name' => $name];
    }

    return ['ok' => true, 'held' => true, 'name' => $name];
}

function payg_release_rep_lock(string $repId): void
{
    global $pdo;
    if (!is_object($pdo) || !method_exists($pdo, 'prepare')) {
        return;
    }
    try {
        $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $stmt->execute([PAYG_LOCK_PREFIX . $repId]);
        $released = $stmt->fetchColumn();
        if ($released === null || (int) $released !== 1) {
            error_log('payg: lock for rep ' . $repId . ' was not held by this connection');
        }
    } catch (Throwable $e) {
        error_log('payg: could not release lock for rep ' . $repId . ': ' . $e->getMessage());
    }
}

/**
 * Settle one rep. Reads a fresh user row, walks that rep's own wallets from
 * the highest balance down, and credits only what was actually taken.
 */
function payg_settle_rep(string $repId, int $minBalance, string $vpnbotRoot, string $username, bool $dryRun = false): array
{
    global $pdo;

    $summary = [
        'rep_id' => $repId,
        'ok' => true,
        'skipped' => false,
        'needed' => 0,
        'taken' => 0,
        'wallets' => 0,
        'failed' => 0,
        'remaining' => 0,
        'balance_before' => 0,
        'dry_run' => $dryRun,
        'takes' => [],
        'credit_failed' => false,
        'refunded' => null,
        'error' => '',
    ];
    if (payg_valid_id($repId) === null || payg_valid_username($username) === null) {
        $summary['ok'] = false;
        $summary['skipped'] = true;
        $summary['error'] = 'invalid rep id or username';

        return $summary;
    }

    $lock = payg_acquire_rep_lock($repId);
    if (!$lock['ok']) {
        $summary['skipped'] = true;
        $summary['error'] = 'rep lock busy';

        return $summary;
    }
    try {
        // Fresh row: the cached copy may be minutes old and decide on stale debt.
        $user = select('user', '*', 'id', $repId, 'select', ['cache' => false]);
        if (!is_array($user)) {
            $summary['skipped'] = true;
            $summary['error'] = 'rep user not found';

            return $summary;
        }
        $before = (int) ($user['Balance'] ?? 0);
        $summary['balance_before'] = $before;
        $needed = payg_needed_amount($before, $minBalance);
        if ($needed <= 0) {
            $summary['skipped'] = true;

            return $summary;
        }
        $summary['needed'] = $needed;

        $dataDir = payg_resolve_instance_data_dir($vpnbotRoot, $repId, $username);
        if ($dataDir === null) {
            $summary['skipped'] = true;
            $summary['error'] = 'instance data dir unavailable';

            return $summary;
        }
        $wallets = payg_list_wallets($dataDir);
        if (!$wallets) {
            $summary['skipped'] = true;
            $summary['error'] = 'no customer wallet balance';

            return $summary;
        }

        // The row must still exist right before money moves: a rep deleted
        // between the read above and the wallet writes must never have their
        // customer wallets drained into nothing.
        $existsStmt = $pdo->prepare('SELECT 1 FROM user WHERE id = ?');
        $existsStmt->execute([$repId]);
        if ($existsStmt->fetchColumn() === false) {
            $summary['skipped'] = true;
            $summary['error'] = 'rep user row missing';

            return $summary;
        }

        $remaining = $needed;
        foreach ($wallets as $wallet) {
            if ($remaining <= 0) {
                break;
            }
            $planned = min($remaining, (int) $wallet['balance']);
            if ($planned <= 0) {
                continue;
            }
            $takenFromWallet = 0;
            $result = payg_take_from_wallet($wallet['path'], $planned, $dryRun, $takenFromWallet);
            if (!$result['ok']) {
                $summary['failed']++;
                $summary['ok'] = false;
                error_log('payg: wallet write failed for ' . $wallet['path'] . ': ' . $result['error']);
                continue;
            }
            if ($takenFromWallet > 0) {
                $remaining -= $takenFromWallet;
                $summary['taken'] += $takenFromWallet;
                $summary['wallets']++;
                $summary['takes'][] = [
                    'id' => $wallet['id'],
                    'path' => $wallet['path'],
                    'taken' => $takenFromWallet,
                ];
            }
        }
        $summary['remaining'] = $remaining;

        if (!$dryRun && $summary['taken'] > 0) {
            $creditError = null;
            $creditOk = false;
            try {
                // Checked UPDATE: the old credit helper ignored rowCount, so a
                // deleted rep row would silently swallow the customer money.
                $creditStmt = $pdo->prepare('UPDATE user SET Balance = Balance + ? WHERE id = ?');
                $creditStmt->execute([$summary['taken'], $repId]);
                if ($creditStmt->rowCount() === 1) {
                    $creditOk = true;
                } else {
                    $creditError = new RuntimeException('rep credit updated no row');
                }
            } catch (Throwable $e) {
                $creditError = $e;
            }
            if (!$creditOk) {
                // The credit did not commit: put the customer money back so a
                // database failure cannot silently destroy wallet balances.
                $restore = payg_restore_wallets($summary['takes']);
                $summary['ok'] = false;
                $summary['credit_failed'] = true;
                $summary['refunded'] = $restore['ok'];
                $summary['error'] = 'CRITICAL credit failed: ' . ($creditError ? $creditError->getMessage() : 'unknown')
                    . '; wallet refund ' . ($restore['ok'] ? 'ok' : 'FAILED (' . $restore['failed'] . ')');
                error_log('payg: rep ' . $repId . ' ' . $summary['error']);

                return $summary;
            }
            // The credit is committed from here on: never refund for a
            // failure in cache invalidation or audit logging.
            try {
                clearSelectCache('user');
            } catch (Throwable $cacheError) {
                error_log('payg: rep ' . $repId . ' cache clear failed: ' . $cacheError->getMessage());
            }
            try {
                log_balance_change(
                    $repId,
                    $summary['taken'],
                    $before,
                    $before + $summary['taken'],
                    PAYG_SOURCE,
                    PAYG_REASON,
                    '0',
                    ''
                );
            } catch (Throwable $logError) {
                // The credit is committed; never refund wallets for an audit failure.
                $summary['ok'] = false;
                $summary['error'] = 'balance log failed: ' . $logError->getMessage();
                error_log('payg: rep ' . $repId . ' ' . $summary['error']);
            }
        }
    } finally {
        if ($lock['held']) {
            payg_release_rep_lock($repId);
        }
    }

    return $summary;
}

// Test seam: the regression harness defines AGENT_PAYG_TEST_MODE before
// including this file. All functions above stay declared, but the cron
// bootstrap and the database loop are skipped.
if (defined('AGENT_PAYG_TEST_MODE')) {
    return;
}
chdir(__DIR__);
ini_set('error_log', 'error_log');
date_default_timezone_set('Asia/Tehran');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../function.php';

$textbotlang = languagechange();

// Default OFF: an unset or unknown value must never start moving customer money.
if (!payg_setting_enabled(getPaySettingValue('statuspayg', 'offpayg'))) {
    return;
}

$paygMinBalance = payg_min_balance();
$paygNotify = payg_setting_enabled(getPaySettingValue('paygnotify', 'onpayg'));
$paygDryRun = in_array('--dry-run', $argv ?? [], true) || getenv('PAYG_DRY_RUN') === '1';
$paygVpnbotRoot = dirname(__DIR__) . '/vpnbot';
$paygSetting = select('setting', '*');
$paygOtherReport = select('topicid', 'idreport', 'report', 'otherreport', 'select')['idreport'] ?? '';
$paygReps = select('botsaz', '*', null, null, 'fetchAll');

if (is_array($paygReps)) {
    foreach ($paygReps as $paygBot) {
        $paygRepId = (string) ($paygBot['id_user'] ?? '');
        $paygUsername = (string) ($paygBot['username'] ?? '');
        try {
            $paygSummary = payg_settle_rep($paygRepId, $paygMinBalance, $paygVpnbotRoot, $paygUsername, $paygDryRun);
        } catch (Throwable $paygError) {
            error_log('payg: rep ' . $paygRepId . ': ' . $paygError->getMessage());
            continue;
        }

        if ($paygDryRun) {
            echo '[payg] rep ' . $paygRepId
                . ' balance=' . $paygSummary['balance_before']
                . ' min=' . $paygMinBalance
                . ' needed=' . $paygSummary['needed']
                . ' would_take=' . $paygSummary['taken']
                . ' wallets=' . $paygSummary['wallets']
                . ' remaining=' . $paygSummary['remaining']
                . ' failed=' . $paygSummary['failed']
                . ($paygSummary['skipped'] ? ' skipped=' . $paygSummary['error'] : '')
                . PHP_EOL;
            foreach ($paygSummary['takes'] as $paygTake) {
                echo '  wallet ' . $paygTake['id'] . ': ' . $paygTake['taken'] . PHP_EOL;
            }
            continue;
        }

        if ($paygSummary['taken'] > 0 && !$paygSummary['credit_failed'] && $paygNotify) {
            $paygMessage = sprintf(
                $textbotlang['users']['agent']['paygSettled'] ?? '💳 %s Toman was settled from your customer wallets. Wallets touched: %s',
                number_format($paygSummary['taken']),
                number_format($paygSummary['wallets'])
            );
            sendmessage($paygRepId, $paygMessage, null, 'HTML');
        }

        // Partial coverage, failed writes or a failed rep credit need an
        // operator: customer money may be stuck or the rep may still be in debt.
        if ($paygSummary['ok'] === false || $paygSummary['failed'] > 0 || ($paygSummary['taken'] > 0 && $paygSummary['remaining'] > 0)) {
            $paygReport = sprintf(
                $textbotlang['Admin']['reportgroup']['paygPartial'] ?? '⚠️ PAYG settlement for rep %s is incomplete. Taken: %s, remaining: %s, failed writes: %s',
                $paygRepId,
                number_format($paygSummary['taken']),
                number_format($paygSummary['remaining']),
                number_format($paygSummary['failed'])
            );
            if ($paygSummary['error'] !== '') {
                $paygReport .= "\n" . $paygSummary['error'];
            }
            error_log('payg: ' . $paygReport);
            if (strlen((string) ($paygSetting['Channel_Report'] ?? '')) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $paygSetting['Channel_Report'],
                    'message_thread_id' => $paygOtherReport,
                    'text' => $paygReport,
                    'parse_mode' => 'HTML',
                ]);
            }
        } elseif ($paygSummary['taken'] === 0 && $paygSummary['error'] !== '') {
            error_log('payg: rep ' . $paygRepId . ' skipped: ' . $paygSummary['error']);
        }
    }
}
