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
foreach ([
    'مبلغ ۲۵۰٬۰۰۰ تومان' => 250000,
    'مبلغ 250,000 تومان' => 250000,
    'مبلغ 250،000 تومان' => 250000,
    'مبلغ 250.000 تومان' => 250000,
] as $amountText => $expectedAmount) {
    check('canonical amount ' . $amountText, receipt_ocr_canonicalize($amountText)['amount'] === $expectedAmount);
}
check('a bare zero fragment next to a keyword is not an amount', receipt_ocr_canonicalize('مبلغ 000 تومان')['amount'] === null);
check('a zero fragment does not shadow a real amount', receipt_ocr_canonicalize('مبلغ 000 تومان 125000')['amount'] === 125000);
check('a bare year is never a canonical amount', receipt_ocr_canonicalize('سال 1405 انتقال وجه')['amount'] === null);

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

// --- capture wiring with the fake adapter (no Tesseract) ---
$GLOBALS['setting'] = ['ocr_enabled' => '1'];
$GLOBALS['receiptOcrAdapterOverride'] = new FakeReceiptOcrAdapter(true, [
    'text' => 'واریز 250000 تومان کارت 6037-9911-2233-4455 پیگیری 998877',
    'hash' => hash('sha256', 'ocr-normalized'),
    'meta' => ['amount' => 250000, 'card_last4' => '4455', 'ref' => '998877', 'date' => null],
]);
// Dummy byte payload: the fake OCR adapter ignores it and phash fails safely.
$fp = receipt_build_fingerprint(['type' => 'photo', 'file_id' => 'F1', 'file_unique_id' => 'U1', 'photo_bytes' => "\xFF\xD8\xFF\xE0bad"]);
check('build stores OCR text and hash when enabled', $fp['receipt_ocr_text'] !== null && $fp['receipt_ocr_hash'] === hash('sha256', 'ocr-normalized'));
check('build stores masked preview and canonical meta', strpos((string) $fp['receipt_ocr_preview'], '4455') !== false && strpos((string) $fp['receipt_ocr_preview'], '6037') === false && json_decode((string) $fp['receipt_ocr_meta'], true)['amount'] === 250000);
check('build marks OCR ok when tokens exist', $fp['receipt_ocr_status'] === 'ok');
unset($GLOBALS['receiptOcrAdapterOverride'], $GLOBALS['setting']);
check('build leaves OCR null when disabled', receipt_build_fingerprint(['type' => 'photo', 'file_id' => 'F1', 'photo_bytes' => "\xFF\xD8\xFF\xE0bad"])['receipt_ocr_hash'] === null);

// --- source pins for persistence and the gate ---
$persistSrc = between($libSrc, 'function receipt_persist_fingerprint', 'function receipt_find_duplicate');
check('persist writes every OCR column', strpos($persistSrc, 'receipt_ocr_hash=?') !== false && strpos($persistSrc, 'receipt_ocr_text=?') !== false && strpos($persistSrc, 'receipt_ocr_preview=?') !== false && strpos($persistSrc, 'receipt_ocr_meta=?') !== false && strpos($persistSrc, 'receipt_ocr_status=?') !== false);
$gateSrc = between($libSrc, 'function receipt_paid_gate', 'function receipt_record_override');
foreach (['receipt_ocr_hash', 'receipt_ocr_text', 'receipt_ocr_preview', 'receipt_ocr_meta'] as $ocrCol) {
    check("gate loads {$ocrCol}", strpos($gateSrc, $ocrCol) !== false);
}
$captureSrc = between($libSrc, 'function receipt_capture_and_flag', '/*');
$captureCatch = between($captureSrc, '} catch (\Throwable $e) {', 'return [');
$p5OcrResets = ['receipt_ocr_hash', 'receipt_ocr_text', 'receipt_ocr_preview', 'receipt_ocr_meta', 'receipt_ocr_status'];
$p5MissingResets = [];
foreach ($p5OcrResets as $p5OcrKey) {
    if (strpos($captureCatch, "\$fingerprint['{$p5OcrKey}'] = null;") === false) {
        $p5MissingResets[] = $p5OcrKey;
    }
}
check('capture resets every OCR field on the exception path', $captureCatch !== '' && $p5MissingResets === []);
check('no OCR text is logged anywhere', preg_match('/error_log\([^;]*receipt_ocr_text[^;]*\);/', $libSrc) !== 1);

// --- OCR cross-compare (pure) ---
$textA = 'بانک ملی واریز 250000 تومان کارت 4455 پیگیری 998877 تاریخ 1404/09/30';
$textB = 'بانک ملی واریز 250000 تومان کارت 6037 9911 2233 4455 پیگیری 998877 تاریخ 1404/09/30';
$textC = 'بانک صادرات واریز 900000 تومان کارت 1111 پیگیری 123456 تاریخ 1403/01/02';
$metaA = receipt_ocr_canonicalize($textA);
$metaC = receipt_ocr_canonicalize($textC);
check('similar receipt text scores high', receipt_ocr_similarity($textA, $textB) >= 75);
check('similar text beats unrelated text', receipt_ocr_similarity($textA, $textB) > receipt_ocr_similarity($textA, $textC));
check('same text is 100', receipt_ocr_similarity($textA, $textA) === 100);
check('invalid utf8 is 0', receipt_ocr_similarity("\xFF\xFE", $textA) === 0);
check('meta tokens are stable', receipt_ocr_meta_tokens(['amount' => 250000, 'card_last4' => '4455', 'ref' => null, 'date' => '1404/09/30']) === ['amount:250000', 'card:4455', 'date:1404/09/30']);
check('candidate needs a shared token', receipt_ocr_match_candidate($textA, $metaA, $textC, $metaC, 75) === false);
check('candidate accepts the near-duplicate', receipt_ocr_match_candidate($textA, $metaA, $textB, receipt_ocr_canonicalize($textB), 75) === true);
check('token-less identical pair still matches', receipt_ocr_match_candidate('واریز 111111', [], 'واریز 111111', [], 75) === true);
check('token-less unrelated pair is rejected', receipt_ocr_match_candidate('واریز 111111', [], 'خرید سرویس اینترنت', [], 75) === false);
check('token-less pairs use the stricter 90 threshold', strpos($libSrc, 'max($minSimilarity, 90)') !== false);
check('required similarity: shared amount uses the base threshold', receipt_ocr_match_required_similarity(['amount:250000'], 75) === 75);
check('required similarity: card-only uses 90', receipt_ocr_match_required_similarity(['card:4455'], 75) === 90);
check('required similarity: no token uses 90', receipt_ocr_match_required_similarity([], 75) === 90);
check('malformed JSON meta decodes to an empty array', receipt_ocr_meta_decode('{not json') === [] && receipt_ocr_meta_decode(null) === []);

// --- source pins: bounded query, exact tier, persisted flag only ---
$findSrc = between($libSrc, 'function receipt_find_duplicate', 'function receipt_flag_duplicate');
check('OCR exact tier uses the hash', strpos($findSrc, 'ocr_exact') !== false && strpos($findSrc, 'receipt_ocr_hash=?') !== false);
check('OCR fuzzy query is bounded and excludes self', strpos($findSrc, 'LIMIT :ocr_limit') !== false && strpos($findSrc, 'id_order<>:exclude_order') !== false && strpos($findSrc, 'ORDER BY id DESC') !== false && strpos($findSrc, "payment_Status IN ('paid','waiting')") !== false && strpos($findSrc, ':exclude_order') !== false);
check('OCR tier runs after phash', strpos($findSrc, 'ocr_exact') > strpos($findSrc, 'phash'));
check('OCR match_type values fit the column', strlen('ocr_fuzzy') <= 20 && strlen('ocr_exact') <= 20);
$warnSrc = between($libSrc, 'function receipt_render_duplicate_warning', 'function receipt_send_prior_preview');
check('warning shows OCR distance', strpos($warnSrc, "'ocr_fuzzy'") !== false);
check('OCR never writes duplicate metadata directly', strpos($findSrc, 'UPDATE Payment_report SET receipt_duplicate') === false && strpos($findSrc, 'receipt_duplicate_override') === false);

echo $failures === 0 ? "PASS\n" : "$failures FAILED\n";
exit($failures === 0 ? 0 : 1);
