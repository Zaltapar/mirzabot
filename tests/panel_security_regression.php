<?php
/**
 * Static regression guards for confirmed panel security bugs:
 *
 * 1. CSRF: hash_equals('', '') used to accept requests before a session token
 *    existed. Both sides must now be non-empty, and login must rotate the token.
 * 2. Login timing: the dummy bcrypt hash was invalid (63 chars), so unknown
 *    usernames skipped the real password hash cost. It must be a valid cost-12
 *    bcrypt hash.
 * 3. Logout: tokenless GET logout must not destroy the session; logout is POST
 *    plus CSRF, and the session cookie is cleared explicitly.
 * 4. Expired sessions on JSON/XHR endpoints must answer 401 JSON instead of a
 *    302 to the login page (which axios would follow and report as success).
 *
 * Static source assertions are used because the panel has no unit-test harness.
 * Run with: php tests/panel_security_regression.php
 */

$root = dirname(__DIR__);
$config = (string) file_get_contents($root . '/panel/inc/config.php');
$login = (string) file_get_contents($root . '/panel/login.php');
$logout = (string) file_get_contents($root . '/panel/logout.php');
$layout = (string) file_get_contents($root . '/panel/inc/layout_head.php');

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

function function_body(string $source, string $name): string
{
    $start = strpos($source, 'function ' . $name . '(');
    if ($start === false) {
        return '';
    }
    $brace = strpos($source, '{', $start);
    if ($brace === false) {
        return '';
    }
    $depth = 0;
    $length = strlen($source);
    for ($i = $brace; $i < $length; $i++) {
        if ($source[$i] === '{') {
            $depth++;
        } elseif ($source[$i] === '}') {
            $depth--;
            if ($depth === 0) {
                return substr($source, $start, $i - $start + 1);
            }
        }
    }
    return '';
}

/* ------------------------------------------------------------------ *
 * 1. CSRF token must never be accepted when either side is empty
 * ------------------------------------------------------------------ */

$csrfCheck = function_body($config, 'csrf_check_value');
check('csrf_check_value located in panel/inc/config.php', $csrfCheck !== '');
check(
    'CSRF rejects a missing/empty submitted token',
    preg_match('/\$token\s*!==\s*\'\'/', $csrfCheck) === 1
);
check(
    'CSRF rejects a missing/empty session token',
    preg_match('/\$(?:expected|csrf[A-Za-z_]*)\s*!==\s*\'\'/', $csrfCheck) === 1
);
check('CSRF still compares tokens with hash_equals', str_contains($csrfCheck, 'hash_equals('));

$csrfPost = function_body($config, 'csrf_check_post');
$csrfGet = function_body($config, 'csrf_check_get');
check(
    'csrf_check_post delegates to the hardened csrf_check_value',
    str_contains($csrfPost, 'csrf_check_value(')
);
check(
    'csrf_check_get delegates to the hardened csrf_check_value',
    str_contains($csrfGet, 'csrf_check_value(')
);

$csrfRotate = strpos($login, "\$_SESSION['csrf'] = bin2hex(random_bytes(32));");
$sessionRotate = strpos($login, 'session_regenerate_id(true);');
check(
    'successful login regenerates the session id',
    $sessionRotate !== false
);
check(
    'successful login rotates the CSRF token after session_regenerate_id',
    $csrfRotate !== false && $sessionRotate !== false && $csrfRotate > $sessionRotate
);

/* ------------------------------------------------------------------ *
 * 2. Dummy login hash must be a real cost-12 bcrypt hash
 * ------------------------------------------------------------------ */

preg_match('/\$dummyHash\s*=\s*\'([^\']+)\'/', $login, $dummyMatch);
$dummyHash = $dummyMatch[1] ?? '';
$dummyInfo = $dummyHash === '' ? [] : password_get_info($dummyHash);

check('dummy login hash located', $dummyHash !== '');
check(
    'dummy login hash is a valid bcrypt hash',
    ($dummyInfo['algoName'] ?? '') === 'bcrypt'
);
check(
    'dummy login hash uses cost 12 (matches new admin hashes)',
    (int) ($dummyInfo['options']['cost'] ?? 0) === 12
);
check(
    'dummy login hash has the 60-character bcrypt shape',
    preg_match('/^\$2[aby]\$12\$[.\/A-Za-z0-9]{53}$/', $dummyHash) === 1
);
check(
    'dummy login hash is not the old invalid 63-character placeholder',
    $dummyHash !== '$2y$10$dummy.hash.for.timing.attack.prevention.xxxxxxxxxxxxxxxx'
);

/* ------------------------------------------------------------------ *
 * 3. Logout is a POST + CSRF action that clears the session cookie
 * ------------------------------------------------------------------ */

$methodGate = strpos($logout, "\$_SERVER['REQUEST_METHOD'] !== 'POST'");
$logoutCsrf = strpos($logout, 'csrf_check_post();');
$logoutDestroy = strpos($logout, 'session_destroy();');

check('logout requires the POST method', $methodGate !== false);
check('logout calls csrf_check_post()', $logoutCsrf !== false);
check(
    'POST + CSRF checks happen before the session is destroyed',
    $methodGate !== false && $logoutCsrf !== false && $logoutDestroy !== false
    && $methodGate < $logoutDestroy && $logoutCsrf < $logoutDestroy
);
check('logout clears the in-memory session data', str_contains($logout, '$_SESSION = [];'));
check('logout still destroys the session', $logoutDestroy !== false);
check(
    'logout clears the session cookie with setcookie(session_name(), ...)',
    preg_match('/setcookie\(\s*session_name\(\)\s*,\s*\'\'/', $logout) === 1
);
check(
    'logout cookie clear sets an expired timestamp',
    str_contains($logout, "'expires' => time() - 42000")
);
check('logout cookie clear matches path /', str_contains($logout, "'path' => '/'"));
check('logout cookie clear sets httponly', str_contains($logout, "'httponly' => true"));
check('logout cookie clear sets SameSite=Lax', str_contains($logout, "'samesite' => 'Lax'"));
check('logout cookie clear mirrors the HTTPS secure flag', str_contains($logout, "'secure' =>"));

check(
    'layout has exactly two logout POST forms',
    preg_match_all('/<form[^>]*action="logout\.php"[^>]*>/i', $layout, $logoutForms) === 2
    && count(array_filter(
        $logoutForms[0],
        fn(string $form): bool => stripos($form, 'method="post"') !== false
    )) === 2
);
check(
    'both layout logout forms carry the CSRF token',
    substr_count($layout, 'name="_csrf"') >= 2
    && substr_count($layout, 'value="<?= csrf_token() ?>"') >= 2
);
check(
    'layout no longer contains tokenless GET logout links',
    preg_match('/href="logout\.php"/i', $layout) === 0
);

/* ------------------------------------------------------------------ *
 * 4. JSON/XHR session expiry must answer 401 JSON, browsers still 302
 * ------------------------------------------------------------------ */

$requireAuth = function_body($config, 'require_auth');
$authDenied = function_body($config, 'auth_denied_response');

check('require_auth located', $requireAuth !== '');
check('shared auth denial responder located', $authDenied !== '');
check(
    'require_auth uses the denial responder for all three exits',
    substr_count($requireAuth, 'auth_denied_response();') === 3
);
check(
    'require_auth still requires an authenticated admin session',
    str_contains($requireAuth, "empty(\$_SESSION['admin_user'])")
);
check(
    'require_auth still requires the administrator role',
    str_contains($requireAuth, "\$admin['rule'] !== 'administrator'")
);
check(
    'JSON detection reads the Accept header',
    str_contains($authDenied, 'HTTP_ACCEPT')
    && str_contains($authDenied, 'application/json')
);
check(
    'JSON detection reads the X-Requested-With header',
    str_contains($authDenied, 'HTTP_X_REQUESTED_WITH')
);
check(
    'JSON/XHR denial returns HTTP 401',
    str_contains($authDenied, 'http_response_code(401)')
);
check(
    'JSON/XHR denial sets an application/json content type',
    preg_match('/header\(\s*\'Content-Type:\s*application\/json/i', $authDenied) === 1
);
check(
    'normal browser requests still redirect to login.php',
    str_contains($authDenied, "header('Location: login.php')")
);

if ($failures) {
    fwrite(STDERR, "\n" . count($failures) . " regression check(s) FAILED.\n");
    exit(1);
}
echo "\nAll regression checks passed.\n";
exit(0);
