<?php
require_once __DIR__ . '/guard.php';
mirza_cron_guard_or_exit();

chdir(__DIR__);
date_default_timezone_set('Asia/Tehran');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../function.php';
$textbotlang = languagechange();
if(!is_file('info'))return;
if(!is_file('users.json'))return;


$userid = json_decode(file_get_contents('users.json'));
if (!is_array($userid)) {
    $userid = [];
}
$info = [];
if(is_file('info')){
$decodedInfo = json_decode(file_get_contents('info'),true);
$info = is_array($decodedInfo) ? $decodedInfo : [];
}
$count = 0;
if(count($userid) == 0){
    if(isset($info['id_admin'])){
    if (!empty($info['id_message'])) {
    deletemessage($info['id_admin'], $info['id_message']);
    }
    sendmessage($info['id_admin'], $textbotlang['Admin']['messageBulk']['done'], null, 'HTML');
    unlink('info');
    unlink('users.json');
    }
    return;
    
}
$count_remein = count($userid);
// Never dequeue against a missing or corrupt broadcast record: a stale info
// file would send the wrong text to 20 users, so wait for the next tick.
$infoType = (string) ($info['type'] ?? '');
if (!in_array($infoType, ['sendmessage', 'xdaynotmessage', 'unpinmessage', 'forwardmessage'], true)) {
    return;
}
$infoAdmin = (int) ($info['id_admin'] ?? 0);
$infoPing = (string) ($info['pingmessage'] ?? 'no');
$infoBtn = (string) ($info['btnmessage'] ?? 'none');
if (!in_array($infoBtn, ['none', 'buy', 'start', 'usertestbtn', 'helpbtn', 'affiliatesbtn', 'addbalance'], true)) {
    $infoBtn = 'none';
}
$textprocces = sprintf($textbotlang['Admin']['messageBulk']['progress'], $count_remein);
$cancelmessage = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['keyboard']['cancelOperation'], 'callback_data' => 'cancel_sendmessage'],
            ],
        ]
    ]);
if (!empty($info['id_message'])) {
Editmessagetext($infoAdmin, $info['id_message'],$textprocces, $cancelmessage);
}
$keyboardbuy = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['textbot']['sell'], 'callback_data' => 'buy'],
            ],
        ]
    ]);
$keyboardstart = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['keyboard']['start'], 'callback_data' => 'start'],
            ],
        ]
    ]);
$keyboardusertest = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['textbot']['userTest'], 'callback_data' => 'usertestbtn'],
            ],
        ]
    ]);
$keyboardhelpbtn = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['textbot']['help'], 'callback_data' => 'helpbtn'],
            ],
        ]
    ]);
$keyboardaffiliates = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['textbot']['affiliates'], 'callback_data' => 'affiliatesbtn'],
            ],
        ]
    ]);
$keyboardaddbalance = json_encode([
        'inline_keyboard' => [
            [
                ['text' => $textbotlang['textbot']['addBalance'], 'callback_data' => 'Add_Balance'],
            ],
        ]
    ]);
for ($i = 0; $i < 20; $i++) {
    if (!isset($userid[0])) {
        break;
    }
    $iduser = $userid[0];
    unset($userid[0]);
    $userid = array_values($userid);
    $msgtext = (isset($iduser->text) && is_string($iduser->text) && $iduser->text !== '') ? $iduser->text : ($info['message'] ?? '');
    if ($infoType == "unpinmessage") {
        unpinmessage($iduser->id);
    } elseif ($infoType == "sendmessage" or $infoType == "xdaynotmessage") {
        if ($infoBtn == "none") {
            $meesage = sendmessage($iduser->id, $msgtext, null, 'HTML');
        } elseif ($infoBtn == "buy") {
            $meesage = sendmessage($iduser->id, $msgtext, $keyboardbuy, 'HTML');
        } elseif ($infoBtn == "start") {
            $meesage = sendmessage($iduser->id, $msgtext, $keyboardstart, 'HTML');
        } elseif ($infoBtn == "usertestbtn") {
            $meesage = sendmessage($iduser->id, $msgtext, $keyboardusertest, 'HTML');
        } elseif ($infoBtn == "helpbtn") {
            $meesage = sendmessage($iduser->id, $msgtext, $keyboardhelpbtn, 'HTML');
        } elseif ($infoBtn == "affiliatesbtn") {
            $meesage = sendmessage($iduser->id, $msgtext, $keyboardaffiliates, 'HTML');
        } elseif ($infoBtn == "addbalance") {
            $meesage = sendmessage($iduser->id, $msgtext, $keyboardaddbalance, 'HTML');
        }

        if ($meesage['ok'] == false and $meesage['description'] == "Forbidden: bot was blocked by the user") {
            $invoicecount = select("invoice", "*", "id_user", $iduser->id, "count");
            $userinfo = select("user", "Balance", "id", $iduser->id, "select");
            if ($invoicecount == 0 and $userinfo['Balance'] == 0) {
                $Id_user = $iduser->id;
                $stmt = $pdo->prepare("DELETE FROM user WHERE id = :mp1");
                $stmt->execute([':mp1' => $Id_user]);
            }
        }

        if ($meesage['ok'] and $infoPing == "yes") {
            pinmessage($iduser->id, $meesage['result']['message_id']);
        }
    } elseif ($infoType == "forwardmessage") {
        $meesage = forwardMessage($infoAdmin, ($info['message'] ?? ''), $iduser->id);
        if ($meesage['ok'] and $infoPing == "yes") {
            pinmessage($iduser->id, $meesage['result']['message_id']);
        }
    }
}

file_put_contents('users.json',json_encode($userid,true));