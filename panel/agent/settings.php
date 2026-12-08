<?php
/**
 * Representative settings: naming prefix and base prices of the sales bot.
 *
 * The same validation as the mini app API is used here. Writes are blocked
 * when the agency has expired (read access stays available); all updates are
 * prepared statements scoped by the session representative id.
 */

require_once __DIR__ . '/../inc/agent.php';
require_once __DIR__ . '/inc/layout.php';

$context = require_agent();
$repId = (string) $context['rep_id'];
$user = $context['user'];
$botsaz = $context['botsaz'];
$expired = !empty($context['expired']);

$formError = '';
$setting = $botsaz !== null ? agent_setting_decode($botsaz['setting']) : [];
$prices = agent_prices_public($setting);
$nameValue = (string) ($user['namecustom'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check_post();

    $form = is_string($_POST['form'] ?? null) ? $_POST['form'] : '';

    if ($form === 'naming') {
        $name = is_string($_POST['namecustom'] ?? null) ? trim($_POST['namecustom']) : '';
        $nameValue = $name;

        if ($expired) {
            $formError = agent_t('agentSettingsExpired');
        } elseif (strcasecmp($name, 'none') === 0) {
            $formError = agent_t('agentSettingsNameReserved');
        } elseif (!agent_namecustom_valid($name)) {
            $formError = agent_t('agentSettingsInvalidName');
        } else {
            db_query($pdo, 'UPDATE user SET namecustom = ? WHERE id = ?', [$name, $repId]);
            flash('success', agent_t('agentSettingsSaved'));
            header('Location: settings.php');
            exit;
        }
    } elseif ($form === 'prices') {
        if ($expired) {
            $formError = agent_t('agentSettingsExpired');
        } elseif ($botsaz === null) {
            $formError = agent_t('agentSettingsNoBot');
        } else {
            $updates = [];
            foreach (agent_price_keys() as $key) {
                if (!array_key_exists($key, $_POST)) {
                    continue;
                }
                $raw = is_string($_POST[$key]) ? trim($_POST[$key]) : $_POST[$key];
                // An empty field means "leave this price unchanged".
                if ($raw === '') {
                    continue;
                }
                $value = agent_price_value($raw);
                if ($value === null) {
                    $formError = agent_t('agentSettingsPriceInvalid');
                    break;
                }
                $updates[$key] = $value;
            }

            if ($formError === '' && $updates === []) {
                $formError = agent_t('agentSettingsNothing');
            }
            if ($formError === '') {
                // Lock the row and merge into the fresh JSON so a concurrent
                // bot/mini-app update of another key is never overwritten.
                $pdo->beginTransaction();
                try {
                    $stmt = $pdo->prepare('SELECT id, setting FROM botsaz WHERE id_user = ? ORDER BY id LIMIT 1 FOR UPDATE');
                    $stmt->execute([$repId]);
                    $lockedRow = $stmt->fetch(PDO::FETCH_ASSOC);
                    $lockedSetting = is_array($lockedRow) ? agent_setting_decode($lockedRow['setting'] ?? '') : [];
                    $merged = agent_prices_merge($lockedSetting, $updates);
                    $belowMin = agent_price_below_min($merged);
                    $encoded = $belowMin ? false : json_encode($merged, JSON_UNESCAPED_UNICODE);

                    if (!is_array($lockedRow)) {
                        $pdo->rollBack();
                        $formError = agent_t('agentSettingsNoBot');
                    } elseif ($encoded === false) {
                        $pdo->rollBack();
                        $formError = $belowMin
                            ? agent_t('agentSettingsPriceBelowMin')
                            : agent_t('agentSettingsPriceInvalid');
                    } else {
                        // Update only the single locked row of this rep, never
                        // every botsaz row that shares id_user.
                        $stmt = $pdo->prepare('UPDATE botsaz SET setting = ? WHERE id = ?');
                        $stmt->execute([$encoded, $lockedRow['id']]);
                        if ($stmt->rowCount() < 1) {
                            $pdo->rollBack();
                            $formError = agent_t('agentSettingsNothing');
                        } else {
                            $pdo->commit();
                            flash('success', agent_t('agentSettingsPricesSaved'));
                            header('Location: settings.php');
                            exit;
                        }
                    }
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('agent settings update failed: ' . $e->getMessage());
                    $formError = agent_t('agentSettingsPriceInvalid');
                }
            }

            // Keep what the user typed in the form after a validation error.
            foreach (agent_price_keys() as $key) {
                if (isset($updates[$key])) {
                    $prices[$key] = $updates[$key];
                }
            }
        }
    }
}

agent_layout_head(agent_t('agentSettingsTitle'), 'settings', $context);
?>
<div class="page-head fade-up">
    <h1><?= agent_h(agent_t('agentSettingsTitle')) ?></h1>
    <p><?= agent_h(agent_t('agentSettingsLede')) ?></p>
</div>

<?php if ($formError !== ''): ?>
    <div class="notice notice-no"><?= agent_h($formError) ?></div>
<?php endif; ?>

<div class="card fade-up">
    <div class="toolbar">
        <div class="toolbar-title"><?= agent_h(agent_t('agentSettingsNaming')) ?></div>
    </div>
    <form method="POST" style="padding:18px;display:flex;flex-direction:column;gap:12px">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="form" value="naming">
        <div class="field">
            <label for="namecustom"><?= agent_h(agent_t('agentSettingsNaming')) ?></label>
            <input type="text" id="namecustom" name="namecustom" class="input" maxlength="33"
                value="<?= agent_h($nameValue) ?>" <?= $expired ? 'disabled' : '' ?> required>
            <div class="cf" style="font-size:.75rem;margin-top:6px"><?= agent_h(agent_t('agentSettingsNamingHint')) ?></div>
        </div>
        <div>
            <button type="submit" class="btn btn-primary" <?= $expired ? 'disabled' : '' ?>>
                <?= agent_h(agent_t('agentSettingsSave')) ?>
            </button>
        </div>
    </form>
</div>

<div class="card fade-up">
    <div class="toolbar">
        <div class="toolbar-title"><?= agent_h(agent_t('agentSettingsPrices')) ?></div>
    </div>
    <?php if ($botsaz === null): ?>
        <div style="padding:18px">
            <div class="notice notice-warn"><?= agent_h(agent_t('agentSettingsNoBot')) ?></div>
        </div>
    <?php else: ?>
        <form method="POST" style="padding:18px;display:flex;flex-direction:column;gap:12px">
            <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
            <input type="hidden" name="form" value="prices">
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px">
                <div class="field">
                    <label for="pricevolume"><?= agent_h(agent_t('agentSettingsPriceVolume')) ?></label>
                    <input type="number" min="0" step="1" id="pricevolume" name="pricevolume" class="input"
                        value="<?= (int) $prices['pricevolume'] ?>" <?= $expired ? 'disabled' : '' ?>>
                </div>
                <div class="field">
                    <label for="pricetime"><?= agent_h(agent_t('agentSettingsPriceTime')) ?></label>
                    <input type="number" min="0" step="1" id="pricetime" name="pricetime" class="input"
                        value="<?= (int) $prices['pricetime'] ?>" <?= $expired ? 'disabled' : '' ?>>
                </div>
                <div class="field">
                    <label for="minpricevolume"><?= agent_h(agent_t('agentSettingsMinPriceVolume')) ?></label>
                    <input type="number" min="0" step="1" id="minpricevolume" name="minpricevolume" class="input"
                        value="<?= (int) $prices['minpricevolume'] ?>" <?= $expired ? 'disabled' : '' ?>>
                </div>
                <div class="field">
                    <label for="minpricetime"><?= agent_h(agent_t('agentSettingsMinPriceTime')) ?></label>
                    <input type="number" min="0" step="1" id="minpricetime" name="minpricetime" class="input"
                        value="<?= (int) $prices['minpricetime'] ?>" <?= $expired ? 'disabled' : '' ?>>
                </div>
            </div>
            <div>
                <button type="submit" class="btn btn-primary" <?= $expired ? 'disabled' : '' ?>>
                    <?= agent_h(agent_t('agentSettingsSave')) ?>
                </button>
            </div>
        </form>
    <?php endif; ?>
</div>
<?php agent_layout_foot(); ?>
