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

exit($fail === 0 ? 0 : 1);
