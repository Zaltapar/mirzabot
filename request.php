<?php
require_once 'config.php';

if (!function_exists('mirzaPanelTlsFailure')) {
    /**
     * Report a panel TLS certificate failure once per request.
     *
     * Verification is never disabled here: the admin is told to fix the
     * certificate (or explicitly opt out in config.php for a self-signed one).
     */
    function mirzaPanelTlsFailure($url, int $errno, string $error): void
    {
        if ($errno !== 60 && stripos($error, 'SSL certificate') === false) {
            return;
        }
        if (!empty($GLOBALS['panel_tls_notified'])) {
            return;
        }
        $GLOBALS['panel_tls_notified'] = true;
        $host = parse_url((string) $url, PHP_URL_HOST);
        $host = is_string($host) ? $host : '';
        $panelName = $host !== '' ? $host : 'panel';
        try {
            if (($GLOBALS['pdo'] ?? null) instanceof PDO) {
                $stmt = $GLOBALS['pdo']->prepare("SELECT name_panel FROM marzban_panel WHERE url_panel LIKE ? ORDER BY id LIMIT 1");
                $stmt->execute(['%' . $host . '%']);
                $found = $stmt->fetchColumn();
                if (is_string($found) && $found !== '') {
                    $panelName = $found;
                }
            }
        } catch (Throwable $ignored) {
        }
        $message = 'Panel ' . $panelName . ' TLS certificate is not trusted. Fix the certificate, or set $request_ssl_verify = false in config.php ONLY if the panel uses a self-signed certificate.';
        error_log($message);
        if (!function_exists('sendmessage')) {
            return;
        }
        $adminIds = $GLOBALS['admin_ids'] ?? [];
        if (!is_array($adminIds) || $adminIds === []) {
            $adminIds = [];
            try {
                if (($GLOBALS['pdo'] ?? null) instanceof PDO) {
                    $stmt = $GLOBALS['pdo']->query("SELECT id_admin FROM admin");
                    $adminIds = $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
                }
            } catch (Throwable $ignored) {
            }
        }
        foreach ($adminIds as $adminId) {
            try {
                sendmessage($adminId, $message, null, 'HTML');
            } catch (Throwable $ignored) {
            }
        }
    }
}

class CurlRequest {
    private $url;
    private $headers = [];
    private $timeout = null;
    private $authToken = null;
    private $cookie = null;
    public function __construct($url) {
        global $request_exec_timeout;
        $this->url = $url;
        $this->timeout = $request_exec_timeout;
    }

    public function setHeaders(array $headers) {
        $this->headers = array_merge($this->headers, $headers);
    }

    public function setBearerToken($token) {
        $this->authToken = $token;
    }
    
    public function setCookie($cookieStr) {
        $this->cookie = $cookieStr;
    }

    private function prepareHeaders() {
        $headers = $this->headers;

        if ($this->authToken) {
            $headers[] = "Authorization: Bearer {$this->authToken}";
        }
        return $headers;
    }

    private function execute($method, $data = null) {
        $this->timeout = !$this->timeout  ?  10000 : $this->timeout;
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $this->url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT_MS, $this->timeout);
        $sslVerify = $GLOBALS['request_ssl_verify'] ?? true;
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $sslVerify);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $sslVerify ? 2 : 0);
        if (!$sslVerify && empty($GLOBALS['request_ssl_verify_warned'])) {
            $GLOBALS['request_ssl_verify_warned'] = true;
            error_log('WARNING: TLS certificate verification is disabled for panel API calls ($request_ssl_verify = false). Enable it unless the panel uses a self-signed certificate.');
        }

        // function.php owns the panel proxy helper; isolated includes without
        // it simply keep a direct connection.
        if (function_exists('panel_proxy_options')) {
            curl_setopt_array($ch, panel_proxy_options([]));
        }

        $finalHeaders = $this->prepareHeaders();
        if (!empty($finalHeaders)) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $finalHeaders);
        }
        if ($this->cookie) {
            curl_setopt($ch, CURLOPT_COOKIEFILE, $this->cookie);   
        }
        if ($data) {
            if (is_array($data)) {
                $data = http_build_query($data);
            }
            curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
        }

        $response = curl_exec($ch);
        $curlErrno = curl_errno($ch);
        if ($curlErrno) {
            $error = curl_error($ch);
            mirzaPanelTlsFailure($this->url, $curlErrno, $error);
            curl_close($ch);
            return [
                'status' => null,
                'body' => null,
                'error' => $error,
            ];
        }
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return [
            'status' => $httpCode,
            'body' => $response
        ];
    }

    public function get() {
        return $this->execute("GET");
    }

    public function post($data) {
        return $this->execute("POST", $data);
    }

    public function put($data) {
        return $this->execute("PUT", $data);
    }

    public function delete($data = null) {
        return $this->execute("DELETE", $data);
    }
    public function PATCH($data = null){
        return $this->execute('PATCH',$data);
    }
}