<?php
/**
 * Focused regression checks for the discount features:
 *   - price_global_sale (one global sale, composed with account/code discounts)
 *   - disc_extra_volume_time (codes on extra volume/time)
 *   - discount code entry toggle
 *
 * Runs standalone (no DB server); the code-limit checks use an in-memory
 * SQLite database. Run from the repo root: php tests/discounts_regression.php
 */

$root = dirname(__DIR__);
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

function src(string $relativePath): string
{
    global $root;
    $content = @file_get_contents($root . '/' . $relativePath);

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

$functions = src('function.php');
$index = src('index.php');
$admin = src('admin.php');
$keyboard = src('keyboard.php');
$miniapp = src('api/miniapp.php');

/* ------------------------------------------------------------------ *
 * 1. One shared percentage helper, applied exactly once
 * ------------------------------------------------------------------ */

echo "\n== 1. Global sale helper and composition order ==\n";
check('function.php defines the global sale percent reader', strpos($functions, 'function globalSalePercent()') !== false);
check('function.php defines the one percentage calculator', strpos($functions, 'function applyDiscountPercent(') !== false);
check('function.php defines the global sale applier', strpos($functions, 'function applyGlobalSale(') !== false);
check('global sale is clamped to 0-100', strpos($functions, 'max(0, min(100, $percent))') !== false);
check('global sale defaults to off', strpos($functions, "getShopSettingValue('statusglobalsale', 'offglobalsale')") !== false);
check('global sale percent defaults to zero', strpos($functions, "getShopSettingValue('globalsalepercent', 0)") !== false);
check('code entry defaults to enabled', strpos($functions, "getShopSettingValue('statusdiscountcode', 'ondiscountcode')") !== false);
check('missing shopSetting rows are created on write', strpos($functions, 'INSERT INTO shopSetting (Namevalue, value) VALUES (?, ?)') !== false);
check('no nested global sale application', strpos($index, 'applyGlobalSale(applyGlobalSale') === false && strpos($miniapp, 'applyGlobalSale(applyGlobalSale') === false && strpos($functions, 'applyGlobalSale(applyGlobalSale') === false);

if (!function_exists('globalSalePercent')) {
    function globalSalePercent(): int
    {
        return (int) ($GLOBALS['test_global_sale'] ?? 0);
    }
}
$applyPercentFn = extractFunction($functions, 'applyDiscountPercent');
$applySaleFn = extractFunction($functions, 'applyGlobalSale');
check('helpers are extractable from function.php', $applyPercentFn !== '' && $applySaleFn !== '');
if ($applyPercentFn !== '' && $applySaleFn !== '') {
    eval($applyPercentFn);
    eval($applySaleFn);

    $GLOBALS['test_global_sale'] = 20;
    check('20% sale on 10,000 is 8,000', applyGlobalSale(10000) === 8000);
    check('zero price stays zero', applyGlobalSale(0) === 0);
    $GLOBALS['test_global_sale'] = 0;
    check('sale off leaves the price unchanged', applyGlobalSale(10000) === 10000);
    $GLOBALS['test_global_sale'] = 150;
    check('an over-100 sale never goes negative', applyGlobalSale(10000) === 0);

    $GLOBALS['test_global_sale'] = 20;
    // Documented order: product price -> global sale -> discount code -> user percent.
    $composed = applyDiscountPercent(applyDiscountPercent(applyGlobalSale(10000), 10), 5);
    check('composition is sale then code then account percent (6840)', $composed === 6840);
    check('the sale is applied once, not twice', $composed !== applyDiscountPercent(applyDiscountPercent(applyGlobalSale(applyGlobalSale(10000)), 10), 5));
    $GLOBALS['test_global_sale'] = 0;
    check('composition with the sale off keeps the legacy result', applyDiscountPercent(applyDiscountPercent(applyGlobalSale(10000), 10), 5) === 8550);
}

/* ------------------------------------------------------------------ *
 * 2. Global sale is used at every customer price site
 * ------------------------------------------------------------------ */

echo "\n== 2. Global sale applied across buy/bulk/renew/extra/miniapp ==\n";
$buyPreInvoice = between($index, "\$originalPrice = \$info_product['price_product'];", '$randomString = bin2hex');
check('normal buy pre-invoice applies the sale once before the account discount', strpos($buyPreInvoice, '$salePrice = applyGlobalSale($originalPrice);') !== false && substr_count($buyPreInvoice, 'applyGlobalSale(') === 1);
$buyConfirm = between($index, "if (\$datain == \"confirmandgetserviceDiscount\") {", '$notifctions = json_encode');
check('normal buy confirm applies the sale before the code', strpos($buyConfirm, 'applyDiscountPercent(applyGlobalSale($info_product[\'price_product\']), $resolvedCode[\'row\'][\'price\'])') !== false);
check('normal buy confirm without a code still applies the sale', strpos($buyConfirm, '$priceproduct = applyGlobalSale($info_product[\'price_product\']);') !== false);
check('bulk buy preview applies the sale', strpos($index, 'applyGlobalSale(intval($info_product[\'price_product\']) * intval($user[\'Processing_value_four\']))') !== false);
check('bulk buy charge applies the sale', strpos($index, '$priceproduct = applyGlobalSale($info_product[\'price_product\'] * $user[\'Processing_value_four\']);') !== false);
check('renewal charge applies the sale', strpos($index, '$pricelastextend = applyGlobalSale($prodcut[\'price_product\']);') !== false);
check('extra volume applies the sale', strpos($index, '$volume = applyGlobalSale($grossVolumePrice);') !== false);
check('extra time applies the sale', strpos($index, '$tmieextra = applyGlobalSale($grossTimePrice);') !== false);
check('extend plan keyboard applies the sale', strpos($functions, '$price = applyGlobalSale($row[\'price_product\']);') !== false);
check('mini purchase applies the sale', strpos(between($miniapp, 'function mini_purchase', 'function mini_owns_service'), "applyGlobalSale(\$product['price_product'])") !== false);
check('mini renew applies the sale', strpos(between($miniapp, 'function mini_renew', 'function mini_service_toggle'), 'applyGlobalSale(max(0, (float) $product[\'price_product\']))') !== false);
check('mini product list applies the sale', strpos(between($miniapp, 'function mini_services', 'function mini_custom_price'), "applyGlobalSale(\$result['price_product'])") !== false);
check('mini extra purchase passes the sale into the shared price helper', strpos(between($miniapp, 'function mini_extra_purchase', 'function mini_renew'), 'mini_extra_price($unitPrice, $amount, (int) ($usercheck[\'pricediscount\'] ?? 0), globalSalePercent()') !== false);
check('mini extra price helper accepts sale/code percentages', strpos($miniapp, 'function mini_extra_price(int $unitPrice, int $amount, int $discountPercent, int $salePercent = 0, int $codePercent = 0): int') !== false);
check('auto-renew custom volume picker uses the shared price helper (sale inside)', strpos($index, '$specPrice = autoExtendEffectivePrice($spec[\'volume\'] * $volumePrice + $spec[\'days\'] * $timePrice, false, $user[\'pricediscount\'] ?? 0);') !== false);

/* ------------------------------------------------------------------ *
 * 2b. Auto-renew charges the sale-adjusted price
 * ------------------------------------------------------------------ */

echo "\n== 2b. Auto-renew charge ==\n";
$autoextend = src('cronbot/autoextend.php');
$autoextendLib = src('lib/autoextend.php');
$autoextendCustomPos = strpos($autoextendLib, 'function autoExtendCustomPriceFromPanel');
$autoextendCustom = $autoextendCustomPos === false ? '' : substr($autoextendLib, $autoextendCustomPos);
check('auto-renew charge uses the shared effective price (sale then discount)', strpos($autoextend, 'autoExtendEffectivePrice((float) $product[\'price_product\'], !empty($product[\'sale_applied\']), $user[\'pricediscount\'] ?? 0)') !== false);
check('auto-renew custom price applies the global sale', strpos($autoextendCustom, 'applyGlobalSale($price)') !== false);
check('auto-renew does not double-apply the sale to custom prices', strpos($autoextend, "empty(\$product['sale_applied'])") !== false);
$autoextendPricePos = strpos($autoextend, 'autoExtendEffectivePrice((float) $product[\'price_product\']');
$autoextendLockPos = strpos($autoextend, '$oldPrice = (float) $invoice[\'price_product\'];');
check('the price lock compares the discounted price (base unchanged)', $autoextendPricePos !== false && $autoextendLockPos !== false && $autoextendPricePos < $autoextendLockPos);

/* ------------------------------------------------------------------ *
 * 3. Discount code entry toggle
 * ------------------------------------------------------------------ */

echo "\n== 3. Discount code entry toggle ==\n";
check('keyboard hides the buy discount button when entry is off', strpos($keyboard, 'if (discountCodeEntryEnabled()) {') !== false && strpos($keyboard, "'callback_data' => \"aptdc\"") !== false);
$aptdcBranch = between($index, '} elseif ($datain == "aptdc") {', '} elseif ($user[\'step\'] == "getcodesellDiscount") {');
check('bot blocks the buy discount entry when off', strpos($aptdcBranch, 'discountCodeEntryEnabled()') !== false && strpos($aptdcBranch, 'discountEntryDisabled') !== false);
$extendEntry = between($index, '} elseif ($datain == "discountextend") {', '} elseif ($user[\'step\'] == "getcodesellDiscountextend") {');
check('bot blocks the renew discount entry when off', strpos($extendEntry, 'discountCodeEntryEnabled()') !== false && strpos($extendEntry, 'discountEntryDisabled') !== false);
$buyConfirm = between($index, "if (\$datain == \"confirmandgetserviceDiscount\") {", '$notifctions = json_encode');
check('a stored buy code cannot be applied while off', strpos($buyConfirm, 'discountCodeEntryEnabled()') !== false);
$renewConfirm = between($index, 'if ($datain == "confirmserdiscount") {', '$DataUserOut = panelUserCached');
check('a stored renew code cannot be applied while off', strpos($renewConfirm, 'discountCodeEntryEnabled()') !== false);
$extraVolumeConfirm = between($index, "} elseif (preg_match('/confirmaextra-(\\w+)/', \$datain, \$dataget)) {", '$DataUserOut = panelUserCached');
$extraTimeConfirm = between($index, "} elseif (preg_match('/confirmaextratime-(\\w+)/', \$datain, \$dataget)) {", '$DataUserOut = panelUserCached');
check('a stored extra-volume code cannot be applied while off', strpos($extraVolumeConfirm, 'discountCodeEntryEnabled()') !== false);
check('a stored extra-time code cannot be applied while off', strpos($extraTimeConfirm, 'discountCodeEntryEnabled()') !== false);
check('mini purchase rejects codes while off', strpos(between($miniapp, 'function mini_resolve_discount', 'function mini_discount_error_message'), "!discountCodeEntryEnabled()") !== false && strpos($miniapp, "'discount_disabled'") !== false);
check('admin menu can toggle the code entry setting', strpos($admin, 'editshops-discountentry-') !== false && strpos($admin, "setShopSettingValue('statusdiscountcode'") !== false);
check('admin menu can toggle the global sale', strpos($admin, 'editshops-globalsale-') !== false && strpos($admin, "setShopSettingValue('statusglobalsale'") !== false);
check('admin validates the global sale percent 0-100', strpos($admin, 'ctype_digit($percentText)') !== false && strpos($admin, 'intval($percentText) > 100') !== false);
$globalSaleToggle = between($admin, 'if ($type == "globalsale") {', '} elseif ($type == "discountentry") {');
check('global sale toggle requires the administrator role', strpos($globalSaleToggle, "\$adminrulecheck['rule'] != \"administrator\"") !== false);
$manualCodeStep = between($admin, '} elseif ($user[\'step\'] == "get_codesell") {', '} elseif ($user[\'step\'] == "get_price_codesell") {');
check('manual code creation rejects an existing discount code', strpos($manualCodeStep, 'select("DiscountSell", "codeDiscount", "codeDiscount", $manualCode, "select")') !== false);
$manualInsert = between($admin, '} elseif ($user[\'step\'] == "getproductdiscount" && preg_match', '$stmt->bindParam(\':codeDiscount\'');
check('manual code insert re-checks for a duplicate', strpos($manualInsert, 'select("DiscountSell", "codeDiscount", "codeDiscount", $createdCode, "select")') !== false);

/* ------------------------------------------------------------------ *
 * 4. Codes on extra volume/time
 * ------------------------------------------------------------------ */

echo "\n== 4. Discount codes on extra volume/time ==\n";
check('extra volume offers a code entry', strpos($index, "'callback_data' => 'extravolumediscount'") !== false && strpos($index, '} elseif ($datain == "extravolumediscount") {') !== false);
check('extra time offers a code entry', strpos($index, "'callback_data' => 'extratimediscount'") !== false && strpos($index, '} elseif ($datain == "extratimediscount") {') !== false);
check('extra volume validates codes for the extend section', strpos(between($index, '} elseif ($user[\'step\'] == "getcodeextravolume") {', '} elseif (preg_match(\'/confirmaextra-'), "['all', 'extend']") !== false);
check('extra time validates codes for the extend section', strpos(between($index, '} elseif ($user[\'step\'] == "getcodeextratime") {', '} elseif (preg_match(\'/confirmaextratime-'), "['all', 'extend']") !== false);
check('extra volume consumes the code after success', strpos($index, 'consumeDiscountSellCode($discountCodeUsed') !== false);
$extraVolumesFlow = between($index, "} elseif (preg_match('/Extra_volumes_(\\w+)_(.*)/', \$datain, \$dataget)) {", '} elseif ($datain == "searchservice") {');
check('service-menu extra volume offers a code entry', strpos($extraVolumesFlow, "'extravolumesdiscount'") !== false && strpos($extraVolumesFlow, 'getcodeextras') !== false);
check('service-menu extra volume delivers the gross quota', strpos($extraVolumesFlow, '$grossVolume / max(1, intval($extrapricevalue))') !== false && strpos($extraVolumesFlow, '$data_limit_new = ($grossVolume') !== false);
check('code consumption trims user input', strpos(between($functions, 'function consumeDiscountSellCode', 'function discountSellErrorText'), '$code = trim((string) $code);') !== false);
check('extra-volume code steps re-check the entry toggle', substr_count(between($index, '} elseif ($user[\'step\'] == "getcodeextravolume") {', '} elseif (preg_match(\'/confirmaextra-'), 'discountCodeEntryEnabled()') >= 1 && substr_count(between($index, '} elseif ($user[\'step\'] == "getcodeextratime") {', '} elseif (preg_match(\'/confirmaextratime-'), 'discountCodeEntryEnabled()') >= 1);
check('mini catalog exposes the code entry status', strpos(between($miniapp, 'function mini_services', 'function mini_custom_price'), "'discount_entry' => discountCodeEntryEnabled()") !== false);
check('mini extra purchase accepts a code', strpos(between($miniapp, 'function mini_extra_purchase', 'function mini_renew'), 'mini_resolve_discount($data, $usercheck, $panel') !== false && strpos(between($miniapp, 'function mini_extra_purchase', 'function mini_renew'), "['all', 'extend']") !== false);
check('mini extra purchase consumes the code after success', strpos(between($miniapp, 'function mini_extra_purchase', 'function mini_renew'), 'consumeDiscountSellCode($discount[\'code\']') !== false);

/* ------------------------------------------------------------------ *
 * 5. Existing code limits still enforced (behavioral, SQLite)
 * ------------------------------------------------------------------ */

echo "\n== 5. Existing code limits still enforced ==\n";
if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    check('SQLite is available for the limit checks', false, 'pdo_sqlite missing');
} else {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("CREATE TABLE DiscountSell (id INTEGER PRIMARY KEY, codeDiscount TEXT, price TEXT, limitDiscount TEXT, agent TEXT, usefirst TEXT, useuser TEXT, code_product TEXT, code_panel TEXT, time TEXT, type TEXT, usedDiscount TEXT)");
    $pdo->exec("CREATE TABLE Giftcodeconsumed (id INTEGER PRIMARY KEY, code TEXT, id_user TEXT)");
    $pdo->exec("CREATE TABLE invoice (id INTEGER PRIMARY KEY, id_user TEXT, name_product TEXT, Status TEXT)");
    $GLOBALS['pdo'] = $pdo;
    $GLOBALS['textbotlang'] = [
        'common' => ['labels' => ['testServiceName' => 'Test service']],
        'users' => ['Discount' => [
            'expired' => 'expired',
            'errorLimit' => 'limit',
            'useLimit' => 'use {useuser}',
            'firstdiscount' => 'first',
            'notcode' => 'notcode',
            'invalidCode' => 'invalid',
        ]],
    ];
    if (!function_exists('clearSelectCache')) {
        function clearSelectCache($table = null)
        {
        }
    }
    $resolveFn = extractFunction($functions, 'resolveDiscountSellCode');
    $consumeFn = extractFunction($functions, 'consumeDiscountSellCode');
    check('code helpers are extractable', $resolveFn !== '' && $consumeFn !== '');
    if ($resolveFn !== '' && $consumeFn !== '') {
        eval($resolveFn);
        eval($consumeFn);

        $insert = $pdo->prepare("INSERT INTO DiscountSell (codeDiscount, price, limitDiscount, agent, usefirst, useuser, code_product, code_panel, time, type, usedDiscount) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $insert->execute(['SAVE10', '10', '5', 'f', '0', '2', 'all', '/all', '0', 'all', '0']);

        $ok = resolveDiscountSellCode('SAVE10', 'prod1', 'panel1', 'f', ['all', 'extend'], 'user1');
        check('a matching code is accepted', $ok['ok'] === true && $ok['error'] === '');
        $insert->execute(['PRODONLY', '10', '5', 'f', '0', '2', 'otherProd', '/all', '0', 'all', '0']);
        check('product scope is enforced', resolveDiscountSellCode('PRODONLY', 'prod1', 'panel1', 'f', ['all'], 'user1')['error'] === 'invalidCode');
        check('a matching product is accepted', resolveDiscountSellCode('PRODONLY', 'otherProd', 'panel1', 'f', ['all'], 'user1')['ok'] === true);
        check('agent scope is enforced', resolveDiscountSellCode('SAVE10', 'prod1', 'panel1', 'n', ['all'], 'user1')['error'] === 'invalidCode');
        $insert->execute(['BUYONLY', '10', '5', 'f', '0', '2', 'all', '/all', '0', 'buy', '0']);
        check('section scope is enforced', resolveDiscountSellCode('BUYONLY', 'prod1', 'panel1', 'f', ['all', 'extend'], 'user1')['error'] === 'invalidCode');
        check('a matching section is accepted', resolveDiscountSellCode('BUYONLY', 'prod1', 'panel1', 'f', ['all', 'buy'], 'user1')['ok'] === true);

        $insert->execute(['PANELONLY', '10', '5', 'f', '0', '2', 'all', 'panelX', '0', 'all', '0']);
        check('panel scope is enforced', resolveDiscountSellCode('PANELONLY', 'prod1', 'panel1', 'f', ['all'], 'user1')['error'] === 'invalidCode');
        check('a matching panel is accepted', resolveDiscountSellCode('PANELONLY', 'prod1', 'panelX', 'f', ['all'], 'user1')['ok'] === true);

        $insert->execute(['EXPIRED', '10', '5', 'f', '0', '2', 'all', '/all', (string) (time() - 60), 'all', '0']);
        check('expiry is enforced', resolveDiscountSellCode('EXPIRED', 'prod1', 'panel1', 'f', ['all'], 'user1')['error'] === 'expired');

        $insert->execute(['MAXED', '10', '1', 'f', '0', '2', 'all', '/all', '0', 'all', '1']);
        check('the total use limit is enforced', resolveDiscountSellCode('MAXED', 'prod1', 'panel1', 'f', ['all'], 'user1')['error'] === 'errorLimit');

        $insert->execute(['PERUSER', '10', '5', 'f', '0', '2', 'all', '/all', '0', 'all', '0']);
        $used = $pdo->prepare("INSERT INTO Giftcodeconsumed (code, id_user) VALUES (?, ?)");
        $used->execute(['PERUSER', 'user1']);
        $used->execute(['PERUSER', 'user1']);
        check('the per-user use limit is enforced', resolveDiscountSellCode('PERUSER', 'prod1', 'panel1', 'f', ['all'], 'user1')['error'] === 'useLimit');

        $insert->execute(['FIRSTONLY', '10', '5', 'f', '1', '2', 'all', '/all', '0', 'all', '0']);
        $pdo->exec("INSERT INTO invoice (id_user, name_product, Status) VALUES ('user1', 'Paid plan', 'active')");
        check('the first-purchase flag is enforced', resolveDiscountSellCode('FIRSTONLY', 'prod1', 'panel1', 'f', ['all'], 'user1')['error'] === 'firstdiscount');

        $insert->execute(['CONSUME', '10', '2', 'f', '0', '2', 'all', '/all', '0', 'all', '0']);
        $consumeFirst = consumeDiscountSellCode('CONSUME', 'user2');
        check('consuming a code succeeds', $consumeFirst['ok'] === true);
        check('consuming increments usedDiscount', (int) $pdo->query("SELECT usedDiscount FROM DiscountSell WHERE codeDiscount = 'CONSUME'")->fetchColumn() === 1);
        check('consuming records the user', (int) $pdo->query("SELECT COUNT(*) FROM Giftcodeconsumed WHERE code = 'CONSUME' AND id_user = 'user2'")->fetchColumn() === 1);
        $consumeSecond = consumeDiscountSellCode('CONSUME', 'user2');
        $consumeThird = consumeDiscountSellCode('CONSUME', 'user2');
        check('consuming past the limit returns a structured failure', $consumeSecond['ok'] === true && $consumeThird['ok'] === false && $consumeThird['code'] === 'no_remaining_use');
        check('consuming an empty code returns a structured failure', (consumeDiscountSellCode('', 'user2')['code'] ?? '') === 'empty_code');

        // Duplicate rows are possible because codeDiscount has no unique
        // constraint. Exactly one row must be spent and the grant recorded.
        $insert->execute(['DUPECODE', '10', '1', 'f', '0', '1', 'all', '/all', '0', 'all', '0']);
        $insert->execute(['DUPECODE', '10', '1', 'f', '0', '1', 'all', '/all', '0', 'all', '0']);
        $dupeFirst = consumeDiscountSellCode('DUPECODE', 'user4');
        check('duplicate rows: consuming succeeds instead of failing on rowCount > 1', $dupeFirst['ok'] === true);
        check('duplicate rows: exactly one row is burned', (int) $pdo->query("SELECT SUM(CAST(usedDiscount AS UNSIGNED)) FROM DiscountSell WHERE codeDiscount = 'DUPECODE'")->fetchColumn() === 1);
        check('duplicate rows: the lowest id is consumed first', (int) $pdo->query("SELECT usedDiscount FROM DiscountSell WHERE codeDiscount = 'DUPECODE' ORDER BY id ASC LIMIT 1")->fetchColumn() === 1);
        check('duplicate rows: the grant is recorded for the per-user limit', (int) $pdo->query("SELECT COUNT(*) FROM Giftcodeconsumed WHERE code = 'DUPECODE' AND id_user = 'user4'")->fetchColumn() === 1);
        $dupeSecond = consumeDiscountSellCode('DUPECODE', 'user4');
        $dupeThird = consumeDiscountSellCode('DUPECODE', 'user4');
        check('duplicate rows: the remaining row is consumed next', $dupeSecond['ok'] === true);
        check('duplicate rows: exhaustion is a structured failure', $dupeThird['ok'] === false && $dupeThird['code'] === 'no_remaining_use');
        check('duplicate rows: no Giftcodeconsumed row is written on failure', (int) $pdo->query("SELECT COUNT(*) FROM Giftcodeconsumed WHERE code = 'DUPECODE' AND id_user = 'user4'")->fetchColumn() === 2);

        $insert->execute(['PERUSER2', '10', '5', 'f', '0', '1', 'all', '/all', '0', 'all', '0']);
        $perUserConsume = consumeDiscountSellCode('PERUSER2', 'user6');
        check('a consumed grant counts toward the per-user limit', $perUserConsume['ok'] === true && resolveDiscountSellCode('PERUSER2', 'prod1', 'panel1', 'f', ['all'], 'user6')['error'] === 'useLimit');
    }
}

/* ------------------------------------------------------------------ *
 * 6. Locale keys exist everywhere the UI reads them
 * ------------------------------------------------------------------ */

echo "\n== 6. Locale keys ==\n";
$localeKeys = ['globalsaleapplied', 'discountEntryDisabled', 'extraCodeBtn', 'askGlobalSalePercent', 'invalidPercent', 'globalSalePercentSaved', 'globalSalePercent'];
foreach (glob($root . '/lang/*.php') as $localeFile) {
    $locale = (string) file_get_contents($localeFile);
    foreach ($localeKeys as $key) {
        check(basename($localeFile) . " defines '$key'", (bool) preg_match('/\'' . preg_quote($key, '/') . '\'\s*=>/', $locale));
    }
}

/* ------------------------------------------------------------------ *
 * 7. A failed consumption is never silently treated as success
 * ------------------------------------------------------------------ */

echo "\n== 7. Discount consumption failures are handled ==\n";
foreach (['index.php' => $index, 'api/miniapp.php' => $miniapp, 'function.php' => $functions] as $sourceFile => $sourceCode) {
    check($sourceFile . ' never treats consumeDiscountSellCode() as a bare boolean', preg_match('/(?:&&\s*|if\s*\(\s*)consumeDiscountSellCode\s*\(/', $sourceCode) === 0);
}
$buyConsume = between($index, "Editmessagetext(\$from_id, \$message_id, \$textbotlang['users']['sell']['creating'], null);", '$datetimestep = strtotime');
check('the wallet purchase refunds and stops when the code cannot be consumed',
    strpos($buyConsume, "if (!\$discountConsume['ok']) {") !== false
    && strpos($buyConsume, 'addBalance($from_id, $priceproduct);') !== false
    && strpos($buyConsume, "DELETE FROM invoice WHERE id_invoice = ? AND id_user = ? AND Status = 'unpaid'") !== false);
check('post-delivery failures are logged instead of ignored',
    substr_count($index, 'logDiscountConsumeFailure(') >= 4
    && substr_count($miniapp, 'logDiscountConsumeFailure(') === 2
    && substr_count($functions, 'logDiscountConsumeFailure(') >= 5);

echo "\n----------------------------------------\n";
echo "Passed: {$passed}  Failed: {$failures}\n";
exit($failures === 0 ? 0 : 1);
