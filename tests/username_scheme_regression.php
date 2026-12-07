<?php
/**
 * Regression tests for the subscription username naming scheme.
 * No framework, no DB, no network. Run from the repo root:
 *
 *   php tests/username_scheme_regression.php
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

function extractFunction(string $source, string $name): string
{
    if (preg_match('/^function ' . preg_quote($name, '/') . '\([^\n]*\n\{.*?^\}/ms', $source, $m) === 1) {
        return $m[0];
    }
    return '';
}

$functionSrc = src('function.php');

echo "== 1. generateUsernameSuffix() ==\n";
$suffixSrc = extractFunction($functionSrc, 'generateUsernameSuffix');
check('generateUsernameSuffix is defined in function.php', $suffixSrc !== '');
if ($suffixSrc !== '') {
    eval($suffixSrc);
}
if (function_exists('generateUsernameSuffix')) {
    $samples = [];
    for ($i = 0; $i < 200; $i++) {
        $samples[] = generateUsernameSuffix();
    }
    $allValid = true;
    foreach ($samples as $sample) {
        if (preg_match('/^[a-z0-9]{8}$/', $sample) !== 1) {
            $allValid = false;
            break;
        }
    }
    check('returns 8 chars from [a-z0-9]', $allValid);
    check('never returns an empty string (length 0 / negative)', generateUsernameSuffix(0) !== '' && generateUsernameSuffix(-5) !== '');
    check('honors a custom length', strlen(generateUsernameSuffix(12)) === 12);
} else {
    check('generateUsernameSuffix is callable', false, 'function was not extracted');
}

echo "\n== 2. refreshUsernameSuffix() keeps the prefix and replaces the tail ==\n";
$refreshSrc = extractFunction($functionSrc, 'refreshUsernameSuffix');
check('refreshUsernameSuffix is defined in function.php', $refreshSrc !== '');
if ($refreshSrc !== '' && function_exists('generateUsernameSuffix')) {
    eval($refreshSrc);
}
if (function_exists('refreshUsernameSuffix')) {
    $refreshed = refreshUsernameSuffix('zaltivpn_2581');
    check('numeric tail is replaced by a random suffix', preg_match('/^zaltivpn_[a-z0-9]{8}$/', $refreshed) === 1, $refreshed);
    check('no 7-digit prefix is introduced', preg_match('/^\d{7}_/', $refreshed) !== 1, $refreshed);
    $appended = refreshUsernameSuffix('plain');
    check('username without a tail gets one appended', preg_match('/^plain_[a-z0-9]{8}$/', $appended) === 1, $appended);
    $customTail = refreshUsernameSuffix('john_doe');
    check('user-chosen tail is preserved by appending', preg_match('/^john_doe_[a-z0-9]{8}$/', $customTail) === 1, $customTail);
    $uppercaseTail = refreshUsernameSuffix('zaltivpn_ABCD1234');
    check('uppercase tail is not clobbered', preg_match('/^zaltivpn_ABCD1234_[a-z0-9]{8}$/', $uppercaseTail) === 1, $uppercaseTail);
} else {
    check('refreshUsernameSuffix is callable', false, 'function was not extracted');
}

echo "\n== 3. generateUsername() method behaviour ==\n";
$generateSrc = extractFunction($functionSrc, 'generateUsername');
check('generateUsername is extractable from function.php', $generateSrc !== '');

if (!function_exists('usernameMethodKey')) {
    function usernameMethodKey($value, $default = 'numericIdRandom')
    {
        $known = ['usernameSequential', 'numericIdRandom', 'customUsername', 'customUsernameRandom', 'customTextRandom', 'customTextSequential', 'numericIdSequential', 'agentCustomTextSequential'];
        return is_string($value) && in_array($value, $known, true) ? $value : $default;
    }
}
if (!function_exists('select')) {
    function select($table, $field, $whereField = null, $whereValue = null, $type = "select", $options = [])
    {
        if ($table === 'setting') {
            return ['numbercount' => 4242];
        }
        if ($table === 'user') {
            return ['number_username' => 77];
        }
        return [];
    }
}
if ($generateSrc !== '') {
    eval($generateSrc);
}
if (function_exists('generateUsername')) {
    $agent = generateUsername(10, 'agentCustomTextSequential', 'tguser', 'abcd1234', null, 'agentname', 'zaltivpn');
    check('agentCustomTextSequential yields <custom>_<8 rand>', preg_match('/^zaltivpn_[a-z0-9]{8}$/', $agent) === 1, $agent);
    check('agentCustomTextSequential has no 7-digit prefix', preg_match('/^\d{7}_/', $agent) !== 1, $agent);

    $agentNone = generateUsername(10, 'agentCustomTextSequential', 'tguser', 'abcd1234', null, 'agentname', 'none');
    check('agentCustomTextSequential falls back to namecustom_<8 rand>', preg_match('/^agentname_[a-z0-9]{8}$/', $agentNone) === 1, $agentNone);

    $agentInvalid = generateUsername(10, 'agentCustomTextSequential', 'tguser', 'abcd1234', null, 'ab', 'none');
    check('agentCustomTextSequential keeps the global counter for an invalid name', $agentInvalid === 'ab_4242', $agentInvalid);

    $customSeq = generateUsername(10, 'customTextSequential', 'tguser', 'abcd1234', null, 'myname', 'none');
    check('customTextSequential yields <name>_<8 rand>', preg_match('/^myname_[a-z0-9]{8}$/', $customSeq) === 1, $customSeq);

    $customSeqInvalid = generateUsername(10, 'customTextSequential', 'tguser', 'abcd1234', null, 'x', 'none');
    check('customTextSequential keeps the counter for an invalid name', $customSeqInvalid === 'x_4242', $customSeqInvalid);

    $sequential = generateUsername(10, 'usernameSequential', 'tguser', 'abcd1234', null, 'myname', 'none');
    check('usernameSequential is unchanged', $sequential === 'tguser_77', $sequential);

    $numeric = generateUsername(10, 'numericIdSequential', 'tguser', 'abcd1234', null, 'myname', 'none');
    check('numericIdSequential is unchanged', $numeric === '10_77', $numeric);
} else {
    check('generateUsername is callable', false, 'function was not extracted');
}

echo "\n== 4. call sites never prefix a 7-digit number ==\n";
function repoPhpFiles(string $root, array $skipDirs): array
{
    $files = [];
    $stack = [''];
    while ($stack !== []) {
        $dir = array_pop($stack);
        $path = $dir === '' ? $root : $root . '/' . $dir;
        $entries = @scandir($path);
        if ($entries === false) {
            continue;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $relative = $dir === '' ? $entry : $dir . '/' . $entry;
            if (is_dir($root . '/' . $relative)) {
                if (!in_array($entry, $skipDirs, true)) {
                    $stack[] = $relative;
                }
            } elseif (substr($entry, -4) === '.php') {
                $files[] = $relative;
            }
        }
    }
    return $files;
}
$prefixPattern = '/\$random_number\s*\.\s*[\'"]_[\'"]/';
$offending = [];
foreach (repoPhpFiles($repoRoot, ['app-src', 'vendor', 'node_modules', '.git', 'tests']) as $file) {
    if (preg_match($prefixPattern, src($file)) === 1) {
        $offending[] = $file;
    }
}
check('no PHP call site prefixes $random_number . "_"', $offending === [], implode(', ', $offending));
foreach (['index.php', 'api/miniapp.php', 'vpnbot/Default/index.php', 'vpnbot/update/index.php'] as $file) {
    check($file . ': collision path refreshes the suffix', strpos(src($file), 'refreshUsernameSuffix(') !== false);
}

echo "\n== 5. sales-bot call sites use the owner's naming prefix ==\n";
$ownerExpression = "usernameMethodKey(\$marzban_list_get['MethodUsername']) === 'agentCustomTextSequential' ? (\$userbot['namecustom'] ?? 'none') : \$user['namecustom']";
foreach (['vpnbot/Default/index.php', 'vpnbot/update/index.php'] as $file) {
    $source = src($file);
    $calls = [];
    foreach (explode("\n", $source) as $line) {
        if (strpos($line, 'generateUsername(') !== false) {
            $calls[] = $line;
        }
    }
    check($file . ': has two generateUsername call sites', count($calls) === 2, (string) count($calls));
    $ownerPrefixCalls = 0;
    foreach ($calls as $call) {
        if (strpos($call, $ownerExpression) !== false) {
            $ownerPrefixCalls++;
        }
    }
    check($file . ': agent naming passes the sales-bot owner namecustom', $ownerPrefixCalls === 2, (string) $ownerPrefixCalls);
}

echo "\n================ RESULT ================\n";
echo "Passed: {$passed}, Failed: {$failures}\n";
exit($failures === 0 ? 0 : 1);
