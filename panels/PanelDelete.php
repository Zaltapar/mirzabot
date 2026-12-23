<?php
/**
 * Shared engine for deleting a panel with its invoices and dependents.
 * Consumed by the bot FSM (admin.php) and the miniapp (api/miniapp.php).
 * Uses direct prepared statements only - never the cached select()/update()
 * helpers - and never request globals.
 */

require_once __DIR__ . '/PanelMigrator.php';

const PANEL_DELETE_BACKUP_SUBDIR = 'storage/backup/panel-delete';

// Same sets as cronbot/cleanup_unused.php (pinned by tests/panel_delete_regression.php).
const PANEL_DELETE_LIVE_INVOICE_STATUSES = [
    'active', 'sendedwarn', 'send_on_hold', 'end_of_time', 'end_of_volume',
];
const PANEL_DELETE_TERMINAL_SERVICE_STATUSES = [
    'paid', 'failed', 'expire', 'expired', 'removed', 'done', 'success',
    'successful', 'completed', 'disable', 'disabled', 'cancelled', 'canceled',
];

/** Normalize invoice.time_sell; must stay identical to mini_invoice_time_ts(). */
function panelDeleteInvoiceTimeTs($value): ?int
{
    $raw = trim((string) $value);
    if ($raw === '') {
        return null;
    }
    $ts = ctype_digit($raw) ? (int) $raw : strtotime($raw);
    return ($ts === false || $ts <= 0) ? null : (int) $ts;
}

function panelDeleteServiceTimeDays($value): int
{
    $raw = trim((string) $value);
    return ctype_digit($raw) ? (int) $raw : 0;
}

/**
 * Time-based liveness. Conservative: unknown time or unlimited time counts
 * as live, so an uncertain invoice is migrated instead of deleted.
 */
function panelDeleteInvoiceLiveByTime(array $invoice, int $now): bool
{
    $status = strtolower(trim((string) ($invoice['Status'] ?? '')));
    if (!in_array($status, PANEL_DELETE_LIVE_INVOICE_STATUSES, true)) {
        return false;
    }
    $soldAt = panelDeleteInvoiceTimeTs($invoice['time_sell'] ?? null);
    if ($soldAt === null) {
        return true;
    }
    $days = panelDeleteServiceTimeDays($invoice['Service_time'] ?? null);
    if ($days <= 0) {
        return true;
    }
    return $soldAt + $days * 86400 > $now;
}

/**
 * Remaining traffic in bytes, or null when the panel did not answer or the
 * plan is unlimited. A null never counts as live traffic: time decides then.
 */
function panelDeleteTrafficRemaining($panelUser): ?int
{
    if (!is_array($panelUser) || ($panelUser['status'] ?? '') === 'Unsuccessful') {
        return null;
    }
    if (!isset($panelUser['data_limit']) || !is_numeric($panelUser['data_limit']) || (int) $panelUser['data_limit'] <= 0) {
        return null;
    }
    $used = is_numeric($panelUser['used_traffic'] ?? null) ? (int) $panelUser['used_traffic'] : 0;
    return max(0, (int) $panelUser['data_limit'] - $used);
}

function panelDeleteBackupDir(): string
{
    return dirname(__DIR__) . '/' . PANEL_DELETE_BACKUP_SUBDIR;
}

function panelDeleteBackupWritable(): bool
{
    $probe = panelDeleteBackupDir();
    while (!is_dir($probe) && dirname($probe) !== $probe) {
        $probe = dirname($probe);
    }
    return is_dir($probe) && is_writable($probe);
}

/** Escape a value for LIKE ... ESCAPE '!'. */
function panelDeleteEscapeLike(string $value): string
{
    return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
}

/**
 * Write a targeted SQL dump plus sha256 manifest for exactly the rows that
 * will be deleted. Files are 0600 inside a 0700 directory; nothing is
 * returned except base names, counts and the hash.
 *
 * @param array $tables ['table' => ['columns' => string[], 'rows' => array<int,array>]]
 * @param array $meta   ['panel_id'=>int,'panel_name'=>string,'actor_id'=>string]
 */
function panelDeleteWriteBackup($pdo, string $backupDir, array $tables, array $meta): array
{
    if (!is_dir($backupDir) && !@mkdir($backupDir, 0700, true) && !is_dir($backupDir)) {
        throw new RuntimeException('backup directory is not writable');
    }
    @chmod($backupDir, 0700);
    $base = 'panel_delete_' . (int) ($meta['panel_id'] ?? 0) . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
    $sqlPath = $backupDir . '/' . $base . '.sql';
    $manifestPath = $backupDir . '/' . $base . '.manifest.json';
    $tmpPath = $sqlPath . '.tmp';
    $oldUmask = umask(0077);
    $handle = @fopen($tmpPath, 'wb');
    umask($oldUmask);
    if ($handle === false) {
        throw new RuntimeException('backup file is not writable');
    }
    @chmod($tmpPath, 0600);
    $hash = hash_init('sha256');
    $write = static function (string $chunk) use ($handle, $hash): void {
        $length = strlen($chunk);
        $offset = 0;
        while ($offset < $length) {
            $n = fwrite($handle, substr($chunk, $offset));
            if ($n === false || $n === 0) {
                throw new RuntimeException('backup write failed');
            }
            $offset += $n;
        }
        hash_update($hash, $chunk);
    };
    $counts = [];
    try {
        $header = "-- mirza panel delete backup\n-- panel_id: " . (int) ($meta['panel_id'] ?? 0)
            . "\n-- created_at: " . date('Y-m-d H:i:s') . "\nSET NAMES utf8mb4;\n\n";
        $write($header);
        foreach ($tables as $table => $spec) {
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $table)) {
                throw new RuntimeException('invalid backup table');
            }
            $columns = array_values(array_map('strval', (array) ($spec['columns'] ?? [])));
            foreach ($columns as $column) {
                if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $column)) {
                    throw new RuntimeException('invalid backup column');
                }
            }
            $rows = (array) ($spec['rows'] ?? []);
            $counts[$table] = count($rows);
            if ($rows === []) {
                continue;
            }
            $columnList = '`' . implode('`,`', $columns) . '`';
            foreach (array_chunk($rows, 100) as $chunk) {
                $values = [];
                foreach ($chunk as $row) {
                    $cells = [];
                    foreach ($columns as $column) {
                        $cell = $row[$column] ?? null;
                        $cells[] = $cell === null ? 'NULL' : (is_int($cell) ? (string) $cell : $pdo->quote((string) $cell));
                    }
                    $values[] = '(' . implode(',', $cells) . ')';
                }
                $write("INSERT INTO `{$table}` ({$columnList}) VALUES\n" . implode(",\n", $values) . ";\n");
            }
            $write("\n");
        }
        fflush($handle);
        if (function_exists('fsync')) {
            fsync($handle);
        }
        fclose($handle);
        $handle = null;
        $sha256 = hash_final($hash);
        if (!@rename($tmpPath, $sqlPath)) {
            throw new RuntimeException('backup rename failed');
        }
        @chmod($sqlPath, 0600);
        if ($sha256 !== hash_file('sha256', $sqlPath)) {
            throw new RuntimeException('backup hash mismatch');
        }
        $manifest = [
            'panel_id' => (int) ($meta['panel_id'] ?? 0),
            'panel_name' => (string) ($meta['panel_name'] ?? ''),
            'actor_id' => (string) ($meta['actor_id'] ?? ''),
            'created_at' => date('Y-m-d H:i:s'),
            'sql_file' => basename($sqlPath),
            'sha256' => $sha256,
            'bytes' => (int) filesize($sqlPath),
            'tables' => [],
            'restore_hint' => 'Replay the INSERT statements after re-creating the panel row; never restore the redacted panel credentials.',
        ];
        foreach ($tables as $table => $spec) {
            $manifest['tables'][$table] = ['columns' => array_values((array) ($spec['columns'] ?? [])), 'rows' => count((array) ($spec['rows'] ?? []))];
        }
        $manifestJson = json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        $manifestTmp = $manifestPath . '.tmp';
        if ($manifestJson === false || @file_put_contents($manifestTmp, $manifestJson) !== strlen($manifestJson)) {
            throw new RuntimeException('manifest write failed');
        }
        @chmod($manifestTmp, 0600);
        if (!@rename($manifestTmp, $manifestPath)) {
            throw new RuntimeException('manifest rename failed');
        }
        @chmod($manifestPath, 0600);
    } catch (Throwable $e) {
        if (is_resource($handle)) {
            fclose($handle);
        }
        @unlink($tmpPath);
        @unlink($sqlPath);
        @unlink($manifestPath);
        @unlink($manifestPath . '.tmp');
        throw new RuntimeException('backup write failed: ' . $e->getMessage());
    }
    return ['sql_file' => basename($sqlPath), 'manifest_file' => basename($manifestPath), 'sha256' => $manifest['sha256'], 'bytes' => $manifest['bytes'], 'counts' => $counts];
}
