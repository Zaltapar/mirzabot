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

$tz = 'Asia/Tehran';
$at = new DateTimeImmutable('2027-03-01 00:00:00', new DateTimeZone($tz));
$fmt = static fn(int $ts, string $format): string =>
    (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Asia/Tehran'))->format($format);
[$ps, $pe] = sale_previous_period_bounds('monthly', $tz, $at);
check('previous monthly start', $fmt($ps, 'Y-m-d H:i:s') === '2027-02-01 00:00:00');
check('previous monthly end', $fmt($pe, 'Y-m-d H:i:s') === '2027-02-28 23:59:59');
[$ds, $de] = sale_previous_period_bounds('daily', $tz, $at);
check('previous daily is yesterday', $fmt($ds, 'Y-m-d') === '2027-02-28' && $fmt($de, 'H:i:s') === '23:59:59');
$leap = new DateTimeImmutable('2028-03-01 00:00:00', new DateTimeZone($tz));
[$ls] = sale_previous_period_bounds('monthly', $tz, $leap);
check('previous monthly handles February 29', $fmt($ls, 'Y-m-d') === '2028-02-01');
check('period key names the daily window', sale_period_key('daily', $ds, $tz) === 'daily:2027-02-28');
check('period key names the monthly window', sale_period_key('monthly', $ps, $tz) === 'monthly:2027-02');
check('period key is empty without a period', sale_period_key('none', $ds, $tz) === '');

echo $failures === 0 ? "PASS\n" : "FAILURES: $failures\n";
exit($failures === 0 ? 0 : 1);
