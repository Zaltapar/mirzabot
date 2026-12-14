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
    <meta name="theme-color" content="#FFFFFF" />
    <meta name="theme-color" media="(prefers-color-scheme: dark)" content="#141310" />
    <meta name="color-scheme" content="light dark" />
    <meta name="description" content="ZaltiVPN mini app for managing VPN services and purchases in Telegram." />
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect width='32' height='32' rx='8' fill='%23F5E303'/%3E%3Cpath d='M24.5 17 C24.4 14.9 25.5 13.9 26.9 14.1 C28.5 14.35 29.3 16 29.1 18.25 C28.9 21 27.25 23.25 24.25 24.25 C20 25.5 12 25.25 7.75 23.75 C5.25 22.65 4.1 20.25 4.4 17.6' fill='none' stroke='%231C1B20' stroke-width='2.2' stroke-linecap='round' stroke-linejoin='round'/%3E%3Cpath d='M26.05 10.45 L29.15 7.55 L30.15 11.8 Z' fill='%231C1B20' stroke='%231C1B20' stroke-width='0.7' stroke-linejoin='round'/%3E%3Cpath d='M4 19.75 C3.3 15 3.8 10 7.75 6.6 C13 4.65 21.5 4.9 25.5 6.75 C26.4 7.6 27.4 8.8 28.6 10.1' fill='none' stroke='%231C1B20' stroke-width='2.2' stroke-linecap='round' stroke-linejoin='round'/%3E%3Cpath d='M10.5 9.25 H22.25 L12.75 19.75 H21.5' fill='none' stroke='%231C1B20' stroke-width='3.2' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E" />
    <title>ZaltiVPN Miniapp</title>
    <script src="<?= $assetUrl('js/telegram-web-app.js') ?>" defer></script>
    <?php if ($entryJs !== ''): ?>
    <script type="module" crossorigin src="<?= $assetUrl($entryJs) ?>"></script>
    <?php foreach ((array) $entryCss as $cssFile): ?>
    <link rel="stylesheet" crossorigin href="<?= $assetUrl((string) $cssFile) ?>">
    <?php endforeach; ?>
    <?php else: ?>
    <style>body{font-family:system-ui;background:#FFFFFF;color:#1C1B20;display:grid;place-items:center;min-height:100vh;margin:0}main{text-align:center;padding:24px}</style>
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
