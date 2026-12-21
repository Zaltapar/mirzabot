<?php
/**
 * Runtime negative-auth matrix for the miniapp Management actions (P4).
 *
 * DB-backed, mirroring tests/browser_mode_regression.php: it runs only with
 * MIRZA_TEST_PDO_DSN (+ optional MIRZA_TEST_DB_USER / MIRZA_TEST_DB_PASS), needs
 * an installed config.php pointing at that same database, and serves
 * /api/miniapp through php -S. Without a DSN it prints [SKIP] and exits 0.
 *
 * It seeds disposable users/admins in 990000101..990000110, drives the real
 * endpoint over HTTP, and deletes every row it created (user, admin,
 * idempotency_keys, rate_limits, logs_api) in a finally-style cleanup.
 */
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? "[PASS] " : "[FAIL] ") . $name . "\n";
    if (!$ok) {
        $fail++;
    }
}

/**
 * Thrown when the harness cannot run (server did not start); the outer catch
 * turns it into a [SKIP] line while the finally still cleans up.
 */
final class AdminAuthRuntimeSkip extends RuntimeException
{
}

/**
 * Seed one user row with every NOT NULL column of db/tables/user.php filled.
 * $overrides carries the identity-specific values (status, agent, token...).
 */
function seedUser(PDO $pdo, string $id, array $overrides): void
{
    $row = array_merge([
        'username' => 'p4_user_' . $id,
        'user_status' => 'Active',
        'agent' => 'f',
        'token' => null,
        'token_expires_at' => null,
    ], $overrides);
    $stmt = $pdo->prepare(
        "INSERT INTO user
          (id, limit_usertest, roll_Status, username, Processing_value, Processing_value_one,
           Processing_value_tow, Processing_value_four, step, number, Balance, User_Status,
           pagenumber, message_count, last_message_time, agent, affiliatescount, affiliates,
           namecustom, number_username, register, verify, cardpayment, token, token_expires_at, lang)
        VALUES
          (:id, 0, 1, :username, '', '', '', '', 'home', 'none', 0, :user_status,
           0, '0', '0', :agent, '0', '0', 'none', '100', '0', '1', '1', :token, :expires, 'fa')"
    );
    $stmt->bindValue(':id', $id);
    $stmt->bindValue(':username', (string) $row['username']);
    $stmt->bindValue(':user_status', (string) $row['user_status']);
    $stmt->bindValue(':agent', (string) $row['agent']);
    $stmt->bindValue(':token', $row['token'], $row['token'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $stmt->bindValue(':expires', $row['token_expires_at'], $row['token_expires_at'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    $stmt->execute();
}

$dsn = getenv('MIRZA_TEST_PDO_DSN');
if ($dsn === false || $dsn === '') {
    echo "[SKIP] admin auth runtime matrix (set MIRZA_TEST_PDO_DSN to run against a live MySQL)\n";
    exit(0);
}
try {
    $pdo = new PDO($dsn, getenv('MIRZA_TEST_DB_USER') ?: null, getenv('MIRZA_TEST_DB_PASS') ?: null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (Throwable $e) {
    echo "[SKIP] admin auth runtime matrix (could not connect: " . $e->getMessage() . ")\n";
    exit(0);
}

$seededIds = [
    '990000101', '990000102', '990000103', '990000104', '990000105',
    '990000106', '990000107', '990000108', '990000109', '990000110',
];
// Fixed 40-char opaque tokens, one per identity. 'revoked' is presented but
// never stored (990000109 has token NULL), so it must read as invalid.
$tokens = [
    'administrator' => 'p4-admin-' . str_repeat('a', 31),
    'seller' => 'p4-seller-' . str_repeat('s', 30),
    'support' => 'p4-support-' . str_repeat('p', 29),
    'blocked' => 'p4-blocked-' . str_repeat('b', 29),
    'sellerAdmin' => 'p4-seller2-' . str_repeat('d', 29),
    'normal' => 'p4-normal-' . str_repeat('n', 30),
    'expired' => 'p4-expired-' . str_repeat('e', 29),
    'revoked' => 'p4-revoked-' . str_repeat('r', 29),
    'demoted' => 'p4-target-' . str_repeat('t', 30),
];
$testActions = ['admin_stats_overview', 'admin_user_block', 'admin_account_update', 'admin_accounts_list'];
$logFloor = (int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM logs_api')->fetchColumn();
$cleanup = static function () use ($pdo, $seededIds, $logFloor, $testActions): void {
    $in = implode(',', array_fill(0, count($seededIds), '?'));
    foreach ([['user', 'id'], ['admin', 'id_admin'], ['idempotency_keys', 'user_id']] as $pair) {
        try {
            $stmt = $pdo->prepare("DELETE FROM {$pair[0]} WHERE {$pair[1]} IN ($in)");
            $stmt->execute($seededIds);
        } catch (Throwable $e) {
            // An older matrix database may lack a table; the suite's own
            // checks still report the real failure.
        }
    }
    try {
        $pdo->exec("DELETE FROM rate_limits WHERE bucket IN ('miniapp_auth','miniapp_admin')");
    } catch (Throwable $e) {
    }
    try {
        $actionIn = implode(',', array_fill(0, count($testActions), '?'));
        $stmt = $pdo->prepare("DELETE FROM logs_api WHERE id > ? AND actions IN ($actionIn)");
        $stmt->execute(array_merge([$logFloor], $testActions));
    } catch (Throwable $e) {
    }
};

$server = null;
$routerDir = '';
$routerFile = '';
$serverErrFile = '';
$skipReason = '';
try {
    $cleanup(); // stale rows from an interrupted previous run

    $now = time();
    seedUser($pdo, '990000101', ['username' => 'p4_admin_a', 'token' => $tokens['administrator'], 'token_expires_at' => $now + 3600]);
    seedUser($pdo, '990000102', ['username' => 'p4_seller', 'token' => $tokens['seller'], 'token_expires_at' => $now + 3600]);
    seedUser($pdo, '990000103', ['username' => 'p4_support', 'token' => $tokens['support'], 'token_expires_at' => $now + 3600]);
    seedUser($pdo, '990000104', ['username' => 'p4_blocked', 'user_status' => 'block', 'token' => $tokens['blocked'], 'token_expires_at' => $now + 3600]);
    seedUser($pdo, '990000105', ['username' => 'p4_seller_admin', 'token' => $tokens['sellerAdmin'], 'token_expires_at' => $now + 3600]);
    seedUser($pdo, '990000106', ['username' => 'p4_normal', 'agent' => 'n2', 'token' => $tokens['normal'], 'token_expires_at' => $now + 3600]);
    seedUser($pdo, '990000107', ['username' => 'p4_target']);
    seedUser($pdo, '990000108', ['username' => 'p4_expired', 'token' => $tokens['expired'], 'token_expires_at' => $now - 60]);
    seedUser($pdo, '990000109', ['username' => 'p4_revoked', 'token' => $tokens['revoked'], 'token_expires_at' => $now + 3600]);
    seedUser($pdo, '990000110', ['username' => 'p4_demoted', 'token' => $tokens['demoted'], 'token_expires_at' => $now + 3600]);

    $adminInsert = $pdo->prepare('INSERT INTO admin (id_admin, username, password, rule) VALUES (?, ?, ?, ?)');
    $unusableHash = password_hash('p4-unusable', PASSWORD_BCRYPT);
    foreach ([
        '990000101' => 'administrator',
        '990000102' => 'Seller',
        '990000103' => 'support',
        '990000104' => 'administrator',
        '990000105' => 'Seller',
        '990000108' => 'administrator',
        '990000109' => 'administrator',
        '990000110' => 'administrator',
    ] as $adminId => $rule) {
        $adminInsert->execute([(string) $adminId, 'p4_admin_' . $adminId, $unusableHash, $rule]);
    }
    // Real revocation for 990000109: its token existed and is cleared with the
    // same NULL write revoke_miniapp_token() performs, so R is a revoked bearer
    // rather than a token that was never issued.
    $pdo->prepare('UPDATE user SET token = NULL, token_expires_at = NULL WHERE id = ?')->execute(['990000109']);

    $routerDir = sys_get_temp_dir() . '/mirza_admin_auth_router_' . getmypid();
    @mkdir($routerDir);
    $routerFile = $routerDir . '/router.php';
    file_put_contents(
        $routerFile,
        '<?php' . "\n"
        . '$uri = parse_url($_SERVER[\'REQUEST_URI\'], PHP_URL_PATH);' . "\n"
        . 'if ($uri === \'/api/miniapp\') { require ' . var_export($root . '/api/miniapp.php', true) . '; return true; }' . "\n"
        . 'http_response_code(404);' . "\n"
    );
    $port = 19000 + random_int(0, 999);
    // stdout -> /dev/null (the access log is what deadlocks an undrained
    // pipe); stderr -> a file, never polled while the server runs.
    $serverErrFile = $routerDir . '/server_stderr.log';
    $server = proc_open(
        ['php', '-S', '127.0.0.1:' . $port, '-t', $routerDir, $routerFile],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', $serverErrFile, 'w']],
        $pipes,
        $routerDir,
    );

    if (!is_resource($server)) {
        throw new AdminAuthRuntimeSkip('[SKIP] admin auth runtime matrix (could not start php -S)');
    }

    $mhttp = static function (string $method, string $url, array $headers, string $body = '') {
        $headerLines = [];
        foreach ($headers as $pair) {
            $headerLines[] = $pair[0] . ': ' . $pair[1];
        }
        $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headerLines), 'content' => $body, 'ignore_errors' => true, 'timeout' => 30]]);
        $response = @file_get_contents($url, false, $context);
        $status = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $hm)) {
                $status = (int) $hm[1];
            }
        }
        return ['status' => $status, 'body' => $response === false ? '' : $response, 'json' => json_decode($response === false ? '' : $response, true)];
    };
    $callMiniapp = static function (string $action, string $token, array $query = []) use ($mhttp, $port): array {
        $headers = [];
        if ($token !== '') {
            $headers[] = ['Authorization', 'Bearer ' . $token];
        }
        $url = 'http://127.0.0.1:' . $port . '/api/miniapp?actions=' . rawurlencode($action);
        foreach ($query as $key => $value) {
            $url .= '&' . rawurlencode((string) $key) . '=' . rawurlencode((string) $value);
        }
        return $mhttp('GET', $url, $headers);
    };
    $postMiniapp = static function (string $action, string $token, array $body) use ($mhttp, $port): array {
        return $mhttp('POST', 'http://127.0.0.1:' . $port . '/api/miniapp', [
            ['Authorization', 'Bearer ' . $token],
            ['Content-Type', 'application/json'],
        ], (string) json_encode(array_merge(['actions' => $action], $body)));
    };

    // Wait for the server to answer at all.
    $booted = false;
    for ($i = 0; $i < 50; $i++) {
        if ($mhttp('GET', 'http://127.0.0.1:' . $port . '/api/miniapp?actions=countries', [], '')['status'] !== 0) {
            $booted = true;
            break;
        }
        usleep(200000);
    }
    if (!$booted) {
        $skipReason = '[SKIP] admin auth runtime matrix (php -S did not boot)';
    } else {
        $logMax = static function () use ($pdo): int {
            return (int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM logs_api')->fetchColumn();
        };
        // Poll up to 2s for the first audit row after $afterId with this
        // action: the row is written at request shutdown, so it can trail the
        // HTTP response. Never accept a row from an earlier request.
        $waitAudit = static function (int $afterId, string $action) use ($pdo): ?array {
            $deadline = microtime(true) + 2.0;
            do {
                $stmt = $pdo->prepare('SELECT id, data FROM logs_api WHERE id > :max_id AND actions = :action ORDER BY id ASC LIMIT 1');
                $stmt->execute([':max_id' => $afterId, ':action' => $action]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($row)) {
                    return $row;
                }
                usleep(50000);
            } while (microtime(true) < $deadline);
            return null;
        };
        // Boot probe: the installed config.php must point at the same database
        // the suite seeded, otherwise every identity assertion below is noise.
        $probeBefore = $logMax();
        $probe = $callMiniapp('admin_stats_overview', $tokens['administrator']);
        if ($probe['status'] !== 200) {
            $skipReason = '[SKIP] admin auth runtime matrix (config.php does not point at the MIRZA_TEST_PDO_DSN database)';
        } else {
            // Drain the boot probe's shutdown audit row before the first
            // baseline capture. It has the same action and actor as the admin
            // GET below, so a late probe row would otherwise be matched by the
            // first poll and shift every later audit assertion by one request.
            check('audit: boot probe row is visible before the baseline', $waitAudit($probeBefore, 'admin_stats_overview') !== null);
            $expect = static function (string $name, array $response, int $status, string $msg): void {
                check($name, ($response['status'] ?? 0) === $status && (($response['json']['msg'] ?? null) === $msg));
            };

            // --- Representative GET admin action: positive baseline + audit ---
            $before = $logMax();
            $r = $callMiniapp('admin_stats_overview', $tokens['administrator']);
            check('administrator: admin_stats_overview -> 200', $r['status'] === 200 && ($r['json']['status'] ?? null) === true);
            $auditRow = $waitAudit($before, 'admin_stats_overview');
            $auditData = is_array($auditRow) ? json_decode((string) $auditRow['data'], true) : null;
            check(
                'audit: administrator GET row has admin_rule administrator, outcome ok, status 200 and no secret',
                is_array($auditData)
                && ($auditData['admin_rule'] ?? null) === 'administrator'
                && ($auditData['outcome'] ?? null) === 'ok'
                && ($auditData['status'] ?? null) === 200
                && !array_key_exists('token', $auditData)
                && !array_key_exists('password', $auditData)
            );

            // --- Negative identities ---
            $before = $logMax();
            $r = $callMiniapp('admin_stats_overview', $tokens['seller']);
            $expect('Seller: admin_stats_overview -> 403 not_admin', $r, 403, 'not_admin');
            $auditRow = $waitAudit($before, 'admin_stats_overview');
            $auditData = is_array($auditRow) ? json_decode((string) $auditRow['data'], true) : null;
            check(
                'audit: Seller 403 row has admin_rule Seller, outcome error, status 403 and no secret',
                is_array($auditData)
                && ($auditData['admin_rule'] ?? null) === 'Seller'
                && ($auditData['outcome'] ?? null) === 'error'
                && ($auditData['status'] ?? null) === 403
                && !array_key_exists('token', $auditData)
                && !array_key_exists('password', $auditData)
            );
            $expect('support: admin_stats_overview -> 403 not_admin', $callMiniapp('admin_stats_overview', $tokens['support']), 403, 'not_admin');
            $expect('Seller admin row: admin_stats_overview -> 403 not_admin', $callMiniapp('admin_stats_overview', $tokens['sellerAdmin']), 403, 'not_admin');
            $expect('normal user: admin_stats_overview -> 403 not_admin', $callMiniapp('admin_stats_overview', $tokens['normal']), 403, 'not_admin');
            $expect('blocked administrator: admin_stats_overview -> 402 user blocked', $callMiniapp('admin_stats_overview', $tokens['blocked']), 402, 'user blocked');
            $expect('expired token: admin_stats_overview -> 403 Token expired', $callMiniapp('admin_stats_overview', $tokens['expired']), 403, 'Token expired');
            $expect('revoked token: admin_stats_overview -> 403 Token invalid', $callMiniapp('admin_stats_overview', $tokens['revoked']), 403, 'Token invalid');
            $expect('guest: admin_stats_overview -> 403 Token invalid', $callMiniapp('admin_stats_overview', ''), 403, 'Token invalid');
            $expect('Seller cannot spoof user_id: admin_stats_overview -> 403 not_admin', $callMiniapp('admin_stats_overview', $tokens['seller'], ['user_id' => '990000101']), 403, 'not_admin');

            // --- Representative POST admin action: non-admin writes nothing ---
            $r = $postMiniapp('admin_user_block', $tokens['seller'], [
                'target_user_id' => 990000107,
                'block' => true,
                'idempotency_key' => 'p4-seller-block-1',
            ]);
            $expect('Seller: admin_user_block -> 403 not_admin', $r, 403, 'not_admin');
            $targetStatus = (string) $pdo->query("SELECT User_Status FROM user WHERE id = '990000107'")->fetchColumn();
            check('Seller POST wrote nothing: target 990000107 still Active', $targetStatus === 'Active');

            $r = $postMiniapp('admin_user_block', $tokens['administrator'], [
                'target_user_id' => 990000107,
                'block' => true,
                'idempotency_key' => 'p4-admin-block-1',
            ]);
            check('administrator: admin_user_block -> 200', $r['status'] === 200 && ($r['json']['status'] ?? null) === true);
            $targetStatus = (string) $pdo->query("SELECT User_Status FROM user WHERE id = '990000107'")->fetchColumn();
            check('administrator POST wrote: target 990000107 is block', $targetStatus === 'block');

            // --- Busy: the demotion writer must wait on the target's lock ---
            $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
            $lock->execute(['mirza_user_990000110']);
            $lockHeld = (int) $lock->fetchColumn() === 1;
            check('busy setup: test connection owns mirza_user_990000110', $lockHeld);
            if ($lockHeld) {
                try {
                    $ruleBefore = (string) $pdo->query("SELECT rule FROM admin WHERE id_admin = '990000110'")->fetchColumn();
                    $tokenBefore = (string) $pdo->query("SELECT token FROM user WHERE id = '990000110'")->fetchColumn();
                    $r = $postMiniapp('admin_account_update', $tokens['administrator'], ['id_admin' => '990000110', 'rule' => 'Seller']);
                    $expect('busy: admin_account_update under the held target lock -> 409 busy', $r, 409, 'busy');
                    $ruleAfter = (string) $pdo->query("SELECT rule FROM admin WHERE id_admin = '990000110'")->fetchColumn();
                    $tokenAfter = (string) $pdo->query("SELECT token FROM user WHERE id = '990000110'")->fetchColumn();
                    check('busy: rule and token unchanged while the lock is held', $ruleAfter === $ruleBefore && $ruleAfter === 'administrator' && $tokenAfter === $tokenBefore);
                } finally {
                    $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute(['mirza_user_990000110']);
                }
            }

            // --- Demotion: rule write and token revocation are one transaction ---
            $r = $postMiniapp('admin_account_update', $tokens['administrator'], ['id_admin' => '990000110', 'rule' => 'Seller']);
            check('demotion: administrator demotes 990000110 -> 200', $r['status'] === 200 && ($r['json']['status'] ?? null) === true);
            $demotedToken = $pdo->query("SELECT token FROM user WHERE id = '990000110'")->fetchColumn();
            check('demotion: 990000110 token is revoked (NULL)', $demotedToken === null);
            $expect('demotion: the old target token -> 403 Token invalid', $callMiniapp('admin_stats_overview', $tokens['demoted']), 403, 'Token invalid');

            // --- Account list DTO exposes no password or token ---
            $r = $callMiniapp('admin_accounts_list', $tokens['administrator']);
            $items = $r['json']['obj']['items'] ?? null;
            $keysOk = is_array($items) && count($items) > 0;
            if (is_array($items)) {
                foreach ($items as $item) {
                    $keys = array_keys($item);
                    sort($keys);
                    if ($keys !== ['id_admin', 'is_self', 'rule']) {
                        $keysOk = false;
                    }
                }
            }
            check('admin_accounts_list: 200 and every item exposes exactly id_admin, rule, is_self', $r['status'] === 200 && $keysOk);

            // --- Admin rate limit: 120/60s fixed window, 121st -> 429 ---
            $pdo->exec("DELETE FROM rate_limits WHERE bucket = 'miniapp_admin'");
            if (time() % 60 > 30) {
                // Windows are epoch-minute aligned; starting mid-window would
                // let the 121-request loop straddle a reset and never limit.
                sleep(61 - (time() % 60));
            }
            $statuses = [];
            $lastLimit = null;
            for ($i = 1; $i <= 121; $i++) {
                $r = $callMiniapp('admin_stats_overview', $tokens['administrator']);
                $statuses[$i] = $r['status'];
                if ($i === 121) {
                    $lastLimit = $r;
                }
            }
            check('rate limit: request 120 with the administrator token -> 200', ($statuses[120] ?? 0) === 200);
            check('rate limit: request 121 -> 429 with a positive retry_after', ($statuses[121] ?? 0) === 429 && (int) ($lastLimit['json']['retry_after'] ?? 0) > 0);
        }
    }
} catch (AdminAuthRuntimeSkip $e) {
    $skipReason = $e->getMessage();
} catch (Throwable $e) {
    check('runtime suite completed without an exception (' . $e->getMessage() . ')', false);
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    if ($routerFile !== '') {
        @unlink($routerFile);
    }
    if ($serverErrFile !== '') {
        @unlink($serverErrFile);
    }
    if ($routerDir !== '') {
        @rmdir($routerDir);
    }
    $cleanup();
}

if ($skipReason !== '') {
    echo $skipReason . "\n";
    exit(0);
}
echo $fail === 0 ? "\nALL P4 RUNTIME CHECKS PASSED\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
