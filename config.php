<?php
// This variable added for high load panels which their response time is long and bot can't communicate with online panel!
// null for default settings
$request_exec_timeout = null;
// TLS certificate verification for panel API calls.
// Keep true. Set false only for self-signed panel certificates.
$request_ssl_verify = true;
// Optional SOCKS5 proxy for outbound panel/subscription requests, useful when
// the panel is only reachable from the other side of a geo block.
// Format: host:port or user:pass@host:port. Empty = direct connection.
$panel_socks_proxy = '';
$dbhost = '{database_url}';
$dbname = '{database_name}';
$usernamedb = '{username_db}';
$passworddb = '{password_db}';
$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
    PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci",
];
$dsn = "mysql:host=$dbhost;dbname=$dbname;charset=utf8mb4";
try {
    $pdo = new PDO($dsn, $usernamedb, $passworddb, $options);
} catch (\PDOException $e) {
    error_log("Database connection failed: " . $e->getMessage());
    die("error: database connection failed");
}
$APIKEY = '{API_KEY}';
$adminnumber = '{admin_number}';
$domainhosts = '{domain_name}';
$usernamebot = '{username_bot}';
// Optional: your FX rate service endpoint (returns JSON {"result": {code: rate}}). Empty = crypto rates disabled.
$fx_rate_url = '';

?>
