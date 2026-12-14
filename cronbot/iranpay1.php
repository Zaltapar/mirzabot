<?php
require_once __DIR__ . '/guard.php';
mirza_cron_guard_or_exit();

chdir(__DIR__);
ini_set('error_log', 'error_log');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../jdf.php';
require_once __DIR__ . '/../function.php';
require __DIR__ . '/../vendor/autoload.php';
$ManagePanel = new ManagePanel();
$setting = select("setting", "*", null, null, "select");
$paymentreports = select("topicid", "idreport", "report", "paymentreport", "select")['idreport'];
$textbotlang = languagechange();
$list_service = $pdo->prepare("SELECT * FROM Payment_report WHERE payment_Status = 'Unpaid' AND Payment_Method = 'Currency Rial 3' ORDER BY RAND() LIMIT 10");
$list_service->execute();
while ($Payment_report = ($list_service)->fetch(PDO::FETCH_ASSOC)) {
    $StatusPayment = verifpay($Payment_report['dec_not_confirmed']);
    if (!is_string($StatusPayment))
        continue;
    $StatusPayment = json_decode($StatusPayment, true);
    if (!is_array($StatusPayment))
        continue;
    if (!$StatusPayment['success'])
        continue;
    if ($StatusPayment['data']['status'] != "approved")
        continue;
    if (!claimPaymentPaid($Payment_report['id_order']))
        continue;
    update("Payment_report", "dec_not_confirmed", json_encode($StatusPayment['data']), "id_order", $Payment_report['id_order']);
    try {
        $directPaymentResult = DirectPayment($Payment_report['id_order']);
    } catch (Throwable $directPaymentError) {
        mirzaReportPaymentFailure('iranpay1-cron', $Payment_report['id_order'], $directPaymentError);
        continue;
    }
    $pricecashback = select("PaySetting", "ValuePay", "NamePay", "chashbackiranpay1", "select")['ValuePay'];
    $Balance_id = select("user", "*", "id", $Payment_report['id_user'], "select");
    $reconciledRow = select("Payment_report", "reconciled", "id_order", $Payment_report['id_order'], "select", ['cache' => false]);
    $reconciledState = strtolower(trim((string) (is_array($reconciledRow) ? ($reconciledRow['reconciled'] ?? '') : '')));
    $deliveredOk = ($directPaymentResult['ok'] ?? false) && $reconciledState !== 'held_limit';
    if ($deliveredOk && $pricecashback != "0" && !mirzaPaymentWasRefunded($Payment_report['id_order'])) {
        $result = ($Payment_report['price'] * $pricecashback) / 100;
        addBalance($Balance_id['id'], $result);
        $text_report = sprintf($textbotlang['users']['Balance']['giftDepositIranpay'], $result);
        sendmessage($Balance_id['id'], $text_report, null, 'HTML');
    }
    $text_reportpayment = sprintf($textbotlang['Admin']['reportgroup']['newPaymentIranpay'], $Balance_id['username'], $Balance_id['id'], $Payment_report['price']);
    if (strlen($setting['Channel_Report']) > 0) {
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $paymentreports,
            'text' => $text_reportpayment,
            'parse_mode' => "HTML"
        ]);
    }
    update("Payment_report", "dec_not_confirmed", json_encode($StatusPayment), "id_order", $Payment_report['id_order']);
}