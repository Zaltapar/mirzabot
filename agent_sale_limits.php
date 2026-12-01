<?php
/**
 * Representative sale-limit helpers.
 *
 * A representative's sale limits live on the user row, while their turnover is
 * derived from invoices issued by the representative's sales bot (botsaz).
 * This file must stay self-contained so vpnbot can include it directly later;
 * it only depends on lib/amounts.php and the shared PDO connection.
 */

require_once __DIR__ . '/lib/amounts.php';

/**
 * Read a representative's configured sale limits and current period turnover.
 *
 * Non-representatives (and unknown ids) are reported with is_agent=false and
 * neutral limits so callers can skip enforcement entirely.
 */
function agent_sale_limits_get(string $repId, ?PDO $pdo = null): array
{
    $pdo = $pdo ?: ($GLOBALS['pdo'] ?? null);
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('agent_sale_limits_get: PDO connection is not available.');
    }

    $stmt = $pdo->prepare(
        'SELECT id, agent, minsaleagent, maxsaleagent, saleperiodagent, salecapagent FROM user WHERE id = ?'
    );
    $stmt->execute([$repId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row || !in_array((string) ($row['agent'] ?? ''), ['n', 'n2'], true)) {
        return [
            'is_agent' => false,
            'min' => 0,
            'max' => 0,
            'period' => 'none',
            'cap' => 0,
            'current' => 0,
            'remaining' => null,
        ];
    }

    $period = strtolower(trim((string) ($row['saleperiodagent'] ?? 'none')));
    if (!in_array($period, ['daily', 'monthly'], true)) {
        $period = 'none';
    }

    $min = (int) ($row['minsaleagent'] ?? 0);
    $max = (int) ($row['maxsaleagent'] ?? 0);
    $cap = (int) ($row['salecapagent'] ?? 0);
    $capActive = $period !== 'none' && $cap > 0;
    $current = $capActive ? agent_sale_current_total($repId, $period, $pdo) : 0;

    return [
        'is_agent' => true,
        'min' => $min,
        'max' => $max,
        'period' => $period,
        'cap' => $cap,
        'current' => $current,
        // Match agent_sale_evaluate: a dormant cap reports no remaining budget.
        'remaining' => $capActive ? max(0, $cap - $current) : null,
    ];
}

/**
 * Sum the representative's invoices inside the current reporting period.
 *
 * invoice.time_sell is a VARCHAR; new rows store a numeric 10-digit timestamp.
 * Bounds are bound as strings and compared with a plain BETWEEN so MySQL can
 * use the (bottype, time_sell) index. Do not add CAST here.
 */
function agent_sale_current_total(string $repId, string $period, ?PDO $pdo = null): int
{
    if (strtolower(trim($period)) === 'none') {
        return 0;
    }

    $pdo = $pdo ?: ($GLOBALS['pdo'] ?? null);
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('agent_sale_current_total: PDO connection is not available.');
    }

    $stmt = $pdo->prepare('SELECT bot_token FROM botsaz WHERE id_user = ? LIMIT 1');
    $stmt->execute([$repId]);
    $botToken = $stmt->fetchColumn();

    if ($botToken === false || (string) $botToken === '') {
        return 0;
    }

    [$start, $end] = sale_period_bounds($period);

    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(price_product), 0)
         FROM invoice
         WHERE bottype = :bot_token
           AND Status IN ('active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold')
           AND time_sell BETWEEN :start AND :end"
    );
    $stmt->bindValue(':bot_token', (string) $botToken, PDO::PARAM_STR);
    $stmt->bindValue(':start', (string) $start, PDO::PARAM_STR);
    $stmt->bindValue(':end', (string) $end, PDO::PARAM_STR);
    $stmt->execute();

    return (int) $stmt->fetchColumn();
}

/**
 * Evaluate a proposed sale amount against a limits array.
 *
 * Checks run in min, max, cap order. A cap is only enforced while a reporting
 * period is enabled; when the period is explicitly 'none' the stored cap is
 * dormant and the reported remaining is null. Callers that omit the period key
 * are treated as enabled so direct limit arrays keep their cap semantics.
 */
function agent_sale_evaluate(array $limits, int $amount): array
{
    if (empty($limits['is_agent'])) {
        return [
            'ok' => false,
            'code' => 'not_agent',
            'message' => 'این کاربر نماینده نیست.',
            'current' => 0,
            'remaining' => null,
        ];
    }

    $current = (int) ($limits['current'] ?? 0);
    $min = (int) ($limits['min'] ?? 0);
    $max = (int) ($limits['max'] ?? 0);
    $cap = (int) ($limits['cap'] ?? 0);
    $capActive = $cap > 0 && (($limits['period'] ?? null) !== 'none');
    $remainingBefore = $capActive ? max(0, $cap - $current) : null;

    if ($min > 0 && $amount < $min) {
        return [
            'ok' => false,
            'code' => 'min',
            'message' => 'حداقل مبلغ فروش برای این نمایندگی ' . number_format($min) . ' تومان است',
            'current' => $current,
            'remaining' => $remainingBefore,
        ];
    }

    if ($max > 0 && $amount > $max) {
        return [
            'ok' => false,
            'code' => 'max',
            'message' => 'حداکثر مبلغ فروش برای این نمایندگی ' . number_format($max) . ' تومان است',
            'current' => $current,
            'remaining' => $remainingBefore,
        ];
    }

    if ($capActive && $current + $amount > $cap) {
        return [
            'ok' => false,
            'code' => 'cap',
            'message' => 'سقف فروش روزانه/ماهانه این نمایندگی تکمیل شده است',
            'current' => $current,
            'remaining' => $remainingBefore,
        ];
    }

    return [
        'ok' => true,
        'code' => 'ok',
        'message' => '',
        'current' => $current,
        'remaining' => $capActive ? max(0, $cap - $current - $amount) : null,
    ];
}

/**
 * Load limits for a representative and evaluate a proposed sale.
 */
function agent_sale_check(string $repId, int $amount, ?PDO $pdo = null): array
{
    return agent_sale_evaluate(agent_sale_limits_get($repId, $pdo), $amount);
}
