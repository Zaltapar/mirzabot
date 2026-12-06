<?php
/**
 * Static regression guards for the panel keyboard editor.
 *
 * 1. The built bundle must not hardcode a site-root /api/keyboard URL; the
 *    panel page exposes a base relative to itself so subdirectory and
 *    non-rewrite deployments keep working.
 * 2. Resetting the keyboard must reuse the shared table default, which
 *    includes the text_importsub row, instead of a stale inline payload.
 * 3. Saving must send XHR/JSON headers so an expired admin session can be
 *    answered with a JSON 401 instead of a followed 302 login redirect.
 *
 * Run with: php tests/panel_keyboard_regression.php
 */

$root = dirname(__DIR__);
$page = file_get_contents($root . '/panel/keyboard.php');
$bundle = file_get_contents($root . '/panel/js/sort_keyboard.js');
$settingDefinitionPath = $root . '/db/tables/setting.php';
$apiKeyboard = file_get_contents($root . '/api/keyboard.php');

$failures = [];
function check(string $description, bool $condition): void
{
    global $failures;
    if ($condition) {
        echo "PASS: $description\n";
    } else {
        $failures[] = $description;
        echo "FAIL: $description\n";
    }
}

/* ------------------------------------------------------------------ *
 * 1. Relative / configurable API base
 * ------------------------------------------------------------------ */

check('panel page exposes the keyboard API base global', strpos($page, 'window.MIRZABOT_KEYBOARD_API') !== false);
check(
    'API base is relative to the panel page, not the site root',
    strpos($page, "json_encode('../api/keyboard.php'") !== false
);
check('built bundle consumes the PHP-provided API base', strpos($bundle, 'window.MIRZABOT_KEYBOARD_API') !== false);
check(
    'built bundle fetch call is guarded by the PHP API base',
    strpos($bundle, 'uw((window.MIRZABOT_KEYBOARD_API||') !== false
);
check(
    'built bundle no longer calls origin + /api/keyboard unguarded',
    strpos($bundle, 'uw(((er==null?void 0:er.VITE_API)||window.location.origin)+"/api/keyboard"') === false
);
check(
    'built bundle keeps the /api/keyboard fallback for old pages',
    strpos($bundle, '(window.MIRZABOT_KEYBOARD_API||(((er==null?void 0:er.VITE_API)||window.location.origin)+"/api/keyboard"))') !== false
);

/* ------------------------------------------------------------------ *
 * 2. Reset payload reuses the shared default with text_importsub
 * ------------------------------------------------------------------ */

check(
    'panel page loads the shared setting table definition',
    strpos($page, "require __DIR__ . '/../db/tables/setting.php'") !== false
);
check(
    'panel page uses the shared keyboardmain default for reset',
    strpos($page, "\$settingDefinition['seedOnCreate'][0]['keyboardmain']") !== false
);
check(
    'panel page no longer duplicates a hardcoded keyboard payload',
    strpos($page, '\'{"keyboard":[[') === false
);

$definition = require $settingDefinitionPath;
$defaultJson = $definition['seedOnCreate'][0]['keyboardmain'] ?? '';
$default = json_decode($defaultJson, true);
$defaultRows = $default['keyboard'] ?? [];
$defaultTexts = [];
foreach ($defaultRows as $row) {
    foreach ((array) $row as $button) {
        if (is_array($button) && isset($button['text'])) {
            $defaultTexts[] = $button['text'];
        }
    }
}
$importSubRow = false;
foreach ($defaultRows as $row) {
    if (is_array($row) && count($row) === 1 && ($row[0]['text'] ?? null) === 'text_importsub') {
        $importSubRow = true;
        break;
    }
}

check('shared default resets a non-empty keyboard', count($defaultRows) > 0);
check('shared default includes the text_importsub button', in_array('text_importsub', $defaultTexts, true));
check('shared default keeps text_importsub on its own row', $importSubRow);

/* ------------------------------------------------------------------ *
 * 2b. API palette and label map expose text_importsub
 * ------------------------------------------------------------------ */

$listStart = strpos($apiKeyboard, '$list_keyboard = [');
$listEnd = $listStart === false ? false : strpos($apiKeyboard, '];', $listStart);
$listBlock = ($listStart === false || $listEnd === false)
    ? ''
    : substr($apiKeyboard, $listStart, $listEnd - $listStart);

$mapStart = strpos($apiKeyboard, "\$textbotlang['textbot'] = [");
$mapEnd = $mapStart === false ? false : strpos($apiKeyboard, '];', $mapStart);
$mapBlock = ($mapStart === false || $mapEnd === false)
    ? ''
    : substr($apiKeyboard, $mapStart, $mapEnd - $mapStart);

check('API palette block located', $listBlock !== '');
check('API keylist exposes text_importsub', strpos($listBlock, "'text_importsub'") !== false);
check('API label map block located', $mapBlock !== '');
check(
    'API label map exposes text_importsub via importSub',
    strpos($mapBlock, "'text_importsub' => \$textbotlang['textbot']['importSub']") !== false
);
check(
    'API response shape keeps keylist, userlist and text',
    strpos($apiKeyboard, "'keylist' => \$keyboard") !== false
    && strpos($apiKeyboard, "'userlist' => \$keyboardmain['keyboard']") !== false
    && strpos($apiKeyboard, "'text' => array_map('customEmojiLabelText'") !== false
);

/* ------------------------------------------------------------------ *
 * 3. Save POST advertises XHR + JSON
 * ------------------------------------------------------------------ */

check(
    'save POST sends X-Requested-With: XMLHttpRequest',
    strpos($bundle, '{"X-Requested-With":"XMLHttpRequest",Accept:"application/json"}') !== false
);
check(
    'save POST still targets the current panel page',
    strpos($bundle, 'he.post((er==null?void 0:er.VITE_API)||window.location.href') !== false
);
check(
    'save POST still rejects non-200 responses',
    strpos($bundle, '.status!==200') !== false
);

if ($failures) {
    fwrite(STDERR, "\n" . count($failures) . " regression check(s) FAILED.\n");
    exit(1);
}
echo "\nAll regression checks passed.\n";
exit(0);
