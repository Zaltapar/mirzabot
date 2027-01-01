<?php
/**
 * Regression checks for the representative sale-limit helper.
 * No DB required. Run from the repo root:
 *
 *   php tests/agent_sale_limits_regression.php
 */

require_once __DIR__ . '/../agent_sale_limits.php';
require_once __DIR__ . '/../lib/amounts.php';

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

echo "== agent_sale_evaluate ==\n";

$result = agent_sale_evaluate(['is_agent' => false], 40000);
check('non-agent is rejected', $result['code'] === 'not_agent', var_export($result, true));
check('non-agent has no remaining', $result['remaining'] === null, var_export($result, true));

$result = agent_sale_evaluate([
    'is_agent' => true,
    'min' => 50000,
    'max' => 0,
    'cap' => 0,
    'current' => 0,
], 40000);
check('amount below minimum is rejected', $result['code'] === 'min', var_export($result, true));

$result = agent_sale_evaluate([
    'is_agent' => true,
    'min' => 0,
    'max' => 55000,
    'cap' => 0,
    'current' => 0,
], 60000);
check('amount above maximum is rejected', $result['code'] === 'max', var_export($result, true));

$result = agent_sale_evaluate([
    'is_agent' => true,
    'min' => 0,
    'max' => 0,
    'cap' => 100000,
    'current' => 90000,
], 20000);
check('sale exceeding cap is rejected', $result['code'] === 'cap', var_export($result, true));

$result = agent_sale_evaluate([
    'is_agent' => true,
    'min' => 0,
    'max' => 0,
    'cap' => 100000,
    'current' => 90000,
], 10000);
check('sale exactly exhausting cap is allowed', $result['code'] === 'ok', var_export($result, true));
check('exhausted cap leaves zero remaining', $result['remaining'] === 0, var_export($result, true));

$result = agent_sale_evaluate([
    'is_agent' => true,
    'min' => 0,
    'max' => 0,
    'period' => 'none',
    'cap' => 100000,
    'current' => 90000,
], 20000);
check('dormant cap is ignored when period is none', $result['code'] === 'ok', var_export($result, true));
check('dormant cap reports no remaining', $result['remaining'] === null, var_export($result, true));

echo "\n== source contract ==\n";

$source = @file_get_contents(__DIR__ . '/../agent_sale_limits.php');
$source = $source === false ? '' : $source;

check('helper reads botsaz', strpos($source, 'botsaz') !== false);
check('helper filters sales with time_sell BETWEEN', strpos($source, 'time_sell BETWEEN') !== false);
check('helper checks the agent role', strpos($source, "\$row['agent']") !== false);
check('helper filters invoice Status IN', strpos($source, 'Status IN') !== false);
check('helper does not CAST time_sell', preg_match('/\bCAST\s*\(/i', $source) !== 1);
check(
    'limits_get reports null remaining when no cap is active',
    strpos($source, "\$capActive = \$period !== 'none' && \$cap > 0;") !== false
    && strpos($source, '$capActive ? max(0, $cap - $current) : null') !== false
);
check('helper counts rep-bot extension rows from service_other', strpos($source, 'service_other') !== false && strpos($source, "extend_user") !== false);
check('helper excludes unpaid/failed extension rows', strpos($source, "NOT IN ('unpaid', 'failed')") !== false);
check('helper attributes extensions to the rep bot via invoice EXISTS', strpos($source, 'EXISTS') !== false && strpos($source, 'i.bottype = :bot_token') !== false && strpos($source, 'i.id_user = so.id_user') !== false && strpos($source, 'i.username = so.username') !== false);
check('helper converts unix bounds to vpnbot Y/m/d H:i:s format in Asia/Tehran', strpos($source, "new DateTimeZone('Asia/Tehran')") !== false && strpos($source, "format('Y/m/d H:i:s')") !== false);
check('helper keeps invoice query index-friendly (no CAST on time_sell)', preg_match('/\bCAST\s*\(\s*time_sell/i', $source) !== 1);

echo "\n== period sales floor ==\n";
$result = agent_sale_evaluate([
    'is_agent' => true, 'min' => 0, 'max' => 0, 'period' => 'daily',
    'cap' => 0, 'floor' => 100000, 'current' => 1000,
], 50000);
check('the floor is not a per-sale block', $result['code'] === 'ok', var_export($result, true));
$markers = agent_sale_floor_markers('monthly', 100000);
check('markers start the check at the already-ended window', $markers['warn'] === '' && strpos($markers['check'], 'monthly:') === 0);
check('a zero floor clears the markers', agent_sale_floor_markers('monthly', 0) === ['warn' => '', 'check' => '']);
check('no period clears the markers', agent_sale_floor_markers('none', 100000) === ['warn' => '', 'check' => '']);
$lockedMarkers = ['minperiodwarn' => 'daily:2026-12-22', 'minperiodcheck' => 'daily:2026-12-21'];
check(
    'a cap-only edit preserves the locked markers',
    agent_sale_floor_next_markers(['cap' => 5], $lockedMarkers, 'daily', 1000)
        === ['warn' => 'daily:2026-12-22', 'check' => 'daily:2026-12-21']
);
$freshMarkers = agent_sale_floor_next_markers(['floor' => 1000], $lockedMarkers, 'daily', 1000);
check('a floor edit restarts the markers', $freshMarkers['warn'] === '' && strpos($freshMarkers['check'], 'daily:') === 0);
$floorSource = file_get_contents(__DIR__ . '/../agent_sale_limits.php') ?: '';
check('helper reads the floor column', strpos($floorSource, 'minperiodagent') !== false);
check('helper selects only the floor column, never the markers', strpos($floorSource, 'SELECT id, agent, minsaleagent, maxsaleagent, saleperiodagent, salecapagent, minperiodagent FROM user WHERE id = ?') !== false);
check('helper computes turnover for an active floor without a cap', strpos($floorSource, '($capActive || $floorActive)') !== false);
check('helper reports below-floor state', strpos($floorSource, "'below_floor' => \$belowFloor") !== false && strpos($floorSource, "'floor_active' => \$floorActive") !== false);

check('a rep floor wins over the global floor', agent_sale_effective_floor('monthly', 100000, 50000) === ['floor' => 100000, 'period' => 'monthly', 'source' => 'rep']);
check('a rep floor with no period stays dormant even with a global floor', agent_sale_effective_floor('none', 100000, 50000) === ['floor' => 100000, 'period' => 'none', 'source' => 'rep']);
check('the global floor defaults a period-less rep to monthly', agent_sale_effective_floor('none', 0, 50000) === ['floor' => 50000, 'period' => 'monthly', 'source' => 'global']);
check('the global floor follows a daily rep period', agent_sale_effective_floor('daily', 0, 50000) === ['floor' => 50000, 'period' => 'daily', 'source' => 'global']);
check('an unknown period under the global floor is monthly', agent_sale_effective_floor('', 0, 50000) === ['floor' => 50000, 'period' => 'monthly', 'source' => 'global']);
check('no rep and no global floor is inactive', agent_sale_effective_floor('monthly', 0, 0) === ['floor' => 0, 'period' => 'none', 'source' => 'none']);
check('negative values clamp to zero', agent_sale_effective_floor('daily', -5, -1) === ['floor' => 0, 'period' => 'none', 'source' => 'none']);


echo "\n== agent_sale_total_between (in-memory SQLite) ==\n";

function limits_make_pdo(): PDO
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE botsaz (id_user TEXT, bot_token TEXT)');
    $pdo->exec("CREATE TABLE invoice (
        id_invoice TEXT,
        id_user TEXT,
        username TEXT,
        time_sell TEXT,
        Status TEXT,
        bottype TEXT,
        price_product INTEGER,
        name_product TEXT,
        code_product TEXT
    )");
    $pdo->exec("CREATE TABLE service_other (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        id_user TEXT,
        username TEXT,
        value TEXT,
        time TEXT,
        price TEXT,
        type TEXT,
        status TEXT DEFAULT '',
        output TEXT
    )");
    $pdo->exec("CREATE TABLE user (
        id TEXT,
        agent TEXT,
        minsaleagent INTEGER DEFAULT 0,
        maxsaleagent INTEGER DEFAULT 0,
        saleperiodagent TEXT DEFAULT 'none',
        salecapagent INTEGER DEFAULT 0,
        minperiodagent INTEGER DEFAULT 0
    )");
    return $pdo;
}

$tz = new DateTimeZone('Asia/Tehran');
[$mStart, $mEnd] = sale_period_bounds('monthly', 'Asia/Tehran');
$insideTs = $mStart + 3600;
$outsideTs = $mStart - 3600;
$insideDt = (new DateTimeImmutable('@' . $insideTs))->setTimezone($tz)->format('Y/m/d H:i:s');
$outsideDt = (new DateTimeImmutable('@' . $outsideTs))->setTimezone($tz)->format('Y/m/d H:i:s');

$pdo = limits_make_pdo();
$pdo->exec("INSERT INTO botsaz (id_user, bot_token) VALUES ('101', 'repbot101')");
$pdo->exec("INSERT INTO botsaz (id_user, bot_token) VALUES ('202', 'repbot202')");
$pdo->exec("INSERT INTO user (id, agent, minsaleagent, maxsaleagent, saleperiodagent, salecapagent, minperiodagent) VALUES ('101','n',0,0,'monthly',200000,150000)");

// Existing standard/custom new-purchase invoice still counted.
$pdo->prepare("INSERT INTO invoice (id_invoice,id_user,username,time_sell,Status,bottype,price_product,name_product,code_product) VALUES ('inv1','u1','svc1',:t,'active','repbot101',50000,'plan','std')")
    ->execute([':t' => (string) $insideTs]);
$pdo->prepare("INSERT INTO invoice (id_invoice,id_user,username,time_sell,Status,bottype,price_product,name_product,code_product) VALUES ('inv2','u2','svc2',:t,'active','repbot101',70000,'custom','custom_volume')")
    ->execute([':t' => (string) $insideTs]);

$total = agent_sale_total_between('101', $mStart, $mEnd, $pdo);
check('existing standard/custom new-purchase invoices are counted', $total === 120000, 'total=' . $total);

// Rep-bot extension service_other(type=extend_user) is included.
$pdo->prepare("INSERT INTO service_other (id_user,username,value,time,price,type,status,output) VALUES ('u1','svc1',:v,:t,'30000','extend_user','',:o)")
    ->execute([
        ':v' => json_encode(['volumebuy' => 10, 'Service_time' => 30, 'code_product' => 'std', 'id_order' => 'inv1']),
        ':t' => $insideDt,
        ':o' => '{}',
    ]);
$total = agent_sale_total_between('101', $mStart, $mEnd, $pdo);
check('rep-bot extension service_other is included in turnover', $total === 150000, 'total=' . $total);

// current_total / floor-cap/remaining / below_floor see the extension.
$limits = agent_sale_limits_get('101', $pdo);
check('current_total includes extension sales', $limits['current'] === 150000, var_export($limits, true));
check('floor is reached when extensions bring total to threshold', $limits['below_floor'] === false, var_export($limits, true));
check('cap remaining reflects extension sales', $limits['remaining'] === 50000, var_export($limits, true));

// Concrete scenario: monthly rep bot, invoice buy 50,000 + 3 extensions of 50,000 each = 200,000.
// Before fix total was 50,000 (extensions invisible). Also includes custom-style extension.
$pdo2 = limits_make_pdo();
$pdo2->exec("INSERT INTO botsaz (id_user, bot_token) VALUES ('101', 'repbot101')");
$pdo2->exec("INSERT INTO user (id, agent, minsaleagent, maxsaleagent, saleperiodagent, salecapagent, minperiodagent) VALUES ('101','n',0,0,'monthly',200000,150000)");
$pdo2->prepare("INSERT INTO invoice (id_invoice,id_user,username,time_sell,Status,bottype,price_product,name_product,code_product) VALUES ('inv-buy','u1','svc1',:t,'active','repbot101',50000,'plan','std')")
    ->execute([':t' => (string) $insideTs]);
// 2 standard extensions + 1 custom-style extension (code_product=custom_volume) => all extend_user counted.
$extRows = [
    ['u1', 'svc1', '50000', json_encode(['code_product' => 'std', 'id_order' => 'inv-buy'])],
    ['u1', 'svc1', '50000', json_encode(['code_product' => 'std', 'id_order' => 'inv-buy'])],
    ['u1', 'svc1', '50000', json_encode(['code_product' => 'custom_volume', 'id_order' => 'inv-buy'])],
];
$ins = $pdo2->prepare("INSERT INTO service_other (id_user,username,value,time,price,type,status,output) VALUES (?,?,?,?,?,'extend_user','','{}')");
foreach ($extRows as $r) {
    $ins->execute([$r[0], $r[1], $r[3], $insideDt, $r[2]]);
}
$total2 = agent_sale_total_between('101', $mStart, $mEnd, $pdo2);
check('concrete scenario totals 200000 (buy 50000 + 3 extensions 50000)', $total2 === 200000, 'total=' . $total2 . ' (before fix was 50000)');
$limits2 = agent_sale_limits_get('101', $pdo2);
check('concrete scenario: floor 150000 reached/not below floor', $limits2['current'] === 200000 && $limits2['below_floor'] === false, var_export($limits2, true));
check('concrete scenario: cap 200000 remaining is 0', $limits2['remaining'] === 0, var_export($limits2, true));

// Exclusions: unpaid/failed, outside period, other bot's invoice, no-multiply on multiple matching invoices.
$pdo3 = limits_make_pdo();
$pdo3->exec("INSERT INTO botsaz (id_user, bot_token) VALUES ('101', 'repbot101')");
$pdo3->exec("INSERT INTO botsaz (id_user, bot_token) VALUES ('202', 'repbot202')");
// Rep 101 owns u1/svc1.
$pdo3->prepare("INSERT INTO invoice (id_invoice,id_user,username,time_sell,Status,bottype,price_product,name_product,code_product) VALUES ('inv-a','u1','svc1',:t,'active','repbot101',10000,'plan','std')")
    ->execute([':t' => (string) $insideTs]);
// Another invoice for same user/username on same rep bot (could exist historically) - must NOT multiply extension sum.
$pdo3->prepare("INSERT INTO invoice (id_invoice,id_user,username,time_sell,Status,bottype,price_product,name_product,code_product) VALUES ('inv-a2','u1','svc1',:t,'end_of_time','repbot101',10000,'plan','std')")
    ->execute([':t' => (string) ($insideTs - 100)]);
// Rep 202 owns u9/svc9 (different bot).
$pdo3->prepare("INSERT INTO invoice (id_invoice,id_user,username,time_sell,Status,bottype,price_product,name_product,code_product) VALUES ('inv-b','u9','svc9',:t,'active','repbot202',10000,'plan','std')")
    ->execute([':t' => (string) $insideTs]);

$ins3 = $pdo3->prepare("INSERT INTO service_other (id_user,username,value,time,price,type,status,output) VALUES (?,?,?,?,?,? ,?, '{}')");
// Valid extension for rep 101 (should count once).
$ins3->execute(['u1', 'svc1', '{}', $insideDt, '25000', 'extend_user', '']);
// unpaid extension (excluded).
$ins3->execute(['u1', 'svc1', '{}', $insideDt, '25000', 'extend_user', 'unpaid']);
// failed extension (excluded).
$ins3->execute(['u1', 'svc1', '{}', $insideDt, '25000', 'extend_user', 'failed']);
// outside period (excluded).
$ins3->execute(['u1', 'svc1', '{}', $outsideDt, '25000', 'extend_user', '']);
// belongs to other bot's invoice/user (rep 202) - must not count for rep 101.
$ins3->execute(['u9', 'svc9', '{}', $insideDt, '99000', 'extend_user', '']);
// extension for user with no matching rep-101 invoice (excluded).
$ins3->execute(['uX', 'svcX', '{}', $insideDt, '77777', 'extend_user', '']);

$total3 = agent_sale_total_between('101', $mStart, $mEnd, $pdo3);
// Only inv-a (10000) + inv-a2 (10000) + one valid extension (25000) = 45000. No multiply, no excluded rows.
check('counts valid extension once despite multiple matching invoices', $total3 === 45000, 'total=' . $total3);
check('other bot extension not counted for rep 101', agent_sale_total_between('202', $mStart, $mEnd, $pdo3) === 109000, 'rep202 total=' . agent_sale_total_between('202', $mStart, $mEnd, $pdo3));

// Rep bot with no botsaz token => 0.
$pdo4 = limits_make_pdo();
$pdo4->exec("INSERT INTO user (id, agent, minsaleagent, maxsaleagent, saleperiodagent, salecapagent, minperiodagent) VALUES ('999','n',0,0,'monthly',100000,50000)");
$pdo4->prepare("INSERT INTO invoice (id_invoice,id_user,username,time_sell,Status,bottype,price_product,name_product,code_product) VALUES ('inv-x','u1','svc1',:t,'active','ghostbot',50000,'plan','std')")
    ->execute([':t' => (string) $insideTs]);
check('rep bot with no botsaz token returns 0', agent_sale_total_between('999', $mStart, $mEnd, $pdo4) === 0);
$limits4 = agent_sale_limits_get('999', $pdo4);
check('no-token rep has zero current turnover via limits_get', $limits4['current'] === 0, var_export($limits4, true));
check('no-token rep floor is still evaluated as below when no turnover exists', $limits4['below_floor'] === true, var_export($limits4, true));

// Extension not counted when invoice does not belong to rep bot (no matching rep invoice for that user/username).
$pdo5 = limits_make_pdo();
$pdo5->exec("INSERT INTO botsaz (id_user, bot_token) VALUES ('101', 'repbot101')");
// Invoice belongs to a different bot token, not repbot101.
$pdo5->prepare("INSERT INTO invoice (id_invoice,id_user,username,time_sell,Status,bottype,price_product,name_product,code_product) VALUES ('inv-main','u1','svc1',:t,'active','mainbot',50000,'plan','std')")
    ->execute([':t' => (string) $insideTs]);
$pdo5->prepare("INSERT INTO service_other (id_user,username,value,time,price,type,status,output) VALUES ('u1','svc1','{}',:t,'50000','extend_user','','{}')")
    ->execute([':t' => $insideDt]);
check('extension not counted when no matching rep-bot invoice exists', agent_sale_total_between('101', $mStart, $mEnd, $pdo5) === 0, 'total=' . agent_sale_total_between('101', $mStart, $mEnd, $pdo5));

echo "\n" . ($failures === 0 ? 'PASS' : "FAILURES: {$failures}") . "\n";
exit($failures === 0 ? 0 : 1);
