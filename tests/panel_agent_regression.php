<?php
/**
 * Static regression guards for the representative web area (panel/agent/):
 *
 * 1. require_agent gate: session id -> fresh user row -> n/n2 -> own botsaz.
 * 2. Ownership: every page/query is scoped by botsaz.id_user = session id.
 * 3. OTP: hashed storage, 10-minute expiry, attempts, rate limit, single use.
 * 4. CSRF on every POST; logout is POST-only.
 * 5. No bot token / webhook secret output.
 * 6. Settings validation matches the mini app (name regex, price merge/min).
 *
 * Static source assertions are used because the panel has no unit-test harness.
 * Run with: php tests/panel_agent_regression.php
 */

$root = dirname(__DIR__);

function src(string $path): string
{
    $content = @file_get_contents($path);
    return $content === false ? '' : $content;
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

$helper = src($root . '/panel/inc/agent.php');
$login = src($root . '/panel/agent-login.php');
$logout = src($root . '/panel/agent/logout.php');
$layout = src($root . '/panel/agent/inc/layout.php');
$pageFiles = [
    'index.php' => src($root . '/panel/agent/index.php'),
    'customers.php' => src($root . '/panel/agent/customers.php'),
    'customer.php' => src($root . '/panel/agent/customer.php'),
    'deposits.php' => src($root . '/panel/agent/deposits.php'),
    'settings.php' => src($root . '/panel/agent/settings.php'),
];
$tables = src($root . '/db/tables.php');
$otpTable = src($root . '/db/tables/agent_login_codes.php');

check('agent helper loaded', $helper !== '');
check('login page loaded', $login !== '');
check('logout page loaded', $logout !== '');
check('layout loaded', $layout !== '');
foreach ($pageFiles as $name => $source) {
    check("$name loaded", $source !== '');
}

/* ------------------------------------------------------------------ *
 * 1. require_agent gate
 * ------------------------------------------------------------------ */

$requireAgent = function_body($helper, 'require_agent');
check('require_agent is defined', $requireAgent !== '');
check(
    'require_agent reads the representative id from the session',
    strpos($requireAgent, "\$_SESSION['agent_user']") !== false
);
check(
    'require_agent validates the session id as digits',
    strpos($requireAgent, 'agent_id_valid(') !== false
);
check(
    'require_agent re-reads the user row directly (cache bypassed)',
    strpos($requireAgent, 'SELECT * FROM user WHERE id = ?') !== false
    && strpos($requireAgent, "select('user'") === false
);
check(
    'require_agent rejects non-representative roles',
    strpos($requireAgent, 'agent_is_agent(') !== false
);
check(
    'require_agent refuses blocked representatives',
    strpos($requireAgent, "User_Status") !== false && strpos($requireAgent, "=== 'block'") !== false
);
check(
    'require_agent loads the sales bot by session id',
    strpos($requireAgent, 'FROM botsaz WHERE id_user = ?') !== false
);
check(
    'require_agent redirects to the representative login',
    strpos($requireAgent, 'Location: ../agent-login.php') !== false
);

foreach ($pageFiles as $name => $source) {
    check("$name is gated by require_agent()", strpos($source, 'require_agent()') !== false);
}

$requestSources = ['helper' => $helper, 'login' => $login] + $pageFiles;
foreach ($requestSources as $name => $source) {
    check(
        "$name never takes the representative id from the request",
        strpos($source, "\$_GET['agent_user']") === false
        && strpos($source, "\$_POST['agent_user']") === false
        && strpos($source, '$_REQUEST') === false
    );
}

/* ------------------------------------------------------------------ *
 * 2. Ownership scoping
 * ------------------------------------------------------------------ */

$customers = $pageFiles['customers.php'];
check(
    'customers are scoped by botsaz.id_user, not a request id',
    strpos($customers, 'b.id_user = :rep_id') !== false
    && strpos($customers, 'JOIN botsaz b ON i.bottype = b.bot_token') !== false
);
check(
    'customer search is a literal LIKE prefix',
    strpos($customers, 'LIKE :q_prefix') !== false
    && strpos($customers, 'str_replace(') !== false
    && strpos($customers, ". '%';") !== false
);
check(
    'customer detail is scoped by botsaz.id_user',
    strpos($pageFiles['customer.php'], 'b.id_user = ?') !== false
);
check(
    'deposits are scoped by botsaz.id_user',
    strpos($pageFiles['deposits.php'], 'b.id_user = :rep_id') !== false
    && strpos($pageFiles['deposits.php'], 'JOIN botsaz b ON p.bottype = b.bot_token') !== false
);

$depositTotals = function_body($helper, 'agent_deposit_totals');
check(
    'deposit totals join botsaz and filter by id_user',
    strpos($depositTotals, 'JOIN botsaz b ON p.bottype = b.bot_token') !== false
    && strpos($depositTotals, 'WHERE b.id_user = ?') !== false
);

$botToken = function_body($helper, 'agent_bot_token');
check(
    'bot token is resolved server-side from botsaz.id_user',
    strpos($botToken, 'FROM botsaz WHERE id_user = ?') !== false
);
$series = function_body($helper, 'agent_sales_series');
check(
    'the 14-day series resolves its token from the session representative',
    strpos($series, 'agent_bot_token($pdo, $repId)') !== false
);

check(
    'overview counts are scoped through botsaz.id_user',
    substr_count($pageFiles['index.php'], 'JOIN botsaz b ON i.bottype = b.bot_token') >= 3
    && substr_count($pageFiles['index.php'], 'b.id_user = ?') >= 3
);

/* ------------------------------------------------------------------ *
 * 3. OTP hashing, expiry, attempts, rate limit, single use
 * ------------------------------------------------------------------ */

$hashFn = function_body($helper, 'agent_otp_hash');
$verifyHashFn = function_body($helper, 'agent_otp_verify_hash');
$issueFn = function_body($helper, 'agent_otp_issue');
$verifyFn = function_body($helper, 'agent_otp_verify');
$rateFn = function_body($helper, 'agent_otp_rate_limited');

check('only a one-way hash of the code is stored', strpos($hashFn, 'password_hash(') !== false);
check('the code is compared in constant time by password_verify', strpos($verifyHashFn, 'password_verify(') !== false);
check(
    'a fresh six-digit code is generated with a CSPRNG',
    strpos($issueFn, 'random_int(100000, 999999)') !== false
);
check(
    'the insert stores the hash, never the plain code',
    strpos($issueFn, 'agent_otp_hash($code)') !== false
    && strpos($issueFn, 'INSERT INTO agent_login_codes (user_id, ip, code_hash') !== false
);
check(
    'codes expire after 10 minutes',
    strpos($helper, 'const AGENT_OTP_TTL = 600;') !== false
    && strpos($issueFn, '$now + AGENT_OTP_TTL') !== false
    && strpos($verifyFn, 'expires_at > ?') !== false
);
check(
    'older unused codes are retired before issuing a new one',
    strpos($issueFn, 'SET used_at = ? WHERE user_id = ? AND used_at IS NULL') !== false
);
check(
    'wrong attempts are capped atomically before the hash check',
    strpos($helper, 'const AGENT_OTP_MAX_ATTEMPTS = 5;') !== false
    && strpos($verifyFn, 'attempts = attempts + 1') !== false
    && strpos($verifyFn, 'attempts < ?') !== false
    && strpos($verifyFn, 'rowCount() !== 1') !== false
);
check(
    'codes are single use',
    strpos($verifyFn, 'SET used_at = ? WHERE id = ? AND used_at IS NULL') !== false
    && strpos($verifyFn, 'rowCount() !== 1') !== false
);
check(
    'issuance is rate limited per id + IP',
    strpos($helper, 'const AGENT_OTP_RATE_WINDOW = 900;') !== false
    && strpos($helper, 'const AGENT_OTP_RATE_MAX = 3;') !== false
    && strpos($rateFn, 'WHERE user_id = ? AND ip = ? AND created_at >= ?') !== false
    && strpos($rateFn, '>= AGENT_OTP_RATE_MAX') !== false
);
check(
    'issuance is also capped globally per IP',
    strpos($helper, 'const AGENT_OTP_RATE_MAX_IP = 10;') !== false
    && strpos($rateFn, 'WHERE ip = ? AND created_at >= ?') !== false
    && strpos($rateFn, '>= AGENT_OTP_RATE_MAX_IP') !== false
);
check(
    'the login page checks the rate limit before issuing',
    strpos($login, 'agent_otp_rate_limited(') !== false
    && strpos($login, 'agent_otp_issue(') !== false
);
check(
    'the OTP is sent through the bot sendmessage()',
    strpos($helper, 'sendmessage($telegramId, $text, null, \'HTML\'') !== false
    && strpos($helper, "require_once dirname(__DIR__, 2) . '/botapi.php';") !== false
);
check(
    'successful verification rotates the session id',
    strpos($login, 'session_regenerate_id(true)') !== false
);
check(
    'successful verification stores the session representative and login time',
    strpos($login, "\$_SESSION['agent_user'] = \$pendingId;") !== false
    && strpos($login, "\$_SESSION['agent_login_time'] = time();") !== false
);
check(
    'the pending id for verification comes from the session, not the form',
    strpos($login, "\$pendingId = agent_id_valid(\$_SESSION['agent_otp_id'] ?? null);") !== false
);
check(
    'only representatives are looked up for a code',
    strpos($login, "agent IN ('n', 'n2')") !== false
);
check(
    'blocked representatives get no code',
    strpos($login, "User_Status <> 'block'") !== false
);
check(
    'the login response does not reveal whether the id is a representative',
    strpos($login, 'agentLoginSent') !== false
    && strpos($login, 'not found') === false
);

/* ------------------------------------------------------------------ *
 * 4. CSRF and logout
 * ------------------------------------------------------------------ */

check(
    'the login form POST is CSRF checked',
    strpos($login, "\$csrfToken = \$_POST['_csrf'] ?? null;") !== false
    && strpos($login, 'is_string($csrfToken)') !== false
    && strpos($login, 'csrf_check_value(is_string($csrfToken) ? $csrfToken : \'\')') !== false
    && strpos($login, 'name="_csrf"') !== false
);
check(
    'csrf_check_post guards a non-string token',
    strpos($helper, "is_string(\$token) ? \$token : ''") !== false
);
check(
    'settings POSTs are CSRF checked',
    strpos($pageFiles['settings.php'], 'csrf_check_post()') !== false
    && substr_count($pageFiles['settings.php'], 'name="_csrf"') >= 2
);
check(
    'logout is POST-only and CSRF checked',
    strpos($logout, "\$_SERVER['REQUEST_METHOD'] !== 'POST'") !== false
    && strpos($logout, 'csrf_check_post()') !== false
);
check(
    'the layout logout control is a POST form',
    strpos($layout, 'action="logout.php"') !== false
    && strpos($layout, 'method="POST"') !== false
);

/* ------------------------------------------------------------------ *
 * 5. No token or webhook secret output
 * ------------------------------------------------------------------ */

foreach ($pageFiles + ['layout' => $layout, 'login' => $login, 'logout' => $logout] as $name => $source) {
    // A page may only name bot_token inside the ownership join; it is never
    // selected, bound to display, or echoed.
    $mentions = preg_match_all('/bot_token/', $source);
    $ownershipJoins = preg_match_all('/JOIN botsaz b ON [ip]\.bottype = b\.bot_token/', $source);
    check(
        "$name only mentions bot_token inside the ownership join",
        $mentions === $ownershipJoins
    );
    check("$name never handles webhook_secret", strpos($source, 'webhook_secret') === false);
}
check(
    'require_agent returns only public bot fields',
    strpos($requireAgent, "'username' =>") !== false
    && strpos($requireAgent, "'webhook_configured' =>") !== false
    && strpos($requireAgent, "'bot_token' =>") === false
    && strpos($requireAgent, "'webhook_secret' =>") === false
);

/* ------------------------------------------------------------------ *
 * 6. Settings validation (mirrors the mini app API)
 * ------------------------------------------------------------------ */

check(
    'the naming regex matches the bot rule',
    strpos($helper, "~(?!_)^[a-z][a-z\\d_]{2,32}(?<!_)$~i") !== false
);
$nameValid = function_body($helper, 'agent_namecustom_valid');
check(
    'the reserved none prefix is rejected',
    strpos($nameValid, "strcasecmp(\$name, 'none') === 0") !== false
);
foreach (['pricevolume', 'pricetime', 'minpricevolume', 'minpricetime'] as $key) {
    check("price key $key is supported", strpos($helper, "'$key'") !== false);
}
$priceValue = function_body($helper, 'agent_price_value');
check(
    'prices accept only non-negative integers',
    strpos($priceValue, 'ctype_digit(') !== false && strpos($priceValue, '$value >= 0') !== false
);
$merge = function_body($helper, 'agent_prices_merge');
check(
    'price updates merge into the stored setting',
    strpos($merge, '$setting[$key] = $value;') !== false
);
check(
    'the settings page merges into a locked fresh setting before writing',
    strpos($pageFiles['settings.php'], 'agent_prices_merge($lockedSetting, $updates)') !== false
    && strpos($pageFiles['settings.php'], 'FOR UPDATE') !== false
    && strpos($pageFiles['settings.php'], 'UPDATE botsaz SET setting = ? WHERE id = ?') !== false
);
check(
    'the settings page updates one row and checks rowCount',
    strpos($pageFiles['settings.php'], 'WHERE id = ?') !== false
    && strpos($pageFiles['settings.php'], 'rowCount() < 1') !== false
    && strpos($pageFiles['settings.php'], 'UPDATE botsaz SET setting = ? WHERE id_user = ?') === false
);
check(
    'a price below its minimum is rejected',
    strpos($pageFiles['settings.php'], 'agent_price_below_min(') !== false
);
check(
    'the naming update is scoped by the session id',
    strpos($pageFiles['settings.php'], 'UPDATE user SET namecustom = ? WHERE id = ?') !== false
);
check(
    'expired agencies cannot write settings',
    strpos($pageFiles['settings.php'], 'if ($expired)') !== false
);

/* ------------------------------------------------------------------ *
 * 7. OTP storage table
 * ------------------------------------------------------------------ */

check('db/tables.php registers agent_login_codes', strpos($tables, "'agent_login_codes'") !== false);
foreach (['user_id', 'ip', 'code_hash', 'attempts', 'expires_at', 'created_at', 'used_at'] as $column) {
    check("the OTP table declares $column", strpos($otpTable, $column) !== false);
}
check(
    'the OTP table indexes the rate-limit lookups',
    strpos($otpTable, '(user_id, created_at)') !== false && strpos($otpTable, '(ip, created_at)') !== false
);

/* ------------------------------------------------------------------ *
 * 8. Customer wallet confinement
 * ------------------------------------------------------------------ */

$wallet = function_body($helper, 'agent_wallet_balance');
check('the wallet path is realpath-confined', substr_count($wallet, 'realpath(') >= 4);
check('the wallet file is read-only', strpos($wallet, 'file_get_contents(') !== false && strpos($wallet, 'file_put_contents(') === false);
check('the customer id is validated before path use', strpos($wallet, 'agent_customer_id($customerId) === null') !== false);
check('the rep id and bot username are validated before path use', strpos($wallet, 'agent_id_valid($repId) === null') !== false && strpos($wallet, 'preg_match(') !== false);
check(
    'the instance dir must be a direct child named {id_user}{username}',
    strpos($wallet, '$instanceName = $repId . $username;') !== false
    && strpos($wallet, 'dirname($instance) !== $vpnbotRoot') !== false
    && strpos($wallet, 'basename($instance) !== $instanceName') !== false
);
check(
    'the customer dir and wallet file stay direct children',
    strpos($wallet, 'dirname($customerDir) !== $dataDir') !== false
    && strpos($wallet, 'dirname($walletPath) !== $customerDir') !== false
);
check('the customer id rule is 1-20 digits', strpos($helper, "'/^[0-9]{1,20}$/D'") !== false);

/* ------------------------------------------------------------------ *
 * 9. Entry points
 * ------------------------------------------------------------------ */

check(
    'the admin login links to the representative login',
    strpos(src($root . '/panel/login.php'), 'agent-login.php') !== false
);
check(
    'the representative login reuses the panel session cookie setup',
    strpos($login, "require_once __DIR__ . '/inc/config.php';") !== false
);

$agentOverview = src($root . '/panel/agent/index.php');
check('overview renders the period sales floor', strpos($agentOverview, 'agentLimitFloor') !== false && strpos($agentOverview, "\$limits['floor']") !== false);
check('overview flags a representative below the floor', strpos($agentOverview, 'below_floor') !== false && strpos($agentOverview, 'agentFloorBelow') !== false);
check('overview shows an inactive floor without a period', strpos($agentOverview, 'agentFloorInactive') !== false);

echo "\n" . ($failures ? count($failures) . ' FAILURE(S)' : 'ALL CHECKS PASSED') . "\n";
exit($failures ? 1 : 0);
