<?php
/**
 * Representative deposits: payment rows attributed to the representative's
 * sales bot, with confirmed/pending totals.
 */

require_once __DIR__ . '/../inc/agent.php';
require_once __DIR__ . '/inc/layout.php';

$context = require_agent();
$repId = (string) $context['rep_id'];

$page = is_scalar($_GET['page'] ?? null) ? max(1, (int) $_GET['page']) : 1;
$perPage = 25;

$total = 0;
$items = [];
$totals = agent_deposit_totals($pdo, $repId);

// The join on botsaz is the ownership boundary: only the caller's own
// sales-bot payments can match, and no token is read into this page.
$stmt = $pdo->prepare(
    'SELECT COUNT(*) FROM Payment_report p
     JOIN botsaz b ON p.bottype = b.bot_token
     WHERE b.id_user = ?'
);
$stmt->execute([$repId]);
$total = (int) $stmt->fetchColumn();

$totalPages = max(1, (int) ceil($total / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$stmt = $pdo->prepare(
    'SELECT p.id_order, p.price, p.payment_Status, p.time, p.Payment_Method
     FROM Payment_report p
     JOIN botsaz b ON p.bottype = b.bot_token
     WHERE b.id_user = :rep_id
     ORDER BY p.id DESC LIMIT :limit OFFSET :offset'
);
$stmt->bindValue(':rep_id', $repId, PDO::PARAM_STR);
$stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();

foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    // Explicit whitelist: bottype/token never reaches the page.
    $items[] = [
        'id_order' => (string) ($row['id_order'] ?? ''),
        'price' => (int) ($row['price'] ?? 0),
        'payment_Status' => (string) ($row['payment_Status'] ?? ''),
        'time' => (string) ($row['time'] ?? ''),
        'Payment_Method' => (string) ($row['Payment_Method'] ?? ''),
    ];
}

$statusTag = static function (string $status): string {
    return match ($status) {
        'paid' => 'tag-ok',
        'waiting', 'Unpaid' => 'tag-warn',
        default => 'tag-plain',
    };
};

agent_layout_head(agent_t('agentDepositsTitle'), 'deposits', $context);
?>
<div class="page-head fade-up">
    <h1><?= agent_h(agent_t('agentDepositsTitle')) ?></h1>
    <p><?= agent_h(agent_t('agentDepositsLede')) ?></p>
</div>

<div class="stats fade-up">
    <div class="stat ok">
        <div class="stat-label"><?= agent_h(agent_t('agentDepositConfirmed')) ?></div>
        <div class="stat-num"><?= number_format($totals['confirmed_sum']) ?></div>
        <div class="stat-meta"><?= agent_h(agent_t('agentUnitToman')) ?></div>
    </div>
    <div class="stat">
        <div class="stat-label"><?= agent_h(agent_t('agentDepositPendingCount')) ?></div>
        <div class="stat-num"><?= number_format($totals['pending_count']) ?></div>
    </div>
    <div class="stat">
        <div class="stat-label"><?= agent_h(agent_t('agentDepositPendingSum')) ?></div>
        <div class="stat-num"><?= number_format($totals['pending_sum']) ?></div>
        <div class="stat-meta"><?= agent_h(agent_t('agentUnitToman')) ?></div>
    </div>
</div>

<div class="card fade-up">
    <div class="toolbar">
        <div class="toolbar-title"><?= agent_h(agent_t('agentDepositsTitle')) ?> <small>(<?= number_format($total) ?>)</small></div>
    </div>
    <div class="tbl-wrap">
        <table class="tbl">
            <thead>
                <tr>
                    <th><?= agent_h(agent_t('agentColOrder')) ?></th>
                    <th><?= agent_h(agent_t('agentColAmount')) ?></th>
                    <th><?= agent_h(agent_t('agentColStatus')) ?></th>
                    <th><?= agent_h(agent_t('agentColMethod')) ?></th>
                    <th><?= agent_h(agent_t('agentColDate')) ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$items): ?>
                    <tr>
                        <td colspan="5" class="cf" style="text-align:center;padding:24px">
                            <?= agent_h(agent_t('agentDepositsEmpty')) ?>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($items as $item): ?>
                        <tr>
                            <td dir="ltr" class="cn"><?= agent_h($item['id_order']) ?></td>
                            <td class="cn"><?= number_format($item['price']) ?></td>
                            <td><span class="tag <?= $statusTag($item['payment_Status']) ?>"><?= agent_h($item['payment_Status'] !== '' ? $item['payment_Status'] : '—') ?></span></td>
                            <td><?= agent_h($item['Payment_Method'] !== '' ? $item['Payment_Method'] : '—') ?></td>
                            <td class="cf"><?= agent_h($item['time']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="tbl-foot">
        <span><?= number_format($total) ?> · <?= sprintf(agent_t('agentPageSummary'), $page, $totalPages) ?></span>
        <div class="pager">
            <a class="<?= $page <= 1 ? 'dis' : '' ?>" href="?page=<?= max(1, $page - 1) ?>">‹</a>
            <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
                <a class="<?= $p === $page ? 'cur' : '' ?>" href="?page=<?= $p ?>"><?= $p ?></a>
            <?php endfor; ?>
            <a class="<?= $page >= $totalPages ? 'dis' : '' ?>" href="?page=<?= min($totalPages, $page + 1) ?>">›</a>
        </div>
    </div>
</div>
<?php agent_layout_foot(); ?>
