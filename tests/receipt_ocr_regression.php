<?php
require_once __DIR__ . '/../lib/receipt_dedupe.php';
$failures = 0;
function check(string $name, bool $ok): void { global $failures; if (!$ok) { $failures++; echo "[FAIL] $name\n"; } }

final class FakeReceiptOcrAdapter implements ReceiptOcrAdapter
{
    public function __construct(private bool $enabled, private ?array $result) {}
    public function isEnabled(): bool { return $this->enabled; }
    public function hashBytes(string $bytes): ?string { return $this->result['hash'] ?? null; }
    public function recognize(string $bytes): ?array { return $this->result; }
}

// --- adapter contract and factory degradation ---
$GLOBALS['receiptOcrAdapterOverride'] = new FakeReceiptOcrAdapter(true, ['text' => 'مبلغ 250000', 'hash' => hash('sha256', 'مبلغ 250000'), 'meta' => ['amount' => 250000]]);
check('override adapter is returned verbatim', receipt_ocr_adapter()->recognize('x')['hash'] === hash('sha256', 'مبلغ 250000'));
check('hashBytes delegates to recognize', receipt_ocr_adapter()->hashBytes('x') === hash('sha256', 'مبلغ 250000'));
unset($GLOBALS['receiptOcrAdapterOverride']);
check('no setting -> null adapter', receipt_ocr_adapter() instanceof NullReceiptOcrAdapter && receipt_ocr_adapter()->isEnabled() === false);
$GLOBALS['setting'] = ['ocr_enabled' => '1'];
check('enabled without the composer class still degrades', receipt_ocr_adapter() instanceof NullReceiptOcrAdapter);
unset($GLOBALS['setting']);

// --- canonicalization (pure) ---
$meta = receipt_ocr_canonicalize('واریز ۲۵۰,۰۰۰ تومان به کارت 6037-9911-2233-4455 پیگیری 998877 تاریخ 1404/09/30');
check('canonical amount', $meta['amount'] === 250000);
check('canonical card last4', $meta['card_last4'] === '4455');
check('canonical ref', $meta['ref'] === '998877');
check('canonical date', $meta['date'] === '1404/09/30');
check('canonical empty text', receipt_ocr_canonicalize('') === ['amount' => null, 'card_last4' => null, 'ref' => null, 'date' => null]);

// --- masking and preview ---
$masked = receipt_mask_card_numbers('card 6037 9911 2233 4455 ok');
check('mask keeps the last four only', strpos($masked, '4455') !== false && strpos($masked, '6037') === false);
check('mask is idempotent', receipt_mask_card_numbers($masked) === $masked);
$preview = receipt_ocr_preview(str_repeat('مبلغ 250000 ', 60) . '6037-9911-2233-4455');
check('preview capped and masked', mb_strlen($preview) <= 500 && strpos($preview, '6037') === false);

// --- image preparation (GD only; skipped without GD) ---
check('image prep rejects non-image bytes', receipt_ocr_prepare_image('not an image') === null);
if (function_exists('imagecreatetruecolor')) {
    $tinyImage = imagecreatetruecolor(10, 10);
    ob_start();
    imagepng($tinyImage);
    $tinyPng = ob_get_clean();
    $prepared = receipt_ocr_prepare_image((string) $tinyPng);
    check('image prep returns bounded PNG bytes', is_string($prepared) && substr($prepared, 0, 8) === "\x89PNG\r\n\x1a\n");
    $preparedInfo = is_string($prepared) ? getimagesizefromstring($prepared) : false;
    check('image prep respects the dimension cap', is_array($preparedInfo) && max($preparedInfo[0], $preparedInfo[1]) <= 2000);
    // A downscale case: 4000x1000 must become 2000x500. (A 10x100 image would be
    // upscaled by the width-doubling rule, so it cannot pin the aspect ratio.)
    $wideImage = imagecreatetruecolor(4000, 1000);
    ob_start();
    imagepng($wideImage);
    $widePng = ob_get_clean();
    $widePrepared = receipt_ocr_prepare_image((string) $widePng);
    $wideInfo = is_string($widePrepared) ? getimagesizefromstring($widePrepared) : false;
    check('image prep keeps the aspect ratio', is_array($wideInfo) && max($wideInfo[0], $wideInfo[1]) <= 2000 && abs(($wideInfo[0] / $wideInfo[1]) - 4.0) < 0.01);
} else {
    echo "[SKIP] image prep: GD unavailable\n";
}

// --- image decode guards and ref window (fix round 1) ---
// A tiny file can declare a huge bitmap; GD memory is outside PHP's
// memory_limit, so the header must be checked before imagecreatefromstring().
$bombWidth = 5000;
$bombHeight = 5000; // 25 MP, above the 20 MP budget
$bombDeflate = deflate_init(ZLIB_ENCODING_DEFLATE);
$bombRow = "\0" . str_repeat("\0", $bombWidth * 3);
$bombIdat = '';
for ($i = 0; $i < $bombHeight; $i++) {
    $bombIdat .= deflate_add($bombDeflate, $bombRow, ZLIB_NO_FLUSH);
}
$bombIdat .= deflate_add($bombDeflate, '', ZLIB_FINISH);
$bombIhdr = pack('NNCCCCC', $bombWidth, $bombHeight, 8, 2, 0, 0, 0);
$bombPng = "\x89PNG\r\n\x1a\n"
    . pack('N', 13) . 'IHDR' . $bombIhdr . pack('N', crc32('IHDR' . $bombIhdr))
    . pack('N', strlen($bombIdat)) . 'IDAT' . $bombIdat . pack('N', crc32('IDAT' . $bombIdat))
    . pack('N', 0) . 'IEND' . pack('N', crc32('IEND'));
$bombInfo = getimagesizefromstring($bombPng);
check('oversized fixture is a valid PNG header', is_array($bombInfo) && $bombInfo[0] === 5000 && $bombInfo[1] === 5000);
check('image prep refuses an over-budget image before decoding', receipt_ocr_prepare_image($bombPng) === null);
check('ref window truncation is not accepted as a ref', receipt_ocr_canonicalize('ref ' . str_repeat('ا', 10) . str_repeat('9', 30))['ref'] === null);
check('ref at the end of a short text is still found', receipt_ocr_canonicalize('ref 998877')['ref'] === '998877');

// --- source pins: real adapter shape, no text in logs ---
$libSrc = file_get_contents(__DIR__ . '/../lib/receipt_dedupe.php');
$libSrc = is_string($libSrc) ? $libSrc : '';
function between(string $source, string $start, string $end): string
{
    $s = strpos($source, $start);
    $e = $s === false ? false : strpos($source, $end, $s);
    return ($s === false || $e === false) ? '' : substr($source, $s, $e - $s);
}
$ocrSrc = between($libSrc, 'final class TesseractReceiptOcrAdapter', 'function receipt_ocr_adapter');
check('tesseract adapter exists', $ocrSrc !== '');
check('uses in-memory imageData with languages and timeout', strpos($ocrSrc, '->imageData(') !== false && strpos($ocrSrc, '->lang(') !== false && strpos($ocrSrc, '->run(') !== false);
check('checks available languages', strpos($ocrSrc, 'availableLanguages()') !== false);
check('no OCR text in error logs', preg_match('/error_log\([^;]*\$text[^;]*\);/', $ocrSrc) !== 1);
check('prepares images through GD with a dimension cap', strpos($libSrc, 'function receipt_ocr_prepare_image') !== false && strpos($libSrc, 'imagecreatefromstring') !== false);

echo $failures === 0 ? "PASS\n" : "$failures FAILED\n";
exit($failures === 0 ? 0 : 1);
