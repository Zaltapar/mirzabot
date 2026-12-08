<?php
ini_set('error_log', 'error_log');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../panels/Api/Marzban.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../panels.php';
$ManagePanel = new ManagePanel();
header('Content-Type: text/plain; charset=utf-8');
$url = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$parts = explode("/sub/", (string) $url);
$token = trim($parts[1] ?? '');
if ($token === '' || !preg_match('/^[a-f0-9]{4,64}$/i', $token)) {
    echo "ERROR!";
    exit;
}
try {
    $nameloc = select("invoice", "*", "id_invoice", $token, "select");
    if (!is_array($nameloc)) {
        echo "ERROR!";
        exit;
    }
    $DataUserOut = $ManagePanel->DataUser($nameloc['Service_location'], $nameloc['username']);
    if (
        is_array($DataUserOut)
        && ($DataUserOut['status'] ?? '') !== 'Unsuccessful'
        && (array_key_exists('used_traffic', $DataUserOut) || array_key_exists('data_limit', $DataUserOut) || array_key_exists('expire', $DataUserOut))
    ) {
        $subUsed = is_numeric($DataUserOut['used_traffic'] ?? null) ? max(0, (int) $DataUserOut['used_traffic']) : 0;
        $subTotal = is_numeric($DataUserOut['data_limit'] ?? null) ? max(0, (int) $DataUserOut['data_limit']) : 0;
        $subExpire = 0;
        $subExpireRaw = $DataUserOut['expire'] ?? null;
        if (is_numeric($subExpireRaw)) {
            $subExpire = max(0, (int) $subExpireRaw);
        } elseif (is_string($subExpireRaw) && $subExpireRaw !== '') {
            $subExpireParsed = strtotime($subExpireRaw);
            if ($subExpireParsed !== false) {
                $subExpire = max(0, $subExpireParsed);
            }
        }
        // The panel API exposes combined traffic only, so report it as download.
        header(sprintf('subscription-userinfo: upload=%d; download=%d; total=%d; expire=%d', 0, $subUsed, $subTotal, $subExpire));
    }
    $config = "";
    if (is_array($DataUserOut) && isset($DataUserOut['links']) && is_array($DataUserOut['links'])) {
        foreach ($DataUserOut['links'] as $Links) {
            $config .= $Links . "\r\r";
        }
    }
    echo $config;
} catch (Throwable $e) {
    error_log('sub endpoint error: ' . $e->getMessage());
    echo "Error!";
}
