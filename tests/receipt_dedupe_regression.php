<?php
require_once __DIR__ . '/../lib/receipt_dedupe.php';
$failures = 0;
function check(string $name, bool $ok): void { global $failures; if (!$ok) { $failures++; echo "FAIL: $name\n"; } }

check('persian+arabic digits', receipt_normalize_text('مبلغ ۱۲٣') === 'مبلغ 123');
check('case+whitespace', receipt_normalize_text("  AB\tCD\r\nEF  ") === 'ab cd ef');
check('invalid utf8 null', receipt_normalize_text("\xFF\xFE") === null);
check('text hash stable', receipt_text_fingerprint('کد ۱۲۳')['text_hash'] === hash('sha256', 'کد 123'));
check('preview capped 500', mb_strlen(receipt_text_fingerprint(str_repeat('x9 ', 400))['text_preview']) === 500);
// guard (RF1):
check('slash rejected', receipt_text_guard_accepts('/start 123', []) === false);
check('no digit rejected', receipt_text_guard_accepts('hello world', []) === false);
check('raw key label rejected', receipt_text_guard_accepts('text_sell', ['text_sell']) === false);
check('resolved label rejected', receipt_text_guard_accepts('خرید', ['خرید ']) === false);
check('valid receipt accepted', receipt_text_guard_accepts('TX 99213 ref 88', ['خرید']) === true);
check('non-plain rejected', receipt_text_guard_accepts('TX 99213', [], false) === false);
check('over 4096 rejected', receipt_text_guard_accepts(str_repeat('9', 4097), []) === false);
// phash:
check('hex16 valid', receipt_phash_is_valid('0123456789abcdef') === true);
check('upper invalid', receipt_phash_is_valid('0123456789ABCDEF') === false);
check('hamming 0', receipt_phash_hamming('0000000000000000', '0000000000000000') === 0);
check('hamming 4', receipt_phash_hamming('0000000000000000', '000000000000000f') === 4);
check('hamming invalid null', receipt_phash_hamming('xyz', '0000000000000000') === null);
check('ocr null adapter', receipt_ocr_adapter()->isEnabled() === false && receipt_ocr_adapter()->hashBytes('x') === null);
check('config defaults', receipt_dedupe_config()['phash_max_distance'] === 8 && receipt_dedupe_config()['ocr_enabled'] === false);

// Task 3: fingerprint build (pure — bytes passed in, no network).
$fp = receipt_build_fingerprint(['type'=>'text','raw_text'=>'کد ۱۲۳ ABC']);
check('text fp', $fp['receipt_type']==='text' && $fp['receipt_text_hash']===hash('sha256','کد 123 abc') && $fp['receipt_fp_status']==='ok' && $fp['receipt_ocr_hash']===null);
$fp = receipt_build_fingerprint(['type'=>'photo','file_id'=>'F1','file_unique_id'=>'U1','photo_bytes'=>"\xFF\xD8\xFF\xE0bad"]);
check('photo partial without phash', $fp['receipt_sha256']===hash('sha256',"\xFF\xD8\xFF\xE0bad") && $fp['receipt_phash']===null && $fp['receipt_fp_status']==='partial');
$fp = receipt_build_fingerprint(['type'=>'photo','file_id'=>'F1','file_unique_id'=>'U1']);
check('photo ids-only partial', $fp['receipt_fp_status']==='partial' && $fp['receipt_sha256']===null); // no download attempted without bytes/token
$fp = receipt_build_fingerprint(['type'=>'text','raw_text'=>'   ']);
check('empty text failed', $fp['receipt_text_hash']===null && $fp['receipt_fp_status']==='failed');

// Task 3: static source-shape checks for download/persist/lookup/flag/capture.
$libSrc = file_get_contents(__DIR__ . '/../lib/receipt_dedupe.php');
check('lib source readable', is_string($libSrc) && $libSrc !== '');
$libSrc = is_string($libSrc) ? $libSrc : '';
$fnSlice = static function (string $name, string $nextName) use ($libSrc): string {
    $start = strpos($libSrc, 'function ' . $name);
    if ($start === false) {
        return '';
    }
    $end = strpos($libSrc, 'function ' . $nextName, $start);
    return $end === false ? substr($libSrc, $start) : substr($libSrc, $start, $end - $start);
};
$downloadSrc = $fnSlice('receipt_download_photo_bytes', 'receipt_build_fingerprint');
check('download helper exists', $downloadSrc !== '');
check('download bounded timeouts', strpos($downloadSrc, 'CURLOPT_TIMEOUT') !== false && strpos($downloadSrc, 'CURLOPT_CONNECTTIMEOUT') !== false && strpos($downloadSrc, "'timeout'") !== false);
check('download temp cleanup in finally', strpos($downloadSrc, 'finally') !== false && strpos($downloadSrc, 'unlink') !== false);

$persistSrc = $fnSlice('receipt_persist_fingerprint', 'receipt_find_duplicate');
check('persist updates Payment_report', strpos($persistSrc, 'UPDATE Payment_report') !== false);
check('persist clears select cache', strpos($persistSrc, "clearSelectCache('Payment_report')") !== false);

$findSrc = $fnSlice('receipt_find_duplicate', 'receipt_flag_duplicate');
check('find exists', $findSrc !== '');
check('find filters paid+waiting', strpos($findSrc, "payment_Status IN ('paid','waiting')") !== false);
check('find excludes self', strpos($findSrc, 'id_order<>?') !== false);
check('find exact priority order', strpos($findSrc, 'receipt_file_unique_id') < strpos($findSrc, 'receipt_sha256') && strpos($findSrc, 'receipt_sha256') < strpos($findSrc, 'receipt_text_hash'));
check('find file_id owner bottype condition', strpos($findSrc, 'bottype IS NULL') !== false && strpos($findSrc, 'bottype=?') !== false && strpos($findSrc, '$bottype') === false);
check('find exact limit 1', strpos($findSrc, 'LIMIT 1') !== false);
check('find phash filters algo/version', strpos($findSrc, 'receipt_phash_algo=?') !== false && strpos($findSrc, 'receipt_phash_version=?') !== false);
$validPos = strpos($findSrc, 'receipt_phash_is_valid');
$hammingPos = strpos($findSrc, 'receipt_phash_hamming');
check('find validates hex16 before distance', $validPos !== false && $hammingPos !== false && $validPos < $hammingPos);
$candidateSelect = '';
if (preg_match('/\$candidateSelectSql\s*=\s*"([^"]+)"/', $findSrc, $m) === 1) {
    $candidateSelect = $m[1];
}
check('find candidate select is narrow', $candidateSelect !== '' && strpos($candidateSelect, 'receipt_phash') !== false && strpos($candidateSelect, 'receipt_phash_algo') !== false && strpos($candidateSelect, 'receipt_text_preview') === false && strpos($candidateSelect, 'dec_not_confirmed') === false);
check('find winner follow-up fetch', strpos($findSrc, 'SELECT receipt_file_id,receipt_text_preview FROM Payment_report WHERE id_order=?') !== false);

$flagSrc = $fnSlice('receipt_flag_duplicate', 'receipt_capture_and_flag');
check('flag updates duplicate metadata', strpos($flagSrc, 'receipt_duplicate_of_order_id') !== false && strpos($flagSrc, 'receipt_duplicate_detected_at') !== false);
check('flag clears select cache', strpos($flagSrc, "clearSelectCache('Payment_report')") !== false);

$captureSrc = $fnSlice('receipt_capture_and_flag', '__no_such_function__');
check('capture sequence build-persist-find-flag', $captureSrc !== ''
    && strpos($captureSrc, 'receipt_build_fingerprint(') < strpos($captureSrc, 'receipt_persist_fingerprint(')
    && strpos($captureSrc, 'receipt_persist_fingerprint(') < strpos($captureSrc, 'receipt_find_duplicate(')
    && strpos($captureSrc, 'receipt_find_duplicate(') < strpos($captureSrc, 'receipt_flag_duplicate('));

echo $failures === 0 ? "PASS\n" : "FAILURES: $failures\n";
exit($failures === 0 ? 0 : 1);
