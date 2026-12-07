<?php
/**
 * Mini app asset regression.
 *
 * Guarantees the served app/ tree is a complete, self-consistent Vite build:
 * the runtime manifest resolves to files that actually exist, the PHP shell
 * stays dynamic and protected files survive rebuilds, and app/assets/ holds no
 * stale hashed bundles from earlier builds.
 */
$root = dirname(__DIR__);
$appDir = $root . '/app';
$fail = 0;

function check(string $name, bool $ok, string $detail = ''): void {
    global $fail;
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $name . ($detail !== '' ? ' (' . $detail . ')' : '') . "\n";
    if (!$ok) { $fail++; }
}
function src(string $path): string {
    $content = @file_get_contents($path);
    return $content === false ? '' : $content;
}

// --- Runtime manifest ---
$manifestPath = $appDir . '/manifest.json';
check('app/manifest.json exists', is_file($manifestPath));
$manifest = json_decode(src($manifestPath), true);
check('app/manifest.json is a valid manifest object', is_array($manifest) && $manifest !== []);

$referenced = [];
$entry = null;
foreach ((array) $manifest as $manifestEntry) {
    if (!is_array($manifestEntry)) {
        continue;
    }
    if (isset($manifestEntry['file']) && is_string($manifestEntry['file'])) {
        $referenced[] = $manifestEntry['file'];
    }
    foreach (['css', 'assets'] as $key) {
        foreach ((array) ($manifestEntry[$key] ?? []) as $file) {
            if (is_string($file)) {
                $referenced[] = $file;
            }
        }
    }
    if ($entry === null && !empty($manifestEntry['isEntry'])) {
        $entry = $manifestEntry;
    }
}
if ($entry === null && isset($manifest['index.html']) && is_array($manifest['index.html'])) {
    $entry = $manifest['index.html'];
}
$referenced = array_values(array_unique($referenced));

check('manifest has an entry chunk', is_array($entry) && isset($entry['file']));
check('manifest references at least one hashed file', $referenced !== []);

$missing = [];
$unsafe = [];
foreach ($referenced as $rel) {
    if (strpos($rel, '..') !== false || strpos($rel, "\0") !== false || $rel === '' || $rel[0] === '/') {
        $unsafe[] = $rel;
        continue;
    }
    if (!is_file($appDir . '/' . $rel)) {
        $missing[] = $rel;
    }
}
check('every manifest-referenced file exists under app/', $missing === [], implode(', ', $missing));
check('manifest references only relative paths inside app/', $unsafe === [], implode(', ', $unsafe));

// --- The PHP shell renders the manifest entry ---
$renderShell = static function (string $appDir): string {
    $_SERVER['SCRIPT_NAME'] = '/app/index.php';
    unset($_GET['next']);
    ob_start();
    include $appDir . '/index.php';
    return (string) ob_get_clean();
};
$html = $renderShell($appDir);
$entryFile = is_array($entry) ? (string) ($entry['file'] ?? '') : '';
check('app/index.php resolves the manifest entry', $entryFile !== '' && strpos($html, $entryFile) !== false);
check('app/index.php renders the telegram-web-app shim', strpos($html, 'js/telegram-web-app.js') !== false);
$entryCss = is_array($entry) ? (array) ($entry['css'] ?? []) : [];
$cssOk = true;
foreach ($entryCss as $cssFile) {
    if (strpos($html, (string) $cssFile) === false) { $cssOk = false; }
}
check('app/index.php links the entry stylesheets', $cssOk);
check('app/index.php does not fall back to the "No build found" page', strpos($html, 'No build found') === false);

// --- Protected files survive rebuilds ---
foreach (['index.php', '.htaccess', 'version', 'js/telegram-web-app.js'] as $protected) {
    check('app/' . $protected . ' still exists', is_file($appDir . '/' . $protected));
}
$version = trim(src($appDir . '/version'));
check('app/version is a released semver', preg_match('/^\d+\.\d+\.\d+$/', $version) === 1, $version);
check('app/version is at least 1.0.0', $version !== '' && version_compare($version, '1.0.0', '>='));

// --- The shell stays dynamic (no hashed filenames baked in) ---
$shell = src($appDir . '/index.php');
check(
    'app/index.php contains no hardcoded hashed asset filenames',
    preg_match('/[A-Za-z0-9_.-]+-[A-Za-z0-9_-]{8}\.(?:js|css|woff2?|ttf|eot|svg|png|jpe?g|webp|gif|ico)/', $shell) !== 1
);
$leaked = [];
foreach ($referenced as $rel) {
    $base = basename($rel);
    if ($base !== '' && strpos($shell, $base) !== false) {
        $leaked[] = $base;
    }
}
check('app/index.php does not mention any current manifest asset', $leaked === [], implode(', ', $leaked));

// --- Reproducible source build ---
$packageJson = json_decode(src($root . '/app-src/package.json'), true);
$scripts = is_array($packageJson) ? (array) ($packageJson['scripts'] ?? []) : [];
check('app-src/package-lock.json is committed', is_file($root . '/app-src/package-lock.json'));
check('app-src defines the tester build script', isset($scripts['build']));
check('app-src defines build:app', isset($scripts['build:app']));
check(
    'build:app builds to a temp dir and installs via the preserve-safe script',
    isset($scripts['build:app'])
        && strpos((string) $scripts['build:app'], 'app-build-tmp') !== false
        && strpos((string) $scripts['build:app'], 'install-app-build.mjs') !== false
);
check(
    'build:app never builds directly into app/',
    isset($scripts['build:app'])
        && preg_match('/--outDir(?:=|\s+)\.\.\/app(?:\/|\s|$)/', (string) $scripts['build:app']) !== 1
);
check('the install script exists', is_file($root . '/app-src/scripts/install-app-build.mjs'));

// --- No stale hashed bundles in app/assets/ ---
$stale = [];
$assetsDir = $appDir . '/assets';
foreach (is_dir($assetsDir) ? (scandir($assetsDir) ?: []) : [] as $name) {
    if ($name === '.' || $name === '..' || $name === '.htaccess') {
        continue;
    }
    if (!in_array('assets/' . $name, $referenced, true) || !is_file($assetsDir . '/' . $name)) {
        $stale[] = $name;
    }
}
check('app/assets/ has no files unreferenced by the manifest', $stale === [], implode(', ', $stale));

echo $fail === 0 ? "\nALL MINIAPP ASSET CHECKS PASSED\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
