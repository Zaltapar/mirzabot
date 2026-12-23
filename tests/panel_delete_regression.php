<?php
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void { global $fail; echo ($ok ? '[PASS] ' : '[FAIL] ') . $name . ($detail !== '' ? ' -- ' . $detail : '') . "\n"; if (!$ok) { $fail++; } }
function src(string $path): string { $c = @file_get_contents($path); return $c === false ? '' : $c; }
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
/**
 * Extract a top-level function from a PHP source string with the tokenizer,
 * so braces inside strings or comments cannot end the slice early.
 */
function extractFunction(string $source, string $name): string
{
    $tokens = token_get_all($source);
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
            continue;
        }
        $j = $i + 1;
        while ($j < $count && (
            (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true))
            || (is_array($tokens[$j]) ? $tokens[$j][1] === '&' : $tokens[$j] === '&')
        )) {
            $j++;
        }
        if ($j >= $count || !is_array($tokens[$j]) || $tokens[$j][1] !== $name) {
            continue;
        }
        $out = '';
        $depth = 0;
        $started = false;
        for ($k = $i; $k < $count; $k++) {
            $text = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
            $out .= $text;
            if ($text === '{') {
                $depth++;
                $started = true;
            } elseif ($text === '}') {
                $depth--;
            }
            if ($started && $depth === 0) {
                return $out;
            }
        }
    }
    return '';
}

require_once __DIR__ . '/../panels/PanelDelete.php';

// --- status sets stay identical to the cleanup cron ---
function pdConstList(string $source, string $name): array {
    $start = strpos($source, 'const ' . $name . ' = [');
    if ($start === false) return [];
    $end = strpos($source, '];', $start);
    preg_match_all("/'([a-z_]+)'/", substr($source, $start, $end - $start), $m);
    return $m[1];
}
check('terminal service statuses match the cleanup cron', pdConstList(src($root . '/cronbot/cleanup_unused.php'), 'CLEANUP_UNUSED_TERMINAL_OTHER_STATUSES') === pdConstList(src($root . '/panels/PanelDelete.php'), 'PANEL_DELETE_TERMINAL_SERVICE_STATUSES'));
check('live invoice statuses match the cleanup cron', pdConstList(src($root . '/cronbot/cleanup_unused.php'), 'CLEANUP_UNUSED_LIVE_STATUSES') === pdConstList(src($root . '/panels/PanelDelete.php'), 'PANEL_DELETE_LIVE_INVOICE_STATUSES'));

// --- the time parser is the miniapp parser (no drift) ---
$normalizeFn = static fn(string $body): string => trim(preg_replace('/function\s+\w+/', 'function X', $body));
check('time parser matches mini_invoice_time_ts', $normalizeFn(extractFunction(src($root . '/api/miniapp.php'), 'mini_invoice_time_ts')) === $normalizeFn(extractFunction(src($root . '/panels/PanelDelete.php'), 'panelDeleteInvoiceTimeTs')));

// --- liveness: conservative whenever uncertain ---
$now = 1766500000;
check('live: active with remaining days', panelDeleteInvoiceLiveByTime(['Status' => 'active', 'time_sell' => (string) ($now - 10 * 86400), 'Service_time' => '30'], $now) === true);
check('not live: expired by time', panelDeleteInvoiceLiveByTime(['Status' => 'active', 'time_sell' => (string) ($now - 31 * 86400), 'Service_time' => '30'], $now) === false);
check('live: unlimited time (0 days)', panelDeleteInvoiceLiveByTime(['Status' => 'active', 'time_sell' => (string) ($now - 999 * 86400), 'Service_time' => '0'], $now) === true);
check('live: unparseable time is treated live', panelDeleteInvoiceLiveByTime(['Status' => 'active', 'time_sell' => 'not-a-date', 'Service_time' => '30'], $now) === true);
check('live: legacy datetime time_sell', panelDeleteInvoiceLiveByTime(['Status' => 'active', 'time_sell' => date('Y/m/d H:i:s', $now - 5 * 86400), 'Service_time' => '30'], $now) === true);
check('not live: unpaid invoice', panelDeleteInvoiceLiveByTime(['Status' => 'unpaid', 'time_sell' => (string) $now, 'Service_time' => '30'], $now) === false);
check('traffic: finite remaining bytes', panelDeleteTrafficRemaining(['status' => 'active', 'data_limit' => 100, 'used_traffic' => 40]) === 60);
check('traffic: exhausted plan is 0', panelDeleteTrafficRemaining(['status' => 'active', 'data_limit' => 100, 'used_traffic' => 100]) === 0);
check('traffic: unlimited is unknown', panelDeleteTrafficRemaining(['status' => 'active', 'data_limit' => 0, 'used_traffic' => 5]) === null);
check('traffic: unreachable is unknown', panelDeleteTrafficRemaining(['status' => 'Unsuccessful', 'msg' => 'Panel Not Found']) === null);
check('traffic: non-array is unknown', panelDeleteTrafficRemaining(false) === null);
check('LIKE wildcards in a panel name are escaped', panelDeleteEscapeLike('A%_!') === 'A!%!_!!');

// --- backup file shape ---
class PanelDeleteBackupPdo {
    public function quote($value) { return "'" . str_replace("'", "''", (string) $value) . "'"; }
}
$backupDir = sys_get_temp_dir() . '/panel_delete_test_' . getmypid();
@mkdir($backupDir, 0700, true);
$tables = [
    'invoice' => ['columns' => ['id_invoice', 'username', 'price_product'], 'rows' => [
        ['id_invoice' => 'INV1', 'username' => 'alice', 'price_product' => '50000'],
        ['id_invoice' => 'INV2', 'username' => 'bob', 'price_product' => null],
    ]],
    'marzban_panel' => ['columns' => ['id', 'name_panel', 'type'], 'rows' => [['id' => 1, 'name_panel' => "Panel 'A'", 'type' => 'marzban']]],
];
$backup = panelDeleteWriteBackup(new PanelDeleteBackupPdo(), $backupDir, $tables, ['panel_id' => 1, 'panel_name' => "Panel 'A'", 'actor_id' => '9001']);
check('backup name is timestamped and panel-scoped', preg_match('/^panel_delete_1_\d{8}_\d{6}_[a-f0-9]{8}\.sql$/', (string) ($backup['sql_file'] ?? '')) === 1);
check('backup file is mode 0600', (fileperms($backupDir . '/' . $backup['sql_file']) & 0777) === 0600);
check('manifest is mode 0600', (fileperms($backupDir . '/' . $backup['manifest_file']) & 0777) === 0600);
$sqlText = (string) file_get_contents($backupDir . '/' . $backup['sql_file']);
check('one INSERT per table with every row', substr_count($sqlText, 'INSERT INTO `invoice`') === 1 && substr_count($sqlText, "('INV1','alice','50000')") === 1 && strpos($sqlText, "('INV2','bob',NULL)") !== false && substr_count($sqlText, 'INSERT INTO `marzban_panel`') === 1);
check('values are quoted, never interpolated raw', strpos($sqlText, "Panel ''A''") !== false);
$manifest = json_decode((string) file_get_contents($backupDir . '/' . $backup['manifest_file']), true);
check('manifest records sha256, bytes and counts', is_array($manifest) && ($manifest['sha256'] ?? '') === hash_file('sha256', $backupDir . '/' . $backup['sql_file']) && (int) ($manifest['bytes'] ?? 0) === filesize($backupDir . '/' . $backup['sql_file']) && (int) ($manifest['tables']['invoice']['rows'] ?? 0) === 2);
check('manifest lists no credential columns and no absolute path', array_intersect(['url_panel', 'username_panel', 'password_panel', 'secret_code', 'datelogin', 'proxies', 'inbounds'], $manifest['tables']['marzban_panel']['columns'] ?? []) === [] && strpos(json_encode($manifest, JSON_UNESCAPED_SLASHES), $backupDir) === false && strpos((string) ($manifest['sql_file'] ?? ''), '/') === false && strpos((string) ($manifest['manifest_file'] ?? ''), '/') === false);

// --- Task 2: reference inventory and transactional delete-all ---
function bustPanelDataCache($panelName, $username) {}
function clearSelectCache($table = null) {}
class PanelDeleteFakeStatement {
    private array $params = [];
    private array $bound = [];

    /**
     * Named placeholders outside string literals, quoted identifiers and ::
     * casts, in occurrence order (native prepares map each occurrence).
     */
    private static function namedPlaceholders(string $sql): array
    {
        $names = [];
        $length = strlen($sql);
        $quote = null;
        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            if ($quote !== null) {
                if ($char === $quote) {
                    if ($quote === "'" && ($sql[$i + 1] ?? '') === "'") {
                        $i++;
                        continue;
                    }
                    $quote = null;
                }
                continue;
            }
            if ($char === "'" || $char === '"' || $char === '`') {
                $quote = $char;
                continue;
            }
            if ($char !== ':') {
                continue;
            }
            $next = $sql[$i + 1] ?? '';
            if ($next === ':') {
                $i++; // :: cast, skip both colons
                continue;
            }
            if ($next === '' || !(ctype_alpha($next) || $next === '_')) {
                continue;
            }
            $j = $i + 1;
            while ($j < $length && (ctype_alnum($sql[$j]) || $sql[$j] === '_')) {
                $j++;
            }
            $names[] = substr($sql, $i, $j - $i);
            $i = $j - 1;
        }
        return $names;
    }

    public function __construct(private string $sql) {
        // Native prepares (config.php sets ATTR_EMULATE_PREPARES => false) map
        // every named placeholder occurrence to its own positional slot, so a
        // name repeated in one statement fails with HY093 at execute. Reject
        // it here so a fake PDO can never hide that class of bug.
        $duplicates = array_keys(array_filter(
            array_count_values(self::namedPlaceholders($sql)),
            static fn($count) => $count > 1
        ));
        if ($duplicates !== []) {
            throw new RuntimeException('duplicate named placeholder in prepared SQL: ' . implode(', ', $duplicates));
        }
    }
    public function bindValue($key, $value, $type = null) { $this->bound[$key] = $value; return true; }
    public function bindParam($key, &$value, $type = null) { $this->bound[$key] = $value; return true; }
    public function execute($params = []) {
        $values = $params === [] ? $this->bound : $params;
        // Native prepares reject a missing or extra bound parameter too.
        $expected = array_values(array_unique(self::namedPlaceholders($this->sql)));
        $provided = array_keys($values);
        $missing = array_values(array_diff($expected, $provided));
        $extra = array_values(array_diff($provided, $expected));
        if ($missing !== [] || $extra !== []) {
            throw new RuntimeException('placeholder/bind mismatch: missing ' . implode(',', $missing) . '; extra ' . implode(',', $extra));
        }
        $this->params = $values;
        $GLOBALS['PDT']['exec'][] = [$this->sql, $this->params];
        return true;
    }
    public function fetch($mode = null) { return $GLOBALS['PDT']['fetch']($this->sql, $this->params); }
    public function fetchAll($mode = null) { return $GLOBALS['PDT']['fetch_all']($this->sql, $this->params); }
    public function fetchColumn() { return $GLOBALS['PDT']['fetch_column']($this->sql, $this->params); }
    public function rowCount() { return $GLOBALS['PDT']['row_count']($this->sql); }
}
class PanelDeleteFakePdo {
    public array $log = [];
    public function prepare($sql) { $this->log[] = $sql; return new PanelDeleteFakeStatement($sql); }
    public function beginTransaction() { $GLOBALS['PDT']['tx'][] = 'begin'; return true; }
    public function commit() { $GLOBALS['PDT']['tx'][] = 'commit'; return true; }
    public function rollBack() { $GLOBALS['PDT']['tx'][] = 'rollback'; return true; }
    public function inTransaction() { $tx = $GLOBALS['PDT']['tx'] ?? []; return ($tx[count($tx) - 1] ?? '') === 'begin'; }
    public function quote($value) { return "'" . str_replace("'", "''", (string) $value) . "'"; }
}
function pdtReset(): void {
    $GLOBALS['PDT'] = [
        'tx' => [], 'exec' => [],
        'panel' => ['id' => 1, 'name_panel' => 'Panel A', 'code_panel' => 'C1', 'type' => 'marzban', 'status' => 'active'],
        'active_panels' => 2,
        'busy' => 0,
        'pending_payments' => 0,
        'pending_other' => 0,
        'invoices' => [
            ['id_invoice' => 'INV1', 'id_user' => '42', 'username' => 'alice', 'Service_location' => 'Panel A', 'time_sell' => '1000', 'Service_time' => '30', 'Status' => 'active', 'id_payment' => 'PAY1'],
            ['id_invoice' => 'INV2', 'id_user' => '43', 'username' => 'bob', 'Service_location' => 'Panel A', 'time_sell' => '1000', 'Service_time' => '30', 'Status' => 'end_of_time', 'id_payment' => ''],
        ],
        'service_other' => [['id' => 7, 'id_user' => '42', 'username' => 'alice', 'status' => 'paid']],
        'botsaz' => [['id' => 3, 'hide_panel' => '["Panel A","Panel B"]']],
        'products_hide' => [['id' => 9, 'hide_panel' => '["Panel A"]']],
        'products_location' => [['id' => 11, 'Location' => 'Panel A', 'status_product' => 'active', 'hide_panel' => '{}']],
        'payments_kept' => 2,
        'pending_payment_invoices' => 0,
        'locked_pending_payment_rows' => [],
        'locked_pending_other_rows' => [],
        'delete_count' => null,
        'fetch' => function (string $sql, array $params) {
            if (strpos($sql, 'FROM marzban_panel WHERE id = :panel_id FOR UPDATE') !== false) return $GLOBALS['PDT']['panel'];
            return false;
        },
        'fetch_all' => function (string $sql, array $params) {
            // service_other first: its SQL embeds an invoice subquery whose
            // parameter starts with :panel_name.
            if (strpos($sql, 'FROM service_other WHERE id IN') !== false) return $GLOBALS['PDT']['service_other'];
            if (strpos($sql, 'FROM service_other s WHERE') !== false) return $GLOBALS['PDT']['locked_pending_other_rows'];
            if (strpos($sql, 'FROM Payment_report') !== false) return $GLOBALS['PDT']['locked_pending_payment_rows'];
            if (strpos($sql, 'FROM invoice WHERE Service_location = :panel_name') !== false) {
                $rows = $GLOBALS['PDT']['invoices'];
                usort($rows, static fn($a, $b) => ((int) $a['time_sell'] <=> (int) $b['time_sell']) ?: strcmp((string) $a['id_invoice'], (string) $b['id_invoice']));
                return $rows;
            }
            if (strpos($sql, 'FROM service_other WHERE') !== false) return [];
            if (strpos($sql, 'FROM botsaz WHERE') !== false) return $GLOBALS['PDT']['botsaz'];
            if (strpos($sql, 'FROM product WHERE') !== false) return array_merge($GLOBALS['PDT']['products_location'], $GLOBALS['PDT']['products_hide']);
            return [];
        },
        'fetch_column' => function (string $sql, array $params) {
            if (strpos($sql, "WHERE status = 'active'") !== false) return $GLOBALS['PDT']['active_panels'];
            if (strpos($sql, 'migrate_target = :panel_name') !== false) return 0;
            if (strpos($sql, 'migrate_state IS NOT NULL') !== false) return $GLOBALS['PDT']['busy'];
            if (strpos($sql, 'id_invoice IN') !== false) return $GLOBALS['PDT']['pending_payment_invoices'];
            if (strpos($sql, 'FROM Payment_report') !== false) return $GLOBALS['PDT']['pending_payments'];
            if (strpos($sql, 'FROM service_other') !== false) return $GLOBALS['PDT']['pending_other'];
            if (strpos($sql, 'FROM invoice WHERE Service_location = :panel_name') !== false) return count($GLOBALS['PDT']['invoices']);
            if (strpos($sql, 'FROM botsaz') !== false) return count($GLOBALS['PDT']['botsaz']);
            if (strpos($sql, 'FROM product WHERE hide_panel') !== false) return count($GLOBALS['PDT']['products_hide']);
            return 0;
        },
        'row_count' => function (string $sql) {
            foreach ((array) ($GLOBALS['PDT']['delete_count'] ?? []) as $needle => $count) {
                if (strpos($sql, $needle) !== false) return (int) $count;
            }
            return 1;
        },
    ];
}
function pdtExecSql(): array { return array_map(static fn($e) => $e[0], $GLOBALS['PDT']['exec']); }
function pdtWriteSql(): array { return array_values(array_filter(pdtExecSql(), static fn($sql) => preg_match('/^(DELETE|UPDATE|INSERT)/', trim($sql)) === 1)); }
$backupTmp = sys_get_temp_dir() . '/panel_delete_exec_' . getmypid();
@mkdir($backupTmp, 0700, true);
$fake = new PanelDeleteFakePdo();
$repeatedPlaceholderRejected = false;
try {
    $fake->prepare('SELECT 1 FROM user WHERE id = :dup OR parent = :dup');
} catch (RuntimeException $e) {
    $repeatedPlaceholderRejected = strpos($e->getMessage(), ':dup') !== false;
}
check('the fake PDO rejects repeated named placeholders like native prepares do', $repeatedPlaceholderRejected);
$literalPlaceholderOk = true;
try {
    $fake->prepare("SELECT 1 FROM user WHERE note = ':dup :dup' AND id = :id");
} catch (RuntimeException $e) {
    $literalPlaceholderOk = false;
}
check('the fake PDO ignores placeholders inside SQL literals', $literalPlaceholderOk);
$bindMismatchRejected = false;
try {
    $mismatch = $fake->prepare('SELECT 1 FROM user WHERE id = :id');
    $mismatch->execute([':other' => 1]);
} catch (RuntimeException $e) {
    $bindMismatchRejected = strpos($e->getMessage(), ':id') !== false && strpos($e->getMessage(), ':other') !== false;
}
check('the fake PDO rejects a bound parameter set that does not match the SQL', $bindMismatchRejected);

pdtReset();
$res = panelDeleteExecute($fake, 1, 'wrong-name', '9001', false, $backupTmp);
check('confirm mismatch changes nothing', $res['code'] === 'confirm_mismatch' && $GLOBALS['PDT']['tx'] === ['begin', 'rollback'] && pdtWriteSql() === []);

pdtReset();
$GLOBALS['PDT']['active_panels'] = 1;
$res = panelDeleteExecute($fake, 1, 'Panel A', '9001', false, $backupTmp);
check('last active panel is refused inside the transaction', $res['code'] === 'last_active_panel' && $GLOBALS['PDT']['tx'] === ['begin', 'rollback'] && pdtWriteSql() === []);

pdtReset();
$GLOBALS['PDT']['busy'] = 1;
$res = panelDeleteExecute($fake, 1, 'Panel A', '9001', false, $backupTmp);
check('a fresh migration claim blocks the delete', $res['code'] === 'panel_busy' && ($res['obj']['invoices'] ?? 0) === 1 && $GLOBALS['PDT']['tx'] === ['begin', 'rollback']);

pdtReset();
$GLOBALS['PDT']['pending_payments'] = 1;
$res = panelDeleteExecute($fake, 1, 'Panel A', '9001', false, $backupTmp);
check('pending payments block the delete', $res['code'] === 'pending_payments' && ($res['obj']['payments'] ?? 0) >= 1 && $GLOBALS['PDT']['tx'] === ['begin', 'rollback']);

// I3: the inventory pending-payment check is a pre-lock snapshot; the recheck
// on the locked invoice ids must catch a payment created/transitioned after it.
pdtReset();
$GLOBALS['PDT']['locked_pending_payment_rows'] = [['id' => 1]];
$res = panelDeleteExecute($fake, 1, 'Panel A', '9001', false, $backupTmp);
check('a payment created after the inventory snapshot blocks the delete', $res['code'] === 'pending_payments' && ($res['obj']['payments'] ?? 0) === 1 && $GLOBALS['PDT']['tx'] === ['begin', 'rollback'] && pdtWriteSql() === []);
$pdLockedSql = implode("\n", pdtExecSql());
check('the payment rechecks are locking reads', preg_match('/FROM Payment_report[^;]*FOR UPDATE/', $pdLockedSql) === 1 && preg_match('/FROM service_other s WHERE[^;]*FOR UPDATE/', $pdLockedSql) === 1);

pdtReset();
$GLOBALS['PDT']['locked_pending_other_rows'] = [['id' => 8]];
$res = panelDeleteExecute($fake, 1, 'Panel A', '9001', false, $backupTmp);
check('a pending service_other created after the snapshot blocks the delete', $res['code'] === 'pending_payments' && ($res['obj']['payments'] ?? 0) === 1 && $GLOBALS['PDT']['tx'] === ['begin', 'rollback'] && pdtWriteSql() === []);

pdtReset();
$GLOBALS['PDT']['invoices'][0]['time_sell'] = (string) time();
$res = panelDeleteExecute($fake, 1, 'Panel A', '9001', false, $backupTmp);
check('live services need an explicit force', $res['code'] === 'live_services_remain' && ($res['obj']['invoices'] ?? 0) === 1);

pdtReset();
$GLOBALS['PDT']['invoices'][0]['time_sell'] = (string) time();
$GLOBALS['PDT']['delete_count'] = ['DELETE FROM invoice' => 2, 'DELETE FROM service_other' => 1];
$res = panelDeleteExecute($fake, 1, 'Panel A', '9001', true, $backupTmp);
check('forced delete still succeeds', $res['ok'] === true && $res['code'] === 'ok' && ($res['obj']['live_forced'] ?? false) === true);
$exec = pdtExecSql();
$deleteOrder = array_values(array_filter($exec, static fn($sql) => strpos($sql, 'DELETE FROM') !== false));
check('backup exists before the first delete', is_file($backupTmp . '/' . $res['backup']['sql_file']) && $GLOBALS['PDT']['tx'] === ['begin', 'commit']);
check('delete order: service_other, invoice, panel', strpos($deleteOrder[0], 'DELETE FROM service_other') !== false && strpos($deleteOrder[1], 'DELETE FROM invoice') !== false && strpos($deleteOrder[count($deleteOrder) - 1], 'DELETE FROM marzban_panel WHERE id = :panel_id') !== false);
check('product rows are disabled, never deleted', !in_array(true, array_map(static fn($sql) => strpos($sql, 'DELETE FROM product') !== false, $exec), true) && in_array(true, array_map(static fn($sql) => strpos($sql, "UPDATE product SET status_product = 'disable'") !== false, $exec), true));
check('Payment_report rows are never deleted', !in_array(true, array_map(static fn($sql) => strpos($sql, 'DELETE FROM Payment_report') !== false, $exec), true));
check('hide_panel entries are cleared, not deleted', in_array(true, array_map(static fn($sql) => strpos($sql, 'UPDATE botsaz SET hide_panel') !== false, $exec), true) && in_array(true, array_map(static fn($sql) => strpos($sql, 'UPDATE product SET hide_panel') !== false, $exec), true));
$execManifest = json_decode((string) file_get_contents($backupTmp . '/' . $res['backup']['manifest_file']), true);
$expectedInvoiceColumns = array_keys($GLOBALS['PDT']['invoices'][0]);
$actualInvoiceColumns = is_array($execManifest) ? (array) ($execManifest['tables']['invoice']['columns'] ?? []) : [];
sort($expectedInvoiceColumns);
sort($actualInvoiceColumns);
check('the backup carries every column of the deleted invoice rows', $actualInvoiceColumns === $expectedInvoiceColumns);
check('the product backup records the pre-delete status of rows disabled by Location', is_array($execManifest) && ($execManifest['tables']['product']['rows'] ?? 0) >= 1 && in_array('status_product', $execManifest['tables']['product']['columns'] ?? [], true));
check('the panel row backup carries no credential columns', array_intersect(['url_panel', 'username_panel', 'password_panel', 'secret_code', 'datelogin', 'proxies', 'inbounds'], $execManifest['tables']['marzban_panel']['columns'] ?? []) === []);

pdtReset();
$GLOBALS['PDT']['delete_count'] = ['DELETE FROM invoice' => 1]; // 2 rows expected, 1 deleted
$res = panelDeleteExecute($fake, 1, 'Panel A', '9001', true, $backupTmp);
check('a row-count mismatch rolls back', $res['code'] === 'error' && $GLOBALS['PDT']['tx'] === ['begin', 'rollback']);

pdtReset();
$notADir = tempnam(sys_get_temp_dir(), 'pdnotdir');
$res = panelDeleteExecute($fake, 1, 'Panel A', '9001', true, $notADir);
@unlink($notADir);
check('a backup failure deletes nothing', $res['code'] === 'backup_failed' && $GLOBALS['PDT']['tx'] === ['begin', 'rollback'] && pdtWriteSql() === []);
$pdExecuteSrc = extractFunction(src($root . '/panels/PanelDelete.php'), 'panelDeleteExecute');
check('backup call precedes every delete in the engine source', $pdExecuteSrc !== '' && strpos($pdExecuteSrc, 'panelDeleteWriteBackup(') !== false && strpos($pdExecuteSrc, 'panelDeleteWriteBackup(') < strpos($pdExecuteSrc, 'DELETE FROM'));

// --- the inventory shares one prepared-query source with the guards ---
pdtReset();
$fake->log = [];
$inventory = panelDeleteReferenceInventory($fake, 'Panel A');
check('inventory counts invoices, hidden rows and claims', ($inventory['invoices'] ?? -1) === 2 && ($inventory['botsaz_hidden'] ?? -1) === 1 && ($inventory['product_hidden'] ?? -1) === 1 && ($inventory['migrate_claims_active'] ?? -1) === 0);
$inventorySql = implode("\n", $fake->log);
check('inventory binds the panel name and never interpolates it', strpos($inventorySql, ':panel_name') !== false && strpos($inventorySql, 'Panel A') === false);

pdtReset();
$GLOBALS['PDT']['pending_payment_invoices'] = 1;
$res = panelDeleteExecute($fake, 1, 'Panel A', '9001', false, $backupTmp);
check('a pending payment linked only by id_invoice blocks the delete', $res['code'] === 'pending_payments' && ($res['obj']['payments'] ?? 0) >= 1);
check('the invoice read locks its rows before the claim check is trusted', preg_match('/FROM invoice WHERE Service_location = :panel_name[^;]*FOR UPDATE/', $pdExecuteSrc) === 1);

// --- hardening: hide_panel variants and terminal-only service_other deletes ---
function pdtExecParams(string $needle): array {
    $out = [];
    foreach ($GLOBALS['PDT']['exec'] as $entry) {
        if (strpos((string) $entry[0], $needle) !== false) {
            $out[] = (array) $entry[1];
        }
    }
    return $out;
}
pdtReset();
$GLOBALS['PDT']['panel']['name_panel'] = 'DE/2';
$GLOBALS['PDT']['botsaz'] = [['id' => 3, 'hide_panel' => '["DE\/2","Panel B"]']];
$GLOBALS['PDT']['delete_count'] = ['DELETE FROM invoice' => 2, 'DELETE FROM service_other' => 1];
$res = panelDeleteExecute($fake, 1, 'DE/2', '9001', false, $backupTmp);
$botsazSelectParams = pdtExecParams('SELECT id, hide_panel FROM botsaz');
$botsazBound = $botsazSelectParams === [] ? [] : array_merge(...array_map('array_values', $botsazSelectParams));
check('escaped hide entries are fetched by their JSON-escaped form', in_array('%DE\/2%', $botsazBound, true));
$botsazUpdates = array_values(array_filter($GLOBALS['PDT']['exec'], static fn($e) => strpos((string) $e[0], 'UPDATE botsaz SET hide_panel') !== false));
check('escaped hide entries are cleared and re-encoded', count($botsazUpdates) === 1 && ($botsazUpdates[0][1][':hide_panel'] ?? '') === '["Panel B"]');
$botsazLock = array_values(array_filter(pdtExecSql(), static fn($sql) => strpos($sql, 'SELECT id, hide_panel FROM botsaz WHERE') === 0));
$productLock = array_values(array_filter(pdtExecSql(), static fn($sql) => strpos($sql, 'SELECT id, Location, status_product, hide_panel FROM product WHERE') === 0));
check('hide_panel rows are locked before their rewrite', count($botsazLock) === 1 && count($productLock) === 1 && strpos($botsazLock[0], 'FOR UPDATE') !== false && strpos($productLock[0], 'FOR UPDATE') !== false);
$variantManifest = json_decode((string) file_get_contents($backupTmp . '/' . $res['backup']['manifest_file']), true);
check('escaped hide rows are backed up before clearing', is_array($variantManifest) && ($variantManifest['tables']['botsaz']['rows'] ?? 0) === 1);

pdtReset();
$GLOBALS['PDT']['products_location'] = [];
$GLOBALS['PDT']['products_hide'] = [['id' => 9, 'hide_panel' => '["panel a","Panel B"]']];
$GLOBALS['PDT']['delete_count'] = ['DELETE FROM invoice' => 2, 'DELETE FROM service_other' => 1];
$res = panelDeleteExecute($fake, 1, 'Panel A', '9001', false, $backupTmp);
$productUpdates = array_values(array_filter($GLOBALS['PDT']['exec'], static fn($e) => strpos((string) $e[0], 'UPDATE product SET hide_panel') !== false));
check('hide entries are cleared case-insensitively', count($productUpdates) === 1 && ($productUpdates[0][1][':hide_panel'] ?? '') === '["Panel B"]');

pdtReset();
$GLOBALS['PDT']['row_count'] = static function (string $sql) {
    if (strpos($sql, 'DELETE FROM service_other') !== false) {
        return strpos($sql, "LOWER(COALESCE(status, '')) IN (") !== false ? 0 : 1;
    }
    if (strpos($sql, 'DELETE FROM invoice') !== false) return 2;
    return 1;
};
$res = panelDeleteExecute($fake, 1, 'Panel A', '9001', true, $backupTmp);
$serviceOtherDeletes = array_values(array_filter($GLOBALS['PDT']['exec'], static fn($e) => strpos((string) $e[0], 'DELETE FROM service_other') !== false));
check('the service_other delete re-checks the terminal status', count($serviceOtherDeletes) === 1 && strpos((string) $serviceOtherDeletes[0][0], "LOWER(COALESCE(status, '')) IN (") !== false);
check('a service_other that stopped being terminal rolls back', $res['code'] === 'error' && $GLOBALS['PDT']['tx'] === ['begin', 'rollback']);

// --- Task 3: live-service migration batch ---
class PanelDeleteFakeMigrator {
    public array $calls = [];
    public array $results = [];
    public function migrate($id, $target, $actor, $token, $options = []) {
        $this->calls[] = ['id' => $id, 'target' => $target, 'actor' => $actor, 'token' => $token, 'options' => $options];
        return array_shift($this->results) ?? ['ok' => true, 'phase' => 'done', 'reason' => '', 'source_removed' => true];
    }
}
class PanelDeleteFakePanel {
    public array $users = [];
    public array $calls = [];
    public function DataUser($panelName, $username) { $this->calls[] = [$panelName, $username]; return $this->users[$username] ?? ['status' => 'Unsuccessful']; }
}
function pdMigratePdo(array $invoices): PanelDeleteFakePdo {
    pdtReset();
    $GLOBALS['PDT']['invoices'] = $invoices;
    $GLOBALS['PDT']['fetch'] = function (string $sql, array $params) use ($invoices) {
        if (strpos($sql, 'FROM marzban_panel WHERE id = :panel_id') !== false) return ['id' => 1, 'name_panel' => 'Panel A', 'code_panel' => 'CA', 'type' => 'marzban', 'status' => 'active'];
        if (strpos($sql, 'FROM marzban_panel WHERE code_panel = :target_code') !== false) return ['id' => 2, 'name_panel' => 'Panel B', 'code_panel' => 'PB', 'type' => 'marzban', 'status' => 'active'];
        if (strpos($sql, 'FROM invoice WHERE id_invoice = :id_invoice') !== false) {
            foreach ($invoices as $invoice) { if ($invoice['id_invoice'] === ($params[':id_invoice'] ?? '')) return $invoice; }
        }
        return false;
    };
    return new PanelDeleteFakePdo();
}
$now = time();
$invoices = [
    ['id_invoice' => 'INV-TIME', 'id_user' => '42', 'username' => 'timeuser', 'Service_location' => 'Panel A', 'time_sell' => (string) ($now - 86400), 'Service_time' => '30', 'Status' => 'active'],
    ['id_invoice' => 'INV-TRAFFIC', 'id_user' => '43', 'username' => 'trafficuser', 'Service_location' => 'Panel A', 'time_sell' => (string) ($now - 400 * 86400), 'Service_time' => '30', 'Status' => 'active'],
    ['id_invoice' => 'INV-EXPIRED', 'id_user' => '44', 'username' => 'expireduser', 'Service_location' => 'Panel A', 'time_sell' => (string) ($now - 400 * 86400), 'Service_time' => '30', 'Status' => 'active'],
    ['id_invoice' => 'INV-DEADPANEL', 'id_user' => '45', 'username' => 'deaduser', 'Service_location' => 'Panel A', 'time_sell' => (string) $now, 'Service_time' => '30', 'Status' => 'disabled'],
];
$migrator = new PanelDeleteFakeMigrator();
$panel = new PanelDeleteFakePanel();
$panel->users = [
    'trafficuser' => ['status' => 'active', 'data_limit' => 1000, 'used_traffic' => 200],
    'expireduser' => ['status' => 'active', 'data_limit' => 1000, 'used_traffic' => 1000],
    // deaduser missing -> Unsuccessful
];
$state = panelDeleteMigrateBatch(pdMigratePdo($invoices), $migrator, $panel, 1, 'PB', '9001', [], 20);
check('only live invoices are migrated', array_column($migrator->calls, 'id') === ['INV-TRAFFIC', 'INV-TIME']);
check('the migrator gets target, actor and a per-invoice token', ($migrator->calls[0]['target'] ?? '') === 'PB' && ($migrator->calls[0]['actor'] ?? '') === '9001' && strlen((string) ($migrator->calls[0]['token'] ?? '')) === 32);
check('an unreachable source stops the batch', $state['ok'] === false && $state['code'] === 'source_unreachable' && $state['reachable'] === false && count($migrator->calls) === 2);
check('items carry the frozen five keys', array_keys($state['items'][0]) === ['id_invoice', 'phase', 'reason', 'ok', 'source_removed']);
check('batch size is capped', (function () use ($invoices) {
    $m = new PanelDeleteFakeMigrator();
    $p = new PanelDeleteFakePanel();
    $p->users = ['timeuser' => ['status' => 'active', 'data_limit' => 0, 'used_traffic' => 0]];
    $s = panelDeleteMigrateBatch(pdMigratePdo($invoices), $m, $p, 1, 'PB', '9001', [], 100);
    return $s['batch_size'] === 20;
})());
check('missing target is a frozen error', panelDeleteMigrateBatch(pdMigratePdo($invoices), $migrator, $panel, 1, 'NOPE', '9001', [], 20)['code'] === 'not_found');

// Cursor continuation is the shipped bulk run's: re-select the ordered ids, resume after the cursor id.
$cursorInvoices = [
    ['id_invoice' => 'INV-A', 'id_user' => '1', 'username' => 'ca', 'Service_location' => 'Panel A', 'time_sell' => (string) ($now - 10 * 86400), 'Service_time' => '30', 'Status' => 'active'],
    ['id_invoice' => 'INV-B', 'id_user' => '2', 'username' => 'cb', 'Service_location' => 'Panel A', 'time_sell' => (string) ($now - 9 * 86400), 'Service_time' => '30', 'Status' => 'active'],
];
$cursorMigrator = new PanelDeleteFakeMigrator();
$cursorPanel = new PanelDeleteFakePanel();
$firstBatch = panelDeleteMigrateBatch(pdMigratePdo($cursorInvoices), $cursorMigrator, $cursorPanel, 1, 'PB', '9001', [], 1);
check('a capped batch returns the last processed id as the cursor', $firstBatch['processed'] === 1 && $firstBatch['next_cursor'] === 'INV-A');
$secondBatch = panelDeleteMigrateBatch(pdMigratePdo($cursorInvoices), $cursorMigrator, $cursorPanel, 1, 'PB', '9001', ['next_cursor' => $firstBatch['next_cursor']], 1);
check('the cursor resumes after the last processed id', $secondBatch['processed'] === 1 && ($cursorMigrator->calls[1]['id'] ?? '') === 'INV-B');

// C2: an aborted batch must never advance the cursor past an unprocessed id
// and must count the unprocessed ids as remaining.
$abortInvoices = [
    ['id_invoice' => 'INV-A', 'id_user' => '1', 'username' => 'aliveuser', 'Service_location' => 'Panel A', 'time_sell' => (string) ($now - 200 * 86400), 'Service_time' => '300', 'Status' => 'active'],
    ['id_invoice' => 'INV-B', 'id_user' => '2', 'username' => 'deaduser', 'Service_location' => 'Panel A', 'time_sell' => (string) ($now - 100 * 86400), 'Service_time' => '30', 'Status' => 'active'],
    ['id_invoice' => 'INV-C', 'id_user' => '3', 'username' => 'lateuser', 'Service_location' => 'Panel A', 'time_sell' => (string) ($now - 50 * 86400), 'Service_time' => '60', 'Status' => 'active'],
];
$abortPanel = new PanelDeleteFakePanel();
$abortPanel->users = ['aliveuser' => ['status' => 'active', 'data_limit' => 0, 'used_traffic' => 0]];
$abortMigrator = new PanelDeleteFakeMigrator();
$abort = panelDeleteMigrateBatch(pdMigratePdo($abortInvoices), $abortMigrator, $abortPanel, 1, 'PB', '9001', [], 2);
check('an aborted batch keeps the cursor on the last processed id', $abort['code'] === 'source_unreachable' && $abort['reachable'] === false && $abort['processed'] === 1 && $abort['next_cursor'] === 'INV-A' && $abort['remaining'] === 2);
check('an aborted batch does not run the unprocessed ids', array_column($abortMigrator->calls, 'id') === ['INV-A']);
$resumeAbort = panelDeleteMigrateBatch(pdMigratePdo($abortInvoices), new PanelDeleteFakeMigrator(), $abortPanel, 1, 'PB', '9001', ['next_cursor' => 'INV-A'], 2);
check('a resumed abort with nothing processed keeps the incoming cursor', $resumeAbort['processed'] === 0 && $resumeAbort['next_cursor'] === 'INV-A' && $resumeAbort['remaining'] === 2);

// --- Task 4: bot FSM wiring ---
$adminSrc = src($root . '/admin.php');
$deleteFlow = between($adminSrc, "} elseif (\$text == \$textbotlang['keyboard']['deletePanel']", "} elseif (\$text == \$textbotlang['Admin']['btnKeyboard']['manageUser']");
check('bot delete flow exists and is the options entry', $deleteFlow !== '' && strpos($deleteFlow, 'paneldelete_options') !== false);
check('bot options and callbacks are administrator-gated', substr_count($deleteFlow, "\$adminrulecheck['rule'] == \"administrator\"") >= 3);
check('bot callbacks carry ids only', preg_match_all('/pd_[bmcnd](?:_\d+){0,2}/', $deleteFlow) >= 3 && strpos($deleteFlow, 'pd_b_') !== false && strpos($deleteFlow, 'pd_t_') !== false);
check('bot delete-all runs through the shared engine', strpos($deleteFlow, 'panelDeleteExecute(') !== false);
check('bot migration runs through the shared batch', strpos($deleteFlow, 'panelDeleteMigrateBatch(') !== false && strpos($deleteFlow, 'panelDeleteBotMigrator(') !== false);
$botMigratorSrc = extractFunction($adminSrc, 'panelDeleteBotMigrator');
check('bot migrator reuses the shipped notifier templates', $botMigratorSrc !== '' && strpos($botMigratorSrc, 'new PanelMigrator(') !== false && strpos($botMigratorSrc, "\$texts['users']['panelMigrated']['notice']") !== false && strpos($botMigratorSrc, "\$adminTexts['panel']['panelMigrateReportLine']") !== false);
check('bot never deletes invoices inline', strpos($deleteFlow, 'DELETE FROM invoice') === false);
check('bot reads explicit panel columns only', strpos($deleteFlow, 'select("marzban_panel", "*"') === false);
check('bot typed confirm compares the DB panel name', strpos($deleteFlow, 'paneldelete_confirm_backup') !== false && strpos($deleteFlow, 'name_panel') !== false && strpos($deleteFlow, 'sprintf($textbotlang[\'Admin\'][\'panelDelete\'][\'backupConfirmAsk\']') !== false);
check('bot messages escape the panel name', strpos($deleteFlow, 'htmlspecialchars(') !== false);
check('bot audits and clears its state', strpos($deleteFlow, 'error_log(') !== false && strpos($deleteFlow, 'panelDeleteBotState($from_id, [])') !== false);

check('index.php loads the shared engine', strpos(src($root . '/index.php'), "require_once 'panels/PanelDelete.php';") !== false);
foreach (['fa', 'en', 'ru', 'zh'] as $langCode) {
    check("{$langCode} has the panelDelete group", strpos(src($root . '/lang/' . $langCode . '.php'), "'panelDelete' =>") !== false);
}
$faSrcGroup = src($root . '/lang/fa.php');
$faGroupPos = strpos($faSrcGroup, "'panelDelete' =>");
$faGroup = $faGroupPos === false ? '' : substr($faSrcGroup, $faGroupPos, 12000);
check('fa panelDelete copy is translated', $faGroup !== '' && strpos($faGroup, "'options' =>") !== false && preg_match('/[\x{0600}-\x{06FF}]/u', $faGroup) === 1);

// C1: Processing_value is TEXT NOT NULL; clearing must write '' and never NULL.
// Kept last: the test-local update() double stays defined for the rest of the
// process, so no later check may depend on the production helper.
$botStateDb = new PDO('sqlite::memory:');
$botStateDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$botStateDb->exec('CREATE TABLE user (id TEXT PRIMARY KEY, Processing_value TEXT NOT NULL)');
$botStateDb->exec("INSERT INTO user (id, Processing_value) VALUES ('9001', '')");
function update($table, $field, $newValue, $whereField = null, $whereValue = null) {
    global $botStateDb;
    $stmt = $botStateDb->prepare("UPDATE $table SET $field = :value WHERE $whereField = :where");
    $stmt->bindValue(':value', $newValue, $newValue === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $stmt->bindValue(':where', $whereValue);
    $stmt->execute();
}
eval(extractFunction($adminSrc, 'panelDeleteBotState'));
$botStateCleared = true;
try {
    panelDeleteBotState('9001', []);
} catch (Throwable $e) {
    $botStateCleared = false;
}
$botStateValue = $botStateDb->query("SELECT Processing_value FROM user WHERE id = '9001'")->fetchColumn();
check('clearing the bot FSM writes an empty string into the NOT NULL column', $botStateCleared && $botStateValue === '');
panelDeleteBotState('9001', ['panel_id' => 7, 'force' => true]);
$botStateStored = (string) $botStateDb->query("SELECT Processing_value FROM user WHERE id = '9001'")->fetchColumn();
check('the bot FSM still stores its JSON state', json_decode($botStateStored, true) === ['panel_id' => 7, 'force' => true]);

echo $fail === 0 ? "\nALL PANEL DELETE CHECKS PASSED\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
