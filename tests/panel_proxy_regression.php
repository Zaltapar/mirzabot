<?php
/**
 * Regression guards for the optional SOCKS5 proxy used for panel and
 * subscription requests ($panel_socks_proxy in config.php).
 *
 * The default is empty (direct connection). When set, the shared helper must
 * parse host:port and user:pass@host:port, request SOCKS5 hostname resolution,
 * and silently fall back to a direct connection for invalid values.
 *
 * No framework, no DB, no network. Run from the repo root:
 *
 *   php tests/panel_proxy_regression.php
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
    } else {
        $failures++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
    }
}

function src(string $relativePath): string
{
    global $repoRoot;
    $content = @file_get_contents($repoRoot . '/' . $relativePath);

    return $content === false ? '' : $content;
}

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

$configTemplate = src('config.php');
$installer = src('install.sh');
$checksTemplate = src('install/checks.php');
$functionSource = src('function.php');
$requestSource = src('request.php');

/* ------------------------------------------------------------------ *
 * 1. Config templates ship the setting, empty by default
 * ------------------------------------------------------------------ */

echo "== 1. Config templates declare an empty \$panel_socks_proxy ==\n";
check(
    "config.php declares \$panel_socks_proxy = ''",
    preg_match('/\$panel_socks_proxy\s*=\s*\'\s*\'\s*;/', $configTemplate) === 1
);
check(
    'config.php documents host:port and user:pass@host:port',
    stripos($configTemplate, 'host:port') !== false
    && stripos($configTemplate, 'user:pass@host:port') !== false
);
check(
    'install.sh declares the setting in both config heredocs',
    substr_count($installer, '\$panel_socks_proxy = \'\';') === 2,
    'occurrences=' . substr_count($installer, '\$panel_socks_proxy = \'\';')
);
check(
    'install/checks.php generated config declares the setting',
    strpos($checksTemplate, '\$panel_socks_proxy = \'\';') !== false
);

/* ------------------------------------------------------------------ *
 * 2. One shared helper in function.php
 * ------------------------------------------------------------------ */

echo "\n== 2. Shared helper lives in function.php only ==\n";
check('function.php defines panel_proxy_options exactly once', substr_count($functionSource, 'function panel_proxy_options(') === 1);
check('request.php does not redefine the helper', strpos($requestSource, 'function panel_proxy_options') === false);

$helperSource = extractFunction($functionSource, 'panel_proxy_options');
check('panel_proxy_options is extractable from function.php', $helperSource !== '');

if ($helperSource !== '') {
    eval($helperSource);

    $logFile = sys_get_temp_dir() . '/panel_proxy_regression_' . getmypid() . '.log';
    $previousLog = ini_get('error_log');

    $resetLog = static function () use ($logFile, $previousLog): void {
        ini_set('error_log', $logFile);
        @unlink($logFile);
        unset($GLOBALS['panel_socks_proxy_warned']);
    };
    $readLog = static function () use ($logFile, $previousLog): string {
        ini_set('error_log', (string) $previousLog);
        $log = @file_get_contents($logFile);
        @unlink($logFile);

        return $log === false ? '' : $log;
    };

    /* ------------------------------------------------------------------ *
     * 3. Parsing
     * ------------------------------------------------------------------ */

    echo "\n== 3. Proxy value parsing ==\n";
    $base = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10];

    $resetLog();
    $GLOBALS['panel_socks_proxy'] = '';
    check('empty setting is a no-op', panel_proxy_options($base) === $base);
    check('empty setting logs nothing', $readLog() === '');

    $GLOBALS['panel_socks_proxy'] = '127.0.0.1:1080';
    $parsed = panel_proxy_options($base);
    check('host:port sets CURLOPT_PROXY', ($parsed[CURLOPT_PROXY] ?? null) === '127.0.0.1:1080');
    check('host:port uses SOCKS5 hostname resolution', ($parsed[CURLOPT_PROXYTYPE] ?? null) === CURLPROXY_SOCKS5_HOSTNAME);
    check('host:port keeps unrelated options', ($parsed[CURLOPT_RETURNTRANSFER] ?? null) === true && ($parsed[CURLOPT_TIMEOUT] ?? null) === 10);
    check('host:port adds no proxy credentials', !array_key_exists(CURLOPT_PROXYUSERPWD, $parsed));

    $GLOBALS['panel_socks_proxy'] = 'proxy.example.com:1081';
    check(
        'hostname proxy is preserved',
        (panel_proxy_options([])[CURLOPT_PROXY] ?? null) === 'proxy.example.com:1081'
    );

    $GLOBALS['panel_socks_proxy'] = 'user:secret@proxy.example.com:1082';
    $parsed = panel_proxy_options([]);
    check('credentials are stripped from the proxy address', ($parsed[CURLOPT_PROXY] ?? null) === 'proxy.example.com:1082');
    check('credentials are passed via CURLOPT_PROXYUSERPWD', ($parsed[CURLOPT_PROXYUSERPWD] ?? null) === 'user:secret');

    $GLOBALS['panel_socks_proxy'] = 'user:p@ss:word@proxy.example.com:1083';
    $parsed = panel_proxy_options([]);
    check('password may contain @ and :', ($parsed[CURLOPT_PROXYUSERPWD] ?? null) === 'user:p@ss:word'
        && ($parsed[CURLOPT_PROXY] ?? null) === 'proxy.example.com:1083');

    $GLOBALS['panel_socks_proxy'] = '  proxy.example.com:1084  ';
    check('surrounding whitespace is trimmed', (panel_proxy_options([])[CURLOPT_PROXY] ?? null) === 'proxy.example.com:1084');

    /* ------------------------------------------------------------------ *
     * 4. Invalid values fall back to direct and log once
     * ------------------------------------------------------------------ */

    echo "\n== 4. Invalid values never crash and behave as unset ==\n";
    $invalidValues = [
        'proxy.example.com',
        'proxy.example.com:',
        ':1080',
        'proxy.example.com:0',
        'proxy.example.com:65536',
        'proxy.example.com:abc',
        'user@proxy.example.com:1080',
        '@proxy.example.com:1080',
        'user:@proxy.example.com:1080',
        'socks5://proxy.example.com:1080',
        '.:1080',
        '-:1080',
    ];
    foreach ($invalidValues as $invalid) {
        $resetLog();
        $GLOBALS['panel_socks_proxy'] = $invalid;
        $crashed = false;
        try {
            $result = panel_proxy_options($base);
        } catch (Throwable $e) {
            $crashed = true;
            $result = [];
        }
        check(
            "invalid '{$invalid}' falls back to direct without crashing",
            !$crashed && $result === $base && !array_key_exists(CURLOPT_PROXY, $result)
        );
        check("invalid '{$invalid}' is logged", strpos($readLog(), 'Invalid $panel_socks_proxy') !== false);
    }

    $resetLog();
    $GLOBALS['panel_socks_proxy'] = "user:pa\rss@proxy.example.com:1080";
    check('credentials containing a carriage return are rejected', panel_proxy_options($base) === $base);
    $readLog();

    $resetLog();
    $GLOBALS['panel_socks_proxy'] = ['proxy.example.com:1080'];
    $warnings = [];
    set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
        $warnings[] = $message;
        return true;
    });
    try {
        $result = panel_proxy_options($base);
    } finally {
        restore_error_handler();
    }
    check('a non-scalar setting falls back without a PHP warning', $result === $base && $warnings === [], implode('; ', $warnings));
    check('a non-scalar setting is reported as invalid', strpos($readLog(), 'Invalid $panel_socks_proxy') !== false);

    $resetLog();
    $GLOBALS['panel_socks_proxy'] = 'broken-proxy';
    panel_proxy_options([]);
    panel_proxy_options([]);
    $log = $readLog();
    check('invalid value is logged only once', substr_count($log, 'Invalid $panel_socks_proxy') === 1, 'lines=' . substr_count($log, 'Invalid $panel_socks_proxy'));

    $resetLog();
    $GLOBALS['panel_socks_proxy'] = 'valid.example:1080';
    panel_proxy_options([]);
    check('valid value logs nothing', $readLog() === '');
    $GLOBALS['panel_socks_proxy'] = '';
}

/* ------------------------------------------------------------------ *
 * 5. Every panel curl call site applies the helper
 * ------------------------------------------------------------------ */

echo "\n== 5. Panel curl call sites apply the helper ==\n";

$outputlinkSource = extractFunction($functionSource, 'outputlink');
check('outputlink is extractable', $outputlinkSource !== '');
check('outputlink applies panel_proxy_options', substr_count($outputlinkSource, 'panel_proxy_options(') === 1);

check(
    'request.php CurlRequest applies panel_proxy_options',
    substr_count($requestSource, 'curl_init(') === 1 && substr_count($requestSource, 'panel_proxy_options(') === 1
);

$panelCurlFiles = [
    'panels/Api/Marzban.php',
    'panels/Api/WGDashboard.php',
    'panels/Api/hiddify.php',
    'panels/Api/mikrotik.php',
    'panels/Api/marzneshin.php',
    'panels/Api/wgmate.php',
];
foreach ($panelCurlFiles as $path) {
    $source = src($path);
    $handles = substr_count($source, 'curl_init(');
    $applied = substr_count($source, 'panel_proxy_options(');
    check(
        "{$path} applies the helper to every raw curl handle ({$handles})",
        $handles > 0 && $applied === $handles,
        "handles={$handles} applied={$applied}"
    );
}

echo "\n== 6. Telegram, payment and FX calls stay direct ==\n";
check(
    'botapi.php does not use the panel proxy',
    strpos(src('botapi.php'), 'panel_proxy_options') === false
);
check(
    'function.php applies the helper only in outputlink (plus its definition)',
    substr_count($functionSource, 'panel_proxy_options(') === 2,
    'occurrences=' . substr_count($functionSource, 'panel_proxy_options(')
);
$fxSource = extractFunction($functionSource, 'rate_arze');
check('rate_arze is extractable', $fxSource !== '');
check('FX-rate calls do not use the panel proxy', strpos($fxSource, 'panel_proxy_options') === false);

$paymentOffenders = [];
foreach (glob($repoRoot . '/payment/*.php') ?: [] as $paymentFile) {
    $paymentSource = (string) file_get_contents($paymentFile);
    if (strpos($paymentSource, 'panel_proxy_options') !== false) {
        $paymentOffenders[] = basename($paymentFile);
    }
}
check('payment gateway scripts do not use the panel proxy', $paymentOffenders === [], implode(', ', $paymentOffenders));
check('cronbot/plisio.php does not use the panel proxy', strpos(src('cronbot/plisio.php'), 'panel_proxy_options') === false);

/* ------------------------------------------------------------------ */

echo "\n" . str_repeat('-', 60) . "\n";
echo "Passed: {$passed}  Failed: {$failures}\n";
exit($failures === 0 ? 0 : 1);
