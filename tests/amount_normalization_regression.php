<?php
require_once __DIR__ . '/../lib/amounts.php';
$failures = 0;
function check(string $name, bool $ok): void { global $failures; if (!$ok) { $failures++; echo "FAIL: $name\n"; } }

check('persian digits', normalize_amount_input('۲۰,۰۰۰') === 20000);
check('arabic digits', normalize_amount_input('٢٠٠٠٠') === 20000);
check('ascii separators', normalize_amount_input('20,000') === 20000);
check('arabic separator', normalize_amount_input('20٬000') === 20000);
check('space separator', normalize_amount_input('20 000') === 20000);
check('zwnj separator', normalize_amount_input("20\u{200C}000") === 20000);
check('decimal rejected', normalize_amount_input('20000.5') === null);
check('exponent rejected', normalize_amount_input('2e4') === null);
check('negative rejected', normalize_amount_input('-20000') === null);
check('zero rejected', normalize_amount_input('0') === null);
check('zero allowed', normalize_amount_input('0', true) === 0);
check('huge rejected', normalize_amount_input('9999999999999999') === null);

$json = '{"f":"20000","n":"30000","n2":"40000"}';
check('role n', resolve_group_limit($json, 'n', 1) === 30000);
check('role fallback', resolve_group_limit($json, 'x', 7) === 7);
check('scalar', resolve_group_limit('50000', 'n', 1) === 50000);
check('allusers fallback', resolve_group_limit('{"allusers":"25000"}', 'n', 1) === 25000);
check('null fallback', resolve_group_limit(null, 'n', 9) === 9);

$daily = deposit_period_bounds('daily');
check('daily start', substr($daily[0], 11) === '00:00:00');
check('daily end', substr($daily[1], 11) === '23:59:59');
$monthly = deposit_period_bounds('monthly');
check('monthly first day', substr($monthly[0], 8, 2) === '01');

$range = sale_period_bounds('daily');
check('sale daily length', $range[1] - $range[0] === 86399);
$mrange = sale_period_bounds('monthly');
check('sale monthly range', $mrange[1] > $mrange[0]);

echo $failures === 0 ? "PASS\n" : "FAILURES: $failures\n";
exit($failures === 0 ? 0 : 1);
