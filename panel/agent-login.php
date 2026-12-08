<?php
/**
 * Representative login: Telegram id -> one-time code sent by the bot -> session.
 *
 * Only a bcrypt hash of the code is stored (agent_login_codes), it expires
 * after 10 minutes, allows a handful of attempts and is rate limited per
 * Telegram id + IP. Successful verification rotates the session id.
 */

require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/agent.php';
require_once __DIR__ . '/inc/icons.php';

agent_session_start();

if (!empty($_SESSION['agent_user'])) {
    header('Location: agent/index.php');
    exit;
}

$error = '';
$notice = (string) (get_flash('success') ?? '');
$step = 'request';

if (isset($_GET['new'])) {
    unset($_SESSION['agent_otp_id']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['_csrf'] ?? null;
    if (!csrf_check_value(is_string($csrfToken) ? $csrfToken : '')) {
        $error = $textbotlang['panel']['configInvalidRequest'];
    } else {
        $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';

        if ($action === 'request') {
            $telegramId = agent_id_valid($_POST['telegram_id'] ?? null);
            $ip = panel_client_ip();

            if ($telegramId === null) {
                $error = $textbotlang['panel']['agentLoginInvalidId'];
            } elseif (agent_otp_rate_limited($pdo, $telegramId, $ip)) {
                $error = $textbotlang['panel']['agentLoginRateLimited'];
            } else {
                // Only representatives get a code; the response text is the
                // same either way so the form cannot be used to enumerate reps.
                // Blocked users are refused with the same generic response,
                // matching the bot's blocked-user policy.
                $stmt = $pdo->prepare("SELECT id FROM user WHERE id = ? AND agent IN ('n', 'n2') AND (User_Status IS NULL OR User_Status <> 'block') LIMIT 1");
                $stmt->execute([$telegramId]);
                $repId = $stmt->fetchColumn();

                if ($repId !== false) {
                    $code = agent_otp_issue($pdo, $telegramId, $ip);
                    if ($code === null) {
                        $error = $textbotlang['panel']['agentLoginRateLimited'];
                    } elseif (!agent_send_otp($pdo, (string) $repId, $telegramId, $code)) {
                        $error = $textbotlang['panel']['agentLoginSendFailed'];
                    }
                }

                if ($error === '') {
                    $_SESSION['agent_otp_id'] = $telegramId;
                    $notice = $textbotlang['panel']['agentLoginSent'];
                }
            }
        } elseif ($action === 'verify') {
            $pendingId = agent_id_valid($_SESSION['agent_otp_id'] ?? null);
            $code = is_string($_POST['code'] ?? null) ? trim($_POST['code']) : '';

            if ($pendingId === null) {
                $error = $textbotlang['panel']['agentLoginCodeExpired'];
            } elseif (preg_match('/^[0-9]{6}$/D', $code) !== 1) {
                $error = $textbotlang['panel']['agentLoginCodeInvalid'];
            } else {
                $result = agent_otp_verify($pdo, $pendingId, $code);
                if ($result['ok']) {
                    unset($_SESSION['agent_otp_id']);
                    session_regenerate_id(true);
                    $_SESSION['csrf'] = bin2hex(random_bytes(32));
                    $_SESSION['agent_user'] = $pendingId;
                    $_SESSION['agent_login_time'] = time();
                    header('Location: agent/index.php');
                    exit;
                }
                $error = match ($result['error']) {
                    'expired' => $textbotlang['panel']['agentLoginCodeExpired'],
                    'attempts' => $textbotlang['panel']['agentLoginAttempts'],
                    default => $textbotlang['panel']['agentLoginCodeInvalid'],
                };
                if ($result['error'] === 'expired' || $result['error'] === 'attempts') {
                    // The code can no longer succeed: send the user back to the id form.
                    unset($_SESSION['agent_otp_id']);
                }
            }
        }
    }
}

if (!empty($_SESSION['agent_otp_id'])) {
    $step = 'verify';
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1">
    <meta name="theme-color" content="#0F172A" id="mtc">
    <title><?= $textbotlang['panel']['agentLoginTitle'] ?></title>
    <link rel="stylesheet" href="css/style.css">
    <script>(function () { var t = localStorage.getItem('panel-theme') || 'navy'; document.documentElement.setAttribute('data-theme', t); var c = { navy: '#0F172A', purple: '#180D2E', emerald: '#0A1F1C', sunset: '#1A0D0D', slate: '#080808', light: '#F1F5F9', linen: '#FAF7F2', mint: '#F0FDF4', lavender: '#FAF5FF' }; var m = document.getElementById('mtc'); if (m && c[t]) m.content = c[t]; })();</script>
</head>

<body>
    <div class="auth">
        <aside class="auth-aside">
            <div class="auth-mark">
                <div class="dot">M</div>
                <span><?= $textbotlang['panel']['loginHeading'] ?></span>
            </div>
            <div class="auth-quote">
                <h2><?= $textbotlang['panel']['agentLoginHeading'] ?></h2>
                <cite><?= $textbotlang['panel']['agentLoginSubtitle'] ?></cite>
            </div>
            <div class="auth-foot">© <?= date('Y') ?> <?= $textbotlang['panel']['loginPasswordPlaceholder'] ?></div>
        </aside>
        <main class="auth-main">
            <div class="auth-box" style="animation:fadeUp .5s ease-out">
                <h1><?= $textbotlang['panel']['agentLoginHeading'] ?></h1>
                <p class="lede"><?= $textbotlang['panel']['agentLoginSubtitle'] ?></p>
                <?php if ($error): ?>
                    <div class="notice notice-no" style="margin-bottom:20px"><?= htmlspecialchars($error) ?></div>
                <?php elseif ($notice): ?>
                    <div class="notice notice-ok" style="margin-bottom:20px"><?= htmlspecialchars($notice) ?></div>
                <?php endif; ?>
                <?php if ($step === 'request'): ?>
                    <form class="auth-form" method="POST" autocomplete="off">
                        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                        <input type="hidden" name="action" value="request">
                        <div class="field">
                            <label for="telegram_id"><?= $textbotlang['panel']['agentLoginIdLabel'] ?></label>
                            <input type="text" id="telegram_id" name="telegram_id" class="input" inputmode="numeric"
                                placeholder="<?= $textbotlang['panel']['agentLoginIdPlaceholder'] ?>"
                                value="<?= agent_h($_POST['telegram_id'] ?? '') ?>" maxlength="20" required autofocus>
                        </div>
                        <button type="submit" class="btn btn-primary">
                            <?= $textbotlang['panel']['agentLoginSendCode'] ?>
                        </button>
                    </form>
                <?php else: ?>
                    <form class="auth-form" method="POST" autocomplete="off">
                        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                        <input type="hidden" name="action" value="verify">
                        <div class="field">
                            <label for="code"><?= $textbotlang['panel']['agentLoginCodeLabel'] ?></label>
                            <input type="text" id="code" name="code" class="input" inputmode="numeric" pattern="[0-9]{6}"
                                placeholder="<?= $textbotlang['panel']['agentLoginCodePlaceholder'] ?>" maxlength="6"
                                required autofocus>
                        </div>
                        <button type="submit" class="btn btn-primary">
                            <?= $textbotlang['panel']['agentLoginVerify'] ?>
                        </button>
                    </form>
                    <div class="auth-bottom" style="margin-top:14px">
                        <a href="agent-login.php?new=1"><?= $textbotlang['panel']['agentLoginChangeId'] ?></a>
                    </div>
                <?php endif; ?>
                <div class="auth-bottom" style="margin-top:14px">
                    <a href="login.php"><?= $textbotlang['panel']['agentLoginBackToAdmin'] ?></a>
                </div>
            </div>
        </main>
    </div>
</body>

</html>
