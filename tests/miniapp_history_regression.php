<?php
/**
 * Mini app history regression.
 *
 * Static: order_history is dispatched, reads both invoice and service_other
 * for the authenticated caller only, keeps every status, paginates with meta
 * and never selects secret columns. payment_history keeps its legacy row
 * shape while gaining page/limit/status and meta.
 *
 * Behavioral: the pure helpers are extracted and exercised (status groups,
 * merged kinds + ordering, filters, pagination clamps).
 */
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $name . "\n";
    if (!$ok) {
        $fail++;
    }
}
function src(string $path): string
{
    $content = @file_get_contents($path);
    return $content === false ? '' : $content;
}
function between(string $source, string $start, string $end): string
{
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
/** Extract a top-level function with the tokenizer (braces inside strings safe). */
function extractFunction(string $source, string $name): string
{
    $tokens = token_get_all($source);
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
            continue;
        }
        $j = $i + 1;
        while ($j < $count && is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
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

$miniapp = src($root . '/api/miniapp.php');
$ordersSrc = between($miniapp, 'function mini_order_history(', 'function mini_order_status(');
$paymentsSrc = between($miniapp, 'function mini_payment_history(', 'function mini_agent_context(');
$mergeSrc = extractFunction($miniapp, 'mini_order_history_merge');
$rowSrc = extractFunction($miniapp, 'mini_order_history_row');
$normalizeSrc = extractFunction($miniapp, 'mini_history_status_normalize');
$filterNormalizeSrc = extractFunction($miniapp, 'mini_order_filter_normalize');
$filterSrc = extractFunction($miniapp, 'mini_order_history_filter');
$paginationSrc = extractFunction($miniapp, 'mini_history_pagination');
$timeSrc = extractFunction($miniapp, 'mini_invoice_time_ts');
$scalarIntSrc = extractFunction($miniapp, 'mini_scalar_int');

// --- order_history static ---
check('order_history is dispatched', strpos($miniapp, "'order_history' => mini_order_history(") !== false);
check('GET requests carry the status filter', strpos($miniapp, '\'status\' => isset($_GET[\'status\'])') !== false);
check('order_history is a GET handler', strpos($ordersSrc, "if (\$method !== 'GET')") !== false);
check(
    'order_history reads invoices and service_other',
    strpos($ordersSrc, 'FROM invoice WHERE id_user = ?') !== false
    && strpos($ordersSrc, 'FROM service_other WHERE id_user = ?') !== false
);
check(
    'order_history filters invoices to main-bot rows like payment_history',
    ($invoiceSelectPos = strpos($ordersSrc, 'FROM invoice')) !== false
    && strpos(substr($ordersSrc, $invoiceSelectPos), 'bottype IS NULL OR bottype') !== false
    && strpos(substr($ordersSrc, 0, $invoiceSelectPos), 'bottype') === false
);
check(
    'order_history bounds each source to its newest rows',
    strpos($ordersSrc, 'ORDER BY CAST(time_sell AS UNSIGNED) DESC LIMIT 500') !== false
    && strpos($ordersSrc, 'ORDER BY id DESC LIMIT 500') !== false
);
check(
    'order_history is scoped to the authenticated caller',
    strpos($ordersSrc, "\$usercheck['id']") !== false
    && substr_count($ordersSrc, 'id_user = ?') === 2
);
check(
    'order_history uses prepared statements',
    substr_count($ordersSrc, '$pdo->prepare(') === 2
);
check(
    'order_history keeps every invoice status (no status whitelist)',
    strpos($ordersSrc, 'Status IN') === false && strpos($ordersSrc, 'Status =') === false
);
check(
    'order_history merges both kinds',
    strpos($mergeSrc, "mini_order_history_row(\$row, 'invoice')") !== false
    && strpos($mergeSrc, "mini_order_history_row(\$row, 'service')") !== false
    && strpos($rowSrc, "'kind' => \$kind") !== false
);
check(
    'order_history sorts newest first and tolerates bad times',
    strpos($mergeSrc, 'mini_invoice_time_ts(') !== false
    && strpos($mergeSrc, "return \$b['ts'] <=> \$a['ts'];") !== false
    && strpos($mergeSrc, "if (\$a['ts'] === null)") !== false
);
check(
    'order_history caps limit and clamps page',
    strpos($paginationSrc, 'min((int) $rawLimit, $maxLimit)') !== false
    && strpos($paginationSrc, 'if ($page > 1000000)') !== false
);
check(
    'order_history returns pagination meta',
    strpos($ordersSrc, "'currentPage' => \$page") !== false
    && strpos($ordersSrc, "'totalPages' =>") !== false
    && strpos($ordersSrc, "'totalItems' => \$totalItems") !== false
    && strpos($ordersSrc, "'limit' => \$limit") !== false
);
check(
    'order_history returns the required public fields',
    strpos($rowSrc, "'kind' =>") !== false
    && strpos($rowSrc, "'id' =>") !== false
    && strpos($rowSrc, "'username' =>") !== false
    && strpos($rowSrc, "'product' =>") !== false
    && strpos($rowSrc, "'price' =>") !== false
    && strpos($rowSrc, "'status' =>") !== false
    && strpos($rowSrc, "'time' =>") !== false
    && strpos($rowSrc, "'pending' =>") !== false
);
check(
    'order_history understands the pending filter',
    strpos($filterSrc, "\$filter === 'pending'") !== false
    && strpos($filterSrc, "return \$item['pending'] === true;") !== false
);
check(
    'order_history never exposes bot or panel secrets',
    strpos($ordersSrc, 'bot_token') === false
    && strpos($ordersSrc, 'Service_location') === false
    && strpos($ordersSrc, 'id_payment') === false
    && strpos($ordersSrc, 'dec_not_confirmed') === false
    && strpos($rowSrc, 'output') === false
);

// --- payment_history static ---
check(
    'payment_history keeps the legacy row fields',
    strpos($paymentsSrc, 'id_order, price, Payment_Method, payment_Status, time, reconciled, refunded_at') !== false
);
check(
    'payment_history is scoped and prepared',
    strpos($paymentsSrc, 'id_user = :user_id') !== false
    && strpos($paymentsSrc, '(bottype IS NULL OR bottype = \'\')') !== false
    && substr_count($paymentsSrc, '$pdo->prepare(') === 2
);
check(
    'payment_history paginates with meta',
    strpos($paymentsSrc, 'mini_history_pagination($data, 20, 20)') !== false
    && strpos($paymentsSrc, "'currentPage' => \$page") !== false
    && strpos($paymentsSrc, "'totalPages' =>") !== false
    && strpos($paymentsSrc, 'LIMIT :limit OFFSET :offset') !== false
);
check(
    'payment_history supports the status groups',
    strpos($paymentsSrc, "'pending' =>") !== false
    && strpos($paymentsSrc, "'paid' =>") !== false
    && strpos($paymentsSrc, "'failed' =>") !== false
    && strpos($paymentsSrc, "'refunded' =>") !== false
);

// --- Behavioral helpers ---
if ($mergeSrc === '' || $rowSrc === '' || $normalizeSrc === '' || $filterNormalizeSrc === '' || $filterSrc === '' || $paginationSrc === '' || $timeSrc === '' || $scalarIntSrc === '') {
    check('history helpers are extractable', false);
} else {
    eval($timeSrc);
    eval($scalarIntSrc);
    eval($normalizeSrc);
    eval($filterNormalizeSrc);
    eval($filterSrc);
    eval($rowSrc);
    eval($mergeSrc);
    eval($paginationSrc);

    check('pagination: order_history defaults', mini_history_pagination([]) === [1, 10]);
    check('pagination: order_history caps an explicit limit at 10', mini_history_pagination(['limit' => 50]) === [1, 10]);
    check('pagination: clamps page and keeps limit', mini_history_pagination(['page' => 3, 'limit' => 5]) === [3, 5]);
    check('pagination: zero values fall back', mini_history_pagination(['page' => 0, 'limit' => 0]) === [1, 10]);
    check('pagination: page is clamped before the offset', mini_history_pagination(['page' => 5000000]) === [1000000, 10]);
    check('pagination: payment_history keeps the 20-row default', mini_history_pagination([], 20, 20) === [1, 20]);
    check('pagination: payment_history caps an explicit limit at 20', mini_history_pagination(['limit' => 50], 20, 20) === [1, 20]);
    check('pagination: payment_history honors a small explicit limit', mini_history_pagination(['limit' => 5], 20, 20) === [1, 5]);

    $statusCases = [
        ['active', 'invoice', 'active'],
        ['end_of_time', 'invoice', 'expired'],
        ['end_of_volume', 'invoice', 'expired'],
        ['expire', 'invoice', 'expired'],
        ['sendedwarn', 'invoice', 'on_hold'],
        ['send_on_hold', 'invoice', 'on_hold'],
        ['removebyadmin', 'invoice', 'removed'],
        ['removebyuser', 'invoice', 'removed'],
        ['disablebyadmin', 'invoice', 'removed'],
        ['disabledn', 'invoice', 'removed'],
        ['removeTime', 'invoice', 'removed'],
        ['removevolume', 'invoice', 'removed'],
        ['paid', 'invoice', 'active'],
        ['Unpaid', 'invoice', 'unpaid'],
        ['failed', 'invoice', 'failed'],
        ['Unsuccessful', 'invoice', 'failed'],
        ['', 'invoice', 'unknown'],
        ['paid', 'service', 'active'],
        ['', 'service', 'active'],
        ['unpaid', 'service', 'unpaid'],
        ['failed', 'service', 'failed'],
        ['mystery', 'invoice', 'mystery'],
    ];
    foreach ($statusCases as [$raw, $kind, $expected]) {
        check("status: {$kind}/{$raw} -> {$expected}", mini_history_status_normalize($raw, $kind) === $expected);
    }

    $filterCases = [
        ['disabledn', 'removed'],
        ['removevolume', 'removed'],
        ['removeTime', 'removed'],
        ['expire', 'expired'],
        ['paid', 'active'],
        ['pending', 'pending'],
        ['', ''],
    ];
    foreach ($filterCases as [$raw, $expected]) {
        check("filter alias: '{$raw}' -> '{$expected}'", mini_order_filter_normalize($raw) === $expected);
    }

    $invoiceRows = [
        ['id_invoice' => 'INV-1', 'username' => 'u1', 'name_product' => 'Plan A', 'price_product' => '50000', 'Status' => 'active', 'time_sell' => '1700000000'],
        ['id_invoice' => 'INV-2', 'username' => 'u2', 'name_product' => 'Plan B', 'price_product' => '20000', 'Status' => 'unpaid', 'time_sell' => '2024/01/01 10:00:00'],
        ['id_invoice' => 'INV-3', 'username' => 'u3', 'name_product' => 'Plan C', 'price_product' => '10000', 'Status' => 'removebyuser', 'time_sell' => ''],
    ];
    $serviceRows = [
        ['id' => 7, 'username' => 'u1', 'type' => 'extend_user', 'price' => '15000', 'status' => 'paid', 'time' => '2023/12/31 09:00:00'],
        ['id' => 8, 'username' => 'u2', 'type' => 'extra_user', 'price' => '5000', 'status' => 'unpaid', 'time' => '1700000100'],
    ];
    $merged = mini_order_history_merge($invoiceRows, $serviceRows);
    check('merge: both tables are included', count($merged) === 5);
    check(
        'merge: kinds are tagged',
        count(array_filter($merged, fn(array $item): bool => $item['kind'] === 'invoice')) === 3
        && count(array_filter($merged, fn(array $item): bool => $item['kind'] === 'service')) === 2
    );
    check('merge: sorted by time desc', $merged[0]['id'] === 'INV-2' && $merged[1]['id'] === '7' && $merged[2]['id'] === '8' && $merged[3]['id'] === 'INV-1');
    check('merge: unparseable time sorts last', end($merged)['id'] === 'INV-3');
    check('merge: product label is carried', $merged[0]['product'] === 'Plan B' && $merged[1]['product'] === 'extend_user');
    check('merge: prices are integers', $merged[0]['price'] === 20000 && $merged[1]['price'] === 15000);
    check('merge: unpaid rows are pending', $merged[0]['pending'] === true && $merged[3]['pending'] === false);
    check('merge: service paid is active', $merged[1]['status'] === 'active' && $merged[2]['status'] === 'unpaid');

    check('filter: all keeps everything', count(mini_order_history_filter($merged, '')) === 5);
    check('filter: pending only unpaid', array_column(mini_order_history_filter($merged, 'pending'), 'id') === ['INV-2', '8']);
    check('filter: active includes paid service', array_column(mini_order_history_filter($merged, 'active'), 'id') === ['7', 'INV-1']);
    check('filter: expired group', mini_order_history_filter($merged, 'expired') === []);
    check('filter: removed group', array_column(mini_order_history_filter($merged, 'removed'), 'id') === ['INV-3']);
}

echo $fail === 0 ? "\nALL MINIAPP HISTORY CHECKS PASSED\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
