<?php
/**
 * Minimal representative-area layout.
 *
 * It deliberately does not reuse the admin sidebar/layout: a representative
 * must never see admin navigation. Only the shared stylesheet and the small
 * UI script are reused.
 */

require_once dirname(__DIR__, 2) . '/inc/icons.php';

/** Panel UI string with a key fallback so a missing translation never breaks a page. */
function agent_t(string $key): string
{
    global $textbotlang;

    $value = $textbotlang['panel'][$key] ?? $key;
    return is_string($value) ? $value : $key;
}

function agent_layout_head(string $title, string $active, array $context): void
{
    $user = $context['user'];
    $repId = (string) $context['rep_id'];
    $displayName = (string) ($user['username'] ?? '');
    if ($displayName === '' || $displayName === 'none') {
        $displayName = $repId;
    }
    $role = user_role_label((string) ($user['agent'] ?? 'f'));
    $initial = mb_strtoupper(mb_substr($displayName, 0, 1, 'UTF-8'), 'UTF-8');

    $nav = [
        'overview' => ['index.php', 'agentNavOverview', 'dashboard'],
        'customers' => ['customers.php', 'agentNavCustomers', 'users'],
        'deposits' => ['deposits.php', 'agentNavDeposits', 'card'],
        'settings' => ['settings.php', 'agentNavSettings', 'settings'],
    ];
    ?>
    <!DOCTYPE html>
    <html lang="fa" dir="rtl">

    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1,user-scalable=no">
        <meta name="theme-color" content="#0F172A" id="mtc">
        <title><?= agent_h($title) ?> · <?= agent_h(agent_t('agentAreaTitle')) ?></title>
        <link rel="stylesheet" href="../css/style.css">
        <script>
            (function () {
                var t = localStorage.getItem('panel-theme') || 'navy';
                var bg = {
                    navy: '#0F172A', purple: '#180D2E', emerald: '#0A1F1C',
                    sunset: '#1A0D0D', slate: '#080808', light: '#F1F5F9',
                    linen: '#FAF7F2', mint: '#F0FDF4', lavender: '#FAF5FF'
                };
                var root = document.documentElement;
                root.style.backgroundColor = bg[t] || '#0F172A';
                root.setAttribute('data-theme', t);
                root.style.colorScheme = (t === 'light' || t === 'linen' || t === 'mint' || t === 'lavender') ? 'light' : 'dark';
                var mtc = document.getElementById('mtc');
                if (mtc && bg[t]) mtc.content = bg[t];
            }());
        </script>
    </head>

    <body>
        <div id="load-bar"></div>
        <div id="toast-area"></div>

        <div class="confirm-veil" id="confirm-veil">
            <div class="confirm-box">
                <div class="confirm-icon"><?= icon('block', 26) ?></div>
                <h4 id="confirm-title"><?= agent_h(agent_t('agentConfirmTitle')) ?></h4>
                <p id="confirm-msg"></p>
                <div class="confirm-btns">
                    <button class="btn btn-no" id="confirm-ok"><?= agent_h(agent_t('agentConfirmOk')) ?></button>
                    <button class="btn btn-ghost" onclick="closeConfirm()"><?= agent_h(agent_t('agentConfirmCancel')) ?></button>
                </div>
            </div>
        </div>

        <div class="app">
            <div class="sidebar-backdrop" id="backdrop" onclick="closeSidebar()"></div>

            <aside class="sidebar" id="sidebar">
                <div class="sidebar-brand">
                    <div class="brand-mark">M</div>
                    <div class="brand-name"><?= agent_h(agent_t('agentAreaTitle')) ?><span>
                            <?= agent_h(agent_t('agentNavRole')) ?></span></div>
                </div>
                <nav class="sidebar-nav">
                    <div class="nav-section">
                        <div class="nav-heading"><?= agent_h(agent_t('agentNavHeading')) ?></div>
                        <?php foreach ($nav as $key => [$href, $label, $iconName]): ?>
                            <a href="<?= agent_h($href) ?>" class="nav-item <?= $active === $key ? 'active' : '' ?>">
                                <span class="nav-icon"><?= icon($iconName) ?></span><span
                                    class="nav-label"><?= agent_h(agent_t($label)) ?></span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                    <div class="nav-section">
                        <div class="nav-heading"><?= agent_h(agent_t('agentNavAccount')) ?></div>
                        <form method="POST" action="logout.php" style="margin:0">
                            <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                            <button type="submit" class="nav-item"
                                style="width:100%;background:none;border:0;font-family:inherit;text-align:inherit">
                                <span class="nav-icon"><?= icon('logout') ?></span><span
                                    class="nav-label"><?= agent_h(agent_t('agentNavLogout')) ?></span>
                            </button>
                        </form>
                    </div>
                </nav>
                <div class="sidebar-foot">
                    <div class="user-pill">
                        <div class="user-mono"><?= agent_h($initial) ?></div>
                        <div class="user-info">
                            <div class="uname"><?= agent_h($displayName) ?></div>
                            <div class="urole"><?= agent_h($role) ?> · <?= agent_h($repId) ?></div>
                        </div>
                    </div>
                </div>
            </aside>

            <div class="main">
                <header class="topbar">
                    <div class="topbar-left">
                        <button class="icon-btn menu-toggle" onclick="openSidebar()"><?= icon('menu', 18) ?></button>
                        <button class="icon-btn sb-toggle" onclick="toggleSidebar()"><?= icon('menu', 17) ?></button>
                        <div>
                            <div class="topbar-title"><?= agent_h($title) ?></div>
                            <div class="crumb"><span><?= agent_h(agent_t('agentAreaTitle')) ?></span><span
                                    style="opacity:.4;margin:0 3px">/</span><span><?= agent_h($title) ?></span></div>
                        </div>
                    </div>
                </header>
                <main class="content">
                    <?php
                    $s = get_flash('success');
                    $e = get_flash('error');
                    $w = get_flash('warning');
                    if ($s): ?>
                        <div class="notice notice-ok"><?= agent_h($s) ?></div><?php endif;
                    if ($e): ?>
                        <div class="notice notice-no"><?= agent_h($e) ?></div><?php endif;
                    if ($w): ?>
                        <div class="notice notice-warn"><?= agent_h($w) ?></div><?php endif;
                    if (!empty($context['expired'])): ?>
                        <div class="notice notice-warn"><?= agent_h(agent_t('agentExpiredNotice')) ?></div>
                    <?php endif; ?>
    <?php
}

function agent_layout_foot(): void
{
    ?>
                </main>
            </div>
        </div>

        <script>window.t = window.t || function (key) { return key; };</script>
        <script src="../js/app.js"></script>
    </body>

    </html>
    <?php
}
