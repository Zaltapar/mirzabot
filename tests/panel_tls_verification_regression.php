<?php
/**
 * Static regression guards for TLS certificate verification of panel API calls.
 *
 * The bot must verify panel certificates by default. Admins may opt out for
 * self-signed panels via $request_ssl_verify = false, but verification must
 * never be disabled unconditionally and VERIFYHOST must stay at 2 whenever
 * peer verification is enabled.
 *
 * No framework, no DB, no network. Run from the repo root:
 *
 *   php tests/panel_tls_verification_regression.php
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

function extractAssignedBool(string $source, string $variable): ?bool
{
    if (preg_match('/\$' . preg_quote($variable, '/') . '\s*=\s*(true|false)\s*;/i', $source, $match) !== 1) {
        return null;
    }

    return strtolower($match[1]) === 'true';
}

echo "== 1. Config templates default TLS verification to true ==\n";

$configTemplate = src('config.php');
check(
    'config.php declares $request_ssl_verify = true',
    extractAssignedBool($configTemplate, 'request_ssl_verify') === true
);
check(
    'config.php documents the self-signed-panel opt-out',
    stripos($configTemplate, 'set false only for self-signed panel certificates') !== false
);

$installer = src('install.sh');
check(
    'install.sh config heredoc (fresh install) declares $request_ssl_verify = true',
    substr_count($installer, '\$request_ssl_verify = true;') === 2,
    'occurrences=' . substr_count($installer, '\$request_ssl_verify = true;')
);
check(
    'install.sh documents the self-signed-panel opt-out in both config heredocs',
    substr_count(strtolower($installer), 'set false only for self-signed panel certificates') === 2,
    'occurrences=' . substr_count(strtolower($installer), 'set false only for self-signed panel certificates')
);

$checks = src('install/checks.php');
check(
    'install/checks.php generated config declares $request_ssl_verify = true',
    strpos($checks, '\$request_ssl_verify = true;') !== false
);
check(
    'install/checks.php generated config documents the self-signed-panel opt-out',
    stripos($checks, 'set false only for self-signed panel certificates') !== false
);

echo "\n== 2. Panel request code uses the configured flag, never an unconditional false ==\n";

$functionSource = src('function.php');
$outputlinkSource = '';
if (preg_match('/function\s+outputlink\s*\([^)]*\)\s*\{(.*?)\n\}/s', $functionSource, $match) === 1) {
    $outputlinkSource = $match[1];
}
check('function.php outputlink() body is extractable', $outputlinkSource !== '');

$panelSources = [
    'request.php' => src('request.php'),
    'function.php outputlink()' => $outputlinkSource,
    'panels/Api/wgmate.php' => src('panels/Api/wgmate.php'),
    'ibsng/Modules/IBSng.php' => src('ibsng/Modules/IBSng.php'),
];

foreach ($panelSources as $path => $source) {
    check(
        "{$path} defaults the flag to true when config is missing",
        strpos($source, "\$GLOBALS['request_ssl_verify'] ?? true") !== false
    );
    check(
        "{$path} sets CURLOPT_SSL_VERIFYPEER from the configured value",
        preg_match('/CURLOPT_SSL_VERIFYPEER\s*(?:=>|,)\s*\$sslVerify\b/', $source) === 1
    );
    check(
        "{$path} sets CURLOPT_SSL_VERIFYHOST to 2 when verification is enabled",
        preg_match('/CURLOPT_SSL_VERIFYHOST\s*(?:=>|,)\s*\$sslVerify\s*\?\s*2\s*:\s*0\b/', $source) === 1
    );
    check(
        "{$path} logs once when verification is explicitly disabled",
        strpos($source, 'request_ssl_verify_warned') !== false
        && strpos($source, 'error_log(') !== false
    );
    check(
        "{$path} has no unconditional VERIFYPEER/VERIFYHOST false",
        preg_match('/CURLOPT_SSL_VERIFY(?:PEER|HOST)\s*(?:=>|,)\s*(?:false|0)\b/i', $source) !== 1,
        'unconditional false found'
    );
}

echo "\n== 3. Independent nowPayments verification settings are preserved ==\n";

check(
    'nowPayments still verifies the peer (VERIFYPEER => 1)',
    strpos($functionSource, 'CURLOPT_SSL_VERIFYPEER => 1') !== false
);
check(
    'nowPayments still verifies the host (VERIFYHOST => 2)',
    strpos($functionSource, 'CURLOPT_SSL_VERIFYHOST => 2') !== false
);

echo "\n== 4. Warning is throttled to once per request ==\n";

foreach ($panelSources as $path => $source) {
    check(
        "{$path} guards the warning with the per-request flag",
        preg_match(
            '/!\$sslVerify\s*&&\s*empty\(\$GLOBALS\[\'request_ssl_verify_warned\'\]\)/',
            $source
        ) === 1
    );
}

echo "\n== 5. Certificate failures are reported, not silently swallowed ==\n";

$requestSource = src('request.php');
foreach (['request.php' => $requestSource, 'function.php' => $functionSource] as $path => $source) {
    check(
        "{$path} detects curl certificate failures (errno 60 or SSL certificate message)",
        strpos($source, 'curl_errno(') !== false
        && strpos($source, '$errno !== 60') !== false
        && strpos($source, "stripos(\$error, 'SSL certificate')") !== false
    );
    check(
        "{$path} tells the admin how to fix an untrusted panel certificate",
        strpos($source, 'TLS certificate is not trusted. Fix the certificate, or set $request_ssl_verify = false in config.php ONLY if the panel uses a self-signed certificate.') !== false
    );
    check(
        "{$path} reports the certificate problem once per request",
        strpos($source, 'panel_tls_notified') !== false
    );
}
check(
    'outputlink reports certificate failures from curl',
    strpos($outputlinkSource, 'mirzaPanelTlsFailure($text, curl_errno($ch), curl_error($ch))') !== false
);
check(
    'request.php reports certificate failures from curl',
    strpos($requestSource, 'mirzaPanelTlsFailure($this->url, $curlErrno, $error)') !== false
);

echo "\n----------------------------------------\n";
echo "Passed: {$passed}  Failed: {$failures}\n";

exit($failures === 0 ? 0 : 1);
