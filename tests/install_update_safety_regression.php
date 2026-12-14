<?php
/**
 * Regression tests for the `mirza update` safety net in install.sh.
 *
 * Static checks only: no root, no database, no network. Run from the repo root:
 *
 *   php tests/install_update_safety_regression.php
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

function extract_function(string $source, string $name): string
{
    $quoted = preg_quote($name, '/');
    if (preg_match('/^function\s+' . $quoted . '\(\)\s*\{.*?^\}/ms', $source, $m) === 1) {
        return $m[0];
    }
    if (preg_match('/^' . $quoted . '\(\)\s*\{.*?^\}/ms', $source, $m) === 1) {
        return $m[0];
    }
    return '';
}

function position(string $haystack, string $needle, int $offset = 0)
{
    $pos = strpos($haystack, $needle, $offset);
    return $pos === false ? null : $pos;
}

function before($first, $second): bool
{
    return $first !== null && $second !== null && $first < $second;
}

$installSrc = (string) @file_get_contents($repoRoot . '/install.sh');
$updateFn = extract_function($installSrc, 'update_bot');
$dbDumpFn = extract_function($installSrc, 'preupdate_db_dump');
$fileBackupFn = extract_function($installSrc, 'backup_bot_files');
$fileRestoreFn = extract_function($installSrc, 'restore_bot_runtime_files');
$vpnbotBackupFn = extract_function($installSrc, 'backup_vpnbots');
$pruneFn = extract_function($installSrc, 'prune_preupdate_snapshots');

echo "== 0. update_bot and its safety helpers are present ==\n";
check('install.sh is readable', $installSrc !== '');
check('update_bot() is extractable', $updateFn !== '');
check('preupdate_db_dump() is extractable', $dbDumpFn !== '');
check('backup_bot_files() is extractable', $fileBackupFn !== '');
check('restore_bot_runtime_files() is extractable', $fileRestoreFn !== '');
check('backup_vpnbots() is extractable', $vpnbotBackupFn !== '');
check('prune_preupdate_snapshots() is extractable', $pruneFn !== '');

echo "\n== 1. Database dump happens before the wipe and before migrations ==\n";
$dumpCall = position($updateFn, 'preupdate_db_dump');
$wipe = position($updateFn, 'sudo rm -rf "$BOT_DIR"');
$migration = position($updateFn, 'php table.php');
check('update_bot calls preupdate_db_dump', $dumpCall !== null);
check(
    'database dump runs before the destructive rm -rf "$BOT_DIR"',
    before($dumpCall, $wipe),
    'dump=' . var_export($dumpCall, true) . ' wipe=' . var_export($wipe, true)
);
check(
    'database dump runs before table.php migrations',
    before($dumpCall, $migration),
    'dump=' . var_export($dumpCall, true) . ' migration=' . var_export($migration, true)
);
check(
    'dump target is a timestamped /root path',
    strpos($updateFn, 'DB_BACKUP_FILE="/root/mirzapro_preupdate_') !== false
);
check(
    'dump uses --single-transaction --routines --triggers --no-tablespaces',
    strpos($dbDumpFn, '--single-transaction') !== false
        && strpos($dbDumpFn, '--routines') !== false
        && strpos($dbDumpFn, '--triggers') !== false
        && strpos($dbDumpFn, '--no-tablespaces') !== false
);
check(
    'dump forces utf8mb4 and hex-encodes blobs',
    strpos($dbDumpFn, '--default-character-set=utf8mb4') !== false
        && strpos($dbDumpFn, '--hex-blob') !== false
);
check(
    'host:port is split into -h and -P',
    strpos($dbDumpFn, 'dbport=') !== false
        && strpos($dbDumpFn, '${dbhost%:*}') !== false
        && strpos($dbDumpFn, '${dbhost##*:}') !== false
        && strpos($dbDumpFn, 'port_args=(-P "$dbport")') !== false
);
check(
    'port split only applies to a numeric suffix (socket/path kept intact)',
    preg_match('/\*\[0-9\]\+\$|=\~ \^\[0-9\]\+\$/', $dbDumpFn) === 1
);
check('dump reads credentials from the live config.php', strpos($dbDumpFn, 'config="$1"') !== false
    && strpos($dbDumpFn, '^\$dbname') !== false
    && strpos($dbDumpFn, '^\$usernamedb') !== false
    && strpos($dbDumpFn, '^\$passworddb') !== false);
check(
    'password is passed via MYSQL_PWD, never on the mysqldump command line',
    strpos($dbDumpFn, 'MYSQL_PWD="$dbpass" mysqldump') !== false
        && preg_match('/mysqldump[^\n]*-p/', $dbDumpFn) !== 1
);
check(
    'password is never echoed',
    preg_match('/echo[^\n]*\$dbpass/', $dbDumpFn) !== 1
);
check(
    'missing mysqldump is detected and aborts with a clear message',
    strpos($updateFn, 'command -v mysqldump') !== false
        && strpos($updateFn, 'mysqldump is not installed') !== false
);
$dumpAbort = position($updateFn, 'Database backup failed');
$dumpReturn = $dumpAbort === null ? null : position($updateFn, 'return 1', $dumpAbort);
check(
    'a failed dump aborts the update instead of continuing',
    before($dumpAbort, $wipe) && before($dumpReturn, $wipe),
    'abort=' . var_export($dumpAbort, true) . ' return=' . var_export($dumpReturn, true)
);

echo "\n== 2. Full bot-dir backup under /root and runtime state restore ==\n";
$fileBackupCall = position($updateFn, 'backup_bot_files');
check('update_bot backs up the bot directory', $fileBackupCall !== null);
check(
    'file backup runs before the destructive rm -rf "$BOT_DIR"',
    before($fileBackupCall, $wipe),
    'backup=' . var_export($fileBackupCall, true) . ' wipe=' . var_export($wipe, true)
);
check(
    'file backup target is a timestamped /root path',
    strpos($updateFn, 'FILE_BACKUP="/root/mirzapro_preupdate_files_') !== false
);
check(
    'file backup copies the whole tree (cp -a "$src/.")',
    strpos($fileBackupFn, 'cp -a "$src/." "$dest/"') !== false
);
check(
    'vendor/ is kept so the rollback copy can bootstrap',
    strpos($fileBackupFn, 'rm -rf') === false
        && strpos($fileBackupFn, 'vendor') !== false
);
check(
    'free-space check uses df -Pk and requires 2x the bot size',
    strpos($updateFn, 'df -Pk /root') !== false
        && strpos($updateFn, 'du -sk "$BOT_DIR"') !== false
        && strpos($updateFn, 'required_kb=$((bot_size_kb * 2))') !== false
);
check(
    'insufficient free space aborts with a clear message',
    strpos($updateFn, 'Not enough free space under /root') !== false
);
check(
    'old rollback snapshots are pruned to the newest three',
    strpos($pruneFn, 'sort -ru') !== false
        && strpos($pruneFn, '[ "$i" -le 3 ]') !== false
        && strpos($pruneFn, 'rm -rf "/root/mirzapro_preupdate_') !== false
);
check(
    'pruning runs at the start, before the new backup',
    before(position($updateFn, 'prune_preupdate_snapshots'), $fileBackupCall)
);
$restoreCall = position($updateFn, 'restore_bot_runtime_files');
check('update_bot restores runtime files after deploying', $restoreCall !== null && $restoreCall > $wipe);
check(
    'restore preserves storage/ including its files',
    strpos($fileRestoreFn, '$backup/storage') !== false
        && strpos($fileRestoreFn, 'cp -a "$entry" "$bot/storage/"') !== false
);
check(
    'restore preserves api/hash.txt when present',
    strpos($fileRestoreFn, '$backup/api/hash.txt') !== false
        && strpos($fileRestoreFn, '$bot/api/hash.txt') !== false
);
check(
    'restore preserves images.jpg and custom.jpg',
    strpos($fileRestoreFn, 'images.jpg') !== false
        && strpos($fileRestoreFn, 'custom.jpg') !== false
);
check(
    'release storage/.htaccess is kept while old runtime files are restored',
    strpos($fileRestoreFn, '= ".htaccess"') !== false
        && strpos($fileRestoreFn, 'continue') !== false
);
check(
    'root .htaccess is not overwritten from the backup',
    strpos($fileRestoreFn, '$bot/.htaccess') === false
);
check(
    'config.php and lang/override handling are kept',
    strpos($updateFn, 'TEMP_CONFIG="/root/mirzapro_config_backup.php"') !== false
        && strpos($updateFn, 'LANG_OVERRIDE_BACKUP="/root/mirzapro_lang_override_backup"') !== false
);
check(
    'runtime restore failure aborts with backup paths shown',
    ($restoreFail = position($updateFn, 'Failed to restore storage/runtime files')) !== null
        && position($updateFn, '${FILE_BACKUP}', $restoreFail) !== null
        && position($updateFn, '${DB_BACKUP_FILE}', $restoreFail) !== null
);

echo "\n== 3. vpnbot backup is stable and private ==\n";
check(
    'VPNBOT_BACKUP lives under /root',
    preg_match('/^VPNBOT_BACKUP="\/root\/[^"]*"/m', $installSrc) === 1
);
check(
    'VPNBOT_BACKUP no longer lives under /tmp',
    strpos($installSrc, 'VPNBOT_BACKUP="/tmp/') === false
);
check('vpnbot backup uses umask 077', strpos($vpnbotBackupFn, 'umask 077') !== false);
check('vpnbot backup dir is chmod 700', strpos($vpnbotBackupFn, 'chmod 700') !== false);
$staleCleanup = position($updateFn, 'rm -rf "$VPNBOT_BACKUP"');
$vpnbotBackupCall = position($updateFn, 'backup_vpnbots');
check(
    'stale vpnbot backup is cleaned before backing up',
    before($staleCleanup, $vpnbotBackupCall),
    'cleanup=' . var_export($staleCleanup, true) . ' backup=' . var_export($vpnbotBackupCall, true)
);
check(
    'vpnbot instance count check is kept',
    strpos($updateFn, '_vpnbot_live=') !== false
        && strpos($updateFn, '_vpnbot_bak=') !== false
        && strpos($updateFn, 'if [ "$_vpnbot_live" -gt 0 ] && [ "$_vpnbot_bak" -lt "$_vpnbot_live" ]') !== false
);

echo "\n== 4. Migrations run loudly and never report success on failure ==\n";
check(
    'CLI migration runs php table.php inside BOT_DIR',
    strpos($updateFn, 'cd "$BOT_DIR" && php table.php') !== false
);
check(
    'migration has no https curl fallback; missing PHP CLI fails loudly',
    strpos($updateFn, 'cd "$BOT_DIR" && php table.php') !== false
        && strpos($updateFn, 'https://$URL_PATH/table.php') === false
        && strpos($updateFn, 'PHP CLI is unavailable') !== false
        && strpos($updateFn, 'migration_rc=1') !== false
        && strpos($updateFn, '[ "$migration_ok" -ne 1 ]') !== false
);
check(
    'old silent curl migration is gone',
    strpos($updateFn, "curl -s 'https://\$URL_PATH/table.php'") === false
        && strpos($updateFn, 'Setup script execution failed') === false
);
check(
    'migration exit code and [db: errors are both checked',
    strpos($updateFn, 'migration_rc=$?') !== false
        && strpos($updateFn, '*\'[db:\'*') !== false
        && strpos($updateFn, '[ "$migration_rc" -ne 0 ]') !== false
);
check(
    'Fatal error / Parse error / Uncaught / SQLSTATE[ also fail the migration',
    strpos($updateFn, "*'Fatal error'*") !== false
        && strpos($updateFn, "*'Parse error'*") !== false
        && strpos($updateFn, "*'Uncaught'*") !== false
        && strpos($updateFn, "*'SQLSTATE['*") !== false
);
$migrationFail = position($updateFn, 'Database migration failed');
$migrationReturn = $migrationFail === null ? null : position($updateFn, 'return 1', $migrationFail);
$successMsg = position($updateFn, 'updated to latest version successfully');
check(
    'migration failure returns before the success message',
    $migrationFail !== null && $successMsg !== null
        && before($migrationFail, $successMsg)
        && before($migrationReturn, $successMsg),
    'failure=' . var_export($migrationFail, true)
        . ' return=' . var_export($migrationReturn, true)
        . ' success=' . var_export($successMsg, true)
);
check(
    'migration failure tells the user how to restore the DB dump',
    $migrationFail !== null
        && position($updateFn, 'To restore the previous database', $migrationFail) !== null
        && position($updateFn, '${DB_BACKUP_FILE}', $migrationFail) !== null
);
check(
    'migration failure tells the user how to restore the file backup',
    $migrationFail !== null
        && position($updateFn, 'To restore the previous files', $migrationFail) !== null
        && position($updateFn, '${FILE_BACKUP}', $migrationFail) !== null
);

echo "\n== 5. import / Free->Pro schema updates are loud too ==\n";
$importFn = extract_function($installSrc, 'import_bot');
$migrateProFn = extract_function($installSrc, 'migrate_to_pro');
check('import_bot() is extractable', $importFn !== '');
check('migrate_to_pro() is extractable', $migrateProFn !== '');
check(
    'import path no longer swallows table.php failure',
    strpos($importFn, "curl -s 'https://\${DOMAIN_NAME}/table.php' > /dev/null") === false
);
check(
    'import path runs table.php via local CLI and checks the exit code',
    strpos($importFn, 'php table.php 2>&1) || table_rc=$?') !== false
        && strpos($importFn, 'PHP CLI unavailable') !== false
        && strpos($importFn, '[ "$table_rc" -ne 0 ]') !== false
        && strpos($importFn, 'Database table update failed after import') !== false
        && strpos($importFn, '/table.php"') === false
);
check(
    'import path scans the body for [db: / Fatal / SQLSTATE markers',
    strpos($importFn, "*'[db:'*") !== false
        && strpos($importFn, "*'Fatal error'*") !== false
        && strpos($importFn, "*'SQLSTATE['*") !== false
);
check(
    'Free->Pro path no longer discards table.php output',
    strpos($migrateProFn, 'curl -k "https://${DOMAIN_NAME}/table.php" > /dev/null 2>&1') === false
);
check(
    'Free->Pro path runs table.php via local CLI and checks the exit code',
    strpos($migrateProFn, 'cd "$NEW_BOT_DIR" && php table.php') !== false
        && strpos($migrateProFn, 'table_rc=$?') !== false
        && strpos($migrateProFn, 'PHP CLI unavailable') !== false
        && strpos($migrateProFn, '[ "$table_rc" -ne 0 ]') !== false
        && strpos($migrateProFn, 'Database table update FAILED') !== false
        && strpos($migrateProFn, '/table.php"') === false
);
check(
    'Free->Pro path scans the body for [db: / Fatal / SQLSTATE markers',
    strpos($migrateProFn, "*'[db:'*") !== false
        && strpos($migrateProFn, "*'Fatal error'*") !== false
        && strpos($migrateProFn, "*'SQLSTATE['*") !== false
);

echo "\n================ RESULT ================\n";
echo "Passed: {$passed}, Failed: {$failures}\n";
exit($failures === 0 ? 0 : 1);
