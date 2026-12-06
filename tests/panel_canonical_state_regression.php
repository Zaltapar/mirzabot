<?php
/**
 * Static regression guards for panel writes that diverged from the bot's
 * canonical user state:
 *
 * 1. Unblock used to write lowercase "active", while the bot only treats
 *    "Active" as active (and "block" as blocked).
 * 2. The role update accepted "all", but the bot resets every role outside
 *    f/n/n2 to f on the next interaction.
 * 3. The users list status filter used lowercase "active" while canonical
 *    active users are stored as "Active".
 *
 * Run with: php tests/panel_canonical_state_regression.php
 */

$root = dirname(__DIR__);
$userAction = file_get_contents($root . '/panel/user_action.php');
$userPage = file_get_contents($root . '/panel/user.php');
$usersPage = file_get_contents($root . '/panel/users.php');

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
 * 1. Unblock must write the canonical "Active" status
 * ------------------------------------------------------------------ */

$unblockStart = strpos($userAction, "case 'unblock':");
$defaultPos = strpos($userAction, 'default:');
$unblockBranch = ($unblockStart === false || $defaultPos === false)
    ? ''
    : substr($userAction, $unblockStart, $defaultPos - $unblockStart);

check('unblock branch located', $unblockBranch !== '');
check(
    'unblock writes canonical Active status',
    strpos($unblockBranch, "UPDATE user SET User_Status = 'Active' WHERE id = ?") !== false
);
check(
    'unblock no longer writes lowercase active status',
    preg_match("/UPDATE user SET User_Status = 'active'/", $unblockBranch) !== 1
);
check(
    'legacy lowercase active state is normalized on action read',
    strpos($userAction, "(\$user['User_Status'] ?? '') === 'active'") !== false
    && strpos($userAction, "UPDATE user SET User_Status = 'Active' WHERE id = ?") !== false
);

/* ------------------------------------------------------------------ *
 * 2. Role update must only accept the bot-supported roles
 * ------------------------------------------------------------------ */

$roleStart = strpos($userPage, "} elseif (\$action === 'set_role') {");
$redirectPos = $roleStart === false ? false : strpos($userPage, 'header("Location: user.php?id=$id");', $roleStart);
$roleBranch = ($roleStart === false || $redirectPos === false)
    ? ''
    : substr($userPage, $roleStart, $redirectPos - $roleStart);

check('role update branch located', $roleBranch !== '');
check(
    'role update allows only f, n and n2',
    strpos($roleBranch, "in_array(\$newRole, ['f', 'n', 'n2'], true)") !== false
);
check(
    'role update no longer allows the unsupported all role',
    strpos($roleBranch, "'all'") === false
);
check(
    'invalid role submission is rejected with an error flash',
    strpos($roleBranch, "flash('error'") !== false
);

$formStart = strpos($userPage, 'name="new_role"');
$formBlock = $formStart === false ? '' : substr($userPage, $formStart, 700);
preg_match_all('/<option value="([^"]+)"/', $formBlock, $options);

check(
    'role form offers exactly f, n and n2',
    ($options[1] ?? []) === ['f', 'n', 'n2']
);
check(
    'role form has no unsupported all option',
    strpos($formBlock, 'value="all"') === false
);
check(
    'legacy unsupported roles are normalized to f on profile read',
    strpos($userPage, "!in_array(\$user['agent'] ?? 'f', ['f', 'n', 'n2'], true)") !== false
);

/* ------------------------------------------------------------------ *
 * 3. Users list status filter must use the canonical "Active" value
 * ------------------------------------------------------------------ */

$statusFilterStart = strpos($usersPage, 'name="status"');
$statusFilterEnd = $statusFilterStart === false ? false : strpos($usersPage, '</select>', $statusFilterStart);
$statusFilter = ($statusFilterStart === false || $statusFilterEnd === false)
    ? ''
    : substr($usersPage, $statusFilterStart, $statusFilterEnd - $statusFilterStart);

check('users status filter located', $statusFilter !== '');
check(
    'users status filter submits canonical Active',
    strpos($statusFilter, '<option value="Active"') !== false
);
check(
    'users status filter marks canonical Active as selected',
    strpos($statusFilter, "\$status === 'Active'") !== false
);
check(
    'users status filter no longer submits lowercase active',
    strpos($statusFilter, 'value="active"') === false
);
check(
    'legacy lowercase active query value is normalized',
    strpos($usersPage, "\$status === 'active'") !== false
    && strpos($usersPage, "\$status = 'Active';") !== false
);
check(
    'users.php has no lowercase user-status SQL filter',
    preg_match("/User_Status\\s*=\\s*'active'/", $usersPage) !== 1
);

if ($failures) {
    fwrite(STDERR, "\n" . count($failures) . " regression check(s) FAILED.\n");
    exit(1);
}
echo "\nAll regression checks passed.\n";
exit(0);
