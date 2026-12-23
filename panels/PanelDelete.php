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

// Identity-only columns for the panel backup: credentials, proxies, inbounds
// and login data are never written to a backup file.
const PANEL_DELETE_PANEL_BACKUP_COLUMNS = [
    'id', 'code_panel', 'name_panel', 'status', 'type', 'display_order',
];

/** Bind a named parameter list to a statement; values never reach the SQL. */
function panelDeleteBindParams($stmt, array $params): void
{
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
}

/** Run one prepared COUNT-style read and return its first column as int. */
function panelDeleteCount($pdo, string $sql, array $params = []): int
{
    $stmt = $pdo->prepare($sql);
    panelDeleteBindParams($stmt, $params);
    $stmt->execute();
    return (int) $stmt->fetchColumn();
}

/** Backup column list for a table: union of the fetched row keys, in order. */
function panelDeleteColumnUnion(array $rows): array
{
    $columns = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        foreach (array_keys($row) as $column) {
            $column = (string) $column;
            if (!in_array($column, $columns, true)) {
                $columns[] = $column;
            }
        }
    }
    return $columns;
}

/**
 * LIKE patterns that match a panel name in hide_panel however the JSON was
 * written: raw, and json_encode() with/without escaped unicode and slashes.
 */
function panelDeleteHideNeedles(string $panelName): array
{
    $variants = [$panelName];
    foreach ([0, JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES] as $flags) {
        $encoded = json_encode($panelName, $flags);
        if (is_string($encoded) && strlen($encoded) >= 2) {
            $variants[] = substr($encoded, 1, -1);
        }
    }
    $needles = [];
    foreach (array_unique($variants) as $variant) {
        $needles[] = '%' . panelDeleteEscapeLike($variant) . '%';
    }
    return array_values(array_unique($needles));
}

/**
 * Build "hide_panel LIKE :prefix_0 ESCAPE '!' OR ..." plus its parameters.
 *
 * @return array{0:string,1:array}
 */
function panelDeleteHideLikeClause(string $panelName, string $prefix): array
{
    $parts = [];
    $params = [];
    foreach (panelDeleteHideNeedles($panelName) as $i => $needle) {
        $parts[] = 'hide_panel LIKE :' . $prefix . '_' . $i . " ESCAPE '!'";
        $params[':' . $prefix . '_' . $i] = $needle;
    }
    return [implode(' OR ', $parts), $params];
}

/** True when a decoded hide_panel entry names this panel; LIKE is case-insensitive. */
function panelDeleteHideEntryMatches($value, string $panelName): bool
{
    return is_scalar($value)
        && mb_strtolower((string) $value, 'UTF-8') === mb_strtolower($panelName, 'UTF-8');
}

/**
 * Read-only counts of everything that can reference one panel, so the
 * options DTO and the delete guards share one set of prepared queries.
 */
function panelDeleteReferenceInventory($pdo, string $panelName): array
{
    $staleClaim = time() - PanelMigrator::CLAIM_TTL;
    $panelStmt = $pdo->prepare('SELECT code_panel FROM marzban_panel WHERE name_panel = :panel_name LIMIT 1');
    $panelStmt->execute([':panel_name' => $panelName]);
    $panelCode = (string) ($panelStmt->fetchColumn() ?: '');
    $needle = '%' . panelDeleteEscapeLike($panelName) . '%';
    $terminal = array_values(PANEL_DELETE_TERMINAL_SERVICE_STATUSES);
    $terminalPlaceholders = [];
    $terminalParams = [];
    foreach ($terminal as $i => $status) {
        $terminalPlaceholders[] = ':terminal_' . $i;
        $terminalParams[':terminal_' . $i] = $status;
    }
    $wizardParams = [];
    $wizardSql = [];
    foreach (['Processing_value', 'Processing_value_one', 'Processing_value_tow', 'Processing_value_four', 'Processing_value_five'] as $i => $column) {
        $wizardSql[] = $column . ' LIKE :wizard_' . $i . " ESCAPE '!'";
        $wizardParams[':wizard_' . $i] = $needle;
    }
    [$botsazLike, $botsazLikeParams] = panelDeleteHideLikeClause($panelName, 'botsaz_needle');
    [$productLike, $productLikeParams] = panelDeleteHideLikeClause($panelName, 'product_needle');
    return [
        'invoices' => panelDeleteCount($pdo, 'SELECT COUNT(*) FROM invoice WHERE Service_location = :panel_name', [':panel_name' => $panelName]),
        'payment_pending' => panelDeleteCount($pdo, "SELECT COUNT(*) FROM Payment_report WHERE LOWER(COALESCE(payment_Status, '')) IN ('unpaid','waiting') AND id_order IN (SELECT id_payment FROM invoice WHERE Service_location = :panel_name AND id_payment <> '')", [':panel_name' => $panelName]),
        'payment_pending_invoice' => panelDeleteCount($pdo, "SELECT COUNT(*) FROM Payment_report WHERE LOWER(COALESCE(payment_Status, '')) IN ('unpaid','waiting') AND id_invoice IN (SELECT id_invoice FROM invoice WHERE Service_location = :panel_name)", [':panel_name' => $panelName]),
        'service_other_pending' => panelDeleteCount($pdo, 'SELECT COUNT(*) FROM service_other s WHERE LOWER(COALESCE(s.status, \'\')) NOT IN (' . implode(',', $terminalPlaceholders) . ') AND (s.id_payment IN (SELECT id_payment FROM invoice WHERE Service_location = :panel_name_a AND id_payment <> \'\') OR EXISTS (SELECT 1 FROM invoice i WHERE i.Service_location = :panel_name_b AND i.username = s.username AND i.id_user = s.id_user))', array_merge($terminalParams, [':panel_name_a' => $panelName, ':panel_name_b' => $panelName])),
        'migrate_claims_active' => panelDeleteCount($pdo, 'SELECT COUNT(*) FROM invoice WHERE Service_location = :panel_name AND migrate_state IS NOT NULL AND migrate_claimed_at IS NOT NULL AND migrate_claimed_at >= :stale_claim', [':panel_name' => $panelName, ':stale_claim' => $staleClaim]),
        'migrate_target_active' => panelDeleteCount($pdo, 'SELECT COUNT(*) FROM invoice WHERE migrate_target = :panel_name AND migrate_state IS NOT NULL AND migrate_claimed_at IS NOT NULL AND migrate_claimed_at >= :stale_claim', [':panel_name' => $panelName, ':stale_claim' => $staleClaim]),
        'botsaz_hidden' => panelDeleteCount($pdo, 'SELECT COUNT(*) FROM botsaz WHERE ' . $botsazLike, $botsazLikeParams),
        'product_hidden' => panelDeleteCount($pdo, 'SELECT COUNT(*) FROM product WHERE ' . $productLike, $productLikeParams),
        'manualsell' => $panelCode === '' ? 0 : panelDeleteCount($pdo, 'SELECT COUNT(*) FROM manualsell WHERE codepanel = :code_panel', [':code_panel' => $panelCode]),
        'discount_sell' => $panelCode === '' ? 0 : panelDeleteCount($pdo, 'SELECT COUNT(*) FROM DiscountSell WHERE code_panel = :code_panel', [':code_panel' => $panelCode]),
        'import_pending' => panelDeleteCount($pdo, "SELECT COUNT(*) FROM import_request WHERE panel_name = :panel_name AND status = 'pending'", [':panel_name' => $panelName]),
        'cancel_waiting' => panelDeleteCount($pdo, "SELECT COUNT(*) FROM cancel_service WHERE status = 'waiting' AND username IN (SELECT username FROM invoice WHERE Service_location = :panel_name)", [':panel_name' => $panelName]),
        'wizard_refs' => panelDeleteCount($pdo, 'SELECT COUNT(*) FROM user WHERE ' . implode(' OR ', $wizardSql), $wizardParams),
    ];
}

/**
 * Delete one panel and every dependent row in a single transaction.
 *
 * Guards run in the frozen order: panel lock -> typed confirm -> last active
 * panel -> migration claims (both directions) -> pending payments -> locked
 * invoice read -> pending payments re-check on the locked rows -> live-service
 * check. Every row deleted or changed is backed up (and the backup verified)
 * before the first write, and any failure rolls the transaction back. Returns {ok, code, obj, backup, counts} with code one
 * of ok|not_found|confirm_mismatch|last_active_panel|panel_busy|
 * pending_payments|live_services_remain|backup_failed|error.
 */
function panelDeleteExecute($pdo, int $panelId, string $confirmName, string $actorId, bool $forceLive, ?string $backupDir = null): array
{
    $failure = static function (string $code, array $obj = []): array {
        return ['ok' => false, 'code' => $code, 'obj' => $obj, 'backup' => [], 'counts' => []];
    };
    $now = time();
    $staleClaim = $now - PanelMigrator::CLAIM_TTL;
    try {
        $pdo->beginTransaction();
        // 1. Lock the panel row: the id and name used below come from the DB.
        $stmt = $pdo->prepare('SELECT id, name_panel, code_panel, type, status FROM marzban_panel WHERE id = :panel_id FOR UPDATE');
        $stmt->execute([':panel_id' => $panelId]);
        $panel = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($panel)) {
            $pdo->rollBack();
            return $failure('not_found');
        }
        $panelName = (string) ($panel['name_panel'] ?? '');

        // 2. Typed confirm first, then never delete the last active panel.
        if ($confirmName !== $panelName) {
            $pdo->rollBack();
            return $failure('confirm_mismatch');
        }
        if (strtolower((string) ($panel['status'] ?? '')) === 'active'
            && panelDeleteCount($pdo, "SELECT COUNT(*) FROM marzban_panel WHERE status = 'active'") === 1) {
            $pdo->rollBack();
            return $failure('last_active_panel');
        }

        // 3. Busy guard: a fresh migration/renewal claim in either direction.
        $inventory = panelDeleteReferenceInventory($pdo, $panelName);
        $busy = (int) $inventory['migrate_claims_active'] + (int) $inventory['migrate_target_active'];
        if ($busy > 0) {
            $pdo->rollBack();
            return $failure('panel_busy', ['invoices' => $busy]);
        }

        // 4. Pending payment bookkeeping, linked by id_order or id_invoice.
        $pending = (int) $inventory['payment_pending'] + (int) $inventory['payment_pending_invoice'] + (int) $inventory['service_other_pending'];
        if ($pending > 0) {
            $pdo->rollBack();
            return $failure('pending_payments', ['payments' => $pending]);
        }

        // 5. Lock the invoice rows before trusting the claim state: the same
        // fresh-claim predicate is re-evaluated on the locked rows.
        $stmt = $pdo->prepare('SELECT * FROM invoice WHERE Service_location = :panel_name ORDER BY time_sell ASC, id_invoice ASC FOR UPDATE');
        $stmt->execute([':panel_name' => $panelName]);
        $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!is_array($invoices)) {
            $invoices = [];
        }
        $claimFresh = static function (array $row) use ($staleClaim): bool {
            $claimedAt = $row['migrate_claimed_at'] ?? null;
            return !empty($row['migrate_state']) && is_numeric($claimedAt) && (int) $claimedAt >= $staleClaim;
        };
        $lockedBusy = 0;
        foreach ($invoices as $invoiceRow) {
            if ($claimFresh($invoiceRow)) {
                $lockedBusy++;
            }
        }
        if ($lockedBusy > 0) {
            $pdo->rollBack();
            return $failure('panel_busy', ['invoices' => $lockedBusy]);
        }

        $invoiceIds = [];
        $invoicePayments = [];
        foreach ($invoices as $invoiceRow) {
            $id = (string) ($invoiceRow['id_invoice'] ?? '');
            if ($id !== '') {
                $invoiceIds[] = $id;
            }
            $payment = (string) ($invoiceRow['id_payment'] ?? '');
            if ($payment !== '') {
                $invoicePayments[] = $payment;
            }
        }
        $terminalParams = [];
        foreach (array_values(PANEL_DELETE_TERMINAL_SERVICE_STATUSES) as $i => $status) {
            $terminalParams[':terminal_' . $i] = $status;
        }

        // 5b. The payment guards above ran before the invoice lock and are a
        // snapshot. Re-check them with locking reads now that this panel's
        // invoices are locked: only a current read sees a payment created or
        // transitioned in between, and the lock keeps it from changing again.
        // Locks are taken parent (invoice) first, then the dependent rows, in a
        // fixed order; a deadlock with another writer is detected by InnoDB,
        // aborts this transaction and changes nothing.
        $lockedPending = 0;
        if ($invoiceIds !== [] || $invoicePayments !== []) {
            $paymentClauses = [];
            $paymentParams = [];
            if ($invoicePayments !== []) {
                $placeholders = [];
                foreach (array_values(array_unique($invoicePayments)) as $i => $value) {
                    $placeholders[] = ':locked_order_' . $i;
                    $paymentParams[':locked_order_' . $i] = $value;
                }
                $paymentClauses[] = 'id_order IN (' . implode(',', $placeholders) . ')';
            }
            if ($invoiceIds !== []) {
                $placeholders = [];
                foreach (array_values(array_unique($invoiceIds)) as $i => $value) {
                    $placeholders[] = ':locked_invoice_' . $i;
                    $paymentParams[':locked_invoice_' . $i] = $value;
                }
                $paymentClauses[] = 'id_invoice IN (' . implode(',', $placeholders) . ')';
            }
            $stmt = $pdo->prepare("SELECT id FROM Payment_report WHERE LOWER(COALESCE(payment_Status, '')) IN ('unpaid','waiting') AND (" . implode(' OR ', $paymentClauses) . ') FOR UPDATE');
            panelDeleteBindParams($stmt, $paymentParams);
            $stmt->execute();
            $lockedPaymentRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $lockedPending += is_array($lockedPaymentRows) ? count($lockedPaymentRows) : 0;
        }
        if ($invoiceIds !== []) {
            // Native prepares need one placeholder per occurrence: the id list
            // appears in both the id_payment subquery and the EXISTS subquery.
            $payPlaceholders = [];
            $userPlaceholders = [];
            $idParams = [];
            foreach (array_values(array_unique($invoiceIds)) as $i => $value) {
                $payPlaceholders[] = ':locked_other_pay_' . $i;
                $userPlaceholders[] = ':locked_other_user_' . $i;
                $idParams[':locked_other_pay_' . $i] = $value;
                $idParams[':locked_other_user_' . $i] = $value;
            }
            $sql = 'SELECT s.id FROM service_other s WHERE LOWER(COALESCE(s.status, \'\')) NOT IN (' . implode(',', array_keys($terminalParams)) . ')'
                . ' AND (s.id_payment IN (SELECT id_payment FROM invoice WHERE id_invoice IN (' . implode(',', $payPlaceholders) . ') AND id_payment <> \'\')'
                . ' OR EXISTS (SELECT 1 FROM invoice i WHERE i.id_invoice IN (' . implode(',', $userPlaceholders) . ') AND i.username = s.username AND i.id_user = s.id_user))'
                . ' FOR UPDATE';
            $stmt = $pdo->prepare($sql);
            panelDeleteBindParams($stmt, $idParams + $terminalParams);
            $stmt->execute();
            $lockedOtherRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $lockedPending += is_array($lockedOtherRows) ? count($lockedOtherRows) : 0;
        }
        if ($lockedPending > 0) {
            $pdo->rollBack();
            return $failure('pending_payments', ['payments' => $lockedPending]);
        }

        $live = 0;
        foreach ($invoices as $invoiceRow) {
            if (panelDeleteInvoiceLiveByTime($invoiceRow, $now)) {
                $live++;
            }
        }
        if ($live > 0 && !$forceLive) {
            $pdo->rollBack();
            return $failure('live_services_remain', ['invoices' => $live]);
        }

        // 6. Read every row that will be deleted or changed, all columns.
        $serviceOther = [];
        if ($invoiceIds !== []) {
            $sql = 'SELECT * FROM service_other WHERE id IN ('
                . 'SELECT s.id FROM service_other s WHERE LOWER(COALESCE(s.status, \'\')) IN (' . implode(',', array_keys($terminalParams)) . ')'
                . ' AND (s.id_payment IN (SELECT id_payment FROM invoice WHERE Service_location = :panel_name_a AND id_payment <> \'\')'
                . ' OR EXISTS (SELECT 1 FROM invoice i WHERE i.Service_location = :panel_name_b AND i.username = s.username AND i.id_user = s.id_user)))';
            $stmt = $pdo->prepare($sql);
            panelDeleteBindParams($stmt, $terminalParams + [':panel_name_a' => $panelName, ':panel_name_b' => $panelName]);
            $stmt->execute();
            $serviceOther = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (!is_array($serviceOther)) {
                $serviceOther = [];
            }
        }
        [$botsazLike, $botsazLikeParams] = panelDeleteHideLikeClause($panelName, 'botsaz_needle');
        // Locked: the hide_panel JSON below is decoded and written back, so a
        // concurrent edit must not be overwritten from a stale read.
        $stmt = $pdo->prepare('SELECT id, hide_panel FROM botsaz WHERE ' . $botsazLike . ' FOR UPDATE');
        $stmt->execute($botsazLikeParams);
        $botRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!is_array($botRows)) {
            $botRows = [];
        }
        [$productLike, $productLikeParams] = panelDeleteHideLikeClause($panelName, 'product_needle');
        $stmt = $pdo->prepare('SELECT id, Location, status_product, hide_panel FROM product WHERE Location = :panel_name OR (' . $productLike . ') FOR UPDATE');
        $stmt->execute([':panel_name' => $panelName] + $productLikeParams);
        $productRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!is_array($productRows)) {
            $productRows = [];
        }
        $panelColumns = [];
        $panelBackupRow = [];
        foreach (PANEL_DELETE_PANEL_BACKUP_COLUMNS as $column) {
            if (array_key_exists($column, $panel)) {
                $panelColumns[] = $column;
                $panelBackupRow[$column] = $panel[$column];
            }
        }

        // 7. Backup of exactly the rows that will be deleted or changed.
        $backupTables = [
            'invoice' => ['columns' => panelDeleteColumnUnion($invoices), 'rows' => $invoices],
            'service_other' => ['columns' => panelDeleteColumnUnion($serviceOther), 'rows' => $serviceOther],
            'botsaz' => ['columns' => panelDeleteColumnUnion($botRows), 'rows' => $botRows],
            'product' => ['columns' => panelDeleteColumnUnion($productRows), 'rows' => $productRows],
            'marzban_panel' => ['columns' => $panelColumns, 'rows' => [$panelBackupRow]],
        ];
        try {
            $backup = panelDeleteWriteBackup($pdo, $backupDir ?? panelDeleteBackupDir(), $backupTables, [
                'panel_id' => $panelId,
                'panel_name' => $panelName,
                'actor_id' => $actorId,
            ]);
        } catch (Throwable $e) {
            $pdo->rollBack();
            error_log('panel delete: backup failed for panel ' . $panelId . ': ' . $e->getMessage());
            return $failure('backup_failed');
        }

        // The target-side claim is re-checked right before the writes; a
        // migration that tries to claim after the invoice lock blocks on it.
        $targetBusy = panelDeleteCount($pdo, 'SELECT COUNT(*) FROM invoice WHERE migrate_target = :panel_name AND migrate_state IS NOT NULL AND migrate_claimed_at IS NOT NULL AND migrate_claimed_at >= :stale_claim', [':panel_name' => $panelName, ':stale_claim' => $staleClaim]);
        if ($targetBusy > 0) {
            $pdo->rollBack();
            return $failure('panel_busy', ['invoices' => $targetBusy]);
        }

        // 8. Writes with row-count verification; any mismatch rolls back.
        $serviceOtherIds = [];
        foreach ($serviceOther as $row) {
            $id = (string) ($row['id'] ?? '');
            if ($id !== '') {
                $serviceOtherIds[] = $id;
            }
        }
        foreach (array_chunk(array_values(array_unique($serviceOtherIds)), 200) as $chunk) {
            $params = [];
            foreach ($chunk as $i => $id) {
                $params[':service_other_id_' . $i] = $id;
            }
            // Re-check the terminal status in the delete itself: a row that
            // became pending after the guard is left in place and the row-count
            // mismatch rolls the transaction back.
            $stmt = $pdo->prepare('DELETE FROM service_other WHERE id IN (' . implode(',', array_keys($params)) . ') AND LOWER(COALESCE(status, \'\')) IN (' . implode(',', array_keys($terminalParams)) . ')');
            panelDeleteBindParams($stmt, $params + $terminalParams);
            $stmt->execute();
            if ((int) $stmt->rowCount() !== count($chunk)) {
                throw new RuntimeException('service_other delete row-count mismatch');
            }
        }
        foreach (array_chunk(array_values(array_unique($invoiceIds)), 200) as $chunk) {
            $params = [];
            foreach ($chunk as $i => $id) {
                $params[':invoice_id_' . $i] = $id;
            }
            $stmt = $pdo->prepare('DELETE FROM invoice WHERE id_invoice IN (' . implode(',', array_keys($params)) . ')');
            panelDeleteBindParams($stmt, $params);
            $stmt->execute();
            if ((int) $stmt->rowCount() !== count($chunk)) {
                throw new RuntimeException('invoice delete row-count mismatch');
            }
        }
        $hiddenBotsaz = 0;
        foreach ($botRows as $row) {
            $id = $row['id'] ?? null;
            $decoded = json_decode((string) ($row['hide_panel'] ?? ''), true);
            if ($id === null || !is_array($decoded)) {
                error_log('panel delete: skipped undecodable botsaz hide_panel (id ' . (string) $id . ')');
                continue;
            }
            $remaining = array_values(array_filter($decoded, static fn($value) => !panelDeleteHideEntryMatches($value, $panelName)));
            $encoded = json_encode($remaining, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (count($remaining) === count($decoded) || $encoded === false) {
                continue;
            }
            $stmt = $pdo->prepare('UPDATE botsaz SET hide_panel = :hide_panel WHERE id = :id');
            panelDeleteBindParams($stmt, [':hide_panel' => $encoded, ':id' => $id]);
            $stmt->execute();
            if ((int) $stmt->rowCount() !== 1) {
                throw new RuntimeException('botsaz hide_panel update row-count mismatch');
            }
            $hiddenBotsaz++;
        }
        $hiddenProduct = 0;
        foreach ($productRows as $row) {
            $id = $row['id'] ?? null;
            $decoded = json_decode((string) ($row['hide_panel'] ?? ''), true);
            if ($id === null || !is_array($decoded)) {
                error_log('panel delete: skipped undecodable product hide_panel (id ' . (string) $id . ')');
                continue;
            }
            $remaining = array_values(array_filter($decoded, static fn($value) => !panelDeleteHideEntryMatches($value, $panelName)));
            $encoded = json_encode($remaining, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (count($remaining) === count($decoded) || $encoded === false) {
                continue;
            }
            $stmt = $pdo->prepare('UPDATE product SET hide_panel = :hide_panel WHERE id = :id');
            panelDeleteBindParams($stmt, [':hide_panel' => $encoded, ':id' => $id]);
            $stmt->execute();
            if ((int) $stmt->rowCount() !== 1) {
                throw new RuntimeException('product hide_panel update row-count mismatch');
            }
            $hiddenProduct++;
        }
        $productsToDisable = 0;
        foreach ($productRows as $row) {
            if ((string) ($row['Location'] ?? '') === $panelName && (string) ($row['status_product'] ?? '') !== 'disable') {
                $productsToDisable++;
            }
        }
        $productsDisabled = 0;
        if ($productsToDisable > 0) {
            $stmt = $pdo->prepare("UPDATE product SET status_product = 'disable' WHERE Location = :panel_name");
            $stmt->execute([':panel_name' => $panelName]);
            // rowCount() reports changed rows, so only rows not already disabled count.
            if ((int) $stmt->rowCount() !== $productsToDisable) {
                throw new RuntimeException('product disable row-count mismatch');
            }
            $productsDisabled = $productsToDisable;
        }
        $stmt = $pdo->prepare('DELETE FROM marzban_panel WHERE id = :panel_id');
        $stmt->execute([':panel_id' => $panelId]);
        if ((int) $stmt->rowCount() !== 1) {
            throw new RuntimeException('marzban_panel delete row-count mismatch');
        }
        $pdo->commit();

        // 9. Post-commit cache busting; a cache failure never undoes a delete.
        try {
            foreach ($invoices as $invoiceRow) {
                bustPanelDataCache($panelName, (string) ($invoiceRow['username'] ?? ''));
            }
            foreach (['invoice', 'service_other', 'marzban_panel', 'product', 'botsaz'] as $table) {
                clearSelectCache($table);
            }
        } catch (Throwable $e) {
            error_log('panel delete: cache bust failed for panel ' . $panelId . ': ' . $e->getMessage());
        }

        // 10. Payment_report rows are kept, never deleted: count them.
        $paymentsKept = 0;
        if ($invoiceIds !== [] || $invoicePayments !== []) {
            try {
                $params = [];
                $clauses = [];
                if ($invoicePayments !== []) {
                    $placeholders = [];
                    foreach (array_values(array_unique($invoicePayments)) as $i => $value) {
                        $placeholders[] = ':kept_order_' . $i;
                        $params[':kept_order_' . $i] = $value;
                    }
                    $clauses[] = 'id_order IN (' . implode(',', $placeholders) . ')';
                }
                if ($invoiceIds !== []) {
                    $placeholders = [];
                    foreach (array_values(array_unique($invoiceIds)) as $i => $value) {
                        $placeholders[] = ':kept_invoice_' . $i;
                        $params[':kept_invoice_' . $i] = $value;
                    }
                    $clauses[] = 'id_invoice IN (' . implode(',', $placeholders) . ')';
                }
                $paymentsKept = panelDeleteCount($pdo, 'SELECT COUNT(*) FROM Payment_report WHERE ' . implode(' OR ', $clauses), $params);
            } catch (Throwable $e) {
                error_log('panel delete: payments kept read failed for panel ' . $panelId . ': ' . $e->getMessage());
            }
        }

        $counts = [
            'invoices' => count($invoices),
            'service_other' => count($serviceOther),
            'hidden_botsaz' => $hiddenBotsaz,
            'hidden_product' => $hiddenProduct,
            'products_disabled' => $productsDisabled,
            'payments_kept' => $paymentsKept,
        ];
        return [
            'ok' => true,
            'code' => 'ok',
            'obj' => [
                'deleted' => true,
                'backup_file' => (string) ($backup['sql_file'] ?? ''),
                'manifest_file' => (string) ($backup['manifest_file'] ?? ''),
                'counts' => $counts,
                'live_forced' => $live > 0 && $forceLive,
            ],
            'backup' => $backup,
            'counts' => $counts,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('panel delete failed for panel ' . $panelId . ': ' . $e->getMessage());
        return $failure('error');
    }
}

// Hard cap on one migrate batch, whatever the caller asks for.
const PANEL_DELETE_MAX_MIGRATE_BATCH = 20;

/**
 * One migrate item in the frozen DTO shape: exactly
 * id_invoice, phase, reason, ok, source_removed.
 */
function panelDeleteMigrateItemDto(string $idInvoice, array $result): array
{
    return [
        'id_invoice' => $idInvoice,
        'phase' => (string) ($result['phase'] ?? ''),
        'reason' => (string) ($result['reason'] ?? ''),
        'ok' => !empty($result['ok']),
        'source_removed' => !empty($result['source_removed']),
    ];
}

/**
 * Migrate one batch of live services from a source panel to a target panel.
 *
 * Live means live-by-time always, and live-by-traffic only when the source
 * panel answers: an invoice that is not live by time is migrated only when
 * DataUser() reports remaining traffic, and skipped otherwise. An unreachable
 * source aborts the batch (source_unreachable) instead of guessing; a failed
 * migration is reported per item and the batch continues.
 *
 * $migrator exposes migrate($id, $targetCode, $actor, $token, array $options)
 * and $panel exposes DataUser($panelName, $username) - both duck-typed so the
 * fake-PDO harness can drive decisions. $state carries only batch_id and
 * next_cursor; the panel name always comes from the DB row.
 *
 * Output keys: ok, code, batch_id, next_cursor, batch_size, processed,
 * migrated, skipped, failed, remaining, reachable, items. code is one of
 * ok|not_found|target_disabled|pair_blocked|source_unreachable; pair_blocked
 * also carries the engine's reason. processed counts invoices that were
 * migrated, skipped or failed (an aborted batch leaves the rest unprocessed),
 * remaining counts every id not processed in this batch, and next_cursor on an
 * abort points at the last processed id (or the incoming cursor when none), so
 * a resume never skips an unprocessed invoice.
 */
function panelDeleteMigrateBatch($pdo, $migrator, $panel, int $panelId, string $targetCode, string $actorId, array $state, int $limit = 20, bool $sameServerConfirmed = false, bool $rebuildFromInvoice = false): array
{
    $limit = max(1, min($limit, PANEL_DELETE_MAX_MIGRATE_BATCH));
    $batchId = trim((string) ($state['batch_id'] ?? ''));
    if ($batchId === '') {
        $batchId = bin2hex(random_bytes(16));
    }
    $failure = static function (string $code, string $reason = '') use ($batchId, $limit): array {
        $out = [
            'ok' => false,
            'code' => $code,
            'batch_id' => $batchId,
            'next_cursor' => '',
            'batch_size' => $limit,
            'processed' => 0,
            'migrated' => 0,
            'skipped' => 0,
            'failed' => 0,
            'remaining' => 0,
            'reachable' => true,
            'items' => [],
        ];
        if ($reason !== '') {
            $out['reason'] = $reason;
        }
        return $out;
    };
    $now = time();

    // Source by id, target by code: every value used below comes from the DB
    // rows, never from $state. The target row must answer for exactly the
    // requested code (the read is by code, but never trust a mismatched row).
    $stmt = $pdo->prepare('SELECT id, name_panel, code_panel, type, status, inbounds FROM marzban_panel WHERE id = :panel_id LIMIT 1');
    $stmt->execute([':panel_id' => $panelId]);
    $sourcePanel = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($sourcePanel)) {
        return $failure('not_found');
    }
    $stmt = $pdo->prepare('SELECT id, name_panel, code_panel, type, status, inbounds FROM marzban_panel WHERE code_panel = :target_code LIMIT 1');
    $stmt->execute([':target_code' => $targetCode]);
    $targetPanel = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($targetPanel) || strtolower((string) ($targetPanel['code_panel'] ?? '')) !== strtolower($targetCode)) {
        return $failure('not_found');
    }
    if (strtolower(trim((string) ($targetPanel['status'] ?? ''))) !== 'active') {
        return $failure('target_disabled');
    }
    $sourceName = (string) ($sourcePanel['name_panel'] ?? '');
    if (strtolower((string) ($targetPanel['code_panel'] ?? '')) === strtolower((string) ($sourcePanel['code_panel'] ?? ''))) {
        return $failure('pair_blocked', 'incompatible_pair');
    }
    [$pairOk, $pairReason] = panelMigratePairAllowed($sourcePanel, $targetPanel);
    if (!$pairOk) {
        return $failure('pair_blocked', (string) $pairReason);
    }

    // Ordered id list, same ordering as the shipped bulk run. A plain read:
    // the batch holds no transaction, so it takes no row locks across the
    // DataUser()/migrate() driver calls below.
    $stmt = $pdo->prepare('SELECT id_invoice FROM invoice WHERE Service_location = :panel_name ORDER BY time_sell ASC, id_invoice ASC');
    $stmt->execute([':panel_name' => $sourceName]);
    $ids = [];
    foreach ((array) $stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = (string) ($row['id_invoice'] ?? '');
        if ($id !== '') {
            $ids[] = $id;
        }
    }

    // Cursor continuation is the shipped bulk run's: resume after the cursor
    // id in the freshly selected list; a missing cursor restarts at the top.
    $start = ($pos = array_search((string) ($state['next_cursor'] ?? ''), $ids, true)) === false ? 0 : $pos + 1;
    $batch = array_slice($ids, $start, $limit);
    $items = [];
    $migrated = 0;
    $skipped = 0;
    $failed = 0;
    $sourceUnreachable = false;
    $lastProcessedId = '';
    foreach ($batch as $id) {
        $stmt = $pdo->prepare('SELECT id_invoice, username, time_sell, Service_time, Status FROM invoice WHERE id_invoice = :id_invoice LIMIT 1');
        $stmt->execute([':id_invoice' => $id]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($invoice)) {
            // Gone since the list read: report it, never guess its owner.
            $items[] = panelDeleteMigrateItemDto($id, ['ok' => false, 'phase' => 'blocked_ineligible', 'reason' => 'invoice_not_found']);
            $failed++;
            $lastProcessedId = $id;
            continue;
        }
        $live = panelDeleteInvoiceLiveByTime($invoice, $now);
        if (!$live) {
            $panelUser = $panel->DataUser($sourceName, (string) ($invoice['username'] ?? ''));
            if (!is_array($panelUser) || (string) ($panelUser['status'] ?? '') === 'Unsuccessful') {
                // Abort: this invoice and the rest of the slice stay unprocessed.
                $sourceUnreachable = true;
                break;
            }
            $remainingBytes = panelDeleteTrafficRemaining($panelUser);
            $live = $remainingBytes !== null && $remainingBytes > 0;
        }
        if (!$live) {
            $skipped++;
            $lastProcessedId = $id;
            continue;
        }
        $result = (array) $migrator->migrate($id, $targetCode, $actorId, bin2hex(random_bytes(16)), [
            'same_server_confirmed' => $sameServerConfirmed,
            'rebuild_from_invoice' => $rebuildFromInvoice,
            'batch_id' => $batchId,
        ]);
        $items[] = panelDeleteMigrateItemDto($id, $result);
        if (!empty($result['ok'])) {
            $migrated++;
        } else {
            $failed++;
        }
        $lastProcessedId = $id;
    }

    $processed = $migrated + $skipped + $failed;
    if ($sourceUnreachable) {
        // Never advance past an unprocessed id: resume after the last processed
        // one, or keep the incoming cursor when nothing in this slice ran.
        $nextCursor = $lastProcessedId !== '' ? $lastProcessedId : (string) ($state['next_cursor'] ?? '');
    } else {
        $nextCursor = count($ids) > $start + $limit ? (string) end($batch) : '';
    }
    return [
        'ok' => !$sourceUnreachable,
        'code' => $sourceUnreachable ? 'source_unreachable' : 'ok',
        'batch_id' => $batchId,
        'next_cursor' => $nextCursor,
        'batch_size' => $limit,
        'processed' => $processed,
        'migrated' => $migrated,
        'skipped' => $skipped,
        'failed' => $failed,
        'remaining' => count($ids) - $start - $processed,
        'reachable' => !$sourceUnreachable,
        'items' => $items,
    ];
}
