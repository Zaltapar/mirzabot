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
check('widget endpoint creates first-login user with bot defaults via the shared upsert helper',
    strpos($endpoint, 'INSERT IGNORE INTO user') === false && strpos($endpoint, 'oidc_upsert_and_issue($pdo, $setting, $claims)') !== false
    && strpos(src($root . '/api/login_widget.php'), 'INSERT IGNORE INTO user') !== false);
check('widget endpoint order: feature gate before origin check',
    strpos($endpoint, 'browser_login_enabled') !== false && strpos($endpoint, 'HTTP_ORIGIN') !== false
    && strpos($endpoint, 'browser_login_enabled') < strpos($endpoint, 'HTTP_ORIGIN'));
check('widget endpoint order: ip rate limit before the JWKS load',
    strpos($endpoint, "'widget_verify_ip'") < strpos($endpoint, 'load_telegram_oidc_jwks('));
check('widget endpoint order: JWKS load before signature check',
    strpos($endpoint, 'load_telegram_oidc_jwks(') < strpos($endpoint, 'verify_telegram_oidc_id_token('));
check('widget endpoint order: verification before token issuance',
    strpos($endpoint, 'verify_telegram_oidc_id_token(') < strpos($endpoint, 'oidc_upsert_and_issue($pdo, $setting, $claims)'));

// I-2: the legacy id_token door keeps a single-use claim whose TTL covers the
// token's remaining lifetime (exp + verifier leeway), so a captured token
// cannot be replayed after the first exchange.
check('widget endpoint claims the id_token once in the replay store (TTL covers exp)',
    strpos($endpoint, 'claim_widget_replay_once($pdo, $idToken, $now, $replayTtl)') !== false
    && strpos($endpoint, "(int) (\$claims['exp'] ?? 0)") !== false);
check('widget endpoint fails closed when the replay store errors',
    strpos($endpoint, '$firstUse = false;') !== false && strpos($endpoint, "'token replayed'") !== false);

// I-3: blocked users are rejected before a bearer is issued.
$loginWidgetSrc = src($root . '/api/login_widget.php');
check('OIDC upsert rejects blocked users before issuance',
    strpos($loginWidgetSrc, "\$userRecord['User_Status'] ?? '') === 'block'") !== false
    && strpos($loginWidgetSrc, "throw new InvalidArgumentException('user blocked')") !== false);
check('widget endpoint maps blocked users to a generic 400',
    strpos($endpoint, "catch (InvalidArgumentException \$e)") !== false
    && strpos($endpoint, "'user blocked'") !== false);

// I-5: the first-login insert re-reads the row so a strict-mode no-op is a
// distinct loud error instead of the generic token-issuance failure (the
// NOT NULL column coverage itself is asserted in Task 6b below).
check('first-login insert re-reads the row and fails loudly when it is missing',
    strpos($loginWidgetSrc, "throw new RuntimeException('Could not create user')") !== false);

// I-4: widget buckets key on the trusted-proxy client IP and fail closed.
$widgetApiFiles = ['widget_verify.php', 'widget_login.php', 'widget_callback.php', 'widget_audit.php'];
$widgetFailClosed = true;
$widgetClientIp = true;
foreach ($widgetApiFiles as $widgetFile) {
    $widgetSrc = src($root . '/api/' . $widgetFile);
    if (strpos($widgetSrc, 'api_client_ip()') === false) {
        $widgetClientIp = false;
    }
    if (preg_match_all('/rate_limit_check\([^\n]*/', $widgetSrc, $limitCalls) > 0) {
        foreach ($limitCalls[0] as $limitCall) {
            if (strpos($limitCall, ', true)') === false) {
                $widgetFailClosed = false;
            }
        }
    }
}
check('widget endpoints key rate limits on the trusted-proxy client IP', $widgetClientIp);
check('widget endpoints fail closed on limiter DB errors', $widgetFailClosed);
check('miniapp/verify IP keys share the trusted-proxy client IP',
    strpos(src($root . '/api/miniapp.php'), "'miniapp_public_ip', 'ip:' . (api_client_ip()") !== false
    && strpos(src($root . '/api/verify.php'), "'verify_ip', 'ip:' . (api_client_ip()") !== false);

require_once $root . '/lib/rate_limit.php';
check('api_ip_in_cidr matches ipv4 inside/outside a network',
    api_ip_in_cidr('192.0.2.5', '192.0.2.0/24') && !api_ip_in_cidr('192.0.3.5', '192.0.2.0/24'));
check('api_ip_in_cidr matches ipv6 inside/outside a network',
    api_ip_in_cidr('2001:db8::1', '2001:db8::/32') && !api_ip_in_cidr('2001:db9::1', '2001:db8::/32'));
check('api_ip_in_cidr treats ::ffff:ipv4 as plain ipv4',
    api_ip_in_cidr('::ffff:192.0.2.5', '192.0.2.0/24'));
check('api_ip_in_cidr rejects malformed entries',
    !api_ip_in_cidr('192.0.2.5', 'nonsense') && !api_ip_in_cidr('192.0.2.5', '192.0.2.0/99'));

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
    // Isolate from earlier runs: the endpoint's per-IP/per-id buckets are
    // fixed windows in rate_limits, so a re-run within 300s would inherit
    // the previous run's hit counts and flake on 429s mid-matrix.
    try {
        $widgetMatrixPdo->exec("DELETE FROM rate_limits WHERE bucket LIKE 'widget%'");
    } catch (Throwable $e) {
        // rate_limits may not exist on a very old matrix DB; the matrix
        // itself tolerates that (the limiter fails open there).
    }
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
                // Unique per mint: iat/exp have 1-second granularity, so two
                // tokens with identical claims minted in the same second
                // would be byte-identical - and the single-use replay store
                // would reject the second one as a replay.
                'jti' => bin2hex(random_bytes(8)),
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

                // H: re-posting the same id_token is rejected - the token was
                // already claimed by the single-use replay store (TTL sized
                // to the token's exp), so a captured token cannot be reused.
                $r = $postWidget(['id_token' => $goodToken], 'https://' . $expectedHost);
                check('widget matrix: same id_token re-post -> 400 token replayed',
                    $r['status'] === 400 && ($r['json']['msg'] ?? '') === 'token replayed');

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

                // M: blocked user is rejected at issuance (the identity layer
                // refuses to mint a bearer for a blocked account; miniapp's
                // per-request 402 stays as defense in depth).
                $widgetMatrixPdo->exec("UPDATE user SET User_Status = 'block' WHERE id = '990000001'");
                $tokenM = $makeIdToken('990000001', $oidcAud, 0, 600, 'https://oauth.telegram.org');
                $r = $postWidget(['id_token' => $tokenM], 'https://' . $expectedHost);
                check('widget matrix: blocked user -> 400 user blocked (no bearer issued)',
                    $r['status'] === 400 && ($r['json']['msg'] ?? '') === 'user blocked');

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
    // the 7x200 / 145x403 (toggle on) and 152x403 (toggle off) allow-list
    // matrix, the credential-key absence assertions, and the blocked-user 402.
    // Task 20: $authedActions now partitions the whole dispatch with
    // $publicActions (145 + 7 = 152): Phase 1 admin_* actions plus Phase 2A/2B/2C/2C2/2C3/2D1/2D2/2D3/2D4/2D4b/2D4c/2D5/2E1 admin_* GET reads
    // (including delete_service). The harness drives GET only ($callMiniapp), so for
    // POST mutations this proves only the pre-dispatch guest gate
    // (403 before any handler runs) / not-public status — handler-level
    // method -> 403 not_admin -> 402 is pinned statically in
    // tests/miniapp_regression.php (Task20 sweep), not claimed here.
    $publicActions = ['countries', 'categories', 'time_ranges', 'services', 'custom_price', 'feature_status', 'terms'];
    $authedActions = ['invoices', 'service', 'user_info', 'purchase', 'renew', 'extra_options', 'extra_purchase', 'service_toggle', 'edit_note', 'report_issue', 'delete_expired', 'delete_service', 'change_link', 'ticket_status', 'channel_check', 'terms_accept', 'usertest', 'wallet_topup', 'order_status', 'order_history', 'payment_history', 'agent_overview', 'agent_stats', 'agent_deposits', 'agent_customers', 'agent_customer', 'agent_naming_get', 'agent_naming_set', 'agent_prices_get', 'agent_prices_set', 'admin_stats_overview', 'admin_users_list', 'admin_user_detail', 'admin_user_payments', 'admin_user_balance_log', 'admin_user_balance_adjust', 'admin_balance_manual_credit', 'admin_user_block', 'admin_user_verify', 'admin_user_confirm_phone', 'admin_user_affiliates_remove', 'admin_user_location_limit', 'admin_user_hide_panel', 'admin_user_send_message', 'admin_services_list', 'admin_service_detail', 'admin_service_extend', 'admin_service_disable', 'admin_service_remove', 'admin_service_remove_refund', 'admin_service_hard_delete', 'admin_remove_requests', 'admin_remove_request_decide', 'admin_receipts_list', 'admin_receipt_confirm', 'admin_receipt_reject', 'admin_receipt_override', 'admin_receipt_refund_held', 'admin_products_list', 'admin_product_detail', 'admin_categories_list', 'admin_giftcodes_list', 'admin_giftcodes_detail', 'admin_discounts_list', 'admin_discounts_detail', 'admin_tickets_list', 'admin_ticket_detail', 'admin_settings_get', 'admin_bot_texts_get', 'admin_articles_list', 'admin_article_detail', 'admin_app_buttons_list', 'admin_channels_list', 'admin_accounts_list', 'admin_shop_settings_get', 'admin_deposit_settings_get', 'admin_card_settings_get', 'admin_test_limits_get', 'admin_change_location_limits_get', 'admin_rewards_settings_get', 'admin_smart_rules_list', 'admin_smart_rule_detail', 'admin_departments_list', 'admin_broadcast_meta', 'admin_broadcast_status', 'admin_user_channel_exempt', 'admin_users_mass_balance_meta', 'admin_users_mass_balance', 'admin_receipt_delete', 'admin_import_requests', 'admin_import_decide', 'admin_manual_configs_list', 'admin_manual_config_add', 'admin_manual_config_delete', 'admin_manual_config_update', 'admin_manual_order_meta', 'admin_manual_order_create', 'admin_user_transfer_preview', 'admin_user_transfer', 'admin_panels_list', 'admin_panel_username_method_set', 'admin_export_create', 'admin_cron_status', 'admin_cron_fix', 'admin_cron_times_set', 'admin_panel_credentials_get', 'admin_panel_credentials_set', 'admin_panel_create', 'admin_panel_update', 'admin_panel_delete', 'admin_panel_inbounds_get', 'admin_panel_inbounds_clear', 'admin_panel_detail', 'admin_gateway_credentials_get', 'admin_gateway_credentials_set', 'admin_agent_credentials_get', 'admin_agent_credentials_set', 'admin_keyboard_get', 'admin_keyboard_set', 'admin_panel_migrate_status', 'admin_panel_migrate_single', 'admin_panel_migrate_bulk_dry_run', 'admin_panel_migrate_bulk_run', 'admin_panel_migrate_bulk_retry', 'admin_nodes_list', 'admin_node_detail', 'admin_node_update', 'admin_node_delete', 'admin_node_reconnect', 'admin_advanced_settings_get', 'admin_advanced_settings_set', 'import_options', 'import_submit', 'admin_receipt_media', 'admin_agents_list', 'admin_agent_detail', 'admin_agent_update', 'admin_agent_sale_limits_set', 'admin_agent_role_set', 'admin_agent_requests_list', 'admin_agent_request_decide', 'admin_panel_delete_options', 'admin_panel_backup_delete', 'admin_panel_migrate_live', 'logout'];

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

            // Toggle ON: 7 public -> 200, 145 authed -> 403, no credential keys.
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
            check('allow-list matrix: toggle on, all 145 authed actions -> 403', $authedOk);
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
            // then block it: the token was minted while the account was
            // Active, and miniapp's per-request gate answers 402 afterwards.
            // (Issuance itself now also rejects blocked accounts - covered in
            // the widget matrix above.)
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

            // Toggle OFF: all 152 token-less -> 403.
            $miniappMatrixPdo->exec("UPDATE setting SET browser_login_enabled = '0'");
            $offOk = true;
            foreach (array_merge($publicActions, $authedActions) as $a) {
                if ($callMiniapp($a, '')['status'] !== 403) {
                    $offOk = false;
                }
            }
            check('allow-list matrix: toggle off, all 152 actions -> 403', $offOk);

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

// --- Task 6: redirect (Authorization Code + PKCE) login flow ---
//
// The popup postMessage hand-back is retired: browser-login.tsx now asks
// /api/widget_login {action:'start'} for an auth_url and navigates SAME TAB
// to oauth.telegram.org; the callback lands on /api/widget_callback, which
// exchanges the code server-side, verifies the id_token with the SAME
// RS256 verifier above, stores the issued bearer in a one-time bridge row,
// and redirects to /app/?oidc_bridge=<id>. The SPA exchanges the bridge id
// once ({action:'bridge'}) for {token, user_id}.
//
// The token endpoint is stubbed through the harness's php -S router (same
// portable seam as the JWKS cache): the router serves /oauth/token and
// login_widget.php reads the endpoint from the MIRZA_OIDC_TOKEN_URL env
// var when set (production default: https://oauth.telegram.org/token).
// The tests run against a live MySQL when MIRZA_TEST_PDO_DSN is set —
// docker run the matrix container, e.g.:
//   docker run --rm --network host -v /root/mirzabot:/work -w /work \
//     -e MIRZA_TEST_PDO_DSN='mysql:host=127.0.0.1;port=3306;dbname=mirza_test' \
//     -e MIRZA_TEST_DB_USER=root -e MIRZA_TEST_DB_PASS=<pass> \
//     php:8.2-cli php tests/browser_mode_regression.php

check('redirect flow: migration 028 creates widget_oauth_state + widget_oidc_bridge',
    strpos(src($root . '/db/migrations/028_widget_oauth_state.php'), 'widget_oauth_state') !== false
    && strpos(src($root . '/db/migrations/028_widget_oauth_state.php'), 'widget_oidc_bridge') !== false
    && strpos(src($root . '/db/migrations/028_widget_oauth_state.php'), 'CREATE TABLE IF NOT EXISTS') !== false);
if (function_exists('oidc_pkce_pair') && function_exists('oidc_build_auth_url')) {
    $pkce = oidc_pkce_pair();
    check('redirect flow: PKCE verifier is 43-char base64url (32 random bytes)',
        strlen($pkce['verifier']) === 43 && preg_match('/\A[A-Za-z0-9_-]{43}\z/', $pkce['verifier']) === 1);
    check('redirect flow: PKCE challenge is base64url(sha256(verifier))',
        $pkce['challenge'] === oidc_b64url_encode(hash('sha256', $pkce['verifier'], true)));
    check('redirect flow: PKCE pairs are unique per call',
        oidc_pkce_pair()['verifier'] !== $pkce['verifier']);
    $authUrl = oidc_build_auth_url(7398150212, 'https://bot.zalti.ir/api/widget_callback', ['openid', 'profile', 'telegram:bot_access'], 'state-seed', $pkce['challenge']);
    $authQuery = [];
    parse_str((string) parse_url($authUrl, PHP_URL_QUERY), $authQuery);
    check('redirect flow: auth URL targets https://oauth.telegram.org/auth with exact scope',
        strpos($authUrl, 'https://oauth.telegram.org/auth?') === 0
        && ($authQuery['scope'] ?? '') === 'openid profile telegram:bot_access'
        && !str_contains($authQuery['scope'] ?? '', 'phone'));
    check('redirect flow: auth URL carries code flow + S256 challenge + state + redirect_uri',
        ($authQuery['response_type'] ?? '') === 'code'
        && ($authQuery['code_challenge_method'] ?? '') === 'S256'
        && ($authQuery['code_challenge'] ?? '') === $pkce['challenge']
        && ($authQuery['state'] ?? '') === 'state-seed'
        && ($authQuery['redirect_uri'] ?? '') === 'https://bot.zalti.ir/api/widget_callback'
        && ($authQuery['client_id'] ?? '') === '7398150212');
} else {
    check('redirect flow: PKCE pair + auth URL helpers exist in login_widget.php', false);
}
check('redirect flow: widget_login.php exposes start + bridge actions with kill-switch and origin gate',
    is_file($root . '/api/widget_login.php')
    && strpos(src($root . '/api/widget_login.php'), "action") !== false
    && strpos(src($root . '/api/widget_login.php'), "browser_login_enabled") !== false
    && strpos(src($root . '/api/widget_login.php'), "HTTP_ORIGIN") !== false
    && strpos(src($root . '/api/widget_login.php'), "oidc_build_auth_url") !== false);
check('redirect flow: widget_callback.php exchanges code, verifies id_token, audits failures, redirects with bridge id',
    is_file($root . '/api/widget_callback.php')
    && strpos(src($root . '/api/widget_callback.php'), 'oidc_exchange_code(') !== false
    && strpos(src($root . '/api/widget_callback.php'), 'verify_telegram_oidc_id_token(') !== false
    && strpos(src($root . '/api/widget_callback.php'), 'oauth_state_bad') !== false
    && strpos(src($root . '/api/widget_callback.php'), 'oauth_exchange_failed') !== false
    && strpos(src($root . '/api/widget_callback.php'), 'oauth_verify_failed') !== false
    && strpos(src($root . '/api/widget_callback.php'), 'oidc_bridge') !== false);
check('redirect flow: no popup widget remnants in browser-login.tsx (no widget script include, no popup button class, no message sniffer)',
    strpos(src($root . '/app-src/src/components/layout/browser-login.tsx'), "src = 'https://" . "telegram.org/js/") === false
    && strpos(src($root . '/app-src/src/components/layout/browser-login.tsx'), "className = 'tg" . "-" . "auth" . "-" . "button'") === false
    && strpos(src($root . '/app-src/src/components/layout/browser-login.tsx'), '__zaltiOnTelegramAuth') === false
    && strpos(src($root . '/app-src/src/components/layout/browser-login.tsx'), "addEventListener('message'") === false);
check('redirect flow: browser-login.tsx starts the same-tab redirect via widget_login',
    strpos(src($root . '/app-src/src/components/layout/browser-login.tsx'), "loginStart()") !== false
    && strpos(src($root . '/app-src/src/components/layout/browser-login.tsx'), "window.location.href = authUrl") !== false);
check('redirect flow: oidc_bridge boot exchange + auth=failed surfacing lives in session.tsx',
    strpos(src($root . '/app-src/src/lib/session.tsx'), 'exchangeOidcBridge') !== false
    && strpos(src($root . '/app-src/src/lib/session.tsx'), 'auth_error') !== false);
check('redirect flow: api.ts exposes loginStart/bridgeExchange and drops the popup id_token path',
    strpos(src($root . '/app-src/src/lib/api.ts'), 'export async function loginStart') !== false
    && strpos(src($root . '/app-src/src/lib/api.ts'), 'export async function exchangeOidcBridge') !== false
    && strpos(src($root . '/app-src/src/lib/api.ts'), 'loginWithTelegramWidget') === false);

// --- Task 6b: paranoid-review hardening regressions ---
check('redirect flow: oidc_callback_url is extensionless and feeds BOTH the auth URL and the token exchange',
    strpos(src($root . '/api/login_widget.php'), "'/api/widget_callback'") !== false
    && strpos(src($root . '/api/widget_login.php'), 'oidc_callback_url($domainhosts)') !== false
    && strpos(src($root . '/api/widget_callback.php'), 'oidc_callback_url($domainhosts)') !== false
    && strpos(src($root . '/api/.htaccess'), 'widget_callback') !== false);
check('redirect flow: oidc_callback_url returns the canonical extensionless URL',
    oidc_callback_url('bot.zalti.ir') === 'https://bot.zalti.ir/api/widget_callback');
check('redirect flow: .htaccess never 301s widget_callback (canonical form serves directly)',
    strpos(src($root . '/api/.htaccess'), 'RewriteCond %1 !^(?:.*/)?widget_callback$') !== false
    && strpos(src($root . '/api/.htaccess'), 'RewriteRule ^([^/]+)$ $1.php [L]') !== false);
check('setting secret values are redacted from storage/log.txt (named + *_secret shape rule)',
    strpos(src($root . '/function.php'), "'oidc_client_secret'") !== false
    && strpos(src($root . '/function.php'), "str_ends_with(\$normalisedName, 'secret')") !== false);
$optimizeSrc = src($root . '/cronbot/optimize_order.php');
check('cron optimize_order prunes browser-login diagnostics and ephemeral OIDC stores',
    $optimizeSrc !== ''
    && strpos($optimizeSrc, 'widget_verify_log') !== false
    && strpos($optimizeSrc, 'widget_audit') !== false
    && strpos($optimizeSrc, 'widget_oauth_state') !== false
    && strpos($optimizeSrc, 'widget_oidc_bridge') !== false
    && strpos($optimizeSrc, 'widget_replay') !== false);
$installSrc = src($root . '/install.sh');
check('install.sh secondary update paths are loud on table.php failure',
    strpos($installSrc, 'table_out=$(cd "$(dirname "$CONFIG_PATH")" && php table.php') !== false
    && strpos($installSrc, 'table_out=$(cd "$NEW_BOT_DIR" && php table.php') !== false
    && strpos($installSrc, '[ "$table_rc" -ne 0 ]') !== false
    && strpos($installSrc, 'Database table update failed after import') !== false
    && strpos($installSrc, 'Database table update FAILED') !== false
    && strpos($installSrc, "run_step \"Updating database tables\" \"curl -s 'https://\${DOMAIN_NAME}/table.php' > /dev/null\" || true") === false
    && strpos($installSrc, 'https://${DOMAIN_NAME}/table.php') === false
    && strpos($installSrc, 'https://$URL_PATH/table.php') === false);

// Strict-mode parity: every NOT NULL column WITHOUT a DEFAULT in the user table
// must be supplied by the first-login INSERT in login_widget.php, otherwise
// INSERT IGNORE silently no-ops (or errors) on a strict-mode schema.
$userTableSrc = src($root . '/db/tables/user.php');
preg_match('/create\x27\s*=>\s*<<<SQL(.*?)SQL/s', $userTableSrc, $userCreateMatch);
$userCreateSql = $userCreateMatch[1] ?? '';
$requiredUserCols = [];
foreach (preg_split('/\R/', $userCreateSql) ?: [] as $ddlLine) {
    $ddlLine = trim($ddlLine);
    if ($ddlLine === '' || stripos($ddlLine, 'NOT NULL') === false || stripos($ddlLine, 'DEFAULT') !== false || stripos($ddlLine, 'AUTO_INCREMENT') !== false) {
        continue;
    }
    $colName = strtok($ddlLine, " \t");
    if ($colName !== false && preg_match('/\A[a-z_]+\z/i', $colName)) {
        $requiredUserCols[] = $colName;
    }
}
$firstLoginInsert = between(src($root . '/api/login_widget.php'), 'INSERT IGNORE INTO user (', ') VALUES (');
check('first-login INSERT supplies every NOT NULL-no-default user column (' . count($requiredUserCols) . ' required)',
    count($requiredUserCols) > 0 && $firstLoginInsert !== ''
    && array_diff($requiredUserCols, array_map('trim', explode(',', $firstLoginInsert))) === []);

// api_client_ip(): trusted-proxy XFF resolution (pure; no DB).
require_once $root . '/lib/rate_limit.php';
$savedServer = [$_SERVER['REMOTE_ADDR'] ?? null, $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null];
$savedTrusted = $GLOBALS['TRUSTED_PROXY_IPS'] ?? null;
$GLOBALS['TRUSTED_PROXY_IPS'] = [];
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
unset($_SERVER['HTTP_X_FORWARDED_FOR']);
check('api_client_ip: REMOTE_ADDR when no trusted proxy is configured', api_client_ip() === '203.0.113.9');
$GLOBALS['TRUSTED_PROXY_IPS'] = ['203.0.113.9'];
$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7, 203.0.113.9';
check('api_client_ip: XFF honored from a trusted proxy (right-most untrusted hop)', api_client_ip() === '198.51.100.7');
$_SERVER['REMOTE_ADDR'] = '198.51.100.50';
check('api_client_ip: XFF ignored from an untrusted peer', api_client_ip() === '198.51.100.50');
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$_SERVER['HTTP_X_FORWARDED_FOR'] = 'garbage, 203.0.113.9';
check('api_client_ip: malformed XFF hop never falls through to client-supplied values', api_client_ip() === '203.0.113.9');
$GLOBALS['TRUSTED_PROXY_IPS'] = ['203.0.113.9', '198.51.100.7'];
$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7, 203.0.113.9';
check('api_client_ip: all-trusted chain keeps the left-most hop (no bucket collapse)', api_client_ip() === '198.51.100.7');
$GLOBALS['TRUSTED_PROXY_IPS'] = $savedTrusted;
if ($savedServer[0] === null) { unset($_SERVER['REMOTE_ADDR']); } else { $_SERVER['REMOTE_ADDR'] = $savedServer[0]; }
if ($savedServer[1] === null) { unset($_SERVER['HTTP_X_FORWARDED_FOR']); } else { $_SERVER['HTTP_X_FORWARDED_FOR'] = $savedServer[1]; }

// --- Task 6 (functional): state/bridge stores + callback end-to-end ---
//
// Runs only against a live MySQL (same MIRZA_TEST_PDO_DSN gate as above).
// The token endpoint is stubbed through the harness's own php -S router
// (MIRZA_OIDC_TOKEN_URL seam), the same portable pattern the JWKS cache
// seeding uses for the verify endpoint: no real network, no bot token.
$redirectMatrixPdo = $widgetMatrixPdo;
if ($redirectMatrixPdo && ($testDomainHost ?? '') !== '' && $oidcPrivPem !== '') {
    // Migration 028 tables may not exist on an older matrix DB: create them
    // guarded (identical DDL to the migration), like the 025 column guards.
    $redirectMatrixPdo->exec("CREATE TABLE IF NOT EXISTS `widget_oauth_state` (`state` CHAR(32) NOT NULL, `code_verifier` VARCHAR(128) NOT NULL, `expires_at` INT NOT NULL, PRIMARY KEY (`state`), INDEX idx_widget_oauth_state_expires (expires_at))");
    $redirectMatrixPdo->exec("CREATE TABLE IF NOT EXISTS `widget_oidc_bridge` (`bridge` CHAR(32) NOT NULL, `token` VARCHAR(64) NOT NULL, `user_id` VARCHAR(32) NOT NULL, `expires_at` INT NOT NULL, PRIMARY KEY (`bridge`), INDEX idx_widget_oidc_bridge_expires (expires_at))");
    // The D-step audit assertion reads widget_verify_log (migration 026);
    // create it guarded for matrix DBs that predate the migration.
    $redirectMatrixPdo->exec("CREATE TABLE IF NOT EXISTS `widget_verify_log` (`id` INT AUTO_INCREMENT PRIMARY KEY, `time` DATETIME NOT NULL, `event` VARCHAR(120) NOT NULL, `status` INT NOT NULL, `msg` VARCHAR(255) NOT NULL, `token_prefix` VARCHAR(64) NULL, `ip` VARCHAR(64) NOT NULL, INDEX idx_widget_verify_log_time (time))");

    // Pure store round-trips (function level; also covered end-to-end below).
    $storeNow = time();
    $storeState = bin2hex(random_bytes(16));
    oidc_store_state($redirectMatrixPdo, $storeState, 'test-verifier', $storeNow);
    $consumedVerifier = oidc_consume_state($redirectMatrixPdo, $storeState, $storeNow);
    check('redirect matrix: state store round-trip returns the verifier',
        $consumedVerifier === 'test-verifier');
    check('redirect matrix: consumed state cannot be replayed',
        oidc_consume_state($redirectMatrixPdo, $storeState, $storeNow) === null);
    $expiredState = bin2hex(random_bytes(16));
    oidc_store_state($redirectMatrixPdo, $expiredState, 'expired-verifier', $storeNow - 601);
    check('redirect matrix: expired state is rejected on consume',
        oidc_consume_state($redirectMatrixPdo, $expiredState, $storeNow) === null);
    $storeBridge = bin2hex(random_bytes(16));
    oidc_store_bridge($redirectMatrixPdo, $storeBridge, 'bridge-token-value', '4242', $storeNow);
    $consumedBridge = oidc_consume_bridge($redirectMatrixPdo, $storeBridge, $storeNow);
    check('redirect matrix: bridge store round-trip returns token + user_id',
        is_array($consumedBridge) && $consumedBridge['token'] === 'bridge-token-value' && $consumedBridge['user_id'] === '4242');
    check('redirect matrix: consumed bridge cannot be replayed',
        oidc_consume_bridge($redirectMatrixPdo, $storeBridge, $storeNow) === null);

    // The stub token endpoint: accepts ONLY the fixture code + Basic auth
    // (client=test-client-id, secret=test-double-colon-secret) and answers
    // with a freshly minted id_token for user 990000010. Expiration is
    // recomputed per request so the fixture never goes stale.
    //
    // TWO php -S processes (endpoint server + token-stub server on a
    // second port): the callback's outbound exchange would deadlock a
    // single-threaded php -S (the exchange holds the only worker while
    // the stub request queues behind it).
    $redirectRouterDir = sys_get_temp_dir() . '/mirza_redirect_router_' . getmypid();
    @mkdir($redirectRouterDir);
    $redirectRouterFile = $redirectRouterDir . '/router.php';
    $redirectStubRouterFile = $redirectRouterDir . '/stub_router.php';
    $redirectStubCode = <<<'PHP'
<?php
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($uri === '/api/widget_login') { require __ROOT__ . '/api/widget_login.php'; return true; }
if ($uri === '/api/widget_callback') { putenv('MIRZA_OIDC_TOKEN_URL=http://127.0.0.1:__STUB_PORT__/__stub_token'); $_SERVER['MIRZA_OIDC_TOKEN_URL'] = 'http://127.0.0.1:__STUB_PORT__/__stub_token'; require __ROOT__ . '/api/widget_callback.php'; return true; }
http_response_code(404);
PHP;
    $redirectStubTokenCode = <<<'PHP'
<?php
$auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
$expected = 'Basic ' . base64_encode('998877665:test-double-colon-secret');
parse_str((string) file_get_contents('php://input'), $form);
$okBasic = hash_equals($expected, $auth);
$okCode = in_array($form['code'] ?? '', ['stub-auth-code', 'stub-auth-code-wrong-aud'], true);
$okForm = ($form['grant_type'] ?? '') === 'authorization_code'
    && $okCode
    && ($form['client_id'] ?? '') === '998877665'
    && ($form['redirect_uri'] ?? '') === 'https://__HOST__/api/widget_callback'
    && isset($form['code_verifier']) && is_string($form['code_verifier']) && $form['code_verifier'] !== '';
if (!$okBasic || !$okForm) {
    http_response_code(400);
    echo json_encode(['error' => 'invalid_grant', 'basic_ok' => $okBasic, 'form_ok' => $okForm, 'error_description' => 'stub rejected']);
    return true;
}
$priv = file_get_contents(__ROOT__ . '/tests/fixtures/redirect_stub_key.pem');
$header = ['alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'mirza-test-1'];
$aud = ($form['code'] ?? '') === 'stub-auth-code-wrong-aud' ? '12345' : '998877665';
$claims = ['iss' => 'https://oauth.telegram.org', 'aud' => $aud, 'iat' => time(), 'exp' => time() + 600, 'id' => 990000010, 'preferred_username' => 'redirect_smoke'];
$b64 = static function (string $bin): string { return rtrim(strtr(base64_encode($bin), '+/', '-_'), '='); };
$h = $b64((string) json_encode($header));
$p = $b64((string) json_encode($claims));
openssl_sign("$h.$p", $sig, $priv, OPENSSL_ALGO_SHA256);
echo json_encode(['access_token' => 'stub-access', 'token_type' => 'Bearer', 'expires_in' => 3600, 'id_token' => "$h.$p." . $b64($sig)]);
return true;
PHP;
    $redirectStubCode = str_replace('__ROOT__', var_export($root, true), $redirectStubCode);
    $redirectStubTokenCode = str_replace(['__ROOT__', '__HOST__'], [var_export($root, true), $expectedHost], $redirectStubTokenCode);

    // The stub's RSA key lives in a fixture the router reads (written here,
    // removed at cleanup).
    $stubKeyDir = $root . '/tests/fixtures';
    @mkdir($stubKeyDir, 0775, true);
    $stubKeyFile = $stubKeyDir . '/redirect_stub_key.pem';
    $prevStubKey = @file_get_contents($stubKeyFile);
    file_put_contents($stubKeyFile, $oidcPrivPem);

    $redirectPort = 19500 + random_int(0, 999);
    $redirectStubPort = $redirectPort + 500;
    $redirectStubCode = str_replace('__STUB_PORT__', (string) $redirectStubPort, $redirectStubCode);
    file_put_contents($redirectRouterFile, $redirectStubCode);
    file_put_contents($redirectStubRouterFile, $redirectStubTokenCode);
    // The dev server's env must carry the stub token URL for the callback.
    putenv('MIRZA_OIDC_TOKEN_URL=http://127.0.0.1:' . $redirectStubPort . '/__stub_token');
    $redirectStubServer = proc_open(
        ['php', '-S', '127.0.0.1:' . $redirectStubPort, '-t', $redirectRouterDir, $redirectStubRouterFile],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $rspipes,
        $redirectRouterDir,
    );
    $redirectServer = $redirectStubServer === false ? false : proc_open(
        ['php', '-S', '127.0.0.1:' . $redirectPort, '-t', $redirectRouterDir, $redirectRouterFile],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $rpipes,
        $redirectRouterDir,
    );
    if ($redirectServer === false || $redirectStubServer === false) {
        echo "[SKIP] redirect flow functional matrix (could not start php -S)\n";
        if ($redirectStubServer !== false) {
            proc_terminate($redirectStubServer);
            proc_close($redirectStubServer);
        }
    } else {
        // Warmup: both servers must actually answer before the matrix runs
        // (proc_open success only means the process spawned).
        $warmupOk = false;
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $warmContext = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5]]);
            $warm = @file_get_contents('http://127.0.0.1:' . $redirectPort . '/api/widget_login', false, $warmContext);
            if ($warm !== false) {
                $warmupOk = true;
                break;
            }
            usleep(200000);
        }
        if (!$warmupOk) {
            echo "[SKIP] redirect flow functional matrix (php -S did not boot)\n";
            proc_terminate($redirectServer);
            proc_close($redirectServer);
            proc_terminate($redirectStubServer);
            proc_close($redirectStubServer);
            @unlink($redirectRouterFile);
            @unlink($redirectStubRouterFile);
            @rmdir($redirectRouterDir);
            putenv('MIRZA_OIDC_TOKEN_URL');
            if ($prevStubKey === false) {
                @unlink($stubKeyFile);
            } else {
                @file_put_contents($stubKeyFile, $prevStubKey);
            }
            @rmdir($stubKeyDir);
            $redirectServer = false;
        }
    }
    if ($redirectServer !== false) {
        $rhttp = static function (string $method, string $url, array $headers, string $body = '', bool $follow = false) {
            $headerLines = [];
            foreach ($headers as $pair) {
                $headerLines[] = $pair[0] . ': ' . $pair[1];
            }
            $context = stream_context_create(['http' => [
                'method' => $method,
                'header' => implode("\r\n", $headerLines),
                'content' => $body,
                'ignore_errors' => true,
                'timeout' => 15,
                'follow_location' => $follow ? 1 : 0,
                'max_redirects' => $follow ? 5 : 1,
            ]]);
            $response = @file_get_contents($url, false, $context);
            $status = 0;
            $location = '';
            foreach ($http_response_header ?? [] as $h) {
                if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $hm)) {
                    $status = (int) $hm[1];
                }
                if (preg_match('#^Location:\s*(.+)$#i', $h, $lm)) {
                    $location = trim($lm[1]);
                }
            }
            return ['status' => $status, 'body' => $response === false ? '' : $response, 'json' => json_decode($response === false ? '' : $response, true), 'location' => $location];
        };

        $savedToggle3 = (string) ($redirectMatrixPdo->query("SELECT browser_login_enabled FROM setting LIMIT 1")->fetchColumn() ?: '0');
        $savedOidcId3 = (string) ($redirectMatrixPdo->query("SELECT oidc_client_id FROM setting LIMIT 1")->fetchColumn() ?: '');
        $savedOidcSecret3 = (string) ($redirectMatrixPdo->query("SELECT oidc_client_secret FROM setting LIMIT 1")->fetchColumn() ?: '');
        $redirectMatrixPdo->exec("UPDATE setting SET browser_login_enabled = '1', oidc_client_id = '" . $oidcAud . "', oidc_client_secret = 'test-double-colon-secret'");
        $redirectMatrixPdo->exec("DELETE FROM user WHERE id = '990000010'");
        $redirectMatrixPdo->exec("DELETE FROM rate_limits WHERE (bucket = 'widget_verify_id' AND identifier LIKE 'id:990000010%') OR (bucket LIKE 'widget_login%' OR bucket LIKE 'widget_bridge%' OR bucket LIKE 'widget_callback%')");

        // Seed the JWKS cache with the harness key (restored/cleaned below).
        $prevJwksCache3 = @file_get_contents($oidcJwksCacheFile);
        file_put_contents($oidcJwksCacheFile, json_encode(['fetched_at' => time(), 'keys' => $oidcJwks['keys']]));

        $originHdr = [['Origin', 'https://' . $expectedHost], ['Content-Type', 'application/json']];
        $loginUrl = 'http://127.0.0.1:' . $redirectPort . '/api/widget_login';
        $callbackUrl = 'http://127.0.0.1:' . $redirectPort . '/api/widget_callback';

        // A: start -> auth_url with PKCE + state; the state row is persisted.
        $r = $rhttp('POST', $loginUrl, $originHdr, json_encode(['action' => 'start']));
        $authUrl = (string) ($r['json']['auth_url'] ?? '');
        $authQuery = [];
        if ($authUrl !== '') {
            parse_str((string) parse_url($authUrl, PHP_URL_QUERY), $authQuery);
        }
        $stateA = (string) ($authQuery['state'] ?? '');
        $stmtState = $redirectMatrixPdo->prepare('SELECT code_verifier FROM widget_oauth_state WHERE state = ?');
        $stmtState->execute([$stateA]);
        $storedVerifier = $stmtState->fetchColumn();
        check('redirect matrix: start returns an auth_url with S256 challenge, exact scope, redirect_uri, state',
            $r['status'] === 200 && strpos($authUrl, 'https://oauth.telegram.org/auth?') === 0
            && ($authQuery['response_type'] ?? '') === 'code'
            && ($authQuery['code_challenge_method'] ?? '') === 'S256'
            && ($authQuery['scope'] ?? '') === 'openid profile telegram:bot_access'
            && ($authQuery['redirect_uri'] ?? '') === 'https://' . $expectedHost . '/api/widget_callback'
            && preg_match('/\A[0-9a-f]{32}\z/', $stateA) === 1
            && ($authQuery['code_challenge'] ?? '') === oidc_b64url_encode(hash('sha256', (string) $storedVerifier, true)));

        // B: callback with the fixture code -> 302 /app/?oidc_bridge=<id>.
        $r = $rhttp('GET', $callbackUrl . '?code=stub-auth-code&state=' . $stateA, [['Origin', 'https://' . $expectedHost]]);
        $bridgeLocation = $r['location'];
        $bridgeQuery = [];
        parse_str((string) parse_url($bridgeLocation, PHP_URL_QUERY), $bridgeQuery);
        $bridgeId = (string) ($bridgeQuery['oidc_bridge'] ?? '');
        check('redirect matrix: callback exchanges stub code and redirects to /app/?oidc_bridge=<32hex>',
            $r['status'] === 302 && strpos($bridgeLocation, 'https://' . $expectedHost . '/app/?oidc_bridge=') === 0
            && preg_match('/\A[0-9a-f]{32}\z/', $bridgeId) === 1);

        // C: bridge exchange once -> 200 token+user_id; replay -> 400.
        $r = $rhttp('POST', $loginUrl, $originHdr, json_encode(['action' => 'bridge', 'bridge' => $bridgeId]));
        $bridgeToken = (string) ($r['json']['token'] ?? '');
        check('redirect matrix: bridge exchange returns the issued token + user_id',
            $r['status'] === 200 && strlen($bridgeToken) === 40 && ($r['json']['user_id'] ?? '') === '990000010');
        $rowUser = $redirectMatrixPdo->query("SELECT username, agent FROM user WHERE id = '990000010'")->fetch(PDO::FETCH_ASSOC);
        check('redirect matrix: user row created with bot defaults (username from id_token)',
            is_array($rowUser) && $rowUser['username'] === 'redirect_smoke' && $rowUser['agent'] === 'f');
        $r = $rhttp('POST', $loginUrl, $originHdr, json_encode(['action' => 'bridge', 'bridge' => $bridgeId]));
        check('redirect matrix: bridge replay is rejected (400 bridge invalid)',
            $r['status'] === 400 && ($r['json']['msg'] ?? '') === 'bridge invalid' && empty($r['json']['token']));

        // D: replayed state callback -> 302 auth=failed&reason=state_bad + audit row.
        $r = $rhttp('GET', $callbackUrl . '?code=stub-auth-code&state=' . $stateA, [['Origin', 'https://' . $expectedHost]]);
        $stmtAudit = $redirectMatrixPdo->prepare("SELECT COUNT(*) FROM widget_verify_log WHERE event = 'oauth_state_bad' AND msg LIKE '%already used%'");
        $stmtAudit->execute();
        check('redirect matrix: replayed state -> auth=failed&reason=state_bad + oauth_state_bad audit',
            $r['status'] === 302 && strpos($r['location'], 'auth=failed') !== false && strpos($r['location'], 'reason=state_bad') !== false
            && (int) $stmtAudit->fetchColumn() >= 1);

        // E: Telegram denial (error param) -> auth=failed&reason=oauth_error.
        $r = $rhttp('GET', $callbackUrl . '?error=access_denied&state=' . str_repeat('a', 32), [['Origin', 'https://' . $expectedHost]]);
        check('redirect matrix: error param -> auth=failed&reason=oauth_error',
            $r['status'] === 302 && strpos($r['location'], 'reason=oauth_error') !== false);

        // F: wrong-audience id_token from the stub -> verify failure bounce.
        $r = $rhttp('POST', $loginUrl, $originHdr, json_encode(['action' => 'start']));
        $authQueryF = [];
        parse_str((string) parse_url((string) ($r['json']['auth_url'] ?? ''), PHP_URL_QUERY), $authQueryF);
        $stateF = (string) ($authQueryF['state'] ?? '');
        // Point the callback exchange at the wrong-aud stub by using its code.
        $r = $rhttp('GET', $callbackUrl . '?code=stub-auth-code-wrong-aud&state=' . $stateF, [['Origin', 'https://' . $expectedHost]]);
        check('redirect matrix: wrong-aud id_token -> auth=failed&reason=verify_failed (stub token endpoint seam)',
            $r['status'] === 302 && strpos($r['location'], 'reason=verify_failed') !== false);

        // G: start with a bad Origin -> 403; bridge with a bad Origin -> 403.
        $r = $rhttp('POST', $loginUrl, [['Origin', 'https://evil.example'], ['Content-Type', 'application/json']], json_encode(['action' => 'start']));
        check('redirect matrix: start with wrong Origin -> 403', $r['status'] === 403 && empty($r['json']['auth_url']));
        $r = $rhttp('POST', $loginUrl, [['Origin', 'https://evil.example'], ['Content-Type', 'application/json']], json_encode(['action' => 'bridge', 'bridge' => str_repeat('b', 32)]));
        check('redirect matrix: bridge with wrong Origin -> 403', $r['status'] === 403 && empty($r['json']['token']));

        // H: kill-switch off -> start 403 feature off; callback bounces feature_off.
        $redirectMatrixPdo->exec("UPDATE setting SET browser_login_enabled = '0'");
        $r = $rhttp('POST', $loginUrl, $originHdr, json_encode(['action' => 'start']));
        check('redirect matrix: toggle off -> start 403 feature off', $r['status'] === 403 && ($r['json']['msg'] ?? '') === 'feature off');
        $r = $rhttp('GET', $callbackUrl . '?code=stub-auth-code&state=' . str_repeat('c', 32), [['Origin', 'https://' . $expectedHost]]);
        check('redirect matrix: toggle off -> callback bounces reason=feature_off',
            $r['status'] === 302 && strpos($r['location'], 'reason=feature_off') !== false);
        $redirectMatrixPdo->exec("UPDATE setting SET browser_login_enabled = '1'");

        // Cleanup: settings, fixture user, JWKS cache, stub key, router.
        $redirectMatrixPdo->exec("UPDATE setting SET browser_login_enabled = '" . $savedToggle3 . "', oidc_client_id = '" . $savedOidcId3 . "', oidc_client_secret = '" . $savedOidcSecret3 . "'");
        $redirectMatrixPdo->exec("DELETE FROM user WHERE id = '990000010'");
        if ($prevJwksCache3 === false) {
            @unlink($oidcJwksCacheFile);
        } else {
            @file_put_contents($oidcJwksCacheFile, $prevJwksCache3);
        }

        proc_terminate($redirectServer);
        proc_close($redirectServer);
        proc_terminate($redirectStubServer);
        proc_close($redirectStubServer);
        @unlink($redirectRouterFile);
        @unlink($redirectStubRouterFile);
        @rmdir($redirectRouterDir);
        putenv('MIRZA_OIDC_TOKEN_URL');
        if ($prevStubKey === false) {
            @unlink($stubKeyFile);
        } else {
            @file_put_contents($stubKeyFile, $prevStubKey);
        }
        @rmdir($stubKeyDir);
    }
}

exit($fail === 0 ? 0 : 1);
