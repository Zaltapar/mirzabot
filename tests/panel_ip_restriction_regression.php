<?php
/**
 * Regression guards for the optional web-panel IP allow-list:
 *
 * 1. Enforcement lives in panel/inc/config.php before any authentication or
 *    session work, answers HTTP 403 with the panel language and exits.
 * 2. Exact addresses and CIDR blocks match for IPv4 and IPv6.
 * 3. An empty allow-list keeps the current allow-everyone behavior.
 * 4. X-Forwarded-For is only honored when REMOTE_ADDR is a trusted proxy, and
 *    the right-most untrusted hop wins so clients cannot spoof their address.
 * 5. The settings form is CSRF-protected, validates every entry and writes the
 *    list to the setting table.
 *
 * Run with: php tests/panel_ip_restriction_regression.php
 */

$root = dirname(__DIR__);
$configSource = (string) file_get_contents($root . '/panel/inc/config.php');
$ipLibSource = (string) file_get_contents($root . '/lib/ip_allowlist.php');
$settingsSource = (string) file_get_contents($root . '/panel/settings.php');
$loginSource = (string) file_get_contents($root . '/panel/login.php');
$settingTableSource = (string) file_get_contents($root . '/db/tables/setting.php');

$failures = [];
function check(string $description, bool $condition): void
{
    global $failures;
    if ($condition) {
        echo "PASS: $description\n";
    } else {
        $failures[] = $description;
        echo "FAIL: $description\n";
    }
}

/**
 * Extract a top-level function from a PHP source string with the tokenizer,
 * so braces inside strings or comments cannot end the slice early.
 */
function extractFunction(string $source, string $name): string
{
    $tokens = token_get_all($source);
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
            continue;
        }
        $j = $i + 1;
        while ($j < $count && is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            $j++;
        }
        if ($j >= $count || !is_array($tokens[$j]) || $tokens[$j][1] !== $name) {
            continue;
        }
        $out = '';
        $depth = 0;
        $started = false;
        for ($k = $i; $k < $count; $k++) {
            $text = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
            $out .= $text;
            if ($text === '{') {
                $depth++;
                $started = true;
            } elseif ($text === '}') {
                $depth--;
            }
            if ($started && $depth === 0) {
                return $out;
            }
        }
    }
    return '';
}

/* ------------------------------------------------------------------ *
 * 1. 403 must be enforced before auth/session work
 * ------------------------------------------------------------------ */

$enforceMarker = 'Optional web-panel IP allow-list';
$enforceStart = strpos($configSource, $enforceMarker);
$enforceEnd = $enforceStart === false ? false : strpos($configSource, 'function move_display_order', $enforceStart);
$enforceBlock = ($enforceStart === false || $enforceEnd === false)
    ? ''
    : substr($configSource, $enforceStart, $enforceEnd - $enforceStart);

check('IP allow-list enforcement block located in panel/inc/config.php', $enforceBlock !== '');
check('enforcement answers HTTP 403', str_contains($enforceBlock, 'http_response_code(403)'));
check('enforcement stops the request with exit', preg_match('/\bexit\s*;/', $enforceBlock) === 1);
check('enforcement uses the panel language string', str_contains($enforceBlock, "\$textbotlang['panel']['panelIpAccessDenied']"));
check('enforcement never starts a session', !str_contains($enforceBlock, 'session_start'));
check('enforcement reads the allow-list from the setting table', str_contains($enforceBlock, 'SELECT panel_allowed_ips FROM setting'));
check('enforcement checks the resolved client IP against the list', str_contains($enforceBlock, 'panel_ip_allowed(panel_client_ip()'));
check(
    'allow-list read only fails open for the unmigrated column',
    str_contains($enforceBlock, 'catch (PDOException $e)')
    && str_contains($enforceBlock, "'42S22'")
);
check(
    'unexpected allow-list DB errors are logged and answered with 500',
    str_contains($enforceBlock, 'error_log(')
    && str_contains($enforceBlock, 'http_response_code(500)')
);

$firstSessionStart = strpos($configSource, 'session_start();');
$requireAuthPos = strpos($configSource, 'function require_auth(');
$dbFetchPos = strpos($configSource, 'function db_fetch(');
check('enforcement is placed before the first session_start in the config', $enforceStart !== false && $firstSessionStart !== false && $enforceStart < $firstSessionStart);
check('enforcement is placed before require_auth is defined', $enforceStart !== false && $requireAuthPos !== false && $enforceStart < $requireAuthPos);
check('enforcement is placed after db_fetch is defined', $enforceStart !== false && $dbFetchPos !== false && $dbFetchPos < $enforceStart);

check(
    'settings.php includes the config (and enforcement) before require_auth()',
    ($settingsInclude = strpos($settingsSource, "require_once __DIR__ . '/inc/config.php'")) !== false
    && ($settingsAuth = strpos($settingsSource, 'require_auth();')) !== false
    && $settingsInclude < $settingsAuth
);
check(
    'login.php includes the config (and enforcement) before session_start()',
    ($loginInclude = strpos($loginSource, "require_once __DIR__ . '/inc/config.php'")) !== false
    && ($loginSession = strpos($loginSource, 'session_start();')) !== false
    && $loginInclude < $loginSession
);

check('trusted proxy list is declared in the panel config', str_contains($configSource, '$TRUSTED_PROXY_IPS = [];'));

/* ------------------------------------------------------------------ *
 * 2-4. Behavioral checks on the extracted helpers
 * ------------------------------------------------------------------ */

$helperSources = [
    'panel_ip_in_cidr' => $ipLibSource,
    'panel_valid_ip_entry' => $ipLibSource,
    'panel_ip_allowed' => $ipLibSource,
    'trusted_proxy_ips' => $ipLibSource,
    'client_ip_from_trusted_proxies' => $ipLibSource,
    // The panel keeps a thin wrapper over the shared resolver.
    'panel_client_ip' => $configSource,
    // The API wrapper must resolve through the same shared helpers.
    'api_client_ip' => (string) file_get_contents($root . '/lib/rate_limit.php'),
];
$helpers = [];
foreach ($helperSources as $helperName => $helperSource) {
    $helpers[$helperName] = extractFunction($helperSource, $helperName);
}
if (in_array('', $helpers, true)) {
    check('IP allow-list helpers are extractable from lib/ip_allowlist.php, panel/inc/config.php and lib/rate_limit.php', false);
} else {
    foreach ($helpers as $helperSource) {
        eval($helperSource);
    }

    // --- exact addresses and IPv4 CIDR ---
    check('IPv4 exact match', panel_ip_in_cidr('192.0.2.7', '192.0.2.7'));
    check('IPv4 exact mismatch', !panel_ip_in_cidr('192.0.2.8', '192.0.2.7'));
    check('IPv4 /24 inside', panel_ip_in_cidr('192.168.1.5', '192.168.1.0/24'));
    check('IPv4 /24 outside', !panel_ip_in_cidr('192.168.2.5', '192.168.1.0/24'));
    check('IPv4 /8 inside', panel_ip_in_cidr('10.1.2.3', '10.0.0.0/8'));
    check('IPv4 /8 outside', !panel_ip_in_cidr('11.1.2.3', '10.0.0.0/8'));
    check('IPv4 /10 partial-byte boundary inside', panel_ip_in_cidr('10.63.255.1', '10.0.0.0/10'));
    check('IPv4 /10 partial-byte boundary outside', !panel_ip_in_cidr('10.64.0.1', '10.0.0.0/10'));
    check('IPv4 /0 matches every IPv4', panel_ip_in_cidr('8.8.8.8', '0.0.0.0/0'));
    check('IPv4 /32 behaves like an exact address', panel_ip_in_cidr('203.0.113.9', '203.0.113.9/32'));

    // --- IPv6 CIDR ---
    check('IPv6 exact match', panel_ip_in_cidr('2001:db8::1', '2001:db8::1'));
    check('IPv6 /32 inside', panel_ip_in_cidr('2001:db8:1::5', '2001:db8::/32'));
    check('IPv6 /32 outside', !panel_ip_in_cidr('2001:db9::5', '2001:db8::/32'));
    check('IPv6 loopback /128 inside', panel_ip_in_cidr('::1', '::1/128'));
    check('IPv6 /128 outside', !panel_ip_in_cidr('::2', '::1/128'));
    check('IPv6 /10 inside', panel_ip_in_cidr('fe80::1', 'fe80::/10'));
    check('IPv6 /10 outside', !panel_ip_in_cidr('fec0::1', 'fe80::/10'));

    // --- IPv4-mapped IPv6 (dual-stack REMOTE_ADDR) ---
    check('mapped IPv6 matches the exact IPv4 entry', panel_ip_in_cidr('::ffff:192.0.2.7', '192.0.2.7'));
    check('IPv4 matches a mapped IPv6 CIDR entry', panel_ip_in_cidr('192.0.2.7', '::ffff:192.0.2.0/120'));
    check('mapped IPv6 matches an IPv4 CIDR entry', panel_ip_in_cidr('::ffff:10.1.2.3', '10.0.0.0/8'));
    check('mapped IPv6 still rejects a different IPv4', !panel_ip_in_cidr('::ffff:192.0.2.8', '192.0.2.7'));

    // --- malformed input never matches ---
    check('garbage IP does not match', !panel_ip_in_cidr('not-an-ip', '10.0.0.0/8'));
    check('IPv4 never matches an IPv6 block', !panel_ip_in_cidr('192.0.2.1', '::/0'));
    check('CIDR prefix above 32 is rejected', !panel_ip_in_cidr('10.0.0.1', '10.0.0.0/33'));
    check('CIDR prefix above 128 is rejected', !panel_ip_in_cidr('::1', '::1/129'));
    check('non-numeric CIDR prefix is rejected', !panel_ip_in_cidr('10.0.0.1', '10.0.0.0/x'));

    // --- empty list keeps the old allow-everyone behavior ---
    check('empty list allows any IPv4', panel_ip_allowed('198.51.100.4', ''));
    check('whitespace/comma-only list allows everyone', panel_ip_allowed('198.51.100.4', "  ,\n\t "));
    check('non-empty list rejects an unlisted IP', !panel_ip_allowed('198.51.100.4', '10.0.0.0/8'));
    check('non-empty list accepts a listed IP', panel_ip_allowed('10.1.1.1', '10.0.0.0/8'));
    check(
        'comma/space separated mixed list matches IPv4 and IPv6',
        panel_ip_allowed('203.0.113.9', '192.168.0.1, 10.0.0.0/8 203.0.113.9')
        && panel_ip_allowed('2001:db8::42', '192.168.0.1 2001:db8::/32')
    );

    // --- X-Forwarded-For trust rules ---
    $GLOBALS['TRUSTED_PROXY_IPS'] = [];
    $_SERVER['REMOTE_ADDR'] = '203.0.113.10';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4';
    check('XFF ignored when no trusted proxy is configured', panel_client_ip() === '203.0.113.10');

    $GLOBALS['TRUSTED_PROXY_IPS'] = ['10.0.0.5'];
    check('XFF ignored when REMOTE_ADDR is not a trusted proxy', panel_client_ip() === '203.0.113.10');

    $GLOBALS['TRUSTED_PROXY_IPS'] = ['10.0.0.0/8'];
    $_SERVER['REMOTE_ADDR'] = '10.0.0.5';
    check('XFF honored when REMOTE_ADDR is a trusted proxy', panel_client_ip() === '1.2.3.4');

    $_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4, 10.0.0.6';
    check('right-most untrusted hop wins in a proxy chain', panel_client_ip() === '1.2.3.4');

    $_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4, 10.0.0.6, 10.0.0.7';
    check('trusted hops are skipped from the right', panel_client_ip() === '1.2.3.4');

    $_SERVER['HTTP_X_FORWARDED_FOR'] = '10.0.0.9';
    check('all-trusted XFF chain keeps the left-most hop', panel_client_ip() === '10.0.0.9');

    $_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4, not-an-ip';
    check('malformed right-most XFF hop fails closed to REMOTE_ADDR', panel_client_ip() === '10.0.0.5');

    $_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4, 10.0.0.6, garbage';
    check('malformed inspected hop never falls back to client-supplied entries', panel_client_ip() === '10.0.0.5');

    $_SERVER['HTTP_X_FORWARDED_FOR'] = '2001:db8::5, 10.0.0.6';
    check('IPv6 XFF hop is resolved', panel_client_ip() === '2001:db8::5');

    $_SERVER['HTTP_X_FORWARDED_FOR'] = '';
    check('empty XFF falls back to REMOTE_ADDR', panel_client_ip() === '10.0.0.5');

    $GLOBALS['TRUSTED_PROXY_IPS'] = ['127.0.0.1'];
    $_SERVER['REMOTE_ADDR'] = '::ffff:127.0.0.1';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4';
    check('mapped IPv6 REMOTE_ADDR matches an IPv4 trusted proxy', panel_client_ip() === '1.2.3.4');

    // --- panel and API share the trusted-proxy configuration/resolver ---
    $GLOBALS['TRUSTED_PROXY_IPS'] = ['10.0.0.0/8'];
    $_SERVER['REMOTE_ADDR'] = '10.0.0.5';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4, 10.0.0.6';
    check(
        'panel and API resolve the same client IP from $TRUSTED_PROXY_IPS',
        panel_client_ip() === '1.2.3.4' && api_client_ip() === '1.2.3.4'
    );

    $GLOBALS['TRUSTED_PROXY_IPS'] = [];
    putenv('MIRZA_TRUSTED_PROXY_IPS=10.0.0.0/8');
    check(
        'panel and API resolve the same client IP from the env config',
        panel_client_ip() === '1.2.3.4' && api_client_ip() === '1.2.3.4'
    );
    putenv('MIRZA_TRUSTED_PROXY_IPS');

    unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['REMOTE_ADDR']);
    $GLOBALS['TRUSTED_PROXY_IPS'] = [];

    // --- settings validation ---
    foreach (['1.2.3.4', '::1', '10.0.0.0/8', '2001:db8::/32', '192.168.1.0/24', '::/0', '0.0.0.0/0'] as $validEntry) {
        check("valid allow-list entry accepted: $validEntry", panel_valid_ip_entry($validEntry));
    }
    foreach (['', 'abc', '999.1.1.1', '10.0.0.0/', '10.0.0.0/x', '10.0.0.0/33', '2001:db8::/129', '1.2.3.4/8/8', '1.2.3'] as $invalidEntry) {
        check("invalid allow-list entry rejected: '" . $invalidEntry . "'", !panel_valid_ip_entry($invalidEntry));
    }
}

/* ------------------------------------------------------------------ *
 * 5. Settings UI + schema + language keys
 * ------------------------------------------------------------------ */

check(
    'setting table declares panel_allowed_ips as TEXT NULL',
    str_contains($settingTableSource, "['panel_allowed_ips', '', 'TEXT NULL']")
);

$saveStart = strpos($settingsSource, "=== 'save_allowed_ips'");
$saveEnd = $saveStart === false ? false : strpos($settingsSource, '$tab = $_GET', $saveStart);
$saveBranch = ($saveStart === false || $saveEnd === false)
    ? ''
    : substr($settingsSource, $saveStart, $saveEnd - $saveStart);

check('settings save branch located', $saveBranch !== '');
check('settings save is CSRF-protected', str_contains($saveBranch, 'csrf_check_post();'));
check('settings save validates every entry', str_contains($saveBranch, 'panel_valid_ip_entry('));
check('settings save rejects invalid entries with an error', str_contains($saveBranch, "flash('error'"));
check('settings save writes the setting table with a prepared statement', str_contains($saveBranch, 'UPDATE setting SET panel_allowed_ips = ?'));
check('settings save reports success', str_contains($saveBranch, "flash('success'"));
check(
    'settings save refuses a list that would lock out the current IP',
    str_contains($saveBranch, 'panel_ip_allowed($currentIp')
    && str_contains($saveBranch, 'settingsAllowedIpsWouldLockOut')
);
check('settings form exposes the allow-list field', str_contains($settingsSource, 'name="panel_allowed_ips"'));
check('settings form carries the CSRF token', preg_match('/name="panel_allowed_ips"[\s\S]{0,600}?name="_csrf"|name="_csrf"[\s\S]{0,600}?name="panel_allowed_ips"/', $settingsSource) === 1);
check('settings form renders the current list escaped', str_contains($settingsSource, 'htmlspecialchars($panelAllowedIps)'));
check('settings page warns about an empty list and lock-out', str_contains($settingsSource, 'settingsAllowedIpsWarning'));
check('settings page reads the current list from the setting table', str_contains($settingsSource, 'SELECT panel_allowed_ips FROM setting'));

$langFiles = ['fa' => 'fa.php', 'en' => 'en.php', 'ru' => 'ru.php', 'zh' => 'zh.php'];
$langKeys = [
    'panelIpAccessDenied',
    'settingsAllowedIpsHint',
    'settingsAllowedIpsInvalid',
    'settingsAllowedIpsLabel',
    'settingsAllowedIpsSaveBtn',
    'settingsAllowedIpsSaved',
    'settingsAllowedIpsSaveFailed',
    'settingsAllowedIpsSubtitle',
    'settingsAllowedIpsTitle',
    'settingsAllowedIpsWarning',
    'settingsAllowedIpsWouldLockOut',
];
foreach ($langFiles as $code => $langFile) {
    $langSource = (string) file_get_contents($root . '/lang/' . $langFile);
    $missing = [];
    foreach ($langKeys as $langKey) {
        if (!str_contains($langSource, "'" . $langKey . "' =>")) {
            $missing[] = $langKey;
        }
    }
    check("$code language has every IP allow-list key", $missing === []);
}

if ($failures) {
    fwrite(STDERR, "\n" . count($failures) . " regression check(s) FAILED.\n");
    exit(1);
}
echo "\nAll regression checks passed.\n";
exit(0);
