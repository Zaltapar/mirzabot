<?php
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void {
    global $fail;
    echo ($ok ? "[PASS] " : "[FAIL] ") . $name . "\n";
    if (!$ok) { $fail++; }
}
function src(string $path): string {
    $content = @file_get_contents($path);
    return $content === false ? '' : $content;
}
function between(string $source, string $start, string $end): string {
    $startPos = strpos($source, $start);
    if ($startPos === false) {
        return '';
    }
    $endPos = strpos($source, $end, $startPos);
    if ($endPos === false || $endPos <= $startPos) {
        return '';
    }
    return substr($source, $startPos, $endPos - $startPos);
}

// --- Task 1: settings columns + widget_replay table + migration ---
check('setting schema registers browser_login_enabled default off',
    strpos(src($root . '/db/tables/setting.php'), "['browser_login_enabled', '0', 'VARCHAR(10)']") !== false);
check('setting schema registers browser_login_bot_username',
    strpos(src($root . '/db/tables/setting.php'), "'browser_login_bot_username'") !== false);
check('widget_replay table file exists with hash PK and expires index',
    strpos(src($root . '/db/tables/widget_replay.php'), 'PRIMARY KEY') !== false
    && strpos(src($root . '/db/tables/widget_replay.php'), 'expires_at') !== false);
$migrationFiles = glob($root . '/db/migrations/*_browser_login_widget_replay.php') ?: [];
$migrationBase = $migrationFiles ? basename($migrationFiles[0]) : '';
check('browser migration exists with a number above 022 (never reuses panel_migrate)',
    $migrationFiles !== [] && (int) substr($migrationBase, 0, 3) > 22);

// --- Task 2: admin toggle in panel settings ---
$panelSettings = src($root . '/panel/settings.php');
check('admin settings persist browser_login_enabled checkbox',
    strpos($panelSettings, "update(\"setting\", \"browser_login_enabled\"") !== false);
check('admin settings expose browser_login_bot_username field',
    strpos($panelSettings, 'name="browser_login_bot_username"') !== false);

// --- Task 3: widget validator + shared token helper ---
//
// The helpers live in api/login_widget.php, a pure no-require file (deviation,
// recorded: api/utils.php requires config.php, which dies without a live DB,
// so the spec §3.3 vector tests cannot include api/utils.php in a bare CLI
// environment). api/utils.php loads it, so endpoint callers get the same
// global functions.
require_once $root . '/api/login_widget.php';
check('api/utils.php wires the widget helpers',
    strpos(src($root . '/api/utils.php'), 'login_widget.php') !== false);

function widget_rejected(array $payload, string $token, int $now): bool {
    try {
        validate_telegram_login_widget($payload, $token, $now);
        return false;
    } catch (InvalidArgumentException $e) {
        return true;
    } catch (Throwable $e) {
        return false; // an unexpected exception type is not a clean rejection
    }
}

$widgetToken = '123456:ABC-DEF1234ghIkl-zyx57W2v1u123ew11';
$widgetPayload = [
    'auth_date' => 1679130118,
    'first_name' => 'Serhii',
    'id' => 111111111,
    'username' => 'serhii_test',
    'hash' => '327f653aea9a6077f184c25ab5330c7831b9ed7bb17398571012b1381c32de2e',
];
try {
    $v = validate_telegram_login_widget($widgetPayload, $widgetToken, 1679130118);
    check('widget test vector verifies', (string) $v['id'] === '111111111');
} catch (Throwable $e) {
    check('widget test vector verifies', false);
}
// Wrong-key control: the WebAppData-derived hash 7b51ede8… must be rejected.
$wrongKey = $widgetPayload;
$wrongKey['hash'] = '7b51ede8db0759f0528722f72e878b3f16fadf9e02bf688d223934296c74055c';
check('widget verifier rejects WebAppData-key hash', widget_rejected($wrongKey, $widgetToken, 1679130118));
// Tampered field, stale, future-beyond-skew, short hash, extra field smuggling:
$tampered = $widgetPayload; $tampered['first_name'] = 'Mallory';
check('widget verifier rejects tampered first_name', widget_rejected($tampered, $widgetToken, 1679130118));
check('widget verifier rejects stale auth_date (>300s)', widget_rejected($widgetPayload, $widgetToken, 1679130118 + 301));
check('widget verifier rejects future auth_date (>60s skew)', widget_rejected($widgetPayload, $widgetToken, 1679130118 - 61));
$shortHash = $widgetPayload; $shortHash['hash'] = 'abc';
check('widget verifier rejects short hash', widget_rejected($shortHash, $widgetToken, 1679130118));
$extra = $widgetPayload; $extra['admin'] = '1';
try {
    validate_telegram_login_widget($extra, $widgetToken, 1679130118);
    check('widget verifier ignores extra non-official fields', true);
} catch (Throwable $e) {
    check('widget verifier ignores extra non-official fields', false);
}
check('verify.php issues tokens via shared helper', strpos(src($root . '/api/verify.php'), 'issue_miniapp_token(') !== false);

// --- Task 4: POST /api/widget_verify endpoint ---
$endpoint = src($root . '/api/widget_verify.php');
check('widget endpoint gates on browser_login_enabled before anything', strpos($endpoint, 'browser_login_enabled') !== false);
check('widget endpoint enforces Origin/Referer host', strpos($endpoint, '$domainhosts') !== false);
check('widget endpoint verifies the signature via the shared validator', strpos($endpoint, 'validate_telegram_login_widget(') !== false);
check('widget endpoint is POST-only', strpos($endpoint, 'REQUEST_METHOD') !== false);
check('widget endpoint rate-limits by ip before hash check', strpos($endpoint, "'widget_verify_ip'") !== false);
check('widget endpoint rate-limits by telegram id', strpos($endpoint, "'widget_verify_id'") !== false);
check('widget endpoint claims single-use replay', strpos($endpoint, 'claim_widget_replay_once(') !== false);
check('widget endpoint creates first-login user with bot defaults', strpos($endpoint, 'INSERT IGNORE INTO user') !== false);
check('widget endpoint order: feature gate before origin check',
    strpos($endpoint, 'browser_login_enabled') !== false && strpos($endpoint, 'HTTP_ORIGIN') !== false
    && strpos($endpoint, 'browser_login_enabled') < strpos($endpoint, 'HTTP_ORIGIN'));
check('widget endpoint order: ip rate limit before signature check',
    strpos($endpoint, "'widget_verify_ip'") < strpos($endpoint, 'validate_telegram_login_widget('));
check('widget endpoint order: replay claim before token issuance',
    strpos($endpoint, 'claim_widget_replay_once(') < strpos($endpoint, 'issue_miniapp_token('));

$widgetMatrixPdo = null;
$widgetDsn = getenv('MIRZA_TEST_PDO_DSN');
if ($widgetDsn === false || $widgetDsn === '') {
    echo "[SKIP] widget endpoint functional matrix (set MIRZA_TEST_PDO_DSN to run against a live MySQL)\n";
} else {
    try {
        $widgetMatrixPdo = new PDO($widgetDsn, getenv('MIRZA_TEST_DB_USER') ?: null, getenv('MIRZA_TEST_DB_PASS') ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    } catch (Throwable $e) {
        echo "[SKIP] widget endpoint functional matrix (could not connect: " . $e->getMessage() . ")\n";
        $widgetMatrixPdo = null;
    }
}

if ($widgetMatrixPdo) {
    // Build signed payloads against the install's real bot token and serve the
    // endpoint through php -S (the tester host's config.php must be installed;
    // a broken install skips the matrix instead of failing it).
    $cfgSrc = src($root . '/config.php');
    $botTokenTest = (string) (preg_match("/\\\$APIKEY\s*=\s*'([^']*)'/", $cfgSrc, $m) ? $m[1] : '');
    $testDomainHost = (string) (preg_match("/\\\$domainhosts\s*=\s*'([^']*)'/", $cfgSrc, $m) ? $m[1] : '');
    $expectedHost = parse_url('//' . $testDomainHost, PHP_URL_HOST) ?: $testDomainHost;
    if ($botTokenTest === '' || $testDomainHost === '') {
        echo "[SKIP] widget endpoint functional matrix (config.php is not installed)\n";
    } else {
        $widgetSign = static function (array $fields, string $secret): string {
            $lines = [];
            foreach ($fields as $key => $value) {
                if ($key === 'hash' || !is_scalar($value) || $value === '' || $value === null) {
                    continue;
                }
                $lines[] = $key . '=' . $value;
            }
            sort($lines, SORT_STRING);
            return hash_hmac('sha256', implode("\n", $lines), hash('sha256', $secret, true));
        };
        $widgetUser = [
            'id' => '990000001',
            'username' => 'widget_smoke',
            'first_name' => 'Widget',
            'auth_date' => time(),
        ];
        $widgetUser['hash'] = $widgetSign($widgetUser, $botTokenTest);

        $routerDir = sys_get_temp_dir() . '/mirza_widget_router_' . getmypid();
        @mkdir($routerDir);
        $routerFile = $routerDir . '/router.php';
        file_put_contents($routerFile, '<?php' . "\n" . '$uri = parse_url($_SERVER[\'REQUEST_URI\'], PHP_URL_PATH);' . "\n" . 'if ($uri === \'/api/widget_verify\') { require ' . var_export($root . '/api/widget_verify.php', true) . '; return true; }' . "\n" . 'http_response_code(404);' . "\n");
        $port = 18000 + random_int(0, 999);
        // stdout (php -S access log) goes to /dev/null: an undrained pipe fills
        // its ~64KB buffer and blocks the single-worker server on write(),
        // deadlocking every later request. No pipes here, so $pipes is unused.
        $server = proc_open(
            ['php', '-S', '127.0.0.1:' . $port, '-t', $routerDir, $routerFile],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            $routerDir,
        );
        if ($server === false) {
            echo "[SKIP] widget endpoint functional matrix (could not start php -S)\n";
            $widgetMatrixPdo = null;
        } else {
            $widgetHttp = static function (string $method, string $url, array $headers, string $body) use ($port) {
                $headerLines = [];
                foreach ($headers as $pair) {
                    $headerLines[] = $pair[0] . ': ' . $pair[1];
                }
                $context = stream_context_create(['http' => [
                    'method' => $method,
                    'header' => implode("\r\n", $headerLines),
                    'content' => $body,
                    'ignore_errors' => true,
                    'timeout' => 10,
                ]]);
                $response = @file_get_contents($url, false, $context);
                $status = 0;
                foreach ($http_response_header ?? [] as $h) {
                    if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $hm)) {
                        $status = (int) $hm[1];
                    }
                }
                return ['status' => $status, 'body' => $response === false ? '' : $response, 'json' => json_decode($response === false ? '' : $response, true)];
            };
            $postWidget = static function (array $payload, string $origin) use ($widgetHttp, $port, $root, $expectedHost) {
                $headers = [['Content-Type', 'application/json']];
                if ($origin !== '') {
                    $headers[] = ['Origin', $origin];
                }
                return $widgetHttp('POST', 'http://127.0.0.1:' . $port . '/api/widget_verify', $headers, json_encode($payload));
            };

            // Sanity: the server must actually boot against a live DB.
            $warmup = ['status' => 0, 'body' => ''];
            for ($attempt = 0; $attempt < 25; $attempt++) {
                $warmup = $postWidget(['id' => '1', 'auth_date' => time(), 'hash' => str_repeat('0', 64)], 'https://' . $expectedHost);
                if ($warmup['status'] !== 0) {
                    break;
                }
                usleep(200000);
            }
            if (strpos($warmup['body'], 'database connection failed') !== false || $warmup['status'] === 0) {
                echo "[SKIP] widget endpoint functional matrix (server could not reach the database)\n";
            } else {
                $savedToggle = (string) ($widgetMatrixPdo->query("SELECT browser_login_enabled FROM setting LIMIT 1")->fetchColumn() ?: '0');
                $widgetMatrixPdo->exec("DELETE FROM user WHERE id = '990000001'");
                $widgetMatrixPdo->exec("DELETE FROM rate_limits WHERE (bucket = 'widget_verify_id' AND identifier LIKE 'id:990000001%') OR (bucket = 'widget_verify_ip' AND identifier LIKE 'ip:127.0.0.1%')");

                $setToggle = static function (string $on) use ($widgetMatrixPdo) {
                    $widgetMatrixPdo->exec("UPDATE setting SET browser_login_enabled = '" . ($on === '1' ? '1' : '0') . "'");
                };
                $freshPayload = static function (int $authDate) use ($widgetUser, $botTokenTest, $widgetSign): array {
                    $p = $widgetUser;
                    $p['auth_date'] = $authDate;
                    $p['hash'] = $widgetSign($p, $botTokenTest);
                    return $p;
                };

                // A: kill-switch off -> 403 Browser login disabled
                $setToggle('0');
                $r = $postWidget($freshPayload(time()), 'https://' . $expectedHost);
                check('widget matrix: toggle off -> 403 Browser login disabled',
                    $r['status'] === 403 && ($r['json']['msg'] ?? '') === 'Browser login disabled' && empty($r['json']['token']));

                // B: wrong Origin host -> 403
                $setToggle('1');
                $r = $postWidget($freshPayload(time()), 'https://evil.example');
                check('widget matrix: wrong Origin host -> 403', $r['status'] === 403 && empty($r['json']['token']));

                // H: no Origin and no Referer -> 403
                $r = $postWidget($freshPayload(time()), '');
                check('widget matrix: absent Origin/Referer -> 403', $r['status'] === 403);

                // G: GET -> 405
                $r = $widgetHttp('GET', 'http://127.0.0.1:' . $port . '/api/widget_verify', [['Origin', 'https://' . $expectedHost]], '');
                check('widget matrix: GET -> 405', $r['status'] === 405);

                // C: valid payload + same origin -> 200 + token + user_id + row defaults
                $payloadC = $freshPayload(time());
                $r = $postWidget($payloadC, 'https://' . $expectedHost);
                $tokenC = $r['json']['token'] ?? '';
                $claimedHashes = [hash('sha256', $payloadC['hash'])];
                check('widget matrix: valid payload -> 200 with token and user_id',
                    $r['status'] === 200 && ($r['json']['status'] ?? false) === true
                    && is_string($tokenC) && strlen($tokenC) === 40 && ($r['json']['user_id'] ?? '') === '990000001');
                $row = $widgetMatrixPdo->query("SELECT agent, Balance, User_Status, step, number, register FROM user WHERE id = '990000001'")->fetch(PDO::FETCH_ASSOC);
                check('widget matrix: first-login row carries bot defaults',
                    is_array($row) && $row['agent'] === 'f' && (string) $row['Balance'] === '0' && $row['User_Status'] === 'Active'
                    && $row['step'] === 'none' && $row['number'] === 'none' && (int) $row['register'] > 0);
                $replayRow = $widgetMatrixPdo->query("SELECT COUNT(*) FROM widget_replay WHERE hash = '" . hash('sha256', $payloadC['hash']) . "'")->fetchColumn();
                check('widget matrix: payload hash claimed in widget_replay', (int) $replayRow === 1);

                // D: identical payload replayed -> 403
                $r = $postWidget($payloadC, 'https://' . $expectedHost);
                check('widget matrix: identical payload replay -> 403', $r['status'] === 403 && ($r['json']['msg'] ?? '') === 'Payload already used');

                // E: second fresh payload -> 200 with the SAME unexpired token.
                // Distinct auth_date offsets so the payloads (and their
                // single-use claims) never collide with C within the same second.
                $payloadE = $freshPayload(time() + 5);
                $r = $postWidget($payloadE, 'https://' . $expectedHost);
                if ($r['status'] === 200) {
                    $claimedHashes[] = hash('sha256', $payloadE['hash']);
                }
                check('widget matrix: fresh payload reuses the unexpired token',
                    $r['status'] === 200 && ($r['json']['token'] ?? '') === $tokenC);

                // F: blocked user still gets a token here (402 comes from miniapp per-request)
                $widgetMatrixPdo->exec("UPDATE user SET User_Status = 'block' WHERE id = '990000001'");
                $payloadF = $freshPayload(time() + 10);
                $r = $postWidget($payloadF, 'https://' . $expectedHost);
                if ($r['status'] === 200) {
                    $claimedHashes[] = hash('sha256', $payloadF['hash']);
                }
                check('widget matrix: blocked user -> 200 token issued (parity: block check is per-request in miniapp)',
                    $r['status'] === 200 && ($r['json']['token'] ?? '') === $tokenC);

                // Cleanup
                $widgetMatrixPdo->exec("UPDATE setting SET browser_login_enabled = '" . $savedToggle . "'");
                $widgetMatrixPdo->exec("DELETE FROM user WHERE id = '990000001'");
                foreach ($claimedHashes as $claimedHash) {
                    $widgetMatrixPdo->exec("DELETE FROM widget_replay WHERE hash = '" . $claimedHash . "'");
                }
            }
            proc_terminate($server);
            proc_close($server);
            @unlink($routerFile);
            @rmdir($routerDir);
        }
    }
}

// --- Task 5: public allow-list gate in api/miniapp.php ---
$miniappSrc = src($root . '/api/miniapp.php');
check('miniapp defines the 7-action public allow-list',
    strpos($miniappSrc, "'countries','categories','time_ranges','services','custom_price','feature_status','terms'") !== false);
check('public path requires GET and empty bearer', strpos($miniappSrc, 'MINIAPP_PUBLIC_ACTIONS') !== false && strpos($miniappSrc, "\$tokencheck === ''") !== false && strpos($miniappSrc, "\$method === 'GET'") !== false);
check('bearer extraction is hoisted above the public gate', strpos($miniappSrc, '$tokencheck = preg_match') !== false && strpos($miniappSrc, '$tokencheck = preg_match') < strpos($miniappSrc, '$isPublicRequest'));
check('guest panel visibility hides hide_user panels', strpos($miniappSrc, 'mini_panel_visible') !== false && strpos($miniappSrc, "'miniapp_public_ip'") !== false);
check('catalog handlers no longer re-select by token', substr_count($miniappSrc, 'select("user", "*", "token", $tokencheck') === 0);
check('feature_status exposes browser_login_enabled', strpos($miniappSrc, "'browser_login_enabled'") !== false);
check('public path sends short guest cache header only on the public path', strpos($miniappSrc, "Cache-Control: public, max-age=30") !== false);

$miniappMatrixPdo = $widgetMatrixPdo; // reuse the connection if available
if ($miniappMatrixPdo && ($botTokenTest ?? '') !== '' && ($testDomainHost ?? '') !== '') {
    // Serve both /api/widget_verify and /api/miniapp through php -S and run
    // the 7x200 / 30x403 (toggle on) and 37x403 (toggle off) allow-list
    // matrix, the credential-key absence assertions, and the blocked-user 402.
    $publicActions = ['countries', 'categories', 'time_ranges', 'services', 'custom_price', 'feature_status', 'terms'];
    $authedActions = ['invoices', 'service', 'user_info', 'purchase', 'renew', 'extra_options', 'extra_purchase', 'service_toggle', 'edit_note', 'report_issue', 'delete_expired', 'change_link', 'ticket_status', 'channel_check', 'terms_accept', 'usertest', 'wallet_topup', 'order_status', 'order_history', 'payment_history', 'agent_overview', 'agent_stats', 'agent_deposits', 'agent_customers', 'agent_customer', 'agent_naming_get', 'agent_naming_set', 'agent_prices_get', 'agent_prices_set', 'logout'];

    $routerDir2 = sys_get_temp_dir() . '/mirza_miniapp_router_' . getmypid();
    @mkdir($routerDir2);
    $routerFile2 = $routerDir2 . '/router.php';
    file_put_contents($routerFile2, '<?php' . "\n" . '$uri = parse_url($_SERVER[\'REQUEST_URI\'], PHP_URL_PATH);' . "\n" . 'if ($uri === \'/api/widget_verify\') { require ' . var_export($root . '/api/widget_verify.php', true) . '; return true; }' . "\n" . 'if ($uri === \'/api/miniapp\') { require ' . var_export($root . '/api/miniapp.php', true) . '; return true; }' . "\n" . 'http_response_code(404);' . "\n");
    $port2 = 19000 + random_int(0, 999);
    // stdout -> /dev/null (the access log is what deadlocks an undrained
    // pipe); stderr -> a file, read after termination for the notice check.
    $serverErrFile = $routerDir2 . '/server_stderr.log';
    $server2 = proc_open(
        ['php', '-S', '127.0.0.1:' . $port2, '-t', $routerDir2, $routerFile2],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', $serverErrFile, 'w']],
        $pipes2,
        $routerDir2,
    );
    if ($server2 === false) {
        echo "[SKIP] allow-list matrix (could not start php -S)\n";
    } else {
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
        $callMiniapp = static function (string $action, string $token) use ($mhttp, $port2) {
            $headers = [];
            if ($token !== '') {
                $headers[] = ['Authorization', 'Bearer ' . $token];
            }
            return $mhttp('GET', 'http://127.0.0.1:' . $port2 . '/api/miniapp?actions=' . rawurlencode($action), $headers);
        };
        // Wait for the server.
        $booted = false;
        for ($i = 0; $i < 50; $i++) {
            $probe = $callMiniapp('countries', '');
            if ($probe['status'] !== 0) {
                $booted = true;
                break;
            }
            usleep(200000);
        }
        if (!$booted || strpos($callMiniapp('countries', '')['body'], 'database connection failed') !== false) {
            echo "[SKIP] allow-list matrix (server could not boot against the database)\n";
        } else {
            $savedToggle2 = (string) ($miniappMatrixPdo->query("SELECT browser_login_enabled FROM setting LIMIT 1")->fetchColumn() ?: '0');

            // Toggle ON: 7 public -> 200, 30 authed -> 403, no credential keys.
            $miniappMatrixPdo->exec("UPDATE setting SET browser_login_enabled = '1'");
            $publicOk = true;
            $leaked = '';
            foreach ($publicActions as $a) {
                $r = $callMiniapp($a, '');
                if ($r['status'] !== 200) {
                    $publicOk = false;
                }
                if (strpos($r['body'], 'url_panel') !== false || strpos($r['body'], 'password_panel') !== false) {
                    $leaked .= " $a:" . (strpos($r['body'], 'url_panel') !== false ? 'url_panel' : 'password_panel');
                }
            }
            check('allow-list matrix: toggle on, all 7 public actions -> 200', $publicOk);
            check('allow-list matrix: no panel credential keys in any guest response', $leaked === '');
            $authedOk = true;
            foreach ($authedActions as $a) {
                if ($callMiniapp($a, '')['status'] !== 403) {
                    $authedOk = false;
                }
            }
            check('allow-list matrix: toggle on, all 30 authed actions -> 403', $authedOk);
            $fs = $callMiniapp('feature_status', '')['json']['obj'] ?? null;
            check('allow-list matrix: guest feature_status flags', is_array($fs) && ($fs['terms_accepted'] ?? null) === false && ($fs['test_account_available'] ?? null) === false && ($fs['browser_login_enabled'] ?? null) === true && !empty($fs['bot_username']));
            $svc = $callMiniapp('services', '');
            // An empty id_panel legitimately answers a business-level "panel
            // not found" envelope (HTTP 200, status:false). The point of this
            // check is that the guest path is well-formed and crash-free
            // (no 500, no unencoded PHP notices).
            check('allow-list matrix: guest services response is well-formed',
                $svc['status'] === 200 && is_array($svc['json'])
                && strpos($svc['body'], '<b>Warning') === false && strpos($svc['body'], 'PHP Notice') === false);

            // Blocked user -> miniapp 402 (token issuance parity, Task 4).
            // Create the row through the widget endpoint (all bot defaults),
            // then block it: issuance has no block check by design.
            // NOTE: this POST must target the allow-list matrix server
            // ($port2), which serves /api/widget_verify — the widget-matrix
            // server ($port) was already terminated when its section ended.
            $postWidget2 = static function (array $payload, string $origin) use ($mhttp, $port2) {
                $headers = [['Content-Type', 'application/json']];
                if ($origin !== '') {
                    $headers[] = ['Origin', $origin];
                }
                return $mhttp('POST', 'http://127.0.0.1:' . $port2 . '/api/widget_verify', $headers, json_encode($payload));
            };
            $blockedFields = ['id' => '990000002', 'username' => 'blocked_smoke', 'first_name' => 'Blocked', 'auth_date' => time() + 20];
            $blockedFields['hash'] = $widgetSign($blockedFields, $botTokenTest);
            $widgetMatrixPdo->exec("DELETE FROM widget_replay WHERE hash = '" . hash('sha256', $blockedFields['hash']) . "'");
            $rbw = $postWidget2($blockedFields, 'https://' . $expectedHost);
            $blockedToken = $rbw['json']['token'] ?? '';
            $widgetMatrixPdo->exec("UPDATE user SET User_Status = 'block' WHERE id = '990000002'");
            $rb = $callMiniapp('countries', $blockedToken);
            check('allow-list matrix: blocked user -> 402', $rb['status'] === 402);

            // Toggle OFF: all 37 token-less -> 403.
            $miniappMatrixPdo->exec("UPDATE setting SET browser_login_enabled = '0'");
            $offOk = true;
            foreach (array_merge($publicActions, $authedActions) as $a) {
                if ($callMiniapp($a, '')['status'] !== 403) {
                    $offOk = false;
                }
            }
            check('allow-list matrix: toggle off, all 37 actions -> 403', $offOk);

            // No PHP notices/warnings for the guest path (actor audit).
            // The server's stderr was written to a file (a pipe would risk the
            // same deadlock as stdout), so read it here after all requests.
            $serverLog = (string) @file_get_contents($serverErrFile);
            check('allow-list matrix: no PHP notices/warnings on guest requests', strpos($serverLog, 'PHP Notice') === false && strpos($serverLog, 'PHP Warning') === false);

            // Cleanup
            $miniappMatrixPdo->exec("UPDATE setting SET browser_login_enabled = '" . $savedToggle2 . "'");
            $miniappMatrixPdo->exec("DELETE FROM user WHERE id = '990000002'");
            $miniappMatrixPdo->exec("DELETE FROM widget_replay WHERE hash = '" . hash('sha256', $blockedFields['hash']) . "'");
        }
        proc_terminate($server2);
        proc_close($server2);
        @unlink($routerFile2);
        @rmdir($routerDir2);
    }
}

exit($fail === 0 ? 0 : 1);
