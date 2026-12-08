<?php
/**
 * Mini app shell.
 *
 * Reads the Vite manifest at runtime so a new build (new hashed assets) never
 * requires editing this file. During the rebuild phases the tester build lives
 * in app-next/ and is served only when ?next=1 is passed.
 */
$appRoot = __DIR__;
$requestedNext = isset($_GET['next']) && $_GET['next'] === '1';
$buildDir = $appRoot;
if ($requestedNext && is_dir($appRoot . '/../app-next')) {
    $buildDir = realpath($appRoot . '/../app-next') ?: $appRoot;
}

$manifest = [];
$manifestPath = $buildDir . '/manifest.json';
if (is_file($manifestPath)) {
    $decoded = json_decode((string) file_get_contents($manifestPath), true);
    if (is_array($decoded)) {
        $manifest = $decoded;
    }
}

$entry = null;
foreach ($manifest as $manifestEntry) {
    if (is_array($manifestEntry) && !empty($manifestEntry['isEntry'])) {
        $entry = $manifestEntry;
        break;
    }
}
if ($entry === null && isset($manifest['index.html']) && is_array($manifest['index.html'])) {
    $entry = $manifest['index.html'];
}

// Absolute base so deep-linked routes (/app/services/x) still load assets.
$scriptName = (string) ($_SERVER['SCRIPT_NAME'] ?? '/app/index.php');
$basePath = rtrim(str_replace('\\', '/', dirname($scriptName)), '/') . '/';
if ($requestedNext && $buildDir !== $appRoot) {
    $basePath = rtrim(dirname($basePath), '/') . '/app-next/';
}

$entryJs = is_array($entry) ? (string) ($entry['file'] ?? '') : '';
$entryCss = is_array($entry) ? ($entry['css'] ?? []) : [];
$assetUrl = static function (string $file) use ($basePath): string {
    return htmlspecialchars($basePath . ltrim($file, '/'), ENT_QUOTES, 'UTF-8');
};
$version = trim((string) @file_get_contents($appRoot . '/version'));
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
    <meta name="theme-color" content="#0b1220" />
    <meta name="color-scheme" content="light dark" />
    <meta name="description" content="ZaltiVPN mini app for managing VPN services and purchases in Telegram." />
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect width='32' height='32' rx='8' fill='%230b1220'/%3E%3Cpath d='M16 5.5 24.9 9v6.4c0 5.4-3.6 9-8.9 10.5-5.3-1.5-8.9-5.1-8.9-10.5V9Z' fill='none' stroke='%2360a5fa' stroke-width='1.8' stroke-linejoin='round'/%3E%3Ccircle cx='16' cy='19.4' r='1.5' fill='%2360a5fa'/%3E%3Cpath d='M12.7 16.1a4.7 4.7 0 0 1 6.6 0M10.4 13.6a8.1 8.1 0 0 1 11.2 0' fill='none' stroke='%2360a5fa' stroke-width='1.8' stroke-linecap='round'/%3E%3C/svg%3E" />
    <title>ZaltiVPN Miniapp</title>
    <script src="<?= $assetUrl('js/telegram-web-app.js') ?>" defer></script>
    <?php if ($entryJs !== ''): ?>
    <script type="module" crossorigin src="<?= $assetUrl($entryJs) ?>"></script>
    <?php foreach ((array) $entryCss as $cssFile): ?>
    <link rel="stylesheet" crossorigin href="<?= $assetUrl((string) $cssFile) ?>">
    <?php endforeach; ?>
    <?php else: ?>
    <style>body{font-family:system-ui;background:#0b1220;color:#e5e7eb;display:grid;place-items:center;min-height:100vh;margin:0}main{text-align:center;padding:24px}</style>
    <?php endif; ?>
  </head>
  <body>
    <div id="root"></div>
    <?php if ($entryJs === ''): ?>
    <main>
      <h1>ZaltiVPN Miniapp</h1>
      <p>No build found<?= $version !== '' ? ' (version ' . htmlspecialchars($version, ENT_QUOTES, 'UTF-8') . ')' : '' ?>.</p>
    </main>
    <?php endif; ?>
  </body>
</html>
