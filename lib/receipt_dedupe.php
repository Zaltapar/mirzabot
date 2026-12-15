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
 * @return array{phash_max_distance:int,match_statuses:array,phash_algo:string,phash_version:string,preview_len:int,download_timeout:int,ocr_enabled:bool}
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

    $phashMaxDistance = $intOverride('RECEIPT_PHASH_MAX_DISTANCE', 8);
    $phashMaxDistance = max(0, min(64, $phashMaxDistance));
    $previewLen = max(0, $intOverride('RECEIPT_PREVIEW_LEN', 500));
    $downloadTimeout = max(1, $intOverride('RECEIPT_DOWNLOAD_TIMEOUT', 5));

    return [
        'phash_max_distance' => $phashMaxDistance,
        'match_statuses' => ['paid', 'waiting'],
        'phash_algo' => 'dhash64',
        'phash_version' => '1',
        'preview_len' => $previewLen,
        'download_timeout' => $downloadTimeout,
        'ocr_enabled' => false,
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
}

/** Phase 1 OCR adapter: always disabled, always null. */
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
}

function receipt_ocr_adapter(): ReceiptOcrAdapter
{
    return new NullReceiptOcrAdapter();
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
