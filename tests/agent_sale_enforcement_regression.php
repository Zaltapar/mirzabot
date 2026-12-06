<?php
/**
 * Static regression checks: the agent sales bots enforce representative sale
 * limits before creating an invoice or charging a wallet.
 *
 * No DB required. Run from the repo root:
 *
 *   php tests/agent_sale_enforcement_regression.php
 */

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

/**
 * Extract balanced brace blocks that start at the marker and its first "{".
 *
 * @return array<int, array{offset:int, code:string}>
 */
function extract_brace_blocks(string $source, string $marker): array
{
    $blocks = [];
    $offset = 0;
    while (($pos = strpos($source, $marker, $offset)) !== false) {
        $brace = strpos($source, '{', $pos);
        if ($brace === false) {
            break;
        }
        $depth = 0;
        $end = null;
        $length = strlen($source);
        for ($i = $brace; $i < $length; $i++) {
            if ($source[$i] === '{') {
                $depth++;
            } elseif ($source[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    $end = $i;
                    break;
                }
            }
        }
        if ($end === null) {
            break;
        }
        $blocks[] = [
            'offset' => $pos,
            'code' => substr($source, $pos, $end - $pos + 1),
        ];
        $offset = $end + 1;
    }
    return $blocks;
}

$files = [
    'vpnbot/Default/index.php',
    'vpnbot/update/index.php',
];
$purchaseInvoiceInsert = 'INSERT IGNORE INTO invoice (id_user, id_invoice, username,time_sell, Service_location, name_product, price_product, Volume, Service_time,Status,bottype,note,notifctions)';
$walletDebit = 'UPDATE user SET Balance = Balance - :price WHERE id = :id';
$helperRequirePattern = '~require_once\s+dirname\(\s*__DIR__\s*,\s*2\s*\)\s*\.\s*\x27/agent_sale_limits\.php\x27\s*;~';
$enforcementPattern = '~if\s*\(\s*in_array\(\s*\(string\)\s*\$userbot\[\s*\x27agent\x27\s*\]\s*,\s*\[\s*\x27n\x27\s*,\s*\x27n2\x27\s*\]\s*,\s*true\s*\)\s*\)\s*\{\s*\$agentSaleCheck\s*=\s*agent_sale_check\(\s*\(string\)\s*\$userbot\[\s*\x27id\x27\s*\]\s*,\s*\(int\)\s*\$datafactor\[\s*\x27price_product\x27\s*\]\s*,\s*\$pdo\s*\)\s*;~';

foreach ($files as $file) {
    echo "\n== {$file} ==\n";

    $path = __DIR__ . '/../' . $file;
    $source = is_file($path) ? file_get_contents($path) : false;
    check('file is readable', $source !== false);
    if ($source === false) {
        continue;
    }

    check(
        'loads the sale-limit helper from the repo root',
        preg_match($helperRequirePattern, $source) === 1
    );

    check(
        'guards enforcement to representative roles n and n2 before checking limits',
        preg_match_all($enforcementPattern, $source) === 2,
        'expected one guarded check in the purchase path and one in the renewal path'
    );

    $invoiceInsertPos = strpos($source, $purchaseInvoiceInsert);
    check('purchase invoice insert is present', $invoiceInsertPos !== false);

    check(
        'each sale check is followed by a wallet debit',
        preg_match_all('~agent_sale_check\(~', $source, $checkMatches, PREG_OFFSET_CAPTURE) === 2
        && count(array_filter($checkMatches[0], static function (array $match) use ($source, $walletDebit): bool {
            return strpos($source, $walletDebit, $match[1]) !== false;
        })) === 2,
        'a sale check exists without a later wallet debit'
    );

    $callOffsets = array_map(static function (array $match): int {
        return $match[1];
    }, $checkMatches[0]);
    check(
        'purchase check runs before the invoice insert',
        count($callOffsets) === 2 && $invoiceInsertPos !== false && $callOffsets[0] < $invoiceInsertPos
    );
    check(
        'renewal check runs after the purchase flow and before its debit',
        count($callOffsets) === 2 && $invoiceInsertPos !== false && $callOffsets[1] > $invoiceInsertPos
    );

    $failureBlocks = extract_brace_blocks($source, "if (!\$agentSaleCheck['ok'])");
    check('both sale checks have a failure branch', count($failureBlocks) === 2, 'found ' . count($failureBlocks));

    foreach ($failureBlocks as $index => $block) {
        $label = 'failure branch ' . ($index + 1);
        $code = $block['code'];

        check(
            $label . ' sends the returned limit message to the customer',
            strpos($code, "\$agentSaleCheck['message']") !== false
            && preg_match('~sendmessage\(\s*\$from_id\s*,~', $code) === 1
        );
        check(
            $label . ' stops the flow with return',
            preg_match('~\breturn\s*;~', $code) === 1
        );
        check(
            $label . ' notifies the bot admins',
            strpos($code, 'foreach ($admin_ids as $admin)') !== false
            && preg_match('~sendmessage\(\s*\$admin\s*,~', $code) === 1
        );
        check(
            $label . ' does not create an invoice',
            stripos($code, 'INSERT') === false
        );
        check(
            $label . ' does not debit a wallet',
            strpos($code, 'Balance = Balance -') === false
            && strpos($code, '->execute(') === false
        );
    }

    if (count($failureBlocks) === 2 && $invoiceInsertPos !== false) {
        check(
            'purchase failure branch runs before the invoice insert',
            $failureBlocks[0]['offset'] < $invoiceInsertPos
        );
        check(
            'renewal failure branch runs after the purchase flow',
            $failureBlocks[1]['offset'] > $invoiceInsertPos
        );
    }
}

echo "\n" . ($failures === 0 ? 'PASS' : "FAILURES: {$failures}") . "\n";
exit($failures === 0 ? 0 : 1);
