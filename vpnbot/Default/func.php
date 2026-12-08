<?php

function readJsonFileIfExists($path, $default = [])
{
    if (!is_file($path)) {
        return $default;
    }

    $content = file_get_contents($path);
    if ($content === false || $content === '') {
        return $default;
    }

    $decoded = json_decode($content, true);
    return is_array($decoded) ? $decoded : $default;
}

/**
 * Atomically update a vpnbot wallet JSON file.
 *
 * Every read-modify-write of data/<id>/<id>.json must go through this helper:
 * it locks the file, re-reads the current contents under the lock, and only
 * replaces the file after a fully checked write.
 */
function wallet_update($path, callable $mutate)
{
    $handle = @fopen($path, 'c+');
    if ($handle === false) {
        error_log('wallet_update: could not open ' . $path);
        return false;
    }
    $updated = false;
    $lockAcquired = false;
    try {
        if (!flock($handle, LOCK_EX)) {
            error_log('wallet_update: flock failed for ' . $path);
        } else {
            $lockAcquired = true;
            $raw = stream_get_contents($handle);
            $wallet = ($raw === false || trim($raw) === '') ? [] : json_decode($raw, true);
            if (!is_array($wallet)) {
                error_log('wallet_update: invalid JSON in ' . $path);
            } else {
                $wallet = $mutate($wallet);
                $encoded = is_array($wallet) ? json_encode($wallet) : false;
                if ($encoded === false) {
                    error_log('wallet_update: encode failed for ' . $path);
                } elseif (!rewind($handle) || !ftruncate($handle, 0)) {
                    error_log('wallet_update: truncate failed for ' . $path);
                } else {
                    $written = fwrite($handle, $encoded);
                    if ($written === false || $written !== strlen($encoded) || !fflush($handle)) {
                        error_log('wallet_update: write failed for ' . $path);
                    } else {
                        $updated = true;
                    }
                }
                if (!$updated) {
                    // Keep the previous contents if the replacement failed.
                    @rewind($handle);
                    @ftruncate($handle, 0);
                    @fwrite($handle, $raw);
                    @fflush($handle);
                }
            }
        }
    } catch (Throwable $e) {
        error_log('wallet_update: ' . $path . ': ' . $e->getMessage());
    } finally {
        if ($lockAcquired) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);
    }
    return $updated;
}

function DirectPaymentbot($order_id,$image = 'images.jpg'){
    global $pdo,$ManagePanel,$textbotlang,$keyboardextendfnished,$keyboard,$Confirm_pay,$from_id,$message_id,$datatextbot;
    $setting = select("setting", "*");
    $Payment_report = select("Payment_report", "*", "id_order", $order_id,"select", ['cache' => false]);
    if (!is_array($Payment_report)) {
        mirzaReportCriticalError('vpnbot_payment', 'order=' . $order_id . ' not found in DirectPaymentbot');
        return ['ok' => false, 'code' => 'not_found'];
    }
    $format_price_cart = number_format($Payment_report['price']);
    $Balance_id = select("user", "*", "id", $Payment_report['id_user'],"select");
    if (!is_array($Balance_id)) {
        mirzaReportCriticalError('vpnbot_payment', 'order=' . $order_id . ' user=' . $Payment_report['id_user'] . ' not found in DirectPaymentbot');
        return ['ok' => false, 'code' => 'user_not_found'];
    }
    $balanceFile = "data/{$Payment_report['id_user']}/{$Payment_report['id_user']}.json";
    if (!is_file($balanceFile)) {
        mirzaReportCriticalError('vpnbot_payment', 'order=' . $order_id . ' balance file missing: ' . $balanceFile);
        return ['ok' => false, 'code' => 'balance_missing'];
    }
    $balanceHandle = @fopen($balanceFile, 'c+');
    if ($balanceHandle === false) {
        mirzaReportCriticalError('vpnbot_payment', 'order=' . $order_id . ' balance file open failed: ' . $balanceFile);
        return ['ok' => false, 'code' => 'balance_open_failed'];
    }
    $balanceWritten = false;
    $balanceWriteError = '';
    $lockAcquired = false;
    $Balance_confrim = 0;
    try {
        if (!flock($balanceHandle, LOCK_EX)) {
            $balanceWriteError = 'flock failed';
        } else {
            $lockAcquired = true;
            $rawBalance = stream_get_contents($balanceHandle);
            if ($rawBalance === false || trim($rawBalance) === '') {
                $balanceWriteError = 'balance file empty or unreadable';
            } else {
                $userbalance = json_decode($rawBalance, true);
                if (!is_array($userbalance)) {
                    $balanceWriteError = 'balance file is not valid JSON';
                } else {
                    if (!array_key_exists('Balance', $userbalance)) {
                        $userbalance['Balance'] = 0;
                    }
                    $Balance_confrim = intval($userbalance['Balance']) + intval($Payment_report['price']);
                    $userbalance['Balance'] = $Balance_confrim;
                    $encodedBalance = json_encode($userbalance);
                    if ($encodedBalance === false) {
                        $balanceWriteError = 'balance encode failed';
                    } elseif (!rewind($balanceHandle) || !ftruncate($balanceHandle, 0)) {
                        $balanceWriteError = 'balance file truncate failed';
                    } else {
                        $writtenBytes = fwrite($balanceHandle, $encodedBalance);
                        if ($writtenBytes === false || $writtenBytes !== strlen($encodedBalance) || !fflush($balanceHandle)) {
                            $balanceWriteError = 'balance file write failed';
                        } else {
                            $balanceWritten = true;
                        }
                    }
                    if (!$balanceWritten) {
                        // Best effort: put the original wallet contents back so a
                        // failed credit does not destroy an existing balance.
                        @rewind($balanceHandle);
                        @ftruncate($balanceHandle, 0);
                        @fwrite($balanceHandle, $rawBalance);
                        @fflush($balanceHandle);
                    }
                }
            }
        }
    } catch (Throwable $balanceError) {
        $balanceWriteError = $balanceError->getMessage();
    } finally {
        if ($lockAcquired) {
            flock($balanceHandle, LOCK_UN);
        }
        fclose($balanceHandle);
    }
    if (!$balanceWritten) {
        mirzaReportCriticalError('vpnbot_payment', 'order=' . $order_id . ' balance write failed: ' . $balanceWriteError . '; payment must not stay paid');
        return ['ok' => false, 'code' => 'balance_write_failed'];
    }
    // The caller already claimed the payment as paid. A failure after the
    // balance commit must not make the caller retry and double-credit it.
    try {
        update("user","Processing_value","0", "id",$Balance_id['id']);
        update("user","Processing_value_one","0", "id",$Balance_id['id']);
        update("user","Processing_value_tow","0", "id",$Balance_id['id']);
        update("user","Processing_value_four","0", "id",$Balance_id['id']);
        update("Payment_report","payment_Status","paid","id_order",$Payment_report['id_order']);
        $Payment_report['price'] = number_format($Payment_report['price'], 0);
        $format_price_cart = $Payment_report['price'];
        if($Payment_report['Payment_Method'] == "cart to cart" or   $Payment_report['Payment_Method'] == "arze digital offline"){
        $textconfrom = "⭕️ یک پرداخت جدید انجام شده است
        افزایش موجودی.
👤 شناسه کاربر: <code>{$Balance_id['id']}</code>
🛒 کد پیگیری پرداخت: {$Payment_report['id_order']}
⚜️ نام کاربری: @{$Balance_id['username']}
💸 مبلغ پرداختی: $format_price_cart تومان
✍️ توضیحات : {$Payment_report['dec_not_confirmed']}";
        Editmessagetext($from_id, $message_id, $textconfrom, $Confirm_pay);
        }
        sendmessage($Payment_report['id_user'], "💎 کاربر گرامی مبلغ {$Payment_report['price']} تومان به کیف پول شما واریز گردید با تشکراز پرداخت شما.
                
🛒 کد پیگیری شما: {$Payment_report['id_order']}", null, 'HTML');
    } catch (Throwable $postCreditError) {
        mirzaReportCriticalError('vpnbot_payment', 'order=' . $order_id . ' credited but post-credit step failed: ' . $postCreditError->getMessage());
    }
    return ['ok' => true, 'balance' => $Balance_confrim];
}
function channel_check($id_channel){
    global $from_id;
        if (isTelegramChatIdEmpty($id_channel)) {
            return [];
        }
        $chat_id = normalizeTelegramChatId((string) $id_channel);
        if ($chat_id === '' || isTelegramChatIdEmpty($chat_id)) {
            return [];
        }
        $channel_link = array();
         $response = telegram('getChatMember',[
                'chat_id' => $chat_id,
                'user_id' => $from_id
                ]);
            if($response['ok']){
        if(!in_array($response['result']['status'], ['member', 'creator', 'administrator'])){
                $channel_link[] = $id_channel;
            }
        }
        
        if(count($channel_link) == 0){
            return [];
        }else{
            return $channel_link;
        }
}
