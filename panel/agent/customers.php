<?php
/**
 * Representative customers: distinct buyers of the representative's sales bot.
 * Ownership comes from botsaz.id_user = session representative id.
 */

require_once __DIR__ . '/../inc/agent.php';
require_once __DIR__ . '/inc/layout.php';

$context = require_agent();
$repId = (string) $context['rep_id'];

$q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$q = function_exists('mb_substr') ? mb_substr($q, 0, 32) : substr($q, 0, 32);
$page = is_scalar($_GET['page'] ?? null) ? max(1, (int) $_GET['page']) : 1;
$perPage = 25;

$total = 0;
$items = [];

$where = ' WHERE b.id_user = :rep_id';
$params = [':rep_id' => $repId];
if ($q !== '') {
    $where .= ' AND i.id_user LIKE :q_prefix';
    // Keep user input literal: % and _ must not become LIKE wildcards.
    $params[':q_prefix'] = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
}

// The inner join on botsaz already requires the caller's own sales bot, so a
// representative without one simply gets an empty list.
$stmt = $pdo->prepare('SELECT COUNT(DISTINCT i.id_user) FROM invoice i JOIN botsaz b ON i.bottype = b.bot_token' . $where);
foreach ($params as $name => $value) {
    $stmt->bindValue($name, $value, PDO::PARAM_STR);
}
$stmt->execute();
$total = (int) $stmt->fetchColumn();

$totalPages = max(1, (int) ceil($total / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

// time_sell is a VARCHAR with numeric and legacy datetime formats; both are
// normalized to a Unix timestamp so last activity sorts correctly.
$stmt = $pdo->prepare(
    "SELECT i.id_user,
            COUNT(*) AS orders,
            COALESCE(SUM(CAST(NULLIF(i.price_product, '') AS SIGNED)), 0) AS paid_sum,
            MAX(CASE WHEN i.time_sell REGEXP '^[0-9]+$'
                     THEN CAST(i.time_sell AS UNSIGNED)
                     ELSE UNIX_TIMESTAMP(STR_TO_DATE(i.time_sell, '%Y/%m/%d %H:%i:%s'))
                END) AS last_activity
     FROM invoice i
     JOIN botsaz b ON i.bottype = b.bot_token" . $where . '
     GROUP BY i.id_user
     ORDER BY last_activity DESC, i.id_user ASC
     LIMIT :limit OFFSET :offset'
);
foreach ($params as $name => $value) {
    $stmt->bindValue($name, $value, PDO::PARAM_STR);
}
$stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();

foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $items[] = [
        'customer_id' => (string) ($row['id_user'] ?? ''),
        'orders' => (int) ($row['orders'] ?? 0),
        'paid_sum' => (int) ($row['paid_sum'] ?? 0),
        'last_activity' => isset($row['last_activity']) ? (int) $row['last_activity'] : null,
    ];
}

$queryLink = function (array $overrides = []) use ($q): string {
    $params = array_filter(array_merge(['q' => $q], $overrides), static fn($value) => $value !== '' && $value !== null);
    return '?' . http_build_query($params);
};

agent_layout_head(agent_t('agentCustomersTitle'), 'customers', $context);
?>
<div class="page-head fade-up">
    <h1><?= agent_h(agent_t('agentCustomersTitle')) ?></h1>
    <p><?= agent_h(agent_t('agentCustomersLede')) ?></p>
</div>

<div class="card fade-up">
    <div class="toolbar">
        <div class="toolbar-title"><?= agent_h(agent_t('agentCustomersTitle')) ?> <small>(<?= number_format($total) ?>)</small></div>
        <form method="GET" class="toolbar-end">
            <input type="text" name="q" class="input" style="width:auto"
                placeholder="<?= agent_h(agent_t('agentCustomersSearch')) ?>" value="<?= agent_h($q) ?>" maxlength="32">
            <button type="submit" class="btn btn-primary"><?= agent_h(agent_t('agentSearchBtn')) ?></button>
        </form>
    </div>
    <div class="tbl-wrap">
        <table class="tbl">
            <thead>
                <tr>
                    <th><?= agent_h(agent_t('agentColCustomer')) ?></th>
                    <th><?= agent_h(agent_t('agentColOrders')) ?></th>
                    <th><?= agent_h(agent_t('agentColPaid')) ?></th>
                    <th><?= agent_h(agent_t('agentColLastActivity')) ?></th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$items): ?>
                    <tr>
                        <td colspan="5" class="cf" style="text-align:center;padding:24px">
                            <?= agent_h(agent_t('agentCustomersEmpty')) ?>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($items as $item): ?>
                        <tr>
                            <td dir="ltr" class="cn"><?= agent_h($item['customer_id']) ?></td>
                            <td class="cn"><?= number_format($item['orders']) ?></td>
                            <td class="cn"><?= number_format($item['paid_sum']) ?></td>
                            <td class="cf"><?= safe_date($item['last_activity']) ?></td>
                            <td>
                                <a href="customer.php?id=<?= urlencode($item['customer_id']) ?>"
                                    class="btn btn-ghost btn-sm">
                                    <?= agent_h(agent_t('agentViewCustomer')) ?>
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="tbl-foot">
        <span><?= number_format($total) ?> · <?= sprintf(agent_t('agentPageSummary'), $page, $totalPages) ?></span>
        <div class="pager">
            <a class="<?= $page <= 1 ? 'dis' : '' ?>" href="<?= agent_h($queryLink(['page' => max(1, $page - 1)])) ?>">‹</a>
            <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
                <a class="<?= $p === $page ? 'cur' : '' ?>" href="<?= agent_h($queryLink(['page' => $p])) ?>"><?= $p ?></a>
            <?php endfor; ?>
            <a class="<?= $page >= $totalPages ? 'dis' : '' ?>" href="<?= agent_h($queryLink(['page' => min($totalPages, $page + 1)])) ?>">›</a>
        </div>
    </div>
</div>
<?php agent_layout_foot(); ?>
