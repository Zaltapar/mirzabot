<?php
/**
 * Shared duplicate-receipt detection core (Task 2: config, normalization,
 * text guard, perceptual-hash adapter, null OCR adapter, row helpers).
 *
 * Standalone-includable: no load-time DB/Telegram/config side effects.
 * The Persian-digit helper is resolved at call time (function.php loads
 * before botapi.php in some contexts) with an identical internal fallback.
 */

/**
 * OCR runtime switch. Explicit constant/env wins, then the main setting row
 * visible in the current request, then one cache-disabled DB read (vpnbot
 * keeps its own botsaz JSON in $GLOBALS['setting'], so it falls through).
 * Defaults to false so a missing binary or setting can never enable OCR.
 */
function receipt_ocr_enabled(): bool
{
    $raw = null;
    if (defined('RECEIPT_OCR_ENABLED')) {
        $raw = constant('RECEIPT_OCR_ENABLED');
    } else {
        $env = getenv('RECEIPT_OCR_ENABLED');
        if ($env !== false) {
            $raw = $env;
        }
    }
    if (is_bool($raw)) {
        return $raw;
    }
    if (is_string($raw) || is_int($raw)) {
        $filtered = filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($filtered !== null) {
            return $filtered;
        }
    }

    $setting = $GLOBALS['setting'] ?? null;
    if (is_array($setting) && array_key_exists('ocr_enabled', $setting)) {
        return (string) $setting['ocr_enabled'] === '1';
    }

    static $dbValue = null;
    if ($dbValue === null && function_exists('select')) {
        try {
            $row = select('setting', 'ocr_enabled', null, null, 'select', ['cache' => false]);
            $dbValue = (string) (is_array($row) ? ($row['ocr_enabled'] ?? '0') : '0') === '1';
        } catch (Throwable $e) {
            $dbValue = false;
        }
    }
    return (bool) $dbValue;
}

/**
 * @return array{phash_max_distance:int,phash_max_distance_no_text:int,match_statuses:array,phash_algo:string,phash_version:string,preview_len:int,download_timeout:int,ocr_enabled:bool,ocr_binary:string,ocr_langs:array,ocr_timeout:int,ocr_min_similarity:int,ocr_candidate_limit:int,ocr_min_text_len:int}
 */
function receipt_dedupe_config(): array
{
    $intOverride = static function (string $name, int $default): int {
        $value = null;
        if (defined($name)) {
            $value = constant($name);
        } else {
            $env = getenv($name);
            if ($env !== false) {
                $value = $env;
            }
        }
        if ($value === null || !is_numeric($value)) {
            return $default;
        }
        return (int) $value;
    };
    $stringOverride = static function (string $name, string $default): string {
        $value = defined($name) ? constant($name) : getenv($name);
        return is_string($value) && trim($value) !== '' ? trim($value) : $default;
    };
    $listOverride = static function (string $name, array $default): array {
        $value = defined($name) ? constant($name) : getenv($name);
        if (!is_string($value) || trim($value) === '') {
            return $default;
        }
        $list = array_values(array_filter(array_map('trim', explode(',', $value)), static fn ($item) => $item !== ''));
        return $list === [] ? $default : $list;
    };

    $phashMaxDistance = $intOverride('RECEIPT_PHASH_MAX_DISTANCE', 4);
    $phashMaxDistance = max(0, min(64, $phashMaxDistance));
    // Layout-dominated screenshots can hash identically, so without canonical
    // text data a phash match must be much closer to count as a duplicate.
    $phashMaxDistanceNoText = $intOverride('RECEIPT_PHASH_MAX_DISTANCE_NO_TEXT', 2);
    $phashMaxDistanceNoText = max(0, min(64, $phashMaxDistanceNoText));
    $previewLen = max(0, $intOverride('RECEIPT_PREVIEW_LEN', 500));
    $downloadTimeout = max(1, $intOverride('RECEIPT_DOWNLOAD_TIMEOUT', 5));

    $ocrTimeout = max(1, min(60, $intOverride('RECEIPT_OCR_TIMEOUT', 15)));
    $ocrMinSimilarity = max(0, min(100, $intOverride('RECEIPT_OCR_MIN_SIMILARITY', 75)));
    $ocrCandidateLimit = max(1, min(200, $intOverride('RECEIPT_OCR_CANDIDATE_LIMIT', 50)));
    $ocrMinTextLen = max(1, min(1000, $intOverride('RECEIPT_OCR_MIN_TEXT_LEN', 20)));

    return [
        'phash_max_distance' => $phashMaxDistance,
        'phash_max_distance_no_text' => $phashMaxDistanceNoText,
        'match_statuses' => ['paid', 'waiting'],
        'phash_algo' => 'dhash64',
        'phash_version' => '1',
        'preview_len' => $previewLen,
        'download_timeout' => $downloadTimeout,
        'ocr_enabled' => receipt_ocr_enabled(),
        'ocr_binary' => $stringOverride('RECEIPT_OCR_BINARY', 'tesseract'),
        'ocr_langs' => $listOverride('RECEIPT_OCR_LANGS', ['fas', 'eng']),
        'ocr_timeout' => $ocrTimeout,
        'ocr_min_similarity' => $ocrMinSimilarity,
        'ocr_candidate_limit' => $ocrCandidateLimit,
        'ocr_min_text_len' => $ocrMinTextLen,
    ];
}

/**
 * Normalize receipt text for hashing/comparison. Null for null, empty, or
 * invalid UTF-8 input; otherwise CRLF/CR to LF, Persian and Arabic-Indic
 * digits to ASCII, lowercase, whitespace runs collapsed to one space, trim.
 */
function receipt_normalize_text(?string $text): ?string
{
    if ($text === null || !mb_check_encoding($text, 'UTF-8')) {
        return null;
    }

    $text = str_replace(["\r\n", "\r"], "\n", $text);

    if (function_exists('convertPersianNumbersToEnglish')) {
        $converted = convertPersianNumbersToEnglish($text);
        if (is_string($converted)) {
            $text = $converted;
        }
    } else {
        $text = str_replace(
            ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'],
            ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'],
            $text
        );
    }

    // Arabic-Indic digits (U+0660..U+0669), mirroring lib/amounts.php.
    $text = str_replace(
        ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'],
        ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'],
        $text
    );

    $text = mb_strtolower($text, 'UTF-8');

    $collapsed = preg_replace(
        '/(?:\s|\p{Z}|\x{2028}|\x{2029})+/u',
        ' ',
        $text
    );
    if (!is_string($collapsed)) {
        return null;
    }

    $text = trim($collapsed);
    if ($text === '') {
        return null;
    }

    return $text;
}

/**
 * @return array{normalized:?string,text_hash:?string,text_preview:?string}
 */
function receipt_text_fingerprint(string $rawText): array
{
    $normalized = receipt_normalize_text($rawText);
    if ($normalized === null) {
        return ['normalized' => null, 'text_hash' => null, 'text_preview' => null];
    }

    $previewLen = receipt_dedupe_config()['preview_len'];

    return [
        'normalized' => $normalized,
        'text_hash' => hash('sha256', $normalized),
        'text_preview' => mb_substr($normalized, 0, $previewLen, 'UTF-8'),
    ];
}

function receipt_normalize_label(string $label): string
{
    return receipt_normalize_text($label) ?? '';
}

/**
 * Phase 1 text-receipt guard: plain text only, non-empty, at most 4096
 * chars, not starting with '/', at least one ASCII digit after
 * normalization, and not equal (after label normalization) to any ignored
 * navigation/menu/back label or raw keyboard key.
 */
function receipt_text_guard_accepts(string $rawText, array $ignoredLabels, bool $isPlainText = true): bool
{
    if (!$isPlainText) {
        return false;
    }
    if (!mb_check_encoding($rawText, 'UTF-8')) {
        return false;
    }
    if (mb_strlen($rawText, 'UTF-8') > 4096) {
        return false;
    }

    $normalized = receipt_normalize_text($rawText);
    if ($normalized === null || $normalized === '') {
        return false;
    }
    if (str_starts_with($normalized, '/')) {
        return false;
    }
    if (!preg_match('/[0-9]/', $normalized)) {
        return false;
    }

    foreach ($ignoredLabels as $label) {
        if (!is_string($label)) {
            continue;
        }
        $normalizedLabel = receipt_normalize_label($label);
        if ($normalizedLabel !== '' && $normalizedLabel === $normalized) {
            return false;
        }
    }

    return true;
}

/**
 * Ignored labels for the main bot: raw keyboard keys (keyboard.php), resolved
 * $replacements values, keys found in $setting['keyboardmain'], and the back
 * button label — all read from globals only when set.
 */
function receipt_main_ignored_labels(): array
{
    $labels = [
        'text_usertest',
        'text_Purchased_services',
        'text_support',
        'text_help',
        'accountwallet',
        'text_sell',
        'text_Tariff_list',
        'text_affiliates',
        'text_wheel_luck',
        'text_extend',
        'text_agentpanel',
        'text_requestagent',
        'text_importsub',
    ];

    $replacements = $GLOBALS['replacements'] ?? null;
    if (is_array($replacements)) {
        foreach ($replacements as $value) {
            if (is_string($value)) {
                $labels[] = $value;
            }
        }
    }

    $setting = $GLOBALS['setting'] ?? null;
    if (is_array($setting) && isset($setting['keyboardmain']) && is_string($setting['keyboardmain'])) {
        $decoded = json_decode($setting['keyboardmain'], true);
        if (is_array($decoded)) {
            $walk = static function ($node) use (&$walk, &$labels, $replacements): void {
                if (!is_array($node)) {
                    return;
                }
                foreach ($node as $key => $value) {
                    if ($key === 'text' && is_string($value)) {
                        $labels[] = $value;
                        if (is_array($replacements) && isset($replacements[$value]) && is_string($replacements[$value])) {
                            $labels[] = $replacements[$value];
                        }
                    } elseif (is_array($value)) {
                        $walk($value);
                    }
                }
            };
            $walk($decoded);
        }
    }

    $textbotlang = $GLOBALS['textbotlang'] ?? null;
    if (is_array($textbotlang) && isset($textbotlang['users']['backbtn']) && is_string($textbotlang['users']['backbtn'])) {
        $labels[] = $textbotlang['users']['backbtn'];
    }

    return array_values(array_unique($labels));
}

/**
 * Ignored labels for vpnbot: text.json btn_keyboard values plus the hardcoded
 * back label.
 */
function receipt_vpnbot_ignored_labels(string $vpnbotDir): array
{
    $labels = ['🏠 بازگشت به منوی اصلی'];

    $path = rtrim($vpnbotDir, '/\\') . '/text.json';
    if (is_file($path)) {
        $contents = file_get_contents($path);
        if (is_string($contents) && $contents !== '') {
            $decoded = json_decode($contents, true);
            if (is_array($decoded) && isset($decoded['btn_keyboard']) && is_array($decoded['btn_keyboard'])) {
                foreach ($decoded['btn_keyboard'] as $value) {
                    if (is_string($value)) {
                        $labels[] = $value;
                    }
                }
            }
        }
    }

    return array_values(array_unique($labels));
}

function receipt_phash_is_valid(string $hash): bool
{
    return preg_match('/^[0-9a-f]{16}$/D', $hash) === 1;
}

/**
 * Hamming distance between two dHash64 lowercase-hex strings, via the
 * 64-bit binary form. Null unless both hashes are valid.
 */
function receipt_phash_hamming(string $a, string $b): ?int
{
    if (!receipt_phash_is_valid($a) || !receipt_phash_is_valid($b)) {
        return null;
    }

    $toBits = static function (string $hex): string {
        $bits = '';
        foreach (str_split($hex) as $char) {
            $bits .= sprintf('%04b', (int) hexdec($char));
        }
        return $bits;
    };

    $bitsA = $toBits($a);
    $bitsB = $toBits($b);
    $distance = 0;
    for ($i = 0; $i < 64; $i++) {
        if ($bitsA[$i] !== $bitsB[$i]) {
            $distance++;
        }
    }

    return $distance;
}

/**
 * Adapter around the installed jenssegers/imagehash 0.11.0 API:
 * ImageHash(DifferenceHash)->hash($bytes) decodes the bytes in memory via
 * Intervention Image and returns a Hash whose string form is hex.
 */
final class ReceiptPhashAdapter
{
    public function hashBytes(string $bytes): ?string
    {
        if ($bytes === '') {
            return null;
        }

        try {
            if (!class_exists(\Jenssegers\ImageHash\ImageHash::class)
                || !class_exists(\Jenssegers\ImageHash\Implementations\DifferenceHash::class)) {
                error_log('[receipt_dedupe] phash adapter unavailable');
                return null;
            }

            $hasher = new \Jenssegers\ImageHash\ImageHash(
                new \Jenssegers\ImageHash\Implementations\DifferenceHash()
            );
            $hex = strtolower((string) $hasher->hash($bytes));
            // toHex() drops leading zero nibbles without GMP; dHash64 is
            // stored as exactly 16 lowercase hex chars.
            $hex = str_pad($hex, 16, '0', STR_PAD_LEFT);

            return receipt_phash_is_valid($hex) ? $hex : null;
        } catch (\Throwable $e) {
            error_log('[receipt_dedupe] phash hashBytes failed: ' . get_class($e));
            return null;
        }
    }
}

function receipt_visual_hash_adapter(): ReceiptPhashAdapter
{
    return new ReceiptPhashAdapter();
}

interface ReceiptOcrAdapter
{
    public function isEnabled(): bool;

    public function hashBytes(string $bytes): ?string;

    /** @return array{text:string,hash:string,meta:array}|null */
    public function recognize(string $bytes): ?array;
}

/** Always-disabled OCR adapter: the default until OCR is configured. */
final class NullReceiptOcrAdapter implements ReceiptOcrAdapter
{
    public function isEnabled(): bool
    {
        return false;
    }

    public function hashBytes(string $bytes): ?string
    {
        return null;
    }

    public function recognize(string $bytes): ?array
    {
        return null;
    }
}

/**
 * Tesseract OCR adapter (F2). The availability probe shells out lazily, is
 * cached per request and must never throw: a missing binary or language pack
 * simply degrades to disabled. OCR text is never logged.
 */
final class TesseractReceiptOcrAdapter implements ReceiptOcrAdapter
{
    public function __construct(private string $binary = 'tesseract', private array $languages = ['fas', 'eng'], private int $timeout = 15)
    {
    }

    public function isEnabled(): bool
    {
        static $cache = [];
        $key = $this->binary . '|' . implode(',', $this->languages);
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }

        try {
            if (!class_exists(\thiagoalessio\TesseractOCR\TesseractOCR::class)) {
                return $cache[$key] = false;
            }

            $ocr = new \thiagoalessio\TesseractOCR\TesseractOCR();
            $available = $ocr->executable($this->binary)->availableLanguages();
            foreach ($this->languages as $language) {
                if (!in_array($language, $available, true)) {
                    return $cache[$key] = false;
                }
            }

            return $cache[$key] = true;
        } catch (\Throwable $e) {
            error_log('[receipt_dedupe] ocr stage=isEnabled failed: ' . get_class($e));
            return $cache[$key] = false;
        }
    }

    public function recognize(string $bytes): ?array
    {
        if ($bytes === '' || !$this->isEnabled()) {
            return null;
        }

        try {
            $image = receipt_ocr_prepare_image($bytes);
            if ($image === null) {
                return null;
            }

            $ocr = new \thiagoalessio\TesseractOCR\TesseractOCR();
            $raw = $ocr->executable($this->binary)
                ->imageData($image, strlen($image))
                ->lang(...$this->languages)
                ->psm(6)
                ->run($this->timeout);

            $text = receipt_ocr_limit_text((string) $raw);
            if (trim($text) === '') {
                return null;
            }

            $normalized = receipt_normalize_text($text);
            if ($normalized === null) {
                return null;
            }

            return [
                'text' => $text,
                'hash' => hash('sha256', $normalized),
                'meta' => receipt_ocr_canonicalize($text),
            ];
        } catch (\Throwable $e) {
            error_log('[receipt_dedupe] ocr stage=recognize failed: ' . get_class($e));
            return null;
        }
    }

    public function hashBytes(string $bytes): ?string
    {
        return $this->recognize($bytes)['hash'] ?? null;
    }
}

function receipt_ocr_adapter(): ReceiptOcrAdapter
{
    $override = $GLOBALS['receiptOcrAdapterOverride'] ?? null;
    if ($override instanceof ReceiptOcrAdapter) {
        return $override;
    }
    if (!receipt_ocr_enabled()) {
        return new NullReceiptOcrAdapter();
    }
    if (!class_exists(\thiagoalessio\TesseractOCR\TesseractOCR::class)) {
        return new NullReceiptOcrAdapter();
    }
    $config = receipt_dedupe_config();
    $adapter = new TesseractReceiptOcrAdapter((string) $config['ocr_binary'], $config['ocr_langs'], (int) $config['ocr_timeout']);
    return $adapter->isEnabled() ? $adapter : new NullReceiptOcrAdapter();
}

/**
 * Strip control bytes and invalid UTF-8, then cap the OCR output (F3).
 */
function receipt_ocr_limit_text(string $text, int $maxChars = 20000): string
{
    $maxChars = max(0, $maxChars);

    // Keep tab/newline/carriage return, drop the remaining ASCII controls.
    $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);

    if (!mb_check_encoding($text, 'UTF-8')) {
        $converted = @iconv('UTF-8', 'UTF-8//IGNORE', $text);
        if (!is_string($converted)) {
            $converted = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }
        $text = $converted;
    }

    return mb_substr($text, 0, $maxChars, 'UTF-8');
}

/**
 * Prepare receipt image bytes for OCR (F3): decode with GD, cap the longest
 * side at 2000 px, widen a too-narrow image when that stays under the cap,
 * convert to grayscale and re-encode as PNG. Without GD only JPEG/PNG bytes
 * are passed through unchanged. Null when the payload is not a usable image.
 */
function receipt_ocr_prepare_image(string $bytes): ?string
{
    if ($bytes === '') {
        return null;
    }

    // Check the header first: GD bitmap memory is outside PHP's memory_limit,
    // so a tiny file declaring a huge image must be refused before decoding.
    $info = @getimagesizefromstring($bytes);
    if (!is_array($info) || $info[0] < 1 || $info[1] < 1) {
        return null;
    }
    $width = (int) $info[0];
    $height = (int) $info[1];
    if ($width > 20000 || $height > 20000 || $width * $height > 20000000) {
        return null;
    }

    if (!function_exists('imagecreatefromstring')) {
        $type = $info[2] ?? null;
        // 10 MiB cap: without GD the bytes are passed through unchanged.
        return in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG], true) && strlen($bytes) <= 10485760 ? $bytes : null;
    }

    $image = @imagecreatefromstring($bytes);
    if ($image === false) {
        return null;
    }

    try {
        $width = imagesx($image);
        $height = imagesy($image);
        $maxDimension = max($width, $height);
        if ($maxDimension > 2000) {
            $scale = 2000 / $maxDimension;
            $width = max(1, (int) round($width * $scale));
            $height = max(1, (int) round($height * $scale));
        }
        if ($width < 800 && max($width * 2, $height * 2) <= 2000) {
            $width *= 2;
            $height *= 2;
        }

        if ($width !== imagesx($image) || $height !== imagesy($image)) {
            $resized = imagecreatetruecolor($width, $height);
            if ($resized === false) {
                return null;
            }
            imagecopyresampled($resized, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));
            imagedestroy($image);
            $image = $resized;
        }

        if (!imageistruecolor($image) && function_exists('imagepalettetotruecolor')) {
            imagepalettetotruecolor($image);
        }
        imagefilter($image, IMG_FILTER_GRAYSCALE);

        $bufferLevel = ob_get_level();
        ob_start();
        try {
            $encoded = imagepng($image);
            $png = ob_get_clean();
        } finally {
            while (ob_get_level() > $bufferLevel) {
                ob_end_clean();
            }
        }

        return ($encoded && is_string($png) && $png !== '') ? $png : null;
    } finally {
        imagedestroy($image);
    }
}

/**
 * Canonical receipt tokens (F3): amount, card last four, reference and date.
 * Runs on the normalized text, so digits are already ASCII.
 *
 * The amount fallback (largest number when no money keyword is near) is kept
 * for display, but only strong amounts - thousands-grouped or next to a money
 * keyword - may corroborate a duplicate; see receipt_ocr_canonicalize_detailed.
 *
 * @return array{amount:?int,card_last4:?string,ref:?string,date:?string}
 */
function receipt_ocr_canonicalize(string $text): array
{
    return receipt_ocr_canonicalize_detailed($text)['meta'];
}

/**
 * Whether a value is a bare Persian/Gregorian year artifact (13xx/14xx/20xx).
 * Four-digit only: 14,050,000 is a legitimate amount.
 */
function receipt_amount_is_year_like($value): bool
{
    if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
        return false;
    }
    return preg_match('/^(?:13|14|20)\d\d$/D', (string) (int) $value) === 1;
}

/**
 * Canonical tokens plus the amounts strong enough to corroborate a match
 * (money-keyword-adjacent or thousands-grouped, never a bare year).
 *
 * @return array{meta:array{amount:?int,card_last4:?string,ref:?string,date:?string},strong_amounts:array<int,true>}
 */
function receipt_ocr_canonicalize_detailed(string $text): array
{
    $meta = ['amount' => null, 'card_last4' => null, 'ref' => null, 'date' => null];
    $normalized = receipt_normalize_text($text);
    if ($normalized === null) {
        return ['meta' => $meta, 'strong_amounts' => []];
    }

    $distance = static function (array $a, array $b): int {
        if ($a['end'] < $b['start']) {
            return $b['start'] - $a['end'];
        }
        if ($b['end'] < $a['start']) {
            return $a['start'] - $b['end'];
        }
        return 0;
    };

    // preg offsets are bytes; the contract's proximity windows are characters.
    $charOffset = static function (string $text, int $byteOffset): int {
        return mb_strlen(substr($text, 0, $byteOffset), 'UTF-8');
    };

    // 16 digits, optionally separated by single spaces/dashes.
    $cards = [];
    if (preg_match_all('/(?<!\d)(\d(?:[ -]?\d){15})(?!\d)/', $normalized, $matches, PREG_OFFSET_CAPTURE)) {
        foreach ($matches[1] as [$raw, $offset]) {
            $cards[] = [
                'digits' => (string) preg_replace('/[ -]/', '', $raw),
                'start' => $charOffset($normalized, $offset),
                'end' => $charOffset($normalized, $offset + strlen($raw)),
            ];
        }
    }
    if ($cards !== []) {
        $chosen = $cards[0];
        if (count($cards) > 1 && preg_match_all('/کارت|card/u', $normalized, $keywords, PREG_OFFSET_CAPTURE)) {
            $best = PHP_INT_MAX;
            foreach ($cards as $card) {
                foreach ($keywords[0] as [$word, $offset]) {
                    $gap = $distance($card, ['start' => $charOffset($normalized, $offset), 'end' => $charOffset($normalized, $offset + strlen($word))]);
                    if ($gap <= 20 && $gap < $best) {
                        $best = $gap;
                        $chosen = $card;
                    }
                }
            }
        }
        $meta['card_last4'] = substr($chosen['digits'], -4);
    }

    // Persian (13xx/14xx) or Gregorian (20xx) dates, normalized to YYYY/MM/DD.
    $dates = [];
    if (preg_match_all('/(?<!\d)((?:1[34]\d\d|20\d\d)[\/.-](\d{1,2})[\/.-](\d{1,2}))(?!\d)/', $normalized, $matches, PREG_OFFSET_CAPTURE)) {
        foreach ($matches[1] as $index => [$raw, $offset]) {
            $dates[] = ['start' => $charOffset($normalized, $offset), 'end' => $charOffset($normalized, $offset + strlen($raw))];
            if ($meta['date'] === null) {
                $meta['date'] = sprintf('%s/%02d/%02d', substr($raw, 0, 4), (int) $matches[2][$index][0], (int) $matches[3][$index][0]);
            }
        }
    }

    // Reference number right after a tracking/reference keyword.
    $refs = [];
    if (preg_match_all('/(?<![a-z])(?:پیگیری|مرجع|tracking|reference|ref|شناسه)(?![a-z])/u', $normalized, $matches, PREG_OFFSET_CAPTURE)) {
        foreach ($matches[0] as [$word, $offset]) {
            $tailStart = $offset + strlen($word);
            $tailStartChar = $charOffset($normalized, $tailStart);
            $tail = mb_substr($normalized, $tailStartChar, 35, 'UTF-8');
            $windowTruncated = mb_strlen($normalized, 'UTF-8') > $tailStartChar + 35;
            if (preg_match('/(?<!\d)(\d{4,20})(?!\d)/', $tail, $refMatch, PREG_OFFSET_CAPTURE)
                && $charOffset($tail, $refMatch[1][1]) <= 15
                // A number cut by the window edge is not a reliable reference.
                && !($windowTruncated && $refMatch[1][1] + strlen($refMatch[1][0]) === strlen($tail))) {
                $start = $tailStart + $refMatch[1][1];
                $refs[] = [
                    'start' => $charOffset($normalized, $start),
                    'end' => $charOffset($normalized, $start + strlen($refMatch[1][0])),
                ];
                if ($meta['ref'] === null) {
                    $meta['ref'] = $refMatch[1][0];
                }
            }
        }
    }

    // Amount: a 3+ digit number next to a money keyword, else the largest one
    // that is not part of the card/date/reference spans found above.
    $keywords = [];
    if (preg_match_all('/(?<![a-z])(?:مبلغ|واریز|پرداخت|تومان|ریال|amount|deposit)(?![a-z])/u', $normalized, $matches, PREG_OFFSET_CAPTURE)) {
        foreach ($matches[0] as [$word, $offset]) {
            $keywords[] = ['start' => $charOffset($normalized, $offset), 'end' => $charOffset($normalized, $offset + strlen($word))];
        }
    }

    $excluded = array_merge($cards, $dates, $refs);
    $amounts = [];
    // Digits are ASCII after normalization; receipts group thousands with
    // , ٬ ، or . (dates are excluded above, so a dotted date cannot match).
    if (preg_match_all('/(?<!\d)(\d{1,3}(?:[,٬،.]\d{3})+|\d{3,})(?!\d)/u', $normalized, $matches, PREG_OFFSET_CAPTURE)) {
        foreach ($matches[1] as [$raw, $offset]) {
            $end = $offset + strlen($raw);
            $startChar = $charOffset($normalized, $offset);
            $endChar = $charOffset($normalized, $end);
            foreach ($excluded as $span) {
                if ($startChar < $span['end'] && $endChar > $span['start']) {
                    continue 2;
                }
            }
            $value = (int) preg_replace('/[,٬،.]/', '', $raw);
            if ($value <= 0) {
                // A bare 000 fragment next to a keyword is not an amount.
                continue;
            }
            if (receipt_amount_is_year_like($value)) {
                // A bare year is a layout artifact, never a transfer amount.
                continue;
            }
            $amounts[] = [
                'value' => $value,
                'start' => $startChar,
                'end' => $endChar,
                'grouped' => preg_match('/[,٬،.]/', $raw) === 1,
            ];
        }
    }

    $strongAmounts = [];
    foreach ($amounts as $amount) {
        $nearKeyword = false;
        foreach ($keywords as $keyword) {
            if ($distance($amount, $keyword) <= 15) {
                $nearKeyword = true;
                break;
            }
        }
        if ($amount['grouped'] || $nearKeyword) {
            $strongAmounts[$amount['value']] = true;
        }
    }

    $best = null;
    $bestGap = PHP_INT_MAX;
    foreach ($amounts as $amount) {
        foreach ($keywords as $keyword) {
            $gap = $distance($amount, $keyword);
            if ($gap <= 15 && $gap < $bestGap) {
                $bestGap = $gap;
                $best = $amount['value'];
            }
        }
    }
    if ($best === null && $amounts !== []) {
        $best = max(array_column($amounts, 'value'));
    }
    if ($best !== null && $best <= 1000000000000000) {
        $meta['amount'] = $best;
    }

    return ['meta' => $meta, 'strong_amounts' => $strongAmounts];
}

/**
 * Mask every 16-digit card-like sequence as ************ + last four (F3).
 * Deterministic and idempotent.
 */
function receipt_mask_card_numbers(string $text): string
{
    $masked = preg_replace_callback(
        '/(?<!\d)(\d(?:[ -]?\d){15})(?!\d)/',
        static function (array $match): string {
            $digits = (string) preg_replace('/[ -]/', '', $match[1]);
            return '************' . substr($digits, -4);
        },
        $text
    );

    return is_string($masked) ? $masked : $text;
}

/**
 * Safe OCR preview (F3): normalized, card-masked, at most 500 characters.
 */
function receipt_ocr_preview(string $text): string
{
    $normalized = receipt_normalize_text($text) ?? '';
    return mb_substr(receipt_mask_card_numbers($normalized), 0, 500, 'UTF-8');
}

/**
 * Canonical OCR meta tokens (F4): amount, card, reference and date.
 *
 * @return array<int,string>
 */
function receipt_ocr_meta_tokens(array $meta): array
{
    $tokens = [];
    foreach (['amount' => 'amount', 'card_last4' => 'card', 'ref' => 'ref', 'date' => 'date'] as $key => $prefix) {
        $value = $meta[$key] ?? null;
        if (!is_scalar($value)) {
            continue;
        }
        $text = trim((string) $value);
        if ($text === '') {
            continue;
        }
        $tokens[] = $prefix . ':' . $text;
    }
    return $tokens;
}

/**
 * Decode persisted OCR meta JSON (F4): a validated array, else [].
 *
 * @return array
 */
function receipt_ocr_meta_decode($raw): array
{
    if (is_array($raw)) {
        return $raw;
    }
    if (!is_string($raw) || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

/**
 * OCR text similarity (F4): 0..100 UTF-8 trigram Jaccard on normalized text.
 */
function receipt_ocr_similarity(string $a, string $b): int
{
    $normalizedA = receipt_normalize_text($a);
    $normalizedB = receipt_normalize_text($b);
    if ($normalizedA === null || $normalizedB === null) {
        return 0;
    }
    if ($normalizedA === $normalizedB) {
        return 100;
    }

    $normalizedA = mb_substr($normalizedA, 0, 4000, 'UTF-8');
    $normalizedB = mb_substr($normalizedB, 0, 4000, 'UTF-8');

    $trigrams = static function (string $text): array {
        $length = mb_strlen($text, 'UTF-8');
        if ($length < 3) {
            return [$text => true];
        }
        $set = [];
        for ($i = 0; $i <= $length - 3; $i++) {
            $set[mb_substr($text, $i, 3, 'UTF-8')] = true;
        }
        return $set;
    };

    $setA = $trigrams($normalizedA);
    $setB = $trigrams($normalizedB);
    $union = count($setA + $setB);
    if ($union === 0) {
        return 0;
    }
    $intersection = count(array_intersect_key($setA, $setB));
    return (int) round(100 * $intersection / $union);
}

/**
 * Required similarity for a fuzzy OCR pair (F4): the base threshold, except
 * card-only and token-less pairs need at least 90 (one card can pay
 * unrelated orders).
 *
 * @param array<int,string> $sharedTokens
 */
function receipt_ocr_match_required_similarity(array $sharedTokens, int $minSimilarity): int
{
    $minSimilarity = max(0, min(100, $minSimilarity));
    if ($sharedTokens === []) {
        return max($minSimilarity, 90);
    }
    foreach ($sharedTokens as $token) {
        if (strpos((string) $token, 'card:') !== 0) {
            return $minSimilarity;
        }
    }
    return max($minSimilarity, 90);
}

/**
 * Fuzzy OCR candidate gate (F4): no shared token between two tokened sides
 * rejects; otherwise the pair must clear the required similarity.
 */
function receipt_ocr_match_candidate(string $incomingText, array $incomingMeta, string $candidateText, array $candidateMeta, int $minSimilarity): bool
{
    $incomingTokens = receipt_ocr_meta_tokens($incomingMeta);
    $candidateTokens = receipt_ocr_meta_tokens($candidateMeta);
    $shared = array_values(array_intersect($incomingTokens, $candidateTokens));
    if ($incomingTokens !== [] && $candidateTokens !== [] && $shared === []) {
        return false;
    }
    $required = receipt_ocr_match_required_similarity($shared, $minSimilarity);
    return receipt_ocr_similarity($incomingText, $candidateText) >= $required;
}

/**
 * Corroborate a perceptual-hash candidate (phash-only tier). Bank-app
 * screenshots that share a layout can hash within a couple of bits of each
 * other even when the amounts, cards and text differ, so a close phash alone
 * is never enough without canonical receipt data.
 *
 * Canonical fields (amount, card_last4, ref, date) are read from the stored
 * OCR meta, or re-derived from stored OCR text when the meta lacks them.
 * - Both sides have canonical data: every field present on both sides must
 *   be equal and at least one non-date field must be shared (a matching date
 *   alone is too weak); any disagreement rejects.
 * - Either side lacks canonical data: reject. The caller keeps such a close
 *   phash as a weak signal only; a layout-only match must never flag.
 * - A shared amount counts only when both sides validate it against their
 *   text (money-keyword-adjacent or thousands-grouped, never a bare year).
 *
 * @return array{ok:bool,reason:string} reason is one of ok, no_data,
 *   disagreement, no_shared_field
 */
function receipt_phash_corroboration_verdict(array $incoming, array $candidate): array
{
    $canonicalKeys = ['amount', 'card_last4', 'ref', 'date'];

    $canonicalFor = static function (array $row) use ($canonicalKeys): array {
        $meta = receipt_ocr_meta_decode($row['receipt_ocr_meta'] ?? null);
        $text = isset($row['receipt_ocr_text']) && is_string($row['receipt_ocr_text']) ? $row['receipt_ocr_text'] : null;
        $fromText = [];
        $strongAmounts = [];
        if ($text !== null && trim($text) !== '') {
            $detailed = receipt_ocr_canonicalize_detailed($text);
            $fromText = $detailed['meta'];
            $strongAmounts = $detailed['strong_amounts'];
            foreach ($canonicalKeys as $key) {
                if ((!isset($meta[$key]) || $meta[$key] === null || $meta[$key] === '')
                    && isset($fromText[$key]) && $fromText[$key] !== null && $fromText[$key] !== '') {
                    $meta[$key] = $fromText[$key];
                }
            }
        }
        // Amount alternatives: the stored value keeps its role for
        // disagreement, while text-validated values can corroborate. A noisy
        // text amount must not veto a matching stored amount.
        $amounts = [];
        $storedAmount = $meta['amount'] ?? null;
        if (is_scalar($storedAmount) && $storedAmount !== '' && (int) $storedAmount > 0) {
            $amounts[(int) $storedAmount] = true;
        }
        foreach ($strongAmounts as $value => $_) {
            $amounts[(int) $value] = true;
        }
        return [
            'fields' => array_intersect_key($meta, array_flip($canonicalKeys)),
            'amounts' => array_keys($amounts),
            'strong_amounts' => $strongAmounts,
        ];
    };

    $hasValue = static fn ($value): bool => $value !== null && $value !== '';
    $incomingCanonical = $canonicalFor($incoming);
    $candidateCanonical = $canonicalFor($candidate);
    $incomingMeta = $incomingCanonical['fields'];
    $candidateMeta = $candidateCanonical['fields'];
    $incomingHas = array_filter($incomingMeta, $hasValue) !== [];
    $candidateHas = array_filter($candidateMeta, $hasValue) !== [];

    if (!$incomingHas || !$candidateHas) {
        // No canonical data to corroborate with on one side: a phash match is
        // only a weak signal. Layout-dominated screenshots can be a couple of
        // bits apart regardless of their content, so never flag here.
        return ['ok' => false, 'reason' => 'no_data'];
    }

    $shared = 0;
    foreach ($canonicalKeys as $key) {
        if ($key === 'amount') {
            $aAmounts = $incomingCanonical['amounts'];
            $bAmounts = $candidateCanonical['amounts'];
            if ($aAmounts === [] || $bAmounts === []) {
                continue;
            }
            $common = array_intersect($aAmounts, $bAmounts);
            if ($common === []) {
                return ['ok' => false, 'reason' => 'disagreement'];
            }
            // An amount corroborates only when both sides validate it: a
            // coinciding bare year or layout fragment proves nothing.
            $strongCommon = array_intersect(
                $common,
                array_keys($incomingCanonical['strong_amounts']),
                array_keys($candidateCanonical['strong_amounts'])
            );
            if ($strongCommon !== []) {
                $shared++;
            }
            continue;
        }
        $a = $incomingMeta[$key] ?? null;
        $b = $candidateMeta[$key] ?? null;
        if (!$hasValue($a) || !$hasValue($b)) {
            continue;
        }
        if ((string) $a !== (string) $b) {
            return ['ok' => false, 'reason' => 'disagreement'];
        }
        // A shared date alone is not corroboration: many unrelated receipts
        // are dated the same day.
        if ($key !== 'date') {
            $shared++;
        }
    }

    return $shared > 0
        ? ['ok' => true, 'reason' => 'ok']
        : ['ok' => false, 'reason' => 'no_shared_field'];
}

/**
 * Boolean form of receipt_phash_corroboration_verdict(). $distance and
 * $config are retained for API compatibility: a phash distance alone never
 * corroborates a match.
 */
function receipt_phash_corroborated(array $incoming, array $candidate, int $distance, ?array $config = null): bool
{
    return receipt_phash_corroboration_verdict($incoming, $candidate)['ok'];
}

function receipt_row_has_fingerprint(array $row): bool
{
    foreach (['receipt_file_unique_id', 'receipt_file_id', 'receipt_sha256', 'receipt_phash', 'receipt_text_hash', 'receipt_ocr_hash'] as $key) {
        if (isset($row[$key]) && is_scalar($row[$key]) && trim((string) $row[$key]) !== '') {
            return true;
        }
    }

    return false;
}

function receipt_row_is_flagged(array $row): bool
{
    return isset($row['receipt_duplicate_of_order_id'])
        && is_scalar($row['receipt_duplicate_of_order_id'])
        && trim((string) $row['receipt_duplicate_of_order_id']) !== '';
}

/*
 * Task 3: fingerprint build/download, persist, lookup, flag.
 * All functions fail open: they catch Throwable, log order id / stage /
 * short class name only (never raw image or text), and never throw.
 */

/**
 * Bounded Telegram photo download: POST getFile for the file_path, then
 * fetch the file bytes with a stream-context timeout. Bytes pass through
 * a short-lived temp file deleted in finally; nothing is retained.
 * $maxBytes caps the stored bytes (0 = no cap) and oversized files are
 * rejected before they are read back.
 * The file_path, file id and bot token are never logged.
 */
function receipt_download_photo_bytes(string $fileId, string $botToken, int $timeoutSeconds = 5, int $maxBytes = 0): ?string
{
    $fileId = trim($fileId);
    $botToken = trim($botToken);
    $timeout = max(1, $timeoutSeconds);

    if ($fileId === '' || $botToken === '') {
        error_log('[receipt_dedupe] download stage=getFile failed: empty file_id or token');
        return null;
    }

    $ch = null;
    $tempPath = null;
    $inputStream = null;
    $outputStream = null;

    try {
        $ch = curl_init('https://api.telegram.org/bot' . $botToken . '/getFile');
        if ($ch === false) {
            error_log('[receipt_dedupe] download stage=getFile failed: curl init');
            return null;
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query(['file_id' => $fileId]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_TIMEOUT => $timeout,
        ]);

        $raw = curl_exec($ch);
        if (!is_string($raw) || $raw === '') {
            error_log('[receipt_dedupe] download stage=getFile failed: empty response');
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || empty($decoded['ok'])
            || !isset($decoded['result']['file_path']) || !is_string($decoded['result']['file_path'])
            || $decoded['result']['file_path'] === '') {
            error_log('[receipt_dedupe] download stage=getFile failed: bad response');
            return null;
        }

        $fileUrl = 'https://api.telegram.org/file/bot' . $botToken . '/' . $decoded['result']['file_path'];
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => $timeout,
                'ignore_errors' => false,
                'follow_location' => 0,
            ],
        ]);

        $tempPath = @tempnam(sys_get_temp_dir(), 'mirza_receipt_');
        if (is_string($tempPath) && $tempPath !== '') {
            $inputStream = @fopen($fileUrl, 'rb', false, $context);
            if (!is_resource($inputStream)) {
                error_log('[receipt_dedupe] download stage=fetch failed: cannot open file stream');
                return null;
            }
            $outputStream = @fopen($tempPath, 'wb');
            if (!is_resource($outputStream)) {
                error_log('[receipt_dedupe] download stage=fetch failed: cannot open temp file');
                return null;
            }
            $copied = stream_copy_to_stream($inputStream, $outputStream);
            if ($copied === false || $copied === 0) {
                error_log('[receipt_dedupe] download stage=fetch failed: stream copy failed');
                return null;
            }
            fclose($outputStream);
            $outputStream = null;
            fclose($inputStream);
            $inputStream = null;

            if ($maxBytes > 0 && (int) filesize($tempPath) > $maxBytes) {
                error_log('[receipt_dedupe] download failed: file exceeds the size limit');
                return null;
            }

            $bytes = @file_get_contents($tempPath);
            if (!is_string($bytes) || $bytes === '') {
                error_log('[receipt_dedupe] download stage=fetch failed: empty file bytes');
                return null;
            }
            return $bytes;
        }

        $bytes = @file_get_contents($fileUrl, false, $context);
        if (!is_string($bytes) || $bytes === '') {
            error_log('[receipt_dedupe] download stage=fetch failed: empty file bytes');
            return null;
        }
        if ($maxBytes > 0 && strlen($bytes) > $maxBytes) {
            error_log('[receipt_dedupe] download failed: file exceeds the size limit');
            return null;
        }
        return $bytes;
    } catch (\Throwable $e) {
        error_log('[receipt_dedupe] download stage=getFile failed: ' . get_class($e));
        return null;
    } finally {
        if (is_resource($outputStream)) {
            fclose($outputStream);
        }
        if (is_resource($inputStream)) {
            fclose($inputStream);
        }
        if ($ch instanceof \CurlHandle) {
            curl_close($ch);
        }
        if (is_string($tempPath) && $tempPath !== '' && is_file($tempPath)) {
            @unlink($tempPath);
        }
    }
}

/**
 * Build the receipt_* fingerprint column map from handler input.
 * Input keys (optional): type ('photo'|'text'), file_id,
 * file_unique_id, photo_bytes, raw_text, bot_token.
 * Status: 'ok' = text_hash (text) or sha256+phash (photo);
 * 'partial' = any exact key captured but not ok; else 'failed'.
 */
function receipt_build_fingerprint(array $input): array
{
    $config = receipt_dedupe_config();
    $fp = [
        'receipt_type' => null,
        'receipt_fp_status' => 'failed',
        'receipt_file_unique_id' => null,
        'receipt_file_id' => null,
        'receipt_sha256' => null,
        'receipt_phash' => null,
        'receipt_phash_algo' => null,
        'receipt_phash_version' => null,
        'receipt_text_hash' => null,
        'receipt_text_preview' => null,
        'receipt_ocr_hash' => null,
        'receipt_ocr_text' => null,
        'receipt_ocr_preview' => null,
        'receipt_ocr_meta' => null,
        'receipt_ocr_status' => null,
    ];

    try {
        $asNullableString = static function ($value): ?string {
            if (!is_string($value) && !is_numeric($value)) {
                return null;
            }
            $text = trim((string) $value);
            return $text === '' ? null : $text;
        };

        $type = isset($input['type']) && is_string($input['type']) ? strtolower(trim($input['type'])) : '';
        if ($type !== 'photo' && $type !== 'text') {
            if (isset($input['raw_text']) && is_string($input['raw_text']) && trim($input['raw_text']) !== '') {
                $type = 'text';
            } elseif (isset($input['photo_bytes']) || isset($input['file_id']) || isset($input['file_unique_id'])) {
                $type = 'photo';
            }
        }

        $fp['receipt_type'] = ($type === 'photo' || $type === 'text') ? $type : null;
        $fp['receipt_file_unique_id'] = $asNullableString($input['file_unique_id'] ?? null);
        $fp['receipt_file_id'] = $asNullableString($input['file_id'] ?? null);

        if ($type === 'text') {
            $rawText = isset($input['raw_text']) && is_string($input['raw_text']) ? $input['raw_text'] : '';
            $textFp = receipt_text_fingerprint($rawText);
            $fp['receipt_text_hash'] = $textFp['text_hash'];
            $fp['receipt_text_preview'] = $textFp['text_preview'];
        } elseif ($type === 'photo') {
            $bytes = null;
            if (isset($input['photo_bytes']) && is_string($input['photo_bytes']) && $input['photo_bytes'] !== '') {
                $bytes = $input['photo_bytes'];
            } elseif ($fp['receipt_file_id'] !== null
                && isset($input['bot_token']) && is_string($input['bot_token']) && trim($input['bot_token']) !== '') {
                $bytes = receipt_download_photo_bytes(
                    $fp['receipt_file_id'],
                    trim($input['bot_token']),
                    (int) $config['download_timeout']
                );
            }

            if (is_string($bytes) && $bytes !== '') {
                $fp['receipt_sha256'] = hash('sha256', $bytes);
                $phash = receipt_visual_hash_adapter()->hashBytes($bytes);
                if (is_string($phash) && receipt_phash_is_valid($phash)) {
                    $fp['receipt_phash'] = $phash;
                    $fp['receipt_phash_algo'] = $config['phash_algo'];
                    $fp['receipt_phash_version'] = $config['phash_version'];
                }
                $ocr = receipt_ocr_adapter();
                if ($ocr->isEnabled()) {
                    $ocrResult = $ocr->recognize($bytes);
                    if (is_array($ocrResult) && isset($ocrResult['text'], $ocrResult['hash'])) {
                        $fp['receipt_ocr_text'] = receipt_ocr_limit_text((string) $ocrResult['text']);
                        $fp['receipt_ocr_hash'] = (string) $ocrResult['hash'];
                        $fp['receipt_ocr_preview'] = receipt_ocr_preview($fp['receipt_ocr_text']);
                        $fp['receipt_ocr_meta'] = json_encode($ocrResult['meta'] ?? [], JSON_UNESCAPED_UNICODE);
                        $fp['receipt_ocr_status'] = array_filter($ocrResult['meta'] ?? [], static fn ($value) => $value !== null && $value !== '') === [] ? 'partial' : 'ok';
                    } else {
                        $fp['receipt_ocr_status'] = 'failed';
                    }
                } elseif (receipt_ocr_enabled()) {
                    $fp['receipt_ocr_status'] = 'unavailable';
                }
            }
        }

        $isOk = ($type === 'text' && $fp['receipt_text_hash'] !== null)
            || ($type === 'photo' && $fp['receipt_sha256'] !== null && $fp['receipt_phash'] !== null);
        $hasAny = $fp['receipt_file_unique_id'] !== null || $fp['receipt_file_id'] !== null
            || $fp['receipt_sha256'] !== null || $fp['receipt_text_hash'] !== null || $fp['receipt_phash'] !== null;
        $fp['receipt_fp_status'] = $isOk ? 'ok' : ($hasAny ? 'partial' : 'failed');
        return $fp;
    } catch (\Throwable $e) {
        error_log('[receipt_dedupe] build stage=build failed: ' . get_class($e));
        $hasAny = $fp['receipt_file_unique_id'] !== null || $fp['receipt_file_id'] !== null
            || $fp['receipt_sha256'] !== null || $fp['receipt_text_hash'] !== null || $fp['receipt_phash'] !== null;
        $fp['receipt_fp_status'] = $hasAny ? 'partial' : 'failed';
        $fp['receipt_ocr_hash'] = null;
        return $fp;
    }
}

/**
 * Persist the fingerprint columns on the Payment_report row.
 * rowCount 0 (no row / unchanged values) still counts as success.
 */
function receipt_persist_fingerprint(string $orderId, array $fingerprint): bool
{
    global $pdo;

    if (trim($orderId) === '') {
        error_log('[receipt_dedupe] persist stage=persist order_id= failed: empty order id');
        return false;
    }
    if (!$pdo instanceof \PDO) {
        error_log('[receipt_dedupe] persist stage=persist order_id=' . $orderId . ' failed: pdo unavailable');
        return false;
    }

    try {
        $value = static function (array $row, string $key): ?string {
            if (!isset($row[$key]) || !is_scalar($row[$key])) {
                return null;
            }
            $text = (string) $row[$key];
            return $text === '' ? null : $text;
        };

        $stmt = $pdo->prepare(
            'UPDATE Payment_report SET receipt_type=?, receipt_fp_status=?, receipt_file_unique_id=?, '
            . 'receipt_file_id=?, receipt_sha256=?, receipt_phash=?, receipt_phash_algo=?, '
            . 'receipt_phash_version=?, receipt_text_hash=?, receipt_text_preview=?, receipt_ocr_hash=?, '
            . 'receipt_ocr_text=?, receipt_ocr_preview=?, receipt_ocr_meta=?, receipt_ocr_status=? '
            . 'WHERE id_order=?'
        );
        $values = [
            $value($fingerprint, 'receipt_type'),
            $value($fingerprint, 'receipt_fp_status'),
            $value($fingerprint, 'receipt_file_unique_id'),
            $value($fingerprint, 'receipt_file_id'),
            $value($fingerprint, 'receipt_sha256'),
            $value($fingerprint, 'receipt_phash'),
            $value($fingerprint, 'receipt_phash_algo'),
            $value($fingerprint, 'receipt_phash_version'),
            $value($fingerprint, 'receipt_text_hash'),
            $value($fingerprint, 'receipt_text_preview'),
            $value($fingerprint, 'receipt_ocr_hash'),
            $value($fingerprint, 'receipt_ocr_text'),
            $value($fingerprint, 'receipt_ocr_preview'),
            $value($fingerprint, 'receipt_ocr_meta'),
            $value($fingerprint, 'receipt_ocr_status'),
            $orderId,
        ];
        foreach ($values as $index => $param) {
            $stmt->bindValue($index + 1, $param, $param === null ? \PDO::PARAM_NULL : \PDO::PARAM_STR);
        }
        $stmt->execute();

        if (function_exists('clearSelectCache')) {
            clearSelectCache('Payment_report');
        }
        return true;
    } catch (\Throwable $e) {
        error_log('[receipt_dedupe] persist stage=persist order_id=' . $orderId . ' failed: ' . get_class($e));
        return false;
    }
}

/**
 * Find a prior duplicate over paid+waiting rows, excluding $excludeOrderId.
 * Priority: file_unique_id > sha256 > text_sha256 > file_id (owner-bot
 * scoped) > phash (distance <= config threshold).
 * Returns the frozen match shape, or null on miss / DB error (fail-open).
 */
function receipt_find_duplicate(array $fingerprint, string $excludeOrderId, string $ownerBottype = ''): ?array
{
    global $pdo;

    $config = receipt_dedupe_config();

    if (!$pdo instanceof \PDO) {
        error_log('[receipt_dedupe] find stage=find order_id=' . $excludeOrderId . ' failed: pdo unavailable');
        return null;
    }

    try {
        $nonEmpty = static function (array $row, string $key): ?string {
            if (!isset($row[$key]) || !is_scalar($row[$key])) {
                return null;
            }
            $text = trim((string) $row[$key]);
            return $text === '' ? null : $text;
        };

        $matchFromRow = static function (array $row, string $matchType, int $distance, $fileId, $textPreview): array {
            return [
                'order_id' => isset($row['id_order']) && is_scalar($row['id_order']) ? (string) $row['id_order'] : null,
                'id_user' => isset($row['id_user']) && is_scalar($row['id_user']) ? (string) $row['id_user'] : null,
                'status' => isset($row['payment_Status']) && is_scalar($row['payment_Status']) ? (string) $row['payment_Status'] : null,
                'receipt_type' => isset($row['receipt_type']) && is_scalar($row['receipt_type']) && (string) $row['receipt_type'] !== '' ? (string) $row['receipt_type'] : null,
                'match_type' => $matchType,
                'distance' => $distance,
                'file_id' => is_scalar($fileId) && (string) $fileId !== '' ? (string) $fileId : null,
                'text_preview' => is_scalar($textPreview) && (string) $textPreview !== '' ? (string) $textPreview : null,
                'detected_at' => null,
            ];
        };

        $exactSpecs = [
            ['receipt_file_unique_id', 'file_unique_id'],
            ['receipt_sha256', 'sha256'],
            ['receipt_text_hash', 'text_sha256'],
        ];
        foreach ($exactSpecs as [$column, $matchType]) {
            $value = $nonEmpty($fingerprint, $column);
            if ($value === null) {
                continue;
            }
            $stmt = $pdo->prepare("SELECT id_order,id_user,payment_Status,receipt_type,receipt_file_id,receipt_text_preview FROM Payment_report WHERE id_order<>? AND payment_Status IN ('paid','waiting') AND {$column} IS NOT NULL AND {$column}=? LIMIT 1");
            $stmt->execute([$excludeOrderId, $value]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (is_array($row)) {
                return $matchFromRow($row, $matchType, 0, $row['receipt_file_id'] ?? null, $row['receipt_text_preview'] ?? null);
            }
        }

        $fileIdValue = $nonEmpty($fingerprint, 'receipt_file_id');
        $owner = trim($ownerBottype);
        if ($fileIdValue !== null) {
            $ownerSql = '(bottype IS NULL OR bottype=\'\')';
            $params = [$excludeOrderId, $fileIdValue];
            if ($owner !== '') {
                $ownerSql = 'bottype=?';
                $params[] = $owner;
            }
            $stmt = $pdo->prepare("SELECT id_order,id_user,payment_Status,receipt_type,receipt_file_id,receipt_text_preview FROM Payment_report WHERE id_order<>? AND payment_Status IN ('paid','waiting') AND receipt_file_id IS NOT NULL AND receipt_file_id=? AND {$ownerSql} LIMIT 1");
            $stmt->execute($params);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (is_array($row)) {
                return $matchFromRow($row, 'file_id', 0, $row['receipt_file_id'] ?? null, $row['receipt_text_preview'] ?? null);
            }
        }

        $incomingPhash = isset($fingerprint['receipt_phash']) && is_string($fingerprint['receipt_phash'])
            ? $fingerprint['receipt_phash'] : null;
        if ($incomingPhash !== null && receipt_phash_is_valid($incomingPhash)) {
            $incomingAlgo = $nonEmpty($fingerprint, 'receipt_phash_algo');
            $incomingVersion = $nonEmpty($fingerprint, 'receipt_phash_version');
            if (($incomingAlgo === null || $incomingAlgo === $config['phash_algo'])
                && ($incomingVersion === null || $incomingVersion === $config['phash_version'])) {
                $candidateSelectSql = "SELECT id_order,id_user,payment_Status,receipt_type,receipt_phash,receipt_phash_algo,receipt_phash_version,receipt_ocr_meta,receipt_ocr_text,bottype FROM Payment_report WHERE id_order<>? AND payment_Status IN ('paid','waiting') AND receipt_phash IS NOT NULL AND receipt_phash_algo=? AND receipt_phash_version=?";
                $stmt = $pdo->prepare($candidateSelectSql);
                $stmt->execute([$excludeOrderId, $config['phash_algo'], $config['phash_version']]);

                $bestRow = null;
                $bestDistance = null;
                $weakSignal = null;
                while (($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
                    $candidatePhash = isset($row['receipt_phash']) && is_string($row['receipt_phash']) ? $row['receipt_phash'] : null;
                    if ($candidatePhash === null || !receipt_phash_is_valid($candidatePhash)) {
                        continue;
                    }
                    $distance = receipt_phash_hamming($incomingPhash, $candidatePhash);
                    if ($distance === null || $distance > (int) $config['phash_max_distance']) {
                        continue;
                    }
                    // A layout-only hash match must be corroborated by the
                    // canonical receipt data before it can flag a duplicate.
                    $verdict = receipt_phash_corroboration_verdict($fingerprint, $row);
                    if (!$verdict['ok']) {
                        // Keep a within-no-text-distance near miss as a weak
                        // signal (logged, never flagged): the phash alone
                        // proves nothing without corroborating canonical data.
                        if ($distance <= (int) $config['phash_max_distance_no_text']
                            && ($weakSignal === null || $distance < $weakSignal['distance'])) {
                            $weakSignal = [
                                'distance' => $distance,
                                'order_id' => isset($row['id_order']) && is_scalar($row['id_order']) ? (string) $row['id_order'] : '-',
                                'reason' => $verdict['reason'],
                            ];
                        }
                        continue;
                    }
                    if ($bestDistance === null || $distance < $bestDistance) {
                        $bestDistance = $distance;
                        $bestRow = $row;
                    }
                }

                if (!is_array($bestRow) && $weakSignal !== null) {
                    error_log('[receipt_dedupe] phash weak signal order_id=' . $excludeOrderId
                        . ' candidate=' . $weakSignal['order_id']
                        . ' distance=' . $weakSignal['distance']
                        . ' reason=' . $weakSignal['reason']);
                }

                if (is_array($bestRow) && $bestDistance !== null) {
                    $followStmt = $pdo->prepare('SELECT receipt_file_id,receipt_text_preview FROM Payment_report WHERE id_order=? LIMIT 1');
                    $followStmt->execute([(string) $bestRow['id_order']]);
                    $followRow = $followStmt->fetch(\PDO::FETCH_ASSOC);
                    $followRow = is_array($followRow) ? $followRow : [];

                    return $matchFromRow(
                        $bestRow,
                        'phash',
                        (int) $bestDistance,
                        $followRow['receipt_file_id'] ?? null,
                        $followRow['receipt_text_preview'] ?? null
                    );
                }
            }
        }

        // OCR exact: the same normalized text read from a different image.
        $ocrHash = $nonEmpty($fingerprint, 'receipt_ocr_hash');
        if ($ocrHash !== null) {
            $stmt = $pdo->prepare("SELECT id_order,id_user,payment_Status,receipt_type,receipt_file_id,receipt_text_preview,receipt_ocr_preview FROM Payment_report WHERE id_order<>? AND payment_Status IN ('paid','waiting') AND receipt_ocr_hash IS NOT NULL AND receipt_ocr_hash=? ORDER BY id ASC LIMIT 1");
            $stmt->execute([$excludeOrderId, $ocrHash]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (is_array($row)) {
                return $matchFromRow($row, 'ocr_exact', 0, $row['receipt_file_id'] ?? null, $row['receipt_ocr_preview'] ?? ($row['receipt_text_preview'] ?? null));
            }
        }

        // OCR fuzzy: bounded to recent rows; token agreement keeps unrelated
        // receipts with similar boilerplate apart.
        $incomingText = $nonEmpty($fingerprint, 'receipt_ocr_text');
        if ($incomingText !== null && mb_strlen($incomingText, 'UTF-8') >= $config['ocr_min_text_len']) {
            $incomingMeta = receipt_ocr_meta_decode($fingerprint['receipt_ocr_meta'] ?? null);
            $stmt = $pdo->prepare("SELECT id_order,id_user,payment_Status,receipt_type,receipt_file_id,receipt_text_preview,receipt_ocr_preview,receipt_ocr_text,receipt_ocr_meta FROM Payment_report WHERE id_order<>:exclude_order AND payment_Status IN ('paid','waiting') AND receipt_ocr_text IS NOT NULL ORDER BY id DESC LIMIT :ocr_limit");
            $stmt->bindValue(':exclude_order', $excludeOrderId, \PDO::PARAM_STR);
            $stmt->bindValue(':ocr_limit', (int) $config['ocr_candidate_limit'], \PDO::PARAM_INT);
            $stmt->execute();
            $best = null;
            $bestSimilarity = -1;
            while (($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
                $candidateText = isset($row['receipt_ocr_text']) && is_string($row['receipt_ocr_text']) ? $row['receipt_ocr_text'] : '';
                if (mb_strlen($candidateText, 'UTF-8') < $config['ocr_min_text_len']) {
                    continue;
                }
                $candidateMeta = receipt_ocr_meta_decode($row['receipt_ocr_meta'] ?? null);
                if (!receipt_ocr_match_candidate($incomingText, $incomingMeta, $candidateText, $candidateMeta, (int) $config['ocr_min_similarity'])) {
                    continue;
                }
                $similarity = receipt_ocr_similarity($incomingText, $candidateText);
                // Ties keep the older row: the scan is newest-first and `>=` replaces.
                if ($similarity >= $bestSimilarity) {
                    $bestSimilarity = $similarity;
                    $best = $row;
                }
            }
            if (is_array($best)) {
                return $matchFromRow($best, 'ocr_fuzzy', 100 - $bestSimilarity, $best['receipt_file_id'] ?? null, $best['receipt_ocr_preview'] ?? ($best['receipt_text_preview'] ?? null));
            }
        }

        return null;
    } catch (\Throwable $e) {
        error_log('[receipt_dedupe] find stage=find order_id=' . $excludeOrderId . ' failed: ' . get_class($e));
        return null;
    }
}

/**
 * Persist duplicate metadata on the row. Uses the match detected_at when
 * already set, otherwise stamps date('Y/m/d H:i:s') (existing row-date style).
 */
function receipt_flag_duplicate(string $orderId, array $match): bool
{
    global $pdo;

    if (trim($orderId) === '') {
        error_log('[receipt_dedupe] flag stage=flag order_id= failed: empty order id');
        return false;
    }
    if (!isset($match['order_id']) || !is_scalar($match['order_id']) || trim((string) $match['order_id']) === '') {
        error_log('[receipt_dedupe] flag stage=flag order_id=' . $orderId . ' failed: empty match order id');
        return false;
    }
    if (!$pdo instanceof \PDO) {
        error_log('[receipt_dedupe] flag stage=flag order_id=' . $orderId . ' failed: pdo unavailable');
        return false;
    }

    try {
        $detectedAt = isset($match['detected_at']) && is_string($match['detected_at']) && trim($match['detected_at']) !== ''
            ? trim($match['detected_at'])
            : date('Y/m/d H:i:s');
        $matchType = isset($match['match_type']) && is_scalar($match['match_type']) && trim((string) $match['match_type']) !== ''
            ? trim((string) $match['match_type'])
            : null;
        $distance = isset($match['distance']) && is_numeric($match['distance']) ? (int) $match['distance'] : 0;

        $stmt = $pdo->prepare(
            'UPDATE Payment_report SET receipt_duplicate_of_order_id=?, receipt_duplicate_match_type=?, '
            . 'receipt_duplicate_distance=?, receipt_duplicate_detected_at=? WHERE id_order=?'
        );
        $stmt->bindValue(1, trim((string) $match['order_id']), \PDO::PARAM_STR);
        $stmt->bindValue(2, $matchType, $matchType === null ? \PDO::PARAM_NULL : \PDO::PARAM_STR);
        $stmt->bindValue(3, $distance, \PDO::PARAM_INT);
        $stmt->bindValue(4, $detectedAt, \PDO::PARAM_STR);
        $stmt->bindValue(5, $orderId, \PDO::PARAM_STR);
        $stmt->execute();

        if (function_exists('clearSelectCache')) {
            clearSelectCache('Payment_report');
        }
        return true;
    } catch (\Throwable $e) {
        error_log('[receipt_dedupe] flag stage=flag order_id=' . $orderId . ' failed: ' . get_class($e));
        return false;
    }
}

/**
 * Build -> persist -> find (exclude self) -> flag when matched.
 * On exception returns the best-effort fingerprint, match=null, flagged=false.
 */
function receipt_capture_and_flag(string $orderId, array $input, string $ownerBottype = ''): array
{
    $fingerprint = [
        'receipt_type' => null,
        'receipt_fp_status' => 'failed',
        'receipt_file_unique_id' => null,
        'receipt_file_id' => null,
        'receipt_sha256' => null,
        'receipt_phash' => null,
        'receipt_phash_algo' => null,
        'receipt_phash_version' => null,
        'receipt_text_hash' => null,
        'receipt_text_preview' => null,
        'receipt_ocr_hash' => null,
        'receipt_ocr_text' => null,
        'receipt_ocr_preview' => null,
        'receipt_ocr_meta' => null,
        'receipt_ocr_status' => null,
    ];

    try {
        $fingerprint = receipt_build_fingerprint($input);
        receipt_persist_fingerprint($orderId, $fingerprint);
        $match = receipt_find_duplicate($fingerprint, $orderId, $ownerBottype);

        $flagged = false;
        if (is_array($match)) {
            if (!isset($match['detected_at']) || !is_string($match['detected_at']) || trim($match['detected_at']) === '') {
                $match['detected_at'] = date('Y/m/d H:i:s');
            }
            $flagged = receipt_flag_duplicate($orderId, $match);
            if (!$flagged) {
                $match['detected_at'] = null;
            }
        }

        return ['fingerprint' => $fingerprint, 'match' => $match, 'flagged' => $flagged];
    } catch (\Throwable $e) {
        error_log('[receipt_dedupe] capture stage=capture order_id=' . $orderId . ' failed: ' . get_class($e));
        $hasAny = false;
        foreach (['receipt_file_unique_id', 'receipt_file_id', 'receipt_sha256', 'receipt_text_hash', 'receipt_phash'] as $key) {
            if (isset($fingerprint[$key]) && is_scalar($fingerprint[$key]) && trim((string) $fingerprint[$key]) !== '') {
                $hasAny = true;
                break;
            }
        }
        $fingerprint['receipt_fp_status'] = $hasAny ? 'partial' : 'failed';
        $fingerprint['receipt_ocr_hash'] = null;
        $fingerprint['receipt_ocr_text'] = null;
        $fingerprint['receipt_ocr_preview'] = null;
        $fingerprint['receipt_ocr_meta'] = null;
        $fingerprint['receipt_ocr_status'] = null;
        return ['fingerprint' => $fingerprint, 'match' => null, 'flagged' => false];
    }
}

/*
 * Task 4: paid gate, lock helpers, override record, warning/preview.
 * Single lock contract: the paid-path handler owns the named lock and
 * holds it across the gate, the fresh recheck, the atomic claim and
 * credit/delivery, releasing it in a finally block. The gate itself
 * never acquires or releases any lock; its only write is persisting a
 * fresh match through the flag helper, which participates in any
 * caller-open transaction.
 */

/**
 * Normalize a bottype scope: trim; null and blank mean the main bot.
 */
function receipt_normalize_bottype_scope(?string $bottype): string
{
    return trim((string) ($bottype ?? ''));
}

/**
 * Acquire a named MySQL lock. Returns false on timeout or any error;
 * callers log and continue fail-open through the unchanged atomic
 * claim predicate.
 */
function receipt_lock_acquire(string $name = 'mirza_receipt_gate', int $timeoutSeconds = 5): bool
{
    global $pdo;

    $name = trim($name);
    if ($name === '') {
        error_log('[receipt_dedupe] lock stage=acquire failed: empty lock name');
        return false;
    }
    if (!$pdo instanceof \PDO) {
        error_log('[receipt_dedupe] lock stage=acquire name=' . $name . ' failed: pdo unavailable');
        return false;
    }

    try {
        $stmt = $pdo->prepare('SELECT GET_LOCK(?,?)');
        $stmt->bindValue(1, $name, \PDO::PARAM_STR);
        $stmt->bindValue(2, max(0, $timeoutSeconds), \PDO::PARAM_INT);
        $stmt->execute();
        $acquired = (int) $stmt->fetchColumn() === 1;
        if (!$acquired) {
            error_log('[receipt_dedupe] lock stage=acquire name=' . $name . ' failed: lock not acquired (timeout)');
        }
        return $acquired;
    } catch (\Throwable $e) {
        error_log('[receipt_dedupe] lock stage=acquire name=' . $name . ' failed: ' . get_class($e));
        return false;
    }
}

/**
 * Release a named MySQL lock. Never throws; a lock that this
 * connection does not hold is logged only.
 */
function receipt_lock_release(string $name = 'mirza_receipt_gate'): void
{
    global $pdo;

    $name = trim($name);
    if ($name === '') {
        error_log('[receipt_dedupe] lock stage=release failed: empty lock name');
        return;
    }
    if (!$pdo instanceof \PDO) {
        error_log('[receipt_dedupe] lock stage=release name=' . $name . ' failed: pdo unavailable');
        return;
    }

    try {
        $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $stmt->bindValue(1, $name, \PDO::PARAM_STR);
        $stmt->execute();
        $released = $stmt->fetchColumn();
        if ($released === null || (int) $released !== 1) {
            error_log('[receipt_dedupe] lock stage=release name=' . $name . ' failed: lock not held by this connection');
        }
    } catch (\Throwable $e) {
        error_log('[receipt_dedupe] lock stage=release name=' . $name . ' failed: ' . get_class($e));
    }
}

/**
 * Paid-transition gate. Returns
 * ['allowed'=>bool,'code'=>'ok'|'duplicate'|'no_receipt'|'error','match'=>?array,'flagged'=>bool].
 * An empty owner scope argument derives the scope from the row; a
 * non-empty argument is used as-is (vpnbot callers pass their token).
 * Detection errors fail open, but a persisted flag is never bypassed.
 */
function receipt_paid_gate(string $orderId, bool $overrideAuthorized = false, string $ownerBottype = ''): array
{
    global $pdo;

    $errorResult = ['allowed' => true, 'code' => 'error', 'match' => null, 'flagged' => false];

    if (trim($orderId) === '') {
        error_log('[receipt_dedupe] gate stage=load order_id= failed: empty order id');
        return $errorResult;
    }

    $columns = 'id_order,id_user,payment_Status,receipt_type,bottype,receipt_file_unique_id,receipt_file_id,receipt_sha256,receipt_phash,receipt_phash_algo,receipt_phash_version,receipt_text_hash,receipt_text_preview,receipt_ocr_hash,receipt_ocr_text,receipt_ocr_preview,receipt_ocr_meta,receipt_ocr_status,receipt_duplicate_of_order_id,receipt_duplicate_match_type,receipt_duplicate_distance,receipt_duplicate_detected_at';

    $row = null;
    try {
        if (function_exists('select')) {
            $row = select('Payment_report', $columns, 'id_order', $orderId, 'select', ['cache' => false]);
        } else {
            if (!$pdo instanceof \PDO) {
                error_log('[receipt_dedupe] gate stage=load order_id=' . $orderId . ' failed: pdo unavailable');
                return $errorResult;
            }
            $stmt = $pdo->prepare('SELECT ' . $columns . ' FROM Payment_report WHERE id_order=? LIMIT 1');
            $stmt->execute([$orderId]);
            $fetched = $stmt->fetch(\PDO::FETCH_ASSOC);
            $row = is_array($fetched) ? $fetched : null;
        }
    } catch (\Throwable $e) {
        error_log('[receipt_dedupe] gate stage=load order_id=' . $orderId . ' failed: ' . get_class($e));
        return $errorResult;
    }

    if (!is_array($row)) {
        error_log('[receipt_dedupe] gate stage=load order_id=' . $orderId . ' failed: row missing');
        return $errorResult;
    }

    if (!receipt_row_has_fingerprint($row)) {
        return ['allowed' => true, 'code' => 'no_receipt', 'match' => null, 'flagged' => false];
    }

    if (receipt_row_is_flagged($row)) {
        $scalarString = static function ($value): ?string {
            return isset($value) && is_scalar($value) && (string) $value !== '' ? (string) $value : null;
        };
        $storedMatch = [
            'order_id' => $scalarString($row['receipt_duplicate_of_order_id'] ?? null),
            'id_user' => null,
            'status' => null,
            'receipt_type' => null,
            'match_type' => $scalarString($row['receipt_duplicate_match_type'] ?? null),
            'distance' => isset($row['receipt_duplicate_distance']) && is_numeric($row['receipt_duplicate_distance']) ? (int) $row['receipt_duplicate_distance'] : 0,
            'file_id' => null,
            'text_preview' => null,
            'detected_at' => $scalarString($row['receipt_duplicate_detected_at'] ?? null),
        ];

        $priorOrderId = $storedMatch['order_id'];
        if (is_string($priorOrderId) && $priorOrderId !== '') {
            try {
                $priorRow = null;
                if (function_exists('select')) {
                    $priorRow = select('Payment_report', 'id_order,id_user,payment_Status,receipt_type,receipt_file_id,receipt_text_preview', 'id_order', $priorOrderId, 'select', ['cache' => false]);
                } elseif ($pdo instanceof \PDO) {
                    $priorStmt = $pdo->prepare('SELECT id_order,id_user,payment_Status,receipt_type,receipt_file_id,receipt_text_preview FROM Payment_report WHERE id_order=? LIMIT 1');
                    $priorStmt->execute([$priorOrderId]);
                    $priorFetched = $priorStmt->fetch(\PDO::FETCH_ASSOC);
                    $priorRow = is_array($priorFetched) ? $priorFetched : null;
                }
                if (is_array($priorRow)) {
                    $storedMatch['id_user'] = $scalarString($priorRow['id_user'] ?? null);
                    $storedMatch['status'] = $scalarString($priorRow['payment_Status'] ?? null);
                    $storedMatch['receipt_type'] = $scalarString($priorRow['receipt_type'] ?? null);
                    $storedMatch['file_id'] = $scalarString($priorRow['receipt_file_id'] ?? null);
                    $storedMatch['text_preview'] = $scalarString($priorRow['receipt_text_preview'] ?? null);
                }
            } catch (\Throwable $e) {
                error_log('[receipt_dedupe] gate stage=prior_load order_id=' . $orderId . ' failed: ' . get_class($e));
            }
        }

        if ($overrideAuthorized) {
            return ['allowed' => true, 'code' => 'ok', 'match' => $storedMatch, 'flagged' => true];
        }
        return ['allowed' => false, 'code' => 'duplicate', 'match' => $storedMatch, 'flagged' => true];
    }

    $scope = receipt_normalize_bottype_scope($ownerBottype);
    if ($scope === '') {
        $rowScope = isset($row['bottype']) && is_scalar($row['bottype']) ? (string) $row['bottype'] : null;
        $scope = receipt_normalize_bottype_scope($rowScope);
    }

    try {
        $match = receipt_find_duplicate($row, $orderId, $scope);
        if (is_array($match)) {
            if (!isset($match['detected_at']) || !is_string($match['detected_at']) || trim($match['detected_at']) === '') {
                $match['detected_at'] = date('Y/m/d H:i:s');
            }
            receipt_flag_duplicate($orderId, $match);
            return ['allowed' => false, 'code' => 'duplicate', 'match' => $match, 'flagged' => true];
        }
    } catch (\Throwable $e) {
        error_log('[receipt_dedupe] gate stage=find order_id=' . $orderId . ' failed: ' . get_class($e));
        return $errorResult;
    }

    return ['allowed' => true, 'code' => 'ok', 'match' => null, 'flagged' => false];
}

/**
 * Record an explicit admin override. The conditional UPDATE only
 * applies to a still-flagged, non-terminal, non-refunded row within
 * the given bottype scope (empty scope = main-bot rows).
 *
 * $afterGuardedClaim = true is allowed only immediately after a
 * caller's guarded claim rowCount success (claimPaymentPaid /
 * conditional UPDATE / manual-credit / credit claim), which flips
 * payment_Status to 'paid'; it then requires payment_Status='paid'
 * on the still-flagged, non-refunded, in-scope row instead of the
 * default non-terminal predicate. Never pass true on a lost claim.
 */
function receipt_record_override(string $orderId, string $actorId, string $ownerBottype = '', bool $afterGuardedClaim = false): bool
{
    global $pdo;

    if (trim($orderId) === '') {
        error_log('[receipt_dedupe] override stage=record order_id= failed: empty order id');
        return false;
    }
    if (trim($actorId) === '') {
        error_log('[receipt_dedupe] override stage=record order_id=' . $orderId . ' failed: empty actor id');
        return false;
    }
    if (!$pdo instanceof \PDO) {
        error_log('[receipt_dedupe] override stage=record order_id=' . $orderId . ' failed: pdo unavailable');
        return false;
    }

    try {
        $scope = receipt_normalize_bottype_scope($ownerBottype);
        $ownerSql = '(bottype IS NULL OR bottype=\'\')';
        $values = [trim($actorId), date('Y/m/d H:i:s'), $orderId];
        if ($scope !== '') {
            $ownerSql = 'bottype=?';
            $values[] = $scope;
        }

        $statusSql = $afterGuardedClaim ? "payment_Status = 'paid'" : "payment_Status NOT IN ('paid','reject','rejected','expire')";
        $stmt = $pdo->prepare("UPDATE Payment_report SET receipt_duplicate_override_by=?, receipt_duplicate_override_at=? WHERE id_order=? AND receipt_duplicate_of_order_id IS NOT NULL AND {$statusSql} AND (refunded_at IS NULL OR refunded_at='') AND {$ownerSql}");
        foreach ($values as $index => $param) {
            $stmt->bindValue($index + 1, $param, \PDO::PARAM_STR);
        }
        $stmt->execute();

        $recorded = $stmt->rowCount() === 1;
        if (function_exists('clearSelectCache')) {
            try {
                clearSelectCache('Payment_report');
            } catch (\Throwable $cacheError) {
                error_log('[receipt_dedupe] override stage=cache_clear order_id=' . $orderId . ' failed: ' . get_class($cacheError));
            }
        }
        return $recorded;
    } catch (\Throwable $e) {
        error_log('[receipt_dedupe] override stage=record order_id=' . $orderId . ' failed: ' . get_class($e));
        return false;
    }
}

/**
 * Render the admin duplicate warning. Placeholders in order: prior
 * order, prior user, prior status, match type, distance, detected
 * time. Every interpolated value is HTML-escaped; the distance is
 * rendered as '-' for non-phash matches.
 */
function receipt_render_duplicate_warning(array $match, ?string $template = null): string
{
    $resolvedTemplate = $template;
    if (!is_string($resolvedTemplate) || $resolvedTemplate === '') {
        $globalTemplate = $GLOBALS['textbotlang']['Admin']['Payment']['duplicateWarning'] ?? null;
        $resolvedTemplate = is_string($globalTemplate) && $globalTemplate !== ''
            ? $globalTemplate
            : "⚠️ Possible duplicate receipt:\nPrior order: %s\nPrior user: %s\nPrior status: %s\nMatch type: %s\nDistance: %s\nDetected at: %s";
    }

    $escape = static function ($value): string {
        return htmlspecialchars(is_scalar($value) ? (string) $value : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    };
    $matchType = isset($match['match_type']) && is_scalar($match['match_type']) ? trim((string) $match['match_type']) : '';
    $distance = in_array($matchType, ['phash', 'ocr_fuzzy'], true) && isset($match['distance']) && is_numeric($match['distance'])
        ? (string) (int) $match['distance']
        : '-';

    $values = [
        $escape($match['order_id'] ?? null),
        $escape($match['id_user'] ?? null),
        $escape($match['status'] ?? null),
        $escape($matchType),
        $escape($distance),
        $escape($match['detected_at'] ?? null),
    ];

    $rendered = '';
    $offset = 0;
    $valueIndex = 0;
    $valueCount = count($values);
    while ($valueIndex < $valueCount) {
        $pos = strpos($resolvedTemplate, '%s', $offset);
        if ($pos === false) {
            break;
        }
        $rendered .= substr($resolvedTemplate, $offset, $pos - $offset);
        $rendered .= $values[$valueIndex];
        $valueIndex++;
        $offset = $pos + 2;
    }
    $rendered .= substr($resolvedTemplate, $offset);

    if (isset($match['text_preview']) && is_scalar($match['text_preview']) && (string) $match['text_preview'] !== '') {
        $rendered .= "\n" . htmlspecialchars((string) $match['text_preview'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    return $rendered;
}

/**
 * Send the prior receipt photo with the current bot token only, and
 * only when the prior row belongs to the current bottype scope.
 */
function receipt_send_prior_preview(string $chatId, array $priorRow, string $currentBotToken, string $currentBottypeScope = ''): bool
{
    try {
        $fileId = isset($priorRow['receipt_file_id']) && is_scalar($priorRow['receipt_file_id'])
            ? trim((string) $priorRow['receipt_file_id'])
            : '';
        $currentBotToken = trim($currentBotToken);
        if ($fileId === '' || trim($chatId) === '' || $currentBotToken === '') {
            return false;
        }

        $priorScope = isset($priorRow['bottype']) && is_scalar($priorRow['bottype'])
            ? (string) $priorRow['bottype']
            : null;
        if (receipt_normalize_bottype_scope($priorScope) !== receipt_normalize_bottype_scope($currentBottypeScope)) {
            return false;
        }

        if (!function_exists('telegram')) {
            error_log('[receipt_dedupe] preview stage=sendphoto failed: telegram unavailable');
            return false;
        }

        $result = telegram('sendphoto', [
            'chat_id' => $chatId,
            'photo' => $fileId,
        ], $currentBotToken);

        if (is_array($result) && array_key_exists('ok', $result)) {
            return (bool) $result['ok'];
        }
        return is_array($result);
    } catch (\Throwable $e) {
        error_log('[receipt_dedupe] preview stage=sendphoto failed: ' . get_class($e));
        return false;
    }
}
