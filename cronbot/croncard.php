<?php
require_once __DIR__ . '/guard.php';
mirza_cron_guard_or_exit();

chdir(__DIR__);
ini_set('error_log', 'error_log');
date_default_timezone_set('Asia/Tehran');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../keyboard.php';
require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../jdf.php';
$ManagePanel = new ManagePanel();
$setting = select("setting", "*");
if ($setting['Bot_Status'] == "botstatusoff")
    return;
$autoconfirm = select("PaySetting", "ValuePay", "NamePay", "autoconfirmcart", "select")['ValuePay'];
if ($autoconfirm != "onauto")
    return;
$paymentreports = select("topicid", "idreport", "report", "paymentreport", "select")['idreport'];
$textbotlang = languagechange();
$list_Exceptions = select("PaySetting", "ValuePay", "NamePay", "Exception_auto_cart", "select")['ValuePay'];
$list_Exceptions = is_string($list_Exceptions) ? json_decode($list_Exceptions, true) : [];
if (!is_array($list_Exceptions)) {
    $list_Exceptions = [];
}
$autoconfirmmaxRaw = select("PaySetting", "ValuePay", "NamePay", "autoconfirmmax", "select")['ValuePay'] ?? null;
$autoconfirmmax = normalize_non_negative_amount($autoconfirmmaxRaw);
if ($autoconfirmmax === null) {
    mirzaReportCriticalError(
        'croncard',
        'auto-confirm skipped: invalid autoconfirmmax value ' . (string) $autoconfirmmaxRaw
    );
    return;
}
$timecheck = $setting['timeauto_not_verify'] * 60;
$stmt = $pdo->prepare("SELECT * FROM Payment_report WHERE payment_Status = 'waiting' AND (Payment_Method = 'cart to cart' OR Payment_Method = 'arze digital offline') AND bottype IS NULL");
$stmt->execute();
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    if ($row['at_updated'] == null)
        continue;
    $since_start = time() - strtotime($row['at_updated']);
    if ($since_start >= $timecheck + 3600)
        continue;
    if ($since_start <= $timecheck)
        continue;
    $Payment_report = $row;
    if (in_array($Payment_report['id_user'], $list_Exceptions))
        continue;
    if ($Payment_report['payment_Status'] == "paid") {
        continue;
    }
    if (empty($Payment_report['message_id'])) {
        continue;
    }
    $paymentAmount = normalize_amount_input($Payment_report['price'] ?? null);
    if ($paymentAmount === null || $paymentAmount <= 0) {
        mirzaReportCriticalError(
            'croncard',
            'order=' . $Payment_report['id_order'] . ' auto-confirm skipped: invalid payment amount ' . (string) ($Payment_report['price'] ?? '')
        );
        continue;
    }
    if ($autoconfirmmax > 0 && $paymentAmount > $autoconfirmmax) {
        continue;
    }
    $linkedOrder = paymentOrder($Payment_report['id_order']);
    $linkedInvoice = $linkedOrder['invoice'];
    $linkedService = $linkedOrder['service'];
    if (is_array($linkedInvoice) || is_array($linkedService)) {
        $expectedAmount = is_array($linkedInvoice)
            ? normalize_amount_input($linkedInvoice['payable_amount'] ?? null)
            : normalize_amount_input($linkedService['payable_amount'] ?? null);
        if ($expectedAmount === null || $expectedAmount <= 0 || $paymentAmount !== $expectedAmount) {
            mirzaReportCriticalError(
                'croncard',
                'order=' . $Payment_report['id_order'] . ' auto-confirm skipped: payment amount ' . $paymentAmount . ' does not match linked order payable amount ' . ($expectedAmount === null ? 'invalid' : $expectedAmount)
            );
            continue;
        }
    }
    $skipRow = false;
    $directPaymentResult = null;
    $receiptGateLockHeld = receipt_lock_acquire('mirza_receipt_gate', 5);
    try {
        $receiptGate = receipt_paid_gate($Payment_report['id_order'], false, '');
        if (!($receiptGate['allowed'] ?? false)) {
            mirzaReportCriticalError(
                'croncard',
                'order=' . $Payment_report['id_order'] . ' duplicate receipt skipped: auto-confirm blocked by receipt_paid_gate'
            );
            $skipRow = true;
        } else {
            $stmtPaid = $pdo->prepare("UPDATE Payment_report SET payment_Status = 'paid', dec_not_confirmed = ? WHERE id_order = ? AND payment_Status = 'waiting' AND receipt_duplicate_of_order_id IS NULL");
            $stmtPaid->execute([$textbotlang['common']['labels']['autoConfirmedByBot'], $Payment_report['id_order']]);
            clearSelectCache('Payment_report');
            if ($stmtPaid->rowCount() === 0) {
                $skipRow = true;
            } else {
                try {
                    $directPaymentResult = DirectPayment($Payment_report['id_order'], "../images.jpg");
                } catch (Throwable $directPaymentError) {
                    mirzaReportPaymentFailure('croncard', $Payment_report['id_order'], $directPaymentError);
                    $skipRow = true;
                }
            }
        }
    } catch (Throwable $receiptGateError) {
        mirzaReportCriticalError(
            'croncard',
            'order=' . $Payment_report['id_order'] . ' auto-confirm failed: ' . $receiptGateError->getMessage()
        );
        $skipRow = true;
    } finally {
        if ($receiptGateLockHeld) {
            receipt_lock_release('mirza_receipt_gate');
        }
    }
    if ($skipRow)
        continue;
    $pricecashback = select("PaySetting", "ValuePay", "NamePay", "chashbackcart", "select")['ValuePay'];
    $Balance_id = select("user", "*", "id", $Payment_report['id_user'], "select");
    $reconciledRow = select("Payment_report", "reconciled", "id_order", $Payment_report['id_order'], "select", ['cache' => false]);
    $reconciledState = strtolower(trim((string) (is_array($reconciledRow) ? ($reconciledRow['reconciled'] ?? '') : '')));
    $deliveredOk = ($directPaymentResult['ok'] ?? false) && $reconciledState !== 'held_limit';
    if ($deliveredOk && $pricecashback != "0" && !mirzaPaymentWasRefunded($Payment_report['id_order'])) {
        $result = ($paymentAmount * $pricecashback) / 100;
        addBalance($Balance_id['id'], $result);
        $pricecashback = number_format($pricecashback);
        $text_report = sprintf($textbotlang['users']['Balance']['giftDeposit'], $result);
        sendmessage($Balance_id['id'], $text_report, null, 'HTML');
    }
    $text_reportpayment = sprintf($textbotlang['Admin']['reportgroup']['newPaymentAutoConfirm'], $Balance_id['id'], $paymentAmount, $Payment_report['Payment_Method']);
    if ($deliveredOk && strlen($setting['Channel_Report']) > 0) {
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $paymentreports,
            'text' => $text_reportpayment,
            'parse_mode' => "HTML"
        ]);
    }
}