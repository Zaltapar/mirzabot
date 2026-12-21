<?php
/**
 * Text-receipt image renderer (P5c).
 *
 * Renders the receipt text an administrator already receives into a PNG,
 * with the bundled Vazirmatn font, ar-php shaping for Persian/Arabic runs and
 * run-level RTL ordering. Standalone-includable: no load-time DB/Telegram/
 * config side effects. GD, the font and ar-php are optional; every entry
 * point degrades cleanly when one of them is missing.
 */

const RECEIPT_TEXT_IMAGE_WIDTH = 1000;
const RECEIPT_TEXT_IMAGE_PADDING = 32;
const RECEIPT_TEXT_IMAGE_TITLE_SIZE = 28;
const RECEIPT_TEXT_IMAGE_FONT_SIZE = 22;
const RECEIPT_TEXT_IMAGE_LINE_HEIGHT = 38;
const RECEIPT_TEXT_IMAGE_MAX_LINES = 80;
const RECEIPT_TEXT_IMAGE_MAX_HEIGHT = 4000;
/** Extra horizontal space between two direction runs, in pixels. */
const RECEIPT_TEXT_IMAGE_RUN_GAP = 8;
/** Defensive cap on the raw body, matching the OCR text limit. */
const RECEIPT_TEXT_IMAGE_MAX_BODY_CHARS = 20000;

/**
 * Path of the bundled font, or null when the asset is missing.
 */
function receipt_text_image_font_path(): ?string
{
    $path = dirname(__DIR__) . '/assets/fonts/Vazirmatn-Regular.ttf';
    return is_readable($path) ? $path : null;
}

/**
 * True only when GD (FreeType), the bundled font and ar-php are all present.
 */
function receipt_text_image_available(): bool
{
    return function_exists('imagettftext')
        && function_exists('imagecreatetruecolor')
        && receipt_text_image_font_path() !== null
        && class_exists(\ArPHP\I18N\Arabic::class);
}

/**
 * Classify one UTF-8 character: 'rtl' for Arabic letters, 'ltr' for Latin
 * letters/digits and Persian/Arabic-Indic digits, null for neutrals.
 */
function receipt_text_char_direction(string $char): ?string
{
    if (preg_match('/^[A-Za-z0-9]$/', $char) === 1) {
        return 'ltr';
    }
    if (preg_match('/^[\x{0660}-\x{0669}\x{06F0}-\x{06F9}]$/u', $char) === 1) {
        return 'ltr';
    }
    if (preg_match('/^\p{Arabic}$/u', $char) === 1) {
        return 'rtl';
    }
    return null;
}

/**
 * Split a UTF-8 string into characters, falling back to bytes for invalid input.
 *
 * @return array<int,string>
 */
function receipt_text_chars(string $text): array
{
    $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
    return is_array($chars) ? $chars : str_split($text);
}

/**
 * True when the line contains at least one RTL-classified (Arabic letter) char.
 */
function receipt_text_line_is_rtl(string $line): bool
{
    foreach (receipt_text_chars($line) as $char) {
        if (receipt_text_char_direction($char) === 'rtl') {
            return true;
        }
    }
    return false;
}

/**
 * Split a line into logical, unshaped direction runs.
 *
 * Neutrals attach to the previous directed run, or to the next one at line
 * start. Runs are trimmed and empty runs are dropped, so a whitespace-only
 * line yields [].
 *
 * @return array<int,array{0:string,1:string}> [[dir, text], ...] dir = rtl|ltr
 */
function receipt_text_runs(string $line): array
{
    $runs = [];
    $current = null;
    $leading = '';

    foreach (receipt_text_chars($line) as $char) {
        $direction = receipt_text_char_direction($char);
        if ($direction === null) {
            if ($current === null) {
                $leading .= $char;
            } else {
                $current[1] .= $char;
            }
            continue;
        }
        if ($current !== null && $current[0] === $direction) {
            $current[1] .= $char;
            continue;
        }
        if ($current !== null) {
            $runs[] = $current;
        }
        $current = [$direction, $current === null ? $leading . $char : $char];
        $leading = '';
    }
    if ($current !== null) {
        $runs[] = $current;
    }

    $result = [];
    foreach ($runs as [$direction, $text]) {
        $text = trim($text);
        if ($text !== '') {
            $result[] = [$direction, $text];
        }
    }
    return $result;
}

/**
 * Shape one run for GD. Farsi letter variants are normalized for the
 * presentation-form lookup only; without ar-php the normalized text is
 * returned as-is.
 */
function receipt_text_shape(string $text): string
{
    $normalized = strtr($text, ['ی' => 'ي', 'ک' => 'ك', 'ۀ' => 'ه']);
    if (!class_exists(\ArPHP\I18N\Arabic::class)) {
        return $text;
    }
    return (new \ArPHP\I18N\Arabic())->utf8Glyphs($normalized, 1000, false);
}

/**
 * Runs with Arabic runs shaped exactly once, ready to measure/draw.
 *
 * @param array<int,array{0:string,1:string}> $runs
 * @return array<int,array{0:string,1:string}>
 */
function receipt_text_image_visual_runs(array $runs): array
{
    $visual = [];
    foreach ($runs as [$direction, $text]) {
        $visual[] = [$direction, $direction === 'rtl' ? receipt_text_shape($text) : $text];
    }
    return $visual;
}

/**
 * Width of one already-visual run, in pixels.
 */
function receipt_text_image_run_width(string $text, string $font, int $fontSize): int
{
    $bbox = imagettfbbox($fontSize, 0, $font, $text);
    if ($bbox === false) {
        return 0;
    }
    return (int) abs($bbox[2] - $bbox[0]);
}

/**
 * Pixel width of a line: shaped run widths plus the inter-run gap.
 */
function receipt_text_image_measure(string $line, string $font, int $fontSize): int
{
    $runs = receipt_text_image_visual_runs(receipt_text_runs($line));
    if ($runs === []) {
        return 0;
    }
    $width = 0;
    foreach ($runs as [, $text]) {
        $width += receipt_text_image_run_width($text, $font, $fontSize);
    }
    return $width + RECEIPT_TEXT_IMAGE_RUN_GAP * (count($runs) - 1);
}

/**
 * Split one over-wide word into [largest fitting prefix, remainder].
 *
 * @return array{0:string,1:string}
 */
function receipt_text_split_word(string $word, string $font, int $fontSize, int $maxWidth): array
{
    $chars = receipt_text_chars($word);
    $chunk = '';
    foreach ($chars as $index => $char) {
        $candidate = $chunk . $char;
        if ($chunk !== '' && receipt_text_image_measure($candidate, $font, $fontSize) > $maxWidth) {
            return [$chunk, implode('', array_slice($chars, $index))];
        }
        $chunk = $candidate;
    }
    return [$chunk, ''];
}

/**
 * Word-wrap text to a pixel width, preserving explicit newlines.
 *
 * @return array<int,string>
 */
function receipt_text_wrap(string $text, string $font, int $fontSize, int $maxWidth): array
{
    $lines = [];
    foreach (explode("\n", $text) as $paragraph) {
        $words = preg_split('/\s+/u', rtrim($paragraph, "\r"), -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($words) || $words === []) {
            $lines[] = '';
            continue;
        }
        $current = '';
        foreach ($words as $word) {
            while ($word !== '') {
                $candidate = $current === '' ? $word : $current . ' ' . $word;
                if (receipt_text_image_measure($candidate, $font, $fontSize) <= $maxWidth) {
                    $current = $candidate;
                    break;
                }
                if ($current !== '') {
                    $lines[] = $current;
                    $current = '';
                    continue;
                }
                [$chunk, $word] = receipt_text_split_word($word, $font, $fontSize, $maxWidth);
                $lines[] = $chunk;
            }
        }
        if ($current !== '') {
            $lines[] = $current;
        }
    }
    return $lines;
}

/**
 * Draw one line at the given baseline. RTL lines are right-anchored and use
 * the reversed run order (the visual order); LTR lines run left-to-right.
 *
 * @param resource|\GdImage $image
 */
function receipt_text_image_draw_line($image, string $line, int $baseline, int $fontSize, int $color, string $font): void
{
    $runs = receipt_text_image_visual_runs(receipt_text_runs($line));
    if ($runs === []) {
        return;
    }

    if (receipt_text_line_is_rtl($line)) {
        $runs = array_reverse($runs);
        $total = RECEIPT_TEXT_IMAGE_RUN_GAP * (count($runs) - 1);
        foreach ($runs as [, $text]) {
            $total += receipt_text_image_run_width($text, $font, $fontSize);
        }
        $x = RECEIPT_TEXT_IMAGE_WIDTH - RECEIPT_TEXT_IMAGE_PADDING - $total;
    } else {
        $x = RECEIPT_TEXT_IMAGE_PADDING;
    }

    foreach ($runs as [, $text]) {
        $width = receipt_text_image_run_width($text, $font, $fontSize);
        imagettftext($image, $fontSize, 0, (int) $x, $baseline, $color, $font, $text);
        $x += $width + RECEIPT_TEXT_IMAGE_RUN_GAP;
    }
}

/**
 * Render a text receipt to PNG bytes.
 *
 * $meta is frozen: title, meta rows (label => value), raw body, warning.
 * The image never contains anything an administrator does not already see in
 * the text message; it is regenerated on demand and never stored.
 *
 * @param array{title?:string,meta?:array<string,string>,body?:string,warning?:string} $meta
 */
function receipt_render_text_image(array $meta): ?string
{
    if (!receipt_text_image_available()) {
        return null;
    }
    $font = receipt_text_image_font_path();
    if ($font === null) {
        return null;
    }

    $body = isset($meta['body']) && is_scalar($meta['body']) ? (string) $meta['body'] : '';
    if (trim($body) === '') {
        return null;
    }
    if (mb_strlen($body, 'UTF-8') > RECEIPT_TEXT_IMAGE_MAX_BODY_CHARS) {
        $body = mb_substr($body, 0, RECEIPT_TEXT_IMAGE_MAX_BODY_CHARS, 'UTF-8');
    }

    $title = isset($meta['title']) && is_scalar($meta['title']) ? trim((string) $meta['title']) : '';
    $warning = isset($meta['warning']) && is_scalar($meta['warning']) ? trim((string) $meta['warning']) : '';
    $metaRows = isset($meta['meta']) && is_array($meta['meta']) ? $meta['meta'] : [];
    $contentWidth = RECEIPT_TEXT_IMAGE_WIDTH - 2 * RECEIPT_TEXT_IMAGE_PADDING;

    $entries = [];
    if ($title !== '') {
        foreach (receipt_text_wrap($title, $font, RECEIPT_TEXT_IMAGE_TITLE_SIZE, $contentWidth) as $line) {
            $entries[] = ['text' => $line, 'size' => RECEIPT_TEXT_IMAGE_TITLE_SIZE, 'color' => 'title'];
        }
    }
    foreach ($metaRows as $label => $value) {
        if (!is_scalar($value)) {
            continue;
        }
        $row = trim((string) $label) . ': ' . trim((string) $value);
        foreach (receipt_text_wrap($row, $font, RECEIPT_TEXT_IMAGE_FONT_SIZE, $contentWidth) as $line) {
            $entries[] = ['text' => $line, 'size' => RECEIPT_TEXT_IMAGE_FONT_SIZE, 'color' => 'meta'];
        }
    }
    $entries[] = ['separator' => true];
    foreach (explode("\n", $body) as $bodyLine) {
        foreach (receipt_text_wrap($bodyLine, $font, RECEIPT_TEXT_IMAGE_FONT_SIZE, $contentWidth) as $line) {
            $entries[] = ['text' => $line, 'size' => RECEIPT_TEXT_IMAGE_FONT_SIZE, 'color' => 'text'];
        }
    }
    if ($warning !== '') {
        foreach (receipt_text_wrap($warning, $font, RECEIPT_TEXT_IMAGE_FONT_SIZE, $contentWidth) as $line) {
            $entries[] = ['text' => $line, 'size' => RECEIPT_TEXT_IMAGE_FONT_SIZE, 'color' => 'warning'];
        }
    }

    if (count($entries) > RECEIPT_TEXT_IMAGE_MAX_LINES) {
        $entries = array_slice($entries, 0, RECEIPT_TEXT_IMAGE_MAX_LINES);
    }

    $height = RECEIPT_TEXT_IMAGE_PADDING * 2 + max(1, count($entries)) * RECEIPT_TEXT_IMAGE_LINE_HEIGHT;
    $height = min($height, RECEIPT_TEXT_IMAGE_MAX_HEIGHT);

    $image = imagecreatetruecolor(RECEIPT_TEXT_IMAGE_WIDTH, $height);
    if ($image === false) {
        return null;
    }
    $colors = [
        'text' => imagecolorallocate($image, 0x11, 0x18, 0x27),      // #111827
        'meta' => imagecolorallocate($image, 0x6B, 0x72, 0x80),      // #6B7280
        'warning' => imagecolorallocate($image, 0xB9, 0x1C, 0x1C),   // #B91C1C
        'title' => imagecolorallocate($image, 0x0E, 0xA5, 0xE9),     // #0EA5E9
        'rule' => imagecolorallocate($image, 0xE5, 0xE7, 0xEB),      // #E5E7EB
    ];
    $background = imagecolorallocate($image, 0xFF, 0xFF, 0xFF);
    imagefilledrectangle($image, 0, 0, RECEIPT_TEXT_IMAGE_WIDTH - 1, $height - 1, $background);

    $top = RECEIPT_TEXT_IMAGE_PADDING;
    foreach ($entries as $entry) {
        if (isset($entry['separator'])) {
            $ruleY = $top + (int) (RECEIPT_TEXT_IMAGE_LINE_HEIGHT / 2);
            imagefilledrectangle(
                $image,
                RECEIPT_TEXT_IMAGE_PADDING,
                $ruleY,
                RECEIPT_TEXT_IMAGE_WIDTH - RECEIPT_TEXT_IMAGE_PADDING - 1,
                $ruleY,
                $colors['rule']
            );
        } else {
            // Baseline inside the 38 px line box leaves room for ascender+descender.
            $baseline = $top + 30;
            receipt_text_image_draw_line($image, (string) $entry['text'], $baseline, (int) $entry['size'], $colors[$entry['color']], $font);
        }
        $top += RECEIPT_TEXT_IMAGE_LINE_HEIGHT;
    }

    ob_start();
    imagepng($image);
    $png = ob_get_clean();
    imagedestroy($image);
    return is_string($png) && $png !== '' ? $png : null;
}

/**
 * Render and send a text receipt as a Telegram photo.
 *
 * The PNG lives in a temp file that is removed in finally; the reply markup is
 * forwarded only when present (an empty field is a Telegram 400).
 */
function receipt_send_text_receipt_image(string $chatId, array $meta, string $caption = '', ?string $replyMarkup = null, ?string $botToken = null): bool
{
    if (!function_exists('telegram') || !class_exists('CURLFile')) {
        return false;
    }
    $png = receipt_render_text_image($meta);
    if (!is_string($png)) {
        return false;
    }
    $path = tempnam(sys_get_temp_dir(), 'receipt_');
    if ($path === false) {
        return false;
    }
    try {
        if (file_put_contents($path, $png) === false) {
            return false;
        }
        $payload = [
            'chat_id' => $chatId,
            'photo' => new CURLFile($path, 'image/png', 'receipt.png'),
            'caption' => mb_substr($caption, 0, 1024, 'UTF-8'),
            'parse_mode' => 'HTML',
        ];
        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }
        $response = telegram('sendphoto', $payload, $botToken);
        return is_array($response) && ($response['ok'] ?? false) === true;
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
}
