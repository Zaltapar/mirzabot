<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_auth();
require_once dirname(__DIR__) . '/panels.php';
require_once dirname(__DIR__) . '/panels/PanelMigrator.php';
if (!function_exists('sendmessage')) {
    require_once dirname(__DIR__) . '/botapi.php';
}

$pageTitle = $textbotlang['panel']['panelMigrateTitle'];
$pageLede = $textbotlang['panel']['panelMigrateSubtitle'];
$activeNav = 'panel_migrate';

function panelMigrateToggleEnabled(PDO $pdo): bool
{
    try {
        $row = db_fetch($pdo, "SELECT panel_migrate_status FROM setting LIMIT 1");
        return ($row['panel_migrate_status'] ?? '0') === '1';
    } catch (Throwable $e) {
        return false;
    }
}

function panelMigrateReasonText(string $reason): string
{
    global $textbotlang;
    $map = [
        'incompatible_pair' => 'panelMigrateReasonIncompatiblePair',
        'manualsale_blocked' => 'panelMigrateReasonManualsaleBlocked',
        'unsupported_type' => 'panelMigrateReasonUnsupportedType',
        'target_no_inbounds' => 'panelMigrateReasonTargetNoInbounds',
        'target_disabled' => 'panelMigrateReasonTargetDisabled',
        'source_unreadable' => 'panelMigrateReasonSourceUnreadable',
        'duplicate_on_target' => 'panelMigrateReasonDuplicateOnTarget',
        'on_hold_blocked' => 'panelMigrateReasonOnHoldBlocked',
        'status_blocked' => 'panelMigrateReasonStatusBlocked',
        'same_server_requires_confirm' => 'panelMigrateReasonSameServerRequiresConfirm',
        'in_progress' => 'panelMigrateInProgress',
    ];
    $key = $map[$reason] ?? null;
    return $key !== null ? (string) ($textbotlang['panel'][$key] ?? '') : (string) ($textbotlang['panel']['panelMigrateFailed'] ?? 'Migration failed.');
}

function panelMigrateMakeMigrator(PDO $pdo): PanelMigrator
{
    $notifier = static function (array $payload) use ($pdo): void {
        try {
            $lang = 'fa';
            if (!empty($payload['id_user'])) {
                $userRow = select("user", "lang", "id", $payload['id_user'], "select");
                if (is_array($userRow) && !empty($userRow['lang']) && is_file(dirname(__DIR__) . '/lang/' . $userRow['lang'] . '.php')) {
                    $lang = (string) $userRow['lang'];
                }
            }
            $texts = languagechange(dirname(__DIR__), $lang);
            $template = (string) ($texts['users']['panelMigrated']['notice'] ?? '');
            if ($template !== '' && !empty($payload['id_user'])) {
                $remaining = !empty($payload['remaining_bytes'])
                    ? formatBytes((int) $payload['remaining_bytes'])
                    : (string) ($texts['common']['labels']['unlimitedShort'] ?? '—');
                $expiry = !empty($payload['expire']) ? locale_date((int) $payload['expire']) : (string) ($texts['users']['status']['unlimited'] ?? '—');
                $message = sprintf($template, (string) ($payload['to_panel'] ?? ''), $remaining, $expiry, (string) ($payload['subscription_url'] ?? ''));
                sendmessage($payload['id_user'], $message, null, 'HTML');
            }
            $settingRow = select("setting", "*");
            $reportChannel = is_array($settingRow) ? trim((string) ($settingRow['Channel_Report'] ?? '')) : '';
            if ($reportChannel !== '') {
                $panelTexts = languagechange(dirname(__DIR__), 'fa');
                $reportTemplate = (string) ($panelTexts['panel']['panelMigrateReportLine'] ?? '');
                if ($reportTemplate !== '') {
                    $remaining = !empty($payload['remaining_bytes']) ? formatBytes((int) $payload['remaining_bytes']) : '—';
                    $expiry = !empty($payload['expire']) ? date('Y/m/d', (int) $payload['expire']) : '—';
                    telegram('sendmessage', [
                        'chat_id' => $reportChannel,
                        'text' => sprintf($reportTemplate, (string) ($payload['username'] ?? ''), (string) ($payload['to_panel'] ?? ''), $remaining, $expiry),
                        'parse_mode' => 'HTML',
                    ]);
                }
            }
        } catch (Throwable $e) {
            error_log('panel_migrate notify failed: ' . $e->getMessage());
        }
    };

    return new PanelMigrator(new ManagePanel(), $pdo, static function ($message): void {
        error_log(is_string($message) ? $message : 'panel_migrate');
    }, $notifier);
}

$panelMigrateEnabled = panelMigrateToggleEnabled($pdo);

// Single-mode POST: toggle and CSRF are enforced server-side before any
// engine call; UI hiding is never the gate.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check_post();
    $pmAction = (string) ($_POST['action'] ?? '');
    if ($pmAction === 'migrate') {
        $pmInvoiceId = trim((string) ($_POST['id_invoice'] ?? ''));
        $pmTargetCode = trim((string) ($_POST['target_code'] ?? ''));
        if (!$panelMigrateEnabled) {
            flash('error', $textbotlang['panel']['panelMigrateDisabled']);
        } elseif ($pmInvoiceId === '' || $pmTargetCode === '') {
            flash('error', $textbotlang['panel']['panelMigrateFailed']);
        } else {
            $pmToken = bin2hex(random_bytes(16));
            $pmMigrator = panelMigrateMakeMigrator($pdo);
            $pmResult = $pmMigrator->migrate($pmInvoiceId, $pmTargetCode, (string) ($_SESSION['admin_user'] ?? ''), $pmToken, [
                'same_server_confirmed' => isset($_POST['same_server_confirmed']),
            ]);
            if (!empty($pmResult['ok']) && ($pmResult['phase'] ?? '') === 'done') {
                flash('success', $textbotlang['panel']['panelMigrateDone']);
            } elseif (!empty($pmResult['ok'])) {
                flash('warning', $textbotlang['panel']['panelMigrateDoneSourceOrphan']);
            } else {
                flash('error', $textbotlang['panel']['panelMigrateFailed'] . ' ' . panelMigrateReasonText((string) ($pmResult['reason'] ?? '')));
            }
        }
        header('Location: panel_migrate.php?id_invoice=' . urlencode($pmInvoiceId) . '&target_code=' . urlencode($pmTargetCode));
        exit;
    }
}

$pmInvoiceId = trim((string) ($_GET['id_invoice'] ?? ''));
$pmTargetCode = trim((string) ($_GET['target_code'] ?? ''));
$pmInvoice = null;
$pmSourcePanel = null;
$pmPreview = null;
$pmPanels = [];
try {
    $pmPanels = db_fetchAll($pdo, "SELECT * FROM marzban_panel ORDER BY display_order ASC, id ASC");
} catch (Throwable $e) {
    $pmPanels = [];
}
if ($pmInvoiceId !== '') {
    try {
        $pmInvoice = db_fetch($pdo, "SELECT * FROM invoice WHERE id_invoice = ? LIMIT 1", [$pmInvoiceId]);
    } catch (Throwable $e) {
        $pmInvoice = null;
    }
    if ($pmInvoice !== null) {
        foreach ($pmPanels as $pmPanelRow) {
            if ((string) ($pmPanelRow['name_panel'] ?? '') === (string) ($pmInvoice['Service_location'] ?? '')) {
                $pmSourcePanel = $pmPanelRow;
                break;
            }
        }
    }
}
if ($panelMigrateEnabled && $pmInvoice !== null && $pmTargetCode !== '') {
    $pmPreview = panelMigrateMakeMigrator($pdo)->preview($pmInvoiceId, $pmTargetCode);
}

include __DIR__ . '/inc/layout_head.php';
?>

<div class="card fade-up">
    <div class="card-head">
        <div>
            <div class="card-title"><?= htmlspecialchars($textbotlang['panel']['panelMigrateSingle']) ?></div>
            <div class="card-subtitle"><?= htmlspecialchars($textbotlang['panel']['panelMigrateSubtitle']) ?></div>
        </div>
    </div>
    <?php if (!$panelMigrateEnabled): ?>
        <div class="card-body">
            <div class="notice notice-warn"><?= htmlspecialchars($textbotlang['panel']['panelMigrateDisabled']) ?></div>
        </div>
    <?php else: ?>
        <form method="GET" class="card-body" style="display:flex;flex-direction:column;gap:14px">
            <div class="field">
                <label><?= htmlspecialchars($textbotlang['panel']['panelMigrateInvoiceLabel']) ?></label>
                <input type="text" name="id_invoice" class="input" dir="ltr" required value="<?= htmlspecialchars($pmInvoiceId) ?>">
            </div>
            <div class="field">
                <label><?= htmlspecialchars($textbotlang['panel']['panelMigrateTargetPanel']) ?></label>
                <select name="target_code" class="select" required>
                    <option value="">—</option>
                    <?php foreach ($pmPanels as $pmPanelRow): ?>
                        <?php
                        if ($pmSourcePanel !== null && (string) ($pmPanelRow['name_panel'] ?? '') === (string) ($pmSourcePanel['name_panel'] ?? '')) {
                            continue;
                        }
                        if ($pmSourcePanel !== null) {
                            [$pmPairOk] = panelMigratePairAllowed($pmSourcePanel, $pmPanelRow);
                            if (!$pmPairOk) {
                                continue;
                            }
                        }
                        $pmSelected = (string) ($pmPanelRow['code_panel'] ?? '') === $pmTargetCode ? 'selected' : '';
                        ?>
                        <option value="<?= htmlspecialchars((string) ($pmPanelRow['code_panel'] ?? '')) ?>" <?= $pmSelected ?>>
                            <?= htmlspecialchars((string) ($pmPanelRow['name_panel'] ?? '')) ?> (<?= htmlspecialchars((string) ($pmPanelRow['type'] ?? '')) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <button type="submit" class="btn btn-ghost"><?= icon('search', 14) ?> <?= htmlspecialchars($textbotlang['panel']['panelMigrateDryRun']) ?></button>
            </div>
        </form>

        <?php if ($pmInvoice !== null && $pmPreview !== null): ?>
            <div class="card-body" style="border-top:1px solid var(--bd);display:flex;flex-direction:column;gap:14px">
                <div class="kv-list">
                    <div class="kv"><span class="kv-key"><?= htmlspecialchars($textbotlang['panel']['panelMigratePreviewUsername']) ?></span><span class="kv-val cm"><?= htmlspecialchars((string) ($pmPreview['username'] ?? $pmInvoice['username'] ?? '')) ?></span></div>
                    <div class="kv"><span class="kv-key"><?= htmlspecialchars($textbotlang['panel']['panelMigrateSourcePanel']) ?></span><span class="kv-val"><?= htmlspecialchars((string) ($pmInvoice['Service_location'] ?? '')) ?></span></div>
                    <div class="kv"><span class="kv-key"><?= htmlspecialchars($textbotlang['panel']['panelMigratePreviewSourceStatus']) ?></span><span class="kv-val"><?= htmlspecialchars((string) ($pmPreview['source_status'] ?? '—')) ?></span></div>
                    <div class="kv"><span class="kv-key"><?= htmlspecialchars($textbotlang['panel']['panelMigratePreviewRemainingVolume']) ?></span><span class="kv-val"><?= !empty($pmPreview['remaining_bytes']) ? htmlspecialchars(formatBytes((int) $pmPreview['remaining_bytes'])) : '—' ?></span></div>
                    <div class="kv"><span class="kv-key"><?= htmlspecialchars($textbotlang['panel']['panelMigratePreviewExpiry']) ?></span><span class="kv-val"><?= !empty($pmPreview['expire']) ? htmlspecialchars(safe_date((int) $pmPreview['expire'], 'Y/m/d H:i')) : '—' ?></span></div>
                    <div class="kv"><span class="kv-key"><?= htmlspecialchars($textbotlang['panel']['panelMigratePreviewTargetProduct']) ?></span><span class="kv-val cm"><?= htmlspecialchars((string) ($pmPreview['target_product_code'] ?? '—')) ?></span></div>
                </div>
                <?php if (empty($pmPreview['ok'])): ?>
                    <div class="notice notice-no"><?= htmlspecialchars(panelMigrateReasonText((string) ($pmPreview['reason'] ?? ''))) ?></div>
                <?php else: ?>
                    <div class="notice notice-warn"><?= htmlspecialchars($textbotlang['panel']['panelMigrateConfirmText']) ?></div>
                    <form method="POST" style="display:flex;flex-direction:column;gap:12px" onsubmit="return confirm('<?= htmlspecialchars(addslashes($textbotlang['panel']['panelMigrateConfirmText']), ENT_QUOTES, 'UTF-8') ?>')">
                        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                        <input type="hidden" name="action" value="migrate">
                        <input type="hidden" name="id_invoice" value="<?= htmlspecialchars($pmInvoiceId) ?>">
                        <input type="hidden" name="target_code" value="<?= htmlspecialchars($pmTargetCode) ?>">
                        <?php if (!empty($pmPreview['same_url_diff_type'])): ?>
                            <div class="field">
                                <label style="display:flex;align-items:center;gap:8px;cursor:pointer">
                                    <input type="checkbox" name="same_server_confirmed" value="1" required>
                                    <?= htmlspecialchars($textbotlang['panel']['panelMigrateSameServer']) ?>
                                </label>
                            </div>
                        <?php endif; ?>
                        <div>
                            <button type="submit" class="btn btn-primary"><?= icon('check', 14) ?> <?= htmlspecialchars($textbotlang['panel']['panelMigrateConfirm']) ?></button>
                        </div>
                    </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
