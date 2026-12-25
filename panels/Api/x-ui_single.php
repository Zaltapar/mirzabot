<?php
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../request.php';
ini_set('error_log', 'error_log');

function get_clinets($username, $panel)
{
    $url = $panel['url_panel'] . "/panel/api/clients/get/" . rawurlencode($username);
    $headers = array(
        'Accept: application/json',
        'Content-Type: application/json',
    );
    $req = new CurlRequest($url);
    $req->setHeaders($headers);
    $req->setBearerToken($panel['password_panel']);
    $response = $req->get();
    return $response;
}
function addClient($panel, $usernameac, $Expire, $subId, $Total, $inboundid, $name_product, $note = "", $limitIp = 0)
{
    if ($name_product == "usertest") {
        if ($panel['on_hold_test'] == "1") {
            if ($Expire == 0) {
                $timeservice = 0;
            } else {
                $timelast = $Expire - time();
                $timeservice = -intval(($timelast / 86400) * 86400000);
            }
        } else {
            $timeservice = $Expire * 1000;
        }
    } else {
        if ($panel['conecton'] == "onconecton") {
            if ($Expire == 0) {
                $timeservice = 0;
            } else {
                $timelast = $Expire - time();
                $timeservice = -intval(($timelast / 86400) * 86400000);
            }
        } else {
            $timeservice = $Expire * 1000;
        }
    }
    $data = [
        "email" => $usernameac,
        "totalGB" => $Total,
        "expiryTime" => $timeservice,
        "tgId" => 0,
        "comment" => $note,
        "enable" => true,
        "subId" => $subId
    ];
    if (intval($limitIp) > 0) {
        $data["limitIp"] = intval($limitIp);
    }
    $config = array(
        "inboundIds" => json_decode($inboundid, true),
        'client' => $data
    );
    $configpanel = json_encode($config, true);
    $url = $panel['url_panel'] . '/panel/api/clients/add';
    $headers = array(
        'Accept: application/json',
        'Content-Type: application/json',
    );
    $req = new CurlRequest($url);
    $req->setHeaders($headers);
    $req->setBearerToken($panel['password_panel']);
    $response = $req->post($configpanel);
    return $response;
}
function updateClient($panel, $uuid, array $config)
{

    $configpanel = json_encode($config, true);
    $url = $panel['url_panel'] . '/panel/api/clients/update/' . $uuid;
    $headers = array(
        'Accept: application/json',
        'Content-Type: application/json',
    );
    $req = new CurlRequest($url);
    $req->setHeaders($headers);
    $req->setBearerToken($panel['password_panel']);
    $response = $req->post($configpanel);
    return $response;
}
function ResetUserDataUsagex_uisin($usernamepanel, $panel)
{
    $url = $panel['url_panel'] . "/panel/api/clients/resetTraffic/" . rawurlencode($usernamepanel);
    $headers = array(
        'Accept: application/json',
        'Content-Type: application/json',
    );
    $req = new CurlRequest($url);
    $req->setHeaders($headers);
    $req->setBearerToken($panel['password_panel']);
    $response = $req->post(array());
    return $response;
}
function removeClient($panel, $username)
{
    $url = $panel['url_panel'] . "/panel/api/clients/del/" . rawurlencode($username);
    $headers = array(
        'Accept: application/json',
        'Content-Type: application/json',
    );
    $req = new CurlRequest($url);
    $req->setHeaders($headers);
    $req->setBearerToken($panel['password_panel']);
    $response = $req->post(array());
    return $response;
}
function status_server_xui($panel)
{
    $url = $panel['url_panel'] . "/panel/api/server/status";
    $headers = array(
        'Accept: application/json',
        'Content-Type: application/json',
    );
    $req = new CurlRequest($url);
    $req->setHeaders($headers);
    $req->setBearerToken($panel['password_panel']);
    $response = $req->get();
    return $response;
}
function attach_service($panel, $username, $configpanel)
{
    $url = $panel['url_panel'] . "/panel/api/clients/" . rawurlencode($username) . "/attach";
    $headers = array(
        'Accept: application/json',
        'Content-Type: application/json',
    );
    $req = new CurlRequest($url);
    $req->setHeaders($headers);
    $req->setBearerToken($panel['password_panel']);
    $response = $req->post($configpanel);
    return $response;
}

function used_data_3xui($panel, $username)
{
    $url = $panel['url_panel'] . "/panel/api/clients/traffic/" . rawurlencode($username);
    $headers = array(
        'Accept: application/json',
        'Content-Type: application/json',
    );
    $req = new CurlRequest($url);
    $req->setHeaders($headers);
    $req->setBearerToken($panel['password_panel']);
    $response = $req->get();
    return $response;
}

function xui_single_list_inbounds($panel)
{
    $base = rtrim((string) ($panel['url_panel'] ?? ''), '/');
    if ($base === '') {
        return ['error' => 'missing_panel_url'];
    }
    $endpoints = [
        '/panel/api/inbounds/list',
        '/panel/api/inbounds',
    ];
    $last = null;
    foreach ($endpoints as $path) {
        $url = $base . $path;
        $headers = array(
            'Accept: application/json',
            'Content-Type: application/json',
        );
        $req = new CurlRequest($url);
        $req->setHeaders($headers);
        $req->setBearerToken($panel['password_panel']);
        $response = $req->get();
        $last = $response;
        if (!empty($response['error'])) {
            continue;
        }
        $status = (int) ($response['status'] ?? 0);
        if ($status === 404 || $status === 405) {
            continue;
        }
        if ($status < 200 || $status >= 300) {
            continue;
        }
        $body = json_decode((string) ($response['body'] ?? ''), true);
        if (!is_array($body)) {
            continue;
        }
        if (isset($body['success']) && $body['success'] === false) {
            continue;
        }
        // Normalize to list of inbound objects.
        $obj = $body['obj'] ?? null;
        if (is_array($obj)) {
            // Some APIs return {"obj":{"inbounds":[...]}}; most return list.
            if (isset($obj['inbounds']) && is_array($obj['inbounds'])) {
                $obj = $obj['inbounds'];
            }
            if (array_keys($obj) !== range(0, count($obj) - 1) && isset($obj['settings'])) {
                $obj = [$obj];
            }
            return ['ok' => true, 'inbounds' => array_values($obj), 'endpoint' => $path];
        }
        // Some forks return list at top-level.
        if (array_is_list($body) && !empty($body) && is_array($body[0])) {
            return ['ok' => true, 'inbounds' => $body, 'endpoint' => $path];
        }
    }
    return is_array($last) ? $last : ['error' => 'list_inbounds_failed'];
}