<?php
/**
 * Text-receipt image renderer (P5c).
 *
 * Renders the receipt text an administrator already receives into a PNG,
 * with the bundled Vazirmatn font, an in-repo Arabic/Persian shaper for RTL
 * runs and run-level RTL ordering. Standalone-includable: no load-time
 * DB/Telegram/config side effects. GD and the font are optional; every entry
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
 * True only when GD (FreeType) and the bundled font are both present.
 */
function receipt_text_image_available(): bool
{
    return function_exists('imagettftext')
        && function_exists('imagecreatetruecolor')
        && receipt_text_image_font_path() !== null;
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
 * Arabic letters mapped to their Presentation Forms-B glyphs.
 *
 * Each entry lists the forms in Unicode order: isolated, final, initial,
 * medial. Two-form letters (alef, dal, reh, waw, ...) join only to the
 * preceding letter, four-form letters join both ways and a single form
 * (hamza) does not join at all. Covers the Arabic block letters receipts
 * use, including the Persian peh/tcheh/jeh/keheh/gaf/farsi-yeh.
 *
 * @return array<int,array<int,int>>
 */
function receipt_text_arabic_forms(): array
{
    static $forms = null;
    if ($forms !== null) {
        return $forms;
    }
    $forms = [
        0x0621 => [0xFE80],                         // hamza
        0x0622 => [0xFE81, 0xFE82],                 // alef with madda
        0x0623 => [0xFE83, 0xFE84],                 // alef with hamza above
        0x0624 => [0xFE85, 0xFE86],                 // waw with hamza
        0x0625 => [0xFE87, 0xFE88],                 // alef with hamza below
        0x0626 => [0xFE89, 0xFE8A, 0xFE8B, 0xFE8C], // yeh with hamza
        0x0627 => [0xFE8D, 0xFE8E],                 // alef
        0x0628 => [0xFE8F, 0xFE90, 0xFE91, 0xFE92], // beh
        0x0629 => [0xFE93, 0xFE94],                 // teh marbuta
        0x062A => [0xFE95, 0xFE96, 0xFE97, 0xFE98], // teh
        0x062B => [0xFE99, 0xFE9A, 0xFE9B, 0xFE9C], // theh
        0x062C => [0xFE9D, 0xFE9E, 0xFE9F, 0xFEA0], // jeem
        0x062D => [0xFEA1, 0xFEA2, 0xFEA3, 0xFEA4], // hah
        0x062E => [0xFEA5, 0xFEA6, 0xFEA7, 0xFEA8], // khah
        0x062F => [0xFEA9, 0xFEAA],                 // dal
        0x0630 => [0xFEAB, 0xFEAC],                 // thal
        0x0631 => [0xFEAD, 0xFEAE],                 // reh
        0x0632 => [0xFEAF, 0xFEB0],                 // zain
        0x0633 => [0xFEB1, 0xFEB2, 0xFEB3, 0xFEB4], // seen
        0x0634 => [0xFEB5, 0xFEB6, 0xFEB7, 0xFEB8], // sheen
        0x0635 => [0xFEB9, 0xFEBA, 0xFEBB, 0xFEBC], // sad
        0x0636 => [0xFEBD, 0xFEBE, 0xFEBF, 0xFEC0], // dad
        0x0637 => [0xFEC1, 0xFEC2, 0xFEC3, 0xFEC4], // tah
        0x0638 => [0xFEC5, 0xFEC6, 0xFEC7, 0xFEC8], // zah
        0x0639 => [0xFEC9, 0xFECA, 0xFECB, 0xFECC], // ain
        0x063A => [0xFECD, 0xFECE, 0xFECF, 0xFED0], // ghain
        0x0641 => [0xFED1, 0xFED2, 0xFED3, 0xFED4], // feh
        0x0642 => [0xFED5, 0xFED6, 0xFED7, 0xFED8], // qaf
        0x0643 => [0xFED9, 0xFEDA, 0xFEDB, 0xFEDC], // kaf
        0x0644 => [0xFEDD, 0xFEDE, 0xFEDF, 0xFEE0], // lam
        0x0645 => [0xFEE1, 0xFEE2, 0xFEE3, 0xFEE4], // meem
        0x0646 => [0xFEE5, 0xFEE6, 0xFEE7, 0xFEE8], // noon
        0x0647 => [0xFEE9, 0xFEEA, 0xFEEB, 0xFEEC], // heh
        0x0648 => [0xFEED, 0xFEEE],                 // waw
        0x0649 => [0xFEEF, 0xFEF0],                 // alef maksura
        0x064A => [0xFEF1, 0xFEF2, 0xFEF3, 0xFEF4], // yeh
        0x0671 => [0xFB50, 0xFB51],                 // alef wasla
        0x0679 => [0xFB66, 0xFB67, 0xFB68, 0xFB69], // tteh
        0x067B => [0xFB52, 0xFB53, 0xFB54, 0xFB55], // beeh
        0x067E => [0xFB56, 0xFB57, 0xFB58, 0xFB59], // peh
        0x0686 => [0xFB7A, 0xFB7B, 0xFB7C, 0xFB7D], // tcheh
        0x0688 => [0xFB88, 0xFB89],                 // ddal
        0x0691 => [0xFB8C, 0xFB8D],                 // rreh
        0x0698 => [0xFB8A, 0xFB8B],                 // jeh
        0x06A9 => [0xFB8E, 0xFB8F, 0xFB90, 0xFB91], // keheh
        0x06AF => [0xFB92, 0xFB93, 0xFB94, 0xFB95], // gaf
        0x06BA => [0xFB9E, 0xFB9F],                 // noon ghunna
        0x06C0 => [0xFBA4, 0xFBA5],                 // heh with yeh above
        0x06C1 => [0xFBA6, 0xFBA7, 0xFBA8, 0xFBA9], // heh goal
        0x06CC => [0xFBFC, 0xFBFD, 0xFBFE, 0xFBFF], // farsi yeh
        0x06D2 => [0xFBAE, 0xFBAF],                 // yeh barree
        0x06D3 => [0xFBB0, 0xFBB1],                 // yeh barree with hamza
    ];
    return $forms;
}

/**
 * True for the Arabic combining marks that sit on a letter without
 * affecting its joining.
 */
function receipt_text_is_transparent(int $cp): bool
{
    return ($cp >= 0x0610 && $cp <= 0x061A)
        || ($cp >= 0x064B && $cp <= 0x065F)
        || $cp === 0x0670
        || ($cp >= 0x06D6 && $cp <= 0x06DC)
        || ($cp >= 0x06DF && $cp <= 0x06E4)
        || ($cp >= 0x06E7 && $cp <= 0x06E8)
        || ($cp >= 0x06EA && $cp <= 0x06ED);
}

/**
 * Joining type of one codepoint: 'D' dual, 'R' right, 'L' left, 'T'
 * transparent, 'C' join-causing (tatweel, ZWJ) or 'U' non-joining. ZWNJ is
 * non-joining: it explicitly breaks a join.
 */
function receipt_text_joining_type(int $cp): string
{
    if ($cp === 0x200C) {
        return 'U';
    }
    if ($cp === 0x200D || $cp === 0x0640) {
        return 'C';
    }
    if (receipt_text_is_transparent($cp)) {
        return 'T';
    }
    $forms = receipt_text_arabic_forms();
    if (!isset($forms[$cp])) {
        return 'U';
    }
    $count = count($forms[$cp]);
    if ($count >= 4) {
        return 'D';
    }
    return $count === 2 ? 'R' : 'U';
}

/**
 * Shape one RTL run into Presentation Forms-B glyphs, in visual order.
 *
 * Forms are chosen in logical order from each letter's neighbours
 * (transparent marks are skipped, ZWNJ breaks a join, tatweel joins), the
 * lam+alef pairs become the mandatory ligature, and the clusters are then
 * reversed so GD can draw the run left to right.
 */
function receipt_text_shape_arabic(string $text): string
{
    $chars = receipt_text_chars($text);
    $count = count($chars);
    $cps = [];
    $types = [];
    foreach ($chars as $index => $char) {
        $cps[$index] = mb_ord($char, 'UTF-8');
        $types[$index] = receipt_text_joining_type($cps[$index]);
    }
    $forms = receipt_text_arabic_forms();
    // Nearest non-transparent neighbour index, or null at the run edge.
    $neighbour = static function (int $from, int $step) use ($types, $count): ?int {
        for ($index = $from + $step; $index >= 0 && $index < $count; $index += $step) {
            if ($types[$index] !== 'T') {
                return $index;
            }
        }
        return null;
    };

    // Lam followed by an alef variant is one mandatory ligature glyph.
    $alefLigatures = [
        0x0622 => [0xFEF5, 0xFEF6],
        0x0623 => [0xFEF7, 0xFEF8],
        0x0625 => [0xFEF9, 0xFEFA],
        0x0627 => [0xFEFB, 0xFEFC],
    ];
    $shaped = [];
    for ($index = 0; $index < $count; $index++) {
        if (array_key_exists($index, $shaped) && $shaped[$index] === null) {
            continue; // alef already folded into a lam-alef ligature
        }
        $cp = $cps[$index];
        if ($types[$index] === 'T') {
            $shaped[$index] = $chars[$index];
            continue;
        }
        if ($cp === 0x200C || $cp === 0x200D) {
            $shaped[$index] = '';
            continue;
        }
        $prev = $neighbour($index, -1);
        $next = $neighbour($index, 1);

        if ($cp === 0x0644 && $next !== null && isset($alefLigatures[$cps[$next]])) {
            $joinsPrev = $prev !== null && in_array($types[$prev], ['D', 'L', 'C'], true);
            $shaped[$index] = mb_chr($alefLigatures[$cps[$next]][$joinsPrev ? 1 : 0], 'UTF-8');
            $shaped[$next] = null;
            continue;
        }

        if (isset($forms[$cp])) {
            $joinsPrev = ($types[$index] === 'D' || $types[$index] === 'R')
                && $prev !== null && in_array($types[$prev], ['D', 'L', 'C'], true);
            $joinsNext = ($types[$index] === 'D' || $types[$index] === 'L')
                && $next !== null && in_array($types[$next], ['D', 'R', 'C'], true);
            $form = $joinsPrev && $joinsNext ? 3 : ($joinsPrev ? 1 : ($joinsNext ? 2 : 0));
            if (!isset($forms[$cp][$form])) {
                $form = $joinsPrev ? 1 : 0;
            }
            $shaped[$index] = mb_chr($forms[$cp][$form] ?? $cp, 'UTF-8');
            continue;
        }
        $shaped[$index] = $chars[$index];
    }

    // Reverse clusters (base + its marks), dropping the invisible joiners.
    $clusters = [];
    foreach ($shaped as $index => $piece) {
        if ($piece === null || $piece === '') {
            continue;
        }
        if ($types[$index] === 'T' && $clusters !== []) {
            $clusters[count($clusters) - 1] .= $piece;
            continue;
        }
        $clusters[] = $piece;
    }
    return implode('', array_reverse($clusters));
}

/**
 * Shape one RTL run for GD: Arabic letters become joined presentation forms
 * in visual order; text without Arabic letters is returned unchanged.
 */
function receipt_text_shape(string $text): string
{
    if ($text === '' || preg_match('/\p{Arabic}/u', $text) !== 1) {
        return $text;
    }
    return receipt_text_shape_arabic($text);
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
