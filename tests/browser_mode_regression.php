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
check('setting schema registers the OIDC client credential columns',
    strpos(src($root . '/db/tables/setting.php'), "['oidc_client_id', '', 'VARCHAR(20) NULL']") !== false
    && strpos(src($root . '/db/tables/setting.php'), "['oidc_client_secret', '', 'VARCHAR(200) NULL']") !== false);
check('widget_replay table file exists with hash PK and expires index',
    strpos(src($root . '/db/tables/widget_replay.php'), 'PRIMARY KEY') !== false
    && strpos(src($root . '/db/tables/widget_replay.php'), 'expires_at') !== false);
$migrationFiles = glob($root . '/db/migrations/*_browser_login_widget_replay.php') ?: [];
$migrationBase = $migrationFiles ? basename($migrationFiles[0]) : '';
check('browser migration exists with a number above 022 (never reuses panel_migrate)',
    $migrationFiles !== [] && (int) substr($migrationBase, 0, 3) > 22);
$oidcMigration = src($root . '/db/migrations/025_browser_login_oidc.php');
check('migration 025 adds oidc_client_id / oidc_client_secret to setting (idempotent guard)',
    strpos($oidcMigration, "information_schema.COLUMNS") !== false
    && strpos($oidcMigration, "'oidc_client_id' => \"VARCHAR(20) NULL\"") !== false
    && strpos($oidcMigration, "'oidc_client_secret' => \"VARCHAR(200) NULL\"") !== false);

// --- Task 2: admin toggle in panel settings ---
$panelSettings = src($root . '/panel/settings.php');
check('admin settings persist browser_login_enabled checkbox',
    strpos($panelSettings, "update(\"setting\", \"browser_login_enabled\"") !== false);
check('admin settings expose browser_login_bot_username field',
    strpos($panelSettings, 'name="browser_login_bot_username"') !== false);
check('admin settings persist the OIDC client credentials (secret keeps the re-display mask)',
    strpos($panelSettings, "update(\"setting\", \"oidc_client_id\"") !== false
    && strpos($panelSettings, "update(\"setting\", \"oidc_client_secret\"") !== false
    && strpos($panelSettings, '••••••') !== false);

// --- Task 3: OIDC JWT verifier + shared token helper ---
//
// The helpers live in api/login_widget.php, a pure no-require file (deviation,
// recorded: api/utils.php requires config.php, which dies without a live DB,
// so the vector tests run in a bare CLI environment). api/utils.php loads
// it, so endpoint callers get the same global functions.
require_once $root . '/api/login_widget.php';
check('api/utils.php wires the widget helpers',
    strpos(src($root . '/api/utils.php'), 'login_widget.php') !== false);

// Self-signed RSA keypair as the test "Telegram" issuer. The JWKS seam is
// the endpoint's 1h file cache: the matrix seeds storage/cache/
// telegram_oidc_jwks.json with this public key, so the real JWKS URL is
// never hit from the harness (portable: no network, no composer deps).
$oidcAud = '998877665';
$oidcJwks = [];
$oidcPrivPem = '';
$oidcKey = @openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
if ($oidcKey === false) {
    echo "[SKIP] OIDC JWT vectors (openssl extension unavailable)\n";
} else {
    $oidcKeyDetails = openssl_pkey_get_details($oidcKey);
    openssl_pkey_export($oidcKey, $oidcPrivPem);
    $oidcJwks = ['keys' => [[
        'kty' => 'RSA',
        'use' => 'sig',
        'alg' => 'RS256',
        'kid' => 'mirza-test-1',
        'n' => oidc_b64url_encode((string) $oidcKeyDetails['rsa']['n']),
        'e' => oidc_b64url_encode((string) $oidcKeyDetails['rsa']['e']),
    ]]];

    $oidcJwt = static function (array $claims, array $header = [], string $privPem = ''): string {
        $header = array_merge(['alg' => 'RS256', 'typ' => 'JWT'], $header);
        $h = oidc_b64url_encode((string) json_encode($header));
        $p = oidc_b64url_encode((string) json_encode($claims));
        openssl_sign("$h.$p", $sig, $privPem, OPENSSL_ALGO_SHA256);
        return "$h.$p." . oidc_b64url_encode($sig);
    };
    $oidcErr = static function (string $jwt, string $aud, array $jwks, int $now): string {
        try {
            verify_telegram_oidc_id_token($jwt, $aud, $jwks, $now);
            return '';
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        } catch (Throwable $e) {
            return 'unexpected:' . get_class($e); // not a clean rejection
        }
    };

    $oidcNow = time();
    $oidcGoodClaims = [
        'iss' => 'https://oauth.telegram.org',
        'aud' => $oidcAud,
        'iat' => $oidcNow,
        'exp' => $oidcNow + 600,
        'user' => ['id' => 990000001, 'username' => 'oidc_smoke', 'first_name' => 'Oidc'],
    ];
    $jwt = $oidcJwt($oidcGoodClaims, ['kid' => 'mirza-test-1'], $oidcPrivPem);
    $verified = verify_telegram_oidc_id_token($jwt, $oidcAud, $oidcJwks, $oidcNow + 300);
    check('OIDC vector: valid token verifies (RS256 signature + claims)',
        $verified['id'] === '990000001' && $verified['username'] === 'oidc_smoke');

    // The real Telegram id_token carries the user claims flat (`id`,
    // `preferred_username`), not nested under `user`: both shapes must
    // resolve the same upsert values.
    $jwtFlat = $oidcJwt([
        'iss' => 'https://oauth.telegram.org',
        'aud' => $oidcAud,
        'iat' => $oidcNow,
        'exp' => $oidcNow + 600,
        'id' => 990000003,
        'preferred_username' => 'flat_smoke',
    ], ['kid' => 'mirza-test-1'], $oidcPrivPem);
    $verifiedFlat = verify_telegram_oidc_id_token($jwtFlat, $oidcAud, $oidcJwks, $oidcNow + 300);
    check('OIDC vector: flat token claims resolve id + preferred_username',
        $verifiedFlat['id'] === '990000003' && $verifiedFlat['username'] === 'flat_smoke');

    // Numeric-string aud: the client id is numeric, and the aud claim may
    // arrive as an int or an array.
    $jwtIntAud = $oidcJwt(array_merge($oidcGoodClaims, ['aud' => 998877665]), ['kid' => 'mirza-test-1'], $oidcPrivPem);
    check('OIDC vector: numeric aud matches by int-cast',
        $oidcErr($jwtIntAud, $oidcAud, $oidcJwks, $oidcNow) === '');
    $jwtAudArray = $oidcJwt(array_merge($oidcGoodClaims, ['aud' => ['other', $oidcAud]]), ['kid' => 'mirza-test-1'], $oidcPrivPem);
    check('OIDC vector: aud array containing the client id matches',
        $oidcErr($jwtAudArray, $oidcAud, $oidcJwks, $oidcNow) === '');

    check('OIDC vector: wrong aud rejected',
        $oidcErr($oidcJwt(array_merge($oidcGoodClaims, ['aud' => '12345']), ['kid' => 'mirza-test-1'], $oidcPrivPem), $oidcAud, $oidcJwks, $oidcNow) === 'audience invalid');
    check('OIDC vector: expired token rejected (exp <= now-60)',
        $oidcErr($oidcJwt(array_merge($oidcGoodClaims, ['exp' => $oidcNow - 61]), ['kid' => 'mirza-test-1'], $oidcPrivPem), $oidcAud, $oidcJwks, $oidcNow) === 'token expired');
    check('OIDC vector: token at the exp boundary (now-59) is still accepted',
        $oidcErr($oidcJwt(array_merge($oidcGoodClaims, ['exp' => $oidcNow - 59]), ['kid' => 'mirza-test-1'], $oidcPrivPem), $oidcAud, $oidcJwks, $oidcNow) === '');
    check('OIDC vector: future iat (> now+60) rejected',
        $oidcErr($oidcJwt(array_merge($oidcGoodClaims, ['iat' => $oidcNow + 61]), ['kid' => 'mirza-test-1'], $oidcPrivPem), $oidcAud, $oidcJwks, $oidcNow) === 'token from the future');
    check('OIDC vector: ES256 header rejected with the RS256 pin',
        $oidcErr($oidcJwt($oidcGoodClaims, ['alg' => 'ES256', 'kid' => 'mirza-test-1'], $oidcPrivPem), $oidcAud, $oidcJwks, $oidcNow) === 'set RS256');
    check('OIDC vector: alg "none" rejected with the RS256 pin',
        $oidcErr($oidcJwt($oidcGoodClaims, ['alg' => 'none', 'kid' => 'mirza-test-1'], $oidcPrivPem), $oidcAud, $oidcJwks, $oidcNow) === 'set RS256');
    check('OIDC vector: wrong issuer rejected',
        $oidcErr($oidcJwt(array_merge($oidcGoodClaims, ['iss' => 'https://evil.example']), ['kid' => 'mirza-test-1'], $oidcPrivPem), $oidcAud, $oidcJwks, $oidcNow) === 'issuer invalid');
    check('OIDC vector: tampered payload breaks the signature',
        $oidcErr(
            $oidcJwt(array_merge($oidcGoodClaims, ['user' => ['id' => 42]]), ['kid' => 'mirza-test-1'], $oidcPrivPem),
            '42', $oidcJwks, $oidcNow
        ) !== '');
    check('OIDC vector: unknown kid has no JWKS key',
        $oidcErr($oidcJwt($oidcGoodClaims, ['kid' => 'other-key'], $oidcPrivPem), $oidcAud, $oidcJwks, $oidcNow) === 'jwks key missing');
    check('OIDC vector: malformed token rejected',
        $oidcErr('not.a.jwt', $oidcAud, $oidcJwks, $oidcNow) === 'JWT malformed');
    check('OIDC vector: missing user id rejected',
        $oidcErr($oidcJwt(array_merge($oidcGoodClaims, ['user' => ['username' => 'no-id']]), ['kid' => 'mirza-test-1'], $oidcPrivPem), $oidcAud, $oidcJwks, $oidcNow) === 'user id missing');
}
check('verify.php issues tokens via shared helper', strpos(src($root . '/api/verify.php'), 'issue_miniapp_token(') !== false);

// --- Task 4: POST /api/widget_verify endpoint (OIDC id_token) ---
$endpoint = src($root . '/api/widget_verify.php');
check('widget endpoint gates on browser_login_enabled before anything', strpos($endpoint, 'browser_login_enabled') !== false);
check('widget endpoint requires a non-empty oidc_client_id (feature off)',
    strpos($endpoint, "oidc_client_id") !== false && strpos($endpoint, "'feature off'") !== false);
check('widget endpoint enforces Origin/Referer host', strpos($endpoint, '$domainhosts') !== false);
check('widget endpoint verifies the id_token via the shared OIDC verifier', strpos($endpoint, 'verify_telegram_oidc_id_token(') !== false);
check('widget endpoint loads the JWKS through the 1h file cache', strpos($endpoint, 'load_telegram_oidc_jwks(') !== false);
check('widget endpoint answers JWKS fetch failure with 503 jwks_unavailable', strpos($endpoint, "'jwks_unavailable'") !== false);
check('widget endpoint retires the legacy HMAC payload', strpos($endpoint, "'legacy widget retired'") !== false);
check('widget endpoint no longer calls the legacy HMAC validator', strpos($endpoint, 'validate_telegram_login_widget(') === false);
check('widget endpoint is POST-only', strpos($endpoint, 'REQUEST_METHOD') !== false);
check('widget endpoint rate-limits by ip before the token check', strpos($endpoint, "'widget_verify_ip'") !== false);
check('widget endpoint rate-limits by telegram id', strpos($endpoint, "'widget_verify_id'") !== false);
check('widget endpoint creates first-login user with bot defaults', strpos($endpoint, 'INSERT IGNORE INTO user') !== false);
check('widget endpoint order: feature gate before origin check',
    strpos($endpoint, 'browser_login_enabled') !== false && strpos($endpoint, 'HTTP_ORIGIN') !== false
    && strpos($endpoint, 'browser_login_enabled') < strpos($endpoint, 'HTTP_ORIGIN'));
check('widget endpoint order: ip rate limit before the JWKS load',
    strpos($endpoint, "'widget_verify_ip'") < strpos($endpoint, 'load_telegram_oidc_jwks('));
check('widget endpoint order: JWKS load before signature check',
    strpos($endpoint, 'load_telegram_oidc_jwks(') < strpos($endpoint, 'verify_telegram_oidc_id_token('));
check('widget endpoint order: verification before token issuance',
    strpos($endpoint, 'verify_telegram_oidc_id_token(') < strpos($endpoint, 'issue_miniapp_token('));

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

if ($widgetMatrixPdo && $oidcPrivPem !== '') {
    // Serve the endpoint through php -S (the tester host's config.php must
    // be installed; a broken install skips the matrix instead of failing
    // it). The JWKS fetch is short-circuited by seeding the endpoint's
    // 1h file cache with the test public key, so the matrix is portable
    // (no network, no bot token, no composer deps).
    $cfgSrc = src($root . '/config.php');
    $testDomainHost = (string) (preg_match("/\\\$domainhosts\s*=\s*'([^']*)'/", $cfgSrc, $m) ? $m[1] : '');
    $expectedHost = parse_url('//' . $testDomainHost, PHP_URL_HOST) ?: $testDomainHost;
    if ($testDomainHost === '') {
        echo "[SKIP] widget endpoint functional matrix (config.php is not installed)\n";
    } else {
        // The matrix DB may predate migration 025: add the OIDC columns
        // guarded (idempotent), like the migration itself.
        foreach (['oidc_client_id' => 'VARCHAR(20) NULL', 'oidc_client_secret' => 'VARCHAR(200) NULL'] as $oidcCol => $oidcColType) {
            $colExists = $widgetMatrixPdo->query(
                "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'setting' AND COLUMN_NAME = '$oidcCol'"
            )->fetch();
            if (!$colExists) {
                $widgetMatrixPdo->exec("ALTER TABLE `setting` ADD COLUMN `$oidcCol` $oidcColType");
            }
        }

        // Seed the JWKS file cache with the test key. A shutdown safety net
        // restores/deletes the previous file so a test key never lingers in
        // the real cache (an early [SKIP] path would skip the manual cleanup).
        $oidcJwksCacheDir = $root . '/storage/cache';
        @mkdir($oidcJwksCacheDir, 0775, true);
        $oidcJwksCacheFile = $oidcJwksCacheDir . '/telegram_oidc_jwks.json';
        $prevJwksCache = @file_get_contents($oidcJwksCacheFile);
        $jwksCacheOwned = false;
        $restoreJwksCache = static function () use ($oidcJwksCacheFile, $prevJwksCache, &$jwksCacheOwned) {
            if (!$jwksCacheOwned) {
                return;
            }
            $jwksCacheOwned = false;
            if ($prevJwksCache === false) {
                @unlink($oidcJwksCacheFile);
            } else {
                @file_put_contents($oidcJwksCacheFile, $prevJwksCache);
            }
        };
        register_shutdown_function(function () use ($restoreJwksCache) {
            $restoreJwksCache();
        });
        file_put_contents($oidcJwksCacheFile, json_encode(['fetched_at' => time(), 'keys' => $oidcJwks['keys']]));
        $jwksCacheOwned = true;

        $makeIdToken = static function (string $userId, string $aud, int $iatOffset, int $expOffset, string $iss, array $headerExtra = []): string {
            global $oidcJwt, $oidcPrivPem;
            $claims = [
                'iss' => $iss,
                'aud' => $aud,
                'iat' => time() + $iatOffset,
                'exp' => time() + $expOffset,
                'user' => ['id' => (int) $userId, 'username' => 'oidc_smoke', 'first_name' => 'Oidc'],
            ];

            return $oidcJwt($claims, ['kid' => 'mirza-test-1'] + $headerExtra, $oidcPrivPem);
        };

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
            // A malformed id_token boots the full path (400, no DB write
            // before the JWKS check — the DB is still probed by the
            // setting select, so "database connection failed" still surfaces).
            $warmup = ['status' => 0, 'body' => ''];
            for ($attempt = 0; $attempt < 25; $attempt++) {
                $warmup = $postWidget(['id_token' => 'a.b.c'], 'https://' . $expectedHost);
                if ($warmup['status'] !== 0) {
                    break;
                }
                usleep(200000);
            }
            if (strpos($warmup['body'], 'database connection failed') !== false || $warmup['status'] === 0) {
                echo "[SKIP] widget endpoint functional matrix (server could not reach the database)\n";
            } else {
                $savedToggle = (string) ($widgetMatrixPdo->query("SELECT browser_login_enabled FROM setting LIMIT 1")->fetchColumn() ?: '0');
                $savedOidcId = (string) ($widgetMatrixPdo->query("SELECT oidc_client_id FROM setting LIMIT 1")->fetchColumn() ?: '');
                $widgetMatrixPdo->exec("DELETE FROM user WHERE id = '990000001'");
                $widgetMatrixPdo->exec("DELETE FROM rate_limits WHERE (bucket = 'widget_verify_id' AND identifier LIKE 'id:990000001%') OR (bucket = 'widget_verify_ip' AND identifier LIKE 'ip:127.0.0.1%')");

                $setToggle = static function (string $on) use ($widgetMatrixPdo) {
                    $widgetMatrixPdo->exec("UPDATE setting SET browser_login_enabled = '" . ($on === '1' ? '1' : '0') . "'");
                };
                $setOidcId = static function (string $id) use ($widgetMatrixPdo) {
                    $widgetMatrixPdo->exec("UPDATE setting SET oidc_client_id = '" . $id . "'");
                };
                $goodToken = $makeIdToken('990000001', $oidcAud, 0, 600, 'https://oauth.telegram.org');

                // A: kill-switch off -> 403 (feature off)
                $setToggle('0');
                $r = $postWidget(['id_token' => $goodToken], 'https://' . $expectedHost);
                check('widget matrix: toggle off -> 403, no token',
                    $r['status'] === 403 && ($r['json']['msg'] ?? '') === 'feature off' && empty($r['json']['token']));

                // B: enabled but the OIDC client id is empty -> 403 (feature off)
                $setToggle('1');
                $setOidcId('');
                $r = $postWidget(['id_token' => $goodToken], 'https://' . $expectedHost);
                check('widget matrix: enabled without oidc_client_id -> 403, no token',
                    $r['status'] === 403 && ($r['json']['msg'] ?? '') === 'feature off' && empty($r['json']['token']));
                $setOidcId($oidcAud);

                // C: wrong Origin host -> 403
                $r = $postWidget(['id_token' => $goodToken], 'https://evil.example');
                check('widget matrix: wrong Origin host -> 403', $r['status'] === 403 && empty($r['json']['token']));

                // D: no Origin and no Referer -> 403
                $r = $postWidget(['id_token' => $goodToken], '');
                check('widget matrix: absent Origin/Referer -> 403', $r['status'] === 403);

                // E: GET -> 405
                $r = $widgetHttp('GET', 'http://127.0.0.1:' . $port . '/api/widget_verify', [['Origin', 'https://' . $expectedHost]], '');
                check('widget matrix: GET -> 405', $r['status'] === 405);

                // F: legacy HMAC payload -> 400, retired on purpose
                $r = $postWidget(['id' => '990000001', 'auth_date' => time(), 'hash' => str_repeat('0', 64)], 'https://' . $expectedHost);
                check('widget matrix: legacy HMAC payload -> 400 legacy widget retired',
                    $r['status'] === 400 && ($r['json']['msg'] ?? '') === 'legacy widget retired' && empty($r['json']['token']));

                // G: valid id_token + same origin -> 200 + token + user_id + row defaults
                $r = $postWidget(['id_token' => $goodToken], 'https://' . $expectedHost);
                $tokenG = $r['json']['token'] ?? '';
                check('widget matrix: valid id_token -> 200 with token and user_id',
                    $r['status'] === 200 && ($r['json']['status'] ?? false) === true
                    && is_string($tokenG) && strlen($tokenG) === 40 && ($r['json']['user_id'] ?? '') === '990000001');
                $row = $widgetMatrixPdo->query("SELECT agent, Balance, User_Status, step, number, username, register FROM user WHERE id = '990000001'")->fetch(PDO::FETCH_ASSOC);
                check('widget matrix: first-login row carries bot defaults (username from the id_token claims)',
                    is_array($row) && $row['agent'] === 'f' && (string) $row['Balance'] === '0' && $row['User_Status'] === 'Active'
                    && $row['step'] === 'none' && $row['number'] === 'none' && (string) $row['username'] === 'oidc_smoke' && (int) $row['register'] > 0);

                // H: re-posting the same id_token reuses the unexpired bearer
                // (JWT path has no single-use store; the rotation reuses).
                $r = $postWidget(['id_token' => $goodToken], 'https://' . $expectedHost);
                check('widget matrix: same id_token re-post reuses the unexpired token',
                    $r['status'] === 200 && ($r['json']['token'] ?? '') === $tokenG);

                // I: wrong aud -> 400
                $r = $postWidget(['id_token' => $makeIdToken('990000001', '12345', 0, 600, 'https://oauth.telegram.org')], 'https://' . $expectedHost);
                check('widget matrix: wrong aud -> 400', $r['status'] === 400 && ($r['json']['msg'] ?? '') === 'audience invalid');

                // J: expired token -> 400
                $r = $postWidget(['id_token' => $makeIdToken('990000001', $oidcAud, -700, -600, 'https://oauth.telegram.org')], 'https://' . $expectedHost);
                check('widget matrix: expired token -> 400', $r['status'] === 400 && ($r['json']['msg'] ?? '') === 'token expired');

                // K: non-RS256 alg header -> 400 (RS256 pin)
                $r = $postWidget(['id_token' => $makeIdToken('990000001', $oidcAud, 0, 600, 'https://oauth.telegram.org', ['alg' => 'ES256'])], 'https://' . $expectedHost);
                check('widget matrix: bad alg -> 400 set RS256', $r['status'] === 400 && ($r['json']['msg'] ?? '') === 'set RS256');

                // L: wrong issuer -> 400
                $r = $postWidget(['id_token' => $makeIdToken('990000001', $oidcAud, 0, 600, 'https://evil.example')], 'https://' . $expectedHost);
                check('widget matrix: wrong iss -> 400', $r['status'] === 400 && ($r['json']['msg'] ?? '') === 'issuer invalid');

                // M: blocked user still gets a token here (402 comes from miniapp per-request)
                $widgetMatrixPdo->exec("UPDATE user SET User_Status = 'block' WHERE id = '990000001'");
                $tokenM = $makeIdToken('990000001', $oidcAud, 0, 600, 'https://oauth.telegram.org');
                $r = $postWidget(['id_token' => $tokenM], 'https://' . $expectedHost);
                check('widget matrix: blocked user -> 200 token issued (parity: block check is per-request in miniapp)',
                    $r['status'] === 200 && ($r['json']['token'] ?? '') === $tokenG);

                // Cleanup
                $widgetMatrixPdo->exec("UPDATE setting SET browser_login_enabled = '" . $savedToggle . "'");
                $widgetMatrixPdo->exec("UPDATE setting SET oidc_client_id = '" . $savedOidcId . "'");
                $widgetMatrixPdo->exec("DELETE FROM user WHERE id = '990000001'");
                $restoreJwksCache();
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
check('feature_status exposes the OIDC client id when enabled', strpos($miniappSrc, "'browser_oidc_client_id'") !== false);
check('public path sends short guest cache header only on the public path', strpos($miniappSrc, "Cache-Control: public, max-age=30") !== false);

$miniappMatrixPdo = $widgetMatrixPdo; // reuse the connection if available
if ($miniappMatrixPdo && ($testDomainHost ?? '') !== '' && $oidcPrivPem !== '') {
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
            // The feature_status assertion and the blocked-user POST need the
            // OIDC state Task 4's cleanup restored: re-seed both.
            $savedOidcId2 = (string) ($miniappMatrixPdo->query("SELECT oidc_client_id FROM setting LIMIT 1")->fetchColumn() ?: '');
            $miniappMatrixPdo->exec("UPDATE setting SET oidc_client_id = '" . $oidcAud . "'");
            $prevJwksCache2 = @file_get_contents($oidcJwksCacheFile);
            $jwksCacheOwned = false; // Task 4's restore already ran; re-own it.
            file_put_contents($oidcJwksCacheFile, json_encode(['fetched_at' => time(), 'keys' => $oidcJwks['keys']]));
            $jwksCacheOwned = true;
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
            check('allow-list matrix: guest feature_status flags', is_array($fs) && ($fs['terms_accepted'] ?? null) === false && ($fs['test_account_available'] ?? null) === false && ($fs['browser_login_enabled'] ?? null) === true && !empty($fs['bot_username']) && ($fs['browser_oidc_client_id'] ?? '') === $oidcAud);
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
            $miniappMatrixPdo->exec("DELETE FROM user WHERE id = '990000002'");
            $miniappMatrixPdo->exec("DELETE FROM rate_limits WHERE (bucket = 'widget_verify_id' AND identifier LIKE 'id:990000002%') OR (bucket = 'widget_verify_ip' AND identifier LIKE 'ip:127.0.0.1%')");
            $blockedIdToken = $makeIdToken('990000002', $oidcAud, 0, 600, 'https://oauth.telegram.org');
            $rbw = $postWidget2(['id_token' => $blockedIdToken], 'https://' . $expectedHost);
            $blockedToken = $rbw['json']['token'] ?? '';
            $miniappMatrixPdo->exec("UPDATE user SET User_Status = 'block' WHERE id = '990000002'");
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
            $miniappMatrixPdo->exec("UPDATE setting SET oidc_client_id = '" . $savedOidcId2 . "'");
            $miniappMatrixPdo->exec("DELETE FROM user WHERE id = '990000002'");
            // Restore the JWKS cache this phase re-seeded (never leave the
            // test key in the real cache).
            if ($prevJwksCache2 === false) {
                @unlink($oidcJwksCacheFile);
            } else {
                @file_put_contents($oidcJwksCacheFile, $prevJwksCache2);
            }
            $jwksCacheOwned = false;
        }
        proc_terminate($server2);
        proc_close($server2);
        @unlink($routerFile2);
        @rmdir($routerDir2);
    }
}

exit($fail === 0 ? 0 : 1);
