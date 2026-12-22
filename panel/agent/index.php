<?php
/**
 * Representative overview: own profile, sale limits, sales bot state, stats.
 * Everything is scoped to the session representative id.
 */

require_once __DIR__ . '/../inc/agent.php';
require_once __DIR__ . '/inc/layout.php';

$context = require_agent();
$repId = (string) $context['rep_id'];
$user = $context['user'];
$botsaz = $context['botsaz'];

$activeStatuses = agent_active_status_sql();
$limits = agent_sale_limits_get($repId, $pdo);

// The limits helper owns the reporting period; every figure below is for it.
$period = (string) ($limits['period'] ?? 'none');
if (!in_array($period, ['daily', 'monthly'], true)) {
    $period = 'none';
}
$turnover = (int) ($limits['current'] ?? 0);
$floor = (int) $limits['floor'];
$floorActive = (bool) $limits['floor_active'];
$belowFloor = (bool) $limits['below_floor'];

$orders = 0;
if ($period !== 'none') {
    [$start, $end] = sale_period_bounds($period);
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM invoice i
         JOIN botsaz b ON i.bottype = b.bot_token
         WHERE b.id_user = ? AND i.Status IN $activeStatuses
           AND i.time_sell BETWEEN ? AND ?"
    );
    $stmt->execute([$repId, (string) $start, (string) $end]);
    $orders = (int) $stmt->fetchColumn();
}

$stmt = $pdo->prepare(
    "SELECT COUNT(*) FROM invoice i
     JOIN botsaz b ON i.bottype = b.bot_token
     WHERE b.id_user = ? AND i.Status IN $activeStatuses"
);
$stmt->execute([$repId]);
$activeServices = (int) $stmt->fetchColumn();

$stmt = $pdo->prepare(
    'SELECT COUNT(DISTINCT i.id_user) FROM invoice i
     JOIN botsaz b ON i.bottype = b.bot_token
     WHERE b.id_user = ?'
);
$stmt->execute([$repId]);
$customerCount = (int) $stmt->fetchColumn();

$deposits = agent_deposit_totals($pdo, $repId);
$series = agent_sales_series($pdo, $repId);
$maxOrders = max(1, max(array_column($series, 'orders')));
$maxAmount = max(1, max(array_column($series, 'amount')));

$periodLabel = match ($period) {
    'daily' => agent_t('agentPeriodDaily'),
    'monthly' => agent_t('agentPeriodMonthly'),
    default => agent_t('agentPeriodNone'),
};
$remaining = $limits['remaining'];

agent_layout_head(agent_t('agentOverviewTitle'), 'overview', $context);
?>
<div class="page-head fade-up">
    <h1><?= agent_h(agent_t('agentOverviewTitle')) ?></h1>
    <p><?= agent_h(agent_t('agentOverviewLede')) ?></p>
</div>

<div class="stats fade-up">
    <div class="stat">
        <div class="stat-label"><?= agent_h(agent_t('agentStatBalance')) ?></div>
        <div class="stat-num"><?= number_format((int) ($user['Balance'] ?? 0)) ?></div>
        <div class="stat-meta"><?= agent_h(agent_t('agentUnitToman')) ?></div>
    </div>
    <div class="stat">
        <div class="stat-label"><?= agent_h(agent_t('agentStatExpire')) ?></div>
        <div class="stat-num" style="font-size:1.1rem"><?= safe_date($user['expire'] ?? null) ?></div>
        <div class="stat-meta"><?= agent_h(user_role_label((string) ($user['agent'] ?? 'f'))) ?></div>
    </div>
    <div class="stat">
        <div class="stat-label"><?= agent_h(agent_t('agentStatDiscount')) ?></div>
        <div class="stat-num"><?= (int) ($user['pricediscount'] ?? 0) ?><small>%</small></div>
        <div class="stat-meta"><?= agent_h(agent_t('agentStatMaxBuy')) ?>:
            <?= number_format((int) ($user['maxbuyagent'] ?? 0)) ?>
        </div>
    </div>
    <div class="stat ok">
        <div class="stat-label"><?= agent_h(agent_t('agentStatTurnover')) ?> · <?= agent_h($periodLabel) ?></div>
        <div class="stat-num"><?= number_format($turnover) ?></div>
        <div class="stat-meta"><?= agent_h(agent_t('agentStatOrders')) ?>: <?= number_format($orders) ?></div>
    </div>
</div>

<div class="stats fade-up">
    <div class="stat">
        <div class="stat-label"><?= agent_h(agent_t('agentStatActiveServices')) ?></div>
        <div class="stat-num"><?= number_format($activeServices) ?></div>
    </div>
    <div class="stat">
        <div class="stat-label"><?= agent_h(agent_t('agentStatCustomers')) ?></div>
        <div class="stat-num"><?= number_format($customerCount) ?></div>
    </div>
    <div class="stat">
        <div class="stat-label"><?= agent_h(agent_t('agentStatDepositsConfirmed')) ?></div>
        <div class="stat-num"><?= number_format($deposits['confirmed_sum']) ?></div>
        <div class="stat-meta"><?= agent_h(agent_t('agentUnitToman')) ?></div>
    </div>
    <div class="stat">
        <div class="stat-label"><?= agent_h(agent_t('agentStatDepositsPending')) ?></div>
        <div class="stat-num"><?= number_format($deposits['pending_sum']) ?></div>
        <div class="stat-meta"><?= number_format($deposits['pending_count']) ?> <?= agent_h(agent_t('agentStatPendingCount')) ?></div>
    </div>
</div>

<div class="card fade-up">
    <div class="toolbar">
        <div class="toolbar-title"><?= agent_h(agent_t('agentLimitsTitle')) ?></div>
    </div>
    <div class="tbl-wrap">
        <table class="tbl">
            <tbody>
                <tr>
                    <th><?= agent_h(agent_t('agentLimitMin')) ?></th>
                    <td><?= $limits['min'] > 0 ? number_format((int) $limits['min']) : '—' ?></td>
                    <th><?= agent_h(agent_t('agentLimitMax')) ?></th>
                    <td><?= $limits['max'] > 0 ? number_format((int) $limits['max']) : '—' ?></td>
                </tr>
                <tr>
                    <th><?= agent_h(agent_t('agentLimitPeriod')) ?></th>
                    <td><?= agent_h($periodLabel) ?></td>
                    <th><?= agent_h(agent_t('agentLimitCap')) ?></th>
                    <td><?= (int) $limits['cap'] > 0 ? number_format((int) $limits['cap']) : '—' ?></td>
                </tr>
                <tr>
                    <th><?= agent_h(agent_t('agentLimitCurrent')) ?></th>
                    <td><?= number_format((int) $limits['current']) ?></td>
                    <th><?= agent_h(agent_t('agentLimitRemaining')) ?></th>
                    <td><?= $remaining === null ? '—' : number_format((int) $remaining) ?></td>
                </tr>
                <tr>
                    <th><?= agent_h(agent_t('agentLimitFloor')) ?></th>
                    <td><?= $floor > 0 ? number_format($floor) : '—' ?></td>
                    <td colspan="2">
                        <?php if ($belowFloor): ?>
                            <span class="tag tag-warn"><?= agent_h(agent_t('agentFloorBelow')) ?></span>
                        <?php elseif (!$floorActive && $period === 'none'): ?>
                            <span class="tag tag-no"><?= agent_h(agent_t('agentFloorInactive')) ?></span>
                        <?php endif; ?>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</div>

<div class="card fade-up">
    <div class="toolbar">
        <div class="toolbar-title"><?= agent_h(agent_t('agentStatBot')) ?></div>
    </div>
    <div class="tbl-wrap">
        <table class="tbl">
            <tbody>
                <tr>
                    <th><?= agent_h(agent_t('agentStatBotUsername')) ?></th>
                    <td>
                        <?php if ($botsaz !== null && $botsaz['username'] !== ''): ?>
                            <span dir="ltr">@<?= agent_h($botsaz['username']) ?></span>
                        <?php else: ?>
                            <span class="tag tag-warn"><?= agent_h(agent_t('agentStatBotNone')) ?></span>
                        <?php endif; ?>
                    </td>
                    <th><?= agent_h(agent_t('agentStatWebhook')) ?></th>
                    <td>
                        <?php if ($botsaz !== null && $botsaz['webhook_configured']): ?>
                            <span class="tag tag-ok"><?= agent_h(agent_t('agentStatConfigured')) ?></span>
                        <?php else: ?>
                            <span class="tag tag-no"><?= agent_h(agent_t('agentStatNotConfigured')) ?></span>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <th><?= agent_h(agent_t('agentStatBotTime')) ?></th>
                    <td><?= safe_date($botsaz['time'] ?? null, 'Y/m/d H:i') ?></td>
                    <th><?= agent_h(agent_t('agentStatBotExists')) ?></th>
                    <td>
                        <span class="tag <?= $botsaz !== null ? 'tag-ok' : 'tag-no' ?>">
                            <?= agent_h($botsaz !== null ? agent_t('agentStatConfigured') : agent_t('agentStatBotNone')) ?>
                        </span>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</div>

<div class="card fade-up">
    <div class="toolbar">
        <div class="toolbar-title"><?= agent_h(agent_t('agentSeriesTitle')) ?></div>
    </div>
    <div class="tbl-wrap">
        <table class="tbl">
            <thead>
                <tr>
                    <th><?= agent_h(agent_t('agentSeriesDay')) ?></th>
                    <th><?= agent_h(agent_t('agentSeriesOrders')) ?></th>
                    <th><?= agent_h(agent_t('agentSeriesAmount')) ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($series as $day): ?>
                    <tr>
                        <td dir="ltr"><?= agent_h($day['date']) ?></td>
                        <td>
                            <div style="display:flex;align-items:center;gap:8px">
                                <div style="height:6px;width:<?= (int) round($day['orders'] / $maxOrders * 100) ?>%;max-width:120px;background:var(--ac);border-radius:99px"></div>
                                <span><?= number_format((int) $day['orders']) ?></span>
                            </div>
                        </td>
                        <td>
                            <div style="display:flex;align-items:center;gap:8px">
                                <div style="height:6px;width:<?= (int) round($day['amount'] / $maxAmount * 100) ?>%;max-width:120px;background:var(--ok);border-radius:99px"></div>
                                <span><?= number_format((int) $day['amount']) ?></span>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php agent_layout_foot(); ?>
