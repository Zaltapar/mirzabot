<?php
/**
 * Representative customer detail: that customer's services bought from the
 * representative's bot and their wallet balance (read-only, path-confined).
 */

require_once __DIR__ . '/../inc/agent.php';
require_once __DIR__ . '/inc/layout.php';

$context = require_agent();
$repId = (string) $context['rep_id'];
$botsaz = $context['botsaz'];

// Validate the id before it can reach any query or path below.
$customerId = agent_customer_id(is_string($_GET['id'] ?? null) ? $_GET['id'] : null);

$invoices = [];
$balance = null;

if ($customerId !== null) {
    // Ownership always comes from the authenticated representative's botsaz row.
    $stmt = $pdo->prepare(
        "SELECT i.id_invoice, i.username, i.Status, i.Service_location, i.time_sell,
                i.note, i.Volume, i.Service_time, i.price_product
         FROM invoice i
         JOIN botsaz b ON i.bottype = b.bot_token
         WHERE b.id_user = ? AND i.id_user = ?
         ORDER BY CASE WHEN i.time_sell REGEXP '^[0-9]+$'
                       THEN CAST(i.time_sell AS UNSIGNED)
                       ELSE UNIX_TIMESTAMP(STR_TO_DATE(i.time_sell, '%Y/%m/%d %H:%i:%s'))
                  END DESC"
    );
    $stmt->execute([$repId, $customerId]);
    $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    if ($botsaz !== null) {
        // The caller id is authenticated and equals botsaz.id_user; the bot
        // username comes from the caller's own row, never from the request.
        $instanceName = $repId . $botsaz['username'];
        $balance = agent_wallet_balance(dirname(__DIR__, 2), $instanceName, $customerId);
    }
}

agent_layout_head(agent_t('agentCustomerTitle'), 'customers', $context);
?>
<div class="page-head fade-up">
    <h1><?= agent_h(agent_t('agentCustomerTitle')) ?></h1>
    <p><a href="customers.php">← <?= agent_h(agent_t('agentBackToCustomers')) ?></a></p>
</div>

<?php if ($customerId === null): ?>
    <div class="notice notice-no"><?= agent_h(agent_t('agentInvalidCustomer')) ?></div>
<?php else: ?>
    <div class="stats fade-up">
        <div class="stat">
            <div class="stat-label"><?= agent_h(agent_t('agentColCustomer')) ?></div>
            <div class="stat-num" dir="ltr" style="font-size:1.1rem"><?= agent_h($customerId) ?></div>
        </div>
        <div class="stat">
            <div class="stat-label"><?= agent_h(agent_t('agentCustomerWallet')) ?></div>
            <div class="stat-num">
                <?= $balance === null ? '—' : number_format($balance) ?>
            </div>
            <div class="stat-meta">
                <?= agent_h($balance === null ? agent_t('agentCustomerWalletUnavailable') : agent_t('agentUnitToman')) ?>
            </div>
        </div>
        <div class="stat">
            <div class="stat-label"><?= agent_h(agent_t('agentCustomerServices')) ?></div>
            <div class="stat-num"><?= number_format(count($invoices)) ?></div>
        </div>
    </div>

    <div class="card fade-up">
        <div class="toolbar">
            <div class="toolbar-title"><?= agent_h(agent_t('agentCustomerServices')) ?></div>
        </div>
        <div class="tbl-wrap">
            <table class="tbl">
                <thead>
                    <tr>
                        <th><?= agent_h(agent_t('agentColService')) ?></th>
                        <th><?= agent_h(agent_t('agentColStatus')) ?></th>
                        <th><?= agent_h(agent_t('agentColVolume')) ?></th>
                        <th><?= agent_h(agent_t('agentColTime')) ?></th>
                        <th><?= agent_h(agent_t('agentColPrice')) ?></th>
                        <th><?= agent_h(agent_t('agentColSoldAt')) ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$invoices): ?>
                        <tr>
                            <td colspan="6" class="cf" style="text-align:center;padding:24px">
                                <?= agent_h(agent_t('agentCustomerNoServices')) ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($invoices as $invoice): ?>
                            <?php
                            $status = (string) ($invoice['Status'] ?? '');
                            $soldAt = agent_invoice_time_ts($invoice['time_sell'] ?? '');
                            ?>
                            <tr>
                                <td>
                                    <div dir="ltr" class="cn"><?= agent_h($invoice['username'] ?? '') ?></div>
                                    <div class="cf" style="font-size:.72rem"><?= agent_h(trunc((string) ($invoice['Service_location'] ?? ''), 40)) ?></div>
                                </td>
                                <td><span class="tag tag-plain"><?= agent_h($status !== '' ? $status : '—') ?></span></td>
                                <td class="cn"><?= agent_h($invoice['Volume'] ?? '') ?></td>
                                <td class="cn"><?= agent_h($invoice['Service_time'] ?? '') ?></td>
                                <td class="cn"><?= number_format((int) ($invoice['price_product'] ?? 0)) ?></td>
                                <td class="cf"><?= $soldAt !== null ? safe_date($soldAt, 'Y/m/d H:i') : agent_h($invoice['time_sell'] ?? '—') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>
<?php agent_layout_foot(); ?>
