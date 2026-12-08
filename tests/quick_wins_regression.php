<?php
/**
 * Regression guards for the six quick-win features:
 *
 * 1. cron_owner_inactive  - daily job disables the bot after owner inactivity.
 * 2. sec_card_screenshot  - card-number message is sent with protect_content.
 * 3. web_user_sort        - users list sorts by a whitelisted column only.
 * 4. web_discount_expiry  - settings page can update DiscountSell time/limit.
 * 5. panel_delete_cleanup - panel delete disables products and refuses with invoices.
 * 6. other_sub_link_header- /sub/ response carries subscription-userinfo.
 *
 * No framework, no DB, no network. Run from the repo root:
 *
 *   php tests/quick_wins_regression.php
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$repoRoot = dirname(__DIR__);
$failures = 0;
$passed = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures, $passed;
    if ($ok) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failures++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
    }
}

function src(string $relativePath): string
{
    global $repoRoot;
    $content = @file_get_contents($repoRoot . '/' . $relativePath);
    return $content === false ? '' : $content;
}

echo "== 1. cron_owner_inactive ==\n";
$settingTable = src('db/tables/setting.php');
$jobs = src('cronbot/jobs.php');
$ownerJob = src('cronbot/owner_inactive.php');
check('setting declares owner_inactive_days with default 0', strpos($settingTable, "['owner_inactive_days', '0'") !== false);
check('owner_inactive job is registered', strpos($jobs, "'job' => 'owner_inactive'") !== false);
check('owner_inactive job has a daily schedule', preg_match("/'job' => 'owner_inactive', 'schedule' => '0 4 \\* \\* \\*'/", $jobs) === 1);
check('owner job file exists', $ownerJob !== '');
check('owner job reads the setting', strpos($ownerJob, "owner_inactive_days") !== false);
check('owner job is a no-op when the setting is 0', strpos($ownerJob, '$days <= 0') !== false);
check('owner job uses a prepared statement for activity', strpos($ownerJob, '$pdo->prepare(') !== false && strpos($ownerJob, 'last_message_time') !== false);
check('owner job disables the bot', strpos($ownerJob, "'botstatusoff'") !== false);
check('owner job never re-enables the bot', strpos($ownerJob, 'botstatuson') === false);
check('owner job skips when no activity was recorded', strpos($ownerJob, '$lastActive <= 0') !== false);
check(
    'owner job treats a NULL Bot_Status as not off',
    strpos($ownerJob, 'Bot_Status IS NULL OR Bot_Status <> ?') !== false
);
$panelConfig = src('panel/inc/config.php');
$panelSettingsPage = src('panel/settings.php');
check(
    'web-panel activity is recorded for the logged-in admin',
    strpos($panelConfig, 'record_admin_panel_activity(') !== false
    && strpos($panelConfig, 'last_message_time') !== false
);
check(
    'web-panel activity is throttled to once per 5 minutes',
    strpos($panelConfig, '$now - 300') !== false
);
check(
    'settings page can re-enable the bot after auto-disable',
    strpos($panelSettingsPage, 'name="bot_enabled"') !== false
    && strpos($panelSettingsPage, "'botstatuson'") !== false
);
check(
    'settings page can toggle PAYG settlement',
    strpos($panelSettingsPage, 'name="payg_enabled"') !== false
    && strpos($panelSettingsPage, "'onpayg'") !== false
    && strpos($panelSettingsPage, "'offpayg'") !== false
);

echo "\n== 2. sec_card_screenshot ==\n";
$index = src('index.php');
$cardPos = strpos($index, '$cardMessagePayload');
$protectPos = strpos($index, "\$cardMessagePayload['protect_content'] = true");
check('setting declares card_protect_content (default on)', strpos($settingTable, "['card_protect_content', '1'") !== false);
check('card payload variable exists', $cardPos !== false);
check('card message is sent with protect_content', $protectPos !== false);
check('protect_content is part of the card payload block', $cardPos !== false && $protectPos !== false && $protectPos > $cardPos);
check('protect_content is gated by the setting', strpos($index, "\$setting['card_protect_content']") !== false);
check('the card message still uses the protected payload', strpos($index, "telegram('sendmessage', \$cardMessagePayload)") !== false);

echo "\n== 3. web_user_sort ==\n";
$users = src('panel/users.php');
foreach (['id', 'username', 'register', 'Balance', 'User_Status', 'agent'] as $column) {
    check("sort whitelist contains {$column}", preg_match("/'" . preg_quote($column, '/') . "'\s*=>/", $users) === 1);
}
check('unknown sort keys are dropped', strpos($users, 'if (!isset($sortable[$sort]))') !== false);
check('order clause is built from the whitelist map', strpos($users, '$orderSQL = $sort === \'\'') !== false);
check('order clause is used by the row query', strpos($users, 'SELECT * FROM user $whereSQL $orderSQL') !== false);
check('direction is restricted to ASC/DESC', strpos($users, "=== 'asc' ? 'ASC' : 'DESC'") !== false);
check('header links render a sort indicator', strpos($users, '$indicator') !== false);
check('pagination keeps filters and sort', strpos($users, '$qs = fn($p) => $queryLink([') !== false);

echo "\n== 4. web_discount_expiry ==\n";
$settingsPage = src('panel/settings.php');
check('settings page handles save_discount', strpos($settingsPage, "'save_discount'") !== false);
check('discount save is CSRF protected', preg_match('/save_discount.*?csrf_check_post\(\)/s', $settingsPage) === 1);
check('discount update is prepared', strpos($settingsPage, 'UPDATE DiscountSell SET time = ?, limitDiscount = ? WHERE codeDiscount = ?') !== false);
check('discount code is validated before use', strpos($settingsPage, "preg_match('/^[A-Za-z0-9]+$/', \$code)") !== false);
check('discount limit is validated as digits', strpos($settingsPage, 'ctype_digit($limitRaw)') !== false);
check('discount expiry input exists', strpos($settingsPage, 'name="discount_time"') !== false);
check('discount list is read for display', strpos($settingsPage, 'FROM DiscountSell ORDER BY id DESC') !== false);
check('raw POST code is never interpolated into SQL', strpos($settingsPage, 'WHERE codeDiscount = \' . $code') === false);

echo "\n== 5. panel_delete_cleanup ==\n";
$admin = src('admin.php');
$panelDeleteGuard = strpos($admin, 'SELECT COUNT(*) FROM invoice WHERE Service_location = ?');
$panelDelete = strpos($admin, 'DELETE FROM marzban_panel WHERE name_panel = :name_panel');
check('delete flow checks invoice references', $panelDeleteGuard !== false);
check('delete flow disables the panel products', strpos($admin, "status_product = 'disable' WHERE Location = ?") !== false);
check('delete flow still deletes the panel', $panelDelete !== false);
check('invoice guard runs before the delete', $panelDeleteGuard !== false && $panelDelete !== false && $panelDeleteGuard < $panelDelete);
$panelDeleteStart = strpos($admin, '$user[\'step\'] == "confirmremovepanel"');
$panelDeleteEnd = $panelDeleteStart === false ? false : strpos($admin, '} elseif', $panelDeleteStart);
$panelDeleteBlock = ($panelDeleteStart === false || $panelDeleteEnd === false)
    ? ''
    : substr($admin, $panelDeleteStart, $panelDeleteEnd - $panelDeleteStart);
check('panel delete block is extractable', $panelDeleteBlock !== '');
check('delete flow never deletes invoices', $panelDeleteBlock !== '' && strpos($panelDeleteBlock, 'DELETE FROM invoice') === false);
check('delete flow runs inside a transaction', preg_match('/beginTransaction\(\);.*?DELETE FROM marzban_panel/s', $admin) === 1);
check('delete flow is bound with a prepared statement', strpos($admin, "bindParam(':name_panel', \$panelName, PDO::PARAM_STR)") !== false);
$beginInBlock = $panelDeleteBlock === '' ? false : strpos($panelDeleteBlock, 'beginTransaction();');
$guardInBlock = $panelDeleteBlock === '' ? false : strpos($panelDeleteBlock, 'SELECT COUNT(*) FROM invoice WHERE Service_location = ?');
check(
    'the invoice guard runs inside the transaction',
    $beginInBlock !== false && $guardInBlock !== false && $beginInBlock < $guardInBlock
);
check(
    'the committed state is tracked before notifying',
    strpos($panelDeleteBlock, '$committed = true;') !== false
);
check(
    'a post-commit notification error does not claim nothing changed',
    strpos($panelDeleteBlock, 'The panel was deleted, but the confirmation message could not be sent.') !== false
);

echo "\n== 6. other_sub_link_header ==\n";
$sub = src('sub/index.php');
check('sub endpoint serves the link itself', strpos($sub, "header('Content-Type: text/plain") !== false);
check('sub endpoint emits subscription-userinfo', strpos($sub, 'subscription-userinfo:') !== false);
check('header has upload/download/total/expire', strpos($sub, 'upload=%d; download=%d; total=%d; expire=%d') !== false);
check('header uses panel usage data', strpos($sub, "used_traffic") !== false && strpos($sub, "data_limit") !== false && strpos($sub, "expire") !== false);
check('header is skipped for unsuccessful panel reads', strpos($sub, "!== 'Unsuccessful'") !== false);
check('header values are integer-cast', strpos($sub, '(int) $DataUserOut') !== false);

echo "\n----------------------------------------\n";
echo "Passed: {$passed}  Failed: {$failures}\n";
exit($failures === 0 ? 0 : 1);
