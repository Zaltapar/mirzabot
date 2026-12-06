<?php
/**
 * Static regression guards for panel category/product consistency:
 *
 * 1. Renaming a category must update product.category in the same transaction.
 * 2. Deleting a category must be blocked while products reference it.
 * 3. Edit forms must enforce the same duplicate-name checks as add forms.
 * 4. Product edit must preserve an unknown legacy category instead of
 *    silently clearing it.
 *
 * Run with: php tests/panel_category_product_regression.php
 */

$root = dirname(__DIR__);
$categoryPage = file_get_contents($root . '/panel/category.php');
$productPage = file_get_contents($root . '/panel/product.php');
$productJs = file_get_contents($root . '/panel/js/product.js');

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

function squash(string $source): string
{
    return preg_replace('/\s+/', ' ', $source);
}

function slice_between(string $source, string $startMarker, string $endMarker): string
{
    $start = strpos($source, $startMarker);
    if ($start === false) {
        return '';
    }
    $end = strpos($source, $endMarker, $start);
    return $end === false ? '' : substr($source, $start, $end - $start);
}

/* ------------------------------------------------------------------ *
 * 1. Category rename propagates to the products display value
 * ------------------------------------------------------------------ */

$categoryEdit = slice_between(
    $categoryPage,
    "action'] ?? '') === 'edit'",
    'if (isset($_GET[\'delete\']))'
);
$categoryEdit = squash($categoryEdit);

check('category edit branch located', $categoryEdit !== '');
check(
    'category rename locks the current category name',
    strpos($categoryEdit, 'SELECT remark FROM category WHERE id = ? FOR UPDATE') !== false
);
check(
    'category rename updates product category display text',
    strpos($categoryEdit, 'UPDATE product SET category = ? WHERE BINARY category = ?') !== false
);
check(
    'category rename rejects duplicate names excluding itself',
    strpos($categoryEdit, 'SELECT COUNT(*) FROM category WHERE remark = ? AND id <> ?') !== false
);

$catTransactionStart = strpos($categoryEdit, 'beginTransaction()');
$catRenamePos = strpos($categoryEdit, 'UPDATE product SET category = ? WHERE BINARY category = ?');
$catTransactionCommit = strpos($categoryEdit, 'commit()');
check(
    'category rename runs inside the edit transaction',
    $catTransactionStart !== false
    && $catRenamePos !== false
    && $catTransactionCommit !== false
    && $catTransactionStart < $catRenamePos
    && $catRenamePos < $catTransactionCommit
);

/* ------------------------------------------------------------------ *
 * 2. Category delete is blocked while products still reference it
 * ------------------------------------------------------------------ */

$categoryDelete = slice_between(
    $categoryPage,
    'if (isset($_GET[\'delete\']))',
    '$categories = db_fetchAll'
);
$categoryDelete = squash($categoryDelete);
$referenceCheckPos = strpos($categoryDelete, 'SELECT COUNT(*) FROM product WHERE BINARY category = ?');
$deletePos = strpos($categoryDelete, 'DELETE FROM category WHERE id = ?');

check('category delete branch located', $categoryDelete !== '');
check(
    'category delete checks whether products reference the category',
    $referenceCheckPos !== false
);
check(
    'category delete guards before deleting the category row',
    $referenceCheckPos !== false && $deletePos !== false && $referenceCheckPos < $deletePos
);
check(
    'category delete reports a clear error when referenced',
    strpos($categoryDelete, "flash('error'") !== false
);

/* ------------------------------------------------------------------ *
 * 3. Edit paths use the same duplicate-name policy as add paths
 * ------------------------------------------------------------------ */

$categoryAdd = squash(slice_between(
    $categoryPage,
    "action'] ?? '') === 'add'",
    "action'] ?? '') === 'edit'"
));
$productAdd = squash(slice_between(
    $productPage,
    "action'] ?? '') === 'add'",
    "action'] ?? '') === 'edit'"
));
$productEdit = slice_between(
    $productPage,
    "action'] ?? '') === 'edit'",
    'if (isset($_GET[\'delete\']))'
);
$productEdit = squash($productEdit);

check('product edit branch located', $productEdit !== '');
check(
    'product add still rejects duplicate names',
    strpos($productAdd, 'SELECT COUNT(*) FROM product WHERE name_product = ?') !== false
);
check(
    'product edit rejects duplicate names excluding itself',
    strpos($productEdit, 'SELECT COUNT(*) FROM product WHERE name_product = ? AND id <> ?') !== false
);
check(
    'category add still rejects duplicate names',
    strpos($categoryAdd, 'SELECT COUNT(*) FROM category WHERE remark = ?') !== false
);

/* ------------------------------------------------------------------ *
 * 4. Product edit keeps a legacy category that is no longer listed
 * ------------------------------------------------------------------ */

check(
    'product edit adds a fallback option for an unknown category',
    strpos($productJs, 'data-stale-category') !== false
);
check(
    'product edit selects the preserved category value',
    strpos($productJs, 'catSelect.value = category') !== false
);

if ($failures) {
    fwrite(STDERR, "\n" . count($failures) . " regression check(s) FAILED.\n");
    exit(1);
}
echo "\nAll regression checks passed.\n";
exit(0);
