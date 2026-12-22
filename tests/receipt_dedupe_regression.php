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
// phash corroboration: same bank-app layout must not flag on phash alone.
$metaA = json_encode(['amount' => 100000, 'card_last4' => '5044', 'ref' => '698487', 'date' => '1405/08/10'], JSON_UNESCAPED_UNICODE);
$metaB = json_encode(['amount' => 1260000, 'card_last4' => '6601', 'ref' => '784344885852', 'date' => '1405/09/30'], JSON_UNESCAPED_UNICODE);
check('phash corroboration rejects different amount+card', receipt_phash_corroborated(['receipt_ocr_meta' => $metaA], ['receipt_ocr_meta' => $metaB], 0) === false);
check('phash corroboration accepts same canonical data', receipt_phash_corroborated(['receipt_ocr_meta' => $metaA], ['receipt_ocr_meta' => $metaA], 4) === true);
check('phash corroboration rejects amount-only difference', receipt_phash_corroborated(['receipt_ocr_meta' => json_encode(['amount' => 100000, 'card_last4' => '5044'])], ['receipt_ocr_meta' => json_encode(['amount' => 200000, 'card_last4' => '5044'])], 0) === false);
check('phash corroboration rejects card-only difference', receipt_phash_corroborated(['receipt_ocr_meta' => json_encode(['amount' => 100000, 'card_last4' => '5044'])], ['receipt_ocr_meta' => json_encode(['amount' => 100000, 'card_last4' => '6601'])], 0) === false);
check('phash corroboration requires a shared canonical field', receipt_phash_corroborated(['receipt_ocr_meta' => json_encode(['amount' => 100000])], ['receipt_ocr_meta' => json_encode(['ref' => '123456'])], 0) === false);
check('phash corroboration rejects date-only overlap', receipt_phash_corroborated(['receipt_ocr_meta' => json_encode(['date' => '1405/08/10'])], ['receipt_ocr_meta' => json_encode(['date' => '1405/08/10'])], 0) === false);
check('phash corroboration never flags without canonical data (deliberate phash coverage loss)', receipt_phash_corroborated([], [], 0) === false && receipt_phash_corroborated([], [], 2) === false && receipt_phash_corroborated([], [], 3) === false);
check('phash corroboration derives canonical data from OCR text', receipt_phash_corroborated(['receipt_ocr_text' => "مبلغ 100,000 ریال\nکارت 6219-8612-3456-5044"], ['receipt_ocr_meta' => $metaA], 0) === true);
check('phash corroboration one text-less side stays conservative', receipt_phash_corroborated(['receipt_ocr_meta' => $metaA], [], 3) === false);
// Production false positive (v1.42.0): one side carried a single garbage token
// (an amount misread from the layout) and the other had no OCR data at all; the
// pair was flagged at dHash distance 1 on layout alone.
check('phash corroboration rejects one-sided token-only match', receipt_phash_corroborated(['receipt_ocr_meta' => json_encode(['amount' => 5892, 'card_last4' => null, 'ref' => null, 'date' => null])], [], 1) === false);

// Same bank-app layout, different transfer content: canonicalization must keep
// the two receipts apart (masked origin cards yield no card token on either).
$bankReceiptA = receipt_ocr_canonicalize('بانک مهر ایران انتقال وجه مبلغ 2,100,000 ریال کارت مبدأ 6219 86** **** 0453 شماره پیگیری 794636610981 تاریخ 1405/12/01 17:02');
$bankReceiptB = receipt_ocr_canonicalize('بانک مهر ایران انتقال وجه مبلغ 1,260,000 ریال کارت مبدأ 6219 86** **** 6601 شماره پیگیری 784344885852 تاریخ 1405/09/30 14:11');
check('same-layout bank A derives amount/ref/date', $bankReceiptA['amount'] === 2100000 && $bankReceiptA['ref'] === '794636610981' && $bankReceiptA['date'] === '1405/12/01');
check('same-layout bank B derives amount/ref/date', $bankReceiptB['amount'] === 1260000 && $bankReceiptB['ref'] === '784344885852' && $bankReceiptB['date'] === '1405/09/30');
check('same-layout bank pair shares no canonical token', array_intersect(receipt_ocr_meta_tokens($bankReceiptA), receipt_ocr_meta_tokens($bankReceiptB)) === []);
check('same-layout bank pair rejected by corroboration', receipt_phash_corroborated(['receipt_ocr_meta' => json_encode($bankReceiptA)], ['receipt_ocr_meta' => json_encode($bankReceiptB)], 1) === false);
// Validated canonical amounts: a stored token is only corroborating when it is
// backed by the text as a strong amount (money-keyword-adjacent or grouped).
check('phash corroboration rejects shared bare-year amount', receipt_phash_corroborated(['receipt_ocr_meta' => json_encode(['amount' => 1405])], ['receipt_ocr_meta' => json_encode(['amount' => 1405])], 1) === false);
check('phash corroboration rejects shared unvalidated fragment amount', receipt_phash_corroborated(['receipt_ocr_meta' => json_encode(['amount' => 5892])], ['receipt_ocr_meta' => json_encode(['amount' => 5892])], 1) === false);
check('phash corroboration accepts validated identical grouped amount', receipt_phash_corroborated(['receipt_ocr_meta' => json_encode(['amount' => 2100000]), 'receipt_ocr_text' => 'مبلغ 2,100,000 ریال'], ['receipt_ocr_meta' => json_encode(['amount' => 2100000]), 'receipt_ocr_text' => 'مبلغ 2,100,000 ریال'], 1) === true);
check('phash corroboration prefers text-derived amount over invalid stored one', receipt_phash_corroborated(['receipt_ocr_meta' => json_encode(['amount' => 5892]), 'receipt_ocr_text' => 'مبلغ 2,100,000 ریال'], ['receipt_ocr_meta' => json_encode(['amount' => 2100000]), 'receipt_ocr_text' => 'مبلغ 2,100,000 ریال'], 1) === true);
check('phash corroboration conflicting text amount does not veto matching stored amount', receipt_phash_corroborated(['receipt_ocr_meta' => json_encode(['amount' => 2100000, 'card_last4' => '5044']), 'receipt_ocr_text' => 'مبلغ 1,260,000 ریال'], ['receipt_ocr_meta' => json_encode(['amount' => 2100000, 'card_last4' => '5044'])], 1) === true);
check('phash corroboration rejects equal weak amount when a shared card differs', receipt_phash_corroborated(['receipt_ocr_meta' => json_encode(['amount' => 5892, 'card_last4' => '0453'])], ['receipt_ocr_meta' => json_encode(['amount' => 5892, 'card_last4' => '6601'])], 1) === false);

// Real dHash measurement: same layout, different receipt data (needs vendor + GD freetype).
$phashAutoload = __DIR__ . '/../vendor/autoload.php';
$phashFont = __DIR__ . '/../assets/fonts/Vazirmatn-Regular.ttf';
if (is_file($phashAutoload) && function_exists('imagettftext') && is_file($phashFont)) {
    require_once $phashAutoload;
    if (class_exists(\Jenssegers\ImageHash\ImageHash::class)) {
        $renderReceipt = static function (array $fields) use ($phashFont): string {
            $im = imagecreatetruecolor(600, 900);
            $white = imagecolorallocate($im, 255, 255, 255);
            $blue = imagecolorallocate($im, 21, 101, 192);
            $dark = imagecolorallocate($im, 40, 40, 40);
            $grey = imagecolorallocate($im, 120, 120, 120);
            imagefilledrectangle($im, 0, 0, 600, 900, $white);
            imagefilledrectangle($im, 0, 0, 600, 180, $blue);
            imagettftext($im, 30, 0, 40, 90, $white, $phashFont, 'Transfer');
            imagettftext($im, 18, 0, 40, 140, $white, $phashFont, 'انتقال وجه');
            $y = 260;
            foreach ($fields as $label => $value) {
                imagettftext($im, 16, 0, 40, $y, $grey, $phashFont, $label);
                imagettftext($im, 22, 0, 240, $y, $dark, $phashFont, $value);
                imageline($im, 40, $y + 14, 560, $y + 14, imagecolorallocate($im, 220, 220, 220));
                $y += 70;
            }
            imagefilledrectangle($im, 0, 810, 600, 900, imagecolorallocate($im, 235, 240, 250));
            imagettftext($im, 14, 0, 40, 860, $grey, $phashFont, 'بانک مهر ایران - پشتیبانی ۰۲۱۰');
            ob_start();
            imagepng($im);
            $png = (string) ob_get_clean();
            imagedestroy($im);
            return $png;
        };
        $receiptHash = static function (string $bytes): string {
            $hasher = new \Jenssegers\ImageHash\ImageHash(new \Jenssegers\ImageHash\Implementations\DifferenceHash());
            return str_pad(strtolower((string) $hasher->hash($bytes)), 16, '0', STR_PAD_LEFT);
        };
        $layoutA = $renderReceipt(['مبلغ' => '100,000 ریال', 'فرستنده' => 'مهدی فلاح نژادمجرشین', 'کارت مقصد' => '6219 86** **** 5044', 'شماره پیگیری' => '698487', 'تاریخ' => '1405/08/10 23:00']);
        $layoutB = $renderReceipt(['مبلغ' => '1,260,000 ریال', 'فرستنده' => 'امیررضا شهابی', 'کارت مقصد' => '6219 86** **** 6601', 'شماره پیگیری' => '784344885852', 'تاریخ' => '1405/09/30 14:11']);
        $measuredDistance = receipt_phash_hamming($receiptHash($layoutA), $receiptHash($layoutB));
        check('layout-only receipts measure within the old phash threshold', $measuredDistance !== null && $measuredDistance <= 4);
        check('layout-only receipts are rejected by corroboration', receipt_phash_corroborated(['receipt_ocr_meta' => $metaA], ['receipt_ocr_meta' => $metaB], (int) $measuredDistance) === false);
        check('layout-only receipts without canonical data are rejected', receipt_phash_corroborated([], [], (int) $measuredDistance) === false);
        $jpegA = static function (string $png): string {
            $im = imagecreatefromstring($png);
            ob_start();
            imagejpeg($im, null, 85);
            $bytes = (string) ob_get_clean();
            imagedestroy($im);
            return $bytes;
        };
        $sameDistance = receipt_phash_hamming($receiptHash($layoutA), $receiptHash($jpegA($layoutA)));
        check('identical receipt re-encoded keeps distance 0 and corroborates', $sameDistance === 0 && receipt_phash_corroborated(['receipt_ocr_meta' => $metaA], ['receipt_ocr_meta' => $metaA], (int) $sameDistance) === true);
    }
}
check('ocr null adapter', receipt_ocr_adapter()->isEnabled() === false && receipt_ocr_adapter()->hashBytes('x') === null);
check('config defaults', receipt_dedupe_config()['phash_max_distance'] === 4 && receipt_dedupe_config()['phash_max_distance_no_text'] === 2 && receipt_dedupe_config()['ocr_enabled'] === false);
check('config OCR defaults off and bounded', receipt_dedupe_config()['ocr_min_similarity'] === 75
    && receipt_dedupe_config()['ocr_candidate_limit'] === 50
    && receipt_dedupe_config()['ocr_min_text_len'] === 20
    && receipt_dedupe_config()['ocr_langs'] === ['fas', 'eng']);
$GLOBALS['setting'] = ['ocr_enabled' => '1'];
check('config OCR follows the setting', receipt_dedupe_config()['ocr_enabled'] === true);
$GLOBALS['setting'] = ['ocr_enabled' => '0'];
check('config OCR explicit off wins', receipt_dedupe_config()['ocr_enabled'] === false);
unset($GLOBALS['setting']);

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

// Task 4: normalize bottype scope (no DB).
check('normalize scope null main', receipt_normalize_bottype_scope(null) === '');
check('normalize scope blank main', receipt_normalize_bottype_scope('  ') === '');
check('normalize scope token trimmed', receipt_normalize_bottype_scope(' TOK ') === 'TOK');

// Task 4: warning rendering (brief cases + ordering/escaping, no DB).
check('warning escapes html', strpos(receipt_render_duplicate_warning(['order_id'=>'<b>1</b>','id_user'=>'2','status'=>'paid','match_type'=>'phash','distance'=>3,'detected_at'=>'2026/01/01 00:00:00']), '<b>1</b>') === false);
check('warning shows distance for phash', strpos(receipt_render_duplicate_warning(['order_id'=>'A','id_user'=>'2','status'=>'paid','match_type'=>'phash','distance'=>3,'detected_at'=>'x']), '3') !== false);
check('warning escapes quotes', strpos(receipt_render_duplicate_warning(['order_id'=>'"><script>','id_user'=>'2','status'=>'paid','match_type'=>'phash','distance'=>3,'detected_at'=>'x']), '<script>') === false && strpos(receipt_render_duplicate_warning(['order_id'=>'"><script>','id_user'=>'2','status'=>'paid','match_type'=>'phash','distance'=>3,'detected_at'=>'x']), '&quot;') !== false);
check('warning placeholder order and non-phash dash', receipt_render_duplicate_warning(['order_id'=>'P1','id_user'=>'U2','status'=>'waiting','match_type'=>'sha256','distance'=>3,'detected_at'=>'T9'], 'A:%s|B:%s|C:%s|D:%s|E:%s|F:%s') === 'A:P1|B:U2|C:waiting|D:sha256|E:-|F:T9');
check('warning phash distance value', receipt_render_duplicate_warning(['order_id'=>'P1','id_user'=>'U2','status'=>'paid','match_type'=>'phash','distance'=>7,'detected_at'=>'T9'], 'A:%s|B:%s|C:%s|D:%s|E:%s') === 'A:P1|B:U2|C:paid|D:phash|E:7');
$GLOBALS['textbotlang'] = ['Admin' => ['Payment' => ['duplicateWarning' => 'TPL %s %s %s %s %s %s']]];
check('warning uses global template', receipt_render_duplicate_warning(['order_id'=>'P1','id_user'=>'U2','status'=>'paid','match_type'=>'phash','distance'=>1,'detected_at'=>'T9']) === 'TPL P1 U2 paid phash 1 T9');
unset($GLOBALS['textbotlang']);
// Final-review fix 3: prior text preview is appended escaped when present.
$warnPreviewRendered = receipt_render_duplicate_warning(['order_id'=>'P1','id_user'=>'U2','status'=>'waiting','match_type'=>'text_sha256','distance'=>0,'detected_at'=>'T9','text_preview'=>'<script>alert(1)</script> "123"'], 'A:%s|B:%s|C:%s|D:%s|E:%s|F:%s');
check('warning with text_preview appends escaped preview', strpos($warnPreviewRendered, '&lt;script&gt;alert(1)&lt;/script&gt; &quot;123&quot;') !== false);
check('warning with text_preview does not emit raw html', strpos($warnPreviewRendered, '<script>') === false);
check('warning without text_preview unchanged', receipt_render_duplicate_warning(['order_id'=>'P1','id_user'=>'U2','status'=>'waiting','match_type'=>'sha256','distance'=>3,'detected_at'=>'T9'], 'A:%s|B:%s|C:%s|D:%s|E:%s|F:%s') === 'A:P1|B:U2|C:waiting|D:sha256|E:-|F:T9');
check('warning empty text_preview unchanged', receipt_render_duplicate_warning(['order_id'=>'P1','id_user'=>'U2','status'=>'waiting','match_type'=>'sha256','distance'=>3,'detected_at'=>'T9','text_preview'=>''], 'A:%s|B:%s|C:%s|D:%s|E:%s|F:%s') === 'A:P1|B:U2|C:waiting|D:sha256|E:-|F:T9');

// Task 4: lang keys in all four files under Admin.Payment.
foreach (['fa', 'en', 'ru', 'zh'] as $langCode) {
    $langArr = require __DIR__ . '/../lang/' . $langCode . '.php';
    $langTpl = is_array($langArr) ? ($langArr['Admin']['Payment']['duplicateWarning'] ?? null) : null;
    check('lang ' . $langCode . ' duplicateWarning', is_string($langTpl) && substr_count($langTpl, '%s') === 6);
}

// Task 4: lock helpers + gate fail open with no DB connection in this script.
check('lock acquire fail-open without pdo', receipt_lock_acquire() === false);
$lockReleaseResult = receipt_lock_release();
check('lock release without pdo no-op', $lockReleaseResult === null);
$gateNoDb = receipt_paid_gate('ORDER-NO-DB');
check('gate fail-open without pdo', $gateNoDb['allowed'] === true && $gateNoDb['code'] === 'error' && $gateNoDb['match'] === null && $gateNoDb['flagged'] === false);

// Task 4: prior preview scope guard (stub telegram records calls, no network).
$GLOBALS['receipt_test_telegram_calls'] = [];
if (!function_exists('telegram')) {
    function telegram($method, $datas = [], $token = null, $allowEmojiFallback = true)
    {
        $GLOBALS['receipt_test_telegram_calls'][] = ['method' => $method, 'datas' => $datas, 'token' => $token];
        return ['ok' => true];
    }
}
check('preview same main scope sends', receipt_send_prior_preview('99', ['receipt_file_id' => 'FID1', 'bottype' => ''], 'CURRENT_TOKEN', '') === true
    && count($GLOBALS['receipt_test_telegram_calls']) === 1
    && $GLOBALS['receipt_test_telegram_calls'][0]['method'] === 'sendphoto'
    && $GLOBALS['receipt_test_telegram_calls'][0]['token'] === 'CURRENT_TOKEN'
    && $GLOBALS['receipt_test_telegram_calls'][0]['datas'] === ['chat_id' => '99', 'photo' => 'FID1']);
check('preview cross-scope blocked', receipt_send_prior_preview('99', ['receipt_file_id' => 'FID1', 'bottype' => 'TOK2'], 'CURRENT_TOKEN', '') === false
    && count($GLOBALS['receipt_test_telegram_calls']) === 1);
check('preview empty file blocked', receipt_send_prior_preview('99', ['receipt_file_id' => '  ', 'bottype' => ''], 'CURRENT_TOKEN', '') === false
    && count($GLOBALS['receipt_test_telegram_calls']) === 1);
check('preview vpnbot scope sends', receipt_send_prior_preview('99', ['receipt_file_id' => 'FID2', 'bottype' => 'TOK2'], 'TOK2', 'TOK2') === true
    && $GLOBALS['receipt_test_telegram_calls'][1]['token'] === 'TOK2'
    && $GLOBALS['receipt_test_telegram_calls'][1]['datas']['photo'] === 'FID2');

// Task 4: static contract checks (brief cases + gate/override source shape).
$src = file_get_contents(__DIR__.'/../lib/receipt_dedupe.php');
check('gate never acquires lock', strpos($src, 'function receipt_paid_gate') !== false && substr_count($src, 'receipt_lock_acquire(') === 1); // definition only
check('lock release in finally pattern available', strpos($src, 'SELECT RELEASE_LOCK(?)') !== false);
check('preview scope guard', strpos($src, 'receipt_send_prior_preview') !== false && strpos($src, 'currentBottypeScope') !== false);
check('override conditional on flagged+nonterminal', strpos($src, 'receipt_duplicate_of_order_id IS NOT NULL') !== false);
check('lock acquire uses GET_LOCK', strpos($src, 'SELECT GET_LOCK(?,?)') !== false);
// Final-review fix 6: lock contention is logged (never token/secrets).
$lockSrcFix6 = $fnSlice('receipt_lock_acquire', 'receipt_lock_release');
check('lock acquire logs timeout when GET_LOCK not acquired', $lockSrcFix6 !== '' && strpos($lockSrcFix6, 'lock not acquired') !== false && strpos($lockSrcFix6, 'error_log(') !== false && strpos($lockSrcFix6, '$acquired') !== false);
check('lock acquire timeout log has no token', strpos($lockSrcFix6, 'token') === false && strpos($lockSrcFix6, 'GET_LOCK not acquired') !== false || strpos($lockSrcFix6, 'lock not acquired') !== false);
$gateSrc = $fnSlice('receipt_paid_gate', 'receipt_record_override');
check('gate slice exists', $gateSrc !== '');
check('gate never calls lock helpers', strpos($gateSrc, 'receipt_lock_acquire(') === false && strpos($gateSrc, 'receipt_lock_release(') === false);
check('gate fresh load cache false', strpos($gateSrc, "'cache' => false") !== false);
check('gate order fingerprint-flagged-find-flag', strpos($gateSrc, 'receipt_row_has_fingerprint(') < strpos($gateSrc, 'receipt_row_is_flagged(')
    && strpos($gateSrc, 'receipt_row_is_flagged(') < strpos($gateSrc, 'receipt_find_duplicate(')
    && strpos($gateSrc, 'receipt_find_duplicate(') < strpos($gateSrc, 'receipt_flag_duplicate('));
check('gate derives scope from row', strpos($gateSrc, 'receipt_normalize_bottype_scope(') !== false);
check('gate no legacy fingerprint column', strpos($gateSrc, 'dec_not_confirmed') === false);
$overrideSrc = $fnSlice('receipt_record_override', 'receipt_render_duplicate_warning');
check('override slice exists', $overrideSrc !== '');
check('override nonterminal predicate', strpos($overrideSrc, "payment_Status NOT IN ('paid','reject','rejected','expire')") !== false);
check('override refunded predicate', strpos($overrideSrc, "(refunded_at IS NULL OR refunded_at='')") !== false);
check('override bottype scope predicates', strpos($overrideSrc, '(bottype IS NULL OR bottype=') !== false && strpos($overrideSrc, 'bottype=?') !== false);
check('override rowcount one and cache clear', strpos($overrideSrc, 'rowCount() === 1') !== false && strpos($overrideSrc, "clearSelectCache('Payment_report')") !== false);
check('override afterGuardedClaim requires paid flagged row', strpos($overrideSrc, 'bool $afterGuardedClaim = false') !== false && strpos($overrideSrc, "payment_Status = 'paid'") !== false && strpos($overrideSrc, 'receipt_duplicate_of_order_id IS NOT NULL') !== false && strpos($overrideSrc, '$afterGuardedClaim ?') !== false);
check('override default still excludes paid', strpos($overrideSrc, "payment_Status NOT IN ('paid','reject','rejected','expire')") !== false);
$renderSrc = $fnSlice('receipt_render_duplicate_warning', 'receipt_send_prior_preview');
check('render escapes with ENT_QUOTES', strpos($renderSrc, 'htmlspecialchars(') !== false && strpos($renderSrc, 'ENT_QUOTES') !== false && strpos($renderSrc, 'ENT_SUBSTITUTE') !== false);
check('render reads duplicateWarning lang key', strpos($renderSrc, 'duplicateWarning') !== false);
check('render appends escaped text_preview from match', strpos($renderSrc, "htmlspecialchars((string) \$match['text_preview'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')") !== false);
$previewSrc = $fnSlice('receipt_send_prior_preview', '__no_such_function__');
check('preview slice uses current token sendphoto', strpos($previewSrc, "telegram('sendphoto'") !== false && strpos($previewSrc, '$currentBotToken') !== false && strpos($previewSrc, '$currentBottypeScope') !== false);
check('preview normalizes prior bottype', strpos($previewSrc, 'receipt_normalize_bottype_scope(') !== false);

// Task 5: photo metadata in all three botapi parsers + vpnbot bounded timeouts.
$botapiFiles = [
    'main botapi' => __DIR__ . '/../botapi.php',
    'vpnbot Default botapi' => __DIR__ . '/../vpnbot/Default/botapi.php',
    'vpnbot update botapi' => __DIR__ . '/../vpnbot/update/botapi.php',
];
foreach ($botapiFiles as $label => $path) {
    $botapiSrc = file_get_contents($path);
    check($label . ' readable', is_string($botapiSrc) && $botapiSrc !== '');
    $botapiSrc = is_string($botapiSrc) ? $botapiSrc : '';
    check($label . ' largestPhoto snapshot', strpos($botapiSrc, '$largestPhoto = $photo ? $photo[count($photo)-1] : []') !== false);
    $largestPos = strpos($botapiSrc, '$largestPhoto');
    $endPos = strpos($botapiSrc, 'end($photo)');
    check($label . ' snapshot before end()', $largestPos !== false && $endPos !== false && $largestPos < $endPos);
    check($label . ' photoFileUniqueId from largest', strpos($botapiSrc, "\$photoFileUniqueId = \$largestPhoto['file_unique_id'] ?? '';") !== false);
    check($label . ' photoWidth from largest', strpos($botapiSrc, "\$photoWidth  = (int) (\$largestPhoto['width'] ?? 0);") !== false);
    check($label . ' photoHeight from largest', strpos($botapiSrc, "\$photoHeight = (int) (\$largestPhoto['height'] ?? 0);") !== false);
}
$mainSrc = file_get_contents(__DIR__ . '/../botapi.php');
check('main botapi timeouts unchanged 10/5', is_string($mainSrc) && strpos($mainSrc, 'CURLOPT_TIMEOUT, 10') !== false && strpos($mainSrc, 'CURLOPT_CONNECTTIMEOUT, 5') !== false);
foreach (['vpnbot Default botapi' => __DIR__ . '/../vpnbot/Default/botapi.php', 'vpnbot update botapi' => __DIR__ . '/../vpnbot/update/botapi.php'] as $label => $path) {
    $vpnSrc = file_get_contents($path);
    $vpnSrc = is_string($vpnSrc) ? $vpnSrc : '';
    $tgStart = strpos($vpnSrc, 'function telegram(');
    $tgEnd = $tgStart === false ? false : strpos($vpnSrc, 'function sendmessage', $tgStart);
    $tgSlice = ($tgStart === false || $tgEnd === false) ? '' : substr($vpnSrc, $tgStart, $tgEnd - $tgStart);
    check($label . ' telegram slice exists', $tgSlice !== '');
    check($label . ' telegram bounded timeouts', strpos($tgSlice, 'CURLOPT_TIMEOUT, 10') !== false && strpos($tgSlice, 'CURLOPT_CONNECTTIMEOUT, 5') !== false);
}

// Task 6: main intake handlers (static source shape in index.php).
$indexSrcTask6 = file_get_contents(__DIR__ . '/../index.php');
check('task6 index readable', is_string($indexSrcTask6) && $indexSrcTask6 !== '');
$indexSrcTask6 = is_string($indexSrcTask6) ? $indexSrcTask6 : '';
$t6CryptoMarker = '} elseif ($user[\'step\'] == "getresidcurrency") {';
$t6CardMarker = '} elseif ($user[\'step\'] == "cart_to_cart_user") {';
$t6NextMarker = '} elseif ($datain == "Discount") {';
$t6CryptoStart = strpos($indexSrcTask6, $t6CryptoMarker);
$t6CardStart = strpos($indexSrcTask6, $t6CardMarker);
$t6NextStart = strpos($indexSrcTask6, $t6NextMarker);
$t6CryptoBranch = ($t6CryptoStart !== false && $t6CardStart !== false && $t6CardStart > $t6CryptoStart)
    ? substr($indexSrcTask6, $t6CryptoStart, $t6CardStart - $t6CryptoStart)
    : '';
$t6CardBranch = ($t6CardStart !== false && $t6NextStart !== false && $t6NextStart > $t6CardStart)
    ? substr($indexSrcTask6, $t6CardStart, $t6NextStart - $t6CardStart)
    : '';
check('task6 crypto branch extractable', $t6CryptoBranch !== '');
check('task6 card branch extractable', $t6CardBranch !== '');
$t6GuardNeedle = 'receipt_text_guard_accepts((string)$text, receipt_main_ignored_labels(), true)';
check('task6 crypto guard before step home and claim', strpos($t6CryptoBranch, $t6GuardNeedle) !== false
    && strpos($t6CryptoBranch, $t6GuardNeedle) < strpos($t6CryptoBranch, "step('home'")
    && strpos($t6CryptoBranch, "step('home'") < strpos($t6CryptoBranch, "payment_Status='waiting'"));
check('task6 crypto dec_not_confirmed preserved after capture', strpos($t6CryptoBranch, 'dec_not_confirmed') !== false
    && strpos($t6CryptoBranch, 'receipt_capture_and_flag(') < strpos($t6CryptoBranch, 'dec_not_confirmed'));
check('task6 card guard before step home', strpos($t6CardBranch, $t6GuardNeedle) !== false
    && strpos($t6CardBranch, $t6GuardNeedle) < strpos($t6CardBranch, "step('home'"));
check('task6 card invalid media uses onlyOneImage with backuser', strpos($t6CardBranch, '$textbotlang[\'users\'][\'Balance\'][\'onlyOneImage\'], $backuser') !== false);
check('task6 card invalid text uses askReceiptImage with backuser', strpos($t6CardBranch, '$textbotlang[\'users\'][\'Balance\'][\'askReceiptImage\'], $backuser') !== false);
check('task6 both capture after rowCount and before notify', strpos($t6CryptoBranch, 'rowCount() !== 1') < strpos($t6CryptoBranch, 'receipt_capture_and_flag(')
    && strpos($t6CryptoBranch, 'receipt_capture_and_flag(') < strpos($t6CryptoBranch, 'foreach ($admin_ids as $notifyAdmin)')
    && strpos($t6CardBranch, 'rowCount() !== 1') < strpos($t6CardBranch, 'receipt_capture_and_flag(')
    && strpos($t6CardBranch, 'receipt_capture_and_flag(') < strpos($t6CardBranch, 'foreach ($admin_ids as $notifyAdmin)'));
check('task6 both render warning and prior preview', strpos($t6CryptoBranch, 'receipt_render_duplicate_warning(') !== false
    && strpos($t6CryptoBranch, 'receipt_send_prior_preview(') !== false
    && strpos($t6CardBranch, 'receipt_render_duplicate_warning(') !== false
    && strpos($t6CardBranch, 'receipt_send_prior_preview(') !== false);
$t6CardPhotoGuardPos = strpos($t6CardBranch, 'if ($photo)');
$t6CardSendPhotoPos = strpos($t6CardBranch, "telegram('sendphoto'");
check('task6 card sendphoto guarded by if ($photo)', $t6CardPhotoGuardPos !== false && $t6CardSendPhotoPos !== false
    && $t6CardPhotoGuardPos < $t6CardSendPhotoPos && ($t6CardSendPhotoPos - $t6CardPhotoGuardPos) < 300);

// Task 6: askReceiptImage wording is photo-or-text in all four lang files.
$t6OldAskReceiptImage = [
    'fa' => '🖼 تصویر رسید خود را ارسال نمایید',
    'en' => '🖼 Send your receipt image',
    'ru' => '🖼 Отправьте изображение вашей квитанции',
    'zh' => '🖼 请发送您的收据图片',
];
foreach (['fa', 'en', 'ru', 'zh'] as $langCode) {
    $langArr6 = require __DIR__ . '/../lang/' . $langCode . '.php';
    $ask6 = is_array($langArr6) ? ($langArr6['users']['Balance']['askReceiptImage'] ?? null) : null;
    check('lang ' . $langCode . ' askReceiptImage differs from old photo-only string', is_string($ask6) && trim($ask6) !== '' && $ask6 !== $t6OldAskReceiptImage[$langCode]);
    if ($langCode === 'en') {
        check('lang en askReceiptImage contains or text', is_string($ask6) && strpos($ask6, 'or text') !== false);
    }
    if ($langCode === 'fa') {
        check('lang fa askReceiptImage contains text wording token', is_string($ask6) && strpos($ask6, 'متن') !== false);
    }
}

// Task 7: vpnbot intake (both copies), reject escaping, text.json receipt strings.
$vpnIndexPaths7 = [
    'vpnbot Default index' => __DIR__ . '/../vpnbot/Default/index.php',
    'vpnbot update index' => __DIR__ . '/../vpnbot/update/index.php',
];
$vpnIndexSources7 = [];
foreach ($vpnIndexPaths7 as $label7 => $path7) {
    $src7 = file_get_contents($path7);
    check($label7 . ' readable', is_string($src7) && $src7 !== '');
    $src7 = is_string($src7) ? $src7 : '';
    $vpnIndexSources7[$label7] = $src7;
    $start7 = strpos($src7, '} elseif ($user[\'step\'] == "getresidcart") {');
    $end7 = $start7 === false ? false : strpos($src7, '} elseif', $start7 + 1);
    $branch7 = ($start7 !== false && $end7 !== false) ? substr($src7, $start7, $end7 - $start7) : '';
    check($label7 . ' getresidcart branch extractable', $branch7 !== '');
    check($label7 . ' text guard with vpnbot ignored labels', strpos($branch7, 'receipt_text_guard_accepts(') !== false && strpos($branch7, 'receipt_vpnbot_ignored_labels(') !== false);
    check($label7 . ' owner+bottype scoped fetch', strpos($branch7, 'id_order=? AND id_user=? AND bottype=?') !== false);
    check($label7 . ' media group guard', strpos($branch7, 'media_group_id') !== false);
    check($label7 . ' atomic Unpaid->waiting claim', strpos($branch7, "payment_Status='waiting'") !== false && strpos($branch7, "payment_Status='Unpaid'") !== false && strpos($branch7, 'rowCount() !== 1') !== false);
    check($label7 . ' claim expiry comment', strpos($branch7, 'payment_expire') !== false);
    $guardPos7 = strpos($branch7, 'receipt_text_guard_accepts(');
    $claimPos7 = strpos($branch7, "payment_Status='waiting'");
    $capturePos7 = strpos($branch7, 'receipt_capture_and_flag(');
    $foreachPos7 = strpos($branch7, 'foreach ($admin_ids as $id_admin)');
    check($label7 . ' guard<claim<capture<notify order', $guardPos7 !== false && $claimPos7 !== false && $capturePos7 !== false && $foreachPos7 !== false && $guardPos7 < $claimPos7 && $claimPos7 < $capturePos7 && $capturePos7 < $foreachPos7);
    check($label7 . ' no raw caption/text description', strpos($branch7, 'توضیحات: $caption $text') === false && strpos($branch7, 'htmlspecialchars(') !== false);
    check($label7 . ' escaped caption/text/username', strpos($branch7, 'htmlspecialchars((string) $caption') !== false && strpos($branch7, 'htmlspecialchars(') !== false && strpos($branch7, '(string) $text') !== false && strpos($branch7, 'htmlspecialchars((string) $username') !== false);
    check($label7 . ' terminal status guard', strpos($branch7, "'paid', 'reject', 'rejected', 'expire'") !== false);
    check($label7 . ' capture owner scope and photo token', strpos($branch7, '\'bot_token\' => $ApiToken') !== false && strpos($branch7, '\'file_unique_id\' => $photoFileUniqueId') !== false && strpos($branch7, 'receipt_capture_and_flag($PaymentReport[\'id_order\'], $captureInput, $ApiToken)') !== false);
    check($label7 . ' warning render and prior preview', strpos($branch7, 'receipt_render_duplicate_warning(') !== false && strpos($branch7, 'receipt_send_prior_preview($id_admin, $priorRow, $ApiToken, $ApiToken)') !== false);
    check($label7 . ' receipt prompts with backuser', strpos($branch7, '$text_bot_var[\'receipt\'][\'prompt\']') !== false && strpos($branch7, '$text_bot_var[\'receipt\'][\'only_one_image\']') !== false && strpos($branch7, '$backuser') !== false);
}
check('vpnbot index copies identical', ($vpnIndexSources7['vpnbot Default index'] ?? '') !== '' && ($vpnIndexSources7['vpnbot Default index'] ?? '') === ($vpnIndexSources7['vpnbot update index'] ?? ''));
foreach ([
    'vpnbot Default admin' => __DIR__ . '/../vpnbot/Default/admin.php',
    'vpnbot update admin' => __DIR__ . '/../vpnbot/update/admin.php',
] as $label7 => $path7) {
    $src7 = file_get_contents($path7);
    check($label7 . ' readable', is_string($src7) && $src7 !== '');
    $src7 = is_string($src7) ? $src7 : '';
    $start7 = strpos($src7, '} elseif ($user[\'step\'] == "reject-dec") {');
    $end7 = $start7 === false ? false : strpos($src7, '} elseif', $start7 + 1);
    $branch7 = ($start7 !== false && $end7 !== false) ? substr($src7, $start7, $end7 - $start7) : '';
    check($label7 . ' reject-dec branch extractable', $branch7 !== '');
    check($label7 . ' reject text escaped', strpos($branch7, 'htmlspecialchars((string)$text') !== false && strpos($branch7, '✍️ $text') === false && strpos($branch7, '✍️ {$escText}') !== false && substr_count($branch7, '{$escText}') >= 2);
    check($label7 . ' dec_not_confirmed raw write preserved', strpos($branch7, 'update("Payment_report", "dec_not_confirmed", $text,') !== false);
}
$vpnTextSources7 = [];
foreach ([
    'vpnbot Default text.json' => __DIR__ . '/../vpnbot/Default/text.json',
    'vpnbot update text.json' => __DIR__ . '/../vpnbot/update/text.json',
] as $label7 => $path7) {
    $src7 = file_get_contents($path7);
    check($label7 . ' readable', is_string($src7) && $src7 !== '');
    $src7 = is_string($src7) ? $src7 : '';
    $vpnTextSources7[$label7] = $src7;
    $decoded7 = json_decode($src7, true);
    $prompt7 = is_array($decoded7) ? ($decoded7['receipt']['prompt'] ?? null) : null;
    $onlyOne7 = is_array($decoded7) ? ($decoded7['receipt']['only_one_image'] ?? null) : null;
    check($label7 . ' receipt prompt/only_one_image strings', is_string($prompt7) && trim($prompt7) !== '' && strpos($prompt7, 'متن') !== false && is_string($onlyOne7) && trim($onlyOne7) !== '' && strpos($onlyOne7, 'یک تصویر') !== false);
}
check('vpnbot text.json copies identical', ($vpnTextSources7['vpnbot Default text.json'] ?? '') !== '' && ($vpnTextSources7['vpnbot Default text.json'] ?? '') === ($vpnTextSources7['vpnbot update text.json'] ?? ''));

// Task 8: main Confirm gate + dup_override_ (confirm) branch order + lang + Step 3.0 signatures.
$adminSrc8 = file_get_contents(__DIR__ . '/../admin.php');
check('task8 admin readable', is_string($adminSrc8) && $adminSrc8 !== '');
$adminSrc8 = is_string($adminSrc8) ? $adminSrc8 : '';
$dupPos8 = strpos($adminSrc8, "preg_match('/^dup_override_(\\w+)\$/'");
$confirmPos8 = strpos($adminSrc8, "preg_match('/Confirm_pay_(\\w+)/'");
$creditPos8 = strpos($adminSrc8, "preg_match('/^dup_override_credit_(\\w+)\$/'");
check('task8 dup_override_ branch before Confirm_pay_', $dupPos8 !== false && $confirmPos8 !== false && $dupPos8 < $confirmPos8);
check('task9 dup_override_credit_ exists before generic dup_override_ before Confirm_pay_', $creditPos8 !== false && $dupPos8 !== false && $confirmPos8 !== false && $creditPos8 < $dupPos8 && $dupPos8 < $confirmPos8);
$dupBranch8 = ($dupPos8 !== false && $confirmPos8 !== false && $confirmPos8 > $dupPos8) ? substr($adminSrc8, $dupPos8, $confirmPos8 - $dupPos8) : '';
check('task8 dup_override_ branch has no Confirm needle', $dupBranch8 !== '' && strpos($dupBranch8, "preg_match('/Confirm_pay_(\\w+)/'") === false);
check('task8 dup_override_ branch records override before DirectPayment true', strpos($dupBranch8, "receipt_record_override(\$order_id, (string)\$from_id, '', true)") !== false && strpos($dupBranch8, "DirectPayment(\$order_id, 'images.jpg', true)") !== false && strpos($dupBranch8, "receipt_record_override(\$order_id, (string)\$from_id, '', true)") < strpos($dupBranch8, "DirectPayment(\$order_id, 'images.jpg', true)"));
foreach (['fa', 'en', 'ru', 'zh'] as $langCode8) {
    $langArr8 = require __DIR__ . '/../lang/' . $langCode8 . '.php';
    $btn8 = is_array($langArr8) ? ($langArr8['Admin']['Payment']['duplicateOverrideBtn'] ?? null) : null;
    $alert8 = is_array($langArr8) ? ($langArr8['Admin']['Payment']['duplicateOverrideAlert'] ?? null) : null;
    check('lang ' . $langCode8 . ' duplicateOverrideBtn', is_string($btn8) && trim($btn8) !== '');
    check('lang ' . $langCode8 . ' duplicateOverrideAlert', is_string($alert8) && trim($alert8) !== '');
    $creditBtn8 = is_array($langArr8) ? ($langArr8['Admin']['Payment']['duplicateCreditBtn'] ?? null) : null;
    check('lang ' . $langCode8 . ' duplicateCreditBtn', is_string($creditBtn8) && trim($creditBtn8) !== '');
}
$fnSrc8 = file_get_contents(__DIR__ . '/../function.php');
check('task8 function readable', is_string($fnSrc8) && $fnSrc8 !== '');
$fnSrc8 = is_string($fnSrc8) ? $fnSrc8 : '';
check('task8 credit_topup allowDuplicateOverride signature', strpos($fnSrc8, 'function credit_topup(string $paymentId, bool $allowLimitOverride = false, bool $allowDuplicateOverride = false)') !== false);
check('task8 DirectPayment duplicateOverrideAuthorized signature', strpos($fnSrc8, "function DirectPayment(\$order_id, \$image = 'images.jpg', bool \$duplicateOverrideAuthorized = false)") !== false);
check('task8 DirectPayment forwards override to credit_topup', strpos($fnSrc8, "credit_topup(\$Payment_report['id_order'], false, \$duplicateOverrideAuthorized)") !== false);

// Task 10: croncard auto-confirm ordering (gate before claim before DirectPayment, lock release in finally).
$cronSrc10 = file_get_contents(__DIR__ . '/../cronbot/croncard.php');
check('task10 croncard readable', is_string($cronSrc10) && $cronSrc10 !== '');
$cronSrc10 = is_string($cronSrc10) ? $cronSrc10 : '';
$cronLockPos10 = strpos($cronSrc10, "receipt_lock_acquire('mirza_receipt_gate', 5)");
$cronGatePos10 = strpos($cronSrc10, "receipt_paid_gate(\$Payment_report['id_order'], false, '')");
$cronUpdatePos10 = strpos($cronSrc10, "SET payment_Status = 'paid', dec_not_confirmed");
$cronDirectPos10 = strpos($cronSrc10, "DirectPayment(\$Payment_report['id_order']");
$cronFinallyPos10 = $cronDirectPos10 === false ? false : strpos($cronSrc10, 'finally', $cronDirectPos10);
$cronReleasePos10 = strpos($cronSrc10, "receipt_lock_release('mirza_receipt_gate')");
check('task10 cron lock<gate<paid UPDATE<DirectPayment order', $cronLockPos10 !== false && $cronGatePos10 !== false && $cronUpdatePos10 !== false && $cronDirectPos10 !== false
    && $cronLockPos10 < $cronGatePos10 && $cronGatePos10 < $cronUpdatePos10 && $cronUpdatePos10 < $cronDirectPos10);
check('task10 cron paid UPDATE guarded IS NULL', $cronUpdatePos10 !== false && strpos(substr($cronSrc10, $cronUpdatePos10, 400), 'receipt_duplicate_of_order_id IS NULL') !== false);
check('task10 cron DirectPayment inside lock, release in finally', $cronDirectPos10 !== false && $cronFinallyPos10 !== false && $cronReleasePos10 !== false
    && $cronDirectPos10 < $cronFinallyPos10 && $cronFinallyPos10 < $cronReleasePos10
    && strpos($cronSrc10, 'if ($receiptGateLockHeld)') !== false);
$cronBlockedSlice10 = ($cronGatePos10 !== false && $cronUpdatePos10 !== false && $cronUpdatePos10 > $cronGatePos10) ? substr($cronSrc10, $cronGatePos10, $cronUpdatePos10 - $cronGatePos10) : '';
check('task10 cron blocked path logs and skips row', $cronBlockedSlice10 !== ''
    && strpos($cronBlockedSlice10, "'croncard'") !== false
    && strpos($cronBlockedSlice10, 'duplicate receipt skipped') !== false
    && strpos($cronBlockedSlice10, '$skipRow = true') !== false
    && strpos($cronSrc10, 'if ($skipRow)') !== false
    && strpos(substr($cronSrc10, strpos($cronSrc10, 'if ($skipRow)'), 80), 'continue;') !== false);

// Task 11: vpnbot admin dup_override_ in both copies.
foreach ([
    'vpnbot Default admin' => __DIR__ . '/../vpnbot/Default/admin.php',
    'vpnbot update admin' => __DIR__ . '/../vpnbot/update/admin.php',
] as $label11 => $path11) {
    $src11 = file_get_contents($path11);
    check($label11 . ' readable', is_string($src11) && $src11 !== '');
    $src11 = is_string($src11) ? $src11 : '';
    check($label11 . ' contains dup_override_', strpos($src11, 'dup_override_') !== false);
    $dupPos11 = strpos($src11, "preg_match('/^dup_override_(\\w+)\$/'");
    $confPos11 = strpos($src11, "preg_match('/Confirm_pay_(\\w+)/'");
    check($label11 . ' dup_override_ branch before Confirm_pay_', $dupPos11 !== false && $confPos11 !== false && $dupPos11 < $confPos11);
    $dupBranch11 = ($dupPos11 !== false && $confPos11 !== false && $confPos11 > $dupPos11) ? substr($src11, $dupPos11, $confPos11 - $dupPos11) : '';
    check($label11 . ' dup_override_ gate override true and record before credit', $dupBranch11 !== ''
        && strpos($dupBranch11, "receipt_paid_gate(\$order_id, true, \$ApiToken)") !== false
        && strpos($dupBranch11, "receipt_record_override(\$order_id, (string)\$from_id, \$ApiToken, true)") !== false
        && strpos($dupBranch11, "receipt_record_override(\$order_id, (string)\$from_id, \$ApiToken, true)") < strpos($dupBranch11, 'DirectPaymentbot($order_id)'));
}

// Task 12: API privacy projection + pending/showinfopay_ duplicate markers (static).
$apiSrc12 = file_get_contents(__DIR__ . '/../api/payment.php');
check('task12 api payment readable', is_string($apiSrc12) && $apiSrc12 !== '');
$apiSrc12 = is_string($apiSrc12) ? $apiSrc12 : '';
$payFn12Start = strpos($apiSrc12, 'function pay_payment');
$payFn12End = $payFn12Start === false ? false : strpos($apiSrc12, 'match ($action)', $payFn12Start);
$payFn12 = ($payFn12Start !== false && $payFn12End !== false && $payFn12End > $payFn12Start)
    ? substr($apiSrc12, $payFn12Start, $payFn12End - $payFn12Start) : '';
check('task12 pay_payment body extractable', $payFn12 !== '');
check('task12 pay_payment no select star', strpos($payFn12, 'select("Payment_report", "*"') === false && strpos($payFn12, 'SELECT * FROM Payment_report') === false);
check('task12 pay_payment safe column projection', preg_match('/SELECT\s+id_order\s*,\s*id_user\s*,\s*time\s*,\s*price\s*,\s*payment_Status\s*,\s*Payment_Method\s*,\s*purpose\s+FROM\s+Payment_report\s+WHERE\s+id_order\s*=\s*\?/i', $payFn12) === 1);
check('task12 pay_payment no receipt_ or dec_not_confirmed', strpos($payFn12, 'receipt_') === false && strpos($payFn12, 'dec_not_confirmed') === false);
check('task12 pay_payment prepared fetch assoc', strpos($payFn12, '$pdo->prepare') !== false && strpos($payFn12, 'fetch(PDO::FETCH_ASSOC)') !== false);
$adminSrc12 = file_get_contents(__DIR__ . '/../admin.php');
check('task12 admin readable', is_string($adminSrc12) && $adminSrc12 !== '');
$adminSrc12 = is_string($adminSrc12) ? $adminSrc12 : '';
$pendingStart12 = strpos($adminSrc12, "\$text == \$textbotlang['keyboard']['pendingReceipts']");
$pendingEnd12 = $pendingStart12 === false ? false : strpos($adminSrc12, 'elseif ($datain == "removeresid")', $pendingStart12);
$pendingSeg12 = ($pendingStart12 !== false && $pendingEnd12 !== false) ? substr($adminSrc12, $pendingStart12, $pendingEnd12 - $pendingStart12) : '';
check('task12 pending segment extractable', $pendingSeg12 !== '');
check('task12 pending flagged marker', strpos($pendingSeg12, 'receipt_row_is_flagged(') !== false && strpos($pendingSeg12, '⚠️ ') !== false);
check('task12 pending buttons preserved', strpos($pendingSeg12, 'Confirm_pay_') !== false && strpos($pendingSeg12, 'reject_pay_') !== false && strpos($pendingSeg12, 'showinfopay_') !== false);
$showStart12 = strpos($adminSrc12, "preg_match('/showinfopay_(\\w+)/'");
$showEnd12 = $showStart12 === false ? false : strpos($adminSrc12, "\$text == \$textbotlang['keyboard']['setInbound']", $showStart12);
$showSeg12 = ($showStart12 !== false && $showEnd12 !== false) ? substr($adminSrc12, $showStart12, $showEnd12 - $showStart12) : '';
check('task12 showinfopay segment extractable', $showSeg12 !== '');
check('task12 showinfopay flagged escaped metadata', strpos($showSeg12, 'receipt_row_is_flagged(') !== false
    && strpos($showSeg12, 'receipt_duplicate_match_type') !== false
    && strpos($showSeg12, 'receipt_duplicate_distance') !== false
    && strpos($showSeg12, 'receipt_duplicate_of_order_id') !== false
    && strpos($showSeg12, 'receipt_duplicate_detected_at') !== false
    && strpos($showSeg12, 'receipt_duplicate_override_by') !== false
    && strpos($showSeg12, 'receipt_duplicate_override_at') !== false
    && strpos($showSeg12, 'htmlspecialchars(') !== false
    && strpos($showSeg12, 'ENT_QUOTES') !== false
    && strpos($showSeg12, 'ENT_SUBSTITUTE') !== false);

// v1.12.2: duplicate warning must lead the admin intake message (not trail it).
$prependNeedle = '$textsendrasid = $duplicateWarning . "\n\n" . $textsendrasid;';
$appendNeedle = '$textsendrasid .= "\n" . $duplicateWarning;';
foreach (['crypto' => $t6CryptoBranch, 'card' => $t6CardBranch] as $labelW => $branchW) {
    $firstAssignW = strpos($branchW, '$textsendrasid = ');
    $prependPosW = strpos($branchW, $prependNeedle);
    $notifyPosW = strpos($branchW, 'foreach ($admin_ids as $notifyAdmin)');
    check('intake ' . $labelW . ' prepends duplicate warning at start', $prependPosW !== false
        && strpos($branchW, $appendNeedle) === false
        && $firstAssignW !== false && $prependPosW > $firstAssignW
        && $notifyPosW !== false && $prependPosW < $notifyPosW);
}
foreach ($vpnIndexPaths7 as $labelW => $pathW) {
    $srcW = $vpnIndexSources7[$labelW] ?? '';
    $startW = strpos($srcW, '} elseif ($user[\'step\'] == "getresidcart") {');
    $endW = $startW === false ? false : strpos($srcW, '} elseif', $startW + 1);
    $branchW = ($startW !== false && $endW !== false) ? substr($srcW, $startW, $endW - $startW) : '';
    $firstAssignW = strpos($branchW, '$textsendrasid = ');
    $prependPosW = strpos($branchW, $prependNeedle);
    $notifyPosW = strpos($branchW, 'foreach ($admin_ids as $id_admin)');
    check($labelW . ' prepends duplicate warning at start', $prependPosW !== false
        && strpos($branchW, $appendNeedle) === false
        && $firstAssignW !== false && $prependPosW > $firstAssignW
        && $notifyPosW !== false && $prependPosW < $notifyPosW);
}

check('text receipts keep OCR fields null', receipt_build_fingerprint(['type' => 'text', 'raw_text' => 'کد 123'])['receipt_ocr_hash'] === null);
check('warning shows OCR fuzzy distance', strpos(receipt_render_duplicate_warning(['order_id'=>'P1','id_user'=>'U2','status'=>'waiting','match_type'=>'ocr_fuzzy','distance'=>12,'detected_at'=>'T9'], 'A:%s|B:%s|C:%s|D:%s|E:%s|F:%s'), '|E:12|') !== false);

// --- P5: text receipts are presented as an image ---
$p5IndexSrc = file_get_contents(__DIR__ . '/../index.php');
$p5IndexSrc = is_string($p5IndexSrc) ? $p5IndexSrc : '';
$p5CryptoStart = strpos($p5IndexSrc, '} elseif ($user[\'step\'] == "getresidcurrency") {');
$p5CardStart = strpos($p5IndexSrc, '} elseif ($user[\'step\'] == "cart_to_cart_user") {');
$p5NextStart = strpos($p5IndexSrc, '} elseif ($datain == "Discount") {');
$p5Crypto = ($p5CryptoStart !== false && $p5CardStart !== false) ? substr($p5IndexSrc, $p5CryptoStart, $p5CardStart - $p5CryptoStart) : '';
$p5Card = ($p5CardStart !== false && $p5NextStart !== false) ? substr($p5IndexSrc, $p5CardStart, $p5NextStart - $p5CardStart) : '';
foreach (['crypto' => $p5Crypto, 'card' => $p5Card] as $p5Label => $p5Branch) {
    $p5PhotoPos = strpos($p5Branch, 'if ($photo)');
    $p5ImagePos = strpos($p5Branch, 'receipt_send_text_receipt_image(');
    check("P5 {$p5Label}: text image sent after the photo block", $p5Branch !== '' && $p5PhotoPos !== false && $p5ImagePos !== false && $p5PhotoPos < $p5ImagePos);
    check("P5 {$p5Label}: exactly one approval keyboard per admin", substr_count($p5Branch, '$Confirm_pay') >= 2 && strpos($p5Branch, "\$receiptImageSent ? null : \$Confirm_pay") !== false);
}
check(
    'P5 card: raw receipt text is persisted for the miniapp image',
    strpos($p5Card, 'update("Payment_report", "dec_not_confirmed", "$text $caption", "id_order", $PaymentReport[\'id_order\']);') !== false
);
foreach (['vpnbot/Default/index.php', 'vpnbot/update/index.php'] as $p5VpnPath) {
    $p5Vpn = file_get_contents(__DIR__ . '/../' . $p5VpnPath);
    check("P5 {$p5VpnPath}: text image send present", is_string($p5Vpn) && strpos($p5Vpn, 'receipt_send_text_receipt_image(') !== false);
}
$p5AdminSrc = file_get_contents(__DIR__ . '/../admin.php');
check('P5 bot info shows the masked OCR preview', is_string($p5AdminSrc) && strpos($p5AdminSrc, 'receipt_ocr_preview') !== false && strpos($p5AdminSrc, 'receipt_ocr_status') !== false);

echo $failures === 0 ? "PASS\n" : "FAILURES: $failures\n";
exit($failures === 0 ? 0 : 1);
