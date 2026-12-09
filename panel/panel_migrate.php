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
$pmMode = (string) ($_GET['mode'] ?? 'single');
$pmBulkFrom = trim((string) ($_POST['from_code'] ?? $_GET['from_code'] ?? ''));
$pmBulkTo = trim((string) ($_POST['to_code'] ?? $_GET['to_code'] ?? ''));
$pmBulkRebuild = isset($_POST['rebuild_from_invoice']) || isset($_GET['rebuild_from_invoice']);
$pmBulkSameServer = isset($_POST['same_server_confirmed']) || isset($_GET['same_server_confirmed']);
$pmBulkBatchId = trim((string) ($_POST['batch_id'] ?? $_GET['batch_id'] ?? ''));
$pmBulkNextCursor = trim((string) ($_POST['next_cursor'] ?? ''));
$pmBulkDry = null;
$pmBulkResults = [];
$pmBulkAutoRebuild = 0;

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
                $pmErrorText = $textbotlang['panel']['panelMigrateFailed'] . ' ' . panelMigrateReasonText((string) ($pmResult['reason'] ?? ''));
                if (!empty($pmResult['source_removed'])) {
                    $pmErrorText .= ' ' . $textbotlang['panel']['panelMigrateSourceRemovedWarning'];
                }
                flash('error', $pmErrorText);
            }
        }
        header('Location: panel_migrate.php?id_invoice=' . urlencode($pmInvoiceId) . '&target_code=' . urlencode($pmTargetCode));
        exit;
    } elseif (in_array($pmAction, ['bulk_dry_run', 'bulk_run', 'bulk_retry'], true)) {
        $pmMode = 'bulk';
        if (!$panelMigrateEnabled) {
            flash('error', $textbotlang['panel']['panelMigrateDisabled']);
            header('Location: panel_migrate.php?mode=bulk');
            exit;
        }
        $pmBulkMigrator = panelMigrateMakeMigrator($pdo);
        if ($pmAction === 'bulk_dry_run') {
            if ($pmBulkFrom !== '' && $pmBulkTo !== '') {
                $pmBulkDry = $pmBulkMigrator->bulkDryRun($pmBulkFrom, $pmBulkTo, $pmBulkRebuild);
            }
        } else {
            $pmBulkItems = [];
            if ($pmAction === 'bulk_retry') {
                try {
                    $pmAuditRows = db_fetchAll($pdo, "SELECT value FROM service_other WHERE type = 'panel_migrate' ORDER BY id ASC");
                } catch (Throwable $e) {
                    $pmAuditRows = [];
                }
                $pmLastByInvoice = [];
                foreach ($pmAuditRows as $pmAuditRow) {
                    $pmAuditData = json_decode((string) ($pmAuditRow['value'] ?? ''), true);
                    if (!is_array($pmAuditData) || (string) ($pmAuditData['batch'] ?? '') !== $pmBulkBatchId || $pmBulkBatchId === '') {
                        continue;
                    }
                    // Latest attempt per invoice wins, so a crashed 'started' row
                    // is retried just like a terminal failure.
                    $pmLastByInvoice[(string) ($pmAuditData['id_invoice'] ?? '')] = $pmAuditData;
                }
                $pmFailedByInvoice = [];
                foreach ($pmLastByInvoice as $pmLastId => $pmLastData) {
                    $pmLastPhase = (string) ($pmLastData['phase'] ?? '');
                    if ($pmLastPhase === 'done' || $pmLastPhase === 'done_source_orphan') {
                        continue;
                    }
                    $pmFailedByInvoice[$pmLastId] = [
                        'token' => (string) ($pmLastData['token'] ?? ''),
                        // R4: a failed confirmed same-server attempt that
                        // already removed the source user can only be retried
                        // from the invoice data (rebuild): the source read is
                        // dead. Auto-engage rebuild for these items below.
                        'rebuild' => !empty($pmLastData['source_removed']),
                    ];
                }
                $pmBulkAutoRebuild = 0;
                foreach ($pmFailedByInvoice as $pmFailedId => $pmFailedInfo) {
                    if ($pmFailedId !== '') {
                        $pmItemRebuild = $pmBulkRebuild || !empty($pmFailedInfo['rebuild']);
                        if ($pmItemRebuild && !$pmBulkRebuild) {
                            $pmBulkAutoRebuild++;
                        }
                        $pmBulkItems[] = [$pmFailedId, $pmFailedInfo['token'] !== '' ? $pmFailedInfo['token'] : bin2hex(random_bytes(16)), $pmItemRebuild];
                    }
                }
                $pmBulkNextCursor = '';
            } else {
                if ($pmBulkBatchId === '') {
                    $pmBulkBatchId = bin2hex(random_bytes(16));
                }
                $pmSrcName = '';
                try {
                    $pmSrcRow = db_fetch($pdo, "SELECT name_panel FROM marzban_panel WHERE code_panel = ? LIMIT 1", [$pmBulkFrom]);
                    $pmSrcName = (string) ($pmSrcRow['name_panel'] ?? '');
                } catch (Throwable $e) {
                    $pmSrcName = '';
                }
                $pmRows = [];
                if ($pmSrcName !== '') {
                    try {
                        $pmRows = db_fetchAll($pdo, "SELECT * FROM invoice WHERE Service_location = ? ORDER BY time_sell ASC, id_invoice ASC", [$pmSrcName]);
                    } catch (Throwable $e) {
                        $pmRows = [];
                    }
                }
                $pmStart = 0;
                if ($pmBulkNextCursor !== '') {
                    foreach ($pmRows as $pmIdx => $pmRow) {
                        if ((string) ($pmRow['id_invoice'] ?? '') === $pmBulkNextCursor) {
                            $pmStart = $pmIdx + 1;
                            break;
                        }
                    }
                }
                $pmRemainingRows = array_slice($pmRows, $pmStart);
                $pmBatchRows = array_slice($pmRemainingRows, 0, 20);
                $pmBulkNextCursor = (count($pmRemainingRows) > 20 && $pmBatchRows)
                    ? (string) ($pmBatchRows[count($pmBatchRows) - 1]['id_invoice'] ?? '')
                    : '';
                foreach ($pmBatchRows as $pmBatchRow) {
                    $pmBulkItems[] = [(string) ($pmBatchRow['id_invoice'] ?? ''), bin2hex(random_bytes(16)), $pmBulkRebuild];
                }
            }
            foreach ($pmBulkItems as [$pmItemId, $pmItemToken, $pmItemRebuild]) {
                $pmItemResult = $pmBulkMigrator->migrate($pmItemId, $pmBulkTo, (string) ($_SESSION['admin_user'] ?? ''), $pmItemToken, [
                    'rebuild_from_invoice' => $pmItemRebuild,
                    'same_server_confirmed' => $pmBulkSameServer,
                    'batch_id' => $pmBulkBatchId !== '' ? $pmBulkBatchId : null,
                ]);
                $pmBulkResults[] = [
                    'id_invoice' => $pmItemId,
                    'phase' => (string) ($pmItemResult['phase'] ?? ''),
                    'reason' => (string) ($pmItemResult['reason'] ?? ''),
                    'ok' => !empty($pmItemResult['ok']),
                ];
            }
            if ($pmBulkResults) {
                try {
                    $pmSettingRow = select("setting", "*");
                    $pmReportChannel = is_array($pmSettingRow) ? trim((string) ($pmSettingRow['Channel_Report'] ?? '')) : '';
                    if ($pmReportChannel !== '') {
                        $pmDoneCount = 0;
                        foreach ($pmBulkResults as $pmR) {
                            if (!empty($pmR['ok'])) {
                                $pmDoneCount++;
                            }
                        }
                        telegram('sendmessage', [
                            'chat_id' => $pmReportChannel,
                            'text' => 'panel_migrate batch ' . $pmBulkBatchId . ': done=' . $pmDoneCount . ' failed=' . (count($pmBulkResults) - $pmDoneCount),
                            'parse_mode' => 'HTML',
                        ]);
                    }
                } catch (Throwable $e) {
                    error_log('panel_migrate batch report failed: ' . $e->getMessage());
                }
            }
        }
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
$pmBulkSourcePanel = null;
if ($pmBulkFrom !== '') {
    foreach ($pmPanels as $pmPanelRow) {
        if ((string) ($pmPanelRow['code_panel'] ?? '') === $pmBulkFrom) {
            $pmBulkSourcePanel = $pmPanelRow;
            break;
        }
    }
}

include __DIR__ . '/inc/layout_head.php';
?>

<div style="display:flex;gap:4px;margin-bottom:18px;background:var(--sf);border:1px solid var(--bd);border-radius:10px;padding:5px" class="fade-up">
    <a href="panel_migrate.php?mode=single" style="display:flex;align-items:center;padding:8px 14px;border-radius:7px;font-size:.82rem;font-weight:600;text-decoration:none;<?= $pmMode !== 'bulk' ? 'background:var(--ac);color:var(--btn-ac-text, #fff)' : 'color:var(--mute)' ?>"><?= htmlspecialchars($textbotlang['panel']['panelMigrateSingle']) ?></a>
    <a href="panel_migrate.php?mode=bulk" style="display:flex;align-items:center;padding:8px 14px;border-radius:7px;font-size:.82rem;font-weight:600;text-decoration:none;<?= $pmMode === 'bulk' ? 'background:var(--ac);color:var(--btn-ac-text, #fff)' : 'color:var(--mute)' ?>"><?= htmlspecialchars($textbotlang['panel']['panelMigrateBulk']) ?></a>
</div>

<?php if ($pmMode !== 'bulk'): ?>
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
<?php endif; ?>

<?php if ($pmMode === 'bulk'): ?>
<div class="card fade-up">
    <div class="card-head">
        <div>
            <div class="card-title"><?= htmlspecialchars($textbotlang['panel']['panelMigrateBulk']) ?></div>
            <div class="card-subtitle"><?= htmlspecialchars($textbotlang['panel']['panelMigrateSubtitle']) ?></div>
        </div>
    </div>
    <?php if (!$panelMigrateEnabled): ?>
        <div class="card-body">
            <div class="notice notice-warn"><?= htmlspecialchars($textbotlang['panel']['panelMigrateDisabled']) ?></div>
        </div>
    <?php else: ?>
        <form method="POST" class="card-body" style="display:flex;flex-direction:column;gap:14px">
            <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
            <input type="hidden" name="batch_id" value="">
            <input type="hidden" name="next_cursor" value="">
            <div class="field">
                <label><?= htmlspecialchars($textbotlang['panel']['panelMigrateSourcePanel']) ?></label>
                <select name="from_code" class="select" required>
                    <option value="">—</option>
                    <?php foreach ($pmPanels as $pmPanelRow): ?>
                        <option value="<?= htmlspecialchars((string) ($pmPanelRow['code_panel'] ?? '')) ?>" <?= (string) ($pmPanelRow['code_panel'] ?? '') === $pmBulkFrom ? 'selected' : '' ?>>
                            <?= htmlspecialchars((string) ($pmPanelRow['name_panel'] ?? '')) ?> (<?= htmlspecialchars((string) ($pmPanelRow['type'] ?? '')) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label><?= htmlspecialchars($textbotlang['panel']['panelMigrateTargetPanel']) ?></label>
                <select name="to_code" class="select" required>
                    <option value="">—</option>
                    <?php foreach ($pmPanels as $pmPanelRow): ?>
                        <?php
                        if ($pmBulkSourcePanel !== null) {
                            if ((string) ($pmPanelRow['name_panel'] ?? '') === (string) ($pmBulkSourcePanel['name_panel'] ?? '')) {
                                continue;
                            }
                            [$pmBulkPairOk] = panelMigratePairAllowed($pmBulkSourcePanel, $pmPanelRow);
                            if (!$pmBulkPairOk) {
                                continue;
                            }
                        }
                        ?>
                        <option value="<?= htmlspecialchars((string) ($pmPanelRow['code_panel'] ?? '')) ?>" <?= (string) ($pmPanelRow['code_panel'] ?? '') === $pmBulkTo ? 'selected' : '' ?>>
                            <?= htmlspecialchars((string) ($pmPanelRow['name_panel'] ?? '')) ?> (<?= htmlspecialchars((string) ($pmPanelRow['type'] ?? '')) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer">
                    <input type="checkbox" name="rebuild_from_invoice" value="1" <?= $pmBulkRebuild ? 'checked' : '' ?>>
                    <?= htmlspecialchars($textbotlang['panel']['panelMigrateRebuildFromInvoice']) ?>
                </label>
            </div>
            <div class="field">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer">
                    <input type="checkbox" name="same_server_confirmed" value="1" <?= $pmBulkSameServer ? 'checked' : '' ?>>
                    <?= htmlspecialchars($textbotlang['panel']['panelMigrateSameServer']) ?>
                </label>
            </div>
            <div style="display:flex;gap:10px;flex-wrap:wrap">
                <button type="submit" name="action" value="bulk_dry_run" class="btn btn-ghost"><?= icon('search', 14) ?> <?= htmlspecialchars($textbotlang['panel']['panelMigrateDryRun']) ?></button>
                <button type="submit" name="action" value="bulk_run" class="btn btn-primary" onclick="return confirm('<?= htmlspecialchars(addslashes($textbotlang['panel']['panelMigrateConfirmText']), ENT_QUOTES, 'UTF-8') ?>')"><?= icon('check', 14) ?> <?= htmlspecialchars($textbotlang['panel']['panelMigrateRun']) ?></button>
            </div>
        </form>

        <?php if ($pmBulkDry !== null): ?>
            <div class="card-body" style="border-top:1px solid var(--bd)">
                <div class="kv-list">
                    <div class="kv"><span class="kv-key">eligible</span><span class="kv-val"><?= (int) ($pmBulkDry['eligible'] ?? 0) ?></span></div>
                    <div class="kv"><span class="kv-key">blocked_incompatible</span><span class="kv-val"><?= (int) ($pmBulkDry['blocked_incompatible'] ?? 0) ?></span></div>
                    <div class="kv"><span class="kv-key">blocked_status</span><span class="kv-val"><?= (int) ($pmBulkDry['blocked_status'] ?? 0) ?></span></div>
                    <div class="kv"><span class="kv-key">source_unreachable</span><span class="kv-val"><?= (int) ($pmBulkDry['source_unreachable'] ?? 0) ?></span></div>
                    <div class="kv"><span class="kv-key">duplicate_on_target</span><span class="kv-val"><?= (int) ($pmBulkDry['duplicate_on_target'] ?? 0) ?></span></div>
                </div>
                <?php if (!empty($pmBulkDry['items'])): ?>
                    <div class="tbl-wrap" style="margin-top:14px">
                        <table class="tbl-md">
                            <tbody>
                            <?php foreach ($pmBulkDry['items'] as $pmDryItem): ?>
                                <tr>
                                    <td class="cm"><?= htmlspecialchars((string) ($pmDryItem['id_invoice'] ?? '')) ?></td>
                                    <td class="cm"><?= htmlspecialchars((string) ($pmDryItem['username'] ?? '')) ?></td>
                                    <td><?= htmlspecialchars((string) ($pmDryItem['reason'] ?? '') === 'rebuild_from_invoice' ? $textbotlang['panel']['panelMigrateRebuildFromInvoice'] : panelMigrateReasonText((string) ($pmDryItem['reason'] ?? ''))) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if (!empty($pmBulkResults)): ?>
            <?php
            $pmBulkDone = 0;
            foreach ($pmBulkResults as $pmBulkR) {
                if (!empty($pmBulkR['ok'])) {
                    $pmBulkDone++;
                }
            }
            $pmBulkFailed = count($pmBulkResults) - $pmBulkDone;
            ?>
            <div class="card-body" style="border-top:1px solid var(--bd);display:flex;flex-direction:column;gap:14px">
                <div class="notice notice-ok"><?= htmlspecialchars(sprintf($textbotlang['panel']['panelMigrateBatchProgress'], $pmBulkDone)) ?> — batch <?= htmlspecialchars($pmBulkBatchId) ?></div>
                <div class="tbl-wrap">
                    <table class="tbl-md">
                        <tbody>
                        <?php foreach ($pmBulkResults as $pmBulkR): ?>
                            <tr>
                                <td class="cm"><?= htmlspecialchars((string) ($pmBulkR['id_invoice'] ?? '')) ?></td>
                                <td><?= htmlspecialchars((string) ($pmBulkR['phase'] ?? '')) ?></td>
                                <td><?= htmlspecialchars(panelMigrateReasonText((string) ($pmBulkR['reason'] ?? ''))) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($pmBulkAutoRebuild > 0): ?>
                    <div class="notice notice-warn"><?= htmlspecialchars($textbotlang['panel']['panelMigrateRetryRebuildNote'] ?? '') ?></div>
                <?php endif; ?>
                <?php if ($pmBulkNextCursor !== ''): ?>
                    <form method="POST" id="pmBulkContinue">
                        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                        <input type="hidden" name="action" value="bulk_run">
                        <input type="hidden" name="from_code" value="<?= htmlspecialchars($pmBulkFrom) ?>">
                        <input type="hidden" name="to_code" value="<?= htmlspecialchars($pmBulkTo) ?>">
                        <input type="hidden" name="batch_id" value="<?= htmlspecialchars($pmBulkBatchId) ?>">
                        <input type="hidden" name="next_cursor" value="<?= htmlspecialchars($pmBulkNextCursor) ?>">
                        <?php if ($pmBulkRebuild): ?><input type="hidden" name="rebuild_from_invoice" value="1"><?php endif; ?>
                        <?php if ($pmBulkSameServer): ?><input type="hidden" name="same_server_confirmed" value="1"><?php endif; ?>
                        <button type="submit" class="btn btn-primary"><?= htmlspecialchars($textbotlang['panel']['panelMigrateRunBatch']) ?></button>
                    </form>
                    <script>setTimeout(function(){ var f=document.getElementById('pmBulkContinue'); if(f){ f.submit(); } }, 800);</script>
                <?php endif; ?>
                <?php if ($pmBulkFailed > 0 && $pmBulkBatchId !== ''): ?>
                    <form method="POST">
                        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                        <input type="hidden" name="action" value="bulk_retry">
                        <input type="hidden" name="from_code" value="<?= htmlspecialchars($pmBulkFrom) ?>">
                        <input type="hidden" name="to_code" value="<?= htmlspecialchars($pmBulkTo) ?>">
                        <input type="hidden" name="batch_id" value="<?= htmlspecialchars($pmBulkBatchId) ?>">
                        <?php if ($pmBulkRebuild): ?><input type="hidden" name="rebuild_from_invoice" value="1"><?php endif; ?>
                        <?php if ($pmBulkSameServer): ?><input type="hidden" name="same_server_confirmed" value="1"><?php endif; ?>
                        <button type="submit" class="btn btn-ghost"><?= htmlspecialchars($textbotlang['panel']['panelMigrateRetryFailed']) ?></button>
                    </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
