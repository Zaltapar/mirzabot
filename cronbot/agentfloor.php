<?php
/**
 * Period sales floor for representatives.
 *
 * Evaluates the daily/monthly window that just ended for every representative
 * with an active floor: below the floor -> won-claim demotion (full agent reset
 * plus pending-request removal), agent notice and admin report. The check
 * marker (minperiodcheck) makes each ended window evaluate at most once; past
 * the halfway point of the current window a below-floor rep gets one warning
 * per window (claimed through minperiodwarn).
 *
 * Test seam: tests/agent_floor_regression.php defines AGENT_FLOOR_TEST_MODE
 * before including this file; the cron bootstrap then never runs.
 */

require_once __DIR__ . '/guard.php';
mirza_cron_guard_or_exit();

require_once __DIR__ . '/../lib/amounts.php';
require_once __DIR__ . '/../agent_sale_limits.php';

/**
 * Current and just-ended window state for a period at a Unix timestamp.
 */
function agentfloor_period_state(string $period, int $now): array
{
    $timezone = 'Asia/Tehran';
    $nowDate = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone($timezone));

    [$currentStart, $currentEnd] = sale_period_bounds($period, $timezone, $nowDate);
    [$previousStart, $previousEnd] = sale_previous_period_bounds($period, $timezone, $nowDate);

    $elapsed = ($now - $currentStart) / max(1, $currentEnd - $currentStart);

    return [
        'current_key' => sale_period_key($period, $currentStart, $timezone),
        'previous_key' => sale_period_key($period, $previousStart, $timezone),
        'current_start' => $currentStart,
        'current_end' => $currentEnd,
        'previous_start' => $previousStart,
        'previous_end' => $previousEnd,
        'elapsed_ratio' => max(0.0, min(1.0, $elapsed)),
    ];
}

/**
 * Pure decision for one representative pass: demote, mark the checked window
 * or warn. Demotion wins over a warning in the same pass. A global floor with
 * an uninitialized marker marks the window instead of demoting, so the next
 * ended window is enforced normally.
 */
function agentfloor_decide(array $row, array $state, int $currentTotal, int $previousTotal): array
{
    $inactive = ['demote' => false, 'mark' => '', 'warn' => false, 'warn_key' => ''];

    $period = strtolower(trim((string) ($row['saleperiodagent'] ?? '')));
    $floor = (int) ($row['minperiodagent'] ?? 0);
    if ($floor <= 0 || !in_array($period, ['daily', 'monthly'], true)) {
        return $inactive;
    }

    $previousKey = (string) ($state['previous_key'] ?? '');
    $currentKey = (string) ($state['current_key'] ?? '');
    $checked = (string) ($row['minperiodcheck'] ?? '');
    $warned = (string) ($row['minperiodwarn'] ?? '');
    $elapsed = (float) ($state['elapsed_ratio'] ?? 0);

    $source = (string) ($state['source'] ?? 'rep');
    $uninitializedGlobal = $source === 'global' && $checked === '';
    $demote = !$uninitializedGlobal && $previousKey !== '' && $checked !== $previousKey && $previousTotal < $floor;
    $mark = (!$demote && $checked !== $previousKey && ($previousTotal >= $floor || $uninitializedGlobal)) ? $previousKey : '';
    $warn = !$demote && $warned !== $currentKey && $elapsed >= 0.5 && $currentTotal < $floor;

    return [
        'demote' => $demote,
        'mark' => $mark,
        'warn' => $warn,
        'warn_key' => $warn ? $currentKey : '',
    ];
}

/**
 * Load the bot texts in the representative's own locale.
 */
function agentfloor_user_texts(string $repId): array
{
    $lang = 'fa';
    $user = select("user", "lang", "id", $repId, 'select');
    if (is_array($user) && !empty($user['lang'])) {
        $lang = (string) $user['lang'];
    }
    if (!in_array($lang, ['fa', 'en', 'ar', 'ru', 'zh'], true) || !is_file(dirname(__DIR__) . '/lang/' . $lang . '.php')) {
        $lang = 'fa';
    }
    // languagechange() prefers the global $from_id user; a stale value from
    // another cron job must not override this representative's locale.
    $previous = $GLOBALS['from_id'] ?? null;
    unset($GLOBALS['from_id']);
    try {
        return languagechange(dirname(__DIR__), $lang);
    } finally {
        if ($previous !== null) {
            $GLOBALS['from_id'] = $previous;
        }
    }
}

/**
 * Send the demotion notice to the representative. A Telegram failure is
 * logged and never undoes the committed demotion.
 */
function agentfloor_notify_demoted(string $repId, array $texts, int $previousTotal, int $floor): void
{
    try {
        $template = (string) ($texts['users']['agent']['floorDemotedNotice'] ?? '');
        if ($template === '') {
            return;
        }
        sendmessage($repId, sprintf($template, number_format($previousTotal), number_format($floor)), null, 'HTML');
    } catch (Throwable $e) {
        error_log('agentfloor: rep ' . $repId . ' notice failed: ' . $e->getMessage());
    }
}

/**
 * Send the mid-period warning to the representative. A Telegram failure is
 * logged; the claimed marker stands so the warning is not re-sent.
 */
function agentfloor_notify_warning(string $repId, array $texts, int $currentTotal, int $floor): void
{
    try {
        $template = (string) ($texts['users']['agent']['floorWarningNotice'] ?? '');
        if ($template === '') {
            return;
        }
        sendmessage($repId, sprintf($template, number_format($currentTotal), number_format($floor)), null, 'HTML');
    } catch (Throwable $e) {
        error_log('agentfloor: rep ' . $repId . ' warning failed: ' . $e->getMessage());
    }
}

/**
 * Report the demotion to the admin channel/topic. A Telegram failure is
 * logged and never undoes the committed demotion.
 */
function agentfloor_report_demoted(array $row, string $chatId, string $topicId, array $texts, int $floor, int $previousTotal): void
{
    if ($chatId === '') {
        return;
    }
    try {
        $template = (string) ($texts['Admin']['reportgroup']['agentFloorGroupChanged'] ?? '');
        if ($template === '') {
            return;
        }
        telegram('sendmessage', [
            'chat_id' => $chatId,
            'message_thread_id' => $topicId,
            'text' => sprintf(
                $template,
                (string) ($row['id'] ?? ''),
                (string) ($row['username'] ?? ''),
                number_format($floor),
                number_format($previousTotal)
            ),
            'parse_mode' => 'HTML',
        ]);
    } catch (Throwable $e) {
        error_log('agentfloor: rep ' . ($row['id'] ?? '') . ' report failed: ' . $e->getMessage());
    }
}

/**
 * Evaluate and apply the floor for one representative row.
 *
 * The effective floor is the rep's own floor, or the global floor when the rep
 * has none; a global floor defaults a period-less rep to a monthly window.
 *
 * Returns {rep_id, floor, period, source, current, previous, demoted, warned,
 * skipped} for the bootstrap log and the regression tests.
 */
function agentfloor_apply_rep(array $row, int $now, PDO $pdo, string $chatId, string $topicId, int $globalFloor = 0): array
{
    $repId = (string) ($row['id'] ?? '');
    $repFloor = (int) ($row['minperiodagent'] ?? 0);
    $repPeriod = strtolower(trim((string) ($row['saleperiodagent'] ?? 'none')));
    $effective = agent_sale_effective_floor($repPeriod, $repFloor, $globalFloor);
    $floor = (int) $effective['floor'];
    $summary = [
        'rep_id' => $repId,
        'floor' => $floor,
        'period' => $effective['period'],
        'source' => $effective['source'],
        'current' => 0,
        'previous' => 0,
        'demoted' => false,
        'warned' => false,
        'skipped' => true,
    ];

    // A rep floor without a period stays dormant exactly as shipped, even
    // under a global floor; the global floor never revives it.
    if ($floor <= 0 || !in_array($effective['period'], ['daily', 'monthly'], true)) {
        return $summary;
    }

    $state = agentfloor_period_state((string) $effective['period'], $now);
    $state['source'] = $effective['source'];
    $summary['current'] = agent_sale_total_between($repId, (int) $state['current_start'], (int) $state['current_end'], $pdo);
    $summary['previous'] = agent_sale_total_between($repId, (int) $state['previous_start'], (int) $state['previous_end'], $pdo);
    $summary['skipped'] = false;

    // The decision sees the effective floor/period; the report below keeps the
    // original row for id/username.
    $decisionRow = $row;
    $decisionRow['minperiodagent'] = $floor;
    $decisionRow['saleperiodagent'] = $effective['period'];

    $decision = agentfloor_decide($decisionRow, $state, $summary['current'], $summary['previous']);

    if ($decision['demote']) {
        $claimed = false;
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "UPDATE user SET agent = 'f', expire = NULL, pricediscount = '0', maxbuyagent = '0',
                   minsaleagent = '0', maxsaleagent = '0', saleperiodagent = 'none', salecapagent = '0',
                   minperiodagent = 0, minperiodwarn = '', minperiodcheck = ''
                 WHERE id = ? AND agent IN ('n','n2')"
            );
            $stmt->execute([$repId]);
            if ($stmt->rowCount() === 1) {
                $delete = $pdo->prepare('DELETE FROM Requestagent WHERE id = ?');
                $delete->execute([$repId]);
                $claimed = true;
            }
            if ($claimed) {
                $pdo->commit();
            } else {
                $pdo->rollBack();
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        if ($claimed) {
            $summary['demoted'] = true;
            clearSelectCache('user');
            $texts = agentfloor_user_texts($repId);
            agentfloor_notify_demoted($repId, $texts, $summary['previous'], $floor);
            agentfloor_report_demoted($row, $chatId, $topicId, $texts, $floor, $summary['previous']);
        }

        return $summary;
    }

    if ($decision['mark'] !== '') {
        // Idempotent set: two racing runs write the same value, and a lost
        // write is retried on the next run because the marker stays old.
        $stmt = $pdo->prepare("UPDATE user SET minperiodcheck = ? WHERE id = ? AND agent IN ('n','n2')");
        $stmt->execute([$decision['mark'], $repId]);
    }

    if ($decision['warn']) {
        // Conditional claim: only the run that flips minperiodwarn sends the
        // notice, so a concurrent run can never warn the same window twice.
        $stmt = $pdo->prepare(
            "UPDATE user SET minperiodwarn = ? WHERE id = ? AND agent IN ('n','n2') AND minperiodwarn <> ?"
        );
        $stmt->execute([$decision['warn_key'], $repId, $decision['warn_key']]);
        if ($stmt->rowCount() === 1) {
            $summary['warned'] = true;
            $texts = agentfloor_user_texts($repId);
            agentfloor_notify_warning($repId, $texts, $summary['current'], $floor);
        }
    }

    return $summary;
}

// Test seam: the regression harness defines AGENT_FLOOR_TEST_MODE before
// including this file. All functions above stay declared, but the cron
// bootstrap and the database loop are skipped.
if (defined('AGENT_FLOOR_TEST_MODE')) {
    return;
}

chdir(__DIR__);
ini_set('error_log', 'error_log');
date_default_timezone_set('Asia/Tehran');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../function.php';

$setting = select("setting", "*");
$agentGlobalFloor = (int) ($setting['agent_floor_global'] ?? 0);
$otherReport = select("topicid", "idreport", "report", "otherreport", "select")['idreport'] ?? '';

$stmt = $pdo->prepare(
    "SELECT id, username, agent, saleperiodagent, minperiodagent, minperiodwarn, minperiodcheck
     FROM user
     WHERE agent IN ('n','n2')
       AND (
         (minperiodagent > 0 AND saleperiodagent IN ('daily', 'monthly'))
         OR (minperiodagent = 0 AND :global_floor > 0)
       )"
);
$stmt->bindValue(':global_floor', $agentGlobalFloor, PDO::PARAM_INT);
$stmt->execute();
$agentFloorNow = time();
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    try {
        agentfloor_apply_rep($row, $agentFloorNow, $pdo, (string) ($setting['Channel_Report'] ?? ''), (string) $otherReport, $agentGlobalFloor);
    } catch (Throwable $e) {
        error_log('agentfloor: rep ' . ($row['id'] ?? '') . ': ' . $e->getMessage());
    }
}
