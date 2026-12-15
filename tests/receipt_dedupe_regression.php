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

echo $failures === 0 ? "PASS\n" : "FAILURES: $failures\n";
exit($failures === 0 ? 0 : 1);
