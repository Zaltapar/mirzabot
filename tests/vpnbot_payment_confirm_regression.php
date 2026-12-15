<?php
/**
 * Static regression checks for the vpnbot admin payment approval flow.
 *
 * The confirm callback needs a live MySQL/Telegram environment, so this guard
 * asserts the source shape that prevents double-credit and lost updates:
 * an atomic Payment_report claim, a failure rollback, and a flock-protected
 * balance read-modify-write with write-result checks.
 *
 * Run from the repo root:
 *
 *   php tests/vpnbot_payment_confirm_regression.php
 */

$repoRoot = dirname(__DIR__);
$failures = 0;
$passed = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures, $passed;
    if ($ok) {
        $passed++;
        echo "[PASS] {$name}\n";
        return;
    }
    $failures++;
    echo "[FAIL] {$name}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
}

function src(string $relativePath): string
{
    global $repoRoot;
    $content = @file_get_contents($repoRoot . '/' . $relativePath);
    return $content === false ? '' : $content;
}

/**
 * Return the full source body (including braces) of a named function.
 * Token-based scanning keeps braces inside strings/comments out of the count.
 */
function functionBody(string $source, string $name): string
{
    $tokens = token_get_all($source);
    $count = count($tokens);

    for ($i = 0; $i < $count; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
            continue;
        }

        $j = $i + 1;
        while ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
            $j++;
        }
        if ($j >= $count || !is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING || $tokens[$j][1] !== $name) {
            continue;
        }

        $k = $j + 1;
        while ($k < $count && $tokens[$k] !== '{') {
            $k++;
        }
        if ($k >= $count) {
            return '';
        }

        $depth = 0;
        $interpolation = 0;
        $body = '';
        for ($m = $k; $m < $count; $m++) {
            $token = $tokens[$m];
            $body .= is_array($token) ? $token[1] : $token;

            // Braces inside "{$var}" are not code block delimiters.
            if (is_array($token) && ($token[0] === T_CURLY_OPEN || $token[0] === T_DOLLAR_OPEN_CURLY_BRACES)) {
                $interpolation++;
                continue;
            }
            if ($token === '{') {
                $depth++;
            } elseif ($token === '}') {
                if ($interpolation > 0) {
                    $interpolation--;
                    continue;
                }
                $depth--;
                if ($depth === 0) {
                    return $body;
                }
            }
        }
    }

    return '';
}

function segment(string $source, string $startNeedle, string $endNeedle, int $window = 7000): string
{
    $start = strpos($source, $startNeedle);
    if ($start === false) {
        return '';
    }
    $end = strpos($source, $endNeedle, $start + strlen($startNeedle));
    $length = $end === false ? $window : $end - $start;
    return substr($source, $start, $length);
}

$adminCopies = ['vpnbot/Default/admin.php', 'vpnbot/update/admin.php'];
$funcCopies = ['vpnbot/Default/func.php', 'vpnbot/update/func.php'];
$claimPredicate = "payment_Status NOT IN ('paid', 'reject', 'rejected', 'expire')";

echo "== vpnbot confirm callback claim ==\n";
foreach ($adminCopies as $adminPath) {
    $admin = src($adminPath);
    $confirmBranch = segment(
        $admin,
        "preg_match('/Confirm_pay_(\\w+)/'",
        "preg_match('/reject_pay_(\\w+)/'"
    );
    check("{$adminPath} confirm branch is extractable", $confirmBranch !== '');
    check(
        "{$adminPath} atomically claims the payment before crediting",
        strpos($confirmBranch, "UPDATE Payment_report SET payment_Status = 'paid'") !== false
        && strpos($confirmBranch, $claimPredicate) !== false
        && strpos($confirmBranch, 'rowCount() !== 1') !== false
    );
    $claimPos = strpos($confirmBranch, 'UPDATE Payment_report SET payment_Status');
    $creditPos = strpos($confirmBranch, 'DirectPaymentbot($order_id)');
    $claimGuardPos = strpos($confirmBranch, 'rowCount() !== 1');
    check(
        "{$adminPath} credits only after a successful claim",
        $claimPos !== false
        && $claimGuardPos !== false
        && $creditPos !== false
        && $claimPos < $claimGuardPos
        && $claimGuardPos < $creditPos
    );
    check(
        "{$adminPath} treats a lost claim as already reviewed",
        strpos($confirmBranch, 'rowCount() !== 1') !== false
        && strpos($confirmBranch, "textbotlang['Admin']['Payment']['reviewedPayment']") !== false
    );
    check(
        "{$adminPath} invalidates the payment cache after claim and rollback",
        substr_count($confirmBranch, "clearSelectCache('Payment_report')") >= 2
    );
    check(
        "{$adminPath} captures the previous status for rollback",
        strpos($confirmBranch, '$previousPaymentStatus = $Payment_report[\'payment_Status\'];') !== false
    );
    check(
        "{$adminPath} rolls the claim back when the credit fails",
        strpos($confirmBranch, '$directPaymentResult = DirectPaymentbot($order_id);') !== false
        && strpos($confirmBranch, "empty(\$directPaymentResult['ok'])") !== false
        && strpos($confirmBranch, 'UPDATE Payment_report SET payment_Status = ?') !== false
        && strpos($confirmBranch, "\$rollback->execute([\$previousPaymentStatus, \$order_id, \$ApiToken]);") !== false
        && strpos($confirmBranch, 'mirzaReportCriticalError') !== false
    );
    check(
        "{$adminPath} only resets processing state after a successful credit",
        ($rollbackPos = strpos($confirmBranch, 'UPDATE Payment_report SET payment_Status = ?')) !== false
        && ($processingPos = strpos($confirmBranch, 'update("user", "Processing_value_one", "none"')) !== false
        && $rollbackPos < $processingPos
    );
    check(
        "{$adminPath} no longer marks paid after DirectPaymentbot",
        strpos($confirmBranch, 'update("Payment_report", "payment_Status", "paid"') === false
    );
    // Task 11: receipt gate under lock before the claim (confirm branch).
    $lockPos = strpos($confirmBranch, "receipt_lock_acquire('mirza_receipt_gate', 5)");
    $gatePos = strpos($confirmBranch, "receipt_paid_gate(\$order_id, false, \$ApiToken)");
    $claimPos2 = strpos($confirmBranch, "UPDATE Payment_report SET payment_Status = 'paid'");
    $prevPos = strpos($confirmBranch, '$previousPaymentStatus = $Payment_report[\'payment_Status\'];');
    $finallyPos = strpos($confirmBranch, 'finally');
    $releasePos = strpos($confirmBranch, "receipt_lock_release('mirza_receipt_gate')");
    check(
        "{$adminPath} acquires receipt lock after previous-status capture and before gate and claim",
        $prevPos !== false && $lockPos !== false && $gatePos !== false && $claimPos2 !== false
        && $prevPos < $lockPos && $lockPos < $gatePos && $gatePos < $claimPos2
    );
    check(
        "{$adminPath} confirm releases receipt lock in finally",
        $finallyPos !== false && $releasePos !== false && $finallyPos < $releasePos && strpos($confirmBranch, 'if ($receiptGateLockHeld)') !== false
    );
    check(
        "{$adminPath} confirm blocked path warns, previews prior, and offers override/reject",
        strpos($confirmBranch, 'receipt_render_duplicate_warning(') !== false
        && strpos($confirmBranch, 'receipt_send_prior_preview($from_id, $priorRow, $ApiToken, $ApiToken)') !== false
        && strpos($confirmBranch, '"dup_override_" . $order_id') !== false
        && strpos($confirmBranch, '"reject_pay_" . $order_id') !== false
    );
    // Task 11: dup_override_ branch before Confirm.
    $dupBranch = segment(
        $admin,
        "preg_match('/^dup_override_(\\w+)\$/'",
        "preg_match('/Confirm_pay_(\\w+)/'"
    );
    check("{$adminPath} dup_override_ branch is extractable before Confirm", $dupBranch !== '');
    check(
        "{$adminPath} dup_override_ branch contains no Confirm needle",
        $dupBranch !== '' && strpos($dupBranch, "preg_match('/Confirm_pay_(\\w+)/'") === false
    );
    $dupGatePos = strpos($dupBranch, "receipt_paid_gate(\$order_id, true, \$ApiToken)");
    $dupClaimPos = strpos($dupBranch, "UPDATE Payment_report SET payment_Status = 'paid'");
    $dupGuardPos = strpos($dupBranch, 'rowCount() !== 1');
    $dupRecordPos = strpos($dupBranch, "receipt_record_override(\$order_id, (string)\$from_id, \$ApiToken, true)");
    $dupCreditPos = strpos($dupBranch, 'DirectPaymentbot($order_id)');
    $dupPrevPos = strpos($dupBranch, '$previousPaymentStatus = $Payment_report[\'payment_Status\'];');
    $dupFinallyPos = strpos($dupBranch, 'finally');
    $dupReleasePos = strpos($dupBranch, "receipt_lock_release('mirza_receipt_gate')");
    check("{$adminPath} dup_override_ gates with override before claim", $dupGatePos !== false && $dupClaimPos !== false && $dupGatePos < $dupClaimPos);
    check("{$adminPath} dup_override_ captures previous status before claim", $dupPrevPos !== false && $dupClaimPos !== false && $dupPrevPos < $dupClaimPos);
    check("{$adminPath} dup_override_ records override after guarded claim and before credit", $dupGuardPos !== false && $dupRecordPos !== false && $dupCreditPos !== false && $dupGuardPos < $dupRecordPos && $dupRecordPos < $dupCreditPos);
    check("{$adminPath} dup_override_ releases lock in finally", $dupFinallyPos !== false && $dupReleasePos !== false && $dupFinallyPos < $dupReleasePos && strpos($dupBranch, "receipt_lock_acquire('mirza_receipt_gate', 5)") !== false);
    // Final-review fix 1 (vpnbot): record_override failure rolls the claim back before any credit.
    $dupRecordFailureSlice = ($dupRecordPos !== false && $dupCreditPos !== false && $dupCreditPos > $dupRecordPos)
        ? substr($dupBranch, $dupRecordPos, $dupCreditPos - $dupRecordPos) : '';
    check("{$adminPath} dup_override_ record failure rolls back to previous status before credit", $dupRecordFailureSlice !== ''
        && strpos($dupRecordFailureSlice, "UPDATE Payment_report SET payment_Status = ?") !== false
        && strpos($dupRecordFailureSlice, '$rollback->execute([$previousPaymentStatus, $order_id, $ApiToken]);') !== false
        && strpos($dupRecordFailureSlice, "clearSelectCache('Payment_report')") !== false
        && strpos($dupRecordFailureSlice, "mirzaReportCriticalError('vpnbot_payment'") !== false
        && strpos($dupRecordFailureSlice, 'DirectPaymentbot($order_id)') === false);
    check("{$adminPath} dup_override_ is admin-only via file top guard", strpos($admin, '!in_array($from_id, $admin_idsmain)') !== false && strpos($admin, '!in_array($from_id, $admin_ids)') !== false && strpos($admin, '!in_array($from_id, $admin_idsmain)') < strpos($admin, "preg_match('/^dup_override_(\\w+)\$/'"));
}

echo "\n== vpnbot DirectPaymentbot balance write ==\n";
foreach ($funcCopies as $funcPath) {
    $func = src($funcPath);
    $body = functionBody($func, 'DirectPaymentbot');
    check("{$funcPath} DirectPaymentbot is defined", $body !== '');
    check(
        "{$funcPath} locks the user balance file during read-modify-write",
        strpos($body, 'flock($balanceHandle, LOCK_EX)') !== false
        && strpos($body, 'flock($balanceHandle, LOCK_UN)') !== false
    );
    check(
        "{$funcPath} reads and decodes the balance before adding",
        strpos($body, 'stream_get_contents($balanceHandle)') !== false
        && strpos($body, 'json_decode($rawBalance, true)') !== false
        && strpos($body, 'is_array($userbalance)') !== false
    );
    check(
        "{$funcPath} checks rewind, truncate, short write, and flush",
        strpos($body, '!rewind($balanceHandle)') !== false
        && strpos($body, '!ftruncate($balanceHandle, 0)') !== false
        && strpos($body, '$writtenBytes !== strlen($encodedBalance)') !== false
        && strpos($body, '!fflush($balanceHandle)') !== false
    );
    check(
        "{$funcPath} fails the credit when the balance write failed",
        strpos($body, 'if (!$balanceWritten)') !== false
        && strpos($body, "return ['ok' => false, 'code' => 'balance_write_failed'];") !== false
    );
    check(
        "{$funcPath} reports a critical error on a failed write",
        strpos($body, 'mirzaReportCriticalError') !== false
    );
    check(
        "{$funcPath} cannot retry a payment after the wallet commit",
        strpos($body, 'catch (Throwable $postCreditError)') !== false
        && strpos($body, "return ['ok' => true, 'balance' => \$Balance_confrim];") !== false
    );
    $writeGuardPos = strpos($body, 'if (!$balanceWritten)');
    $markPaidPos = strpos($body, 'update("Payment_report","payment_Status","paid"');
    $markPaidSpacedPos = strpos($body, 'update("Payment_report", "payment_Status", "paid"');
    if ($markPaidPos === false) {
        $markPaidPos = $markPaidSpacedPos;
    }
    check(
        "{$funcPath} never marks paid before a confirmed balance write",
        $writeGuardPos !== false
        && $markPaidPos !== false
        && $writeGuardPos < $markPaidPos
    );
    check(
        "{$funcPath} no longer uses unchecked file_put_contents for the credit",
        strpos($body, 'file_put_contents("data/') === false
    );
    check(
        "{$funcPath} restores the original balance file on a failed write",
        strpos($body, 'fwrite($balanceHandle, $rawBalance)') !== false
    );
}

echo "\n== vpnbot wallet file helper ==\n";
foreach ($funcCopies as $funcPath) {
    $func = src($funcPath);
    $walletBody = functionBody($func, 'wallet_update');
    check("{$funcPath} defines wallet_update", $walletBody !== '');
    check(
        "{$funcPath} wallet_update locks the wallet file",
        strpos($walletBody, 'flock($handle, LOCK_EX)') !== false
        && strpos($walletBody, 'flock($handle, LOCK_UN)') !== false
    );
    check(
        "{$funcPath} wallet_update re-reads under the lock",
        strpos($walletBody, 'stream_get_contents($handle)') !== false
        && strpos($walletBody, 'json_decode($raw, true)') !== false
    );
    check(
        "{$funcPath} wallet_update checks the write",
        strpos($walletBody, '$written !== strlen($encoded)') !== false
        && strpos($walletBody, '!fflush($handle)') !== false
    );
    check(
        "{$funcPath} wallet_update restores the old contents on failure",
        strpos($walletBody, '@fwrite($handle, $raw)') !== false
    );
}
foreach (['vpnbot/Default/index.php', 'vpnbot/update/index.php'] as $indexPath) {
    $index = src($indexPath);
    check(
        "{$indexPath} routes both wallet updates through the helper",
        substr_count($index, 'wallet_update("data/$from_id/$from_id.json"') === 2
    );
    check(
        "{$indexPath} has no unlocked wallet read-modify-write",
        strpos($index, 'file_put_contents("data/$from_id/$from_id.json", json_encode') === false
    );
}
foreach ($adminCopies as $adminPath) {
    $admin = src($adminPath);
    check("{$adminPath} routes both wallet updates through the helper", substr_count($admin, 'wallet_update(') === 2);
    check(
        "{$adminPath} has no unlocked wallet read-modify-write",
        strpos($admin, 'file_put_contents("data/{$user[\'Processing_value\']}') === false
    );
}

echo "\n";
if ($failures > 0) {
    echo "FAILURES: {$failures}\n";
    exit(1);
}

echo "PASS: {$passed} checks\n";
exit(0);
