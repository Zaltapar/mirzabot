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
        'SELECT id, agent, minsaleagent, maxsaleagent, saleperiodagent, salecapagent, minperiodagent FROM user WHERE id = ?'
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
            'floor' => 0,
            'current' => 0,
            'remaining' => null,
            'floor_active' => false,
            'below_floor' => false,
        ];
    }

    $period = strtolower(trim((string) ($row['saleperiodagent'] ?? 'none')));
    if (!in_array($period, ['daily', 'monthly'], true)) {
        $period = 'none';
    }

    $min = (int) ($row['minsaleagent'] ?? 0);
    $max = (int) ($row['maxsaleagent'] ?? 0);
    $cap = (int) ($row['salecapagent'] ?? 0);
    $floor = (int) ($row['minperiodagent'] ?? 0);
    $capActive = $period !== 'none' && $cap > 0;
    $floorActive = $period !== 'none' && $floor > 0;
    $current = ($capActive || $floorActive) ? agent_sale_current_total($repId, $period, $pdo) : 0;
    $belowFloor = $floorActive && $current < $floor;

    return [
        'is_agent' => true,
        'min' => $min,
        'max' => $max,
        'period' => $period,
        'cap' => $cap,
        'floor' => $floor,
        'current' => $current,
        // Match agent_sale_evaluate: a dormant cap reports no remaining budget.
        'remaining' => $capActive ? max(0, $cap - $current) : null,
        'floor_active' => $floorActive,
        'below_floor' => $belowFloor,
    ];
}

/**
 * Sum the representative's paid sales between two Unix timestamps (inclusive).
 *
 * Sources (summed once, no double counting):
 *  - invoice rows for the rep's sales bot (bottype = botsaz.bot_token). This
 *    keeps the existing new-purchase turnover (including custom traffic/days)
 *    intact. invoice.time_sell is a VARCHAR; new rows store a numeric 10-digit
 *    timestamp. Bounds are bound as strings and compared with a plain BETWEEN
 *    so MySQL can use the (bottype, time_sell) index. Do not add CAST here.
 *  - service_other extension rows (type='extend_user') written by the rep bot
 *    (vpnbot). Extensions do NOT create a new rep-bot invoice, so they must be
 *    counted here. service_other.time is stored as 'Y/m/d H:i:s' (Asia/Tehran);
 *    the Unix bounds are converted to that exact format for a DB-portable
 *    lexical BETWEEN. Status defaults to '' on successful vpnbot extensions;
 *    unpaid/failed rows are excluded. Attribution is scoped to this rep bot via
 *    an EXISTS against invoice on (bottype, id_user, username) so main-bot/
 *    miniapp extensions are never counted and multiple matching invoices cannot
 *    multiply the sum. No JSON SQL functions (portability).
 */
function agent_sale_total_between(string $repId, int $start, int $end, ?PDO $pdo = null): int
{
    $pdo = $pdo ?: ($GLOBALS['pdo'] ?? null);
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('agent_sale_total_between: PDO connection is not available.');
    }

    $stmt = $pdo->prepare('SELECT bot_token FROM botsaz WHERE id_user = ? LIMIT 1');
    $stmt->execute([$repId]);
    $botToken = $stmt->fetchColumn();

    if ($botToken === false || (string) $botToken === '') {
        return 0;
    }

    $botToken = (string) $botToken;

    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(price_product), 0)
         FROM invoice
         WHERE bottype = :bot_token
           AND Status IN ('active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold')
           AND time_sell BETWEEN :start AND :end"
    );
    $stmt->bindValue(':bot_token', $botToken, PDO::PARAM_STR);
    $stmt->bindValue(':start', (string) $start, PDO::PARAM_STR);
    $stmt->bindValue(':end', (string) $end, PDO::PARAM_STR);
    $stmt->execute();

    $invoiceTotal = (int) $stmt->fetchColumn();

    $tz = new DateTimeZone('Asia/Tehran');
    $startDt = (new DateTimeImmutable('@' . $start))->setTimezone($tz)->format('Y/m/d H:i:s');
    $endDt = (new DateTimeImmutable('@' . $end))->setTimezone($tz)->format('Y/m/d H:i:s');

    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(so.price + 0), 0)
         FROM service_other so
         WHERE so.type = 'extend_user'
           AND COALESCE(so.status, '') NOT IN ('unpaid', 'failed')
           AND so.time BETWEEN :start_dt AND :end_dt
           AND EXISTS (
             SELECT 1
             FROM invoice i
             WHERE i.bottype = :bot_token
               AND i.id_user = so.id_user
               AND i.username = so.username
           )"
    );
    $stmt->bindValue(':bot_token', $botToken, PDO::PARAM_STR);
    $stmt->bindValue(':start_dt', $startDt, PDO::PARAM_STR);
    $stmt->bindValue(':end_dt', $endDt, PDO::PARAM_STR);
    $stmt->execute();

    return $invoiceTotal + (int) $stmt->fetchColumn();
}

/**
 * Sum the representative's invoices inside the current reporting period.
 */
function agent_sale_current_total(string $repId, string $period, ?PDO $pdo = null): int
{
    if (strtolower(trim($period)) === 'none') {
        return 0;
    }

    [$start, $end] = sale_period_bounds($period);

    return agent_sale_total_between($repId, $start, $end, $pdo);
}

/**
 * Markers for a floor/period change: the check marker names the window that
 * already ended, so the cron never demotes for a period that predates the
 * floor being saved. Both markers stay empty while the floor is inactive.
 */
function agent_sale_floor_markers(string $period, int $floor): array
{
    $period = strtolower(trim($period));
    if ($floor <= 0 || !in_array($period, ['daily', 'monthly'], true)) {
        return ['warn' => '', 'check' => ''];
    }

    [$previousStart] = sale_previous_period_bounds($period);

    return ['warn' => '', 'check' => sale_period_key($period, $previousStart)];
}

/**
 * Resolve the markers after an edit: a floor or period change restarts them,
 * any other edit (for example cap-only) preserves the locked row's markers.
 */
function agent_sale_floor_next_markers(array $provided, array $locked, string $period, int $floor): array
{
    if (array_key_exists('floor', $provided) || array_key_exists('period', $provided)) {
        return agent_sale_floor_markers($period, $floor);
    }

    return [
        'warn' => (string) ($locked['minperiodwarn'] ?? ''),
        'check' => (string) ($locked['minperiodcheck'] ?? ''),
    ];
}

/**
 * Resolve the floor and period that actually apply to a representative.
 *
 * A rep's own floor always wins, even with no period: that is the shipped
 * dormant rule. The global floor only fills in when the rep has none; it is a
 * cron policy, never a per-sale block.
 */
function agent_sale_effective_floor(string $period, int $floor, int $globalFloor): array
{
    $period = strtolower(trim($period));
    if (!in_array($period, ['daily', 'monthly'], true)) {
        $period = '';
    }

    $floor = max(0, $floor);
    $globalFloor = max(0, $globalFloor);

    if ($floor > 0) {
        return ['floor' => $floor, 'period' => $period === '' ? 'none' : $period, 'source' => 'rep'];
    }

    if ($globalFloor > 0) {
        return ['floor' => $globalFloor, 'period' => $period === '' ? 'monthly' : $period, 'source' => 'global'];
    }

    return ['floor' => 0, 'period' => 'none', 'source' => 'none'];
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
