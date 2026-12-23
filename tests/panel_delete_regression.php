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
check('manifest lists no credential columns and no absolute path', array_intersect(['url_panel', 'username_panel', 'password_panel', 'secret_code', 'datelogin', 'proxies', 'inbounds'], $manifest['tables']['marzban_panel']['columns'] ?? []) === [] && strpos(json_encode($manifest), $backupDir) === false);

echo $fail === 0 ? "\nALL PANEL DELETE CHECKS PASSED\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
