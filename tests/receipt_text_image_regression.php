<?php
require_once __DIR__ . '/../lib/receipt_text_image.php';
$failures = 0;
function check(string $name, bool $ok): void { global $failures; if (!$ok) { $failures++; echo "[FAIL] $name\n"; } }
function cp(int $codepoint): string { return mb_chr($codepoint, 'UTF-8'); }

// --- run splitting and direction (pure) ---
$runs = receipt_text_runs('کاربر: 123456789 (ali)');
check('mixed line starts RTL', ($runs[0][0] ?? '') === 'rtl');
check('label run is shaped RTL', in_array(['rtl', 'کاربر:'], $runs, true));
check('digits and latin group stay one LTR run', in_array(['ltr', '123456789 (ali)'], $runs, true));
check('pure english line is LTR', receipt_text_runs('TX 99213 ref 88')[0][0] === 'ltr');
check('empty line has no runs', receipt_text_runs('   ') === []);
check(
    'mixed line keeps logical run order',
    receipt_text_runs('مبلغ 250000 تومان') === [['rtl', 'مبلغ'], ['ltr', '250000'], ['rtl', 'تومان']]
);
check(
    'visual runs reverse nothing inside an LTR run',
    receipt_text_image_visual_runs([['ltr', 'TX 99213']]) === [['ltr', 'TX 99213']]
);

// --- shaping: the Persian letters ar-php could not shape ---
$peygiri = receipt_text_shape('پیگیری');
check('peh takes its initial form', strpos($peygiri, cp(0xFB58)) !== false);
check('gaf takes its medial form', strpos($peygiri, cp(0xFB95)) !== false);
check('farsi yeh takes its medial form', strpos($peygiri, cp(0xFBFF)) !== false);
check('reh takes its final form', strpos($peygiri, cp(0xFEAE)) !== false);
check('peygiri has no unshaped base letters', preg_match('/[\x{0620}-\x{064A}\x{066E}-\x{06D3}]/u', $peygiri) !== 1);

$gozaresh = receipt_text_shape('گزارش');
check('gaf takes its initial form', strpos($gozaresh, cp(0xFB94)) !== false);
check('zain takes its final form', strpos($gozaresh, cp(0xFEB0)) !== false);
check('sheen stays isolated after reh', strpos($gozaresh, cp(0xFEB5)) !== false);
check('gozaresh has no unshaped base letters', preg_match('/[\x{0620}-\x{064A}\x{066E}-\x{06D3}]/u', $gozaresh) !== 1);

$chek = receipt_text_shape('چک');
check('tcheh takes its initial form', strpos($chek, cp(0xFB7C)) !== false);
check('keheh takes its final form', strpos($chek, cp(0xFB8F)) !== false);
check('chek has no unshaped base letters', preg_match('/[\x{0620}-\x{064A}\x{066E}-\x{06D3}]/u', $chek) !== 1);

$zhale = receipt_text_shape('ژاله');
check('jeh stays isolated', strpos($zhale, cp(0xFB8A)) !== false);
check('lam takes its initial form', strpos($zhale, cp(0xFEDF)) !== false);
check('heh takes its final form', strpos($zhale, cp(0xFEEA)) !== false);
check('zhale has no unshaped base letters', preg_match('/[\x{0620}-\x{064A}\x{066E}-\x{06D3}]/u', $zhale) !== 1);

// --- shaping: lam-alef ligature ---
check('lam-alef is one ligature glyph', receipt_text_shape('لا') === cp(0xFEFB));
check('lam-alef after a joining letter is the final ligature', receipt_text_shape('بلا') === cp(0xFEFC) . cp(0xFE91));
check('lam-alef with madda uses its own ligature', receipt_text_shape('لآ') === cp(0xFEF5));

// --- shaping: ZWNJ breaks the join ---
$zwnj = "\u{200C}";
check('ZWNJ breaks a join (sheen initial)', strpos(receipt_text_shape('می' . $zwnj . 'شود'), cp(0xFEB7)) !== false);
check('ZWNJ leaves the preceding yeh final', strpos(receipt_text_shape('می' . $zwnj . 'شود'), cp(0xFBFD)) !== false);
check('without ZWNJ sheen is medial', strpos(receipt_text_shape('میشود'), cp(0xFEB8)) !== false);

// --- wrapping (pure) ---
$font = receipt_text_image_font_path();
if ($font !== null) {
    $wrapped = receipt_text_wrap(str_repeat('کلمه ', 120), $font, 22, 400);
    check('long text wraps', count($wrapped) > 1);
    check('wrapped lines fit the width', receipt_text_image_measure($wrapped[0], $font, 22) <= 400);
    check('newlines are preserved', count(receipt_text_wrap("line one\nline two", $font, 22, 1000)) === 2);
} else {
    echo "[SKIP] wrapping: font missing\n";
}

// --- bbox and direction (needs GD + font) ---
$canRender = receipt_text_image_available();
if ($canRender) {
    $shapedBbox = imagettfbbox(22, 0, (string) $font, receipt_text_shape('پیگیری'));
    check('shaped run has a positive bbox', is_array($shapedBbox) && abs($shapedBbox[2] - $shapedBbox[0]) > 0 && abs($shapedBbox[5] - $shapedBbox[1]) > 0);

    $inkBounds = static function (string $line): array {
        $image = imagecreatetruecolor(1000, 120);
        $white = imagecolorallocate($image, 0xFF, 0xFF, 0xFF);
        $black = imagecolorallocate($image, 0x00, 0x00, 0x00);
        imagefilledrectangle($image, 0, 0, 999, 119, $white);
        receipt_text_image_draw_line($image, $line, 80, 22, $black, receipt_text_image_font_path());
        $minX = 1000;
        $maxX = -1;
        for ($y = 0; $y < 120; $y++) {
            for ($x = 0; $x < 1000; $x++) {
                if ((imagecolorat($image, $x, $y) & 0xFF) < 128) {
                    $minX = min($minX, $x);
                    $maxX = max($maxX, $x);
                }
            }
        }
        imagedestroy($image);
        return [$minX, $maxX];
    };
    [$rtlMin, $rtlMax] = $inkBounds('سلام دنیا');
    check('RTL line is right-anchored', $rtlMax > 900 && $rtlMin > 600);
    [$ltrMin, $ltrMax] = $inkBounds('TX 99213 ref 88');
    check('LTR line is left-anchored', $ltrMin < 100 && $ltrMax < 400);
} else {
    echo "[SKIP] bbox/direction: GD or font unavailable\n";
}

// --- render smoke (needs GD + font) ---
if ($canRender) {
    $png = receipt_render_text_image([
        'title' => 'رسید متنی',
        'meta' => ['مبلغ' => '250,000 تومان', 'کاربر' => '123456789'],
        'body' => "واریز به حساب 1234567890 بانک ملی\nمبلغ واریزی 250000 تومان\nTX 99213 ref 88 approved",
        'warning' => '⚠️ رسید تکراری احتمالی',
    ]);
    check('renderer returns PNG bytes', is_string($png) && substr($png, 0, 8) === "\x89PNG\r\n\x1a\n");
    $info = is_string($png) ? getimagesizefromstring($png) : false;
    check('renderer canvas is bounded', is_array($info) && $info[0] === 1000 && $info[1] <= 4000);
    $decoded = is_string($png) ? imagecreatefromstring($png) : false;
    $ink = 0;
    if ($decoded !== false) {
        for ($y = 0; $y < imagesy($decoded); $y += 2) {
            for ($x = 0; $x < imagesx($decoded); $x += 2) {
                if ((imagecolorat($decoded, $x, $y) & 0xFF) < 200) {
                    $ink++;
                }
            }
        }
        imagedestroy($decoded);
    }
    check('renderer draws visible text', $ink > 100);
    check('renderer rejects an empty body', receipt_render_text_image(['title' => '', 'meta' => [], 'body' => '   ', 'warning' => '']) === null);
} else {
    echo "[SKIP] render smoke: GD/font unavailable\n";
}

// --- send helper: multipart photo, temp file removed (telegram stubbed) ---
$GLOBALS['p5TelegramCalls'] = [];
function telegram($method, $datas = [], $token = null, $allowEmojiFallback = true)
{
    $GLOBALS['p5TelegramCalls'][] = ['method' => $method, 'datas' => $datas];
    return ['ok' => true];
}
if ($canRender && class_exists('CURLFile')) {
    $sent = receipt_send_text_receipt_image('42', ['title' => 'رسید', 'meta' => [], 'body' => 'مبلغ 250000 تومان', 'warning' => ''], 'cap', '{"inline_keyboard":[]}');
    check('send helper calls sendphoto once', $sent === true && count($GLOBALS['p5TelegramCalls']) === 1 && $GLOBALS['p5TelegramCalls'][0]['method'] === 'sendphoto');
    $photo = $GLOBALS['p5TelegramCalls'][0]['datas']['photo'] ?? null;
    check('send helper uploads a CURLFile', $photo instanceof CURLFile);
    check('send helper removes the temp file', !($photo instanceof CURLFile) || !is_file($photo->getFilename()));
    check('send helper forwards the keyboard', ($GLOBALS['p5TelegramCalls'][0]['datas']['reply_markup'] ?? null) === '{"inline_keyboard":[]}');
    $GLOBALS['p5TelegramCalls'] = [];
    receipt_send_text_receipt_image('42', ['title' => 'رسید', 'meta' => [], 'body' => 'مبلغ 250000 تومان', 'warning' => '']);
    check('send helper omits a null keyboard', count($GLOBALS['p5TelegramCalls']) === 1 && !array_key_exists('reply_markup', $GLOBALS['p5TelegramCalls'][0]['datas']));
} else {
    echo "[SKIP] send helper: GD/font/curl unavailable\n";
}

// --- source pins ---
$src = file_get_contents(__DIR__ . '/../lib/receipt_text_image.php');
$src = is_string($src) ? $src : '';
check('renderer uses the bundled font', strpos($src, 'assets/fonts/Vazirmatn-Regular.ttf') !== false);
check('renderer is self-contained (no ar-php)', strpos($src, 'ArPHP') === false && strpos($src, 'ar-php') === false);
check('renderer carries its own joining table', strpos($src, 'receipt_text_arabic_forms') !== false && strpos($src, '0xFEFB') !== false);
check('renderer treats ZWNJ as a join break', strpos($src, '0x200C') !== false);
check('renderer never logs the receipt text', preg_match('/error_log\([^;]*\$text[^;]*\);/', $src) !== 1);
check('renderer unlinks temp files in finally', strpos($src, 'finally') !== false && strpos($src, 'unlink(') !== false);

echo $failures === 0 ? "PASS\n" : "$failures FAILED\n";
exit($failures === 0 ? 0 : 1);
