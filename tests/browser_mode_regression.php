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

exit($fail === 0 ? 0 : 1);
