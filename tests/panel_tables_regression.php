<?php
/**
 * Static regression guards for the panel list/profile pages:
 *
 * 1. service.php filters the real service_other.status values
 *    (paid/unpaid/failed) instead of the old UI-only done/pending/reject,
 *    maps them to localized labels and has labels for every real type.
 * 2. Status fallback labels are escaped before being echoed inside a tag.
 * 3. payment.php's empty state spans all 7 columns and the pager uses the
 *    CSS classes that style.css actually defines (dis/cur).
 * 4. user.php computes profile stats with SQL aggregates over every row,
 *    not from the truncated latest 30/20 history lists, and labels those
 *    history lists as truncated.
 * 5. service/payment/invoice clamp ?page= to the last real page before
 *    running the data query.
 *
 * Run with: php tests/panel_tables_regression.php
 */

$root = dirname(__DIR__);
$servicePage = file_get_contents($root . '/panel/service.php');
$paymentPage = file_get_contents($root . '/panel/payment.php');
$invoicePage = file_get_contents($root . '/panel/invoice.php');
$userPage = file_get_contents($root . '/panel/user.php');

$failures = [];
function check(string $description, bool $condition): void
{
    global $failures;
    if ($condition) {
        echo "PASS: $description\n";
    } else {
        $failures[] = $description;
        echo "FAIL: $description\n";
    }
}

/* ------------------------------------------------------------------ *
 * 1. service_other status filter/labels/type labels
 * ------------------------------------------------------------------ */

check('service pages loaded', $servicePage !== '');

foreach (['paid', 'unpaid', 'failed'] as $status) {
    check(
        "service filter submits the real status value: $status",
        strpos($servicePage, 'value="' . $status . '"') !== false
    );
}

foreach (['done', 'pending', 'reject'] as $status) {
    check(
        "service filter no longer submits the old value: $status",
        strpos($servicePage, '<option value="' . $status . '"') === false
    );
}

check(
    'service submitted status is restricted to paid/unpaid/failed',
    strpos($servicePage, "in_array(\$status, ['paid', 'unpaid', 'failed'], true)") !== false
);
check(
    'service status query parameter is scalar-guarded',
    strpos($servicePage, "is_string(\$_GET['status'] ?? null) ? \$_GET['status'] : ''") !== false
);
check(
    'paid filter includes legacy NULL rows',
    strpos($servicePage, 'status IS NULL') !== false
    && strpos($servicePage, "status = ? OR status IS NULL OR status = ''") !== false
);
check(
    'paid status renders a localized label',
    preg_match("/'paid'\s*=>\s*\['tag-ok',\s*\\\$textbotlang/", $servicePage) === 1
);
check(
    'unpaid status renders a localized label',
    preg_match("/'unpaid'\s*=>\s*\['tag-warn',\s*\\\$textbotlang/", $servicePage) === 1
);
check(
    'failed status renders a localized label',
    preg_match("/'failed'\s*=>\s*\['tag-no',\s*\\\$textbotlang/", $servicePage) === 1
);
check(
    'extend_user_by_admin has a type label',
    strpos($servicePage, "'extend_user_by_admin' =>") !== false
);
check(
    'import_sub has a type label',
    strpos($servicePage, "'import_sub' =>") !== false
);

/* ------------------------------------------------------------------ *
 * 2. Escaped fallback status labels
 * ------------------------------------------------------------------ */

foreach (['service.php' => $servicePage, 'payment.php' => $paymentPage, 'invoice.php' => $invoicePage] as $name => $source) {
    check(
        "$name escapes the rendered status label",
        strpos($source, 'htmlspecialchars((string) $lbl)') !== false
    );
    check(
        "$name does not echo the fallback status label raw",
        strpos($source, '<span class="tag <?= $cls ?>"><?= $lbl ?></span>') === false
    );
}

/* ------------------------------------------------------------------ *
 * 3. payment table empty state and pager classes
 * ------------------------------------------------------------------ */

check('payment.php loaded', $paymentPage !== '');
check(
    'payment empty state spans all 7 columns',
    strpos($paymentPage, '<td colspan="7">') !== false
);

$pagerStart = strpos($paymentPage, '<div class="pager">');
$pagerEnd = $pagerStart === false ? false : strpos($paymentPage, '</div>', $pagerStart);
$pager = ($pagerStart === false || $pagerEnd === false)
    ? ''
    : substr($paymentPage, $pagerStart, $pagerEnd - $pagerStart);

check('payment pager located', $pager !== '');
check(
    'payment pager uses the defined disabled class',
    strpos($pager, "'dis'") !== false
);
check(
    'payment pager uses the defined current-page class',
    strpos($pager, "'cur'") !== false
);
check(
    'payment pager does not use the undefined disabled class',
    strpos($pager, "'disabled'") === false
);
check(
    'payment pager does not use the undefined active class',
    strpos($pager, "'active'") === false
);

/* ------------------------------------------------------------------ *
 * 4. Profile stats are SQL aggregates, not truncated-list scans
 * ------------------------------------------------------------------ */

check('user.php loaded', $userPage !== '');
check(
    'invoice stats count all rows grouped by Status',
    strpos($userPage, 'SELECT Status, COUNT(*) AS total FROM invoice WHERE id_user = ? GROUP BY Status') !== false
);
check(
    'spent total is an SQL SUM over paid invoice statuses',
    strpos($userPage, 'COALESCE(SUM(price_product), 0) AS total') !== false
    && strpos($userPage, "Status IN ('active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold')") !== false
);
check(
    'payment stats count all rows grouped by payment_Status',
    strpos($userPage, 'SELECT payment_Status, COUNT(*) AS total FROM Payment_report WHERE id_user = ? GROUP BY payment_Status') !== false
);
check(
    'invoice status aggregates normalize case before comparing',
    strpos($userPage, "\$invoiceStatus = strtolower(trim((string) (\$row['Status'] ?? '')));") !== false
    && strpos($userPage, "if (\$invoiceStatus === 'active')") !== false
    && strpos($userPage, "in_array(\$invoiceStatus, ['end_of_time', 'end_of_volume', 'expired'], true)") !== false
    && strpos($userPage, "(\$row['Status'] ?? '') === 'active'") === false
);
check(
    'payment status aggregates normalize case before comparing',
    strpos($userPage, "\$paymentStatus = strtolower(trim((string) (\$row['payment_Status'] ?? '')));") !== false
    && strpos($userPage, "in_array(\$paymentStatus, ['paid', 'success'], true)") !== false
    && strpos($userPage, "in_array(\$row['payment_Status'] ?? '', ['paid', 'success'], true)") === false
);
check(
    'conversion rate uses the full payment aggregate',
    strpos($userPage, '$convRate = $paymentTotal > 0 ? round($paidCount / $paymentTotal * 100) : 0;') !== false
);
check(
    'total spent no longer sums the truncated invoice list',
    strpos($userPage, 'array_sum(array_column($invoices') === false
);
check(
    'active/expired stats no longer scan the truncated invoice list',
    strpos($userPage, 'array_filter($invoices') === false
);
check(
    'paid/conversion stats no longer scan the truncated payment list',
    strpos($userPage, 'array_filter($payments') === false
);
check(
    'invoice history table is labelled as latest 30',
    strpos($userPage, "dashRecentOrders'] ?> (30)") !== false
);
check(
    'payment history table is labelled as a 20-row sample',
    strpos($userPage, "paymentTransactionsTitle'] ?> (20)") !== false
);

/* ------------------------------------------------------------------ *
 * 5. Page clamping happens before the data query
 * ------------------------------------------------------------------ */

foreach (['service.php' => $servicePage, 'payment.php' => $paymentPage, 'invoice.php' => $invoicePage] as $name => $source) {
    $totalPagesPos = strpos($source, '$totalPages = max(1, (int) ceil($total / $perPage));');
    $clampPos = strpos($source, '$page = min($page, $totalPages);');
    $offsetPos = strpos($source, '$offset = ($page - 1) * $perPage;');
    $dataPos = strpos($source, 'LIMIT $perPage OFFSET $offset');

    check(
        "$name clamps the page before computing the offset",
        $totalPagesPos !== false
        && $clampPos !== false
        && $offsetPos !== false
        && $totalPagesPos < $clampPos
        && $clampPos < $offsetPos
    );
    check(
        "$name clamps the page before the data query",
        $clampPos !== false && $dataPos !== false && $clampPos < $dataPos
    );
}

/* ------------------------------------------------------------------ */

if ($failures) {
    echo "\n" . count($failures) . " check(s) failed:\n";
    foreach ($failures as $failure) {
        echo " - $failure\n";
    }
    exit(1);
}

echo "\nAll panel table regression checks passed.\n";
