<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_auth();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'change_password') {
    csrf_check_post();
    $cur = $_POST['current_password'] ?? '';
    $new = $_POST['new_password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';
    $admin = db_fetch($pdo, "SELECT * FROM admin WHERE username = ?", [$_SESSION['admin_user']]);
    $storedPassword = (string) ($admin['password'] ?? '');
    $storedIsHash = str_starts_with($storedPassword, '$2') || str_starts_with($storedPassword, '$argon2');
    $valid = $storedIsHash ? password_verify($cur, $storedPassword) : hash_equals($storedPassword, $cur);

    if (!$valid) {
        flash('error', $textbotlang['panel']['settingsCurrentPasswordWrong']);
    } elseif ($new !== $confirm) {
        flash('error', $textbotlang['panel']['settingsNewPasswordMismatch']);
    } elseif (strlen($new) < 6) {
        flash('error', $textbotlang['panel']['settingsPasswordMinLength']);
    } else {
        db_query(
            $pdo,
            "UPDATE admin SET password = ? WHERE username = ?",
            [password_hash($new, PASSWORD_BCRYPT, ['cost' => 12]), $_SESSION['admin_user']]
        );
        try {
            revoke_miniapp_token($pdo, (string) $admin['id_admin']);
        } catch (Throwable $e) {
            error_log('panel password change token revoke: ' . $e->getMessage());
        }
        flash('success', $textbotlang['panel']['settingsPasswordChanged']);
    }
    header('Location: settings.php?tab=security');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_allowed_ips') {
    csrf_check_post();
    $rawIps = is_string($_POST['panel_allowed_ips'] ?? null) ? $_POST['panel_allowed_ips'] : '';
    $entries = preg_split('/[\s,]+/', trim($rawIps), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $invalid = [];
    foreach ($entries as $entry) {
        if (!panel_valid_ip_entry($entry)) {
            $invalid[] = $entry;
        }
    }
    $currentIp = panel_client_ip();
    if ($invalid) {
        flash('error', $textbotlang['panel']['settingsAllowedIpsInvalid'] . ' ' . implode(', ', array_unique($invalid)));
    } elseif ($entries && !panel_ip_allowed($currentIp, implode(', ', $entries))) {
        flash('error', sprintf($textbotlang['panel']['settingsAllowedIpsWouldLockOut'], $currentIp));
    } else {
        try {
            db_query($pdo, "UPDATE setting SET panel_allowed_ips = ?", [implode(', ', $entries)]);
            flash('success', $textbotlang['panel']['settingsAllowedIpsSaved']);
        } catch (Throwable $e) {
            flash('error', $textbotlang['panel']['settingsAllowedIpsSaveFailed']);
        }
    }
    header('Location: settings.php?tab=security');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_automation') {
    csrf_check_post();
    $days = filter_var($_POST['owner_inactive_days'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3650]]);
    if ($days === false) {
        flash('error', 'Owner inactivity days must be a whole number between 0 and 3650.');
    } else {
        try {
            update("setting", "owner_inactive_days", (string) $days);
            update("setting", "card_protect_content", isset($_POST['card_protect_content']) ? '1' : '0');
            update("setting", "browser_login_enabled", isset($_POST['browser_login_enabled']) ? '1' : '0');
            update("setting", "browser_login_bot_username", trim((string) ($_POST['browser_login_bot_username'] ?? '')));
            // OIDC Login Widget credentials. The client id is digits-only;
            // the secret is stored verbatim, EXCEPT the re-display mask
            // ('••••••') which means "keep the current secret".
            $oidcClientId = preg_replace('/\D+/', '', (string) ($_POST['oidc_client_id'] ?? ''));
            update("setting", "oidc_client_id", $oidcClientId);
            $oidcClientSecret = trim((string) ($_POST['oidc_client_secret'] ?? ''));
            if ($oidcClientSecret !== '' && $oidcClientSecret !== '••••••') {
                update("setting", "oidc_client_secret", $oidcClientSecret);
            }
            flash('success', 'Automation settings saved.');
        } catch (Throwable $e) {
            error_log('settings automation save: ' . $e->getMessage());
            flash('error', 'Could not save automation settings.');
        }
    }
    header('Location: settings.php?tab=automation');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_switches') {
    csrf_check_post();
    $botStatus = isset($_POST['bot_enabled']) ? 'botstatuson' : 'botstatusoff';
    $paygStatus = isset($_POST['payg_enabled']) ? 'onpayg' : 'offpayg';
    try {
        // Both switches commit together or not at all.
        $pdo->beginTransaction();
        db_query($pdo, "UPDATE setting SET Bot_Status = ?", [$botStatus]);

        // PaySetting rows are seeded, but upsert defensively on old installs.
        $stmt = db_query($pdo, "UPDATE PaySetting SET ValuePay = ? WHERE NamePay = ?", [$paygStatus, 'statuspayg']);
        if (
            $stmt->rowCount() < 1
            && db_count($pdo, "SELECT COUNT(*) FROM PaySetting WHERE NamePay = ?", ['statuspayg']) < 1
        ) {
            db_query($pdo, "INSERT INTO PaySetting (NamePay, ValuePay) VALUES (?, ?)", ['statuspayg', $paygStatus]);
        }
        $pdo->commit();
        clearSelectCache('setting');
        clearSelectCache('PaySetting');
        flash('success', 'Bot and PAYG switches saved.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('settings switches save: ' . $e->getMessage());
        flash('error', 'Could not save the switches.');
    }
    header('Location: settings.php?tab=automation');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_receipt_ocr') {
    csrf_check_post();
    try {
        db_query($pdo, "UPDATE setting SET ocr_enabled = ?", [isset($_POST['ocr_enabled']) ? '1' : '0']);
        clearSelectCache('setting');
        flash('success', 'Receipt OCR settings saved.');
    } catch (Throwable $e) {
        error_log('settings receipt OCR save: ' . $e->getMessage());
        flash('error', 'Could not save receipt OCR settings.');
    }
    header('Location: settings.php?tab=automation');
    exit;
}

// Mini app feature toggles (save_miniapp_features): the allow-list and
// defaults mirror mini_feature_status() in api/miniapp.php.
$miniappFeatureDefinitions = [
    'toggle_service' => ['default' => true, 'label' => 'Allow pausing or resuming a subscription'],
    'edit_note' => ['default' => true, 'label' => 'Allow editing a subscription note'],
    'report_issue' => ['default' => true, 'label' => 'Allow reporting an issue with a subscription'],
    'delete_expired' => ['default' => true, 'label' => 'Allow deleting expired subscriptions'],
    'change_link' => ['default' => true, 'label' => 'Allow changing a subscription link'],
    'ticket_status' => ['default' => true, 'label' => 'Allow viewing support ticket status'],
    'channel_check' => ['default' => true, 'label' => 'Allow checking required-channel membership'],
    'usertest' => ['default' => true, 'label' => 'Allow creating a test subscription'],
    'delete_service' => ['default' => false, 'label' => 'Allow permanently deleting any own subscription (remaining days lost, no refund)'],
    'auto_renew' => ['default' => false, 'label' => 'Allow auto-renew setup and management for subscriptions'],
];
$miniappFeatureKeys = array_keys($miniappFeatureDefinitions);
$miniappFeatureDefaults = [];
foreach ($miniappFeatureDefinitions as $miniappFeatureKey => $miniappFeatureDefinition) {
    $miniappFeatureDefaults[$miniappFeatureKey] = $miniappFeatureDefinition['default'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_miniapp_features') {
    csrf_check_post();
    try {
        $row = db_fetch($pdo, "SELECT miniapp_features FROM setting LIMIT 1");
        $decoded = json_decode((string) ($row['miniapp_features'] ?? ''), true);
        $features = is_array($decoded) ? $decoded : [];
        foreach ($miniappFeatureKeys as $key) {
            $features[$key] = isset($_POST[$key]);
        }
        $encoded = json_encode($features);
        if ($encoded === false) {
            throw new RuntimeException('Could not encode miniapp_features.');
        }
        db_query($pdo, "UPDATE setting SET miniapp_features = ?", [$encoded]);
        clearSelectCache('setting');
        flash('success', 'Mini app features saved.');
    } catch (Throwable $e) {
        error_log('settings miniapp_features save: ' . $e->getMessage());
        flash('error', 'Could not save mini app features.');
    }
    header('Location: settings.php?tab=automation');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_cleanup') {
    csrf_check_post();
    $days = filter_var($_POST['cleanup_days'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3650]]);
    if ($days === false) {
        flash('error', 'Cleanup days must be a whole number between 1 and 3650.');
    } else {
        try {
            setShopSettingValue('statuscleanup', isset($_POST['status_cleanup']) ? 'oncleanup' : 'offcleanup');
            setShopSettingValue('cleanupdays', (string) $days);
            setShopSettingValue('cleanupnotify', isset($_POST['cleanup_notify']) ? 'oncleanupnotify' : 'offcleanupnotify');
            flash('success', 'Unused subscription cleanup settings saved.');
        } catch (Throwable $e) {
            error_log('settings cleanup save: ' . $e->getMessage());
            flash('error', 'Could not save cleanup settings.');
        }
    }
    header('Location: settings.php?tab=automation');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_panel_migrate') {
    csrf_check_post();
    try {
        db_query($pdo, "UPDATE setting SET panel_migrate_status = ?", [isset($_POST['panel_migrate_enabled']) ? '1' : '0']);
        flash('success', $textbotlang['panel']['panelMigrateSettingSaved']);
    } catch (Throwable $e) {
        error_log('settings panel_migrate save: ' . $e->getMessage());
        flash('error', 'Could not save panel migration setting.');
    }
    header('Location: settings.php?tab=automation');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_discount') {
    csrf_check_post();
    $code = trim((string) ($_POST['discount_code'] ?? ''));
    $limitRaw = trim((string) ($_POST['discount_limit'] ?? ''));
    $timeRaw = trim((string) ($_POST['discount_time'] ?? ''));
    $timeValue = 0;
    $timeValid = true;
    if ($timeRaw !== '' && $timeRaw !== '0') {
        if (ctype_digit($timeRaw)) {
            $timeValue = (int) $timeRaw;
        } else {
            $parsed = strtotime($timeRaw);
            if ($parsed === false || $parsed <= 0) {
                // 0 means "never expires", so a non-positive parsed time is invalid.
                $timeValid = false;
            } else {
                $timeValue = $parsed;
            }
        }
    }

    if ($code === '' || !preg_match('/^[A-Za-z0-9]+$/', $code)) {
        flash('error', 'Enter a valid discount code (letters and digits only).');
    } elseif ($limitRaw === '' || !ctype_digit($limitRaw)) {
        flash('error', 'The use limit must be a non-negative whole number.');
    } elseif (!$timeValid) {
        flash('error', 'The expiry time is not valid.');
    } else {
        try {
            $summary = db_fetch(
                $pdo,
                "SELECT COUNT(*) AS rows_count, COALESCE(MAX(CAST(usedDiscount AS UNSIGNED)), 0) AS used_max FROM DiscountSell WHERE codeDiscount = ?",
                [$code]
            ) ?: [];
            if ((int) ($summary['rows_count'] ?? 0) < 1) {
                flash('error', 'No discount code with that value exists.');
            } elseif ((int) $limitRaw < (int) ($summary['used_max'] ?? 0)) {
                flash('error', 'The limit cannot be lower than the number of times the code was already used.');
            } else {
                $stmt = db_query(
                    $pdo,
                    "UPDATE DiscountSell SET time = ?, limitDiscount = ? WHERE codeDiscount = ?",
                    [(string) $timeValue, (string) $limitRaw, $code]
                );
                flash('success', sprintf('Discount code %s updated on %d row(s).', $code, $stmt->rowCount()));
            }
        } catch (Throwable $e) {
            error_log('settings discount save: ' . $e->getMessage());
            flash('error', 'Could not update the discount code.');
        }
    }
    header('Location: settings.php?tab=automation');
    exit;
}

$panelAllowedIps = '';
try {
    $panelAllowedIps = (string) (db_fetch($pdo, "SELECT panel_allowed_ips FROM setting LIMIT 1")['panel_allowed_ips'] ?? '');
} catch (Throwable $e) {
}

$automationSettings = [];
try {
    $automationSettings = db_fetch($pdo, "SELECT owner_inactive_days, card_protect_content FROM setting LIMIT 1") ?: [];
} catch (Throwable $e) {
    $automationSettings = [];
}
$ownerInactiveDays = (int) ($automationSettings['owner_inactive_days'] ?? 0);
$cardProtectContent = (string) ($automationSettings['card_protect_content'] ?? '1');
$browserLoginEnabled = '0';
$browserLoginBotUsername = '';
try {
    $browserSettings = db_fetch($pdo, "SELECT browser_login_enabled, browser_login_bot_username FROM setting LIMIT 1");
    $browserLoginEnabled = (string) ($browserSettings['browser_login_enabled'] ?? '0');
    $browserLoginBotUsername = (string) ($browserSettings['browser_login_bot_username'] ?? '');
} catch (Throwable $e) {
    // Keep the safe defaults when the columns are not migrated yet.
}
// OIDC columns live in a later migration; select them separately so an
// install that has not run it still renders the legacy fields above.
$oidcClientId = '';
$oidcClientSecretSet = false;
try {
    $oidcSettings = db_fetch($pdo, "SELECT oidc_client_id, oidc_client_secret FROM setting LIMIT 1");
    $oidcClientId = trim((string) ($oidcSettings['oidc_client_id'] ?? ''));
    $oidcClientSecretSet = (string) ($oidcSettings['oidc_client_secret'] ?? '') !== '';
} catch (Throwable $e) {
    // Unmigrated: both stay at the empty defaults.
}

$botStatus = 'botstatuson';
try {
    $botStatus = (string) (db_fetch($pdo, "SELECT Bot_Status FROM setting LIMIT 1")['Bot_Status'] ?? 'botstatuson');
} catch (Throwable $e) {
    // Keep the safe default when the column is not migrated yet.
}
$botEnabled = strtolower(trim($botStatus)) !== 'botstatusoff';

$paygStatus = 'offpayg';
try {
    $paygStatus = (string) getPaySettingValue('statuspayg', 'offpayg');
} catch (Throwable $e) {
    // Default off matches the cron job's own default.
}
$paygEnabled = in_array(strtolower(trim($paygStatus)), ['on', 'onpayg', '1', 'true', 'yes', 'enabled', 'active'], true);

$ocrEnabled = '0';
try {
    $ocrEnabled = (string) (db_fetch($pdo, "SELECT ocr_enabled FROM setting LIMIT 1")['ocr_enabled'] ?? '0');
} catch (Throwable $e) {
    // Off by default until the column is migrated.
}

$discountCodes = [];
try {
    $discountCodes = db_fetchAll($pdo, "SELECT id, codeDiscount, time, limitDiscount, usedDiscount, type FROM DiscountSell ORDER BY id DESC LIMIT 50");
} catch (Throwable $e) {
    error_log('settings discount list: ' . $e->getMessage());
}

$cleanupStatusValue = 'offcleanup';
$cleanupDaysValue = 30;
$cleanupNotifyValue = 'oncleanupnotify';
try {
    $cleanupStatusValue = (string) getShopSettingValue('statuscleanup', 'offcleanup');
    $cleanupDaysValue = (int) getShopSettingValue('cleanupdays', '30');
    $cleanupNotifyValue = (string) getShopSettingValue('cleanupnotify', 'oncleanupnotify');
} catch (Throwable $e) {
    // Fall back to the safe defaults (cleanup off, 30 days, notify on).
}
if ($cleanupDaysValue < 1 || $cleanupDaysValue > 3650) {
    $cleanupDaysValue = 30;
}
$panelMigrateStatusValue = '0';
try {
    $panelMigrateStatusValue = (string) (db_fetch($pdo, "SELECT panel_migrate_status FROM setting LIMIT 1")['panel_migrate_status'] ?? '0');
} catch (Throwable $e) {
    // Fall back to the safe default (migration off) when not migrated yet.
}
$panelMigrateEnabledSetting = $panelMigrateStatusValue === '1';
$cleanupEnabled = in_array(strtolower(trim($cleanupStatusValue)), ['on', 'oncleanup', '1', 'true', 'yes', 'enabled', 'active'], true);
$cleanupNotifyEnabled = !in_array(strtolower(trim($cleanupNotifyValue)), ['off', 'offcleanupnotify', '0', 'false', 'no', 'disabled'], true);

$miniappFeaturesStored = [];
try {
    $miniappFeaturesRow = db_fetch($pdo, "SELECT miniapp_features FROM setting LIMIT 1");
    $decoded = json_decode((string) ($miniappFeaturesRow['miniapp_features'] ?? ''), true);
    $miniappFeaturesStored = is_array($decoded) ? $decoded : [];
} catch (Throwable $e) {
    $miniappFeaturesStored = [];
}
$miniappFeaturesCurrent = array_merge($miniappFeatureDefaults, $miniappFeaturesStored);

$tab = $_GET['tab'] ?? 'appearance';

$themes = [
    'navy' => ['name' => $textbotlang['panel']['settingsThemeBlueSea'], 'desc' => $textbotlang['panel']['settingsThemeBlueSeaDesc'], 'c' => ['#0F172A', '#1E293B', '#06B6D4', '#22C55E'], 'dark' => true],
    'purple' => ['name' => $textbotlang['panel']['settingsThemeDreamPurple'], 'desc' => $textbotlang['panel']['settingsThemeDreamPurpleDesc'], 'c' => ['#180D2E', '#231545', '#A855F7', '#F43F5E'], 'dark' => true],
    'emerald' => ['name' => $textbotlang['panel']['settingsThemeEmeraldGreen'], 'desc' => $textbotlang['panel']['settingsThemeEmeraldGreenDesc'], 'c' => ['#0A1F1C', '#132E2A', '#10B981', '#84CC16'], 'dark' => true],
    'sunset' => ['name' => $textbotlang['panel']['settingsThemeWarmSunset'], 'desc' => $textbotlang['panel']['settingsThemeWarmSunsetDesc'], 'c' => ['#1A0D0D', '#2A1615', '#F97316', '#FBBF24'], 'dark' => true],
    'slate' => ['name' => $textbotlang['panel']['settingsThemeBlack'], 'desc' => $textbotlang['panel']['settingsThemeBlackDesc'], 'c' => ['#080808', '#141414', '#E2E8F0', '#22C55E'], 'dark' => true],
    'light' => ['name' => $textbotlang['panel']['settingsThemeLightWhite'], 'desc' => $textbotlang['panel']['settingsThemeLightWhiteDesc'], 'c' => ['#F1F5F9', '#FFFFFF', '#0891B2', '#16A34A'], 'dark' => false],
    'linen' => ['name' => $textbotlang['panel']['settingsThemeCreamPaper'], 'desc' => $textbotlang['panel']['settingsThemeCreamPaperDesc'], 'c' => ['#FAF7F2', '#FFFFFF', '#B87333', '#5D7C4A'], 'dark' => false],
    'mint' => ['name' => $textbotlang['panel']['settingsThemeMintGreen'], 'desc' => $textbotlang['panel']['settingsThemeMintGreenDesc'], 'c' => ['#F0FDF4', '#FFFFFF', '#166534', '#1D4ED8'], 'dark' => false],
    'lavender' => ['name' => $textbotlang['panel']['settingsThemeLavender'], 'desc' => $textbotlang['panel']['settingsThemeLavenderDesc'], 'c' => ['#FAF5FF', '#FFFFFF', '#6D28D9', '#15803D'], 'dark' => false],
];

$tabs = [
    'appearance' => ['icon' => 'settings', 'label' => $textbotlang['panel']['settingsTabAppearance']],
    'security' => ['icon' => 'block', 'label' => $textbotlang['panel']['settingsTabSecurity']],
    'system' => ['icon' => 'dashboard', 'label' => $textbotlang['panel']['settingsTabSystem']],
    'automation' => ['icon' => 'card', 'label' => 'Automation'],
];

$pageTitle = $textbotlang['panel']['settingsTitle'];
$activeNav = 'settings';
$showPageHead = false;
include __DIR__ . '/inc/layout_head.php';
?>

<div style="display:flex;gap:4px;margin-bottom:18px;background:var(--sf);border:1px solid var(--bd);border-radius:10px;padding:5px;overflow-x:auto"
    class="fade-up">
    <?php foreach ($tabs as $key => $tab_data): ?>
        <a href="?tab=<?= $key ?>"
            style="display:flex;align-items:center;gap:6px;padding:8px 14px;border-radius:7px;font-size:.82rem;font-weight:600;white-space:nowrap;flex-shrink:0;transition:all .15s;text-decoration:none;
                  <?= $tab === $key ? 'background:var(--ac);color:var(--btn-ac-text, #fff);box-shadow:0 0 14px var(--acg)' : 'color:var(--mute)' ?>">
            <?= icon($tab_data['icon'], 15) ?>     <?= $tab_data['label'] ?>
        </a>
    <?php endforeach; ?>
</div>

<?php if ($tab === 'appearance'): ?>

    <div class="card fade-up">
        <div class="card-head">
            <div>
                <div class="card-title"><?= $textbotlang['panel']['settingsHeading'] ?></div>
                <div class="card-subtitle"><?= $textbotlang['panel']['settingsAppearanceSection'] ?></div>
            </div>
        </div>
        <div class="card-body">
            <div
                style="font-size:.75rem;font-weight:700;color:var(--mute);letter-spacing:.08em;text-transform:uppercase;margin-bottom:10px">
                <?= $textbotlang['panel']['settingsThemeLabel'] ?></div>
            <div class="theme-grid" style="margin-bottom:20px">
                <?php foreach ($themes as $key => $theme):
                    if (!$theme['dark'])
                        continue; ?>
                    <div class="theme-card" data-tk="<?= $key ?>" onclick="pickTheme('<?= $key ?>')">
                        <div class="theme-preview">
                            <?php foreach ($theme['c'] as $color): ?>
                                <div style="background:<?= $color ?>"></div>
                            <?php endforeach; ?>
                        </div>
                        <div class="theme-name"><?= htmlspecialchars($theme['name']) ?></div>
                        <div class="theme-desc"><?= htmlspecialchars($theme['desc']) ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
            <div
                style="font-size:.75rem;font-weight:700;color:var(--mute);letter-spacing:.08em;text-transform:uppercase;margin-bottom:10px">
                <?= $textbotlang['panel']['settingsSecuritySection'] ?></div>
            <div class="theme-grid">
                <?php foreach ($themes as $key => $theme):
                    if ($theme['dark'])
                        continue; ?>
                    <div class="theme-card" data-tk="<?= $key ?>" onclick="pickTheme('<?= $key ?>')">
                        <div class="theme-preview" style="border:1px solid var(--bd)">
                            <?php foreach ($theme['c'] as $color): ?>
                                <div style="background:<?= $color ?>"></div>
                            <?php endforeach; ?>
                        </div>
                        <div class="theme-name"><?= htmlspecialchars($theme['name']) ?></div>
                        <div class="theme-desc"><?= htmlspecialchars($theme['desc']) ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <div class="card fade-up d1" style="margin-top:14px">
        <div class="card-head">
            <div>
                <div class="card-title"><?= $textbotlang['panel']['settingsCurrentPasswordLabel'] ?></div>
            </div>
        </div>
        <div class="card-body" style="display:flex;gap:10px;flex-wrap:wrap">
            <button onclick="setSidebarMode(false)" class="btn btn-ghost" id="modeExpanded"
                style="display:flex;flex-direction:column;align-items:center;gap:8px;padding:14px 20px;flex:1;min-width:120px">
                <svg width="44" height="32" viewBox="0 0 44 32" fill="none">
                    <rect x="0" y="0" width="13" height="32" rx="3" fill="var(--sf3)" />
                    <rect x="2" y="5" width="9" height="2" rx="1" fill="var(--ac)" />
                    <rect x="2" y="10" width="9" height="2" rx="1" fill="var(--bd)" />
                    <rect x="15" y="0" width="29" height="32" rx="3" fill="var(--sf3)" />
                </svg>
                <span style="font-size:.78rem;font-weight:600"><?= $textbotlang['panel']['settingsNewPasswordLabel'] ?></span>
            </button>
            <button onclick="setSidebarMode(true)" class="btn btn-ghost" id="modeCollapsed"
                style="display:flex;flex-direction:column;align-items:center;gap:8px;padding:14px 20px;flex:1;min-width:120px">
                <svg width="44" height="32" viewBox="0 0 44 32" fill="none">
                    <rect x="0" y="0" width="7" height="32" rx="3" fill="var(--sf3)" />
                    <rect x="2" y="5" width="3" height="2" rx="1" fill="var(--ac)" />
                    <rect x="2" y="10" width="3" height="2" rx="1" fill="var(--bd)" />
                    <rect x="9" y="0" width="35" height="32" rx="3" fill="var(--sf3)" />
                </svg>
                <span style="font-size:.78rem;font-weight:600"><?= $textbotlang['panel']['settingsConfirmPasswordLabel'] ?></span>
            </button>
        </div>
    </div>

<?php elseif ($tab === 'security'): ?>

    <div class="two-col">
        <div class="card fade-up">
            <div class="card-head">
                <div>
                    <div class="card-title"><?= $textbotlang['panel']['settingsChangePasswordBtn'] ?></div>
                    <div class="card-subtitle"><?= $textbotlang['panel']['settingsSystemSection'] ?></div>
                </div>
            </div>
            <form method="POST" class="card-body">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                <input type="hidden" name="action" value="change_password">
                <div style="display:flex;flex-direction:column;gap:14px">
                    <div class="field">
                        <label><?= $textbotlang['panel']['settingsSaveBtn'] ?></label>
                        <div style="position:relative">
                            <input type="password" name="current_password" id="pw1" class="input" required
                                autocomplete="current-password" style="padding-left:40px">
                            <button type="button" onclick="togglePw('pw1', this)"
                                style="position:absolute;left:10px;top:50%;transform:translateY(-50%);border:none;background:none;color:var(--dim);cursor:pointer">
                                <?= icon('eye', 16) ?>
                            </button>
                        </div>
                    </div>
                    <div class="field">
                        <label><?= $textbotlang['panel']['settingsCurrentPasswordPlaceholder'] ?></label>
                        <div style="position:relative">
                            <input type="password" name="new_password" id="pw2" class="input" minlength="6" required
                                autocomplete="new-password" style="padding-left:40px" oninput="checkPwStr(this.value)">
                            <button type="button" onclick="togglePw('pw2', this)"
                                style="position:absolute;left:10px;top:50%;transform:translateY(-50%);border:none;background:none;color:var(--dim);cursor:pointer">
                                <?= icon('eye', 16) ?>
                            </button>
                        </div>
                        <div style="height:4px;background:var(--sf3);border-radius:99px;margin-top:5px">
                            <div id="pwBar"
                                style="height:100%;width:0;border-radius:99px;transition:all .3s;background:var(--no)">
                            </div>
                        </div>
                        <span id="pwHint" class="field-hint"><?= $textbotlang['panel']['settingsNewPasswordPlaceholder'] ?></span>
                    </div>
                    <div class="field">
                        <label><?= $textbotlang['panel']['settingsConfirmPasswordPlaceholder'] ?></label>
                        <input type="password" name="confirm_password" class="input" required autocomplete="new-password">
                    </div>
                    <button type="submit" class="btn btn-primary"><?= icon('check', 14) ?> <?= $textbotlang['panel']['settingsPasswordStrengthLabel'] ?></button>
                </div>
            </form>
        </div>

        <div class="card fade-up d1" style="height:fit-content">
            <div class="card-head">
                <div>
                    <div class="card-title"><?= $textbotlang['panel']['settingsLogoutBtn'] ?></div>
                </div>
                <a href="logout.php" class="btn btn-no btn-sm"><?= icon('logout', 13) ?> <?= $textbotlang['panel']['settingsSystemInfoTitle'] ?></a>
            </div>
            <div class="kv-list">
                <div class="kv">
                    <span class="kv-key"><?= $textbotlang['panel']['settingsThemePreviewLabel'] ?></span>
                    <span class="kv-val"><?= htmlspecialchars($_SESSION['admin_user']) ?></span>
                </div>
                <div class="kv">
                    <span class="kv-key"><?= $textbotlang['panel']['settingsApplyThemeBtn'] ?></span>
                    <span class="kv-val">
                        <?= isset($_SESSION['login_time']) ? date('Y/m/d H:i:s', $_SESSION['login_time']) : '—' ?>
                    </span>
                </div>
                <div class="kv">
                    <span class="kv-key"><?= $textbotlang['panel']['settingsSidebarToggleLabel'] ?></span>
                    <span class="kv-val cm"><?= htmlspecialchars($_SERVER['REMOTE_ADDR'] ?? '—') ?></span>
                </div>
            </div>
        </div>
    </div>

    <div class="card fade-up d2" style="margin-top:14px">
        <div class="card-head">
            <div>
                <div class="card-title"><?= $textbotlang['panel']['settingsAllowedIpsTitle'] ?></div>
                <div class="card-subtitle"><?= $textbotlang['panel']['settingsAllowedIpsSubtitle'] ?></div>
            </div>
        </div>
        <form method="POST" class="card-body">
            <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
            <input type="hidden" name="action" value="save_allowed_ips">
            <div class="field" style="margin-bottom:14px">
                <label><?= $textbotlang['panel']['settingsAllowedIpsLabel'] ?></label>
                <textarea name="panel_allowed_ips" class="input" rows="4" dir="ltr"
                    placeholder="203.0.113.7, 10.0.0.0/8, 2001:db8::/32"><?= htmlspecialchars($panelAllowedIps) ?></textarea>
                <span class="field-hint"><?= $textbotlang['panel']['settingsAllowedIpsHint'] ?></span>
            </div>
            <div class="notice notice-warn" style="margin-bottom:14px"><?= $textbotlang['panel']['settingsAllowedIpsWarning'] ?></div>
            <button type="submit" class="btn btn-primary"><?= icon('check', 14) ?> <?= $textbotlang['panel']['settingsAllowedIpsSaveBtn'] ?></button>
        </form>
    </div>

<?php elseif ($tab === 'system'): ?>

    <div class="card fade-up">
        <div class="card-head">
            <div>
                <div class="card-title"><?= $textbotlang['panel']['settingsAboutPanelLabel'] ?></div>
            </div>
        </div>
        <div class="kv-list">
            <?php
            $dbVer = '—';
            try {
                $dbVer = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
            } catch (Exception $e) {
            }
            $sysInfo = [
                [$textbotlang['panel']['settingsPanelVersion'], 1.0],
                ['PHP', phpversion()],
                ['MySQL', $dbVer],
                [$textbotlang['panel']['settingsWebServer'], $_SERVER['SERVER_SOFTWARE'] ?? '—'],
                [$textbotlang['panel']['settingsCurrentAdmin'], $_SESSION['admin_user']],
                [$textbotlang['panel']['settingsServerTime'], date('Y/m/d H:i:s')],
                [$textbotlang['panel']['settingsPhpMemory'], ini_get('memory_limit')],
            ];
            foreach ($sysInfo as [$key, $value]):
                ?>
                <div class="kv">
                    <span class="kv-key"><?= $key ?></span>
                    <span class="kv-val cm" style="font-size:.78rem"><?= htmlspecialchars($value) ?></span>
                </div>
            <?php endforeach; ?>
            <div class="kv">
                <span class="kv-key"><?= $textbotlang['panel']['settingsReportIssue'] ?></span>
                <span class="kv-val cm" style="font-size:.78rem"><?= $textbotlang['panel']['settingsReportIssueLink'] ?></span>
            </div>
        </div>
    </div>

<?php elseif ($tab === 'automation'): ?>

    <div class="two-col">
        <div class="card fade-up">
            <div class="card-head">
                <div>
                    <div class="card-title">Discount codes</div>
                    <div class="card-subtitle">Update the expiry time and use limit of an existing code.</div>
                </div>
            </div>
            <form method="POST" class="card-body">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                <input type="hidden" name="action" value="save_discount">
                <div style="display:flex;flex-direction:column;gap:14px">
                    <div class="field">
                        <label>Discount code</label>
                        <input type="text" name="discount_code" class="input" dir="ltr" required
                            pattern="[A-Za-z0-9]+" placeholder="e.g. SAVE10">
                    </div>
                    <div class="field">
                        <label>Expiry time</label>
                        <input type="datetime-local" name="discount_time" class="input" dir="ltr">
                        <span class="field-hint">Leave empty (or 0) for a code that never expires.</span>
                    </div>
                    <div class="field">
                        <label>Use limit</label>
                        <input type="number" name="discount_limit" class="input" min="0" required>
                    </div>
                    <button type="submit" class="btn btn-primary"><?= icon('check', 14) ?> Save discount</button>
                </div>
            </form>
        </div>

        <div class="card fade-up d1" style="height:fit-content">
            <div class="card-head">
                <div>
                    <div class="card-title">Bot protection</div>
                    <div class="card-subtitle">Owner inactivity and card message protection.</div>
                </div>
            </div>
            <form method="POST" class="card-body">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                <input type="hidden" name="action" value="save_automation">
                <div class="field" style="margin-bottom:14px">
                    <label>Owner inactivity (days, 0 = off)</label>
                    <input type="number" name="owner_inactive_days" class="input" min="0" max="3650"
                        value="<?= (int) $ownerInactiveDays ?>">
                    <span class="field-hint">When exceeded, the bot is switched off once. It is never re-enabled
                        automatically.</span>
                </div>
                <div class="field" style="margin-bottom:14px">
                    <label style="display:flex;align-items:center;gap:8px;cursor:pointer">
                        <input type="checkbox" name="card_protect_content" value="1"
                            <?= $cardProtectContent === '1' ? 'checked' : '' ?>>
                        Protect card-number messages (no forwarding/saving)
                    </label>
                </div>
                <div class="field" style="margin-bottom:14px">
                    <label style="display:flex;align-items:center;gap:8px;cursor:pointer">
                        <input type="checkbox" name="browser_login_enabled" value="1"
                            <?= $browserLoginEnabled === '1' ? 'checked' : '' ?>>
                        Enable browser (Login Widget) login and the public catalog
                    </label>
                    <span class="field-hint">Off by default: when off, /api/widget_verify rejects and the public
                        catalog is closed; Telegram clients are unaffected either way.</span>
                </div>
                <div class="field" style="margin-bottom:14px">
                    <label>Browser login widget username</label>
                    <input type="text" name="browser_login_bot_username" class="input" dir="ltr"
                        maxlength="100" value="<?= htmlspecialchars($browserLoginBotUsername) ?>">
                    <span class="field-hint">Empty means "use the bot username from config".</span>
                </div>
                <div class="field" style="margin-bottom:14px">
                    <label><?= htmlspecialchars($textbotlang['panel']['settingsOidcClientIdLabel'] ?? 'Telegram OIDC Client ID') ?></label>
                    <input type="number" name="oidc_client_id" class="input" dir="ltr" min="0"
                        value="<?= htmlspecialchars($oidcClientId) ?>">
                    <span class="field-hint"><?= htmlspecialchars($textbotlang['panel']['settingsOidcHint'] ?? 'Register your Allowed URLs / Redirect URI https://bot.zalli.ir/app/ and Trusted Origin in BotFather → Login Widget. Signing: RS256.') ?></span>
                </div>
                <div class="field" style="margin-bottom:14px">
                    <label><?= htmlspecialchars($textbotlang['panel']['settingsOidcClientSecretLabel'] ?? 'Telegram OIDC Client Secret') ?></label>
                    <input type="password" name="oidc_client_secret" class="input" dir="ltr"
                        maxlength="200" value="<?= $oidcClientSecretSet ? '••••••' : '' ?>"
                        autocomplete="new-password">
                    <span class="field-hint"><?= htmlspecialchars($textbotlang['panel']['settingsOidcClientSecretHint'] ?? 'Stored server-side only; leaving the mask unchanged keeps the current secret.') ?></span>
                </div>
                <button type="submit" class="btn btn-primary"><?= icon('check', 14) ?> Save</button>
            </form>
        </div>
    </div>

    <div class="card fade-up d2" style="margin-top:14px">
        <div class="card-head">
            <div>
                <div class="card-title">Runtime switches</div>
                <div class="card-subtitle">Turn the main bot and PAYG settlement on or off. Administrators only.</div>
            </div>
        </div>
        <form method="POST" class="card-body">
            <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
            <input type="hidden" name="action" value="save_switches">
            <div class="field" style="margin-bottom:14px">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer">
                    <input type="checkbox" name="bot_enabled" value="1" <?= $botEnabled ? 'checked' : '' ?>>
                    Bot enabled (Bot_Status = botstatuson)
                </label>
                <span class="field-hint">The owner-inactivity job can switch the bot off. Re-enable it here.</span>
            </div>
            <div class="field" style="margin-bottom:14px">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer">
                    <input type="checkbox" name="payg_enabled" value="1" <?= $paygEnabled ? 'checked' : '' ?>>
                    PAYG settlement enabled (statuspayg = onpayg)
                </label>
                <span class="field-hint">Settles a representative's debt from their sales-bot customer wallets every 10 minutes.</span>
            </div>
            <button type="submit" class="btn btn-primary"><?= icon('check', 14) ?> Save switches</button>
        </form>
    </div>

    <div class="card fade-up d2" style="margin-top:14px">
        <div class="card-head"><div>
            <div class="card-title">Receipt OCR</div>
            <div class="card-subtitle">Read receipt photos with Tesseract and cross-compare them for duplicates. Off by default.</div>
        </div></div>
        <form method="POST" class="card-body">
            <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
            <input type="hidden" name="action" value="save_receipt_ocr">
            <div class="field" style="margin-bottom:14px">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer">
                    <input type="checkbox" name="ocr_enabled" value="1" <?= $ocrEnabled === '1' ? 'checked' : '' ?>>
                    Enable receipt OCR (requires the tesseract binary with fas + eng)
                </label>
                <span class="field-hint">Off by default. Install with <code>apt install tesseract-ocr tesseract-ocr-fas</code> first. Failure degrades to the existing fingerprint matching.</span>
            </div>
            <button type="submit" class="btn btn-primary"><?= icon('check', 14) ?> Save</button>
        </form>
    </div>

    <div class="card fade-up d2" style="margin-top:14px">
        <div class="card-head">
            <div>
                <div class="card-title">Mini app features</div>
                <div class="card-subtitle">Turn mini app features on or off for all users. Administrators only.</div>
            </div>
        </div>
        <form method="POST" class="card-body">
            <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
            <input type="hidden" name="action" value="save_miniapp_features">
            <?php foreach ($miniappFeatureDefinitions as $miniappFeatureKey => $miniappFeatureDefinition): ?>
                <div class="field" style="margin-bottom:14px">
                    <label style="display:flex;align-items:center;gap:8px;cursor:pointer">
                        <input type="checkbox" name="<?= htmlspecialchars($miniappFeatureKey) ?>" value="1"
                            <?= !empty($miniappFeaturesCurrent[$miniappFeatureKey]) ? 'checked' : '' ?>>
                        <?= htmlspecialchars($miniappFeatureDefinition['label']) ?>
                    </label>
                </div>
            <?php endforeach; ?>
            <span class="field-hint">delete_service and auto_renew are off by default. delete_service lets users permanently delete any of their own subscriptions (remaining days are lost, no refund, expired included). auto_renew lets users set up and manage automatic renewal of their subscriptions.</span>
            <button type="submit" class="btn btn-primary"><?= icon('check', 14) ?> Save mini app features</button>
        </form>
    </div>

    <div class="card fade-up d2" style="margin-top:14px">
        <div class="card-head">
            <div>
                <div class="card-title">Unused subscription cleanup</div>
                <div class="card-subtitle">Daily cron removes terminal subscriptions with no activity for the configured days. Administrators only.</div>
            </div>
        </div>
        <form method="POST" class="card-body">
            <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
            <input type="hidden" name="action" value="save_cleanup">
            <div class="field" style="margin-bottom:14px">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer">
                    <input type="checkbox" name="status_cleanup" value="1" <?= $cleanupEnabled ? 'checked' : '' ?>>
                    Enable cleanup (statuscleanup = oncleanup)
                </label>
                <span class="field-hint">Off by default. Active, on-hold and warned services are never touched.</span>
            </div>
            <div class="field" style="margin-bottom:14px">
                <label>Inactivity days before removal</label>
                <input type="number" name="cleanup_days" class="input" min="1" max="3650"
                    value="<?= (int) $cleanupDaysValue ?>">
                <span class="field-hint">Default 30. A subscription is only removed when its last activity is at least this old.</span>
            </div>
            <div class="field" style="margin-bottom:14px">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer">
                    <input type="checkbox" name="cleanup_notify" value="1" <?= $cleanupNotifyEnabled ? 'checked' : '' ?>>
                    Notify the customer once before removal
                </label>
            </div>
            <button type="submit" class="btn btn-primary"><?= icon('check', 14) ?> Save cleanup</button>
        </form>
    </div>

    <div class="card fade-up d2" style="margin-top:14px">
        <div class="card-head">
            <div>
                <div class="card-title"><?= htmlspecialchars($textbotlang['panel']['panelMigrateSettingTitle']) ?></div>
                <div class="card-subtitle"><?= htmlspecialchars($textbotlang['panel']['panelMigrateSubtitle']) ?></div>
            </div>
        </div>
        <form method="POST" class="card-body">
            <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
            <input type="hidden" name="action" value="save_panel_migrate">
            <div class="field" style="margin-bottom:14px">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer">
                    <input type="checkbox" name="panel_migrate_enabled" value="1" <?= $panelMigrateEnabledSetting ? 'checked' : '' ?>>
                    <?= htmlspecialchars($textbotlang['panel']['panelMigrateSettingLabel']) ?>
                </label>
                <span class="field-hint">Off by default. Administrators only; every migration POST is rejected while off.</span>
            </div>
            <button type="submit" class="btn btn-primary"><?= icon('check', 14) ?> Save</button>
        </form>
    </div>

    <div class="card fade-up d2" style="margin-top:14px">
        <div class="card-head">
            <div>
                <div class="card-title">Existing discount codes</div>
                <div class="card-subtitle">Latest 50 codes. The editor above updates every row with the same code.</div>
            </div>
        </div>
        <div class="tbl-wrap">
            <table class="tbl-xl">
                <thead>
                    <tr>
                        <th style="width:56px">#</th>
                        <th>Code</th>
                        <th>Expiry</th>
                        <th>Limit</th>
                        <th>Used</th>
                        <th>Type</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($discountCodes)): ?>
                        <tr>
                            <td colspan="6">
                                <div class="empty">
                                    <p>No discount codes found.</p>
                                </div>
                            </td>
                        </tr>
                    <?php else: foreach ($discountCodes as $discountRow): ?>
                        <tr>
                            <td class="cf"><?= (int) ($discountRow['id'] ?? 0) ?></td>
                            <td class="cm" dir="ltr"><?= htmlspecialchars((string) ($discountRow['codeDiscount'] ?? '')) ?></td>
                            <td><?= (int) ($discountRow['time'] ?? 0) > 0 ? safe_date((int) $discountRow['time'], 'Y/m/d H:i') : '—' ?></td>
                            <td class="cn"><?= (int) ($discountRow['limitDiscount'] ?? 0) ?></td>
                            <td class="cn"><?= (int) ($discountRow['usedDiscount'] ?? 0) ?></td>
                            <td class="cf"><?= htmlspecialchars((string) ($discountRow['type'] ?? '')) ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

<?php endif; ?>

<script src="js/settings.js"></script>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>