<?php
require_once __DIR__ . '/../lib/receipt_text_image.php';
if (is_file(__DIR__ . '/../vendor/autoload.php')) {
    require_once __DIR__ . '/../vendor/autoload.php';
}
$failures = 0;
function check(string $name, bool $ok): void { global $failures; if (!$ok) { $failures++; echo "[FAIL] $name\n"; } }

// --- run splitting and direction (pure) ---
$runs = receipt_text_runs('کاربر: 123456789 (ali)');
check('mixed line starts RTL', ($runs[0][0] ?? '') === 'rtl');
check('label run is shaped RTL', in_array(['rtl', 'کاربر:'], $runs, true));
check('digits and latin group stay one LTR run', in_array(['ltr', '123456789 (ali)'], $runs, true));
check('pure english line is LTR', receipt_text_runs('TX 99213 ref 88')[0][0] === 'ltr');
check('empty line has no runs', receipt_text_runs('   ') === []);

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

// --- render smoke (needs GD + font + ar-php) ---
$canRender = receipt_text_image_available();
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
    check('renderer rejects an empty body', receipt_render_text_image(['title' => '', 'meta' => [], 'body' => '   ', 'warning' => '']) === null);
} else {
    echo "[SKIP] render smoke: GD/font/ar-php unavailable\n";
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
    echo "[SKIP] send helper: GD/font/ar-php/curl unavailable\n";
}

// --- source pins ---
$src = file_get_contents(__DIR__ . '/../lib/receipt_text_image.php');
$src = is_string($src) ? $src : '';
check('renderer uses the bundled font', strpos($src, 'assets/fonts/Vazirmatn-Regular.ttf') !== false);
check('renderer never logs the receipt text', preg_match('/error_log\([^;]*\$text[^;]*\);/', $src) !== 1);
check('renderer unlinks temp files in finally', strpos($src, 'finally') !== false && strpos($src, 'unlink(') !== false);

echo $failures === 0 ? "PASS\n" : "$failures FAILED\n";
exit($failures === 0 ? 0 : 1);
