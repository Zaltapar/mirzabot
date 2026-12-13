<?php
/**
 * Regression tests for sensitive-data redaction in update() logging and for
 * the storage directory deny-all rule.
 *
 * Standalone: no DB, no network, no real secrets. Run from the repo root:
 *
 *   php tests/update_log_redaction_regression.php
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

$functionSrc = (string) @file_get_contents($repoRoot . '/function.php');

echo "== 1. update() log redaction covers all required sensitive fields ==\n";
$requiredSensitiveFields = [
    'password',
    'token',
    'bot_token',
    'password_panel',
    'secret_code',
    'secret',
    'webhook_secret',
    'api_key',
    'apikey',
    'private_key',
    'hash',
    'auth',
    'authorization',
    'datelogin',
    'oidc_client_secret',
];

$sensitiveBlock = '';
if (preg_match('/\$sensitiveFields\s*=\s*\[(.*?)\];/s', $functionSrc, $match) === 1) {
    $sensitiveBlock = $match[1];
}
$listedFields = [];
if ($sensitiveBlock !== '' && preg_match_all('/[\'"]([^\'"]+)[\'"]/', $sensitiveBlock, $listed) > 0) {
    $listedFields = $listed[1];
}
$normaliseFieldName = static function (string $name): string {
    return strtolower((string) preg_replace('/[^a-z0-9]+/i', '', $name));
};
$normalisedListed = array_map($normaliseFieldName, $listedFields);
$missingFields = [];
foreach ($requiredSensitiveFields as $requiredField) {
    if (!in_array($normaliseFieldName($requiredField), $normalisedListed, true)) {
        $missingFields[] = $requiredField;
    }
}
check(
    'sensitive list contains every required field',
    $missingFields === [],
    'missing=' . implode(',', $missingFields)
);

echo "\n== 2. update() logging redacts value and WHERE value ==\n";

// Stubs: update() must run without a real DB or the rest of function.php.
if (!function_exists('assertSqlIdentifier')) {
    function assertSqlIdentifier($name, $allowFieldExpr = false)
    {
        return true;
    }
}
if (!function_exists('normaliseUpdateValue')) {
    function normaliseUpdateValue($value)
    {
        return is_array($value) || is_object($value)
            ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : $value;
    }
}
if (!function_exists('ensureColumnExistsForUpdate')) {
    function ensureColumnExistsForUpdate($tableName, $fieldName, $valueSample = null)
    {
    }
}
if (!function_exists('clearSelectCache')) {
    function clearSelectCache($table = null)
    {
    }
}

class UpdateLogFakeStatement
{
    public function execute(array $params = []): bool
    {
        $GLOBALS['update_log_bound_params'][] = $params;
        return true;
    }
}

class UpdateLogFakePDO
{
    public function prepare($sql)
    {
        $GLOBALS['update_log_statements'][] = $sql;
        return new UpdateLogFakeStatement();
    }
}

$GLOBALS['pdo'] = new UpdateLogFakePDO();
$GLOBALS['user'] = ['step' => 'regression'];
$GLOBALS['update_log_bound_params'] = [];
$GLOBALS['update_log_statements'] = [];

$tmpLogDir = sys_get_temp_dir() . '/mirzabot_update_log_' . getmypid() . '_' . bin2hex(random_bytes(4));
if (!is_dir($tmpLogDir) && !mkdir($tmpLogDir, 0700, true) && !is_dir($tmpLogDir)) {
    check('temporary log directory can be created', false, $tmpLogDir);
    exit(1);
}
$tmpLogFile = $tmpLogDir . '/log.txt';

$updateFunction = '';
if (preg_match('/^function update\([^\n]*\n\{.*?^\}/ms', $functionSrc, $match) === 1) {
    // Keep the test hermetic: redirect the log path away from the repo.
    $updateFunction = str_replace("__DIR__ . '/storage'", var_export($tmpLogDir, true), $match[0]);
}
if ($updateFunction === '' || strpos($updateFunction, $tmpLogDir) === false) {
    check('update() is extractable from function.php', false, 'could not locate function');
} else {
    eval($updateFunction);

    $resetLog = static function () use ($tmpLogFile): void {
        @unlink($tmpLogFile);
    };
    $readLog = static function () use ($tmpLogFile): string {
        return (string) @file_get_contents($tmpLogFile);
    };
    // Sensitive SET field + sensitive WHERE field.
    $resetLog();
    update('botsaz', 'webhook_secret', 'dummy-webhook-value-alpha', 'bot_token', 'dummy-token-value-beta');
    $line = $readLog();
    check(
        'sensitive SET + sensitive WHERE: both redacted',
        strpos($line, 'botsaz_webhook_secret_[redacted]_bot_token_[redacted]_regression_') !== false
            && strpos($line, 'dummy-webhook-value-alpha') === false
            && strpos($line, 'dummy-token-value-beta') === false,
        'line=' . $line
    );

    // Sensitive SET field + non-sensitive WHERE field: WHERE value must also be redacted.
    $resetLog();
    update('botsaz', 'bot_token', 'dummy-token-value-gamma', 'username', 'dummy-username-delta');
    $line = $readLog();
    check(
        'sensitive SET + non-sensitive WHERE: both redacted',
        strpos($line, 'botsaz_bot_token_[redacted]_username_[redacted]_regression_') !== false
            && strpos($line, 'dummy-token-value-gamma') === false
            && strpos($line, 'dummy-username-delta') === false,
        'line=' . $line
    );

    // Non-sensitive SET field + sensitive WHERE field: both redacted.
    $resetLog();
    update('botsaz', 'status', 'dummy-status-epsilon', 'api_key', 'dummy-api-key-zeta');
    $line = $readLog();
    check(
        'non-sensitive SET + sensitive WHERE: both redacted',
        strpos($line, 'botsaz_status_[redacted]_api_key_[redacted]_regression_') !== false
            && strpos($line, 'dummy-status-epsilon') === false
            && strpos($line, 'dummy-api-key-zeta') === false,
        'line=' . $line
    );

    // Any field whose normalised name ends with `secret` is redacted by shape
    // (e.g. oidc_client_secret), even when it is not listed explicitly.
    $resetLog();
    update('setting', 'some_future_secret', 'dummy-shape-secret-iota', 'username', 'dummy-username-kappa');
    $line = $readLog();
    check(
        'shape rule: *_secret SET field is redacted even when unlisted',
        strpos($line, 'setting_some_future_secret_[redacted]') !== false
            && strpos($line, 'dummy-shape-secret-iota') === false,
        'line=' . $line
    );

    // CamelCase / mixed separators for the WHERE field.
    $resetLog();
    update('botsaz', 'status', 'dummy-status-eta', 'webhookSecret', 'dummy-secret-theta');
    $line = $readLog();
    check(
        'mixed-case sensitive WHERE field is redacted',
        strpos($line, 'botsaz_status_[redacted]_webhookSecret_[redacted]_regression_') !== false
            && strpos($line, 'dummy-status-eta') === false
            && strpos($line, 'dummy-secret-theta') === false,
        'line=' . $line
    );

    // Shape-based redaction: any normalised field ending in `secret` is
    // redacted even when it is not in the explicit list. oidc_client_secret
    // is the field that leaked in the paranoid review; a future *_secret
    // column must be covered by the same rule.
    $resetLog();
    update('setting', 'oidc_client_secret', 'dummy-oidc-secret-omega', 'name', 'oidc_client_secret');
    $line = $readLog();
    check(
        'oidc_client_secret is redacted on the value and WHERE sides',
        strpos($line, 'setting_oidc_client_secret_[redacted]_name_[redacted]_regression_') !== false
            && strpos($line, 'dummy-oidc-secret-omega') === false,
        'line=' . $line
    );

    // PaySetting.ValuePay holds gateway keys and webhook secrets: it must always
    // be redacted even when the setting name in WHERE looks harmless.
    $resetLog();
    update('PaySetting', 'ValuePay', 'dummy-gateway-key-xi', 'NamePay', 'walletaddress');
    $line = $readLog();
    check(
        'PaySetting.ValuePay always redacts the logged value and WHERE value',
        strpos($line, 'PaySetting_ValuePay_[redacted]_NamePay_[redacted]_regression_') !== false
        && strpos($line, 'dummy-gateway-key-xi') === false,
        'line=' . $line
    );

    // The WHERE value may be the setting name; sensitive names must redact the
    // whole line even when the SET field itself is not sensitive.
    $resetLog();
    update('PaySetting', 'status', 'dummy-status-omicron', 'NamePay', 'webhook_secret');
    $line = $readLog();
    check(
        'sensitive setting name in WHERE redacts the log line',
        strpos($line, 'PaySetting_status_[redacted]_NamePay_[redacted]_regression_') !== false
        && strpos($line, 'dummy-status-omicron') === false,
        'line=' . $line
    );

    $sensitiveWhereNames = [
        ['panel_api_key', 'dummy-status-pi', 'api_key'],
        ['service_secret', 'dummy-status-rho', 'secret'],
        ['bot_token', 'dummy-status-sigma', 'token'],
    ];
    foreach ($sensitiveWhereNames as [$whereName, $value, $label]) {
        $resetLog();
        update('PaySetting', 'status', $value, 'NamePay', $whereName);
        $line = $readLog();
        check(
            "sensitive setting name containing {$label} is redacted",
            strpos($line, 'PaySetting_status_[redacted]_NamePay_[redacted]_regression_') !== false
            && strpos($line, $value) === false,
            'line=' . $line
        );
    }

    // Array WHERE payloads are JSON-formatted for the log, but a sensitive
    // setting name inside them must still redact the line.
    $resetLog();
    update('PaySetting', 'status', 'dummy-status-tau', 'NamePay', ['setting' => 'webhook_secret']);
    $line = $readLog();
    check(
        'array WHERE value containing a sensitive setting name is redacted',
        strpos($line, 'PaySetting_status_[redacted]_NamePay_[redacted]_regression_') !== false
        && strpos($line, 'webhook_secret') === false,
        'line=' . $line
    );

    // Non-sensitive fields stay readable (no over-redaction).
    $resetLog();
    update('botsaz', 'status', 'dummy-status-iota', 'username', 'dummy-username-kappa');
    $line = $readLog();
    check(
        'non-sensitive SET + non-sensitive WHERE: values stay readable',
        strpos($line, 'botsaz_status_dummy-status-iota_username_dummy-username-kappa_regression_') !== false,
        'line=' . $line
    );

    // Null WHERE field/value must keep the existing empty-field log shape.
    $resetLog();
    update('botsaz', 'status', 'dummy-status-lambda', null, null);
    $line = $readLog();
    check(
        'null WHERE field/value do not change the empty-field log shape',
        strpos($line, 'botsaz_status_dummy-status-lambda___regression_') !== false,
        'line=' . $line
    );

    // Array WHERE values are formatted as JSON instead of triggering "Array" warnings.
    $resetLog();
    update('botsaz', 'status', 'dummy-status-mu', 'username', ['nested' => 'dummy-array-nu']);
    $line = $readLog();
    check(
        'array WHERE value is JSON-formatted and not the literal "Array"',
        strpos($line, 'username_{"nested":"dummy-array-nu"}_regression_') !== false
            && strpos($line, 'username_Array_') === false,
        'line=' . $line
    );

    // DB write behaviour must keep the original values.
    $expectedPairs = [
        ['webhook_secret', 'dummy-webhook-value-alpha', 'bot_token', 'dummy-token-value-beta'],
        ['bot_token', 'dummy-token-value-gamma', 'username', 'dummy-username-delta'],
        ['status', 'dummy-status-epsilon', 'api_key', 'dummy-api-key-zeta'],
        ['some_future_secret', 'dummy-shape-secret-iota', 'username', 'dummy-username-kappa'],
        ['status', 'dummy-status-eta', 'webhookSecret', 'dummy-secret-theta'],
        ['oidc_client_secret', 'dummy-oidc-secret-omega', 'name', 'oidc_client_secret'],
        ['ValuePay', 'dummy-gateway-key-xi', 'NamePay', 'walletaddress'],
        ['status', 'dummy-status-omicron', 'NamePay', 'webhook_secret'],
        ['status', 'dummy-status-pi', 'NamePay', 'panel_api_key'],
        ['status', 'dummy-status-rho', 'NamePay', 'service_secret'],
        ['status', 'dummy-status-sigma', 'NamePay', 'bot_token'],
        ['status', 'dummy-status-tau', 'NamePay', ['setting' => 'webhook_secret']],
        ['status', 'dummy-status-iota', 'username', 'dummy-username-kappa'],
        ['status', 'dummy-status-lambda', null, null],
        ['status', 'dummy-status-mu', 'username', ['nested' => 'dummy-array-nu']],
    ];
    $boundOk = true;
    foreach ($expectedPairs as $index => $pair) {
        $params = $GLOBALS['update_log_bound_params'][$index] ?? null;
        $expectedParams = $pair[2] === null ? [$pair[1]] : [$pair[1], $pair[3]];
        if ($params !== $expectedParams) {
            $boundOk = false;
            break;
        }
    }
    check('DB writes still bind the original (unredacted) values', $boundOk);

    @unlink($tmpLogFile);
    @rmdir($tmpLogDir);
}

echo "\n== 3. storage/.htaccess denies all direct access ==\n";
$storageHtaccess = (string) @file_get_contents($repoRoot . '/storage/.htaccess');
check(
    'Apache 2.4 deny-all is present',
    preg_match('/<IfModule\s+mod_authz_core\.c>\s*Require\s+all\s+denied\s*<\/IfModule>/i', $storageHtaccess) === 1
);
check(
    'Apache 2.2 deny-all fallback is present',
    preg_match('/<IfModule\s+!mod_authz_core\.c>\s*Order\s+allow,deny\s*Deny\s+from\s+all\s*<\/IfModule>/i', $storageHtaccess) === 1
);
$withoutGuardedDeny = (string) preg_replace('/<IfModule\s+mod_authz_core\.c>.*?<\/IfModule>/is', '', $storageHtaccess);
check(
    'every Require all denied is guarded for Apache 2.4/2.2 compatibility',
    stripos($withoutGuardedDeny, 'Require all denied') === false
);
check('existing directory-listing protection is preserved', strpos($storageHtaccess, 'Options -Indexes') !== false);
check(
    'existing error/log file protection is preserved',
    strpos($storageHtaccess, '^error_log$|\.log$|\.log\.[0-9]+$') !== false
);

echo "\n================ RESULT ================\n";
echo "Passed: {$passed}, Failed: {$failures}\n";
exit($failures === 0 ? 0 : 1);
