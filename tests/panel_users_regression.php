<?php
/**
 * Static regression guards for the panel users list:
 *
 * 1. Block/unblock/delete confirmation texts are plain sprintf templates.
 *    They used to contain literal `<?= htmlspecialchars(...) ?>` code, which
 *    the panel rendered verbatim in the confirm dialog.
 * 2. The users page no longer loads the inert js/users.js bundle (it expected
 *    DOM ids the server-rendered page never had and double-submitted filters).
 * 3. The search-clear button actually submits the form after clearing `q`.
 * 4. `?page=999` is clamped to the last available page before the offset and
 *    the row query run.
 *
 * Run with: php tests/panel_users_regression.php
 */

$root = dirname(__DIR__);
$usersPage = file_get_contents($root . '/panel/users.php');
$productPage = file_get_contents($root . '/panel/product.php');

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
 * 1. Confirmation strings must be plain %s templates, never PHP code
 * ------------------------------------------------------------------ */

$langs = ['fa', 'en', 'ru', 'zh'];
$confirmKeys = [
    'productConfirmDeleteProduct' => 'Test product',
    'usersConfirmBlockUser' => 'Test user',
    'usersConfirmUnblockUser' => 'Test user',
];

$panels = [];
foreach ($langs as $lang) {
    $data = require $root . '/lang/' . $lang . '.php';
    $panel = $data['panel'] ?? [];
    $panels[$lang] = $panel;

    foreach ($confirmKeys as $key => $sample) {
        $value = $panel[$key] ?? null;
        $label = $lang . '.panel.' . $key;

        check($label . ' exists', is_string($value) && $value !== '');
        check($label . ' has no literal PHP tag', is_string($value) && strpos($value, '<?=') === false);
        check($label . ' has no htmlspecialchars call', is_string($value) && strpos($value, 'htmlspecialchars') === false);
        check($label . ' has exactly one %s placeholder', is_string($value) && substr_count($value, '%s') === 1);

        $rendered = is_string($value) ? sprintf($value, $sample) : '';
        check($label . ' renders without PHP code', $rendered !== '' && strpos($rendered, '<?=') === false);
        check($label . ' renders without a leftover placeholder', strpos($rendered, '%s') === false);
    }
}

$userConfirmBlock = sprintf($panels['fa']['usersConfirmBlockUser'] ?? '', 'Test user');
$userConfirmUnblock = sprintf($panels['fa']['usersConfirmUnblockUser'] ?? '', 'Test user');
$productConfirmDelete = sprintf($panels['fa']['productConfirmDeleteProduct'] ?? '', 'Test product');
check('block confirmation no longer leaks template code', strpos($userConfirmBlock, '<?=') === false);
check('unblock confirmation no longer leaks template code', strpos($userConfirmUnblock, '<?=') === false);
check('product deletion confirmation no longer leaks template code', strpos($productConfirmDelete, '<?=') === false);

check(
    'users page resolves one display name for confirmations',
    strpos($usersPage, "\$confirmName = \$name !== '' ? \$name : '#' . \$u['id'];") !== false
);
check(
    'users page passes the resolved name to block confirmation',
    strpos($usersPage, "usersConfirmBlockUser'], \$confirmName)") !== false
);
check(
    'users page passes the resolved name to unblock confirmation',
    strpos($usersPage, "usersConfirmUnblockUser'], \$confirmName)") !== false
);
check(
    'product page passes the product name to its confirmation',
    strpos($productPage, "productConfirmDeleteProduct'], \$p['name_product'])") !== false
);

/* ------------------------------------------------------------------ *
 * 2. The inert users.js bundle must be gone, not merely unreferenced
 * ------------------------------------------------------------------ */

check('users page no longer loads js/users.js', strpos($usersPage, 'js/users.js') === false);
check('inert panel/js/users.js has been removed', !is_file($root . '/panel/js/users.js'));

/* ------------------------------------------------------------------ *
 * 3. Search-clear must submit the form after clearing the query
 * ------------------------------------------------------------------ */

$clearPos = strpos($usersPage, 'class="search-clear"');
$buttonStart = $clearPos === false ? false : strrpos(substr($usersPage, 0, $clearPos), '<button');
$buttonEnd = $clearPos === false ? false : strpos($usersPage, '</button>', $clearPos);
$clearButton = ($buttonStart === false || $buttonEnd === false)
    ? ''
    : substr($usersPage, $buttonStart, $buttonEnd - $buttonStart);

check('search-clear button located', $clearButton !== '');
check('search-clear button is a submit button', strpos($clearButton, 'type="submit"') !== false);
check('search-clear button is not a plain type=button', strpos($clearButton, 'type="button"') === false);
check(
    'search-clear clears the q field before submitting',
    preg_match('/onclick="[^"]*this\.form\.elements\.q\.value\s*=\s*\'\'/', $clearButton) === 1
);

/* ------------------------------------------------------------------ *
 * 4. Pagination must clamp the requested page before querying rows
 * ------------------------------------------------------------------ */

$countPos = strpos($usersPage, '$total = db_count(');
$totalPagesPos = strpos($usersPage, '$totalPages = max(1, (int) ceil($total / $perPage));');
$clampPos = strpos($usersPage, '$page = min($page, max(1, $totalPages));');
$offsetPos = strpos($usersPage, '$offset = ($page - 1) * $perPage;');
$fetchPos = strpos($usersPage, '$users = db_fetchAll(');

check(
    'pagination count, clamp, offset and fetch statements are present',
    $countPos !== false
    && $totalPagesPos !== false
    && $clampPos !== false
    && $offsetPos !== false
    && $fetchPos !== false
);
check('total pages are computed before clamping', $totalPagesPos !== false && $clampPos !== false && $totalPagesPos < $clampPos);
check('page is clamped before the offset is computed', $clampPos !== false && $offsetPos !== false && $clampPos < $offsetPos);
check('page is clamped before the row query runs', $clampPos !== false && $fetchPos !== false && $clampPos < $fetchPos);

if ($failures) {
    fwrite(STDERR, "\n" . count($failures) . " regression check(s) FAILED.\n");
    exit(1);
}
echo "\nAll regression checks passed.\n";
exit(0);
