<?php
require_once 'vendor/autoload.php';
require 'config.php';
require_once __DIR__ . '/lib/amounts.php';
require_once __DIR__ . '/lib/receipt_dedupe.php';
require_once __DIR__ . '/lib/receipt_text_image.php';
require_once __DIR__ . '/lib/ip_allowlist.php';
require_once __DIR__ . '/lib/autoextend.php';
require_once __DIR__ . '/lib/auth_tokens.php';
require_once __DIR__ . '/agent_sale_limits.php';
ini_set('error_log', 'error_log');

use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\Writer\PngWriter;

#-----------shell helper utilities------------#

/**
 * Lightweight request-path timing logger. Every call records the accumulated
 * milliseconds on the console/error log so slow operations are visible in the
 * production Apache error_log without a full profiler. Threshold is
 * configurable per call; values below it are still recorded once per request.
 */
function mirzaPerfLog(string $label, int $ms): void
{
    static $loggedOnce = [];
    if ($ms >= 250) {
        error_log("[perf] {$label}: {$ms}ms");
    } elseif (!isset($loggedOnce[$label])) {
        $loggedOnce[$label] = true;
        error_log("[perf] {$label}: {$ms}ms (below threshold, first report only)");
    }
}

/** Start a perf timer; returns a closure that ends it and logs. */
function mirzaPerfStart(string $label): callable
{
    $start = microtime(true);
    return static function () use ($label, $start): void {
        mirzaPerfLog($label, (int) round((microtime(true) - $start) * 1000));
    };
}

function assertSqlIdentifier($name, $allowFieldExpr = false)
{
    if ($name === null) {
        return;
    }
    // Identifiers (table/column names) cannot be bound as parameters, so they
    // are validated against a strict allow-list to prevent SQL injection.
    $pattern = $allowFieldExpr ? '/^[\p{L}\p{N}_*,()\s.`]+$/u' : '/^[\p{L}\p{N}_.`]+$/u';
    if (!preg_match($pattern, (string) $name)) {
        error_log('Blocked unsafe SQL identifier: ' . $name);
        throw new InvalidArgumentException('Invalid SQL identifier');
    }
}
function isShellExecAvailable()
{
    static $isAvailable;

    if ($isAvailable !== null) {
        return $isAvailable;
    }

    if (!function_exists('shell_exec')) {
        $isAvailable = false;
        return $isAvailable;
    }

    $disabledFunctions = ini_get('disable_functions');
    if (!empty($disabledFunctions) && stripos($disabledFunctions, 'shell_exec') !== false) {
        $isAvailable = false;
        return $isAvailable;
    }

    $isAvailable = true;
    return $isAvailable;
}

function isExecAvailable()
{
    static $isAvailable;

    if ($isAvailable !== null) {
        return $isAvailable;
    }

    if (!function_exists('exec')) {
        $isAvailable = false;
        return $isAvailable;
    }

    $disabledFunctions = ini_get('disable_functions');
    if (!empty($disabledFunctions) && preg_match('/(^|,)\s*exec\s*(,|$)/i', $disabledFunctions)) {
        $isAvailable = false;
        return $isAvailable;
    }

    $isAvailable = true;
    return $isAvailable;
}

function getCrontabBinary()
{
    static $resolvedPath;

    if ($resolvedPath !== null) {
        return $resolvedPath ?: null;
    }

    $candidateDirectories = [
        '/usr/local/bin',
        '/usr/bin',
        '/bin',
        '/usr/sbin',
        '/sbin',
    ];

    foreach ($candidateDirectories as $directory) {
        $executablePath = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'crontab';
        if (@is_file($executablePath) && @is_executable($executablePath)) {
            $resolvedPath = $executablePath;
            return $resolvedPath;
        }
    }

    $knownPaths = ['/usr/bin/crontab', '/usr/sbin/crontab', '/bin/crontab'];
    if (isShellExecAvailable()) {
        $whichOutput = @shell_exec('command -v crontab 2>/dev/null');
        if (is_string($whichOutput)) {
            $whichOutput = trim($whichOutput);
            if ($whichOutput !== '') {
                $resolvedPath = $whichOutput;
                return $resolvedPath;
            }
        }
        foreach ($knownPaths as $knownPath) {
            $probe = @shell_exec('test -x ' . escapeshellarg($knownPath) . ' && printf %s ' . escapeshellarg($knownPath));
            if (is_string($probe) && trim($probe) === $knownPath) {
                $resolvedPath = $knownPath;
                return $resolvedPath;
            }
        }
    }

    $resolvedPath = '';
    error_log('Unable to locate the crontab executable on this system.');

    return null;
}

function runShellCommand($command)
{
    if (!isShellExecAvailable()) {
        error_log('shell_exec is not available; unable to run command: ' . $command);
        return null;
    }

    if (getenv('PATH') === false || trim((string) getenv('PATH')) === '') {
        putenv('PATH=/usr/local/bin:/usr/bin:/bin');
    }

    return shell_exec($command);
}

function deleteDirectory($directory)
{
    if (!file_exists($directory)) {
        return true;
    }

    if (!is_dir($directory)) {
        return @unlink($directory);
    }

    $items = scandir($directory);
    if ($items === false) {
        return false;
    }

    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }

        $path = $directory . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            if (!deleteDirectory($path)) {
                return false;
            }
        } else {
            if (!@unlink($path)) {
                return false;
            }
        }
    }

    return @rmdir($directory);
}

function ensureTableUtf8mb4($table)
{
    global $pdo;

    try {
        $stmt = $pdo->prepare('SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $stmt->execute([$table]);
        $currentCollation = $stmt->fetchColumn();

        if ($currentCollation === false) {
            error_log("Failed to detect current collation for table {$table}");
            return false;
        }

        if (stripos((string) $currentCollation, 'utf8mb4') === 0) {
            return true;
        }

        $pdo->exec("ALTER TABLE `{$table}` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        return true;
    } catch (PDOException $e) {
        error_log('Failed to convert table to utf8mb4: ' . $e->getMessage());
        return false;
    }
}

function ensureCardNumberTableSupportsUnicode()
{
    global $pdo;

    if (!isset($pdo) || !($pdo instanceof PDO)) {
        return;
    }

    try {
        $pdo->exec("SET NAMES 'utf8mb4' COLLATE 'utf8mb4_unicode_ci'");

        $createQuery = "CREATE TABLE IF NOT EXISTS card_number (" .
            "cardnumber varchar(500) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci PRIMARY KEY," .
            "namecard varchar(1000) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL" .
            ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        $pdo->exec($createQuery);

        ensureTableUtf8mb4('card_number');

        $columnInfo = $pdo->query("SHOW FULL COLUMNS FROM card_number WHERE Field IN ('cardnumber', 'namecard')");
        if ($columnInfo instanceof PDOStatement) {
            while ($column = $columnInfo->fetch(PDO::FETCH_ASSOC)) {
                $collation = $column['Collation'] ?? '';
                if (!is_string($collation) || stripos($collation, 'utf8mb4') === false) {
                    $field = $column['Field'];
                    $type = $field === 'cardnumber' ? 'varchar(500)' : 'varchar(1000)';
                    $alter = sprintf(
                        "ALTER TABLE card_number MODIFY %s %s CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci%s",
                        $field,
                        $type,
                        $field === 'cardnumber' ? ' PRIMARY KEY' : ' NOT NULL'
                    );
                    $pdo->exec($alter);
                }
            }
        }
    } catch (\Throwable $e) {
        error_log('Unexpected error while ensuring card_number utf8mb4 compatibility: ' . $e->getMessage());
    }
}

function normaliseUpdateValue($value)
{
    if (is_array($value) || is_object($value)) {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    return $value;
}

function copyDirectoryContents($source, $destination)
{
    if (!is_dir($source)) {
        return false;
    }

    if (!is_dir($destination) && !mkdir($destination, 0777, true) && !is_dir($destination)) {
        return false;
    }

    $items = scandir($source);
    if ($items === false) {
        return false;
    }

    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }

        $sourcePath = $source . DIRECTORY_SEPARATOR . $item;
        $destinationPath = $destination . DIRECTORY_SEPARATOR . $item;

        if (is_dir($sourcePath)) {
            if (!copyDirectoryContents($sourcePath, $destinationPath)) {
                return false;
            }
        } else {
            if (!@copy($sourcePath, $destinationPath)) {
                return false;
            }
        }
    }

    return true;
}

#-----------function------------#
function syncReportTopics($chatId, $textbotlang)
{
    $topicNames = [
        'buyreport' => $textbotlang['Admin']['report']['btnPurchaseReports'],
        'otherservice' => $textbotlang['Admin']['report']['btnServicePurchase'],
        'reporttest' => $textbotlang['Admin']['report']['btnTestAccount'],
        'otherreport' => $textbotlang['Admin']['report']['btnOther'],
        'errorreport' => $textbotlang['Admin']['report']['btnErrors'],
        'paymentreport' => $textbotlang['Admin']['report']['btnFinancial'],
        'ticketreport' => $textbotlang['Admin']['report']['btnTickets'] ?? '🎫 Support tickets',
        'porsantreport' => $textbotlang['Admin']['affiliates']['titleTopic'],
        'reportnight' => $textbotlang['Admin']['report']['reportNight'],
        'reportcron' => $textbotlang['Admin']['report']['reportCron'],
        'backupfile' => $textbotlang['Admin']['report']['btnBackup'],
        'importreport' => $textbotlang['Admin']['report']['btnImport'] ?? '📥 Import sub',
    ];
    foreach ($topicNames as $report => $name) {
        $topicId = intval(select("topicid", "idreport", "report", $report, "select")['idreport'] ?? 0);
        if ($topicId > 0) {
            $editTopic = telegram('editForumTopic', ['chat_id' => $chatId, 'message_thread_id' => $topicId, 'name' => $name]);
            if ($editTopic['ok'] || str_contains($editTopic['description'] ?? '', 'TOPIC_NOT_MODIFIED')) {
                continue;
            }
        }
        $createForumTopic = telegram('createForumTopic', ['chat_id' => $chatId, 'name' => $name]);
        if (!$createForumTopic['ok']) {
            return false;
        }
        update("topicid", "idreport", $createForumTopic['result']['message_thread_id'], "report", $report);
    }
    return true;
}
function step($step, $from_id)
{
    global $pdo;
    $stmt = $pdo->prepare('UPDATE user SET step = ? WHERE id = ?');
    $stmt->execute([$step, $from_id]);
    clearSelectCache('user');
}
function determineColumnTypeFromValue($value)
{
    if (is_bool($value)) {
        return 'TINYINT(1)';
    }

    if (is_int($value)) {
        return 'INT(11)';
    }

    if (is_float($value)) {
        return 'DOUBLE';
    }

    if ($value === null) {
        return 'VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
    }

    if (is_string($value)) {
        if (function_exists('mb_strlen')) {
            $length = mb_strlen($value, 'UTF-8');
        } else {
            $length = strlen($value);
        }

        if ($length <= 191) {
            return 'VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
        }

        if ($length <= 500) {
            return 'VARCHAR(500) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
        }

        return 'TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
    }

    return 'TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
}
function ensureColumnExistsForUpdate($tableName, $fieldName, $valueSample = null)
{
    global $pdo;

    static $knownColumns = [];
    $columnKey = $tableName . '.' . $fieldName;
    if (isset($knownColumns[$columnKey])) {
        return;
    }

    try {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
        $stmt->execute([$tableName, $fieldName]);
        if ((int) $stmt->fetchColumn() > 0) {
            $knownColumns[$columnKey] = true;
            return;
        }

        $datatype = determineColumnTypeFromValue($valueSample);

        $defaultValue = null;
        if (is_bool($valueSample)) {
            $defaultValue = $valueSample ? '1' : '0';
        } elseif (is_scalar($valueSample) && $valueSample !== null) {
            $defaultValue = (string) $valueSample;
        }

        addFieldToTable($tableName, $fieldName, $defaultValue, $datatype);
        $knownColumns[$columnKey] = true;
    } catch (PDOException $e) {
        error_log('Failed to ensure column exists: ' . $e->getMessage());
    }
}
function update($table, $field, $newValue, $whereField = null, $whereValue = null, $ownerField = null, $ownerValue = null)
{
    global $pdo, $user;

    assertSqlIdentifier($table);
    assertSqlIdentifier($field, true);
    assertSqlIdentifier($whereField);
    if ($ownerField !== null) {
        assertSqlIdentifier($ownerField);
    }

    $valueToStore = normaliseUpdateValue($newValue);

    ensureColumnExistsForUpdate($table, $field, $valueToStore);

    $executeUpdate = function ($value) use ($pdo, $table, $field, $whereField, $whereValue, $ownerField, $ownerValue) {
        if ($whereField !== null && $ownerField !== null) {
            $stmt = $pdo->prepare("UPDATE $table SET $field = ? WHERE $whereField = ? AND $ownerField = ?");
            $stmt->execute([$value, $whereValue, $ownerValue]);
        } elseif ($whereField !== null) {
            $stmt = $pdo->prepare("UPDATE $table SET $field = ? WHERE $whereField = ?");
            $stmt->execute([$value, $whereValue]);
        } else {
            $stmt = $pdo->prepare("UPDATE $table SET $field = ?");
            $stmt->execute([$value]);
        }
    };

    try {
        $executeUpdate($valueToStore);
    } catch (PDOException $e) {
        if (strpos($e->getMessage(), 'Incorrect string value') !== false) {
            $tableConverted = ensureTableUtf8mb4($table);
            if ($tableConverted) {
                try {
                    $executeUpdate($valueToStore);
                } catch (PDOException $retryException) {
                    error_log('Retry after charset conversion failed: ' . $retryException->getMessage());
                    throw $retryException;
                }
            } else {
                $fallbackValue = is_string($valueToStore) ? @iconv('UTF-8', 'UTF-8//IGNORE', $valueToStore) : $valueToStore;
                if ($fallbackValue === false) {
                    $fallbackValue = '';
                }
                $executeUpdate($fallbackValue);
            }
        } else {
            throw $e;
        }
    }

    $date = date("Y-m-d H:i:s");
    if (!isset($user['step'])) {
        $user['step'] = '';
    }
    $sensitiveFields = [
        'password',
        'token',
        'bot_token',
        'password_panel',
        'secret_code',
        'secret',
        'oidc_client_secret',
        'webhook_secret',
        'api_key',
        'apikey',
        'private_key',
        'hash',
        'auth',
        'authorization',
        'datelogin',
    ];
    $isSensitiveLogField = static function ($name) use ($sensitiveFields) {
        $normalisedName = strtolower((string) preg_replace('/[^a-z0-9]+/i', '', (string) $name));
        if ($normalisedName === '') {
            return false;
        }
        foreach ($sensitiveFields as $sensitiveField) {
            $normalisedSensitive = strtolower((string) preg_replace('/[^a-z0-9]+/i', '', $sensitiveField));
            if ($normalisedName === $normalisedSensitive) {
                return true;
            }
            // `*_secret` columns (e.g. oidc_client_secret) are sensitive by
            // shape: any field whose normalised form ends with `secret`
            // redacts even when it is not listed explicitly.
            if ($normalisedSensitive === 'secret' && str_ends_with($normalisedName, 'secret')) {
                return true;
            }
        }
        return false;
    };
    $formatLogValue = static function ($value) {
        if ($value === null) {
            return '';
        }
        return is_scalar($value)
            ? (string) $value
            : (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    };
    $isPaySettingValueLog = strcasecmp((string) $table, 'PaySetting') === 0
        && strcasecmp((string) $field, 'ValuePay') === 0;
    $whereValueIsSensitiveSetting = false;
    $normalisedWhereValue = strtolower((string) preg_replace('/[^a-z0-9]+/i', '', $formatLogValue($whereValue)));
    foreach (['webhooksecret', 'apikey', 'secret', 'token'] as $sensitiveWhereValueNeedle) {
        if ($normalisedWhereValue !== '' && strpos($normalisedWhereValue, $sensitiveWhereValueNeedle) !== false) {
            $whereValueIsSensitiveSetting = true;
            break;
        }
    }
    $redactLogValues = $isPaySettingValueLog || $whereValueIsSensitiveSetting || $isSensitiveLogField($field) || $isSensitiveLogField($whereField);
    $logValue = $redactLogValues ? '[redacted]' : $formatLogValue($valueToStore);
    $logWhereValue = $redactLogValues ? '[redacted]' : $formatLogValue($whereValue);
    $logss = "{$table}_{$field}_{$logValue}_{$whereField}_{$logWhereValue}_{$user['step']}_$date";
    if ($field != "message_count" && $field != "last_message_time") {
        $logDir = __DIR__ . '/storage';
        if (is_dir($logDir) || @mkdir($logDir, 0775, true)) {
            @file_put_contents($logDir . '/log.txt', "\n" . $logss, @filesize($logDir . '/log.txt') > 5 * 1024 * 1024 ? 0 : FILE_APPEND);
        }
    }

    clearSelectCache($table);
}
function &getSelectCacheStore()
{
    static $store = [
    'results' => [],
    'tableIndex' => [],
    ];

    return $store;
}

function clearSelectCache($table = null)
{
    $store = &getSelectCacheStore();

    if ($table === null) {
        $store['results'] = [];
        $store['tableIndex'] = [];
        return;
    }

    if (!isset($store['tableIndex'][$table])) {
        return;
    }

    foreach (array_keys($store['tableIndex'][$table]) as $cacheKey) {
        unset($store['results'][$cacheKey]);
    }

    unset($store['tableIndex'][$table]);
}

function select($table, $field, $whereField = null, $whereValue = null, $type = "select", $options = [])
{
    global $pdo;

    assertSqlIdentifier($table);
    assertSqlIdentifier($field, true);
    assertSqlIdentifier($whereField);

    $useCache = true;
    if (is_array($options) && array_key_exists('cache', $options)) {
        $useCache = (bool) $options['cache'];
    }

    $cacheKey = null;
    if ($useCache) {
        $cacheKey = hash('sha256', json_encode([
            $table,
            $field,
            $whereField,
            $whereValue,
            $type,
        ], JSON_UNESCAPED_UNICODE));

        $store = &getSelectCacheStore();
        if (isset($store['results'][$cacheKey])) {
            return $store['results'][$cacheKey];
        }
    }

    if ($type == "count") {
        $query = "SELECT COUNT(*) FROM $table";
    } else {
        $query = "SELECT $field FROM $table";
    }

    if ($whereField !== null) {
        $query .= " WHERE $whereField = :whereValue";
    }

    if (in_array($table, ['product', 'marzban_panel', 'category'], true) && ($type == "fetchAll" || $type == "FETCH_COLUMN")) {
        $query .= " ORDER BY $table.display_order, $table.id";
    }

    if ($type != "count" && $type != "fetchAll" && $type != "FETCH_COLUMN") {
        $query .= " LIMIT 1";
    }

    $result = null;
    $queryFailed = false;
    try {
        $stmt = $pdo->prepare($query);
        if ($whereField !== null) {
            $stmt->bindParam(':whereValue', $whereValue, PDO::PARAM_STR);
        }

        $stmt->execute();
        if ($type == "count") {
            $result = (int) $stmt->fetchColumn();
        } elseif ($type == "FETCH_COLUMN") {
            $results = $stmt->fetchAll(PDO::FETCH_COLUMN);
            if ($table === 'admin' && $field === 'id_admin') {
                global $adminnumber;
                if (!is_array($results)) {
                    $results = [];
                }

                $results = array_values(array_unique(array_filter($results, function ($value) {
                    return $value !== null && $value !== '';
                })));

                if (empty($results) && isset($adminnumber) && $adminnumber !== '') {
                    $results[] = (string) $adminnumber;
                }
            }
            $result = $results;
        } elseif ($type == "fetchAll") {
            $result = $stmt->fetchAll();
        } else {
            $fetched = $stmt->fetch(PDO::FETCH_ASSOC);
            $result = $fetched === false ? null : $fetched;
        }
    } catch (PDOException $e) {
        $queryFailed = true;
        error_log("Query failed: " . $e->getMessage());
    }

    if (!$queryFailed && $useCache && $cacheKey !== null) {
        $store = &getSelectCacheStore();
        $store['results'][$cacheKey] = $result;
        if (!isset($store['tableIndex'][$table])) {
            $store['tableIndex'][$table] = [];
        }
        $store['tableIndex'][$table][$cacheKey] = true;
    }

    return $result;
}

function rowExists($table, $field, $value)
{
    global $pdo;

    assertSqlIdentifier($table);
    assertSqlIdentifier($field);

    try {
        $stmt = $pdo->prepare("SELECT 1 FROM $table WHERE $field = ? LIMIT 1");
        $stmt->execute([$value]);
        return $stmt->fetchColumn() !== false;
    } catch (PDOException $e) {
        error_log("Query failed: " . $e->getMessage());
        return false;
    }
}
function getPaySettingValue($name, $default = null)
{
    $rows = select("PaySetting", "*", null, null, "fetchAll");
    if (is_array($rows)) {
        foreach ($rows as $row) {
            if (isset($row['NamePay']) && strcasecmp(trim((string) $row['NamePay']), trim((string) $name)) === 0) {
                return array_key_exists('ValuePay', $row) ? $row['ValuePay'] : $default;
            }
        }
    }

    return $default;
}
/**
 * Per-request cache for shopSetting values (same idea as getSelectCacheStore).
 */
function &getShopSettingCache()
{
    static $cache = [];

    return $cache;
}

function getShopSettingValue($name, $default = null)
{
    $key = (string) $name;
    $cache = &getShopSettingCache();
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    $row = select("shopSetting", "value", "Namevalue", $key, "select");
    $value = is_array($row) && array_key_exists('value', $row) ? $row['value'] : $default;
    $cache[$key] = $value;

    return $value;
}

/**
 * Write a shopSetting value, creating the row on installs that predate it.
 * update() is a plain UPDATE, so a missing row would silently save nothing.
 */
function setShopSettingValue($name, $value): void
{
    global $pdo;

    $name = (string) $name;
    if (rowExists("shopSetting", "Namevalue", $name)) {
        update("shopSetting", "value", $value, "Namevalue", $name);
    } else {
        $stmt = $pdo->prepare("INSERT INTO shopSetting (Namevalue, value) VALUES (?, ?)");
        $stmt->execute([$name, (string) $value]);
        clearSelectCache('shopSetting');
    }

    $cache = &getShopSettingCache();
    $cache[$name] = $value;
}

/**
 * Site-wide sale percentage. 0 when the sale is off, so callers can treat it
 * as "no discount" without a separate status check.
 */
function globalSalePercent(): int
{
    if ((string) getShopSettingValue('statusglobalsale', 'offglobalsale') !== 'onglobalsale') {
        return 0;
    }
    $percent = (int) getShopSettingValue('globalsalepercent', 0);

    return max(0, min(100, $percent));
}

/**
 * The single percentage-discount calculation used by every price site.
 * Prices are integer Toman, so the final value is rounded once.
 */
function applyDiscountPercent($price, $percent)
{
    $price = (float) $price;
    $percent = (float) $percent;
    if ($price <= 0) {
        return 0;
    }
    if ($percent <= 0) {
        return (int) round($price);
    }
    if ($percent > 100) {
        $percent = 100;
    }

    return (int) max(0, round($price - ($price * $percent) / 100));
}

/**
 * Apply the global sale exactly once. Always call this on a base price,
 * never on a value it already returned.
 */
function applyGlobalSale($price)
{
    return applyDiscountPercent($price, globalSalePercent());
}

function discountCodeEntryEnabled(): bool
{
    // Codes existed before this switch, so the default must stay enabled.
    return (string) getShopSettingValue('statusdiscountcode', 'ondiscountcode') !== 'offdiscountcode';
}

/**
 * Validate a DiscountSell code for one order context.
 *
 * Scope mirrors the existing buy/renew handlers: product (or all), panel
 * (or /all), agent (or allusers) and section type. Returns
 * ['ok' => bool, 'row' => array|null, 'error' => string].
 */
function resolveDiscountSellCode($code, $productCode, $panelCode, $agent, array $types, $userId)
{
    global $pdo, $textbotlang;

    $result = ['ok' => false, 'row' => null, 'error' => 'invalidCode'];
    $code = trim((string) $code);
    if ($code === '' || !preg_match('/^[A-Za-z0-9]+$/', $code)) {
        return $result;
    }

    $types = array_values(array_unique(array_filter(array_map('strval', $types), static function ($type) {
        return $type !== '';
    })));
    if ($types === []) {
        $types = ['all'];
    }

    $params = [
        ':code_product' => (string) $productCode,
        ':code_panel' => (string) $panelCode,
        ':codeDiscount' => $code,
        ':agent' => (string) $agent,
    ];
    $placeholders = [];
    foreach ($types as $index => $type) {
        $placeholder = ':type' . $index;
        $placeholders[] = $placeholder;
        $params[$placeholder] = $type;
    }

    $stmt = $pdo->prepare("SELECT * FROM DiscountSell WHERE (code_product = :code_product OR code_product = 'all') AND (code_panel = :code_panel OR code_panel = '/all') AND codeDiscount = :codeDiscount AND (agent = :agent OR agent = 'allusers') AND type IN (" . implode(', ', $placeholders) . ") LIMIT 1");
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        return $result;
    }
    $result['row'] = $row;

    if (intval($row['time']) != 0 && time() >= intval($row['time'])) {
        $result['error'] = 'expired';
        return $result;
    }
    if (intval($row['limitDiscount']) <= intval($row['usedDiscount'])) {
        $result['error'] = 'errorLimit';
        return $result;
    }

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM Giftcodeconsumed WHERE id_user = ? AND code = ?");
    $stmt->execute([(string) $userId, $code]);
    if ((int) $stmt->fetchColumn() >= intval($row['useuser'])) {
        $result['error'] = 'useLimit';
        return $result;
    }

    if ((string) $row['usefirst'] === '1') {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM invoice WHERE id_user = ? AND name_product != ? AND LOWER(COALESCE(Status, '')) IN ('active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold')");
        $stmt->execute([(string) $userId, (string) ($textbotlang['common']['labels']['testServiceName'] ?? '')]);
        if ((int) $stmt->fetchColumn() > 0) {
            $result['error'] = 'firstdiscount';
            return $result;
        }
    }

    $result['ok'] = true;
    $result['error'] = '';

    return $result;
}

/**
 * Atomically spend one use of a code and record it for the per-user limit.
 *
 * DiscountSell has no unique constraint on codeDiscount, so duplicate rows are
 * possible. Exactly one row is picked deterministically (lowest id with a
 * remaining use) and updated by id; the used count and the per-user record are
 * written in the same transaction. Returns
 * ['ok' => true, 'code' => '', 'message' => '', 'id' => int] on success or
 * ['ok' => false, 'code' => reason, 'message' => text] on failure.
 */
function consumeDiscountSellCode($code, $userId): array
{
    global $pdo;

    $failure = static function (string $reason): array {
        return [
            'ok' => false,
            'code' => $reason,
            'message' => 'The discount code could not be consumed.',
        ];
    };

    $code = trim((string) $code);
    if ($code === '') {
        return $failure('empty_code');
    }

    $ownsTransaction = !$pdo->inTransaction();
    $savepoint = null;
    $finished = false;
    $rollback = static function () use (&$finished, &$savepoint, $pdo, $ownsTransaction): void {
        if ($finished) {
            return;
        }
        $finished = true;
        if ($ownsTransaction) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return;
        }
        if ($savepoint !== null) {
            $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
            $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
        }
    };

    try {
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        } else {
            $savepoint = 'consume_discount_' . bin2hex(random_bytes(4));
            $pdo->exec('SAVEPOINT ' . $savepoint);
        }

        // MySQL locks the picked row until commit; SQLite serializes writers.
        $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $stmt = $pdo->prepare("SELECT id FROM DiscountSell WHERE codeDiscount = ? AND CAST(usedDiscount AS UNSIGNED) < CAST(limitDiscount AS UNSIGNED) ORDER BY id ASC LIMIT 1" . $lock);
        $stmt->execute([$code]);
        $rowId = $stmt->fetchColumn();
        if ($rowId === false || $rowId === null) {
            $rollback();
            return $failure('no_remaining_use');
        }

        $stmt = $pdo->prepare("UPDATE DiscountSell SET usedDiscount = CAST(usedDiscount AS UNSIGNED) + 1 WHERE id = ? AND CAST(usedDiscount AS UNSIGNED) < CAST(limitDiscount AS UNSIGNED)");
        $stmt->execute([$rowId]);
        if ($stmt->rowCount() !== 1) {
            $rollback();
            return $failure('not_consumed');
        }

        $stmt = $pdo->prepare("INSERT INTO Giftcodeconsumed (id_user, code) VALUES (?, ?)");
        $stmt->execute([(string) $userId, $code]);

        if ($ownsTransaction) {
            $pdo->commit();
        } elseif ($savepoint !== null) {
            $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
        }
        $finished = true;
        clearSelectCache('DiscountSell');
        clearSelectCache('Giftcodeconsumed');

        return ['ok' => true, 'code' => '', 'message' => '', 'id' => (int) $rowId];
    } catch (Throwable $e) {
        try {
            $rollback();
        } catch (Throwable $rollbackError) {
            error_log('Discount code consume rollback failed: ' . $rollbackError->getMessage());
        }
        error_log('Discount code consume failed: ' . $e->getMessage());

        return $failure('storage_error');
    }
}

/** Log a failed discount consumption without leaking the code itself. */
function logDiscountConsumeFailure(array $result, string $context, $userId): void
{
    if (!empty($result['ok'])) {
        return;
    }
    error_log(sprintf(
        'Discount consume failed (%s) for user %s: %s',
        $context,
        (string) $userId,
        (string) ($result['code'] ?? 'unknown')
    ));
}

function discountSellErrorText($error, $row, $textbotlang)
{
    switch ((string) $error) {
        case 'expired':
            return $textbotlang['users']['Discount']['expired'];
        case 'errorLimit':
            return $textbotlang['users']['Discount']['errorLimit'];
        case 'useLimit':
            return strtr($textbotlang['users']['Discount']['useLimit'], ['{useuser}' => is_array($row) ? ($row['useuser'] ?? '') : '']);
        case 'firstdiscount':
            return $textbotlang['users']['Discount']['firstdiscount'];
        case 'notcode':
            return $textbotlang['users']['Discount']['notcode'];
        default:
            return $textbotlang['users']['Discount']['invalidCode'];
    }
}

function generateUUID()
{
    $data = openssl_random_pseudo_bytes(16);
    $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
    $data[8] = chr(ord($data[8]) & 0x3f | 0x80);

    $uuid = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));

    return $uuid;
}
function rate_arze()
{
    $fxUrl = (isset($GLOBALS['fx_rate_url']) && is_string($GLOBALS['fx_rate_url'])) ? $GLOBALS['fx_rate_url'] : '';
    if ($fxUrl === '') {
        error_log('rate_arze: no FX rate endpoint configured ($fx_rate_url in config.php)');
        return null;
    }
    $ch = curl_init($fxUrl);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    $response = curl_exec($ch);
    if ($response === false) {
        error_log('rate_arze failed: ' . curl_error($ch));
        return null;
    }
    $decoded = json_decode($response, true);
    if (!is_array($decoded) || !isset($decoded['result']) || !is_array($decoded['result'])) {
        error_log('rate_arze: unexpected response');
        return null;
    }
    return $decoded['result'];
}
function rate_arze_cached(int $ttlSeconds = 300, int $staleMaxSeconds = 86400)
{
    $file = __DIR__ . '/storage/fx_rates.json';
    $cached = null;
    if (is_file($file)) {
        $decoded = json_decode((string) @file_get_contents($file), true);
        if (is_array($decoded) && isset($decoded['at'], $decoded['rates']) && is_array($decoded['rates'])) {
            $cached = $decoded;
        }
    }
    if (is_array($cached) && (time() - (int) $cached['at']) < $ttlSeconds) {
        return $cached['rates'];
    }
    $fresh = rate_arze();
    $usable = is_array($fresh)
        && isset($fresh['TRX'], $fresh['USD'])
        && (float) $fresh['TRX'] > 0
        && (float) $fresh['USD'] > 0;
    if ($usable) {
        @mkdir(__DIR__ . '/storage', 0775, true);
        @file_put_contents($file, json_encode(['at' => time(), 'rates' => $fresh]), LOCK_EX);
        return $fresh;
    }
    if (is_array($cached) && (time() - (int) $cached['at']) < $staleMaxSeconds) {
        error_log('rate_arze_cached: upstream fetch failed, using stale rates from ' . (time() - (int) $cached['at']) . 's ago');
        return $cached['rates'];
    }
    return null;
}
function locale_date($timestamp = null, string $mode = 'date')
{
    global $from_id;
    $ts = is_numeric($timestamp) && (int) $timestamp > 0 ? (int) $timestamp : time();
    $lang = 'fa';
    if ($from_id !== null && $from_id !== '' && intval($from_id) !== 0) {
        $userRow = select("user", "lang", "id", $from_id, "select");
        if (is_array($userRow) && !empty($userRow['lang'])) {
            $lang = $userRow['lang'];
        }
    }
    $formats = [
        'date' => ['fa' => 'Y/m/d', 'g' => 'Y/m/d'],
        'datetime' => ['fa' => 'Y/m/d H:i:s', 'g' => 'Y/m/d H:i'],
        'time' => ['fa' => 'H:i:s', 'g' => 'H:i'],
    ];
    $format = $formats[$mode] ?? $formats['date'];
    if ($lang === 'fa') {
        return jdate($format['fa'], $ts);
    }
    return date($format['g'], $ts);
}
function serviceStatusChip($status)
{
    $chips = [
        'active' => ' 🟢',
        'sendedwarn' => ' ⚠️',
        'send_on_hold' => ' ⏸️',
        'end_of_time' => ' ⌛️',
        'end_of_volume' => ' 📊',
    ];
    return $chips[$status] ?? '';
}
function panelUserCached($panelName, $username, int $ttl = 60, bool $refresh = false)
{
    global $ManagePanel, $pdo;
    if (!isset($ManagePanel)) {
        return null;
    }
    $key = md5($panelName . "\x00" . $username);
    static $memo = [];
    if (!$refresh && isset($memo[$key])) {
        return $memo[$key];
    }
    $row = null;
    try {
        $stmt = $pdo->prepare("SELECT data, fetched_at FROM panel_data_cache WHERE cache_key = ? LIMIT 1");
        $stmt->execute([$key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        // Cache table not created yet (first boot before table.php): degrade to live.
    }
    if (!$refresh && is_array($row) && (time() - (int) $row['fetched_at']) < $ttl) {
        $decoded = json_decode((string) $row['data'], true);
        if (is_array($decoded)) {
            $memo[$key] = $decoded;
            return $decoded;
        }
    }
    $live = $ManagePanel->DataUser($panelName, $username);
    if (is_array($live) && ($live['status'] ?? '') !== 'Unsuccessful') {
        $payload = json_encode($live, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($payload !== false) {
            try {
                $stmt = $pdo->prepare("INSERT INTO panel_data_cache (cache_key, data, fetched_at) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE data = VALUES(data), fetched_at = VALUES(fetched_at)");
                $stmt->execute([$key, $payload, time()]);
            } catch (Throwable $e) {
                error_log('panel_data_cache store failed: ' . $e->getMessage());
            }
        }
    }
    $memo[$key] = $live;
    return $live;
}
function bustPanelDataCache($panelName, $username)
{
    global $pdo;
    if (trim((string) $panelName) === '' || trim((string) $username) === '') {
        return;
    }
    try {
        $stmt = $pdo->prepare("DELETE FROM panel_data_cache WHERE cache_key = ?");
        $stmt->execute([md5($panelName . "\x00" . $username)]);
    } catch (Throwable $e) {
        // Table may not exist yet; nothing to bust.
    }
}

// Return the last successfully cached panel snapshot even if it is past TTL.
// Used to keep list endpoints fast on cold loads instead of N live HTTP calls.
function panelUserStale($panelName, $username)
{
    global $pdo;
    if (trim((string) $panelName) === '' || trim((string) $username) === '') {
        return null;
    }
    try {
        $stmt = $pdo->prepare("SELECT data FROM panel_data_cache WHERE cache_key = ? LIMIT 1");
        $stmt->execute([md5($panelName . "\x00" . $username)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return null;
    }
    if (empty($row) || !isset($row['data'])) {
        return null;
    }
    $decoded = json_decode((string) $row['data'], true);
    return is_array($decoded) ? $decoded : null;
}
function buildAccountSummary($userId)
{
    global $pdo, $textbotlang, $setting;
    if (!is_array($setting) || ($setting['accountsummary'] ?? 'onsummary') != 'onsummary') {
        return null;
    }
    $testServiceName = $textbotlang['common']['labels']['testServiceName'] ?? '';
    $stmt = $pdo->prepare("SELECT Status, COUNT(*) AS c FROM invoice WHERE id_user = :uid AND name_product != :test AND Status IN ('active', 'sendedwarn', 'send_on_hold', 'end_of_time', 'end_of_volume') GROUP BY Status");
    $stmt->execute([':uid' => $userId, ':test' => $testServiceName]);
    $active = 0;
    $expired = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (in_array($row['Status'], ['active', 'sendedwarn', 'send_on_hold'], true)) {
            $active += (int) $row['c'];
        } else {
            $expired += (int) $row['c'];
        }
    }
    if ($active + $expired == 0) {
        return null;
    }
    $balance = select("user", "Balance", "id", $userId, "select")['Balance'] ?? 0;
    $lines = [$textbotlang['users']['summary']['title']];
    if ($active > 0) {
        $lines[] = strtr($textbotlang['users']['summary']['activeLine'], ['{count}' => $active]);
    }
    if ($expired > 0) {
        $lines[] = strtr($textbotlang['users']['summary']['expiredLine'], ['{count}' => $expired]);
    }
    $lines[] = strtr($textbotlang['users']['summary']['balanceLine'], ['{value}' => number_format((float) $balance, 0)]);
    if (isset($textbotlang['users']['summary']['purchasesLine'])) {
        $pstmt = $pdo->prepare("SELECT COUNT(*) AS c, COALESCE(SUM(price_product), 0) AS s FROM invoice WHERE id_user = :uid AND name_product != :test AND Status IN ('active', 'sendedwarn', 'send_on_hold', 'end_of_time', 'end_of_volume')");
        $pstmt->execute([':uid' => $userId, ':test' => $testServiceName]);
        $prow = $pstmt->fetch(PDO::FETCH_ASSOC);
        if ($prow && (int) $prow['c'] > 0) {
            $lines[] = strtr($textbotlang['users']['summary']['purchasesLine'], ['{count}' => (int) $prow['c'], '{amount}' => number_format((float) $prow['s'], 0)]);
        }
    }
    return implode("\n", $lines);
}
function updatePaymentMessageId($response, $orderId)
{
    if (!is_array($response)) {
        error_log("Failed to send payment message for order {$orderId}: unexpected response");
        return false;
    }

    if (empty($response['ok'])) {
        error_log("Failed to send payment message for order {$orderId}: " . json_encode($response));
        return false;
    }

    if (!isset($response['result']['message_id'])) {
        error_log("Missing message_id for order {$orderId}: " . json_encode($response));
        return false;
    }

    update("Payment_report", "message_id", intval($response['result']['message_id']), "id_order", $orderId);
    return true;
}
function nowPayments($payment, $price_amount, $order_id, $order_description)
{
    global $domainhosts;
    $apinowpayments = select("PaySetting", "*", "NamePay", "marchent_tronseller", "select")['ValuePay'];
    $curl = curl_init();
    curl_setopt_array($curl, array(
        CURLOPT_URL => 'https://api.nowpayments.io/v1/' . $payment,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT_MS => 7000,
        CURLOPT_ENCODING => '',
        CURLOPT_SSL_VERIFYPEER => 1,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => array(
            'x-api-key:' . $apinowpayments,
            'Content-Type: application/json'
        ),
    ));
    curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode([
        'price_amount' => $price_amount,
        'price_currency' => 'usd',
        'order_id' => $order_id,
        'order_description' => $order_description,
        'ipn_callback_url' => "https://" . $domainhosts . "/payment/nowpayment.php"
    ]));

    $response = curl_exec($curl);
    return json_decode($response, true);
}
function StatusPayment($paymentid)
{
    $apinowpayments = select("PaySetting", "*", "NamePay", "marchent_tronseller", "select")['ValuePay'];
    $curl = curl_init();
    curl_setopt_array($curl, array(
        CURLOPT_URL => 'https://api.nowpayments.io/v1/payment/' . $paymentid,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 0,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'GET',
        CURLOPT_HTTPHEADER => array(
            'x-api-key:' . $apinowpayments
        ),
    ));
    $response = curl_exec($curl);
    $response = json_decode($response, true);
    return $response;
}
/**
 * Normalize a stored channel reference into a getChatMember chat_id.
 *
 * Accepts a bare username ("zaltivpn"), an @handle, a t.me URL, a numeric
 * chat id (including -100... supergroup ids). Private invite links cannot be
 * resolved by the Bot API, so they normalize to an empty string.
 */
function normalizeTelegramChatId(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }
    // Drop the query/fragment and any surrounding slashes/whitespace.
    $value = (string) preg_split('/[?#]/', $value, 2)[0];
    $value = trim($value, " \t\n\r\0\x0B/");
    // Unwrap t.me/telegram.me URLs, with or without the scheme.
    if (preg_match('~^(?:https?://)?(?:www\.)?(?:t|telegram)\.me(?:/(.*))?$~i', $value, $matches) === 1) {
        $value = trim((string) ($matches[1] ?? ''), " \t\n\r\0\x0B/");
        // Web preview links look like t.me/s/<username>.
        if (stripos($value, 's/') === 0) {
            $value = substr($value, 2);
        }
        // Post links look like t.me/<username>/<message_id>: keep the chat part.
        $value = explode('/', $value)[0];
        // Reserved paths are not usernames: private message links (t.me/c/...),
        // share sheets, folder links and boosts cannot be resolved to a chat.
        if (in_array(strtolower($value), ['c', 'share', 'addlist', 'boost'], true)) {
            return '';
        }
    }
    if ($value === '') {
        return '';
    }
    // Private invite links (t.me/+hash or t.me/joinchat/hash) have no chat id
    // the Bot API could query.
    if ($value[0] === '+' || stripos($value, 'joinchat') === 0) {
        return '';
    }
    // Numeric ids (including -100...) are passed through unchanged.
    if (preg_match('/^-?\d+$/', $value) === 1) {
        return $value;
    }
    $username = ltrim($value, '@');
    if ($username === '') {
        return '';
    }
    return '@' . $username;
}
function channel(array $id_channel)
{
    global $from_id;
    $channel_link = array();
    foreach ($id_channel as $channel) {
        if (isTelegramChatIdEmpty($channel)) {
            continue;
        }
        $chat_id = normalizeTelegramChatId((string) $channel);
        if ($chat_id === '' || isTelegramChatIdEmpty($chat_id)) {
            continue;
        }
        $response = telegram('getChatMember', [
            'chat_id' => $chat_id,
            'user_id' => $from_id
        ]);
        if (is_array($response) && !empty($response['ok'])) {
            $status = $response['result']['status'] ?? '';
            if (!in_array($status, ['member', 'creator', 'administrator'], true)) {
                $channel_link[] = $channel;
            }
        } else {
            $description = is_array($response) ? (string) ($response['description'] ?? '') : '';
            error_log('channel(): getChatMember failed for chat_id ' . $chat_id . ($description !== '' ? ': ' . $description : ''));
        }
    }
    if (count($channel_link) == 0) {
        return [];
    } else {
        return $channel_link;
    }
}
function buildChannelJoinKeyboard(array $pendingChannels)
{
    global $textbotlang;
    $rows = select("channels", "*", null, null, "fetchAll") ?: [];
    $byLink = [];
    foreach ($rows as $row) {
        if (isset($row['link']) && $row['link'] !== null && $row['link'] !== '') {
            $byLink[(string) $row['link']] = $row;
        }
    }
    $keyboard = [
        'inline_keyboard' => [],
    ];
    foreach ($pendingChannels as $channel) {
        $row = $byLink[(string) $channel] ?? null;
        if ($row === null)
            continue;
        if ($row['remark'] == null)
            continue;
        if ($row['linkjoin'] == null)
            continue;
        $keyboard['inline_keyboard'][] = [
            [
                'text' => "{$row['remark']}",
                'url' => $row['linkjoin']
            ],
        ];
    }
    $keyboard['inline_keyboard'][] = [['text' => $textbotlang['users']['channel']['confirmjoin'], 'callback_data' => "confirmchannel"]];
    return json_encode($keyboard);
}
function isValidDate($date)
{
    return (strtotime($date) != false);
}
function invoiceBelongsToUser($invoice, $userId)
{
    return is_array($invoice) && isset($invoice['id_user']) && (string) $invoice['id_user'] === (string) $userId;
}
/**
 * Normalized outcome of a ManagePanel::RemoveUser() result.
 * proceed: the panel user is absent afterwards (success, "not found" or "404").
 * removed: the panel reported an actual success (for the user-facing flag).
 */
function panelRemovalOutcome($res): array
{
    $msg = is_array($res) && is_scalar($res['msg'] ?? null) ? (string) $res['msg'] : '';
    $removed = is_array($res) && !empty($res['status']) && $res['status'] !== 'Unsuccessful' && $res['status'] !== false;
    return [
        'proceed' => $removed || stripos($msg, 'not found') !== false || stripos($msg, '404') !== false,
        'removed' => $removed,
        'msg' => $msg,
    ];
}

/**
 * Count invoices that still share a panel user with the invoice being deleted.
 * Non-terminal statuses (and any status outside the terminal set) block, as
 * does a fresh panel_migrate claim. null = the check itself failed (refuse).
 */
function liveSiblingInvoiceCount(PDO $pdo, string $username, string $panelName, string $excludeIdInvoice, int $now = 0, int $claimTtl = 600): ?int
{
    if ($now <= 0) {
        $now = time();
    }
    $terminal = ['removebyuser', 'removebyadmin', 'removetime', 'removevolume', 'failed', 'unsuccessful'];
    $placeholders = implode(',', array_fill(0, count($terminal), '?'));
    try {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM invoice WHERE username = ? AND Service_location = ? AND id_invoice != ?"
            . " AND (LOWER(TRIM(COALESCE(Status, ''))) NOT IN ($placeholders)"
            . " OR (migrate_state IS NOT NULL AND migrate_claimed_at IS NOT NULL AND migrate_claimed_at >= ?))"
        );
        $stmt->execute(array_merge([$username, $panelName, $excludeIdInvoice], $terminal, [$now - $claimTtl]));
        return (int) $stmt->fetchColumn();
    } catch (Throwable $e) {
        error_log('mirza live sibling check failed: ' . $e->getMessage());
        return null;
    }
}

/**
 * Count waiting cancel_service (remove-request) rows for a username.
 * null = the check itself failed (refuse the delete), mirroring
 * liveSiblingInvoiceCount.
 */
function livePendingCancelRequestCount(PDO $pdo, string $username): ?int
{
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM cancel_service WHERE username = ? AND status = 'waiting'");
        $stmt->execute([$username]);
        return (int) $stmt->fetchColumn();
    } catch (Throwable $e) {
        error_log('mirza pending cancel check failed: ' . $e->getMessage());
        return null;
    }
}
function cubepayFeeValue()
{
    $raw = select("PaySetting", "ValuePay", "NamePay", "feeternado", "select")['ValuePay'] ?? '0';

    return (float) str_replace([',', 'ØŒ'], '', (string) $raw);
}
function cubepayApplyFee($base, $fee)
{
    $base = intval($base);
    if ($fee <= 0) {
        return $base;
    }

    return $fee <= 100
        ? (int) ceil($base * (1 + $fee / 100))
        : $base + (int) round($fee);
}
function cubepayPayableAmount($price)
{
    $status = select("PaySetting", "ValuePay", "NamePay", "feestatusternado", "select")['ValuePay'] ?? 'offfeeternado';
    if ($status !== 'onfeeternado') {
        return intval($price);
    }

    return cubepayApplyFee($price, cubepayFeeValue());
}
function abangatewayEndpoint(): ?string
{
    $endpoint = trim((string) getPaySettingValue('endpointiranpay4', ''));
    if ($endpoint === '' || $endpoint === '0') {
        return null;
    }

    $parts = parse_url($endpoint);
    if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '') {
        return null;
    }

    return rtrim($endpoint, '/');
}

function createPayiranpay4($price, $order_id)
{
    global $domainhosts;

    $api_key = trim((string) getPaySettingValue('apiiranpay4', ''));
    $endpoint = abangatewayEndpoint();
    if ($api_key === '' || $api_key === '0' || $endpoint === null) {
        return ['success' => false, 'message' => 'iranpay4: key or endpoint is unset'];
    }

    $curl = curl_init();
    curl_setopt_array($curl, [
        CURLOPT_URL => $endpoint . '/create',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Bearer ' . $api_key,
        ],
        CURLOPT_POSTFIELDS => json_encode([
            'amount' => intval($price),
            'order_id' => $order_id,
            'callback_url' => "https://$domainhosts/payment/iranpay4.php",
        ], JSON_UNESCAPED_UNICODE),
    ]);

    $response = curl_exec($curl);
    if ($response === false) {
        curl_close($curl);
        return ['success' => false, 'message' => 'iranpay4: gateway unreachable'];
    }
    curl_close($curl);

    return json_decode($response, true) ?: ['success' => false, 'message' => 'iranpay4: bad response'];
}

function cubepay($order_id, $price, $customer_user_id)
{
    global $domainhosts;
    $token_cubepay = select("PaySetting", "*", "NamePay", "apiternado", "select")['ValuePay'];
    $amount_toman = cubepayPayableAmount($price);
    $curl = curl_init();
    curl_setopt_array($curl, array(
        CURLOPT_URL => 'https://cubevps.ir/pay/create-order.php',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => array(
            'Content-Type: application/json',
            'Authorization: Bearer ' . $token_cubepay
        ),
    ));
    curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode([
        'price_amount' => $amount_toman,
        'order_id' => $order_id,
        'callback_url' => "https://$domainhosts/payment/iranpay2.php",
        'redirect_after_payment' => false,
        'customer_user_id' => (string) $customer_user_id,
    ], JSON_UNESCAPED_UNICODE));

    $response = curl_exec($curl);
    curl_close($curl);

    $decoded = json_decode($response, true);
    if (is_array($decoded) && empty($decoded['payment_link']) && !empty($decoded['pay_page_url'])) {
        $decoded['payment_link'] = $decoded['pay_page_url'];
    }

    return $decoded;
}

function cubepayCardDetailsText($payment)
{
    global $textbotlang;

    if (empty($payment['show_card_in_bot']) || empty($payment['card']['number'])) {
        return null;
    }

    $amount  = intval($payment['pay_amount_toman'] ?? 0);
    $minutes = intval($payment['expires_in_minutes'] ?? 0);
    if ($amount < 1 || $minutes < 1) {
        return null;
    }

    $holder = trim((string) ($payment['card']['holder'] ?? ''));
    if ($holder === '') {
        $holder = '-';
    }

    $template = $textbotlang['users']['Balance']['cubepayCardDetails'] ?? '';
    if ($template === '') {
        return null;
    }

    return sprintf(
        $template,
        htmlspecialchars((string) $payment['card']['number'], ENT_QUOTES, 'UTF-8'),
        htmlspecialchars($holder, ENT_QUOTES, 'UTF-8'),
        number_format($amount),
        $minutes
    );
}
function formatBytes($bytes, $precision = 2): string
{
    global $textbotlang;
    static $diag = [];
    $diagOnce = static function (string $key, string $message) use (&$diag): void {
        if (!isset($diag[$key])) {
            $diag[$key] = true;
            error_log('formatBytes: ' . $message);
        }
    };
    $units = $textbotlang['common']['units'] ?? null;
    if (!is_array($textbotlang)) {
        $diagOnce('lang-type', 'global textbotlang is ' . get_debug_type($textbotlang) . ' (expected array)');
    } elseif (!is_array($units)) {
        $diagOnce('units-type', 'textbotlang common.units is ' . get_debug_type($units));
    }
    $units = is_array($units) ? $units : [];
    foreach (['byte' => 'B', 'kilobyte' => 'KB', 'megabyte' => 'MB', 'gigabyteAlt' => 'GB', 'terabyte' => 'TB'] as $unitKey => $fallback) {
        $raw = $units[$unitKey] ?? null;
        if (!is_string($raw)) {
            $diagOnce('unit-' . $unitKey, 'textbotlang common.units.' . $unitKey . ' is ' . get_debug_type($raw) . ' (' . var_export($raw, true) . '); using fallback "' . $fallback . '"');
        }
    }
    $suffixes = [
        is_string($units['byte'] ?? null) ? $units['byte'] : 'B',
        is_string($units['kilobyte'] ?? null) ? $units['kilobyte'] : 'KB',
        is_string($units['megabyte'] ?? null) ? $units['megabyte'] : 'MB',
        is_string($units['gigabyteAlt'] ?? null) ? $units['gigabyteAlt'] : 'GB',
        is_string($units['terabyte'] ?? null) ? $units['terabyte'] : 'TB',
    ];
    $bytes = is_numeric($bytes) ? (float) $bytes : 0.0;
    if (!is_finite($bytes) || $bytes <= 0) {
        if (!is_finite($bytes)) {
            $backtrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);
            $frame = $backtrace[1] ?? [];
            $caller = ($frame['function'] ?? '?') . '@' . basename((string) ($frame['file'] ?? '?')) . ':' . (int) ($frame['line'] ?? 0);
            $diagOnce('input-' . $caller, 'non-finite input ' . get_debug_type($bytes) . ' (value ' . var_export($bytes, true) . ') from ' . $caller);
        }
        return '0 ' . $suffixes[0];
    }
    $power = (int) floor(log($bytes, 1024));
    $power = max(0, min(count($suffixes) - 1, $power));
    $precision = is_numeric($precision) ? (int) $precision : 2;
    $value = round(pow(1024, log($bytes, 1024) - $power), $precision);
    if (!is_finite($value)) {
        $value = 0;
    }
    return $value . ' ' . $suffixes[$power];
}
function generateUsernameSuffix(int $length = 8): string
{
    $length = max(1, $length);
    $characters = 'abcdefghijklmnopqrstuvwxyz0123456789';
    $max = strlen($characters) - 1;
    $suffix = '';
    for ($i = 0; $i < $length; $i++) {
        $suffix .= $characters[random_int(0, $max)];
    }
    return $suffix;
}
/**
 * Replace the trailing "_<segment>" of a generated username with a fresh
 * random suffix so a collision never reintroduces a numeric prefix.
 */
function refreshUsernameSuffix(string $username): string
{
    $username = rtrim($username, " _");
    if ($username === '') {
        return generateUsernameSuffix();
    }
    $separator = strrpos($username, '_');
    if ($separator !== false) {
        $tail = substr($username, $separator + 1);
        // Only replace machine-generated tails (a counter or the random suffix
        // itself); user-chosen text is preserved by appending a new suffix.
        if ($tail !== '' && preg_match('/^(?:\d+|[a-z0-9]{8})$/', $tail)) {
            return substr($username, 0, $separator + 1) . generateUsernameSuffix();
        }
    }
    return $username . '_' . generateUsernameSuffix();
}
function generateUsername($from_id, $Metode, $username, $randomString, $text, $namecustome, $usernamecustom)
{
    $setting = select("setting", "*", null, null, "select");
    $user = select("user", "*", "id", $from_id, "select");
    if ($user == false) {
        $user = array('number_username' => '');
    }
    $randomString = trim((string) $randomString);
    if ($randomString === '')
        $randomString = bin2hex(random_bytes(4));
    $fallback = $from_id . "_" . $randomString;
    switch (usernameMethodKey($Metode)) {
        case 'usernameSequential':
            if ($username == "NOT_USERNAME" && preg_match('/^\w{3,32}$/', (string) $namecustome))
                $username = $namecustome;
            $generated = $username . "_" . $user['number_username'];
            break;
        case 'customUsername':
            $generated = $text;
            break;
        case 'customUsernameRandom':
            $generated = $text . "_" . rand(1000000, 9999999);
            break;
        case 'customTextRandom':
            $generated = $namecustome . "_" . $randomString;
            break;
        case 'customTextSequential':
            if (preg_match('/^\w{3,32}$/', (string) $namecustome))
                $generated = $namecustome . "_" . generateUsernameSuffix();
            else
                $generated = $namecustome . "_" . $setting['numbercount'];
            break;
        case 'numericIdSequential':
            $generated = $from_id . "_" . $user['number_username'];
            break;
        case 'agentCustomTextSequential':
            if ($usernamecustom != "none")
                $generated = $usernamecustom . "_" . generateUsernameSuffix();
            elseif (preg_match('/^\w{3,32}$/', (string) $namecustome))
                $generated = $namecustome . "_" . generateUsernameSuffix();
            else
                $generated = $namecustome . "_" . $setting['numbercount'];
            break;
        case 'numericIdRandom':
        default:
            $generated = $fallback;
    }
    $generated = trim((string) $generated, " _");
    if (strlen($generated) < 3)
        $generated = $fallback;
    return $generated;
}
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
if (!function_exists('panel_proxy_options')) {
    /**
     * Curl options for the optional SOCKS5 proxy used for panel and
     * subscription requests ($panel_socks_proxy in config.php).
     *
     * Accepted format: host:port or user:pass@host:port. SOCKS5 hostname
     * resolution is requested so panel DNS names resolve through the proxy.
     * An invalid value is logged once and ignored (direct connection).
     *
     * @param array $options Curl option map (CURLOPT_* => value).
     * @return array The same map with the proxy options added when configured.
     */
    function panel_proxy_options(array $options): array
    {
        $rawProxy = $GLOBALS['panel_socks_proxy'] ?? '';
        $proxy = is_scalar($rawProxy) ? trim((string) $rawProxy) : '';
        if ($proxy === '' && is_scalar($rawProxy)) {
            return $options;
        }

        $credentials = '';
        $hostPort = $proxy;
        $at = strrpos($proxy, '@');
        if ($at !== false) {
            $credentials = substr($proxy, 0, $at);
            $hostPort = substr($proxy, $at + 1);
        }

        $host = '';
        $port = 0;
        $valid = false;
        if (preg_match('/^([A-Za-z0-9._-]+):(\d{1,5})$/', $hostPort, $match) === 1
            && preg_match('/[A-Za-z0-9]/', $match[1]) === 1) {
            $host = $match[1];
            $port = (int) $match[2];
            $valid = $port >= 1 && $port <= 65535;
        }
        if ($valid && $at !== false) {
            $valid = preg_match('/^[^:@\r\n]+:[^\r\n]+$/', $credentials) === 1;
        }

        if (!$valid) {
            if (empty($GLOBALS['panel_socks_proxy_warned'])) {
                $GLOBALS['panel_socks_proxy_warned'] = true;
                error_log('Invalid $panel_socks_proxy value; expected host:port or user:pass@host:port. Continuing without a proxy.');
            }
            return $options;
        }

        $options[CURLOPT_PROXY] = $host . ':' . $port;
        $options[CURLOPT_PROXYTYPE] = CURLPROXY_SOCKS5_HOSTNAME;
        if ($credentials !== '') {
            $options[CURLOPT_PROXYUSERPWD] = $credentials;
        }

        return $options;
    }
}

/**
 * SSRF guard for panel-returned subscription URLs fetched by outputlink().
 *
 * Trust split: panel BASE urls are operator-configured and may legitimately
 * be LAN/private http endpoints reached with panel credentials via
 * request.php and the panel drivers, which this guard does not touch (and
 * normalizePanelUrl() below only rejects non-http(s) schemes there). A
 * subscription_url, by contrast, is returned BY the panel, so it is lower
 * trust: only http/https is allowed and hosts resolving to non-public
 * addresses (loopback, link-local incl. the 169.254.169.254 cloud-metadata
 * address, reserved/documentation, multicast) are refused. RFC1918/CGNAT/ULA
 * private hosts are refused by default as well.
 *
 * Operators whose panel legitimately serves subscriptions from a LAN
 * address can set $mirza_allow_private_subscription_urls = true in
 * config.php; that re-allows RFC1918/ULA only — loopback, link-local and
 * reserved ranges stay blocked.
 *
 * Residuals: the host is resolved here and again by curl, so a DNS-rebinding
 * TOCTOU window remains; redirect hops are re-checked (scheme + host class)
 * by the Location-header guard in outputlink(), but a public URL that
 * redirects through a chain is only as safe as those per-hop checks.
 *
 * @return string 'public'|'private'|'nonpublic'
 */
function mirzaIpAddressClass($ip)
{
    $packed = @inet_pton((string) $ip);
    if ($packed === false) {
        return 'nonpublic';
    }
    if (strlen($packed) === 4) {
        $long = unpack('N', $packed)[1];
        $first = ($long >> 24) & 0xFF;
        $second = ($long >> 16) & 0xFF;
        $third = ($long >> 8) & 0xFF;
        if ($first === 0 || $first === 127) {
            return 'nonpublic';
        }
        if ($first === 10 || ($first === 172 && $second >= 16 && $second <= 31) || ($first === 192 && $second === 168)) {
            return 'private';
        }
        if ($first === 100 && $second >= 64 && $second <= 127) {
            return 'private';
        }
        if ($first === 169 && $second === 254) {
            return 'nonpublic';
        }
        if ($first === 192 && $second === 0 && $third === 0) {
            return 'nonpublic';
        }
        if ($first === 192 && $second === 0 && $third === 2) {
            return 'nonpublic';
        }
        if ($first === 198 && ($second === 18 || $second === 19)) {
            return 'nonpublic';
        }
        if ($first === 198 && $second === 51 && $third === 100) {
            return 'nonpublic';
        }
        if ($first === 203 && $second === 0 && $third === 113) {
            return 'nonpublic';
        }
        if ($first >= 224) {
            return 'nonpublic';
        }
        return 'public';
    }
    // IPv4-mapped IPv6 (::ffff:a.b.c.d): classify by the embedded IPv4.
    if (bin2hex(substr($packed, 0, 10)) === '00000000000000000000' && bin2hex(substr($packed, 10, 2)) === 'ffff') {
        return mirzaIpAddressClass(implode('.', unpack('C4', substr($packed, 12))));
    }
    if ($packed === @inet_pton('::1') || $packed === @inet_pton('::')) {
        return 'nonpublic';
    }
    $byte0 = ord($packed[0]);
    $byte1 = ord($packed[1]);
    if (($byte0 & 0xFE) === 0xFC) {
        return 'private';
    }
    if ($byte0 === 0xFE && ($byte1 & 0xC0) === 0x80) {
        return 'nonpublic';
    }
    if ($byte0 === 0xFF) {
        return 'nonpublic';
    }
    if (bin2hex(substr($packed, 0, 4)) === '20010db8') {
        return 'nonpublic';
    }
    if (bin2hex(substr($packed, 0, 8)) === '0100000000000000') {
        return 'nonpublic';
    }
    // NAT64 well-known prefix (64:ff9b::/96) embeds an IPv4 in the last 32 bits.
    if (bin2hex(substr($packed, 0, 12)) === '0064ff9b0000000000000000') {
        return mirzaIpAddressClass(implode('.', unpack('C4', substr($packed, 12))));
    }
    return 'public';
}

/**
 * Classify a URL host after resolving it (literal IPs are checked directly).
 *
 * @return string 'public'|'private'|'nonpublic'|'unknown' ('unknown' when no
 *         address could be resolved here; curl's own resolver may still find
 *         one — see the TOCTOU residual noted above)
 */
function mirzaSubscriptionHostClass($host)
{
    static $cache = [];
    $host = strtolower(trim((string) $host));
    $host = trim($host, '[]');
    $host = rtrim($host, '.');
    if ($host === '') {
        return 'nonpublic';
    }
    if (isset($cache[$host])) {
        return $cache[$host];
    }
    if ($host === 'localhost' || substr($host, -10) === '.localhost') {
        $cache[$host] = 'nonpublic';
        return $cache[$host];
    }
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        $cache[$host] = mirzaIpAddressClass($host);
        return $cache[$host];
    }
    // Single-integer IPv4 spellings (decimal "2130706433", hex "0x7f000001")
    // that some resolvers accept as 127.0.0.1: classify the decoded address
    // instead of depending on the local resolver. Dotted dec/octal forms are
    // already resolved by gethostbynamel() below on standard resolvers.
    if (preg_match('/^(?:0x[0-9a-f]+|\d+)$/iD', $host) === 1) {
        $value = stripos($host, '0x') === 0 ? (float) hexdec($host) : (float) $host;
        if ($value >= 0 && $value <= 4294967295) {
            $intValue = (int) $value;
            $dotted = (($intValue >> 24) & 0xFF) . '.' . (($intValue >> 16) & 0xFF) . '.' . (($intValue >> 8) & 0xFF) . '.' . ($intValue & 0xFF);
            $cache[$host] = mirzaIpAddressClass($dotted);
            return $cache[$host];
        }
    }
    $addresses = [];
    $v4 = @gethostbynamel($host);
    if (is_array($v4)) {
        $addresses = array_merge($addresses, $v4);
    }
    if (function_exists('dns_get_record')) {
        $aaaa = @dns_get_record($host, DNS_AAAA);
        if (is_array($aaaa)) {
            foreach ($aaaa as $record) {
                if (!empty($record['ipv6'])) {
                    $addresses[] = $record['ipv6'];
                }
            }
        }
    }
    if ($addresses === []) {
        $cache[$host] = 'unknown';
        return $cache[$host];
    }
    $worst = 'public';
    foreach ($addresses as $address) {
        $class = mirzaIpAddressClass($address);
        if ($class === 'nonpublic') {
            $cache[$host] = 'nonpublic';
            return $cache[$host];
        }
        if ($class === 'private') {
            $worst = 'private';
        }
    }
    $cache[$host] = $worst;
    return $cache[$host];
}

function mirzaUrlIsSafeForSubscriptionFetch($url, $allowPrivate = false, $isRedirect = false)
{
    $url = trim((string) $url);
    if ($url === '' || preg_match('/\s/', $url) === 1) {
        return false;
    }
    $parts = @parse_url($url);
    if ($parts === false || empty($parts['host'])) {
        // A relative redirect target stays on the already-checked host.
        return $isRedirect;
    }
    if (isset($parts['scheme'])) {
        $scheme = strtolower((string) $parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return false;
        }
    } elseif (!$isRedirect) {
        return false;
    }
    $class = mirzaSubscriptionHostClass($parts['host']);
    if ($class === 'nonpublic') {
        return false;
    }
    if ($class === 'private' && !$allowPrivate) {
        return false;
    }
    return true;
}

function outputlink($text)
{
    $allowPrivateSubscriptionUrls = !empty($GLOBALS['mirza_allow_private_subscription_urls']);
    if (!mirzaUrlIsSafeForSubscriptionFetch($text, $allowPrivateSubscriptionUrls)) {
        error_log('Blocked unsafe subscription URL in outputlink() (scheme/host policy).');
        return null;
    }
    $ch = curl_init();
    $sslVerify = $GLOBALS['request_ssl_verify'] ?? true;
    if (!$sslVerify && empty($GLOBALS['request_ssl_verify_warned'])) {
        $GLOBALS['request_ssl_verify_warned'] = true;
        error_log('WARNING: TLS certificate verification is disabled for panel API calls ($request_ssl_verify = false). Enable it unless the panel uses a self-signed certificate.');
    }
    $userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36';
    curl_setopt_array($ch, panel_proxy_options(array(
        CURLOPT_URL => $text,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT_MS => ($GLOBALS['request_exec_timeout'] ?? null) ?: 10000,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_HEADERFUNCTION => static function ($curl, $header) use ($allowPrivateSubscriptionUrls) {
            if (stripos($header, 'Location:') === 0) {
                $location = trim(substr($header, strlen('Location:')));
                if ($location !== '' && !mirzaUrlIsSafeForSubscriptionFetch($location, $allowPrivateSubscriptionUrls, true)) {
                    return 0;
                }
            }
            return strlen($header);
        },
        CURLOPT_SSL_VERIFYPEER => $sslVerify,
        CURLOPT_SSL_VERIFYHOST => $sslVerify ? 2 : 0,
        CURLOPT_USERAGENT => $userAgent,
    )));
    $response = curl_exec($ch);
    if ($response === false) {
        mirzaPanelTlsFailure($text, curl_errno($ch), curl_error($ch));
        return null;
    } else {
        return $response;
    }
}

/**
 * Atomically update a JSON wallet file under an exclusive lock.
 *
 * The mutate callback receives the decoded wallet array and must return the
 * new wallet array. Returning it unchanged skips the write entirely. The file
 * is re-read under the lock, the replacement is fully checked, and on any
 * failure the previous contents are restored. Callers are responsible for
 * validating the path before calling this helper.
 *
 * @return array{ok: bool, error: string}
 */
function wallet_json_update(string $file, callable $mutate): array
{
    if (!is_file($file)) {
        return ['ok' => false, 'error' => 'wallet file missing'];
    }
    $handle = @fopen($file, 'r+');
    if ($handle === false) {
        return ['ok' => false, 'error' => 'could not open wallet file'];
    }
    $lockAcquired = false;
    $result = ['ok' => false, 'error' => 'unknown error'];
    try {
        // Bounded non-blocking retry: a sales-bot write finishes in milliseconds,
        // but a genuinely stuck lock must fail and skip instead of hanging the cron.
        for ($attempt = 0; $attempt < 20; $attempt++) {
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                $lockAcquired = true;
                break;
            }
            usleep(10000);
        }
        if (!$lockAcquired) {
            $result = ['ok' => false, 'error' => 'flock failed'];
        } else {
            $lockAcquired = true;
            $raw = stream_get_contents($handle);
            $wallet = ($raw === false || trim($raw) === '') ? null : json_decode($raw, true);
            if (!is_array($wallet)) {
                $result = ['ok' => false, 'error' => 'invalid wallet JSON'];
            } else {
                $updated = $mutate($wallet);
                if (!is_array($updated)) {
                    $result = ['ok' => false, 'error' => 'mutation rejected'];
                } else {
                    $encoded = json_encode($updated);
                    if ($encoded === false) {
                        $result = ['ok' => false, 'error' => 'encode failed'];
                    } elseif ($encoded === $raw) {
                        // Nothing changed: do not rewrite the file.
                        $result = ['ok' => true, 'error' => ''];
                    } elseif (!rewind($handle) || !ftruncate($handle, 0)) {
                        $result = ['ok' => false, 'error' => 'truncate failed'];
                    } else {
                        $written = fwrite($handle, $encoded);
                        if ($written === false || $written !== strlen($encoded) || !fflush($handle)) {
                            $result = ['ok' => false, 'error' => 'write failed'];
                        } else {
                            $result = ['ok' => true, 'error' => ''];
                        }
                    }
                    if (!$result['ok']) {
                        // Best effort: keep the previous contents on failure.
                        @rewind($handle);
                        @ftruncate($handle, 0);
                        @fwrite($handle, $raw);
                        @fflush($handle);
                    }
                }
            }
        }
    } catch (Throwable $e) {
        $result = ['ok' => false, 'error' => $e->getMessage()];
    } finally {
        if ($lockAcquired) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);
    }

    return $result;
}

function deductBalance($user, $amount)
{
    global $pdo;
    if ($amount <= 0) {
        return true;
    }
    $minBalance = $user['agent'] == "n2" ? (intval($user['maxbuyagent']) != 0 ? -intval($user['maxbuyagent']) : null) : 0;
    $stmt = $pdo->prepare("UPDATE user SET Balance = Balance - ? WHERE id = ? AND (? IS NULL OR Balance - ? >= ?)");
    $stmt->execute([$amount, $user['id'], $minBalance, $amount, $minBalance]);
    clearSelectCache('user');
    return $stmt->rowCount() === 1;
}
function addBalance($userId, $amount)
{
    global $pdo;
    if ($amount <= 0) {
        return;
    }
    $stmt = $pdo->prepare("UPDATE user SET Balance = Balance + ? WHERE id = ?");
    $stmt->execute([$amount, $userId]);
    clearSelectCache('user');
}

/**
 * Apply a direct administrator balance credit inside a locked transaction.
 * Shared single copy (moved from admin.php per R2): the bot manual-balance
 * flow and the miniapp admin balance endpoints both call this helper.
 */
function admin_manual_balance_add(string $targetId, int $amount, string $reason, string $actorId): array
{
    global $pdo;

    $ownTx = !$pdo->inTransaction();
    try {
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        $lock = $pdo->prepare("SELECT Balance FROM user WHERE id = ? FOR UPDATE");
        $lock->execute([$targetId]);
        $lockedUser = $lock->fetch(PDO::FETCH_ASSOC);
        if (!is_array($lockedUser)) {
            throw new RuntimeException('manual balance target user not found');
        }
        $before = intval($lockedUser['Balance'] ?? 0);
        if ($before + $amount > 2147483647) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'code' => 'overflow'];
        }
        $randomString = bin2hex(random_bytes(5));
        $dateacc = (new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran')))->format('Y/m/d H:i:s');
        $stmt = $pdo->prepare("INSERT INTO Payment_report (id_user,id_order,time,price,payment_Status,Payment_Method,id_invoice,reconciled) VALUES (?,?,?,?,?,?,?,?)");
        $stmt->execute([$targetId, $randomString, $dateacc, $amount, 'paid', 'add balance by admin', null, 'manual']);
        addBalance($targetId, $amount);
        $after = $before + $amount;
        log_balance_change($targetId, $amount, $before, $after, 'manual', $reason, $actorId, $randomString);
        if ($ownTx) {
            $pdo->commit();
        }
        return ['ok' => true, 'code' => 'ok', 'after' => $after, 'ref' => $randomString];
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('manual balance add failed: ' . $e->getMessage() . '; user=' . $targetId);
        return ['ok' => false, 'code' => 'error'];
    }
}

/**
 * Apply a direct administrator balance deduction inside a locked transaction.
 * Shared single copy (moved from admin.php per R2).
 */
function admin_manual_balance_deduct(string $targetId, int $amount, string $reason, string $actorId): array
{
    global $pdo;

    $ownTx = !$pdo->inTransaction();
    try {
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        $lock = $pdo->prepare("SELECT * FROM user WHERE id = ? FOR UPDATE");
        $lock->execute([$targetId]);
        $lockedUser = $lock->fetch(PDO::FETCH_ASSOC);
        if (!is_array($lockedUser)) {
            throw new RuntimeException('manual balance deduction target user not found');
        }
        $before = intval($lockedUser['Balance'] ?? 0);
        if (!deductBalance($lockedUser, $amount)) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'code' => 'not_enough'];
        }
        $after = $before - $amount;
        $randomString = bin2hex(random_bytes(5));
        $dateacc = (new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran')))->format('Y/m/d H:i:s');
        $stmt = $pdo->prepare("INSERT INTO Payment_report (id_user,id_order,time,price,payment_Status,Payment_Method,id_invoice,reconciled) VALUES (?,?,?,?,?,?,?,?)");
        $stmt->execute([$targetId, $randomString, $dateacc, $amount, 'paid', 'low balance by admin', null, 'manual']);
        log_balance_change($targetId, -$amount, $before, $after, 'manual', $reason, $actorId, $randomString);
        if ($ownTx) {
            $pdo->commit();
        }
        return ['ok' => true, 'code' => 'ok', 'after' => $after, 'ref' => $randomString];
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('manual balance deduction failed: ' . $e->getMessage() . '; user=' . $targetId);
        return ['ok' => false, 'code' => 'error'];
    }
}
/**
 * Main-bot admin flows must not act on rows owned by an agent sales bot.
 * Shared single copy (moved from admin.php per R2).
 */
function admin_payment_is_main_bot(array $payment): bool
{
    return trim((string) ($payment['bottype'] ?? '')) === '';
}

/**
 * Credit a manually reviewed payment with a mandatory administrator reason.
 * Shared single copy (moved from admin.php per R2): the bot manual-credit
 * flow and the miniapp admin endpoints both call this helper.
 * The caller owns the mirza_receipt_gate lock across the duplicate gate,
 * claim, and credit; this function never acquires the lock itself.
 */
function admin_manual_payment_credit(string $paymentId, int $amount, string $reason, string $actorId, bool $allowDuplicateOverride = false): array
{
    global $pdo;

    $ownTx = !$pdo->inTransaction();
    try {
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        $receiptGate = receipt_paid_gate($paymentId, $allowDuplicateOverride, '');
        if (!($receiptGate['allowed'] ?? false)) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'code' => 'duplicate'];
        }
        $receiptFlagged = ($receiptGate['flagged'] ?? false) === true;
        $claim = $pdo->prepare("UPDATE Payment_report SET payment_Status='paid', reconciled='manual'
            WHERE id_order = ?
              AND (bottype IS NULL OR bottype = '')
              AND (reconciled IS NULL OR reconciled = '' OR reconciled = 'held_limit')
              AND payment_Status NOT IN ('paid', 'reject', 'rejected', 'expire')
              AND (refunded_at IS NULL OR refunded_at = '')");
        $claim->execute([$paymentId]);
        clearSelectCache('Payment_report');
        if ($claim->rowCount() !== 1) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'code' => 'already'];
        }
        if ($allowDuplicateOverride && $receiptFlagged) {
            if (!receipt_record_override($paymentId, $actorId, '', true)) {
                if ($ownTx && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                return ['ok' => false, 'code' => 'duplicate'];
            }
        }
        $payment = select("Payment_report", "*", "id_order", $paymentId, "select", ['cache' => false]);
        if (!is_array($payment)) {
            throw new RuntimeException('manual credit payment disappeared');
        }
        $userId = (string) $payment['id_user'];
        $lock = $pdo->prepare("SELECT Balance FROM user WHERE id = ? FOR UPDATE");
        $lock->execute([$userId]);
        $lockedUser = $lock->fetch(PDO::FETCH_ASSOC);
        if (!is_array($lockedUser)) {
            throw new RuntimeException('manual credit target user not found');
        }
        $before = intval($lockedUser['Balance'] ?? 0);
        if ($before + $amount > 2147483647) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'code' => 'overflow'];
        }
        addBalance($userId, $amount);
        $after = $before + $amount;
        log_balance_change($userId, $amount, $before, $after, 'manual', $reason, $actorId, $paymentId);
        if ($ownTx) {
            $pdo->commit();
        }
        return ['ok' => true, 'code' => 'ok', 'after' => $after, 'user_id' => $userId];
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('manual deposit credit failed: ' . $e->getMessage() . '; payment=' . $paymentId);
        return ['ok' => false, 'code' => 'error'];
    }
}
function admin_order_price(array $owner, array $product): int
{
    $price = floatval($product['price_product']);
    if (intval($owner['pricediscount'] ?? 0) != 0) {
        $price = $price - ($price * $owner['pricediscount']) / 100;
    }
    return (int) max(0, round($price));
}
function cancelPendingGatewayOrders($id_user): void
{
    global $pdo;
    // Only invoices with no Payment_report at all are abandoned. A linked
    // payment in ANY status (including a paid one claimed concurrently) must
    // keep its invoice, otherwise a paid order could lose its order row.
    $stmt = $pdo->prepare("DELETE FROM invoice WHERE id_user = ? AND Status = 'unpaid' AND NOT EXISTS (SELECT 1 FROM Payment_report pr WHERE pr.id_order = invoice.id_payment)");
    $stmt->execute([$id_user]);
    $stmt = $pdo->prepare("DELETE FROM service_other WHERE id_user = ? AND status = 'unpaid' AND NOT EXISTS (SELECT 1 FROM Payment_report pr WHERE pr.id_order = service_other.id_payment)");
    $stmt->execute([$id_user]);
    clearSelectCache('invoice');
    clearSelectCache('service_other');
}
/**
 * Adds the "pay the full order amount with a gateway" choice to an order
 * payment keyboard. It is only offered while the customer has a wallet
 * shortfall and the order is still only partly covered, so the normal
 * shortfall and wallet-only paths keep their exact keyboard.
 */
function paymentKeyboardWithFullAmount($keyboardJson, $orderPrice, $payableAmount, $balance)
{
    global $textbotlang;
    $orderPrice = (int) $orderPrice;
    $payableAmount = (int) $payableAmount;
    $balance = (int) $balance;
    if ($orderPrice <= 0 || $payableAmount <= 0 || $payableAmount >= $orderPrice || $balance >= $orderPrice) {
        return $keyboardJson;
    }
    $keyboard = json_decode((string) $keyboardJson, true);
    if (!is_array($keyboard) || !isset($keyboard['inline_keyboard']) || !is_array($keyboard['inline_keyboard'])) {
        return $keyboardJson;
    }
    $label = $textbotlang['users']['sell']['payFullWithGateway'] ?? '💳 Pay the full amount with the gateway';
    $rows = $keyboard['inline_keyboard'];
    $insertAt = count($rows);
    if ($insertAt > 0) {
        $lastRow = $rows[$insertAt - 1];
        if (is_array($lastRow) && (($lastRow[0]['callback_data'] ?? '') === 'colselist')) {
            $insertAt--;
        }
    }
    array_splice($rows, $insertAt, 0, [[
        ['text' => $label, 'callback_data' => 'payfull'],
    ]]);
    $keyboard['inline_keyboard'] = $rows;
    return json_encode($keyboard, JSON_UNESCAPED_UNICODE);
}
function linkPaymentToOrder(string $order_id, $user): bool
{
    global $pdo;
    $orderId = trim((string) $order_id);
    $step = (string) ($user['step'] ?? '');
    $processingValue = $user['Processing_value_one'] ?? null;
    $userId = $user['id'] ?? null;
    if ($orderId === '' || $processingValue === null || $processingValue === '') {
        return false;
    }

    $linked = false;
    if ($step === "get_step_payment_buy") {
        $updated = false;
        if ($userId !== null && $userId !== '') {
            $stmt = $pdo->prepare("UPDATE invoice SET id_payment = ? WHERE id_invoice = ? AND id_user = ?");
            $stmt->execute([$orderId, $processingValue, $userId]);
            $updated = $stmt->rowCount() > 0;
        }
        if (!$updated) {
            // Ownership was already validated before linking. Retry by the unique
            // order id only so a legacy id_user mismatch cannot produce linkFailed.
            $stmt = $pdo->prepare("UPDATE invoice SET id_payment = ? WHERE id_invoice = ?");
            $stmt->execute([$orderId, $processingValue]);
        }
        clearSelectCache('invoice');
        $row = select("invoice", "id_payment", "id_invoice", $processingValue, "select", ['cache' => false]);
        $linked = is_array($row) && (string) ($row['id_payment'] ?? '') === $orderId;
        if (!$linked) {
            error_log(sprintf(
                'linkPaymentToOrder failed: table=%s orderId=%s userId=%s processingValue=%s step=%s rowExists=%s currentIdPayment=%s',
                'invoice',
                $orderId,
                (string) ($userId ?? ''),
                (string) $processingValue,
                $step,
                is_array($row) ? 'yes' : 'no',
                is_array($row) ? (string) ($row['id_payment'] ?? '') : ''
            ));
        }
        if ($linked && $userId !== null && $userId !== '') {
            step('home', $userId);
        }
    } elseif ($step === "get_step_payment_service") {
        $updated = false;
        if ($userId !== null && $userId !== '') {
            $stmt = $pdo->prepare("UPDATE service_other SET id_payment = ? WHERE id = ? AND id_user = ?");
            $stmt->execute([$orderId, $processingValue, $userId]);
            $updated = $stmt->rowCount() > 0;
        }
        if (!$updated) {
            // Ownership was already validated before linking. Retry by the unique
            // order id only so a legacy id_user mismatch cannot produce linkFailed.
            $stmt = $pdo->prepare("UPDATE service_other SET id_payment = ? WHERE id = ?");
            $stmt->execute([$orderId, $processingValue]);
        }
        clearSelectCache('service_other');
        $row = select("service_other", "id_payment", "id", $processingValue, "select", ['cache' => false]);
        $linked = is_array($row) && (string) ($row['id_payment'] ?? '') === $orderId;
        if (!$linked) {
            error_log(sprintf(
                'linkPaymentToOrder failed: table=%s orderId=%s userId=%s processingValue=%s step=%s rowExists=%s currentIdPayment=%s',
                'service_other',
                $orderId,
                (string) ($userId ?? ''),
                (string) $processingValue,
                $step,
                is_array($row) ? 'yes' : 'no',
                is_array($row) ? (string) ($row['id_payment'] ?? '') : ''
            ));
        }
        if ($linked && $userId !== null && $userId !== '') {
            step('home', $userId);
        }
    }
    return $linked;
}
function paymentOrder($order_id): array
{
    return [
        'invoice' => select("invoice", "*", "id_payment", $order_id, "select") ?: false,
        'service' => select("service_other", "*", "id_payment", $order_id, "select") ?: false,
    ];
}
function claimPaymentPaid($order_id)
{
    global $pdo;
    $stmt = $pdo->prepare("UPDATE Payment_report SET payment_Status = 'paid'
        WHERE id_order = :id_order
          AND (reconciled IS NULL OR reconciled = '')
          AND (refunded_at IS NULL OR refunded_at = '')
          AND payment_Status NOT IN ('paid', 'reject', 'rejected', 'expire')");
    $stmt->bindValue(':id_order', $order_id);
    $stmt->execute();
    clearSelectCache('Payment_report');
    if ($stmt->rowCount() >= 1) {
        return true;
    }

    // A gateway can report money for a row that was already rejected, expired,
    // or refunded. Never let that row be pre-claimed as paid; flag it for
    // manual review instead so the money is not silently credited or lost.
    $row = select("Payment_report", "*", "id_order", $order_id, "select", ['cache' => false]);
    if (is_array($row)) {
        $status = strtolower(trim((string) ($row['payment_Status'] ?? '')));
        $refundedAt = trim((string) ($row['refunded_at'] ?? ''));
        $reconciled = strtolower(trim((string) ($row['reconciled'] ?? '')));
        if ($refundedAt === ''
            && in_array($status, ['reject', 'rejected', 'expire'], true)
            && $reconciled !== 'delivered'
        ) {
            $hold = $pdo->prepare("UPDATE Payment_report SET reconciled = 'held_limit'
                WHERE id_order = ?
                  AND (refunded_at IS NULL OR refunded_at = '')
                  AND (reconciled IS NULL OR reconciled = '' OR reconciled = 'held_limit')");
            $hold->execute([$order_id]);
            clearSelectCache('Payment_report');
            if ($hold->rowCount() > 0) {
                notify_payment_held($order_id, 'Gateway reported a payment for a closed row; manual review required.');
            } else {
                $heldRow = select("Payment_report", "reconciled", "id_order", $order_id, "select", ['cache' => false]);
                if (is_array($heldRow) && strtolower(trim((string) ($heldRow['reconciled'] ?? ''))) === 'held_limit') {
                    notify_payment_held($order_id, 'Gateway reported another payment for a closed held row; manual review required.');
                }
            }
        }
    }

    return false;
}

/**
 * Sum today's deposit rows for a user in Tehran time. The current payment is
 * excluded so callers can re-check a payment that is already claimed in the
 * same transaction.
 */
function deposit_daily_total(string $userId, string $excludePaymentId = ''): int
{
    global $pdo;

    $tehranNow = new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran'));
    [$dayStart, $dayEnd] = deposit_period_bounds('daily');
    $recent = $tehranNow->modify('-30 minutes')->format('Y/m/d H:i:s');
    $sql = "SELECT COALESCE(SUM(CAST(REPLACE(price, ',', '') AS UNSIGNED)), 0)
        FROM Payment_report
        WHERE id_user = ?
          AND time BETWEEN ? AND ?
          AND (
            purpose = 'topup'
            OR (
              (purpose IS NULL OR purpose = '')
              AND NOT EXISTS (SELECT 1 FROM invoice WHERE invoice.id_payment = Payment_report.id_order)
              AND NOT EXISTS (SELECT 1 FROM service_other WHERE service_other.id_payment = Payment_report.id_order)
            )
          )
          AND (Payment_Method IS NULL OR Payment_Method NOT IN ('add balance by admin', 'low balance by admin'))
          AND (refunded_at IS NULL OR refunded_at = '')
          AND (reconciled IS NULL OR reconciled NOT IN ('held_limit', 'refunded', 'orphan'))
          AND (
            payment_Status = 'paid'
            OR (payment_Status IN ('Unpaid', 'waiting') AND time >= ?)
          )";
    $params = [$userId, $dayStart, $dayEnd, $recent];
    if ($excludePaymentId !== '') {
        $sql .= " AND id_order <> ?";
        $params[] = $excludePaymentId;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int) $stmt->fetchColumn();
}

function deposit_limits_get(string $role): array
{
    $minRow = select("PaySetting", "ValuePay", "NamePay", "minbalance", "select");
    $maxRow = select("PaySetting", "ValuePay", "NamePay", "maxbalance", "select");
    $minRaw = is_array($minRow) ? ($minRow['ValuePay'] ?? null) : null;
    $maxRaw = is_array($maxRow) ? ($maxRow['ValuePay'] ?? null) : null;

    $min = resolve_group_limit($minRaw, $role, 20000);
    $max = resolve_group_limit($maxRaw, $role, 1000000);

    return [
        'min' => $min === null ? 20000 : (int) $min,
        'max' => $max === null ? 1000000 : (int) $max,
    ];
}

function deposit_method_limits_get(string $methodKey, string $role): array
{
    $methodKey = strtolower(trim($methodKey));

    $map = [
        'cart_to_offline' => ['minbalancecart', 'maxbalancecart'],
        'cart to cart' => ['minbalancecart', 'maxbalancecart'],
        'aqayepardakht' => ['minbalanceaqayepardakht', 'maxbalanceaqayepardakht'],
        'zarinpal' => ['minbalancezarinpal', 'maxbalancezarinpal'],
        'variza' => ['minbalancevariza', 'maxbalancevariza'],
        'plisio' => ['minbalanceplisio', 'maxbalanceplisio'],
        'nowpayment' => ['minbalancenowpayment', 'maxbalancenowpayment'],
        'iranpay1' => ['minbalanceiranpay1', 'maxbalanceiranpay1'],
        'currency rial 1' => ['minbalanceiranpay1', 'maxbalanceiranpay1'],
        'iranpay2' => ['minbalanceiranpay2', 'maxbalanceiranpay2'],
        'currency rial 2' => ['minbalanceiranpay2', 'maxbalanceiranpay2'],
        'iranpay3' => ['minbalanceiranpay', 'maxbalanceiranpay'],
        'currency rial 3' => ['minbalanceiranpay', 'maxbalanceiranpay'],
        'iranpay4' => ['minbalanceiranpay4', 'maxbalanceiranpay4'],
        'abangateway' => ['minbalanceiranpay4', 'maxbalanceiranpay4'],
        'digitaltron' => ['minbalancedigitaltron', 'maxbalancedigitaltron'],
        'arze digital offline' => ['minbalancedigitaltron', 'maxbalancedigitaltron'],
        'startelegrams' => ['minbalancestar', 'maxbalancestar'],
        'star telegram' => ['minbalancestar', 'maxbalancestar'],
    ];

    if (!isset($map[$methodKey])) {
        return ['min' => 0, 'max' => 0];
    }

    [$minKey, $maxKey] = $map[$methodKey];
    $minRow = select("PaySetting", "ValuePay", "NamePay", $minKey, "select");
    $maxRow = select("PaySetting", "ValuePay", "NamePay", $maxKey, "select");
    $minRaw = is_array($minRow) ? ($minRow['ValuePay'] ?? null) : null;
    $maxRaw = is_array($maxRow) ? ($maxRow['ValuePay'] ?? null) : null;
    if ($minKey === 'minbalancecart') {
        // Card-to-card minimum is per-role (f/n/n2/allusers) with scalar fallback.
        $min = resolve_group_limit($minRaw, $role, null);
    } else {
        $min = normalize_non_negative_amount($minRaw);
    }
    $max = normalize_non_negative_amount($maxRaw);

    // Return the raw per-gateway values. The global deposit min/max must not
    // leak into order-linked payments: a customer paying for an existing order
    // may legitimately owe less than the wallet top-up minimum.
    return [
        'min' => $min === null ? 0 : (int) $min,
        'max' => $max === null ? 0 : (int) $max,
    ];
}

/**
 * Resolve a language string from the active bot language, then the English
 * defaults, then the Persian defaults, and finally a literal fallback.
 *
 * English is tried before Persian for non-fa/en languages (and as a per-key
 * merge for any language), so ar/ru/zh users never receive a Persian-only
 * message just because the active language omitted a new key.
 */
function deposit_message_lookup(array $path, string $englishFallback = ''): string
{
    $readPath = static function ($root, array $segments): ?string {
        $value = $root;
        foreach ($segments as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return null;
            }
            $value = $value[$segment];
        }
        return is_string($value) && trim($value) !== '' ? $value : null;
    };

    global $textbotlang;
    $active = $readPath($textbotlang ?? null, $path);
    if ($active !== null) {
        return $active;
    }

    static $englishDefaults = null;
    static $persianDefaults = null;
    if ($englishDefaults === null) {
        $loaded = @include __DIR__ . '/lang/en.php';
        $englishDefaults = is_array($loaded) ? $loaded : [];
    }
    if ($persianDefaults === null) {
        $loaded = @include __DIR__ . '/lang/fa.php';
        $persianDefaults = is_array($loaded) ? $loaded : [];
    }

    return $readPath($englishDefaults, $path)
        ?? $readPath($persianDefaults, $path)
        ?? $englishFallback;
}

function deposit_message(string $key, array $args = [], string $englishFallback = ''): string
{
    $message = deposit_message_lookup(['users', 'Balance', 'depositErrors', $key], $englishFallback);
    if ($args === []) {
        return $message;
    }
    try {
        return sprintf($message, ...$args);
    } catch (Throwable $e) {
        return $message;
    }
}

function validate_topup_amount(string $userId, int $amount, string $methodKey = '', string $excludePaymentId = '', string $context = ''): array
{
    global $pdo;

    $amount = normalize_amount_input($amount);
    if ($amount === null) {
        return ['ok' => false, 'code' => 'invalid', 'message' => deposit_message('invalidAmount', [], 'Invalid amount.')];
    }

    $user = select("user", "agent, Balance", "id", $userId, "select");
    if (!is_array($user)) {
        return ['ok' => false, 'code' => 'user_not_found', 'message' => deposit_message('userNotFound', [], 'User not found.')];
    }
    $role = (string) ($user['agent'] ?? 'f');
    $balance = intval($user['Balance'] ?? 0);

    $limits = deposit_limits_get($role);
    if ($amount < $limits['min']) {
        $shortfall = strtolower(trim($context)) === 'shortfall';
        return [
            'ok' => false,
            'code' => 'min',
            'message' => $shortfall
                ? deposit_message('shortfallMin', [number_format($limits['min'])], 'The amount needed to cover this order is below the minimum deposit of %s; please top up your wallet first.')
                : deposit_message('min', [number_format($limits['min'])], 'Amount must be at least %s.'),
        ];
    }
    if ($limits['max'] > 0 && $amount > $limits['max']) {
        return [
            'ok' => false,
            'code' => 'max',
            'message' => deposit_message('max', [number_format($limits['max'])], 'Amount must not exceed %s.'),
        ];
    }

    if (trim($methodKey) !== '') {
        $methodLimits = deposit_method_limits_get($methodKey, $role);
        if ($amount < $methodLimits['min']) {
            return [
                'ok' => false,
                'code' => 'min',
                'message' => deposit_message('methodMin', [number_format($methodLimits['min'])], 'Amount must be at least %s for this gateway.'),
            ];
        }
        if ($methodLimits['max'] > 0 && $amount > $methodLimits['max']) {
            return [
                'ok' => false,
                'code' => 'max',
                'message' => deposit_message('methodMax', [number_format($methodLimits['max'])], 'Amount must not exceed %s for this gateway.'),
            ];
        }
    }

    $dailyRow = select("PaySetting", "ValuePay", "NamePay", "dailydepositlimit", "select");
    $dailyRaw = is_array($dailyRow) ? ($dailyRow['ValuePay'] ?? null) : null;
    $dailyLimit = resolve_group_limit($dailyRaw, $role, 0) ?? 0;
    if ($dailyLimit > 0) {
        $todaySum = deposit_daily_total($userId, $excludePaymentId);
        if ($todaySum + $amount > $dailyLimit) {
            return [
                'ok' => false,
                'code' => 'daily_limit',
                'message' => deposit_message('dailyLimit', [number_format(max(0, $dailyLimit - $todaySum))], 'Daily deposit limit exceeded; remaining today is %s.'),
            ];
        }
    }

    $walletRow = select("PaySetting", "ValuePay", "NamePay", "maxwalletbalance", "select");
    $walletRaw = is_array($walletRow) ? ($walletRow['ValuePay'] ?? null) : null;
    $walletLimit = resolve_group_limit($walletRaw, $role, 0) ?? 0;
    if ($walletLimit > 2147483647) {
        $walletLimit = 2147483647;
    }
    if ($walletLimit > 0 && $balance + $amount > $walletLimit) {
        return [
            'ok' => false,
            'code' => 'wallet_limit',
            'message' => deposit_message('walletLimit', [number_format($walletLimit)], 'Wallet balance limit exceeded; the maximum is %s.'),
        ];
    }

    if ($balance + $amount > 2147483647) {
        return ['ok' => false, 'code' => 'overflow', 'message' => deposit_message('overflow', [], 'Wallet balance limit exceeded.')];
    }

    return ['ok' => true, 'code' => 'ok', 'message' => ''];
}

function hold_payment_for_review(string $paymentId, string $reason): string
{
    global $pdo;

    try {
        $hold = $pdo->prepare("UPDATE Payment_report SET reconciled='held_limit'
            WHERE id_order = ?
              AND (reconciled IS NULL OR reconciled='' OR reconciled='held_limit')
              AND (refunded_at IS NULL OR refunded_at='')
              AND payment_Status NOT IN ('reject','rejected','expire')");
        $hold->execute([$paymentId]);
        clearSelectCache('Payment_report');
        $current = select("Payment_report", "reconciled", "id_order", $paymentId, "select", ['cache' => false]);
        if (is_array($current) && ($current['reconciled'] ?? '') === 'delivered') {
            return 'delivered';
        }
        notify_payment_held($paymentId, $reason);
        return 'held_limit';
    } catch (Throwable $e) {
        error_log('hold_payment_for_review failed: ' . $e->getMessage() . '; payment=' . $paymentId . ' reason=' . $reason);
        return 'error';
    }
}

/**
 * Credit a wallet top-up payment.
 * Duplicate defense: the caller owns the mirza_receipt_gate lock; this
 * function never acquires the lock and never records a duplicate override.
 * $allowDuplicateOverride=true is accepted only for a flagged row that
 * already carries receipt_duplicate_override_by/at from the guarded flow.
 */
function credit_topup(string $paymentId, bool $allowLimitOverride = false, bool $allowDuplicateOverride = false): array
{
    global $pdo;

    $payment = select("Payment_report", "*", "id_order", $paymentId, "select", ['cache' => false]);
    if (!is_array($payment)) {
        return ['ok' => false, 'code' => 'not_found', 'message' => 'Payment not found.'];
    }

    $status = strtolower(trim((string) ($payment['payment_Status'] ?? '')));
    if (in_array($status, ['reject', 'rejected', 'expire'], true) || trim((string) ($payment['refunded_at'] ?? '')) !== '') {
        return ['ok' => false, 'code' => 'already_closed', 'message' => 'Payment is already closed.'];
    }

    $reconciled = strtolower(trim((string) ($payment['reconciled'] ?? '')));
    if ($status === 'paid' && $reconciled === 'delivered') {
        return ['ok' => false, 'code' => 'already', 'message' => 'Payment has already been credited.'];
    }

    $purpose = strtolower(trim((string) ($payment['purpose'] ?? '')));
    if ($purpose === '') {
        $linked = paymentOrder($paymentId);
        $purpose = (is_array($linked['invoice']) || is_array($linked['service'])) ? 'order' : 'topup';
    } elseif (!in_array($purpose, ['topup', 'order'], true)) {
        return ['ok' => false, 'code' => 'invalid', 'message' => 'Invalid payment purpose.'];
    }
    if ($purpose !== 'topup') {
        return ['ok' => false, 'code' => 'not_topup', 'message' => 'Payment belongs to an order, not a wallet top-up.'];
    }

    $userId = (string) ($payment['id_user'] ?? '');
    $amount = normalize_amount_input($payment['price'] ?? null);
    if ($amount === null) {
        return ['ok' => false, 'code' => 'invalid', 'message' => 'Invalid payment amount.'];
    }

    try {
        $receiptGate = receipt_paid_gate($paymentId, $allowDuplicateOverride, '');
        if (!($receiptGate['allowed'] ?? false)) {
            return ['ok' => false, 'code' => 'duplicate', 'message' => 'Possible duplicate receipt requires explicit admin override.'];
        }
        if (($receiptGate['flagged'] ?? false) || receipt_row_is_flagged($payment)) {
            if (!$allowDuplicateOverride) {
                return ['ok' => false, 'code' => 'duplicate', 'message' => 'Possible duplicate receipt requires explicit admin override.'];
            }
            $freshReceipt = select("Payment_report", "receipt_duplicate_override_by,receipt_duplicate_override_at", "id_order", $paymentId, "select", ['cache' => false]);
            $overrideBy = is_array($freshReceipt) ? trim((string) ($freshReceipt['receipt_duplicate_override_by'] ?? '')) : '';
            $overrideAt = is_array($freshReceipt) ? trim((string) ($freshReceipt['receipt_duplicate_override_at'] ?? '')) : '';
            if ($overrideBy === '' || $overrideAt === '') {
                return ['ok' => false, 'code' => 'duplicate', 'message' => 'Possible duplicate receipt requires explicit admin override.'];
            }
        }
    } catch (Throwable $e) {
        error_log('credit_topup duplicate gate failed: ' . $e->getMessage() . '; payment=' . $paymentId);
        if (receipt_row_is_flagged($payment)) {
            return ['ok' => false, 'code' => 'duplicate', 'message' => 'Possible duplicate receipt requires explicit admin override.'];
        }
    }

    if (!$allowLimitOverride) {
        $validation = validate_topup_amount($userId, $amount, '', $paymentId);
        if (!($validation['ok'] ?? false)) {
            $holdState = hold_payment_for_review($paymentId, (string) ($validation['message'] ?? ($validation['code'] ?? 'limit')));
            if ($holdState === 'delivered') {
                return ['ok' => false, 'code' => 'already', 'message' => 'Payment has already been credited.'];
            }
            return $validation;
        }
    }

    $ownTx = !$pdo->inTransaction();
    $savepoint = null;
    if ($ownTx) {
        $pdo->beginTransaction();
    } else {
        $savepoint = 'credit_topup_' . bin2hex(random_bytes(4));
        $pdo->exec('SAVEPOINT ' . $savepoint);
    }

    $rolledBack = false;
    $rollback = static function () use (&$rolledBack, $pdo, $ownTx, $savepoint): void {
        if ($rolledBack) {
            return;
        }
        $rolledBack = true;
        if ($ownTx) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return;
        }
        if ($savepoint !== null) {
            try {
                $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            } catch (Throwable $e) {
                error_log('credit_topup savepoint rollback failed: ' . $e->getMessage());
            }
        }
    };

    try {
        $claim = $pdo->prepare("UPDATE Payment_report SET reconciled='delivered', payment_Status='paid'
            WHERE id_order = ?
              AND (reconciled IS NULL OR reconciled='' OR (? = 1 AND reconciled='held_limit'))
              AND (refunded_at IS NULL OR refunded_at='')
              AND payment_Status NOT IN ('reject','rejected','expire')");
        $claim->execute([$paymentId, $allowLimitOverride ? 1 : 0]);
        if ($claim->rowCount() !== 1) {
            $rollback();
            return ['ok' => false, 'code' => 'already', 'message' => 'Payment has already been processed.'];
        }
        clearSelectCache('Payment_report');

        $lock = $pdo->prepare("SELECT Balance, agent FROM user WHERE id = ? FOR UPDATE");
        $lock->execute([$userId]);
        $lockedUser = $lock->fetch(PDO::FETCH_ASSOC);
        if (!is_array($lockedUser)) {
            $rollback();
            return ['ok' => false, 'code' => 'user_not_found', 'message' => 'User not found.'];
        }

        $before = intval($lockedUser['Balance'] ?? 0);
        $role = (string) ($lockedUser['agent'] ?? 'f');
        $after = $before + $amount;

        if ($after > 2147483647) {
            $rollback();
            $holdState = hold_payment_for_review($paymentId, 'Balance overflow: credit would exceed the 32-bit wallet limit.');
            if ($holdState === 'delivered') {
                return ['ok' => false, 'code' => 'already', 'message' => 'Payment has already been credited.'];
            }
            return ['ok' => false, 'code' => 'overflow', 'message' => 'Wallet balance limit exceeded.'];
        }

        if (!$allowLimitOverride) {
            // Re-check the daily total after locking the user. The pre-claim
            // validation runs before this lock, so two concurrent credits could
            // both pass it; the user lock serializes this second check.
            $dailyRow = select("PaySetting", "ValuePay", "NamePay", "dailydepositlimit", "select");
            $dailyRaw = is_array($dailyRow) ? ($dailyRow['ValuePay'] ?? null) : null;
            $dailyLimit = resolve_group_limit($dailyRaw, $role, 0) ?? 0;
            if ($dailyLimit > 0) {
                $todaySum = deposit_daily_total($userId, $paymentId);
                if ($todaySum + $amount > $dailyLimit) {
                    $rollback();
                    $holdState = hold_payment_for_review($paymentId, 'Daily deposit limit exceeded after serializing credits.');
                    if ($holdState === 'delivered') {
                        return ['ok' => false, 'code' => 'already', 'message' => 'Payment has already been credited.'];
                    }
                    return [
                        'ok' => false,
                        'code' => 'daily_limit',
                        'message' => deposit_message('dailyLimit', [number_format(max(0, $dailyLimit - $todaySum))], 'Daily deposit limit exceeded; remaining today is %s.'),
                    ];
                }
            }

            $walletRow = select("PaySetting", "ValuePay", "NamePay", "maxwalletbalance", "select");
            $walletRaw = is_array($walletRow) ? ($walletRow['ValuePay'] ?? null) : null;
            $walletLimit = resolve_group_limit($walletRaw, $role, 0) ?? 0;
            if ($walletLimit > 2147483647) {
                $walletLimit = 2147483647;
            }
            if ($walletLimit > 0 && $after > $walletLimit) {
                $rollback();
                $holdState = hold_payment_for_review($paymentId, 'Wallet balance limit exceeded.');
                if ($holdState === 'delivered') {
                    return ['ok' => false, 'code' => 'already', 'message' => 'Payment has already been credited.'];
                }
                return [
                    'ok' => false,
                    'code' => 'wallet_limit',
                    'message' => sprintf('Wallet balance limit exceeded; the maximum is %s.', number_format($walletLimit)),
                ];
            }
        }

        addBalance($userId, $amount);
        $after = $before + $amount;
        // Persist the audit trail in BalanceLog inside the same transaction as
        // the credit so a committed deposit always has a matching audit row.
        log_balance_change($userId, $amount, $before, $after, 'deposit', '', '0', $paymentId);

        if ($ownTx) {
            $pdo->commit();
        } elseif ($savepoint !== null) {
            $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
        }

        return ['ok' => true, 'code' => 'ok', 'message' => ''];
    } catch (Throwable $e) {
        $rollback();
        error_log('credit_topup ' . $paymentId . ': ' . $e->getMessage());
        return ['ok' => false, 'code' => 'error', 'message' => 'Could not credit the wallet.'];
    }
}

function log_balance_change(string $userId, int $amount, int $before, int $after, string $source, string $reason = '', string $actorId = '0', string $refId = ''): void
{
    global $pdo;
    if (function_exists('mb_substr')) {
        $reason = mb_substr($reason, 0, 255);
    } else {
        $reason = substr($reason, 0, 255);
    }
    $stmt = $pdo->prepare("INSERT INTO BalanceLog (id_user, actor_id, amount, balance_before, balance_after, source, reason, ref_id, created_at) VALUES (?,?,?,?,?,?,?,?,?)");
    $stmt->execute([
        $userId,
        $actorId,
        $amount,
        $before,
        $after,
        $source,
        $reason === '' ? null : $reason,
        $refId === '' ? null : $refId,
        (new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran')))->format('Y-m-d H:i:s'),
    ]);
}

function create_payment_report(string $userId, int $amount, string $method, string $step, string $purpose, array $user = []): array
{
    global $pdo;

    $amount = normalize_amount_input($amount);
    if ($amount === null || $amount <= 0) {
        return ['ok' => false, 'code' => 'invalid', 'message' => deposit_message('invalidAmount', [], 'Invalid amount.')];
    }

    $userId = trim($userId);
    if ($userId === '') {
        return ['ok' => false, 'code' => 'invalid_user', 'message' => deposit_message('userNotFound', [], 'User not found.')];
    }
    if ($user === []) {
        $userRow = select("user", "*", "id", $userId, "select");
        $user = is_array($userRow) ? $userRow : [];
    }
    if (!isset($user['id']) || (string) $user['id'] === '') {
        $user['id'] = $userId;
    }

    $step = trim($step);
    $purpose = strtolower(trim($purpose));
    if ($purpose === '') {
        $purpose = in_array($step, ['get_step_payment_buy', 'get_step_payment_service'], true) ? 'order' : 'topup';
    }
    if (!in_array($purpose, ['topup', 'order'], true)) {
        return ['ok' => false, 'code' => 'invalid_purpose', 'message' => deposit_message('invalidPurpose', [], 'Invalid payment purpose.')];
    }

    $orderId = '';
    if ($purpose === 'order') {
        if ($step === 'get_step_payment_buy') {
            $orderId = trim((string) ($user['Processing_value_one'] ?? ''));
            if ($orderId === '') {
                return ['ok' => false, 'code' => 'order_not_found', 'message' => deposit_message('orderNotFound', [], 'Order not found.')];
            }
            $stmt = $pdo->prepare("SELECT id_invoice, id_user, payable_amount, Status FROM invoice WHERE id_invoice = ? AND id_user = ? LIMIT 1");
            $stmt->execute([$orderId, $userId]);
            $order = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($order)) {
                return ['ok' => false, 'code' => 'order_not_found', 'message' => deposit_message('orderNotFound', [], 'Order not found.')];
            }
            if (strcasecmp(trim((string) ($order['Status'] ?? '')), 'active') === 0) {
                return ['ok' => false, 'code' => 'already_delivered', 'message' => deposit_message('alreadyDelivered', [], 'Order has already been delivered.')];
            }
            if (intval($order['payable_amount'] ?? 0) !== $amount) {
                return ['ok' => false, 'code' => 'amount_mismatch', 'message' => deposit_message('orderAmountMismatch', [], 'Payment amount does not match the order.')];
            }
        } elseif ($step === 'get_step_payment_service') {
            $orderId = trim((string) ($user['Processing_value_one'] ?? ''));
            if ($orderId === '') {
                return ['ok' => false, 'code' => 'order_not_found', 'message' => deposit_message('orderNotFound', [], 'Order not found.')];
            }
            $stmt = $pdo->prepare("SELECT id, id_user, payable_amount, status FROM service_other WHERE id = ? AND id_user = ? LIMIT 1");
            $stmt->execute([$orderId, $userId]);
            $order = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($order)) {
                return ['ok' => false, 'code' => 'order_not_found', 'message' => deposit_message('orderNotFound', [], 'Order not found.')];
            }
            if (strcasecmp(trim((string) ($order['status'] ?? '')), 'paid') === 0) {
                return ['ok' => false, 'code' => 'already_delivered', 'message' => deposit_message('alreadyDelivered', [], 'Order has already been delivered.')];
            }
            if (intval($order['payable_amount'] ?? 0) !== $amount) {
                return ['ok' => false, 'code' => 'amount_mismatch', 'message' => deposit_message('orderAmountMismatch', [], 'Payment amount does not match the order.')];
            }
        } else {
            return ['ok' => false, 'code' => 'invalid_step', 'message' => deposit_message('invalidStep', [], 'Invalid order payment step.')];
        }
    } else {
        $validation = validate_topup_amount($userId, $amount);
        if (!($validation['ok'] ?? false)) {
            return $validation;
        }
    }

    $idOrder = bin2hex(random_bytes(16));
    $paymentTime = (new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran')))->format('Y/m/d H:i:s');

    if ($purpose === 'order') {
        $useTx = false;
        try {
            if (!$pdo->inTransaction()) {
                $pdo->beginTransaction();
                $useTx = true;
            }

            if ($step === 'get_step_payment_buy') {
                $stmt = $pdo->prepare("SELECT id_invoice, id_user, payable_amount, Status, id_payment FROM invoice WHERE id_invoice = ? AND id_user = ? LIMIT 1 FOR UPDATE");
                $stmt->execute([$orderId, $userId]);
                $order = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!is_array($order)) {
                    if ($useTx && $pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    return ['ok' => false, 'code' => 'order_not_found', 'message' => deposit_message('orderNotFound', [], 'Order not found.')];
                }
                if (strcasecmp(trim((string) ($order['Status'] ?? '')), 'active') === 0) {
                    if ($useTx && $pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    return ['ok' => false, 'code' => 'already_delivered', 'message' => deposit_message('alreadyDelivered', [], 'Order has already been delivered.')];
                }
                if (intval($order['payable_amount'] ?? 0) !== $amount) {
                    if ($useTx && $pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    return ['ok' => false, 'code' => 'amount_mismatch', 'message' => deposit_message('orderAmountMismatch', [], 'Payment amount does not match the order.')];
                }
            } else {
                $stmt = $pdo->prepare("SELECT id, id_user, payable_amount, status, id_payment FROM service_other WHERE id = ? AND id_user = ? LIMIT 1 FOR UPDATE");
                $stmt->execute([$orderId, $userId]);
                $order = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!is_array($order)) {
                    if ($useTx && $pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    return ['ok' => false, 'code' => 'order_not_found', 'message' => deposit_message('orderNotFound', [], 'Order not found.')];
                }
                if (strcasecmp(trim((string) ($order['status'] ?? '')), 'paid') === 0) {
                    if ($useTx && $pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    return ['ok' => false, 'code' => 'already_delivered', 'message' => deposit_message('alreadyDelivered', [], 'Order has already been delivered.')];
                }
                if (intval($order['payable_amount'] ?? 0) !== $amount) {
                    if ($useTx && $pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    return ['ok' => false, 'code' => 'amount_mismatch', 'message' => deposit_message('orderAmountMismatch', [], 'Payment amount does not match the order.')];
                }
            }

            $stmt = $pdo->prepare("INSERT INTO Payment_report (id_user,id_order,time,price,payment_Status,Payment_Method,purpose) VALUES (?,?,?,?,?,?,?)");
            $stmt->execute([$userId, $idOrder, $paymentTime, $amount, 'Unpaid', $method, $purpose]);
            clearSelectCache('Payment_report');

            $user['step'] = $step;
            $user['Processing_value_one'] = $orderId;
            try {
                $linked = linkPaymentToOrder($idOrder, $user);
            } catch (Throwable $e) {
                error_log('create_payment_report link ' . $idOrder . ': ' . $e->getMessage());
                $linked = false;
            }
            if (!$linked) {
                if ($useTx && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                return ['ok' => false, 'code' => 'link_failed', 'message' => deposit_message('linkFailed', [], 'Could not link the payment to the order.')];
            }

            if ($useTx && $pdo->inTransaction()) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($useTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('create_payment_report ' . $userId . ': ' . $e->getMessage());
            return ['ok' => false, 'code' => 'error', 'message' => deposit_message('paymentCreateFailed', [], 'Could not create the payment.')];
        }

        return ['ok' => true, 'code' => 'ok', 'id_order' => $idOrder, 'message' => ''];
    }

    $stmt = $pdo->prepare("INSERT INTO Payment_report (id_user,id_order,time,price,payment_Status,Payment_Method,purpose) VALUES (?,?,?,?,?,?,?)");
    try {
        $stmt->execute([$userId, $idOrder, $paymentTime, $amount, 'Unpaid', $method, $purpose]);
    } catch (Throwable $e) {
        error_log('create_payment_report ' . $userId . ': ' . $e->getMessage());
        return ['ok' => false, 'code' => 'error', 'message' => deposit_message('paymentCreateFailed', [], 'Could not create the payment.')];
    }
    clearSelectCache('Payment_report');

    return ['ok' => true, 'code' => 'ok', 'id_order' => $idOrder, 'message' => ''];
}

function get_payment_gateways_config(): array
{
    return [
        'cart_to_offline' => [
            'status_key' => 'Cartstatus',
            'on_value' => 'oncard',
            'off_value' => 'offcard',
            'min_key' => 'minbalancecart',
            'max_key' => 'maxbalancecart',
            'label' => 'Card to card',
        ],
        'aqayepardakht' => [
            'status_key' => 'statusaqayepardakht',
            'on_value' => 'onaqayepardakht',
            'off_value' => 'offaqayepardakht',
            'min_key' => 'minbalanceaqayepardakht',
            'max_key' => 'maxbalanceaqayepardakht',
            'label' => 'Aqayepardakht',
        ],
        'zarinpal' => [
            'status_key' => 'zarinpalstatus',
            'on_value' => 'onzarinpal',
            'off_value' => 'offzarinpal',
            'min_key' => 'minbalancezarinpal',
            'max_key' => 'maxbalancezarinpal',
            'label' => 'Zarinpal',
        ],
        'variza' => [
            'status_key' => 'variza_status',
            'on_value' => 'onvariza',
            'off_value' => 'offvariza',
            'min_key' => 'minbalancevariza',
            'max_key' => 'maxbalancevariza',
            'label' => 'Variza',
        ],
        'plisio' => [
            'status_key' => 'nowpaymentstatus',
            'on_value' => 'onnowpayment',
            'off_value' => 'offnowpayment',
            'min_key' => 'minbalanceplisio',
            'max_key' => 'maxbalanceplisio',
            'label' => 'Plisio',
        ],
        'nowpayment' => [
            'status_key' => 'statusnowpayment',
            'on_value' => '1',
            'off_value' => '0',
            'min_key' => 'minbalancenowpayment',
            'max_key' => 'maxbalancenowpayment',
            'label' => 'NOWPayments',
        ],
        'iranpay1' => [
            'status_key' => 'statusSwapWallet',
            'on_value' => 'onSwapinoBot',
            'off_value' => 'offSwapinoBot',
            'min_key' => 'minbalanceiranpay1',
            'max_key' => 'maxbalanceiranpay1',
            'label' => 'IranPay 1',
        ],
        'iranpay2' => [
            'status_key' => 'statustarnado',
            'on_value' => 'onternado',
            'off_value' => 'offternado',
            'min_key' => 'minbalanceiranpay2',
            'max_key' => 'maxbalanceiranpay2',
            'label' => 'IranPay 2',
        ],
        'iranpay3' => [
            'status_key' => 'statusiranpay3',
            'on_value' => 'oniranpay3',
            'off_value' => 'offiranpay3',
            'min_key' => 'minbalanceiranpay',
            'max_key' => 'maxbalanceiranpay',
            'label' => 'IranPay 3',
        ],
        'iranpay4' => [
            'status_key' => 'statusiranpay4',
            'on_value' => 'oniranpay4',
            'off_value' => 'offiranpay4',
            'min_key' => 'minbalanceiranpay4',
            'max_key' => 'maxbalanceiranpay4',
            'label' => 'IranPay 4',
        ],
        'digitaltron' => [
            'status_key' => 'digistatus',
            'on_value' => 'ondigi',
            'off_value' => 'offdigi',
            'min_key' => 'minbalancedigitaltron',
            'max_key' => 'maxbalancedigitaltron',
            'label' => 'DigitalTron',
        ],
        'startelegrams' => [
            'status_key' => 'statusstar',
            'on_value' => '1',
            'off_value' => '0',
            'min_key' => 'minbalancestar',
            'max_key' => 'maxbalancestar',
            'label' => 'Star Telegram',
        ],
    ];
}

function payment_method_enabled(string $callback): bool
{
    $gateways = get_payment_gateways_config();
    if (!isset($gateways[$callback])) {
        return false;
    }
    $gateway = $gateways[$callback];
    $row = select("PaySetting", "ValuePay", "NamePay", $gateway['status_key'], "select");
    if (!is_array($row)) {
        return false;
    }
    $value = trim((string) ($row['ValuePay'] ?? ''));
    if ($value === '') {
        return false;
    }
    return $value === (string) $gateway['on_value'];
}

function notify_payment_held(string $paymentId, string $reason): void
{
    try {
        $payment = select("Payment_report", "*", "id_order", $paymentId, "select");
        $userId = is_array($payment) ? (string) ($payment['id_user'] ?? '') : '';
        $normalizedAmount = is_array($payment) ? normalize_non_negative_amount($payment['price'] ?? null) : null;
        $amount = $normalizedAmount ?? 0;

        $text = "⚠️ <b>Payment held for review</b>\n"
            . 'Payment: <code>' . htmlspecialchars($paymentId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code>\n"
            . 'User: <code>' . htmlspecialchars($userId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code>\n"
            . 'Amount: ' . number_format($amount) . "\n"
            . 'Reason: ' . htmlspecialchars($reason, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $status = strtolower(trim((string) (is_array($payment) ? ($payment['payment_Status'] ?? '') : '')));
        $reconciled = strtolower(trim((string) (is_array($payment) ? ($payment['reconciled'] ?? '') : '')));
        $method = strtolower(trim((string) (is_array($payment) ? ($payment['Payment_Method'] ?? '') : '')));
        $recoverable = is_array($payment)
            && !in_array($method, ['add balance by admin', 'low balance by admin'], true)
            && trim((string) ($payment['refunded_at'] ?? '')) === ''
            && !in_array($status, ['reject', 'rejected', 'expire'], true)
            && !in_array($reconciled, ['delivered', 'manual', 'refunded', 'orphan'], true);

        $purpose = strtolower(trim((string) (is_array($payment) ? ($payment['purpose'] ?? '') : '')));
        if (!in_array($purpose, ['topup', 'order'], true)) {
            $linkedOrder = is_array($payment) ? paymentOrder($paymentId) : ['invoice' => false, 'service' => false];
            $purpose = (is_array($linkedOrder['invoice']) || is_array($linkedOrder['service'])) ? 'order' : 'topup';
        }

        $keyboardRows = [];
        $administratorRows = [];
        if ($recoverable && $purpose === 'topup') {
            $administratorRows[] = [[
                'text' => deposit_message_lookup(['Admin', 'depositSettings', 'overrideDeposit'], 'Override deposit limit'),
                'callback_data' => 'override_deposit_' . $paymentId,
            ]];
        }
        $refundableOrder = is_array($payment)
            && $purpose === 'order'
            && $reconciled === 'held_limit'
            && $status === 'paid'
            && trim((string) ($payment['refunded_at'] ?? '')) === '';
        if ($refundableOrder) {
            $administratorRows[] = [[
                'text' => deposit_message_lookup(['Admin', 'depositSettings', 'refundHeldOrder'], 'Refund held order to wallet'),
                'callback_data' => 'refund_held_order_' . $paymentId,
            ]];
        }
        if ($userId !== '') {
            $keyboardRows[] = [[
                'text' => deposit_message_lookup(['Admin', 'manageUser', 'manageUserBtn'], 'Manage user'),
                'callback_data' => 'manageuser_' . $userId,
            ]];
        }
        $administratorRows = array_merge($administratorRows, $keyboardRows);
        $keyboard = $administratorRows === [] ? null : json_encode(['inline_keyboard' => $administratorRows], JSON_UNESCAPED_UNICODE);
        $sellerKeyboard = $keyboardRows === [] ? null : json_encode(['inline_keyboard' => $keyboardRows], JSON_UNESCAPED_UNICODE);

        $adminIds = select("admin", "id_admin", null, null, "FETCH_COLUMN");
        if (!is_array($adminIds) || $adminIds === []) {
            error_log('notify_payment_held: no admin ids; payment=' . $paymentId . ' user=' . $userId . ' reason=' . $reason);
            return;
        }

        $sent = 0;
        foreach ($adminIds as $adminId) {
            $adminRow = select("admin", "rule", "id_admin", $adminId, "select");
            $adminRole = is_array($adminRow) ? (string) ($adminRow['rule'] ?? '') : '';
            if ($adminRole === 'support') {
                continue;
            }
            // Administrator-only money actions (limit override, held-order
            // refund) must not be shown to Seller/support recipients.
            $recipientKeyboard = $adminRole === 'administrator' ? $keyboard : $sellerKeyboard;
            try {
                if (function_exists('sendmessage')) {
                    sendmessage($adminId, $text, $recipientKeyboard, 'HTML');
                    $sent++;
                }
            } catch (Throwable $e) {
                error_log('notify_payment_held send failed for ' . $adminId . ': ' . $e->getMessage());
            }
        }
        if ($sent === 0) {
            error_log('notify_payment_held: no administrator recipients; payment=' . $paymentId . ' user=' . $userId . ' amount=' . $amount . ' reason=' . $reason);
        }
    } catch (Throwable $e) {
        error_log('notify_payment_held failed: ' . $e->getMessage() . '; payment=' . $paymentId . ' reason=' . $reason);
    }
}

function DirectPayment($order_id, $image = 'images.jpg', bool $duplicateOverrideAuthorized = false)
{
    global $pdo, $ManagePanel, $textbotlang, $keyboardextendfnished, $keyboard, $Confirm_pay, $from_id, $message_id;
    $buyreport = select("topicid", "idreport", "report", "buyreport", "select")['idreport'];
    $admin_ids = select("admin", "id_admin", null, null, "FETCH_COLUMN");
    $otherservice = select("topicid", "idreport", "report", "otherservice", "select")['idreport'];
    $otherreport = select("topicid", "idreport", "report", "otherreport", "select")['idreport'];
    $errorreport = select("topicid", "idreport", "report", "errorreport", "select")['idreport'];
    $porsantreport = select("topicid", "idreport", "report", "porsantreport", "select")['idreport'];
    $setting = select("setting", "*");
    $Payment_report = select("Payment_report", "*", "id_order", $order_id, "select");
    if (!is_array($Payment_report)) {
        mirzaReportCriticalError('payment', 'order=' . $order_id . ' not found in DirectPayment; nothing delivered');
        return ['ok' => false, 'code' => 'not_found', 'message' => 'Payment not found.'];
    }
    $format_price_cart = number_format($Payment_report['price']);
    $Balance_id = select("user", "*", "id", $Payment_report['id_user'], "select");
    if (!is_array($Balance_id)) {
        mirzaReportCriticalError('payment', 'order=' . $order_id . ' user=' . ($Payment_report['id_user'] ?? '') . ' not found in DirectPayment; nothing delivered');
        return ['ok' => false, 'code' => 'user_not_found', 'message' => 'User not found.'];
    }
    if (trim((string) ($Payment_report['refunded_at'] ?? '')) !== '') {
        return ['ok' => false, 'code' => 'already', 'message' => 'Payment was already refunded.'];
    }
    $linkedOrder = paymentOrder($Payment_report['id_order']);
    $get_invoice = $linkedOrder['invoice'];
    $service_order = $linkedOrder['service'];

    $invoiceStatus = is_array($get_invoice) ? strtolower(trim((string) ($get_invoice['Status'] ?? ''))) : '';
    $serviceStatus = is_array($service_order) ? strtolower(trim((string) ($service_order['status'] ?? ''))) : '';
    $linkedStatuses = [];
    if ($invoiceStatus !== '') {
        $linkedStatuses[] = $invoiceStatus;
    }
    if ($serviceStatus !== '') {
        $linkedStatuses[] = $serviceStatus;
    }
    $terminalStatuses = ['removebyadmin', 'removebyuser', 'disablebyadmin', 'disabled', 'failed', 'removetime'];
    foreach ($linkedStatuses as $linkedStatus) {
        if (in_array($linkedStatus, $terminalStatuses, true)) {
            mirzaReportCriticalError('payment', 'order=' . $order_id . ' linked order status=' . $linkedStatus . ' is terminal; delivery refused');
            return ['ok' => false, 'code' => 'order_closed', 'message' => 'The linked order is closed and cannot be delivered.'];
        }
    }

    if (($get_invoice && $invoiceStatus === 'active') || (!$get_invoice && $serviceStatus === 'paid')) {
        addBalance($Balance_id['id'], intval($Payment_report['price']));
        mirzaMarkPaymentRefunded($order_id);
        sendmessage($Balance_id['id'], sprintf($textbotlang['users']['Balance']['addedNotice5'], number_format(intval($Payment_report['price']))), $keyboard, 'HTML');
        return ['ok' => false, 'code' => 'already', 'message' => 'Payment was already delivered; amount refunded.'];
    }

    $purpose = strtolower(trim((string) ($Payment_report['purpose'] ?? '')));
    if (!in_array($purpose, ['topup', 'order'], true)) {
        $purpose = (is_array($get_invoice) || is_array($service_order)) ? 'order' : 'topup';
    }
    if ($purpose === 'order') {
        $expectedAmount = null;
        if (is_array($get_invoice)) {
            $expectedAmount = intval($get_invoice['payable_amount'] ?? 0);
        } elseif (is_array($service_order)) {
            $expectedAmount = intval($service_order['payable_amount'] ?? 0);
        }
        if ($expectedAmount === null || $expectedAmount <= 0 || intval($Payment_report['price']) !== $expectedAmount) {
            $reason = $expectedAmount === null ? 'linked order not found' : 'amount mismatch';
            $holdState = hold_payment_for_review($order_id, $reason);
            if ($holdState === 'delivered') {
                return ['ok' => false, 'code' => 'already', 'message' => 'Payment has already been delivered.'];
            }
            return ['ok' => false, 'code' => 'amount_mismatch', 'message' => 'Payment amount does not match the linked order.'];
        }
    }

    $orderType = "topup";
    $orderPrice = 0;
    if ($get_invoice) {
        $orderType = "buy";
        $orderPrice = intval($get_invoice['price_product']);
    } elseif ($service_order && in_array($service_order['type'], ['extend_user', 'extra_user', 'extra_time_user'], true)) {
        $orderType = $service_order['type'];
        $orderPrice = intval($service_order['price']);
        $serviceParams = json_decode($service_order['value'] ?? '', true) ?: [];
        $nameloc = select("invoice", "*", "username", $service_order['username'], "select");
    } elseif (is_array($service_order)) {
        $holdState = hold_payment_for_review($order_id, 'unsupported_type');
        if ($holdState === 'delivered') {
            return ['ok' => false, 'code' => 'already', 'message' => 'Payment has already been delivered.'];
        }
        return ['ok' => false, 'code' => 'unsupported_type', 'message' => 'The linked service type is not supported for delivery.'];
    }
    if (in_array($orderType, ['extend_user', 'extra_user', 'extra_time_user'], true)) {
        $claimService = $pdo->prepare("UPDATE service_other SET status = 'paid' WHERE id = ? AND status = 'unpaid'");
        $claimService->execute([$service_order['id']]);
        clearSelectCache('service_other');
        if ($claimService->rowCount() !== 1) {
            return ['ok' => false, 'code' => 'already', 'message' => 'The order was already processed.'];
        }
        $revertServiceClaim = static function () use ($pdo, $service_order): void {
            // The claim is written before the panel call so concurrent webhooks
            // cannot deliver twice. If the panel call throws, release the claim
            // so reconciliation can still recover or refund the order.
            $pdo->prepare("UPDATE service_other SET status = 'unpaid' WHERE id = ? AND status = 'paid'")->execute([$service_order['id']]);
            clearSelectCache('service_other');
        };
    }
    if ($orderType != "topup") {
        try {
            $paidAmount = intval($Payment_report['price']);
            $walletPortion = max(0, $orderPrice - $paidAmount);
            addBalance($Balance_id['id'], $paidAmount - $orderPrice);
            if ($walletPortion > 0 && !deductBalance($Balance_id, $walletPortion)) {
                addBalance($Balance_id['id'], min($paidAmount, $orderPrice));
                mirzaMarkPaymentRefunded($order_id);
                if ($orderType != "buy") {
                    update("service_other", "status", "failed", "id", $service_order['id']);
                }
                sendmessage($Balance_id['id'], $textbotlang['users']['Balance']['notEnoughBalance'], null, 'HTML');
                sendmessage($Balance_id['id'], sprintf($textbotlang['users']['Balance']['addedNotice5'], number_format(min($paidAmount, $orderPrice))), $keyboard, 'HTML');
                return ['ok' => false, 'code' => 'insufficient_balance', 'message' => 'Not enough wallet balance for the remaining order amount.'];
            }
        } catch (Throwable $e) {
            // The service claim was taken before the wallet settlement; release
            // it so the row is never left paid but undelivered.
            if (isset($revertServiceClaim)) {
                $revertServiceClaim();
            }
            throw $e;
        }
    }
    try {
        $stmtReset = $pdo->prepare("UPDATE user SET Processing_value = '0', Processing_value_one = '0', Processing_value_tow = '0', Processing_value_four = '0' WHERE id = ?");
        $stmtReset->execute([$Balance_id['id']]);
        clearSelectCache('user');
    } catch (Throwable $e) {
        if (isset($revertServiceClaim)) {
            $revertServiceClaim();
        }
        throw $e;
    }
    // The reset above clears the shared receipt slots, which would strand the
    // receipt of another still-pending card payment of this user. Re-arm the
    // newest pending one (unpaid payment whose order is still unpaid, never a
    // paid or settled order) or clear the receipt step when none remains.
    // Only the receipt/idle steps are touched so an unrelated bot flow is
    // never hijacked.
    $receiptStep = (string) ($Balance_id['step'] ?? '');
    if (in_array($receiptStep, ['', 'home', 'cart_to_cart_user'], true)) {
        try {
            $stmtPendingCard = $pdo->prepare("SELECT p.id_order
                FROM Payment_report p
                WHERE p.id_user = ?
                  AND p.id_order <> ?
                  AND p.Payment_Method IN ('cart to cart', 'arze digital offline')
                  AND (p.bottype IS NULL OR p.bottype = '')
                  AND LOWER(COALESCE(p.payment_Status, '')) = 'unpaid'
                  AND (p.refunded_at IS NULL OR p.refunded_at = '')
                  AND (
                      EXISTS (SELECT 1 FROM invoice i WHERE i.id_payment = p.id_order AND LOWER(COALESCE(i.Status, '')) = 'unpaid')
                      OR EXISTS (SELECT 1 FROM service_other s WHERE s.id_payment = p.id_order AND LOWER(COALESCE(s.status, '')) = 'unpaid')
                      OR (
                          LOWER(COALESCE(p.purpose, '')) = 'topup'
                          AND NOT EXISTS (SELECT 1 FROM invoice i2 WHERE i2.id_payment = p.id_order)
                          AND NOT EXISTS (SELECT 1 FROM service_other s2 WHERE s2.id_payment = p.id_order)
                      )
                  )
                ORDER BY p.id DESC
                LIMIT 1");
            $stmtPendingCard->execute([$Balance_id['id'], (string) $order_id]);
            $pendingCardOrder = $stmtPendingCard->fetchColumn();
            if ($pendingCardOrder !== false && (string) $pendingCardOrder !== '') {
                step('cart_to_cart_user', $Balance_id['id']);
                update("user", "Processing_value", $pendingCardOrder, "id", $Balance_id['id']);
            } elseif ($receiptStep === 'cart_to_cart_user') {
                step('home', $Balance_id['id']);
            }
        } catch (Throwable $e) {
            error_log('pending card receipt re-arm failed for user ' . $Balance_id['id'] . ': ' . $e->getMessage());
        }
    }
    if ($orderType == "buy") {
        $code_product_inv = trim((string) ($get_invoice['code_product'] ?? ''));
        $isCustomVolumeInvoice = in_array($code_product_inv, ['customvolume', 'custom_volume'], true) || $get_invoice['name_product'] == $textbotlang['users']['customSellVolume']['btnVolume'] || $get_invoice['name_product'] == $textbotlang['users']['customSellVolume']['btnService'];
        if ($code_product_inv !== '') {
            $stmt = $pdo->prepare("SELECT * FROM product WHERE code_product = :code_product AND (Location = :Service_location OR Location = '/all') AND (agent = :agent OR agent = 'all') LIMIT 1");
            $stmt->bindParam(':code_product', $code_product_inv, PDO::PARAM_STR);
            $stmt->bindParam(':Service_location', $get_invoice['Service_location'], PDO::PARAM_STR);
            $stmt->bindParam(':agent', $Balance_id['agent'], PDO::PARAM_STR);
            $stmt->execute();
            $info_product = $stmt->fetch(PDO::FETCH_ASSOC);
        } else {
            $stmt = $pdo->prepare("SELECT * FROM product WHERE name_product = :name_product AND (Location = :Service_location  or Location = '/all')");
            $stmt->bindParam(':name_product', $get_invoice['name_product'], PDO::PARAM_STR);
            $stmt->bindParam(':Service_location', $get_invoice['Service_location'], PDO::PARAM_STR);
            $stmt->execute();
            $info_product = $stmt->fetch(PDO::FETCH_ASSOC);
        }
        if ($isCustomVolumeInvoice) {
            if (!is_array($info_product)) {
                $info_product = array();
            }
            $info_product['data_limit_reset'] = "no_reset";
            $info_product['Volume_constraint'] = $get_invoice['Volume'];
            $info_product['name_product'] = $textbotlang['users']['customSellVolume']['title'];
            $info_product['code_product'] = "customvolume";
            $info_product['Service_time'] = $get_invoice['Service_time'];
            $info_product['price_product'] = $get_invoice['price_product'];
        }
        if (!is_array($info_product)) {
            addBalance($Balance_id['id'], $orderPrice);
            mirzaMarkPaymentRefunded($order_id);
            sendmessage($Balance_id['id'], $textbotlang['users']['sell']['productGoneAfterPay'] ?? '❌ The purchased product is no longer available. Your balance has been refunded; contact support to buy a new service.', null, 'HTML');
            $texterros = sprintf($textbotlang['Admin']['reportgroup']['errorProductGone'] ?? '⚠️ Product "%1$s" (invoice %2$s, user %3$s) no longer exists; payment was refunded', $get_invoice['name_product'], $get_invoice['id_invoice'], $Balance_id['id']);
            if (strlen($setting['Channel_Report']) > 0 && isset($errorreport)) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $errorreport,
                    'text' => $texterros,
                    'parse_mode' => "HTML"
                ]);
            }
            return ['ok' => false, 'code' => 'product_gone', 'message' => 'The purchased product is no longer available.'];
        }
        $username_ac = $get_invoice['username'];
        $marzban_list_get = select("marzban_panel", "*", "name_panel", $get_invoice['Service_location'], "select");
        $date = strtotime("+" . $get_invoice['Service_time'] . "days");
        if (intval($get_invoice['Service_time']) == 0) {
            $timestamp = 0;
        } else {
            $timestamp = strtotime(date("Y-m-d H:i:s", $date));
        }
        $datac = array(
            'expire' => $timestamp,
            'data_limit' => $get_invoice['Volume'] * pow(1024, 3),
            'from_id' => $Balance_id['id'],
            'username' => $Balance_id['username'],
            'type' => 'buy'
        );
        $invoiceStatusBefore = $get_invoice['Status'] ?? null;
        $claimInvoice = $pdo->prepare("UPDATE invoice SET Status = 'active' WHERE id_invoice = ? AND Status = 'unpaid'");
        $claimInvoice->execute([$get_invoice['id_invoice']]);
        clearSelectCache('invoice');
        if ($claimInvoice->rowCount() === 0) {
            addBalance($Balance_id['id'], $orderPrice);
            mirzaMarkPaymentRefunded($order_id);
            sendmessage($Balance_id['id'], sprintf($textbotlang['users']['Balance']['addedNotice5'], number_format($orderPrice)), $keyboard, 'HTML');
            return ['ok' => false, 'code' => 'already', 'message' => 'The order was already processed.'];
        }
        startBotDraft($Balance_id['id'], '⚙️ …');
        try {
            $dataoutput = $ManagePanel->createUser($marzban_list_get['name_panel'], $info_product['code_product'], $username_ac, $datac);
        } catch (\Throwable $e) {
            update("invoice", "Status", $invoiceStatusBefore, "id_invoice", $get_invoice['id_invoice']);
            addBalance($Balance_id['id'], $orderPrice);
            mirzaMarkPaymentRefunded($order_id);
            throw $e;
        }
        if (!is_array($dataoutput) || empty($dataoutput['username'])) {
            update("invoice", "Status", $invoiceStatusBefore, "id_invoice", $get_invoice['id_invoice']);
            $dataoutput['msg'] = json_encode($dataoutput['msg'] ?? $dataoutput ?? 'unknown error');
            addBalance($Balance_id['id'], $orderPrice);
            mirzaMarkPaymentRefunded($order_id);
            sendmessage($Balance_id['id'], $textbotlang['users']['sell']['errorConfig'], $keyboard, 'HTML');
            sendmessage($Balance_id['id'], sprintf($textbotlang['users']['Balance']['refundCreateFailed'], number_format($orderPrice)), $keyboard, 'HTML');
            $texterros = sprintf($textbotlang['Admin']['reportgroup']['errorConfigCreate'], $dataoutput['msg'], $Balance_id['id'], $Balance_id['username'], $marzban_list_get['name_panel']);
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $errorreport,
                    'text' => $texterros,
                    'parse_mode' => "HTML"
                ]);
            }
            return ['ok' => false, 'code' => 'delivery_failed', 'message' => 'The service could not be created; the amount was refunded.'];
        }
        $Shoppinginfo = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['keyboard']['viewTutorial'], 'callback_data' => "helpbtn"],
                ]
            ]
        ]);
        $output_config_link = "";
        $config = "";
        if ($marzban_list_get['config'] == "onconfig" && is_array($dataoutput['configs'])) {
            foreach ($dataoutput['configs'] as $link) {
                $config .= "\n" . $link;
            }
        }
        $output_config_link = $marzban_list_get['sublink'] == "onsublink" ? $dataoutput['subscription_url'] : "";
        $textbotlang['textbot']['afterPay'] = $marzban_list_get['type'] == "Manualsale" ? $textbotlang['textbot']['manual'] : $textbotlang['textbot']['afterPay'];
        $textbotlang['textbot']['afterPay'] = $marzban_list_get['type'] == "WGDashboard" ? $textbotlang['textbot']['wgDashboard'] : $textbotlang['textbot']['afterPay'];
        $textbotlang['textbot']['afterPay'] = $marzban_list_get['type'] == "ibsng" || $marzban_list_get['type'] == "mikrotik" ? $textbotlang['textbot']['afterPayIbsng'] : $textbotlang['textbot']['afterPay'];
        if (intval($get_invoice['Service_time']) == 0)
            $get_invoice['Service_time'] = $textbotlang['users']['status']['unlimited'];
        $textcreatuser = str_replace('{username}', $dataoutput['username'], $textbotlang['textbot']['afterPay']);
        $textcreatuser = str_replace('{name_service}', $get_invoice['name_product'], $textcreatuser);
        $textcreatuser = str_replace('{location}', $marzban_list_get['name_panel'], $textcreatuser);
        $textcreatuser = str_replace('{day}', $get_invoice['Service_time'], $textcreatuser);
        $textcreatuser = str_replace('{volume}', $get_invoice['Volume'], $textcreatuser);
        $textcreatuser = str_replace('{config}', "<code>{$output_config_link}</code>", $textcreatuser);
        $textcreatuser = str_replace('{links}', $config, $textcreatuser);
        $textcreatuser = str_replace('{links2}', "{$output_config_link}", $textcreatuser);
        if ($marzban_list_get['type'] == "Manualsale" || $marzban_list_get['type'] == "ibsng" || $marzban_list_get['type'] == "mikrotik") {
            $textcreatuser = str_replace('{password}', $dataoutput['subscription_url'], $textcreatuser);
            update("invoice", "user_info", $dataoutput['subscription_url'], "id_invoice", $get_invoice['id_invoice']);
        }
        trackUserAction($get_invoice['id_user'] ?? $Balance_id['id'], 'buy', (string) ($info_product['code_product'] ?? $code_product_inv), (string) ($info_product['name_product'] ?? $get_invoice['name_product'] ?? ''));
        trackUserAction($get_invoice['id_user'] ?? $Balance_id['id'], 'buy_duration', (string) ($info_product['Service_time'] ?? $get_invoice['Service_time'] ?? ''));
        sendMessageService($marzban_list_get, $dataoutput['configs'], $output_config_link, $dataoutput['username'], $Shoppinginfo, $textcreatuser, $get_invoice['id_invoice'], $get_invoice['id_user'], $image, wireguard: $dataoutput['wireguard'] ?? []);
        // Card orders created by the mini app persist the applied code on the
        // payment row itself ('' means no code on that order). The user-wide
        // Processing_value_four slot is only trusted for legacy/wallet rows,
        // which keep their existing behavior.
        $paymentDiscountCode = $Payment_report['discount_code'] ?? null;
        if (is_string($paymentDiscountCode)) {
            $paymentDiscountCode = trim($paymentDiscountCode);
            if ($paymentDiscountCode !== '') {
                $discountConsume = consumeDiscountSellCode($paymentDiscountCode, $Balance_id['id']);
                if ($discountConsume['ok']) {
                    $text_report = sprintf($textbotlang['Admin']['reportgroup']['discountCodeUsed'], $Balance_id['username'], $Balance_id['id'], $paymentDiscountCode);
                    if (strlen($setting['Channel_Report']) > 0) {
                        telegram('sendmessage', [
                            'chat_id' => $setting['Channel_Report'],
                            'message_thread_id' => $otherreport,
                            'text' => $text_report,
                        ]);
                    }
                } else {
                    mirzaReportCriticalError('discount', 'Card payment ' . $order_id . ' was delivered but its discount code was not consumed: ' . (string) ($discountConsume['code'] ?? 'unknown'));
                }
            }
        } else {
            $partsdic = explode("_", (string) $Balance_id['Processing_value_four']);
            if ($partsdic[0] == "dis") {
                $discountConsume = consumeDiscountSellCode($partsdic[1] ?? '', $Balance_id['id']);
                if ($discountConsume['ok']) {
                    $text_report = sprintf($textbotlang['Admin']['reportgroup']['discountCodeUsed'], $Balance_id['username'], $Balance_id['id'], $partsdic[1]);
                    if (strlen($setting['Channel_Report']) > 0) {
                        telegram('sendmessage', [
                            'chat_id' => $setting['Channel_Report'],
                            'message_thread_id' => $otherreport,
                            'text' => $text_report,
                        ]);
                    }
                } else {
                    logDiscountConsumeFailure($discountConsume, 'buy payment', $Balance_id['id']);
                }
            }
        }
        $affiliatescommission = select("affiliates", "*", null, null, "select");
        $marzbanporsant_one_buy = select("affiliates", "*", null, null, "select");
        $stmt = $pdo->prepare("SELECT * FROM invoice WHERE name_product != :name_product  AND id_user = :id_user AND Status != 'Unpaid'");
        $stmt->bindParam(':id_user', $Balance_id['id']);
        $stmt->bindParam(':name_product', $textbotlang['common']['labels']['testServiceName']);
        $stmt->execute();
        $countinvoice = $stmt->rowCount();
        if ($affiliatescommission['status_commission'] == "oncommission" && ($Balance_id['affiliates'] != null && intval($Balance_id['affiliates']) != 0)) {
            if ($marzbanporsant_one_buy['porsant_one_buy'] == "on_buy_porsant") {
                if ($countinvoice <= 1) {
                    $result = ($Payment_report['price'] * $setting['affiliatespercentage']) / 100;
                    $user_Balance = select("user", "*", "id", $Balance_id['affiliates'], "select");
                    if (intval($setting['scorestatus']) == 1 and !in_array($Balance_id['affiliates'], $admin_ids)) {
                        sendmessage($Balance_id['affiliates'], $textbotlang['users']['affiliates']['pointsEarned2Alt'], null, 'html');
                        $scorenew = $user_Balance['score'] + 2;
                        update("user", "score", $scorenew, "id", $Balance_id['affiliates']);
                    }
                    $dateacc = date('Y/m/d H:i:s');
                    addBalance($Balance_id['affiliates'], $result);
                    $result = number_format($result);
                    $textadd = sprintf($textbotlang['users']['affiliates']['commissionPaidFn'], $result);
                    $textreportport = sprintf($textbotlang['Admin']['reportgroup']['commissionPaidFn'], $result, $Balance_id['affiliates'], $Balance_id['id'], $dateacc);
                    if (strlen($setting['Channel_Report']) > 0) {
                        telegram('sendmessage', [
                            'chat_id' => $setting['Channel_Report'],
                            'message_thread_id' => $porsantreport,
                            'text' => $textreportport,
                            'parse_mode' => "HTML"
                        ]);
                    }
                    sendmessage($Balance_id['affiliates'], $textadd, null, 'HTML');
                }
            } else {

                $result = ($Payment_report['price'] * $setting['affiliatespercentage']) / 100;
                $user_Balance = select("user", "*", "id", $Balance_id['affiliates'], "select");
                if (intval($setting['scorestatus']) == 1 and !in_array($Balance_id['affiliates'], $admin_ids)) {
                    sendmessage($Balance_id['affiliates'], $textbotlang['users']['affiliates']['pointsEarned2Alt'], null, 'html');
                    $scorenew = $user_Balance['score'] + 2;
                    update("user", "score", $scorenew, "id", $Balance_id['affiliates']);
                }
                $dateacc = date('Y/m/d H:i:s');
                addBalance($Balance_id['affiliates'], $result);
                $result = number_format($result);
                $textadd = sprintf($textbotlang['users']['affiliates']['commissionPaidFn2'], $result);
                $textreportport = sprintf($textbotlang['Admin']['reportgroup']['commissionPaidFn2'], $result, $Balance_id['affiliates'], $Balance_id['id'], $dateacc);
                if (strlen($setting['Channel_Report']) > 0) {
                    telegram('sendmessage', [
                        'chat_id' => $setting['Channel_Report'],
                        'message_thread_id' => $porsantreport,
                        'text' => $textreportport,
                        'parse_mode' => "HTML"
                    ]);
                }
                sendmessage($Balance_id['affiliates'], $textadd, null, 'HTML');
            }
        }
        if (in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customTextSequential', 'usernameSequential', 'numericIdSequential', 'agentCustomTextSequential'], true)) {
            $value = intval($Balance_id['number_username']) + 1;
            update("user", "number_username", $value, "id", $Balance_id['id']);
            if (in_array(usernameMethodKey($marzban_list_get['MethodUsername']), ['customTextSequential', 'agentCustomTextSequential'], true)) {
                $value = intval($setting['numbercount']) + 1;
                update("setting", "numbercount", $value);
            }
        }
        $balanceformatsell = select("user", "Balance", "id", $get_invoice['id_user'], "select")['Balance'];
        $balanceformatsell = number_format($balanceformatsell, 0);
        $balancebefore = number_format($Balance_id['Balance'], 0);
        $timejalali = jdate('Y/m/d H:i:s');
        $textonebuy = "";
        if ($countinvoice == 1) {
            $textonebuy = $textbotlang['common']['labels']['firstPurchaseAlt'];
        }
        $Response = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['Admin']['manageUser']['manageUserBtn'], 'callback_data' => 'manageuser_' . $Balance_id['id']],
                ],
            ]
        ]);
        $text_report = sprintf($textbotlang['Admin']['reportgroup']['accountCreatedAfterPay'], $textonebuy, $Balance_id['id'], $Balance_id['username'], $username_ac, $get_invoice['Service_location'], $get_invoice['Service_time'], $get_invoice['name_product'], $get_invoice['Volume'], $balancebefore, $balanceformatsell, $get_invoice['id_invoice'], $Balance_id['agent'], $Balance_id['number'], $get_invoice['price_product'], $Payment_report['price'], $timejalali);
        if (strlen($setting['Channel_Report']) > 0) {
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $buyreport,
                'text' => $text_report,
                'parse_mode' => "HTML",
                'reply_markup' => $Response
            ]);
        }
        if (intval($setting['scorestatus']) == 1 and !in_array($Balance_id['id'], $admin_ids)) {
            sendmessage($Balance_id['id'], $textbotlang['users']['affiliates']['pointsEarned1Alt'], null, 'html');
            $scorenew = $Balance_id['score'] + 1;
            update("user", "score", $scorenew, "id", $Balance_id['id']);
        }
        if ($Payment_report['Payment_Method'] == "cart to cart" or $Payment_report['Payment_Method'] == "arze digital offline") {
            update("invoice", "Status", "active", "id_invoice", $get_invoice['id_invoice']);
            $textconfrom = sprintf($textbotlang['Admin']['reportgroup']['paymentConfirmedService'], $username_ac, $get_invoice['Service_location'], $Balance_id['id'], $Payment_report['id_order'], $Balance_id['username'], $Balance_id['Balance'], $format_price_cart, $Payment_report['dec_not_confirmed']);
            if (!isTelegramChatIdEmpty($from_id) && intval($message_id) != 0) {
                Editmessagetext($from_id, $message_id, $textconfrom, $Confirm_pay);
            }
        }
        return ['ok' => true, 'code' => 'delivered', 'message' => ''];
    } elseif ($orderType == "extend_user") {
        try {
            $balanceformatsell = number_format(select("user", "Balance", "id", $Balance_id['id'], "select")['Balance'], 0);
            $usernamepanel = $service_order['username'];
            $codeproduct = $serviceParams['code_product'] ?? null;
            if (!is_array($nameloc)) {
                $nameloc = array('username' => $service_order['username'], 'Service_location' => null, 'name_product' => null, 'id_invoice' => null);
            }
            $marzban_list_get = is_array($nameloc) && !empty($nameloc['Service_location']) ? select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select") : null;
            if (in_array($codeproduct, ["custom_volume", "customvolume"], true)) {
                $prodcut['code_product'] = "custom_volume";
                $prodcut['name_product'] = $nameloc['name_product'] ?? $service_order['username'];
                $prodcut['price_product'] = $service_order['price'];
                $prodcut['Service_time'] = $serviceParams['Service_time'] ?? 0;
                $prodcut['Volume_constraint'] = $serviceParams['volumebuy'] ?? 0;
            } else {
                $stmt = $pdo->prepare("SELECT * FROM product WHERE (Location = :mp2 OR Location = '/all') AND agent= :mp3 AND code_product = :mp4");
                $stmt->execute([':mp2' => $nameloc['Service_location'], ':mp3' => $Balance_id['agent'], ':mp4' => $codeproduct]);
                $prodcut = $stmt->fetch(PDO::FETCH_ASSOC);
            }
            if (!is_array($marzban_list_get) || !is_array($prodcut) || ($prodcut['code_product'] ?? '') === '') {
                update("service_other", "status", "failed", "id", $service_order['id']);
                addBalance($Balance_id['id'], $orderPrice);
                mirzaMarkPaymentRefunded($order_id);
                sendmessage($Balance_id['id'], $textbotlang['users']['sell']['errorConfig'] ?? 'Error', $keyboard, 'HTML');
                return ['ok' => false, 'code' => 'product_gone', 'message' => 'The renewal product is no longer available.'];
            }
            if (is_array($nameloc) && $nameloc['name_product'] == $textbotlang['common']['labels']['testServiceFn']) {
                if (is_array($nameloc) && !empty($nameloc['id_invoice'])) { update("invoice", "name_product", $prodcut['name_product'], "id_invoice", $nameloc['id_invoice']); }
                if (is_array($nameloc) && !empty($nameloc['id_invoice'])) { update("invoice", "price_product", $prodcut['price_product'], "id_invoice", $nameloc['id_invoice']); }
            }
            $extendUsername = is_array($nameloc) ? ($nameloc['username'] ?? $service_order['username']) : $service_order['username'];
            $extend = $ManagePanel->extend($marzban_list_get['Methodextend'], $prodcut['Volume_constraint'], $prodcut['Service_time'], $extendUsername, $prodcut['code_product'], $marzban_list_get['code_panel']);
        } catch (Throwable $e) {
            $revertServiceClaim();
            throw $e;
        }
        if (!is_array($extend) || ($extend['status'] ?? false) == false) {
            update("service_other", "output", json_encode($extend), "id", $service_order['id']);
            update("service_other", "status", "failed", "id", $service_order['id']);
            addBalance($Balance_id['id'], $orderPrice);
            mirzaMarkPaymentRefunded($order_id);
            sendmessage($Balance_id['id'], $textbotlang['users']['sell']['errorConfig'], $keyboard, 'HTML');
            sendmessage($Balance_id['id'], sprintf($textbotlang['users']['Balance']['refundRenewFailed'], number_format($orderPrice)), $keyboard, 'HTML');
            if (!is_array($extend)) { $extend = array('status' => false, 'msg' => 'operation failed'); }
            $extend['msg'] = json_encode($extend['msg'] ?? 'operation failed');
            $textreports = sprintf($textbotlang['Admin']['reportgroup']['errorRenewServiceFn'], $marzban_list_get['name_panel'], $nameloc['username'], $extend['msg']);
            sendmessage($nameloc['id_user'], $textbotlang['users']['extend']['errorSupport'], null, 'HTML');
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $errorreport,
                    'text' => $textreports,
                    'parse_mode' => "HTML"
                ]);
            }
            return ['ok' => false, 'code' => 'delivery_failed', 'message' => 'The renewal could not be completed; the amount was refunded.'];
        }

        update("service_other", "output", json_encode($extend), "id", $service_order['id']);
        update("service_other", "status", "paid", "id", $service_order['id']);
        // A successful manual renewal starts a fresh auto-renew retry episode.
        resetAutoExtendRetryBudget($nameloc['id_invoice'] ?? null, $nameloc);
        trackUserAction($nameloc['id_user'] ?? $Balance_id['id'], 'extend', (string) ($prodcut['code_product'] ?? ''), (string) ($prodcut['name_product'] ?? ''));
        trackUserAction($nameloc['id_user'] ?? $Balance_id['id'], 'duration', (string) ($prodcut['Service_time'] ?? ''));
        bustPanelDataCache($nameloc['Service_location'], $nameloc['username']);
        $partsdic = explode("_", $Balance_id['Processing_value_four']);
        if ($partsdic[0] == "dis") {
            $discountConsume = consumeDiscountSellCode($partsdic[1] ?? '', $Balance_id['id']);
            if ($discountConsume['ok']) {
                $text_report = sprintf($textbotlang['Admin']['reportgroup']['discountCodeUsedFn'], $Balance_id['username'], $Balance_id['id'], $partsdic[1]);
                if (strlen($setting['Channel_Report']) > 0) {
                    telegram('sendmessage', [
                        'chat_id' => $setting['Channel_Report'],
                        'message_thread_id' => $otherreport,
                        'text' => $text_report,
                    ]);
                }
            } else {
                logDiscountConsumeFailure($discountConsume, 'renew payment', $Balance_id['id']);
            }
        }
        $keyboardextendfnished = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['users']['status']['backlist'], 'callback_data' => "backorder"],
                ],
                [
                    ['text' => $textbotlang['users']['status']['backservice'], 'callback_data' => "product_" . $nameloc['id_invoice']],
                ]
            ]
        ]);
        if ($Balance_id['agent'] == "f") {
            $valurcashbackextend = select("shopSetting", "*", "Namevalue", "chashbackextend", "select")['value'];
        } else {
            $valurcashbackextend = json_decode(select("shopSetting", "*", "Namevalue", "chashbackextend_agent", "select")['value'], true)[$Balance_id['agent']];
        }
        if (intval($valurcashbackextend) != 0) {
            $result = ($prodcut['price_product'] * $valurcashbackextend) / 100;
            addBalance($Balance_id['id'], $result);
            sendmessage($Balance_id['id'], sprintf($textbotlang['users']['extend']['giftChargedFn'], $result), null, 'HTML');
        }
        $priceproductformat = number_format($prodcut['price_product']);
        $textextend = sprintf($textbotlang['users']['extend']['successFn'], $usernamepanel, $prodcut['name_product'], $priceproductformat);
        sendmessage($Balance_id['id'], $textextend, $keyboardextendfnished, 'HTML');
        if (intval($setting['scorestatus']) == 1 and !in_array($Balance_id['id'], $admin_ids)) {
            sendmessage($Balance_id['id'], $textbotlang['users']['affiliates']['pointsEarned2Alt'], null, 'html');
            $scorenew = $Balance_id['score'] + 2;
            update("user", "score", $scorenew, "id", $Balance_id['id']);
        }
        $timejalali = jdate('Y/m/d H:i:s');
        $text_report = sprintf($textbotlang['Admin']['reportgroup']['renewedFn'], $Balance_id['id'], $Balance_id['username'], $usernamepanel, $nameloc['Service_location'], $prodcut['name_product'], $prodcut['Volume_constraint'], $prodcut['Service_time'], $priceproductformat, $balanceformatsell, $timejalali);
        if (strlen($setting['Channel_Report']) > 0) {
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $otherservice,
                'text' => $text_report,
                'parse_mode' => "HTML"
            ]);
        }
        update("invoice", "Status", "active", "id_invoice", $nameloc['id_invoice']);
        if ($Payment_report['Payment_Method'] == "cart to cart" or $Payment_report['Payment_Method'] == "arze digital offline") {

            $textconfrom = sprintf($textbotlang['Admin']['reportgroup']['paymentConfirmedRenew'], $usernamepanel, $prodcut['name_product'], $nameloc['Service_location'], $Balance_id['id'], $Payment_report['id_order'], $Balance_id['username'], $Balance_id['Balance'], $format_price_cart, $Payment_report['dec_not_confirmed']);
            if (!isTelegramChatIdEmpty($from_id) && intval($message_id) != 0) {
                Editmessagetext($from_id, $message_id, $textconfrom, $Confirm_pay);
            }
        }
        return ['ok' => true, 'code' => 'delivered', 'message' => ''];
    } elseif ($orderType == "extra_user") {
        $usernamepanel = $service_order['username'];
        $volume = $serviceParams['volume_value'] ?? 0;
        $marzban_list_get = select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
        try {
            $extra_volume = $ManagePanel->extra_volume($nameloc['username'], $marzban_list_get['code_panel'], $volume);
        } catch (Throwable $e) {
            $revertServiceClaim();
            throw $e;
        }
        if (!is_array($extra_volume) || ($extra_volume['status'] ?? false) == false) {
            update("service_other", "output", json_encode($extra_volume), "id", $service_order['id']);
            update("service_other", "status", "failed", "id", $service_order['id']);
            addBalance($Balance_id['id'], $orderPrice);
            mirzaMarkPaymentRefunded($order_id);
            sendmessage($Balance_id['id'], sprintf($textbotlang['users']['Balance']['addedNotice5'], number_format($orderPrice)), null, 'HTML');
            if (!is_array($extra_volume)) { $extra_volume = array('status' => false, 'msg' => 'operation failed'); }
            $extra_volume['msg'] = json_encode($extra_volume['msg'] ?? 'operation failed');
            $textreports = sprintf($textbotlang['Admin']['reportgroup']['errorExtraVolumeFn'], $marzban_list_get['name_panel'], $nameloc['username'], $extra_volume['msg']);
            sendmessage($nameloc['id_user'], $textbotlang['users']['extraVolume']['serviceError'], null, 'HTML');
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $errorreport,
                    'text' => $textreports,
                    'parse_mode' => "HTML"
                ]);
            }
            return ['ok' => false, 'code' => 'delivery_failed', 'message' => 'The extra volume could not be applied; the amount was refunded.'];
        }
        update("service_other", "output", json_encode($extra_volume), "id", $service_order['id']);
        update("service_other", "status", "paid", "id", $service_order['id']);
        if (!empty($serviceParams['discount_code'])) {
            $discountConsume = consumeDiscountSellCode((string) $serviceParams['discount_code'], $Balance_id['id']);
            logDiscountConsumeFailure($discountConsume, 'extra volume payment', $Balance_id['id']);
        }
        trackUserAction($nameloc['id_user'] ?? $Balance_id['id'], 'service', 'Extra_volume');
        bustPanelDataCache($nameloc['Service_location'], $nameloc['username']);
        $keyboardextrafnished = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['users']['status']['backservice'], 'callback_data' => "product_" . $nameloc['id_invoice']],
                ]
            ]
        ]);
        $volumesformat = number_format($Payment_report['price'], 0);
        if (intval($setting['scorestatus']) == 1 and !in_array($Balance_id['id'], $admin_ids)) {
            sendmessage($Balance_id['id'], $textbotlang['users']['affiliates']['pointsEarned1Alt'], null, 'html');
            $scorenew = $Balance_id['score'] + 1;
            update("user", "score", $scorenew, "id", $Balance_id['id']);
        }
        $textvolume = sprintf($textbotlang['users']['extraVolume']['successFn'], $usernamepanel, $volume, $volumesformat);
        sendmessage($Balance_id['id'], $textvolume, $keyboardextrafnished, 'HTML');
        $volumes = $volume;
        if ($Payment_report['Payment_Method'] == "cart to cart") {
            $textconfrom = sprintf($textbotlang['Admin']['reportgroup']['paymentConfirmedExtraVolume'], $volumes, $usernamepanel, $Balance_id['id'], $Payment_report['id_order'], $Balance_id['username'], $Balance_id['Balance'], $format_price_cart);
            if (!isTelegramChatIdEmpty($from_id) && intval($message_id) != 0) {
                Editmessagetext($from_id, $message_id, $textconfrom, $Confirm_pay);
            }
        }
        update("invoice", "Status", "active", "id_invoice", $nameloc['id_invoice']);
        $text_report = sprintf($textbotlang['Admin']['reportgroup']['extraVolumeFn'], $Balance_id['id'], $volumes, $Payment_report['price'], $usernamepanel, $Balance_id['Balance']);
        if (strlen($setting['Channel_Report']) > 0) {
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $otherservice,
                'text' => $text_report,
                'parse_mode' => "HTML"
            ]);
        }
        return ['ok' => true, 'code' => 'delivered', 'message' => ''];
    } elseif ($orderType == "extra_time_user") {
        $usernamepanel = $service_order['username'];
        $tmieextra = $serviceParams['day'] ?? 0;
        $marzban_list_get = select("marzban_panel", "*", "name_panel", $nameloc['Service_location'], "select");
        try {
            $extra_time = $ManagePanel->extra_time($nameloc['username'], $marzban_list_get['code_panel'], $tmieextra);
        } catch (Throwable $e) {
            $revertServiceClaim();
            throw $e;
        }
        if (!is_array($extra_time) || ($extra_time['status'] ?? false) == false) {
            update("service_other", "output", json_encode($extra_time), "id", $service_order['id']);
            update("service_other", "status", "failed", "id", $service_order['id']);
            addBalance($Balance_id['id'], $orderPrice);
            mirzaMarkPaymentRefunded($order_id);
            sendmessage($Balance_id['id'], sprintf($textbotlang['users']['Balance']['addedNotice5'], number_format($orderPrice)), null, 'HTML');
            if (!is_array($extra_time)) { $extra_time = array('status' => false, 'msg' => 'operation failed'); }
            $extra_time['msg'] = json_encode($extra_time['msg'] ?? 'operation failed');
            $textreports = sprintf($textbotlang['Admin']['reportgroup']['errorExtraTimeFn'], $marzban_list_get['name_panel'], $nameloc['username'], $extra_time['msg']);
            sendmessage($Balance_id['id'], $textbotlang['users']['extraVolume']['serviceError'], null, 'HTML');
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $errorreport,
                    'text' => $textreports,
                    'parse_mode' => "HTML"
                ]);
            }
            return ['ok' => false, 'code' => 'delivery_failed', 'message' => 'The extra time could not be applied; the amount was refunded.'];
        }
        update("service_other", "output", json_encode($extra_time), "id", $service_order['id']);
        update("service_other", "status", "paid", "id", $service_order['id']);
        if (!empty($serviceParams['discount_code'])) {
            $discountConsume = consumeDiscountSellCode((string) $serviceParams['discount_code'], $Balance_id['id']);
            logDiscountConsumeFailure($discountConsume, 'extra time payment', $Balance_id['id']);
        }
        trackUserAction($nameloc['id_user'] ?? $Balance_id['id'], 'service', 'Extra_time');
        bustPanelDataCache($nameloc['Service_location'], $nameloc['username']);
        $keyboardextrafnished = json_encode([
            'inline_keyboard' => [
                [
                    ['text' => $textbotlang['users']['status']['backservice'], 'callback_data' => "product_" . $nameloc['id_invoice']],
                ]
            ]
        ]);
        $volumesformat = number_format($Payment_report['price']);
        if (intval($setting['scorestatus']) == 1 and !in_array($Balance_id['id'], $admin_ids)) {
            sendmessage($Balance_id['id'], $textbotlang['users']['affiliates']['pointsEarned1Alt'], null, 'html');
            $scorenew = $Balance_id['score'] + 1;
            update("user", "score", $scorenew, "id", $Balance_id['id']);
        }
        $textextratime = sprintf($textbotlang['users']['extraTime']['successFn'], $usernamepanel, $tmieextra, $volumesformat);
        sendmessage($Balance_id['id'], $textextratime, $keyboardextrafnished, 'HTML');
        $volumes = $tmieextra;
        if ($Payment_report['Payment_Method'] == "cart to cart") {
            $textconfrom = sprintf($textbotlang['Admin']['reportgroup']['paymentConfirmedExtraTime'], $volumes, $usernamepanel, $Balance_id['id'], $Payment_report['id_order'], $Balance_id['username'], $Balance_id['Balance'], $format_price_cart);
            if (!isTelegramChatIdEmpty($from_id) && intval($message_id) != 0) {
                Editmessagetext($from_id, $message_id, $textconfrom, $Confirm_pay);
            }
        }
        update("invoice", "Status", "active", "id_invoice", $nameloc['id_invoice']);
        $text_report = sprintf($textbotlang['Admin']['reportgroup']['extraTimeFn'], $Balance_id['id'], $volumes, $Payment_report['price'], $usernamepanel);
        if (strlen($setting['Channel_Report']) > 0) {
            telegram('sendmessage', [
                'chat_id' => $setting['Channel_Report'],
                'message_thread_id' => $otherservice,
                'text' => $text_report,
            ]);
        }
        return ['ok' => true, 'code' => 'delivered', 'message' => ''];
    } else {
        $topup = credit_topup($Payment_report['id_order'], false, $duplicateOverrideAuthorized);
        if (!($topup['ok'] ?? false)) {
            return $topup;
        }
        $Payment_report['price'] = number_format($Payment_report['price'], 0);
        $format_price_cart = $Payment_report['price'];
        if ($Payment_report['Payment_Method'] == "cart to cart" or $Payment_report['Payment_Method'] == "arze digital offline") {
            $textconfrom = sprintf($textbotlang['Admin']['reportgroup']['newPaymentBalanceFn'], $Balance_id['id'], $Payment_report['id_order'], $Balance_id['username'], $format_price_cart, $Balance_id['Balance'], $Payment_report['dec_not_confirmed']);
            if (!isTelegramChatIdEmpty($from_id) && intval($message_id) != 0) {
                Editmessagetext($from_id, $message_id, $textconfrom, $Confirm_pay);
            }
        }
        sendmessage($Payment_report['id_user'], sprintf($textbotlang['users']['Balance']['chargedThanks'], $Payment_report['price'], $Payment_report['id_order']), null, 'HTML');
        return ['ok' => true, 'code' => 'delivered', 'message' => ''];
    }
}
function plisio($order_id, $price, $from_id)
{
    $apinowpayments = select("PaySetting", "ValuePay", "NamePay", "apinowpayment", "select")['ValuePay'];
    $api_key = $apinowpayments;

    $url = 'https://api.plisio.net/api/v1/invoices/new';
    $url .= '?source_currency=USD';
    $url .= '&source_amount=' . urlencode($price);
    $url .= '&order_number=' . urlencode($order_id);
    $url .= '&email=customer@plisio.net';
    $url .= '&order_name=' . urlencode('TopUp - ' . $from_id);
    $url .= '&language=fa';
    $url .= '&api_key=' . urlencode($api_key);
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    $response = json_decode(curl_exec($ch), true);
    return $response['data'];
}
function checkConnection($address, $port)
{
    $socket = @stream_socket_client("tcp://$address:$port", $errno, $errstr, 5);
    if ($socket) {
        fclose($socket);
        return true;
    } else {
        return false;
    }
}
function savedata($type, $namefiled, $valuefiled)
{
    global $from_id;
    if ($type == "clear") {
        $datauser = [];
        $datauser[$namefiled] = $valuefiled;
        $data = json_encode($datauser);
        update("user", "Processing_value", $data, "id", $from_id);
    } elseif ($type == "save") {
        $userdata = select("user", "*", "id", $from_id, "select");
        // Processing_value must be a JSON object string. It can also be null, "", or a
        // plain scalar left over from older flows â€” those decode to null/int/string.
        $dataperevieos = json_decode((string) ($userdata['Processing_value'] ?? ''), true);
        if (!is_array($dataperevieos)) {
            $dataperevieos = [];
        }
        $dataperevieos[$namefiled] = $valuefiled;
        update("user", "Processing_value", json_encode($dataperevieos), "id", $from_id);
    }
}
function finishAddPanel()
{
    global $pdo, $from_id, $textbotlang, $keyboardadmin;
    $userdata = json_decode(select("user", "Processing_value", "id", $from_id, "select")['Processing_value'], true);
    $defaultPrice = json_encode(['f' => "4000", 'n' => "4000", 'n2' => "4000"]);
    $defaultMain = json_encode(['f' => "1", 'n' => "1", 'n2' => "1"]);
    $defaultMax = json_encode(['f' => "1000", 'n' => "1000", 'n2' => "1000"]);
    $panelData = [
        'code_panel' => bin2hex(random_bytes(2)),
        'name_panel' => $userdata['namepanel'],
        'sublink' => "onsublink",
        'config' => "offconfig",
        'MethodUsername' => "numericIdRandom",
        'TestAccount' => "ONTestAccount",
        'status' => "active",
        'limit_panel' => "unlimited",
        'namecustom' => "none",
        'Methodextend' => "resetVolumeTime",
        'type' => $userdata['type'] == "pasarguard" ? "marzban" : $userdata['type'],
        'conecton' => "offconecton",
        'inboundid' => "1",
        'agent' => "all",
        'inbound_deactive' => "1",
        'inboundstatus' => "offinbounddisable",
        'url_panel' => $userdata['url_panel'],
        'linksubx' => $userdata['url_panel'],
        'username_panel' => $userdata['username'],
        'password_panel' => $userdata['password'],
        'time_usertest' => "1",
        'val_usertest' => "100",
        'priceextravolume' => $defaultPrice,
        'priceextratime' => $defaultPrice,
        'pricecustomvolume' => $defaultPrice,
        'pricecustomtime' => $defaultPrice,
        'mainvolume' => $defaultMain,
        'maxvolume' => $defaultMax,
        'maintime' => $defaultMain,
        'maxtime' => $defaultMax,
        'status_extend' => "on_extend",
        'subvip' => "offsubvip",
        'changeloc' => "offchangeloc",
        'customvolume' => json_encode(['f' => "0", 'n' => "0", 'n2' => "0"]),
        'on_hold_test' => "1",
        'version_panel' => $userdata['type'] == "pasarguard" ? "1" : "0",
    ];
    $stmt = $pdo->prepare("INSERT INTO marzban_panel (" . implode(',', array_keys($panelData)) . ") VALUES (:" . implode(', :', array_keys($panelData)) . ")");
    $stmt->execute($panelData);
    $pdo->prepare("UPDATE marzban_panel SET display_order = id WHERE id = ?")->execute([$pdo->lastInsertId()]);
    step("home", $from_id);
    sendmessage($from_id, $textbotlang['Admin']['managepanel']['addedPanel'] . " 🥳", $keyboardadmin, 'HTML');
    $panelNotes = [
        "x-ui_single" => "noteSetInboundAndDomain",
        "marzban" => "noteSetProtocolInbound",
        "WGDashboard" => "noteSetInboundId",
        "ibsng" => "noteSetGroupNameIbsng",
        "mikrotik" => "noteMikrotikAccounting",
        "hiddify" => "noteSetAdminUuid",
    ];
    if (isset($panelNotes[$panelData['type']])) {
        sendmessage($from_id, $textbotlang['Admin']['managepanel'][$panelNotes[$panelData['type']]], null, 'HTML');
    }
}
function addFieldToTable($tableName, $fieldName, $defaultValue = null, $datatype = "VARCHAR(500)")
{
    global $pdo;

    assertSqlIdentifier($tableName);
    assertSqlIdentifier($fieldName);
    $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM information_schema.tables WHERE table_name = :tableName");
    $stmt->bindParam(':tableName', $tableName);
    $stmt->execute();
    $tableExists = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($tableExists['count'] == 0)
        return;
    $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $stmt->execute([$pdo->query("SELECT DATABASE()")->fetchColumn(), $tableName, $fieldName]);
    $filedExists = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($filedExists['count'] != 0)
        return;
    $query = "ALTER TABLE $tableName ADD $fieldName $datatype";
    $statement = $pdo->prepare($query);
    $statement->execute();
    if ($defaultValue != null) {
        $stmt = $pdo->prepare("UPDATE $tableName SET $fieldName= ?");
        $stmt->bindParam(1, $defaultValue);
        $stmt->execute();
    }
}
function outtypepanel($typepanel, $message)
{
    global $from_id, $panelOptions;
    if (isset($panelOptions[$typepanel])) {
        sendmessage($from_id, $message, $panelOptions[$typepanel], 'HTML');
    }
}

function addBackgroundImage($urlimage, $qrCodeResult, $backgroundPath)
{
    if (!file_exists($backgroundPath)) {
        error_log("addBackgroundImage: File not found at $backgroundPath");
        file_put_contents($urlimage, $qrCodeResult->getString());
        return;
    }

    $qrString = $qrCodeResult->getString();
    $qrCodeImage = imagecreatefromstring($qrString);
    if (!$qrCodeImage) {
        error_log("addBackgroundImage: Failed to create QR Code resource");
        return;
    }

    $backgroundImage = null;

    try {
        $backgroundImage = imagecreatefromjpeg($backgroundPath);
    } catch (Throwable $t) {
        error_log("addBackgroundImage::EXCEPTION loading image: " . $t->getMessage());
    }

    if (!$backgroundImage) {
        $lastError = error_get_last();
        error_log("addBackgroundImage::System Error: " . $lastError['message']);

        imagepng($qrCodeImage, $urlimage);
        imagedestroy($qrCodeImage);
        return;
    }

    $qrCodeWidth = imagesx($qrCodeImage);
    $qrCodeHeight = imagesy($qrCodeImage);
    $backgroundWidth = imagesx($backgroundImage);
    $backgroundHeight = imagesy($backgroundImage);

    $x = ($backgroundWidth - $qrCodeWidth) / 2;
    $y = ($backgroundHeight - $qrCodeHeight) / 2;

    imagecopy($backgroundImage, $qrCodeImage, $x, $y, 0, 0, $qrCodeWidth, $qrCodeHeight);

    if (!@imagepng($backgroundImage, $urlimage)) {
        error_log("addBackgroundImage: Failed to write image to $urlimage");
        @file_put_contents($urlimage, $qrString);
    }

    imagedestroy($qrCodeImage);
    imagedestroy($backgroundImage);
}

function checktelegramip()
{
    $clientIp = $_SERVER['REMOTE_ADDR'] ?? '';
    if (!is_string($clientIp) || $clientIp === '') {
        return false;
    }

    $clientIp = trim($clientIp);
    if (!filter_var($clientIp, FILTER_VALIDATE_IP)) {
        return false;
    }

    $telegramIpRanges = [
        ['lower' => '149.154.160.0', 'upper' => '149.154.175.255'],
        ['lower' => '91.108.4.0', 'upper' => '91.108.7.255'],
        ['lower' => '2001:67c:4e8::', 'upper' => '2001:67c:4e8:ffff:ffff:ffff:ffff:ffff']
    ];

    foreach ($telegramIpRanges as $range) {
        if (isClientIpInRange($clientIp, $range['lower'], $range['upper'])) {
            return true;
        }
    }

    return false;
}

function isClientIpInRange($clientIp, $lowerBound, $upperBound)
{
    $clientPacked = inet_pton($clientIp);
    $lowerPacked = inet_pton($lowerBound);
    $upperPacked = inet_pton($upperBound);

    if ($clientPacked === false || $lowerPacked === false || $upperPacked === false) {
        return false;
    }

    $length = strlen($clientPacked);
    if ($length !== strlen($lowerPacked) || $length !== strlen($upperPacked)) {
        return false;
    }

    return strcmp($clientPacked, $lowerPacked) >= 0 && strcmp($clientPacked, $upperPacked) <= 0;
}

function webhookSecretMatches($secret)
{
    $received = $_GET['secret'] ?? '';

    return is_string($received) && $received !== '' && hash_equals($secret, $received);
}

function ensureWebhookSecret()
{
    global $domainhosts;

    $stored = (string) (select("setting", "*")['webhook_secret'] ?? '');
    if ($stored !== '') {
        return ['secret' => $stored, 'created' => false];
    }

    $secret = bin2hex(random_bytes(24));
    update("setting", "webhook_secret", $secret, null, null);

    $stored = (string) (select("setting", "*", null, null, "select", ['cache' => false])['webhook_secret'] ?? '');
    if ($stored !== '') {
        $secret = $stored;
    }

    telegram('setWebhook', [
        'url' => "https://$domainhosts/index.php?secret=$secret",
    ]);

    return ['secret' => $secret, 'created' => true];
}

function setAgentWebhook($token, $id_user, $username, $secret)
{
    global $domainhosts;

    return telegram('setWebhook', [
        'url' => "https://$domainhosts/vpnbot/{$id_user}{$username}/index.php?secret=$secret",
    ], $token);
}

function ensureAgentWebhookSecret($bot)
{
    $secret = (string) ($bot['webhook_secret'] ?? '');
    if ($secret !== '') {
        return ['secret' => $secret, 'created' => false];
    }

    if (empty($bot['bot_token'])) {
        return ['secret' => '', 'created' => false];
    }

    $secret = bin2hex(random_bytes(24));
    update("botsaz", "webhook_secret", $secret, "bot_token", $bot['bot_token']);
    setAgentWebhook($bot['bot_token'], $bot['id_user'], $bot['username'], $secret);

    return ['secret' => $secret, 'created' => true];
}

function addCronIfNotExists($cronCommand)
{
    $commands = is_array($cronCommand) ? $cronCommand : [$cronCommand];
    $commands = array_values(array_filter(array_map('trim', $commands), static function ($command) {
        return $command !== '';
    }));

    if (empty($commands)) {
        return true;
    }

    $logContext = implode('; ', $commands);

    if (!isShellExecAvailable()) {
        error_log('shell_exec is not available; unable to register cron job(s): ' . $logContext);
        return false;
    }

    $crontabBinary = getCrontabBinary();
    if ($crontabBinary === null) {
        error_log('crontab executable not found; unable to register cron job(s): ' . $logContext);
        return false;
    }

    $existingCronJobs = runShellCommand(sprintf('%s -l 2>/dev/null', escapeshellarg($crontabBinary)));
    $existingCronJobs = trim((string) $existingCronJobs);
    $cronLines = $existingCronJobs === '' ? [] : preg_split('/\r?\n/', $existingCronJobs);
    $cronLines = array_values(array_filter(array_map('trim', $cronLines), static function ($line) {
        return $line !== ''
            && strpos($line, '#') !== 0
            && stripos($line, 'no crontab') === false;
    }));

    $newLineAdded = false;
    foreach ($commands as $command) {
        if (!in_array($command, $cronLines, true)) {
            $cronLines[] = $command;
            $newLineAdded = true;
        }
    }

    if (!$newLineAdded) {
        return true;
    }

    $cronLines = array_values(array_unique($cronLines));
    $cronContent = implode(PHP_EOL, $cronLines) . PHP_EOL;

    $temporaryFile = tempnam(sys_get_temp_dir(), 'cron');
    if ($temporaryFile === false) {
        error_log('Unable to create temporary file for cron job registration.');
        return false;
    }

    if (file_put_contents($temporaryFile, $cronContent) === false) {
        error_log('Unable to write cron configuration to temporary file: ' . $temporaryFile);
        unlink($temporaryFile);
        return false;
    }

    $applyMarker = 'MIRZA_CRON_OK';
    $applyOutput = runShellCommand(sprintf(
        '%s %s >/dev/null 2>&1 && echo %s',
        escapeshellarg($crontabBinary),
        escapeshellarg($temporaryFile),
        $applyMarker
    ));
    unlink($temporaryFile);

    if (strpos((string) $applyOutput, $applyMarker) === false) {
        error_log('crontab install failed; unable to register cron job(s): ' . $logContext);
        return false;
    }

    return true;
}

function removeCron($pattern)
{
    $crontabBinary = getCrontabBinary();
    if ($crontabBinary === null) {
        return false;
    }

    $crontab = escapeshellarg($crontabBinary);
    if (strpos((string) runShellCommand("$crontab -l 2>/dev/null"), $pattern) === false) {
        return true;
    }

    runShellCommand("$crontab -l 2>/dev/null | grep -vF " . escapeshellarg($pattern) . " | $crontab -");
    return true;
}

function activecron()
{
    global $domainhosts;

    if (!is_string($domainhosts) || $domainhosts === '') {
        return;
    }

    require_once __DIR__ . '/cronbot/jobs.php';

    removeCron("https://$domainhosts/cronbot/");
    removeCron(__DIR__ . '/cronbot/');

    addCronIfNotExists(mirza_cron_dispatcher_command($domainhosts));
}
function createInvoice($amount)
{
    $PaySetting = select("PaySetting", "*", "NamePay", "apiiranpay", "select")['ValuePay'];
    $walletaddress = select("PaySetting", "*", "NamePay", "walletaddress", "select")['ValuePay'];

    $curl = curl_init();

    curl_setopt_array($curl, array(
        CURLOPT_URL => 'https://pay.melorinabeauty.com/api/factor/create',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 0,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_POSTFIELDS => array('amount' => $amount, 'address' => $walletaddress, 'base' => 'trx'),
        CURLOPT_HTTPHEADER => array(
            'Authorization: Token ' . $PaySetting
        ),
    ));

    $response = curl_exec($curl);
    return json_decode($response, true);
}
function verifpay($id)
{
    $PaySetting = select("PaySetting", "*", "NamePay", "apiiranpay", "select")['ValuePay'];
    $curl = curl_init();

    curl_setopt_array($curl, array(
        CURLOPT_URL => 'https://pay.melorinabeauty.com/api/factor/status?id=' . $id,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 0,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'GET',
        CURLOPT_HTTPHEADER => array(
            'Authorization: Token ' . $PaySetting
        ),
    ));

    $response = curl_exec($curl);


    return $response;
}
function createInvoiceiranpay1($amount, $id_invoice)
{
    global $domainhosts;
    $PaySetting = select("PaySetting", "*", "NamePay", "marchent_floypay", "select")['ValuePay'];
    $curl = curl_init();
    $amount = intval($amount);
    $data = [
        "ApiKey" => $PaySetting,
        "Hash_id" => $id_invoice,
        "Amount" => $amount . "0",
        "CallbackURL" => "https://$domainhosts/payment/iranpay1.php"
    ];
    curl_setopt_array($curl, array(
        CURLOPT_URL => "https://tetra98.com/api/create_order",
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 0,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_POSTFIELDS => json_encode($data),
        CURLOPT_HTTPHEADER => array(
            'accept: application/json',
            'Content-Type: application/json'
        ),
    ));

    $response = curl_exec($curl);
    return json_decode($response, true);
}
function sanitizeUserName($userName)
{
    $forbiddenCharacters = [
        "'",
        "\"",
        "<",
        ">",
        "--",
        "#",
        ";",
        "\\",
        "%",
        "(",
        ")"
    ];

    foreach ($forbiddenCharacters as $char) {
        $userName = str_replace($char, "", $userName);
    }

    return $userName;
}
function panelErrorText($rawError)
{
    global $textbotlang, $request_exec_timeout;
    if (is_array($rawError) || is_object($rawError)) {
        $raw = json_encode($rawError, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } else {
        $raw = trim((string) $rawError);
    }
    if ($raw === '') {
        $raw = 'unknown error';
    }
    error_log('Panel connection error: ' . $raw);
    $messages = $textbotlang['Admin']['managepanel']['panelConnection'] ?? [];
    if (empty($messages)) {
        return $raw;
    }
    $needle = strtolower($raw);
    if (str_contains($needle, 'timed out') || str_contains($needle, 'timeout') || str_contains($needle, 'operation too slow')) {
        $seconds = 0;
        if (preg_match('/after (\d+) milliseconds/', $needle, $matched)) {
            $seconds = (int) round(intval($matched[1]) / 1000);
        }
        if ($seconds < 1) {
            $seconds = (int) round(intval($request_exec_timeout ?: 10000) / 1000);
        }
        $text = sprintf($messages['timeout'], $seconds);
    } elseif (str_contains($needle, 'could not resolve') || str_contains($needle, 'name or service not known') || str_contains($needle, 'name lookup')) {
        $text = $messages['dns'];
    } elseif (str_contains($needle, 'connection refused') || str_contains($needle, 'failed to connect') || str_contains($needle, "couldn't connect") || str_contains($needle, 'connection reset')) {
        $text = $messages['refused'];
    } elseif (str_contains($needle, 'ssl') || str_contains($needle, 'certificate')) {
        $text = $messages['ssl'];
    } else {
        $text = $messages['generic'];
    }
    if (!empty($messages['detail'])) {
        $text .= sprintf($messages['detail'], htmlspecialchars($raw, ENT_NOQUOTES, 'UTF-8'));
    }
    return $text;
}
function panelProtocolsConfigured($rawProxies)
{
    $decoded = json_decode((string) $rawProxies, true);
    return is_array($decoded) && count($decoded) > 0;
}

function panelProtocolsMissingError($panelName = '')
{
    global $textbotlang;
    $panelName = (string) $panelName;
    $message = $textbotlang['Admin']['managepanel']['protocolsNotConfigured'] ?? null;
    if ($message === null) {
        $message = 'Protocols and inbounds are not configured for this location. Open panel management and run the protocol/inbound setup before selling.';
    }
    error_log('Panel protocols not configured' . ($panelName !== '' ? " [$panelName]" : ''));
    return array('error' => $message);
}
/**
 * Explicit URL scheme, or null when there is none. A host:port opener such
 * as "example.com:8080" or "localhost:8000" is not counted as a scheme use.
 */
function mirzaExplicitUrlScheme($url)
{
    $url = trim((string) $url);
    if (preg_match('#^([a-zA-Z][a-zA-Z0-9+.\-]*):#', $url, $match) !== 1) {
        return null;
    }
    $rest = substr($url, strlen($match[0]));
    if ($rest !== '' && ctype_digit($rest[0])) {
        return null;
    }
    return strtolower($match[1]);
}
function absoluteSubscriptionUrl($subUrl, $panelUrl)
{
    $subUrl = trim((string) $subUrl);
    if ($subUrl === '') {
        return '';
    }
    // Reject non-http(s) schemes outright (e.g. file:, ftp:, javascript:):
    // a panel-returned subscription URL is only ever fetched/displayed as
    // an http(s) link. Schemeless host:port forms keep the legacy behavior.
    $scheme = mirzaExplicitUrlScheme($subUrl);
    if ($scheme !== null && $scheme !== 'http' && $scheme !== 'https') {
        return '';
    }
    if (preg_match('#^[a-zA-Z][a-zA-Z0-9+.\-]*://#', $subUrl)) {
        return $subUrl;
    }
    if ($subUrl[0] !== '/') {
        $firstSegment = explode('/', $subUrl)[0];
        if (preg_match('/[.:]/', $firstSegment)) {
            return $subUrl;
        }
    }
    $panelScheme = mirzaExplicitUrlScheme($panelUrl);
    if ($panelScheme !== null && $panelScheme !== 'http' && $panelScheme !== 'https') {
        return '';
    }
    return rtrim((string) $panelUrl, '/') . '/' . ltrim($subUrl, '/');
}
function normalizePanelUrl($url)
{
    $url = trim((string) $url);
    if ($url === '') {
        return $url;
    }
    // Panel base URLs are operator-configured and may legitimately point at
    // LAN/private http hosts (fetched server-side with panel credentials),
    // so private addresses are deliberately NOT rejected at set time here.
    // Only non-http(s) schemes are rejected; returning '' makes the existing
    // FILTER_VALIDATE_URL checks in the setters report an invalid domain.
    $scheme = mirzaExplicitUrlScheme($url);
    if ($scheme !== null && $scheme !== 'http' && $scheme !== 'https') {
        return '';
    }
    $trimmed = rtrim($url, "/");
    return $trimmed === '' ? $url : $trimmed;
}
function publickey()
{
    $privateKey = sodium_crypto_box_keypair();
    $privateKeyEncoded = base64_encode(sodium_crypto_box_secretkey($privateKey));
    $publicKey = sodium_crypto_box_publickey($privateKey);
    $publicKeyEncoded = base64_encode($publicKey);
    $presharedKey = base64_encode(random_bytes(32));
    return [
        'private_key' => $privateKeyEncoded,
        'public_key' => $publicKeyEncoded,
        'preshared_key' => $presharedKey
    ];
}
function containsHtmlMarkup($value)
{
    if (!is_string($value)) {
        return false;
    }
    return strpos($value, '<') !== false;
}
function stripCustomEmojiTags($value)
{
    if (!is_string($value) || stripos($value, '<tg-emoji') === false) {
        return $value;
    }
    $stripped = preg_replace('#<tg-emoji\b[^>]*>(.*?)</tg-emoji>#isu', '$1', $value);
    return is_string($stripped) ? $stripped : $value;
}
function splitCustomEmojiLabel($value)
{
    $text = is_string($value) ? $value : '';
    if ($text === '' || stripos($text, '<tg-emoji') === false) {
        return ['text' => $text, 'icon' => ''];
    }
    $icon = '';
    $stripped = preg_replace_callback(
        '#<tg-emoji\b[^>]*\bemoji-id\s*=\s*"(\d+)"[^>]*>(.*?)</tg-emoji>#isu',
        function ($match) use (&$icon) {
            if ($icon === '') {
                $icon = $match[1];
                return '';
            }
            return $match[2];
        },
        $text
    );
    $fallback = stripCustomEmojiTags($text);
    if (!is_string($stripped)) {
        return ['text' => $fallback, 'icon' => ''];
    }
    $stripped = trim(preg_replace('/[ \t]+/u', ' ', stripCustomEmojiTags($stripped)));
    if ($stripped === '') {
        return ['text' => $fallback, 'icon' => ''];
    }
    return ['text' => $stripped, 'icon' => $icon];
}
function customEmojiLabelText($value)
{
    $label = splitCustomEmojiLabel($value);
    return $label['text'];
}
function customEmojiLabels($labels = null)
{
    static $map = [];
    if (is_array($labels)) {
        $map = $labels;
    }
    return $map;
}
function restoreCustomEmojiLabel($value)
{
    if (!is_string($value) || $value === '' || stripos($value, '<tg-emoji') !== false) {
        return $value;
    }
    $map = customEmojiLabels();
    return $map[$value] ?? $value;
}
function applyKeyboardLabels($rows, array $labels)
{
    if (!is_array($rows)) {
        return [];
    }
    foreach ($rows as $rowKey => $row) {
        if (!is_array($row)) {
            unset($rows[$rowKey]);
            continue;
        }
        foreach ($row as $btnKey => $button) {
            if (is_array($button) && isset($button['text']) && is_string($button['text']) && isset($labels[$button['text']])) {
                $rows[$rowKey][$btnKey]['text'] = $labels[$button['text']];
            }
        }
    }
    return array_values($rows);
}
function botSettingOn($key)
{
    global $setting;
    return is_array($setting) && (($setting[$key] ?? '1') == '1');
}
function withForceReply($markup)
{
    $wasJson = is_string($markup);
    $arr = $wasJson ? json_decode((string) $markup, true) : $markup;
    if (!is_array($arr) || !botSettingOn('force_reply')) {
        return $markup;
    }
    $arr['force_reply'] = true;
    return $wasJson ? json_encode($arr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $arr;
}
function richMessagesEnabled()
{
    static $cached = null;
    if ($cached === null)
        $cached = botSettingOn('rich_messages');
    return $cached;
}
/**
 * Sends a rich message (markdown format). Returns true when the rich message was
 * delivered; returns false so callers can fall back to the classic message.
 */
function sendRichMarkdown($chat_id, string $markdown, $fallbackText = null, $fallbackMarkup = null, $fallbackParseMode = 'HTML')
{
    if (!richMessagesEnabled()) {
        return false;
    }
    $markdown = trim($markdown);
    if ($markdown === '')
        return false;
    $response = telegram('sendRichMessage', [
        'chat_id' => $chat_id,
        'rich_message' => ['markdown' => $markdown],
    ]);
    if (is_array($response) && ($response['ok'] ?? false)) {
        return true;
    }
    if ($fallbackText !== null) {
        sendmessage($chat_id, $fallbackText, $fallbackMarkup, $fallbackParseMode);
    }
    return false;
}
/**
 * Shows a short-lived ephemeral draft ("generating...") in the chat. The next
 * regular sendMessage by the bot replaces it. Safe to call anywhere - on any
 * API error it silently does nothing.
 */
function startBotDraft($chat_id, $text = '')
{
    if (!richMessagesEnabled() || !is_scalar($chat_id)) {
        return false;
    }
    $response = telegram('sendMessageDraft', [
        'chat_id' => (int) $chat_id,
        'draft_id' => random_int(1, 2000000000),
        'text' => (string) $text,
    ]);
    return is_array($response) && ($response['ok'] ?? false);
}
function languagechange($path_dir = null, string $lang = 'fa')
{
    global $from_id;
    $user_lang = select("user", "*", "id", $from_id);
    $lang = $user_lang ? $user_lang['lang'] : $lang;
    $allowed = ['fa', 'en', 'ar', 'ru', 'zh'];
    if (!in_array($lang, $allowed, true))
        $lang = 'fa';
    $base_dir = $path_dir ?: __DIR__;
    $file = $base_dir . '/lang/' . $lang . '.php';
    if (!file_exists($file)) {
        $lang = 'fa';
        $file = $base_dir . '/lang/fa.php';
    }
    $texts = require $file;
    if (is_array($texts))
        bottext_apply_overrides($texts, $lang);
    return $texts;
}
function bottext_apply_overrides(array &$base, $lang)
{
    $overrideFile = __DIR__ . '/lang/override/' . $lang . '.php';
    if (is_file($overrideFile) && is_array($overrideTexts = include $overrideFile))
        $base = array_replace_recursive($base, $overrideTexts);
    customEmojiLabels([]);
    $row = select("setting", "*", null, null, "select");
    $raw = is_array($row) ? ($row['text_edit'] ?? null) : null;
    if (!is_string($raw) || $raw === '')
        return;
    $map = json_decode($raw, true);
    if (!is_array($map))
        return;
    $langMap = $map[$lang] ?? null;
    if (!is_array($langMap))
        return;
    $emojiLabels = [];
    foreach ($langMap as $group => $pairs) {
        if (!is_array($pairs))
            continue;
        if (!isset($base[$group]) || !is_array($base[$group]))
            $base[$group] = [];
        foreach ($pairs as $k => $v) {
            if (!is_string($v))
                continue;
            $base[$group][$k] = $v;
            foreach ([customEmojiLabelText($v), stripCustomEmojiTags($v)] as $plain) {
                if (is_string($plain) && $plain !== $v && $plain !== '')
                    $emojiLabels[$plain] = $v;
            }
        }
    }
    customEmojiLabels($emojiLabels);
}
function extendMethodKeys()
{
    return ['resetVolumeTime', 'addTimeVolumeNextMonth', 'resetTimeAddVolume', 'resetVolumeAddTime', 'addTimeConvertVolume', 'smartRenew'];
}
function extendMethodLabels()
{
    static $labels = null;
    if ($labels !== null)
        return $labels;
    $labels = [];
    foreach (['fa', 'en', 'ru', 'zh'] as $lang) {
        $file = __DIR__ . '/lang/' . $lang . '.php';
        if (!file_exists($file))
            continue;
        $texts = require $file;
        if (!is_array($texts))
            continue;
        bottext_apply_overrides($texts, $lang);
        foreach (extendMethodKeys() as $key) {
            $label = $texts['keyboard'][$key] ?? null;
            if (is_string($label) && trim($label) !== '')
                $labels[trim($label)] = $key;
        }
    }
    $legacyLabels = [
        'اضافه شدن زمان و تبدیل حجم کل به حجم باقی مانده' => 'addTimeConvertVolume',
        'اضافه شدن زمان و حجم به ماه بعد' => 'addTimeVolumeNextMonth',
        'ریست زمان و اضافه کردن حجم قبلی' => 'resetTimeAddVolume',
        'ریست شدن حجم و اضافه شدن زمان' => 'resetVolumeAddTime',
        'Adding time and converting total volume to remaining volume' => 'addTimeConvertVolume',
        'Adding time and volume to the next month' => 'addTimeVolumeNextMonth',
        'Reset time and add previous volume' => 'resetTimeAddVolume',
        'Reset volume and add time' => 'resetVolumeAddTime',
        'Добавление времени и преобразование общего объёма в остаточный' => 'addTimeConvertVolume',
        'Добавление времени и объёма на следующий месяц' => 'addTimeVolumeNextMonth',
        'Сброс времени и добавление предыдущего объёма' => 'resetTimeAddVolume',
        'Сброс объёма и добавление времени' => 'resetVolumeAddTime',
        '添加时间并将总流量转换为剩余流量' => 'addTimeConvertVolume',
        '将时间和流量添加到下个月' => 'addTimeVolumeNextMonth',
        '重置时间并添加之前的流量' => 'resetTimeAddVolume',
        '重置流量并添加时间' => 'resetVolumeAddTime',
    ];
    $labels += $legacyLabels;
    return $labels;
}
function extendMethodKey($value, $default = 'resetVolumeTime')
{
    $value = is_string($value) ? trim($value) : '';
    if ($value === '')
        return $default;
    if (in_array($value, extendMethodKeys(), true))
        return $value;
    $labels = extendMethodLabels();
    return $labels[$value] ?? $default;
}
function usernameMethodKeys()
{
    return ['usernameSequential', 'numericIdRandom', 'customUsername', 'customUsernameRandom', 'customTextRandom', 'customTextSequential', 'numericIdSequential', 'agentCustomTextSequential'];
}
function usernameMethodLabels()
{
    static $labels = null;
    if ($labels !== null)
        return $labels;
    $labels = [];
    $aliases = [
        'customUsername' => ['users.customusername'],
        'agentCustomTextSequential' => ['keyboard.usernameMethodAgentCustom'],
    ];
    foreach (['fa', 'en', 'ru', 'zh'] as $lang) {
        $file = __DIR__ . '/lang/' . $lang . '.php';
        if (!file_exists($file))
            continue;
        $texts = require $file;
        if (!is_array($texts))
            continue;
        bottext_apply_overrides($texts, $lang);
        foreach (usernameMethodKeys() as $key) {
            $candidates = [
                $texts['keyboard'][$key] ?? null,
                $texts['common']['labels'][$key] ?? null,
            ];
            foreach ($aliases[$key] ?? [] as $alias) {
                [$group, $name] = explode('.', $alias, 2);
                $candidates[] = $texts[$group][$name] ?? null;
            }
            foreach ($candidates as $label) {
                if (is_string($label) && trim($label) !== '')
                    $labels[trim($label)] = $key;
            }
        }
    }
    return $labels;
}
function usernameMethodKey($value, $default = 'numericIdRandom')
{
    $value = is_string($value) ? trim($value) : '';
    if ($value === '')
        return $default;
    if (in_array($value, usernameMethodKeys(), true))
        return $value;
    $labels = usernameMethodLabels();
    return $labels[$value] ?? $default;
}
function generateAuthStr($length = 10)
{
    $characters = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
    $max = strlen($characters) - 1;
    $result = '';
    for ($i = 0; $i < $length; $i++) {
        $result .= $characters[random_int(0, $max)];
    }
    return $result;
}
function createqrcode($contents)
{
    $contents = (string) $contents;
    if ($contents === '') {
        return null;
    }
    if (!mb_check_encoding($contents, 'UTF-8')) {
        $contents = mb_convert_encoding($contents, 'UTF-8', 'UTF-8');
        if ($contents === false || $contents === '') {
            return null;
        }
    }
    $builder = new Builder(
        writer: new PngWriter(),
        writerOptions: [],
        data: $contents,
        encoding: new Encoding('UTF-8'),
        errorCorrectionLevel: ErrorCorrectionLevel::High,
        size: 500,
        margin: 10,
    );

    try {
        return $builder->build();
    } catch (\Throwable $e) {
        error_log('createqrcode failed: ' . $e->getMessage());
        return null;
    }
}
function qrTempPath($filename)
{
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mirzabot_qr';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        $dir = sys_get_temp_dir();
    }
    // Strip any path components to prevent directory traversal via caller-supplied names.
    $filename = basename(str_replace('\\', '/', (string) $filename));
    if ($filename === '' || $filename === '.' || $filename === '..') {
        $filename = 'qr.png';
    }
    return rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $filename;
}
function sanitize_recursive(array $data): array
{
    $sanitized_data = [];
    foreach ($data as $key => $value) {
        $sanitized_key = htmlspecialchars($key, ENT_QUOTES, 'UTF-8');
        if (is_array($value)) {
            $sanitized_data[$sanitized_key] = sanitize_recursive($value);
        } elseif (is_string($value)) {
            $sanitized_data[$sanitized_key] = htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        } elseif (is_int($value)) {
            $sanitized_data[$sanitized_key] = filter_var($value, FILTER_SANITIZE_NUMBER_INT);
        } elseif (is_float($value)) {
            $sanitized_data[$sanitized_key] = filter_var($value, FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
        } elseif (is_bool($value) || is_null($value)) {
            $sanitized_data[$sanitized_key] = $value;
        } else {
            $sanitized_data[$sanitized_key] = $value;
        }
    }
    return $sanitized_data;
}

function check_active_btn($keyboard, $text_var)
{
    $decoded = is_string($keyboard) ? json_decode($keyboard, true) : null;
    if (!is_array($decoded) || !isset($decoded['keyboard']) || !is_array($decoded['keyboard'])) {
        return false;
    }
    $trace_keyboard = $decoded['keyboard'];
    $status = false;
    foreach ($trace_keyboard as $key => $callback_set) {
        if (!is_array($callback_set)) {
            continue;
        }
        foreach ($callback_set as $keyboard_key => $button) {
            if (is_array($button) && ($button['text'] ?? null) == $text_var) {
                $status = true;
                break;
            }
        }
    }
    return $status;
}
function deleteFolder($folderPath)
{
    if (!is_dir($folderPath))
        return false;

    $files = array_diff(scandir($folderPath), ['.', '..']);

    foreach ($files as $file) {
        $filePath = $folderPath . DIRECTORY_SEPARATOR . $file;
        if (is_dir($filePath)) {
            deleteFolder($filePath);
        } else {
            unlink($filePath);
        }
    }

    return rmdir($folderPath);
}
function isBase64($string)
{
    if (base64_encode(base64_decode($string, true)) === $string) {
        return true;
    }
    return false;
}
function trackUserAction($id_user, string $kind, string $value, ?string $label = null): void
{
    global $pdo;
    $id_user = trim((string) $id_user);
    $value = trim($value);
    if ($id_user === '' || $value === '') {
        return;
    }
    try {
        $stmt = $pdo->prepare("INSERT INTO user_action_stats (id_user, kind, value, label, counter, last_used) VALUES (?, ?, ?, ?, 1, ?) ON DUPLICATE KEY UPDATE counter = counter + 1, label = COALESCE(VALUES(label), label), last_used = VALUES(last_used)");
        $stmt->execute([
            mb_substr($id_user, 0, 200, 'UTF-8'),
            mb_substr($kind, 0, 50, 'UTF-8'),
            mb_substr($value, 0, 200, 'UTF-8'),
            $label === null || trim($label) === '' ? null : mb_substr(trim($label), 0, 300, 'UTF-8'),
            date('Y/m/d H:i:s'),
        ]);
        unset($GLOBALS['mirza_action_counts'][$id_user . '|' . $kind]);
    } catch (Exception $e) {
    }
}

function userActionCounts($id_user, string $kind): array
{
    global $pdo;
    $id_user = trim((string) $id_user);
    if ($id_user === '') {
        return [];
    }
    $cacheKey = $id_user . '|' . $kind;
    if (isset($GLOBALS['mirza_action_counts'][$cacheKey])) {
        return $GLOBALS['mirza_action_counts'][$cacheKey];
    }
    $counts = [];
    try {
        $stmt = $pdo->prepare("SELECT value, counter FROM user_action_stats WHERE id_user = ? AND kind = ?");
        $stmt->execute([$id_user, mb_substr($kind, 0, 50, 'UTF-8')]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $counts[(string) $row['value']] = (int) $row['counter'];
        }
    } catch (Exception $e) {
    }
    $GLOBALS['mirza_action_counts'][$cacheKey] = $counts;
    return $counts;
}

function topUserAction($id_user, string $kind): ?array
{
    global $pdo;
    $id_user = trim((string) $id_user);
    if ($id_user === '') {
        return null;
    }
    try {
        $stmt = $pdo->prepare("SELECT value, label, counter FROM user_action_stats WHERE id_user = ? AND kind = ? ORDER BY counter DESC, last_used DESC LIMIT 1");
        $stmt->execute([$id_user, mb_substr($kind, 0, 50, 'UTF-8')]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    } catch (Exception $e) {
        return null;
    }
}

function sortByUserPreference(array $rows, array $counts, string $column): array
{
    if ($counts === [] || count($rows) < 2) {
        return $rows;
    }
    $indexed = [];
    foreach ($rows as $row) {
        $indexed[] = ['row' => $row, 'count' => $counts[(string) ($row[$column] ?? '')] ?? 0];
    }
    usort($indexed, static fn ($a, $b) => $b['count'] <=> $a['count']);
    return array_column($indexed, 'row');
}

function favoriteActionValue($id_user, string $kind): ?string
{
    $top = topUserAction($id_user, $kind);
    // Only surface a suggestion once the user has actually repeated it -
    // a single tap must not win the "most used" slot.
    if ($top === null || (int) ($top['counter'] ?? 0) < 2) {
        return null;
    }
    return (string) $top['value'];
}

function storeDeliveredMessage($response, $invoice_id){
    $messageId = is_array($response) ? ($response['result']['message_id'] ?? null) : null;
    if ($invoice_id === null || !is_array($response) || ($response['ok'] ?? false) === false || $messageId === null || !ctype_digit((string) $messageId)) {
        return;
    }
    update("invoice", "delivered_message_id", (string) $messageId, "id_invoice", $invoice_id);
}

function autoExtendSpecLabel($spec, $invoice, $textbotlang): string
{
    if (is_array($spec) && !empty($spec['code_product'])) {
        $label = (string) ($spec['name_product'] ?? $spec['code_product']);
    } elseif (is_array($spec) && isset($spec['volume'])) {
        $label = $spec['volume'] . 'G / ' . (int) ($spec['days'] ?? 0) . 'd';
    } else {
        $label = (string) ($textbotlang['users']['extend']['autoRenewCurrentSpec'] ?? '');
    }
    if (is_array($spec) && (int) ($spec['price_lock'] ?? 0) === 0) {
        $locked = (string) ($textbotlang['users']['extend']['autoRenewLockedLabel'] ?? 'current price or lower');
        $label .= $label !== '' ? ' ' . $locked : $locked;
    }
    return $label;
}

function startAutoExtendSpecCapture($from_id, $nameloc, $marzban, $user, $textbotlang, $backuser): void
{
    $id_invoice = $nameloc['id_invoice'];
    $isCustom = autoExtendCustomVolumeService($nameloc, $textbotlang);
    savedata("clear", "id_invoice", $id_invoice);
    if ($isCustom) {
        $pricePerGb = json_decode((string) $marzban['pricecustomvolume'], true)[$user['agent']] ?? 0;
        $mainvolume = json_decode((string) $marzban['mainvolume'], true)[$user['agent']] ?? 1;
        $maxvolume = json_decode((string) $marzban['maxvolume'], true)[$user['agent']] ?? 0;
        sendmessage($from_id, sprintf($textbotlang['users']['sell']['customVolumePrompt2'], $pricePerGb, $mainvolume, $maxvolume), withForceReply($backuser), 'html');
        step('autoext_volume', $from_id);
        return;
    }
    $monthkeyboard = keyboardTimeCategory($marzban['name_panel'], $user['agent'], "autoexttime_", "product_$id_invoice", false, false, favoriteActionValue($from_id, 'duration'), '_' . $id_invoice);
    sendmessage($from_id, $textbotlang['users']['sell']['selectDuration'], $monthkeyboard, 'html');
}

function promptAutoExtendPricePolicy($from_id, $nameloc, $user, array $spec, $specPrice, $textbotlang): void
{
    $id_invoice = $nameloc['id_invoice'];
    savedata("save", "id_invoice", $id_invoice);
    savedata("save", "autoext_spec", json_encode($spec, JSON_UNESCAPED_UNICODE));
    savedata("save", "autoext_price", (int) round((float) $specPrice));
    $keyboard = json_encode(['inline_keyboard' => [
        [['text' => $textbotlang['users']['extend']['autoRenewPriceYes'] ?? 'Yes, renew at any price', 'callback_data' => "autoextprice_1_" . $id_invoice]],
        [['text' => $textbotlang['users']['extend']['autoRenewPriceNo'] ?? 'No, only at current price or lower', 'callback_data' => "autoextprice_0_" . $id_invoice]],
        [['text' => $textbotlang['users']['status']['backservice'] ?? 'back', 'callback_data' => "product_" . $id_invoice]],
    ]]);
    sendmessage($from_id, $textbotlang['users']['extend']['autoRenewPriceAsk'] ?? 'If the price of this service goes up later, should auto-renewal still run?', $keyboard, 'html');
}

function promptAutoExtendRetries($from_id, $nameloc, $textbotlang): void
{
    $id_invoice = $nameloc['id_invoice'];
    $extend = $textbotlang['users']['extend'];
    $optionLabel = static function (int $count) use ($extend): string {
        $label = strtr($extend['autoRenewRetriesOption'] ?? '{count}', ['{count}' => (string) $count]);
        if ($count === 1) {
            $label .= $extend['autoRenewRetriesDefault'] ?? '';
        }
        return $label;
    };
    $keyboard = json_encode(['inline_keyboard' => [
        [['text' => $optionLabel(0), 'callback_data' => 'autoextretry_0_' . $id_invoice]],
        [['text' => $optionLabel(1), 'callback_data' => 'autoextretry_1_' . $id_invoice]],
        [['text' => $optionLabel(2), 'callback_data' => 'autoextretry_2_' . $id_invoice]],
        [['text' => $textbotlang['users']['status']['backservice'] ?? 'back', 'callback_data' => 'product_' . $id_invoice]],
    ]]);
    sendmessage($from_id, $extend['autoRenewRetriesAsk'] ?? 'How many retries on error?', $keyboard, 'html');
}

function finalizeAutoExtendSpec($from_id, $nameloc, $user, array $spec, $specPrice, bool $renewAtAnyPrice, $textbotlang, int $retries = 1): void
{
    $price = (int) round((float) $specPrice);
    saveAutoExtendSpec((string) $nameloc['id_invoice'], $spec, $price, $renewAtAnyPrice, $retries, (string) $user['id']);
    // saveAutoExtendSpec() owns the stored shape; rebuild it locally for the label.
    $spec['price_lock'] = $renewAtAnyPrice ? 1 : 0;
    $spec['price'] = $price;
    $label = autoExtendSpecLabel($spec, $nameloc, $textbotlang);
    $backToService = json_encode([
        'inline_keyboard' => [
            [['text' => $textbotlang['users']['status']['backservice'], 'callback_data' => "product_" . $nameloc['id_invoice']]],
        ]
    ]);
    $message = strtr($textbotlang['users']['extend']['autoRenewSpecOn'], [
        '{username}' => $nameloc['username'],
        '{spec}' => $label,
        '{price}' => number_format((float) $price, 0),
    ]);
    if (!$renewAtAnyPrice) {
        $message .= ' ' . strtr($textbotlang['users']['extend']['autoRenewPriceLockNote'] ?? '', ['{price}' => number_format((float) $price, 0)]);
    }
    $message .= ' ' . strtr($textbotlang['users']['extend']['autoRenewRetriesNote'] ?? '', ['{count}' => (string) $retries]);
    sendmessage($from_id, $message, $backToService, 'html');
    step('home', $from_id);
}

/**
 * Start a fresh auto-renew retry episode after a successful manual renewal.
 *
 * Guarded on the columns being present in the already-selected invoice row:
 * update() would otherwise lazily create them on old installs (migration 021
 * owns attempts/last schema; migration 030 owns auto_extend_tech_started_at/
 * auto_extend_next_retry_at). auto_extend_last_attempt is INT NOT NULL, so 0 is
 * the cleared marker - the retry window treats it exactly like NULL.
 */
function resetAutoExtendRetryBudget($idInvoice, $invoiceRow): void
{
    if (!is_array($invoiceRow) || $idInvoice === null || (string) $idInvoice === '') {
        return;
    }
    if (array_key_exists('auto_extend_attempts', $invoiceRow)) {
        update("invoice", "auto_extend_attempts", "0", "id_invoice", $idInvoice);
    }
    if (array_key_exists('auto_extend_last_attempt', $invoiceRow)) {
        update("invoice", "auto_extend_last_attempt", "0", "id_invoice", $idInvoice);
    }
    if (array_key_exists('auto_extend_tech_started_at', $invoiceRow)) {
        update("invoice", "auto_extend_tech_started_at", "0", "id_invoice", $idInvoice);
    }
    if (array_key_exists('auto_extend_next_retry_at', $invoiceRow)) {
        update("invoice", "auto_extend_next_retry_at", "0", "id_invoice", $idInvoice);
    }
}

/**
 * Whether an invoice is a custom-volume service. The stable product code wins;
 * legacy rows are matched on the custom sell labels.
 */
function autoExtendCustomVolumeService(array $invoice, array $labels): bool
{
    $code = trim((string) ($invoice['code_product'] ?? ''));
    if (in_array($code, ['customvolume', 'custom_volume'], true)) {
        return true;
    }
    $name = (string) ($invoice['name_product'] ?? '');
    return $name === (string) ($labels['users']['customSellVolume']['btnVolume'] ?? '')
        || $name === (string) ($labels['users']['customSellVolume']['btnService'] ?? '');
}

/**
 * Persist an auto-renew reservation: spec (with price lock + price), retry
 * budget, a fresh attempt counter and the enabled flag. Sends no message.
 */
function saveAutoExtendSpec(string $idInvoice, array $spec, int $price, bool $renewAtAnyPrice, int $retries, string $ownerId): void
{
    $retries = in_array($retries, [0, 1, 2], true) ? $retries : AUTOEXTEND_DEFAULT_RETRIES;
    $spec['price_lock'] = $renewAtAnyPrice ? 1 : 0;
    $spec['price'] = $price;
    // Every final write is pinned to the verified owner as well as the invoice
    // token, so a stale/forged id can never reserve renewals on another row.
    update("invoice", "auto_extend_spec", json_encode($spec, JSON_UNESCAPED_UNICODE), "id_invoice", $idInvoice, "id_user", $ownerId);
    update("invoice", "auto_extend_retries", (string) $retries, "id_invoice", $idInvoice, "id_user", $ownerId);
    update("invoice", "auto_extend_attempts", "0", "id_invoice", $idInvoice, "id_user", $ownerId);
    update("invoice", "auto_extend_tech_started_at", "0", "id_invoice", $idInvoice, "id_user", $ownerId);
    update("invoice", "auto_extend_next_retry_at", "0", "id_invoice", $idInvoice, "id_user", $ownerId);
    update("invoice", "auto_extend", "1", "id_invoice", $idInvoice, "id_user", $ownerId);
    clearSelectCache('invoice');
}

/**
 * Why auto-renew cannot be offered for this invoice, or null when it can.
 * Shared by the bot wizard and the mini app; the mini app never surfaces
 * panel_missing (it 404s a missing panel first).
 */
function autoExtendUnsupportedReason(array $invoice, ?array $panel, array $labels): ?string
{
    if (!$panel) {
        return 'panel_missing';
    }
    if (in_array((string) ($panel['type'] ?? ''), ['ibsng', 'mikrotik', 'Manualsale'], true)) {
        return 'unsupported_type';
    }
    if ((string) ($panel['status_extend'] ?? '') === 'off_extend') {
        return 'extend_off';
    }
    $name = (string) ($invoice['name_product'] ?? '');
    if ($name === (string) ($labels['common']['labels']['testServiceName'] ?? '')
        || $name === (string) ($labels['common']['labels']['testServiceFn'] ?? '')) {
        return 'test_service';
    }
    return null;
}

/** Forced removal must not race an enabled auto-renew reservation. */
function autoRenewBlocksForcedRemoval(array $invoice): bool
{
    return (string) ($invoice['auto_extend'] ?? '0') === '1';
}
function sendMessageService($panel_info, $config, $sub_link, $username_service, $reply_markup, $caption, $invoice_id, $user_id = null, $image = 'images.jpg', $wireguard = [])
{
    global $setting, $from_id, $textbotlang;
    if (!check_active_btn($setting['keyboardmain'], "text_help"))
        $reply_markup = null;
    $user_id = $user_id == null ? $from_id : $user_id;
    if (isTelegramChatIdEmpty($user_id)) {
        return;
    }
    $STATUS_SEND_MESSAGE_PHOTO = $panel_info['config'] == "onconfig" && (is_array($config) ? count($config) : 0) != 1 ? false : true;
    $out_put_qrcode = "";
    if ($panel_info['sublink'] == "onsublink" && $panel_info['config']) {
        $out_put_qrcode = $sub_link;
    } elseif ($panel_info['sublink'] == "onsublink") {
        $out_put_qrcode = $sub_link;
    } elseif ($panel_info['config'] == "onconfig") {
        $out_put_qrcode = $config[0];
    }
    if ($STATUS_SEND_MESSAGE_PHOTO) {
        if ($panel_info['type'] == "WGDashboard") {
            $urlimage = qrTempPath("{$panel_info['inboundid']}_{$invoice_id}.conf");
        if (@file_put_contents($urlimage, $sub_link) === false) {
            $response = sendmessage($user_id, $caption, $reply_markup, 'HTML');
            storeDeliveredMessage($response, $invoice_id);
        } else {
            $response = telegram('senddocument', [
                'chat_id' => $user_id,
                'document' => new CURLFile($urlimage),
                'reply_markup' => $reply_markup,
                'caption' => $caption,
                'parse_mode' => "HTML",
            ]);
            storeDeliveredMessage($response, $invoice_id);
            @unlink($urlimage);
        }
        } else {
            $urlimage = qrTempPath("$user_id$invoice_id.png");
            $qrCode = createqrcode($out_put_qrcode);
            $photoSent = false;
            if ($qrCode !== null && @file_put_contents($urlimage, $qrCode->getString()) !== false) {
                addBackgroundImage($urlimage, $qrCode, $image);
                $response = telegram('sendphoto', [
                    'chat_id' => $user_id,
                    'photo' => new CURLFile($urlimage),
                    'reply_markup' => $reply_markup,
                    'caption' => $caption,
                    'parse_mode' => "HTML",
                ]);
                $photoSent = is_array($response) && !empty($response['ok']);
                if ($photoSent) {
                    storeDeliveredMessage($response, $invoice_id);
                }
                @unlink($urlimage);
            }
            if (!$photoSent) {
                $response = sendmessage($user_id, $caption, $reply_markup, 'HTML');
                storeDeliveredMessage($response, $invoice_id);
            }
        }
    } else {
        $response = sendmessage($user_id, $caption, $reply_markup, 'HTML');
        storeDeliveredMessage($response, $invoice_id);
    }
    if ($panel_info['config'] == "onconfig" && $setting['status_keyboard_config'] == "1") {
        if (is_array($config) && count($config) > 0) {
            $configMarkup = keyboard_config($config, $invoice_id, false);
            $richSent = false;
            if (richMessagesEnabled()) {
                $configRows = [];
                foreach ($config as $configUrl) {
                    if (!is_string($configUrl) || trim($configUrl) === '') {
                        continue;
                    }
                    $configRows[] = '<code>' . htmlspecialchars(trim($configUrl), ENT_QUOTES) . '</code>';
                }
                if ($configRows !== []) {
                    $hintTitle = $textbotlang['users']['status']['getConfigHint'];
                    $copyButtons = [];
                    $copyIndex = 1;
                    foreach ($config as $configUrl) {
                        if (!is_string($configUrl) || trim($configUrl) === '') {
                            continue;
                        }
                        $copyButtons[] = '<tg-button type="copy_text" text="' . htmlspecialchars(trim($configUrl), ENT_QUOTES) . '">âœ… ' . $copyIndex++ . '</tg-button>';
                    }
                    $richCard = '<details open><summary>' . htmlspecialchars($hintTitle, ENT_QUOTES) . '</summary>'
                        . '<ul><li>' . implode('</li><li>', $configRows) . '</li></ul>'
                        . '</details>';
                    if ($copyButtons !== []) {
                        $richCard .= '<p>' . implode(' ', $copyButtons) . '</p>';
                    }
                    $richResponse = telegram('sendRichMessage', [
                        'chat_id' => $user_id,
                        'rich_message' => ['html' => $richCard],
                        'reply_markup' => $configMarkup,
                    ]);
                    $richSent = is_array($richResponse) && ($richResponse['ok'] ?? false);
                }
            }
            if (!$richSent) {
                sendmessage($user_id, $textbotlang['users']['status']['getConfigHint'], $configMarkup, 'HTML');
            }
        }
    }
    sendWireguardFiles($user_id, $wireguard, $username_service);
}
function sendWireguardFiles($user_id, $links, $username)
{
    global $textbotlang;
    if (!is_array($links)) {
        return;
    }
    $wireguardLinks = array_values(array_filter($links, fn($link) => is_string($link) && stripos(trim($link), 'wireguard://') === 0));
    foreach ($wireguardLinks as $index => $link) {
        [$main] = explode('#', substr(trim($link), strlen('wireguard://')), 2);
        [$auth, $queryString] = array_pad(explode('?', $main, 2), 2, '');
        $at = strrpos($auth, '@');
        $endpoint = rtrim(substr($auth, $at === false ? 0 : $at + 1), '/');
        parse_str(str_replace('+', '%2B', $queryString), $rawQuery);
        $query = [];
        foreach ($rawQuery as $key => $value) {
            $query[strtolower(str_replace(['_', '-'], '', $key))] = is_array($value) ? reset($value) : $value;
        }
        $privateKey = $at === false ? ($query['privatekey'] ?? '') : rawurldecode(substr($auth, 0, $at));
        $publicKey = $query['publickey'] ?? ($query['peerpublickey'] ?? '');
        if ($endpoint === '' || $privateKey === '' || $publicKey === '') {
            continue;
        }
        $conf = "[Interface]\nPrivateKey = $privateKey\n";
        $conf .= !empty($query['address']) ? "Address = {$query['address']}\n" : "";
        $conf .= !empty($query['dns']) ? "DNS = {$query['dns']}\n" : "";
        $conf .= !empty($query['mtu']) ? "MTU = {$query['mtu']}\n" : "";
        $conf .= "\n[Peer]\nPublicKey = $publicKey\n";
        $conf .= !empty($query['presharedkey']) ? "PresharedKey = {$query['presharedkey']}\n" : "";
        $conf .= "AllowedIPs = " . ($query['allowedips'] ?? '0.0.0.0/0, ::/0') . "\n";
        $conf .= "Endpoint = $endpoint\n";
        $conf .= "PersistentKeepalive = " . ($query['keepalive'] ?? ($query['persistentkeepalive'] ?? '25')) . "\n";
        $fileName = (substr(preg_replace('/[^A-Za-z0-9_-]/', '', (string) $username), 0, 12) ?: 'wireguard') . (count($wireguardLinks) > 1 ? "_" . ($index + 1) : "") . ".conf";
        $filePath = qrTempPath(bin2hex(random_bytes(6)) . ".conf");
        if (@file_put_contents($filePath, $conf) === false) {
            continue;
        }
        telegram('sendDocument', [
            'chat_id' => $user_id,
            'document' => new CURLFile($filePath, 'text/plain', $fileName),
            'caption' => $textbotlang['users']['status']['wireguardFile'],
        ]);
        @unlink($filePath);
    }
}
function isValidInvitationCode($setting, $fromId, $verfy_status)
{
    global $textbotlang;

    if ($setting['verifybucodeuser'] == "onverify" && $verfy_status != 1) {
        sendmessage($fromId, $textbotlang['users']['account']['verified'], null, 'html');
        update("user", "verify", "1", "id", $fromId);
        update("user", "cardpayment", "1", "id", $fromId);
    }
}
function createPayZarinpal($price, $order_id)
{
    global $domainhosts;
    $marchent_zarinpal = select("PaySetting", "ValuePay", "NamePay", "merchant_zarinpal", "select")['ValuePay'];
    $curl = curl_init();
    curl_setopt_array($curl, array(
        CURLOPT_URL => 'https://payment.zarinpal.com/pg/v4/payment/request.json',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 0,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => array(
            'Content-Type: application/json',
            'Accept: application/json'
        ),
    ));
    curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode([
        "merchant_id" => $marchent_zarinpal,
        "currency" => "IRT",
        "amount" => $price,
        "callback_url" => "https://$domainhosts/payment/zarinpal.php",
        "description" => $order_id,
        "metadata" => array(
            "order_id" => $order_id
        )
    ]));
    $response = curl_exec($curl);
    curl_close($curl);
    return json_decode($response, true);
}
function createPayVariza($price, $order_id)
{
    global $domainhosts;
    $api_token = trim((string) getPaySettingValue('variza_api_token', ''));
    if ($api_token === '' || $api_token === '0') {
        return ['error' => 'variza_api_token not set'];
    }
    $curl = curl_init();
    curl_setopt_array($curl, [
        CURLOPT_URL => 'https://variza.ir/api/v1/pay',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Bearer ' . $api_token,
        ],
        CURLOPT_POSTFIELDS => json_encode([
            'amount' => (int) $price,
            'return_url' => 'https://' . $domainhosts . '/payment/variza.php?order=' . $order_id,
            'title' => 'Order ' . $order_id,
            'expires_in' => '1h',
        ], JSON_UNESCAPED_UNICODE),
    ]);
    $response = curl_exec($curl);
    if ($response === false) {
        $err = curl_error($curl);
        curl_close($curl);
        return ['error' => 'curl: ' . $err];
    }
    $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    $decoded = json_decode($response, true);
    if (!is_array($decoded)) {
        return ['error' => 'invalid json', 'raw' => $response, 'http_code' => $httpCode];
    }
    if ($httpCode < 200 || $httpCode >= 300) {
        return ['error' => 'http ' . $httpCode, 'raw' => $response, 'decoded' => $decoded, 'http_code' => $httpCode];
    }
    return $decoded;
}
function createPayaqayepardakht($price, $order_id)
{
    global $domainhosts;
    $merchant_aqayepardakht = select("PaySetting", "ValuePay", "NamePay", "merchant_id_aqayepardakht", "select")['ValuePay'];
    $curl = curl_init();
    curl_setopt_array($curl, array(
        CURLOPT_URL => 'https://panel.aqayepardakht.ir/api/v2/create',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 0,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => array(
            'Content-Type: application/json',
            'Accept: application/json'
        ),
    ));
    curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode([
        'pin' => $merchant_aqayepardakht,
        'amount' => $price,
        'callback' => $domainhosts . "/payment/aqayepardakht.php",
        'invoice_id' => $order_id,
    ]));
    $response = curl_exec($curl);
    curl_close($curl);
    return json_decode($response, true);
}
function parseConfigs($input)
{
    $lines = explode("\n", $input);
    $configs = [];

    $currentName = null;
    $currentData = [];

    foreach ($lines as $line) {
        $line = trim($line);

        if (strpos($line, '#') === 0) {
            if ($currentName && $currentData) {
                $configs[] = [
                    'name' => $currentName,
                    'config' => implode("\n", $currentData)
                ];
            }
            $currentName = trim(substr($line, 1));
            $currentData = [];
        } else {
            if ($line !== '') {
                $currentData[] = $line;
            }
        }
    }
    if ($currentName && $currentData) {
        $configs[] = [
            'name' => $currentName,
            'config' => implode("\n", $currentData)
        ];
    }

    return $configs;
}

function mirzaRemoveInstallerPath($path)
{
    if (is_link($path) || is_file($path)) {
        return @unlink($path);
    }
    if (!is_dir($path)) {
        return true;
    }

    $entries = @scandir($path);
    if ($entries === false) {
        return false;
    }

    $removed = true;
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $removed = mirzaRemoveInstallerPath($path . '/' . $entry) && $removed;
    }

    return @rmdir($path) && $removed;
}

function mirzaInstallerNoticeTexts()
{
    global $textbotlang;
    $lang = is_array($textbotlang) && !empty($textbotlang) ? $textbotlang : null;
    if ($lang === null) {
        $lang = @include __DIR__ . '/lang/fa.php';
    }
    $notice = is_array($lang) ? ($lang['Admin']['installerNotice'] ?? null) : null;
    return [
        'user' => $notice['user'] ?? 'The bot is temporarily unavailable. Please try again later.',
        'admin' => $notice['admin'] ?? 'The install folder still exists on the server and the bot could not remove it. Delete it manually to bring the bot back.',
    ];
}

function mirzaShouldAlertInstallerAdmin($cooldown = 3600)
{
    $cacheDir = __DIR__ . '/storage/cache';
    if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0775, true) && !is_dir($cacheDir)) {
        return true;
    }
    $marker = $cacheDir . '/installer_notice';
    $last = @file_get_contents($marker);
    if ($last !== false && (time() - intval($last)) < $cooldown) {
        return false;
    }
    @file_put_contents($marker, (string) time());
    return true;
}

function mirzaNotifyInstallerBlocked()
{
    global $from_id, $adminnumber;
    if (!function_exists('sendmessage')) {
        return;
    }
    $texts = mirzaInstallerNoticeTexts();
    $adminId = isset($adminnumber) ? trim((string) $adminnumber) : '';
    $userId = isset($from_id) ? trim((string) $from_id) : '';
    $userIsAdmin = $adminId !== '' && $userId === $adminId;
    if ($userId !== '' && !isTelegramChatIdEmpty($userId)) {
        sendmessage($userId, $userIsAdmin ? $texts['admin'] : $texts['user'], null, 'HTML');
    }
    if (!$userIsAdmin && $adminId !== '' && mirzaShouldAlertInstallerAdmin()) {
        sendmessage($adminId, $texts['admin'], null, 'HTML');
    }
}

function mirzaStopForInstaller($message)
{
    error_log($message);
    mirzaNotifyInstallerBlocked();
    if (!headers_sent()) {
        http_response_code(200);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo $message;
    exit;
}

function mirzaEnsureInstallerRemoved()
{
    $installerDirectory = __DIR__ . '/install';
    if (!is_dir($installerDirectory)) {
        return;
    }

    if (!mirzaRemoveInstallerPath($installerDirectory)) {
        mirzaStopForInstaller('Install folder still exists and could not be removed automatically; delete it manually to enable the bot.');
    }
}

function mirzaReportCriticalError(string $context, string $message, string $file = '', int $line = 0): void
{
    static $alreadyReported = [];
    $summary = trim($message) . ($file !== '' ? ' @ ' . basename($file) . ':' . $line : '');
    error_log('MIRZABOT CRITICAL [' . $context . '] ' . $summary);
    $reportKey = md5($context . '|' . $summary);
    if (isset($alreadyReported[$reportKey])) {
        return;
    }
    $alreadyReported[$reportKey] = true;
    try {
        global $pdo, $setting;
        if (!($pdo instanceof PDO)) {
            return;
        }
        if (!is_array($setting)) {
            $setting = select('setting', '*');
        }
        $channel = is_array($setting) ? (string) ($setting['Channel_Report'] ?? '') : '';
        if ($channel === '') {
            return;
        }
        $topic = select('topicid', 'idreport', 'report', 'errorreport', 'select');
        $thread = is_array($topic) ? ($topic['idreport'] ?? null) : null;
        $request = $_SERVER['REQUEST_URI'] ?? (PHP_SAPI === 'cli' ? 'cli' : '');
        $text = "!! <b>Unexpected error</b>\n"
            . 'Context: ' . htmlspecialchars($context, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\n"
            . 'Message: ' . htmlspecialchars($summary, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\n"
            . 'Request: ' . htmlspecialchars((string) $request, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $payload = [
            'chat_id' => $channel,
            'text' => $text,
            'parse_mode' => 'HTML',
        ];
        if ($thread !== null && $thread !== '' && $thread !== 0) {
            $payload['message_thread_id'] = $thread;
        }
        telegram('sendmessage', $payload);
    } catch (\Throwable $ignored) {
    }
}

function mirzaReportPaymentFailure(string $gateway, $orderId, \Throwable $error): void
{
    mirzaReportCriticalError(
        'payment:' . $gateway . ' order=' . $orderId . ' (PAID BUT NOT DELIVERED - manual review needed)',
        get_class($error) . ': ' . $error->getMessage(),
        $error->getFile(),
        $error->getLine()
    );
}

function mirzaMarkPaymentRefunded($orderId): void
{
    try {
        $refundedAt = (new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran')))->format('Y/m/d H:i:s');
        update('Payment_report', 'refunded_at', $refundedAt, 'id_order', $orderId);
    } catch (\Throwable $e) {
        error_log('Could not mark payment ' . $orderId . ' as refunded: ' . $e->getMessage());
    }
}

function mirzaPaymentWasRefunded($orderId): bool
{
    if ($orderId === null || $orderId === '') {
        return false;
    }
    $row = select('Payment_report', 'refunded_at', 'id_order', $orderId, 'select');
    return is_array($row) && !empty($row['refunded_at']);
}

function mirzaPaymentFailurePage(string $title = '', string $message = '', $orderId = ''): void
{
    if (!headers_sent()) {
        http_response_code(200);
        header('Content-Type: text/html; charset=utf-8');
    }
    if ($title === '') {
        $title = 'پرداخت دریافت شد / Payment received';
    }
    if ($message === '') {
        $message = 'مبلغ از حساب شما کسر شد اما تحویل سرویس با خطا مواجه شد. مبلغ به کیف پول شما بازگردانده می‌شود و پشتیبانی در جریان است.'
            . ' Your payment was received but delivery failed. The amount will be refunded to your wallet and support has been notified.';
    }
    $e = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . $e($title) . '</title><style>'
        . 'body{font-family:Tahoma,Arial,sans-serif;background:#f2f2f2;margin:0;padding:20px;display:flex;'
        . 'justify-content:center;align-items:center;min-height:100vh}'
        . '.b{background:#fff;border-radius:8px;max-width:540px;box-shadow:0 2px 10px rgba(0,0,0,.1);'
        . 'padding:32px;text-align:center}h1{color:#b45309;font-size:20px;margin:0 0 14px}'
        . 'p{color:#555;line-height:1.9;margin:0 0 8px}.id{color:#999;font-size:13px}'
        . '</style></head><body><div class="b"><h1>' . $e($title) . '</h1><p>' . $e($message) . '</p>'
        . ($orderId !== '' ? '<p class="id">#' . $e($orderId) . '</p>' : '')
        . '</div></body></html>';
    exit;
}

function mirzaRegisterFatalReporter(string $context): void
{
    static $registered = false;
    if ($registered) {
        return;
    }
    $registered = true;
    set_exception_handler(static function (\Throwable $error) use ($context): void {
        mirzaReportCriticalError($context, get_class($error) . ': ' . $error->getMessage(), $error->getFile(), $error->getLine());
    });
    register_shutdown_function(static function () use ($context): void {
        $error = error_get_last();
        if (!is_array($error)) {
            return;
        }
        $fatalTypes = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;
        if (($error['type'] & $fatalTypes) === 0) {
            return;
        }
        mirzaReportCriticalError($context, (string) $error['message'], (string) ($error['file'] ?? ''), (int) ($error['line'] ?? 0));
    });
}

// â”€â”€ Smart messaging rules (segmented / scheduled outreach) â”€â”€â”€â”€â”€â”€â”€â”€â”€
function smart_rule_frequency_seconds(string $frequency): int
{
    switch ($frequency) {
        case 'daily':
            return 86400;
        case 'weekly':
            return 7 * 86400;
        case 'monthly':
            return 30 * 86400;
        case 'once':
        default:
            return PHP_INT_MAX;
    }
}

function smart_rule_segments(): array
{
    return [
        'newuser', 'away', 'active', 'power', 'expiring',
        'expired', 'balance', 'all', 'customer', 'nonecustomer',
    ];
}

function smart_segment_query(string $segment, int $param, array &$params): string
{
    switch ($segment) {
        case 'newuser':
            // Registered but has not really used the bot: no purchases, barely any conversation.
            return "u.User_Status = 'Active' AND NOT EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = u.id) AND (u.message_count IS NULL OR u.message_count IN ('0', '1'))";
        case 'away':
            $days = max(1, $param ?: 7);
            $params[':sm_cut'] = time() - $days * 86400;
            return "u.User_Status = 'Active' AND u.last_message_time <> '0' AND u.last_message_time < :sm_cut";
        case 'active':
            $days = max(1, $param ?: 7);
            $params[':sm_cut'] = time() - $days * 86400;
            return "u.User_Status = 'Active' AND u.last_message_time >= :sm_cut";
        case 'power':
            $params[':sm_thr'] = max(1, $param ?: 3);
            return "u.User_Status = 'Active' AND (SELECT COUNT(*) FROM invoice i WHERE i.id_user = u.id) >= :sm_thr";
        case 'expiring':
            return "u.User_Status = 'Active' AND EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = u.id AND i.Status = 'sendedwarn')";
        case 'expired':
            return "u.User_Status = 'Active' AND EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = u.id AND i.Status IN ('end_of_time', 'end_of_volume')) AND NOT EXISTS (SELECT 1 FROM invoice i2 WHERE i2.id_user = u.id AND i2.Status IN ('active', 'send_on_hold', 'sendedwarn'))";
        case 'balance':
            return "u.User_Status = 'Active' AND u.Balance > 0";
        case 'customer':
            return "u.User_Status = 'Active' AND EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = u.id)";
        case 'nonecustomer':
            return "u.User_Status = 'Active' AND NOT EXISTS (SELECT 1 FROM invoice i WHERE i.id_user = u.id)";
        case 'all':
        default:
            return "u.User_Status = 'Active'";
    }
}

function smart_segment_users(string $segment, int $param, int $limit = 500): array
{
    global $pdo;
    $params = [];
    $where = smart_segment_query($segment, $param, $params);
    $params[':lim'] = $limit;
    $sql = "SELECT u.id, u.username, u.namecustom, u.Balance, u.score, u.last_message_time,
                   (SELECT COUNT(*) FROM invoice i WHERE i.id_user = u.id) AS service_count
            FROM user u WHERE {$where} ORDER BY u.id LIMIT :lim";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function smart_fill_vars(string $template, array $user): string
{
    $lmt = (int) ($user['last_message_time'] ?? 0);
    $awayDays = $lmt > 0 ? (int) floor((time() - $lmt) / 86400) : 0;
    $map = [
        '{name}' => htmlspecialchars((string) ($user['namecustom'] ?: ($user['username'] ?: ($user['id'] ?? ''))), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{username}' => (string) ($user['username'] ?? ''),
        '{balance}' => (string) ($user['Balance'] ?? '0'),
        '{score}' => (string) ($user['score'] ?? '0'),
        '{service_count}' => (string) ($user['service_count'] ?? '0'),
        '{away_days}' => (string) $awayDays,
    ];
    return strtr($template, $map);
}

function smart_msg_ensure_tables(): void
{
    global $pdo;
    static $ensured = false;
    if ($ensured) {
        return;
    }
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `message_rules` (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(200) NOT NULL,
            segment VARCHAR(50) NOT NULL,
            segment_param INT NOT NULL DEFAULT 0,
            message TEXT NOT NULL,
            button VARCHAR(50) NOT NULL DEFAULT 'none',
            frequency VARCHAR(20) NOT NULL DEFAULT 'once',
            active TINYINT(1) NOT NULL DEFAULT 1,
            last_run INT NOT NULL DEFAULT 0,
            last_count INT NOT NULL DEFAULT 0,
            created_at INT NOT NULL DEFAULT 0,
            updated_at INT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS `message_rule_sent` (
            rule_id INT UNSIGNED NOT NULL,
            id_user VARCHAR(500) NOT NULL,
            sent_at INT NOT NULL,
            PRIMARY KEY (rule_id, id_user),
            KEY idx_rule_sent (rule_id, sent_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $ensured = true;
    } catch (Throwable $e) {
        error_log('smart_msg_ensure_tables: ' . $e->getMessage());
    }
}

// Render a shared template per-user for bulk sends (group messaging with variables).
// Returns a JSON string of [{id, text}] the sendmessage cron understands.
function smart_render_messages_for(array $ids, string $template): string
{
    global $pdo;
    $ids = array_values(array_unique(array_map('strval', $ids)));
    $out = [];
    $found = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $sql = "SELECT u.id, u.username, u.namecustom, u.Balance, u.score, u.last_message_time,
                       (SELECT COUNT(*) FROM invoice i WHERE i.id_user = u.id) AS service_count
                FROM user u WHERE u.id IN ($in)";
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($chunk);
        } catch (Throwable $e) {
            error_log('smart_render_messages_for: ' . $e->getMessage());
            break;
        }
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $uid = (string) ($row['id'] ?? '');
            $row['id'] = $uid;
            $out[] = ['id' => $uid, 'text' => smart_fill_vars($template, $row)];
            $found[$uid] = true;
        }
    }
    if (count($out) === 0) {
        $fallback = [];
        foreach ($ids as $uid) {
            $fallback[] = ['id' => $uid, 'text' => $template];
        }
        return json_encode($fallback);
    }
    foreach ($ids as $uid) {
        if (!isset($found[$uid])) {
            $out[] = ['id' => $uid, 'text' => $template];
        }
    }
    return json_encode($out);
}

function smart_rule_due(array $rule, int $now): bool
{
    $interval = smart_rule_frequency_seconds((string) ($rule['frequency'] ?? 'once'));
    if ($interval === PHP_INT_MAX) {
        return ((int) ($rule['last_run'] ?? 0)) === 0;
    }
    return $now - (int) ($rule['last_run'] ?? 0) >= $interval;
}

mirzaRegisterFatalReporter(PHP_SAPI === 'cli' ? 'cli' : basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'web')));

/**
 * Threshold check for "import an existing subscription".
 * Returns ['ok' => bool, 'msg' => string, 'data' => ['trafficGB'=>?float,'days'=>?int]].
 * "ok" is true when remaining traffic AND remaining days both meet the configured
 * minimums (0 = no floor; "unlimited" subs always pass).
 */
function importSubThresholdCheck(array $panelData, array $setting, array $textbotlang): array
{
    $minGb = (float) ($setting['import_min_traffic_gb'] ?? 0);
    $minDays = (int) ($setting['import_min_days'] ?? 0);

    $dataLimit = isset($panelData['data_limit']) && $panelData['data_limit'] !== null ? (int) $panelData['data_limit'] : 0;
    $used = isset($panelData['used_traffic']) && $panelData['used_traffic'] !== null ? (int) $panelData['used_traffic'] : 0;
    $remainingBytes = $dataLimit > 0 ? max(0, $dataLimit - $used) : 0;
    $remainingGb = $dataLimit > 0 ? round($remainingBytes / 1073741824, 2) : null; // null = unlimited

    $expire = isset($panelData['expire']) ? (int) $panelData['expire'] : 0;
    $remainingDays = $expire > 0 ? max(0, (int) floor(($expire - time()) / 86400)) : null; // null = unlimited

    $trafficFail = ($minGb > 0 && $remainingGb !== null && $remainingGb < $minGb);
    $daysFail = ($minDays > 0 && $remainingDays !== null && $remainingDays < $minDays);

    if (!$trafficFail && !$daysFail) {
        return ['ok' => true, 'msg' => '', 'data' => ['trafficGB' => $remainingGb, 'days' => $remainingDays]];
    }

    $bits = [];
    if ($trafficFail) {
        $bits[] = sprintf($textbotlang['users']['importSub']['lowTraffic'] ?? 'remaining traffic {traffic}GB is below the minimum {min}GB', [
            '{traffic}' => $remainingGb !== null ? (string) $remainingGb : '0',
            '{min}' => (string) $minGb,
        ]);
    }
    if ($daysFail) {
        $bits[] = sprintf($textbotlang['users']['importSub']['lowDays'] ?? 'remaining days {days} is below the minimum {min} days', [
            '{days}' => $remainingDays !== null ? (string) $remainingDays : '0',
            '{min}' => (string) $minDays,
        ]);
    }
    $msg = str_replace('{why}', implode(' • ', $bits) . ' ', ($textbotlang['users']['importSub']['denied'] ?? '❌ This subscription does not meet the import threshold. {why} Wait until it finishes and buy a new subscription from the bot.'));
    return ['ok' => false, 'msg' => $msg, 'data' => ['trafficGB' => $remainingGb, 'days' => $remainingDays]];
}

function importSubNotifyReport(int $rid, string $panelName, string $subLabel, string $traffic, string $days, ?string $url, array $textbotlang, array $setting): void
{
    global $pdo;
    $importreport = intval(select('topicid', 'idreport', 'report', 'importreport', 'select')['idreport'] ?? 0);
    $channel = (string) ($setting['Channel_Report'] ?? '');
    if ($channel === '' || $channel === '0' || $importreport <= 0) {
        return;
    }
    $row = select('import_request', 'id, username', 'id', $rid, 'select');
    $username = $row['username'] ?? '';
    $base = $url !== null
        ? ($textbotlang['Admin']['reportgroup']['importRequestUrl'] ?? "📥 Import request #{rid} — user {user} pasted a sub URL on panel {panel}. Verify then approve/deny.")
        : ($textbotlang['Admin']['reportgroup']['importRequest'] ?? "📥 Import request #{rid} — user {user} wants to import sub «{sub}» on panel {panel} (traffic {traffic}, {days} days).");
    $body = strtr($base, [
        '{rid}' => (string) $rid,
        '{user}' => $username,
        '{sub}' => $subLabel,
        '{panel}' => $panelName,
        '{traffic}' => $traffic,
        '{days}' => $days,
    ]);
    $kb = json_encode(['inline_keyboard' => [[
        ['text' => '✅ Approve', 'callback_data' => 'importapprove_' . $rid],
        ['text' => '❌ Deny', 'callback_data' => 'importdeny_' . $rid],
    ]]]);
    telegram('sendmessage', [
        'chat_id' => $channel,
        'message_thread_id' => $importreport,
        'text' => $body,
        'parse_mode' => 'HTML',
        'reply_markup' => $kb,
    ]);
}

/**
 * Create a pending import_request row (panel-username flow, threshold already
 * passed at submit time) and notify the report topic.
 */
/**
 * Notify each (non-support) admin's private chat about a new import request,
 * mirroring the payment-receipt notification loop. Best-effort: never fails
 * the originating import submission. All user/import-supplied values are
 * HTML-escaped before being interpolated into the Telegram message.
 */
function importSubNotifyAdmins(int $rid, string $panelName, string $subLabel, string $traffic, string $days, ?string $url, array $textbotlang, array $setting): void
{
    global $pdo, $admin_ids;
    try {
        if (!is_array($admin_ids) || $admin_ids === []) {
            $fetched = select("admin", "id_admin", null, null, "FETCH_COLUMN");
            $admin_ids = is_array($fetched) ? $fetched : [];
        }
        $row = select('import_request', 'id, id_user, username, panel_name, sub_username, sub_url, remaining_traffic, remaining_days, created_at', 'id', $rid, 'select');
        $username = is_array($row) ? (string) ($row['username'] ?? '') : '';
        $panel = is_array($row) ? (string) ($row['panel_name'] ?? $panelName) : $panelName;
        if ($panel === '') {
            $panel = $panelName;
        }
        $esc = static function (string $value): string {
            return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        };
        $base = $url !== null
            ? ($textbotlang['Admin']['reportgroup']['importRequestUrl'] ?? "📥 Import request #{rid} — user {user} pasted a sub URL on panel {panel}. Verify then approve/deny.")
            : ($textbotlang['Admin']['reportgroup']['importRequest'] ?? "📥 Import request #{rid} — user {user} wants to import sub «{sub}» on panel {panel} (traffic {traffic}, {days} days).");
        $body = strtr($base, [
            '{rid}' => (string) $rid,
            '{user}' => $esc($username),
            '{sub}' => $esc($subLabel),
            '{panel}' => $esc($panel),
            '{traffic}' => $esc($traffic),
            '{days}' => $esc($days),
        ]);
        $kb = json_encode(['inline_keyboard' => [[
            ['text' => '✅ Approve', 'callback_data' => 'importapprove_' . $rid],
            ['text' => '❌ Deny', 'callback_data' => 'importdeny_' . $rid],
        ]]]);
        foreach ($admin_ids as $notifyAdmin) {
            try {
                $notifyAdminRule = select("admin", "*", "id_admin", $notifyAdmin, "select");
                if (($notifyAdminRule['rule'] ?? '') == "support") {
                    continue;
                }
                sendmessage($notifyAdmin, $body, $kb, 'HTML');
            } catch (Throwable $e) {
                error_log("importSubNotifyAdmins send failed: " . $e->getMessage());
            }
        }
    } catch (Throwable $e) {
        error_log("importSubNotifyAdmins failed: " . $e->getMessage());
    }
}

function importSubSubmitPending(int $fromId, string $panelName, string $subUsername, array $threshold, array $textbotlang, array $setting): void
{
    global $pdo;
    $now = time();
    $trafficGB = $threshold['data']['trafficGB'];
    $days = $threshold['data']['days'];
    $stmt = $pdo->prepare("INSERT INTO import_request (id_user, username, panel_name, sub_username, sub_url, status, remaining_traffic, remaining_days, created_at, updated_at) VALUES (?, ?, ?, ?, NULL, 'pending', ?, ?, ?, ?)");
    $stmt->execute([
        $fromId,
        (string) (select('user', 'username', 'id', $fromId, 'select')['username'] ?? ''),
        $panelName,
        $subUsername,
        $trafficGB !== null ? (string) $trafficGB : 'unlimited',
        $days !== null ? (string) $days : 'unlimited',
        $now,
        $now,
    ]);
    clearSelectCache('import_request');
    $rid = (int) $pdo->lastInsertId();
    importSubNotifyReport($rid, $panelName, $subUsername, $trafficGB !== null ? $trafficGB . 'GB' : 'unlimited', $days !== null ? (string) $days : 'unlimited', null, $textbotlang, $setting);
    importSubNotifyAdmins($rid, $panelName, $subUsername, $trafficGB !== null ? $trafficGB . 'GB' : 'unlimited', $days !== null ? (string) $days : 'unlimited', null, $textbotlang, $setting);
}

/**
 * Record a URL import (no live probe at submit time) and notify admin.
 * Returns the user-facing confirmation text.
 */
function importSubSubmitUrl(int $fromId, string $panelName, string $subUrl, array $textbotlang, array $setting): string
{
    global $pdo;
    $now = time();
    $stmt = $pdo->prepare("INSERT INTO import_request (id_user, username, panel_name, sub_username, sub_url, status, created_at, updated_at) VALUES (?, ?, ?, NULL, ?, 'pending', ?, ?)");
    $stmt->execute([
        $fromId,
        (string) (select('user', 'username', 'id', $fromId, 'select')['username'] ?? ''),
        $panelName,
        $subUrl,
        $now,
        $now,
    ]);
    clearSelectCache('import_request');
    $rid = (int) $pdo->lastInsertId();
    importSubNotifyReport($rid, $panelName, substr($subUrl, 0, 60), 'n/a', 'n/a', $subUrl, $textbotlang, $setting);
    importSubNotifyAdmins($rid, $panelName, 'URL', 'n/a', 'n/a', $subUrl, $textbotlang, $setting);
    return $textbotlang['users']['importSub']['submittedUrl'] ?? '✅ Submitted for approval. An admin will verify the URL and you will be notified.';
}

/**
 * Admin approve: flip the row to approved, create the invoice (+ service_other
 * link row), and notify the user. Re-checks thresholds live when a panel
 * username is known; auto-denies if the sub no longer qualifies.
 */
function importSubApprove(int $rid, int $decidedBy): string
{
    global $pdo, $textbotlang, $setting;
    $row = select('import_request', '*', 'id', $rid, 'select');
    if (!$row || $row['status'] !== 'pending') {
        return $textbotlang['Admin']['importSub']['alreadyReviewed'] ?? 'This request was already reviewed.';
    }
    $fromId = (int) $row['id_user'];
    $panelName = (string) $row['panel_name'];
    $subUsername = (string) ($row['sub_username'] ?? '');
    $subUrl = (string) ($row['sub_url'] ?? '');

    $markDecided = function (string $status) use ($rid, $decidedBy) {
        update('import_request', 'status', $status, 'id', $rid);
        update('import_request', 'decided_by', (string) $decidedBy, 'id', $rid);
        update('import_request', 'decided_at', (string) time(), 'id', $rid);
    };

    if ($subUsername !== '') {
        $check = panelUserCached($panelName, $subUsername, 0, true); // force live
        if (($check['status'] ?? '') === 'Unsuccessful' || empty($check['username'])) {
            $markDecided('denied');
            return $textbotlang['Admin']['importSub']['approveGone'] ?? "User no longer found on the panel; request denied.";
        }
        $recheck = importSubThresholdCheck($check, $setting, $textbotlang);
        if (!$recheck['ok']) {
            $markDecided('denied');
            return $recheck['msg'];
        }
    }

    // Derive volume/time for the new invoice from the live sub when possible.
    $vol = '0';
    $time = '0';
    if ($subUsername !== '') {
        $live = panelUserCached($panelName, $subUsername, 30);
        if (is_array($live) && isset($live['data_limit']) && $live['data_limit'] !== null) {
            $remaining = max(0, (int) $live['data_limit'] - (int) ($live['used_traffic'] ?? 0));
            $vol = (string) round($remaining / 1073741824, 2);
        }
        if (is_array($live) && !empty($live['expire'])) {
            $time = (string) max(0, (int) floor(((int) $live['expire'] - time()) / 86400));
        }
    }
    $randomString = bin2hex(random_bytes(16));
    $stmt = $pdo->prepare("INSERT IGNORE INTO invoice (id_user, id_invoice, username, time_sell, Service_location, name_product, price_product, Volume, Service_time, Status, notifctions) VALUES (?, ?, ?, ?, ?, ?, '0', ?, ?, 'active', ?)");
    $stmt->execute([
        $fromId,
        $randomString,
        $subUsername !== '' ? $subUsername : $randomString,
        time(),
        $panelName,
        ($textbotlang['users']['importSub']['importedName'] ?? 'Imported subscription'),
        $vol,
        $time,
        json_encode(['volume' => false, 'time' => false]),
    ]);
    clearSelectCache('invoice');

    if ($subUrl !== '') {
        $so = $pdo->prepare("INSERT IGNORE INTO service_other (id_user, username, value, type, time, price, status, output) VALUES (?, ?, ?, 'import_sub', ?, '0', 'paid', ?)");
        $so->execute([$fromId, $subUsername !== '' ? $subUsername : $randomString, $subUrl, date('Y/m/d H:i:s'), json_encode(['status' => 'imported'])]);
        clearSelectCache('service_other');
        $soId = (int) $pdo->lastInsertId();
        // Best-effort metadata fetch; never break approval on failure.
        try {
            $meta = mirzaFetchSubscriptionMetadata($subUrl);
            $merged = mirzaMergeImportSubOutput(['status' => 'imported'], $meta);
            if ($soId > 0) {
                mirzaImportSubUpdateOutput($soId, $merged);
            }
        } catch (Throwable $e) {
            error_log('importSubApprove metadata fetch failed');
        }
    }

    $markDecided('approved');
    $msg = $textbotlang['users']['importSub']['approvedNotify'] ?? "✅ Your imported subscription was approved. It now appears under My Services.";
    sendmessage($fromId, $msg, null, 'HTML');
    return $msg;
}

/**
 * Admin deny: flip the row and notify the user with an optional reason.
 */
/**
 * Resolve helpers for accepted URL imports.
 */
function mini_is_url_import_invoice(array $invoice): bool
{
    $username = trim((string) ($invoice['username'] ?? ''));
    $idInvoice = trim((string) ($invoice['id_invoice'] ?? ''));
    if ($username === '' || $username !== $idInvoice) {
        return false;
    }
    if (strlen($username) !== 32 || ctype_xdigit($username) === false) {
        return false;
    }
    return true;
}

function importSubForInvoice(array $invoice): ?array
{
    global $pdo;
    if (!mini_is_url_import_invoice($invoice)) {
        return null;
    }
    $stmt = $pdo->prepare("SELECT * FROM service_other WHERE id_user = :id_user AND username = :username AND type = 'import_sub' AND status IN ('paid', 'active') ORDER BY id DESC LIMIT 1");
    $stmt->bindValue(':id_user', (string) ($invoice['id_user'] ?? ''), PDO::PARAM_STR);
    $stmt->bindValue(':username', (string) ($invoice['username'] ?? ''), PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        return null;
    }
    if (trim((string) ($row['value'] ?? '')) === '') {
        return null;
    }
    return $row;
}

function mirzaNormalizeHostForCompare(?string $host): string
{
    $host = strtolower(trim((string) $host));
    if ($host === '') {
        return '';
    }
    // strip brackets for IPv6 literals
    if (strlen($host) >= 2 && $host[0] === '[' && substr($host, -1) === ']') {
        $host = substr($host, 1, -1);
    }
    // strip optional :port for bare host:port values
    if ($host !== '' && strpos($host, ':') !== false && substr_count($host, ':') === 1) {
        $parts = explode(':', $host, 2);
        if ($parts[0] !== '' && ctype_digit($parts[1])) {
            $host = $parts[0];
        }
    }
    return $host;
}

function mirzaUrlHostMatchesPanelSubscriptionHost(string $url, array $panel): bool
{
    $urlHost = mirzaNormalizeHostForCompare(parse_url($url, PHP_URL_HOST));
    if ($urlHost === '') {
        return false;
    }
    $candidates = [];
    foreach (['linksubx', 'url_panel'] as $key) {
        $val = trim((string) ($panel[$key] ?? ''));
        if ($val === '') {
            continue;
        }
        $host = mirzaNormalizeHostForCompare(parse_url($val, PHP_URL_HOST));
        if ($host === '') {
            // allow bare host values
            $host = mirzaNormalizeHostForCompare($val);
        }
        if ($host !== '') {
            $candidates[$host] = true;
        }
    }
    return isset($candidates[$urlHost]);
}

function mirzaExtractSubIdFromSubscriptionUrl(string $url): ?string
{
    $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
    $segments = array_values(array_filter(explode('/', trim($path, '/')), 'strlen'));
    if (empty($segments)) {
        return null;
    }
    // Prefer last segment (actual case: [prefix]/[16-char subId]).
    $candidate = rawurldecode((string) end($segments));
    if (preg_match('/^[A-Za-z0-9_-]{8,64}$/', $candidate) !== 1) {
        return null;
    }
    // Skip known non-subId segments.
    $lower = strtolower($candidate);
    if (in_array($lower, ['sub', 'subscribe', 'subscription', 'panel', 'api'], true)) {
        return null;
    }
    // Avoid obvious JWT/usernames with dots (dots not allowed by regex anyway) and very generic names.
    if (mirzaIsPlausibleSubscriptionUsername($candidate) && strlen($candidate) > 20) {
        // could be a username-like token; still allow as subId candidate? better not.
    }
    // Do not treat as subId if it looks like a real username with separators typical for usernames.
    // XUI subIds are opaque alnum tokens (commonly 16 chars). We allow 8-64 but caller verifies via panel.
    return $candidate;
}

function mirzaXuiSingleFindUsernameBySubId(array $panel, string $subId): ?string
{
    if (!function_exists('xui_single_list_inbounds')) {
        $apiFile = __DIR__ . '/panels/Api/x-ui_single.php';
        if (is_file($apiFile)) {
            require_once $apiFile;
        }
    }
    if (!function_exists('xui_single_list_inbounds')) {
        return null;
    }
    $subIdNorm = trim($subId);
    if ($subIdNorm === '' || preg_match('/^[A-Za-z0-9_-]{8,64}$/', $subIdNorm) !== 1) {
        return null;
    }
    $resp = xui_single_list_inbounds($panel);
    if (!is_array($resp) || empty($resp['ok']) || !isset($resp['inbounds']) || !is_array($resp['inbounds'])) {
        return null;
    }
    $wantedInboundIds = [];
    $rawInbounds = $panel['inbounds'] ?? '';
    if (is_string($rawInbounds) && trim($rawInbounds) !== '') {
        $decoded = json_decode($rawInbounds, true);
        if (is_array($decoded)) {
            foreach ($decoded as $id) {
                if (is_scalar($id)) {
                    $wantedInboundIds[(string) $id] = true;
                }
            }
        }
    }

    $matchClient = static function ($client) use ($subIdNorm): ?string {
        if (!is_array($client)) {
            return null;
        }
        $clientSubId = $client['subId'] ?? $client['sub_id'] ?? $client['subid'] ?? null;
        if (!is_string($clientSubId) && !is_numeric($clientSubId)) {
            return null;
        }
        $clientSubId = trim((string) $clientSubId);
        if ($clientSubId === '' || strcasecmp($clientSubId, $subIdNorm) !== 0) {
            return null;
        }
        $email = $client['email'] ?? $client['username'] ?? null;
        if (!is_string($email) && !is_numeric($email)) {
            return null;
        }
        $email = trim((string) $email);
        if ($email === '' || strlen($email) > 128) {
            return null;
        }
        // basic sanity: avoid returning secrets/tokens/urls
        if (preg_match('/[\x00-\x1F\x7F]/', $email) === 1) {
            return null;
        }
        return $email;
    };

    $scanInbounds = static function (array $inbounds, bool $onlyWanted) use (&$wantedInboundIds, $matchClient): ?string {
        foreach ($inbounds as $inbound) {
            if (!is_array($inbound)) {
                continue;
            }
            if ($onlyWanted && !empty($wantedInboundIds)) {
                $inboundId = $inbound['id'] ?? null;
                if (!is_scalar($inboundId) || !isset($wantedInboundIds[(string) $inboundId])) {
                    continue;
                }
            }
            $settings = $inbound['settings'] ?? null;
            if (is_string($settings)) {
                $settings = json_decode($settings, true);
            }
            if (!is_array($settings)) {
                continue;
            }
            $clients = $settings['clients'] ?? null;
            if (!is_array($clients)) {
                continue;
            }
            foreach ($clients as $client) {
                $email = $matchClient($client);
                if ($email !== null) {
                    return $email;
                }
            }
        }
        return null;
    };

    // Prefer configured inbound IDs first.
    if (!empty($wantedInboundIds)) {
        $found = $scanInbounds($resp['inbounds'], true);
        if ($found !== null) {
            return $found;
        }
    }
    // Fallback: scan all inbounds.
    $found = $scanInbounds($resp['inbounds'], false);
    return $found;
}

function mirzaImportSubCanRenew(array $invoice, array $importRow, ?array $meta = null): array
{
    $result = ['username' => null, 'display_name' => null, 'can_renew' => false, 'reason' => 'unresolved'];
    $meta = is_array($meta) ? $meta : mirzaImportSubExtractMeta($importRow);
    $displayName = null;
    if (is_array($meta) && isset($meta['display_name']) && is_string($meta['display_name']) && trim($meta['display_name']) !== '') {
        $displayName = mirzaSanitizeSubscriptionDisplayName($meta['display_name']);
    }
    $result['display_name'] = $displayName;

    $username = null;
    if (is_array($meta) && isset($meta['username']) && is_string($meta['username']) && trim($meta['username']) !== '') {
        $candidate = trim((string) $meta['username']);
        if (mirzaIsPlausibleSubscriptionUsername($candidate)) {
            $username = $candidate;
        }
    }

    $panelName = trim((string) ($invoice['Service_location'] ?? ''));
    $panel = $panelName !== '' ? select('marzban_panel', '*', 'name_panel', $panelName, 'select') : null;
    if (!is_array($panel) || empty($panel['name_panel'])) {
        $result['username'] = $username;
        $result['reason'] = 'panel_missing';
        return $result;
    }
    if (($panel['status_extend'] ?? '') == 'off_extend') {
        $result['username'] = $username;
        $result['reason'] = 'extend_off';
        return $result;
    }

    $subUrl = trim((string) ($importRow['value'] ?? ''));
    if ($username === null && $subUrl !== '' && (string) ($panel['type'] ?? '') === 'x-ui_single') {
        if (mirzaUrlHostMatchesPanelSubscriptionHost($subUrl, $panel)) {
            $subId = mirzaExtractSubIdFromSubscriptionUrl($subUrl);
            if ($subId !== null) {
                $resolved = null;
                try {
                    $resolved = mirzaXuiSingleFindUsernameBySubId($panel, $subId);
                } catch (Throwable $e) {
                    $resolved = null;
                }
                if (is_string($resolved) && trim($resolved) !== '') {
                    $username = trim($resolved);
                }
            }
        }
    }

    $result['username'] = $username;
    if ($username === null || $username === '') {
        $result['reason'] = 'username_unresolved';
        return $result;
    }
    $result['can_renew'] = true;
    $result['reason'] = null;
    return $result;
}

if (!defined('IMPORT_SUB_META_TTL')) {
    define('IMPORT_SUB_META_TTL', 60);
}

/**
 * Pure helpers for imported subscription metadata (subscription-userinfo + username).
 * All functions are side-effect free except the fetch/store helpers, which are
 * guarded and never throw.
 */

function mirzaBase64UrlDecode(string $input): ?string
{
    $s = strtr($input, '-_', '+/');
    $pad = strlen($s) % 4;
    if ($pad !== 0) {
        $s .= str_repeat('=', 4 - $pad);
    }
    $out = base64_decode($s, true);
    return $out === false ? null : $out;
}

function mirzaIsPlausibleSubscriptionUsername($value): bool
{
    if (!is_scalar($value)) {
        return false;
    }
    $value = trim((string) $value);
    if ($value === '') {
        return false;
    }
    if (strlen($value) > 48) {
        return false;
    }
    if (preg_match('/^[A-Za-z0-9._-]+$/', $value) !== 1) {
        return false;
    }
    if (preg_match('/[._-]{2,}/', $value) === 1) {
        return false;
    }
    if (preg_match('/^[._-]|[._-]$/', $value) === 1) {
        return false;
    }
    $lower = strtolower($value);
    $generic = [
        'subscription', 'sub', 'config', 'profile', 'clash', 'singbox', 'sing-box',
        'v2ray', 'v2rayn', 'v2rayng', 'outline', 'shadowsocks', 'ss', 'vmess',
        'trojan', 'hysteria', 'hysteria2', 'hy2', 'tuic', 'wireguard', 'wg',
        'xray', 'x-ui', '3x-ui', 'hiddify', 'marzban', 'marzneshin', 'user',
        'username', 'client', 'node', 'nodes', 'proxy', 'proxies',
    ];
    if (in_array($lower, $generic, true)) {
        return false;
    }
    if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) === 1) {
        return false;
    }
    if (strlen($value) === 32 && ctype_xdigit($value)) {
        return false;
    }
    if (strlen($value) >= 24 && preg_match('/^[A-Za-z0-9]+$/', $value) === 1) {
        return false;
    }
    if (strlen($value) >= 24 && preg_match('/[aeiou]/i', $value) === 0) {
        return false;
    }
    if (substr_count($value, '.') === 2) {
        return false;
    }
    return true;
}

function mirzaParseContentDispositionFilename(string $cd): ?string
{
    $cd = trim($cd);
    if ($cd === '') {
        return null;
    }
    $candidate = null;
    if (preg_match("/filename\\*\\s*=\\s*(?:UTF-8|utf-8)''([^;]+)/i", $cd, $m) === 1) {
        $candidate = trim($m[1]);
    } elseif (preg_match("/filename\\*\\s*=\\s*([^;]+)/i", $cd, $m) === 1) {
        $candidate = trim($m[1]);
    }
    if ($candidate === null) {
        if (preg_match('/filename\s*=\s*"([^"]+)"/i', $cd, $m) === 1) {
            $candidate = $m[1];
        } elseif (preg_match('/filename\s*=\s*([^;]+)/i', $cd, $m) === 1) {
            $candidate = trim($m[1]);
        }
    }
    if ($candidate === null) {
        return null;
    }
    $candidate = trim($candidate, " \t\"'");
    if (strpos($candidate, '%') !== false) {
        $decoded = rawurldecode($candidate);
        if ($decoded !== $candidate) {
            $candidate = $decoded;
        }
    }
    if (preg_match('/\.(txt|yaml|yml|json)$/i', $candidate, $m) === 1) {
        $candidate = substr($candidate, 0, -strlen($m[0]));
    }
    $candidate = trim($candidate, " \t\"'");
    return $candidate !== '' ? $candidate : null;
}

function mirzaSanitizeSubscriptionDisplayName(?string $value): ?string
{
    if (!is_string($value)) {
        return null;
    }
    $candidate = trim($value);
    if ($candidate === '') {
        return null;
    }
    // Strip control chars (keep normal unicode letters/numbers/punctuation/spaces).
    $candidate = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $candidate);
    if (!is_string($candidate)) {
        return null;
    }
    $candidate = trim(preg_replace('/\s+/u', ' ', $candidate) ?? $candidate);
    if ($candidate === '') {
        return null;
    }
    $len = function_exists('mb_strlen') ? mb_strlen($candidate, 'UTF-8') : strlen($candidate);
    if ($len > 80) {
        $candidate = function_exists('mb_substr') ? mb_substr($candidate, 0, 80, 'UTF-8') : substr($candidate, 0, 80);
        $candidate = trim((string) $candidate);
    }
    if ($candidate === '') {
        return null;
    }
    $lower = strtolower($candidate);
    $generic = [
        'subscription', 'profile', 'imported subscription', 'imported', 'sub', 'default',
        'اشتراک واردشده', 'اشتراک', 'پروفایل',
    ];
    if (in_array($lower, $generic, true)) {
        return null;
    }
    // Reject URLs / obvious secrets/tokens.
    if (preg_match('#^https?://#i', $candidate) === 1) {
        return null;
    }
    if (preg_match('/^(vless|vmess|trojan|ss|hysteria2?|hy2|tuic|wg):\/\//i', $candidate) === 1) {
        return null;
    }
    if (preg_match('/^[A-Za-z0-9_\-]+=*$/', $candidate) === 1 && strlen($candidate) >= 24) {
        return null;
    }
    if (preg_match('/^[0-9a-f]{16,128}$/i', $candidate) === 1) {
        return null;
    }
    return $candidate;
}

function mirzaDecodeSubscriptionProfileTitleValue(string $value): string
{
    $decoded = trim($value);
    if ($decoded === '') {
        return '';
    }
    if (stripos($decoded, 'base64:') === 0) {
        $b64 = substr($decoded, strlen('base64:'));
        $b64 = strtr(trim($b64), '-_', '+/');
        $pad = strlen($b64) % 4;
        if ($pad !== 0) {
            $b64 .= str_repeat('=', 4 - $pad);
        }
        $raw = base64_decode($b64, true);
        if (is_string($raw) && $raw !== '') {
            $decoded = $raw;
        } else {
            $decoded = substr($decoded, strlen('base64:'));
        }
    }
    if (strpos($decoded, '%') !== false) {
        $urld = rawurldecode($decoded);
        if ($urld !== '') {
            $decoded = $urld;
        }
    }
    return trim($decoded);
}

function mirzaLooksLikeBase64SubscriptionBody(string $body): bool
{
    $trim = preg_replace('/\s+/', '', trim($body)) ?? '';
    if ($trim === '' || strlen($trim) < 16) {
        return false;
    }
    if (preg_match('/^[A-Za-z0-9+\/=_-]+$/', $trim) !== 1) {
        return false;
    }
    // Common subscription bodies are base64/base64url.
    $decoded = mirzaBase64UrlDecode($trim);
    if ($decoded === null) {
        $pad = strlen($trim) % 4;
        $padded = $pad === 0 ? $trim : ($trim . str_repeat('=', 4 - $pad));
        $decoded = base64_decode(strtr($padded, '-_', '+/'), true);
    }
    if (!is_string($decoded) || trim($decoded) === '') {
        return false;
    }
    return preg_match('/(vless|vmess|trojan|ss|hysteria2?|hy2|tuic|wg):\/\//i', $decoded) === 1
        || strpos($decoded, '#') !== false;
}

function mirzaDecodeSubscriptionBodyLines(string $body): array
{
    $trim = trim($body);
    if ($trim === '') {
        return [];
    }
    $candidates = [$trim];
    if (mirzaLooksLikeBase64SubscriptionBody($trim)) {
        $compact = preg_replace('/\s+/', '', $trim) ?? $trim;
        $decoded = mirzaBase64UrlDecode($compact);
        if ($decoded === null) {
            $pad = strlen($compact) % 4;
            $padded = $pad === 0 ? $compact : ($compact . str_repeat('=', 4 - $pad));
            $decoded = base64_decode(strtr($padded, '-_', '+/'), true);
        }
        if (is_string($decoded) && trim($decoded) !== '') {
            $candidates[] = $decoded;
        }
    }
    $lines = [];
    foreach ($candidates as $candidate) {
        foreach (preg_split('/\r\n|\n|\r/', $candidate) as $line) {
            $line = trim((string) $line);
            if ($line !== '') {
                $lines[] = $line;
            }
        }
    }
    return array_values(array_unique($lines));
}

function mirzaExtractDisplayNameFromRemark(string $remark): ?string
{
    $remark = trim($remark);
    if ($remark === '') {
        return null;
    }
    if (strpos($remark, '%') !== false) {
        $decoded = rawurldecode($remark);
        if ($decoded !== '') {
            $remark = $decoded;
        }
    }
    $remark = trim(str_replace(["\r", "\n", "\t"], ' ', $remark));
    if ($remark === '') {
        return null;
    }
    // Split telemetry suffixes: "name | 📊1.00GB | ⏳30D"
    $parts = preg_split('/\s*[|｜]\s*/u', $remark) ?: [$remark];
    $name = '';
    foreach ($parts as $part) {
        $part = trim((string) $part);
        if ($part === '') {
            continue;
        }
        // Skip telemetry-like segments.
        if (preg_match('/[📊⏳📅]/u', $part) === 1) {
            continue;
        }
        if (preg_match('/^(\d+(?:\.\d+)?\s*(?:GB|MB|TB|KB|B|day|days|d|h|m)|unlimited|∞)$/iu', $part) === 1) {
            continue;
        }
        $name = $part;
        break;
    }
    if ($name === '') {
        // Fallback: take text before first telemetry marker.
        $name = preg_split('/\s*[|｜]\s*/u', $remark, 2)[0] ?? $remark;
        $name = trim((string) $name);
    }
    return mirzaSanitizeSubscriptionDisplayName($name);
}

function mirzaNormalizeSubscriptionHeaders($headers): array
{
    $h = [];
    if (is_array($headers)) {
        foreach ($headers as $k => $v) {
            $h[strtolower((string) $k)] = (string) $v;
        }
    } else {
        foreach (explode("\n", (string) $headers) as $line) {
            $pos = strpos($line, ':');
            if ($pos !== false) {
                $h[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
            }
        }
    }
    return $h;
}

function mirzaExtractDisplayNameFromSubscription(array $ctx): ?string
{
    $url = (string) ($ctx['url'] ?? '');
    $headers = $ctx['headers'] ?? [];
    $body = (string) ($ctx['body'] ?? '');
    $h = mirzaNormalizeSubscriptionHeaders($headers);

    // 1) profile-title header
    $profileTitle = $h['profile-title'] ?? '';
    if ($profileTitle !== '') {
        $name = mirzaSanitizeSubscriptionDisplayName(mirzaDecodeSubscriptionProfileTitleValue($profileTitle));
        if ($name !== null) {
            return $name;
        }
    }

    // 2) body #profile-title: comment
    if ($body !== '' && preg_match('/^#\s*profile-title\s*:\s*(.+)$/mi', $body, $m) === 1) {
        $name = mirzaSanitizeSubscriptionDisplayName(mirzaDecodeSubscriptionProfileTitleValue(trim($m[1])));
        if ($name !== null) {
            return $name;
        }
    }

    // 3) URL fragment (human label only)
    $fragment = (string) (parse_url($url, PHP_URL_FRAGMENT) ?? '');
    if ($fragment !== '') {
        $decoded = rawurldecode($fragment);
        $name = mirzaSanitizeSubscriptionDisplayName($decoded);
        if ($name !== null) {
            return $name;
        }
    }

    // 4) First config link remark from body (base64 subscription payload supported).
    foreach (mirzaDecodeSubscriptionBodyLines($body) as $line) {
        if (strpos($line, '#') === false) {
            continue;
        }
        // Skip metadata comments
        if (preg_match('/^#\s*[a-z0-9_-]+\s*:/i', $line) === 1) {
            continue;
        }
        $pos = strrpos($line, '#');
        if ($pos === false || $pos === strlen($line) - 1) {
            continue;
        }
        $remark = substr($line, $pos + 1);
        $name = mirzaExtractDisplayNameFromRemark($remark);
        if ($name !== null) {
            return $name;
        }
    }

    return null;
}

function mirzaJwtSubClaim(string $jwt): ?string
{
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) {
        return null;
    }
    $payload = mirzaBase64UrlDecode($parts[1]);
    if ($payload === null) {
        return null;
    }
    $data = json_decode($payload, true);
    if (!is_array($data)) {
        return null;
    }
    $sub = $data['sub'] ?? null;
    if (is_string($sub)) {
        return $sub;
    }
    if (is_scalar($sub)) {
        return (string) $sub;
    }
    return null;
}

function mirzaExtractUsernameFromSubscription(array $ctx): ?string
{
    $url = (string) ($ctx['url'] ?? '');
    $headers = $ctx['headers'] ?? [];
    $h = mirzaNormalizeSubscriptionHeaders($headers);

    $cd = $h['content-disposition'] ?? '';
    if ($cd !== '') {
        $candidate = mirzaParseContentDispositionFilename($cd);
        if (is_string($candidate) && mirzaIsPlausibleSubscriptionUsername($candidate)) {
            return $candidate;
        }
    }

    $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
    $segments = array_values(array_filter(explode('/', trim($path, '/')), 'strlen'));
    $subIndex = null;
    foreach ($segments as $i => $seg) {
        if (strtolower($seg) === 'sub') {
            $subIndex = $i;
            break;
        }
    }
    if ($subIndex !== null) {
        $after = array_slice($segments, $subIndex + 1);
        if (count($after) >= 1) {
            $first = rawurldecode((string) $after[0]);
            if (count($after) === 1 && substr_count($first, '.') === 2) {
                $sub = mirzaJwtSubClaim($first);
                if (is_string($sub) && mirzaIsPlausibleSubscriptionUsername($sub)) {
                    return $sub;
                }
            }
            if (count($after) >= 2) {
                $candidate = rawurldecode((string) $after[0]);
                if (mirzaIsPlausibleSubscriptionUsername($candidate)) {
                    return $candidate;
                }
            }
            if (count($after) === 1) {
                if (mirzaIsPlausibleSubscriptionUsername($first)) {
                    return $first;
                }
            }
        }
    }

    return null;
}

function mirzaParseSubscriptionUserinfoString(string $raw): array
{
    $result = ['upload' => 0, 'download' => 0, 'total' => 0, 'expire' => 0, 'found' => false];
    $raw = trim($raw);
    if ($raw === '') {
        return $result;
    }
    $result['found'] = true;
    $parts = preg_split('/[;,]/', $raw);
    if (!is_array($parts)) {
        return $result;
    }
    foreach ($parts as $part) {
        $part = trim((string) $part);
        if ($part === '' || strpos($part, '=') === false) {
            continue;
        }
        $kv = explode('=', $part, 2);
        $key = strtolower(trim($kv[0]));
        $val = trim($kv[1], " \t\"'");
        if (!in_array($key, ['upload', 'download', 'total', 'expire'], true)) {
            continue;
        }
        if (!is_numeric($val)) {
            continue;
        }
        $num = (float) $val;
        if ($key === 'expire') {
            $int = (int) round($num);
            if ($int > 1000000000000) {
                $int = (int) floor($int / 1000);
            }
            if ($int < 0) {
                $int = 0;
            }
            $result['expire'] = $int;
        } else {
            $int = (int) round($num);
            if ($int < 0) {
                $int = 0;
            }
            $result[$key] = $int;
        }
    }
    if ($result['total'] < 0) {
        $result['total'] = 0;
    }
    return $result;
}

function mirzaExtractSubscriptionUserinfoRaw($headers, string $body = ''): string
{
    if (is_array($headers)) {
        foreach ($headers as $k => $v) {
            if (strtolower((string) $k) === 'subscription-userinfo') {
                return trim((string) $v);
            }
        }
    } else {
        $headerStr = (string) $headers;
        if (preg_match('/subscription-userinfo\s*:\s*(.+)/i', $headerStr, $m) === 1) {
            return trim($m[1]);
        }
    }
    if (preg_match('/#\s*subscription-userinfo\s*:\s*(.+)/i', $body, $m) === 1) {
        return trim($m[1]);
    }
    if (preg_match('/subscription-userinfo\s*:\s*(.+)/i', $body, $m) === 1) {
        return trim($m[1]);
    }
    return '';
}

function mirzaImportSubReadOutput($output): array
{
    if (is_array($output)) {
        return $output;
    }
    if (!is_string($output) || trim($output) === '') {
        return [];
    }
    $decoded = json_decode($output, true);
    return is_array($decoded) ? $decoded : [];
}

function mirzaImportSubExtractMeta($rowOrOutput): ?array
{
    $output = $rowOrOutput;
    if (is_array($rowOrOutput) && isset($rowOrOutput['output'])) {
        $output = $rowOrOutput['output'];
    }
    $arr = mirzaImportSubReadOutput($output);
    if (!isset($arr['meta']) || !is_array($arr['meta'])) {
        return null;
    }
    return $arr['meta'];
}

function mirzaMergeImportSubOutput(array $existing, array $metadata): array
{
    $out = $existing;
    if (!isset($out['status']) || $out['status'] === '') {
        $out['status'] = 'imported';
    }
    $out['status'] = 'imported';
    $out['meta'] = $metadata;
    return $out;
}

function mirzaImportSubMetadataStale(?array $meta): bool
{
    if (!is_array($meta)) {
        return true;
    }
    $fetchedAt = (int) ($meta['fetched_at'] ?? 0);
    if ($fetchedAt <= 0) {
        return true;
    }
    // Heal old rows that predate display_name support (key absent). Once refreshed,
    // display_name key is stored (possibly null) so we don't loop.
    if (!array_key_exists('display_name', $meta)) {
        return true;
    }
    // If we still have no username, keep trying on normal TTL; missing display_name
    // alone is not a reason to loop when key exists.
    return (time() - $fetchedAt) >= IMPORT_SUB_META_TTL;
}

function mirzaImportSubUpdateOutput(int $rowId, array $output): bool
{
    global $pdo;
    if ($rowId <= 0) {
        return false;
    }
    try {
        $stmt = $pdo->prepare("UPDATE service_other SET output = :output WHERE id = :id");
        $stmt->bindValue(':output', json_encode($output, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $stmt->bindValue(':id', $rowId, PDO::PARAM_INT);
        $stmt->execute();
        clearSelectCache('service_other');
        return true;
    } catch (Throwable $e) {
        error_log('mirzaImportSubUpdateOutput failed');
        return false;
    }
}

function mirzaFetchSubscriptionMetadata(string $url): array
{
    $allowPrivate = !empty($GLOBALS['mirza_allow_private_subscription_urls']);
    if (!mirzaUrlIsSafeForSubscriptionFetch($url, $allowPrivate)) {
        return [
            'ok' => false,
            'username' => null,
            'display_name' => null,
            'upload' => 0,
            'download' => 0,
            'total' => 0,
            'data_limit' => 0,
            'used_traffic' => 0,
            'remaining_traffic' => 0,
            'expire' => 0,
            'unlimited_traffic' => false,
            'unlimited_expiry' => true,
            'traffic_available' => false,
            'status' => null,
            'fetched_at' => time(),
            'error' => 'unsafe_url',
        ];
    }

    $headers = [];
    $body = '';
    $ch = curl_init();
    $sslVerify = $GLOBALS['request_ssl_verify'] ?? true;
    $userAgent = 'v2rayN/6.40 (Windows NT 10.0; Win64; x64)';
    curl_setopt_array($ch, panel_proxy_options([
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => $sslVerify,
        CURLOPT_SSL_VERIFYHOST => $sslVerify ? 2 : 0,
        CURLOPT_USERAGENT => $userAgent,
        CURLOPT_HEADERFUNCTION => static function ($curl, $header) use (&$headers, $allowPrivate) {
            $line = rtrim($header, "\r\n");
            if ($line === '') {
                return strlen($header);
            }
            if (preg_match('#^HTTP/#i', $line) === 1) {
                $headers = [];
                return strlen($header);
            }
            if (stripos($line, 'Location:') === 0) {
                $location = trim(substr($line, strlen('Location:')));
                if ($location !== '' && !mirzaUrlIsSafeForSubscriptionFetch($location, $allowPrivate, true)) {
                    return 0;
                }
            }
            $pos = strpos($line, ':');
            if ($pos !== false) {
                $key = strtolower(trim(substr($line, 0, $pos)));
                $val = trim(substr($line, $pos + 1));
                $headers[$key] = $val;
            }
            return strlen($header);
        },
        CURLOPT_WRITEFUNCTION => static function ($curl, $chunk) use (&$body) {
            if (strlen($body) < 65536) {
                $body .= substr($chunk, 0, 65536 - strlen($body));
            }
            return strlen($chunk);
        },
    ]));
    $response = curl_exec($ch);
    $errno = curl_errno($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($errno !== 0 || $response === false) {
        return [
            'ok' => false,
            'username' => null,
            'display_name' => null,
            'upload' => 0,
            'download' => 0,
            'total' => 0,
            'data_limit' => 0,
            'used_traffic' => 0,
            'remaining_traffic' => 0,
            'expire' => 0,
            'unlimited_traffic' => false,
            'unlimited_expiry' => true,
            'traffic_available' => false,
            'status' => null,
            'fetched_at' => time(),
            'error' => 'fetch_failed',
        ];
    }
    if ($httpCode < 200 || $httpCode >= 300) {
        return [
            'ok' => false,
            'username' => null,
            'display_name' => null,
            'upload' => 0,
            'download' => 0,
            'total' => 0,
            'data_limit' => 0,
            'used_traffic' => 0,
            'remaining_traffic' => 0,
            'expire' => 0,
            'unlimited_traffic' => false,
            'unlimited_expiry' => true,
            'traffic_available' => false,
            'status' => null,
            'fetched_at' => time(),
            'error' => 'http_' . $httpCode,
        ];
    }

    $rawUserinfo = mirzaExtractSubscriptionUserinfoRaw($headers, $body);
    $parsed = mirzaParseSubscriptionUserinfoString($rawUserinfo);
    $trafficAvailable = ($rawUserinfo !== '' && $parsed['found']);
    $username = mirzaExtractUsernameFromSubscription(['url' => $url, 'headers' => $headers, 'body' => $body]);
    $displayName = mirzaExtractDisplayNameFromSubscription(['url' => $url, 'headers' => $headers, 'body' => $body]);

    $upload = (int) $parsed['upload'];
    $download = (int) $parsed['download'];
    $total = (int) $parsed['total'];
    $expire = (int) $parsed['expire'];
    $used = $upload + $download;
    $remaining = $total > 0 ? max(0, $total - $used) : 0;
    $unlimitedTraffic = ($total <= 0) && $trafficAvailable;
    $unlimitedExpiry = ($expire <= 0);

    $status = null;
    if ($trafficAvailable) {
        if ($expire > 0 && $expire < time()) {
            $status = 'expired';
        } elseif ($total > 0 && $used >= $total) {
            $status = 'limited';
        } else {
            $status = 'active';
        }
    }

    return [
        'ok' => true,
        'username' => $username,
        'display_name' => $displayName,
        'upload' => $upload,
        'download' => $download,
        'total' => $total,
        'data_limit' => $total,
        'used_traffic' => $used,
        'remaining_traffic' => $remaining,
        'expire' => $expire,
        'unlimited_traffic' => $unlimitedTraffic,
        'unlimited_expiry' => $unlimitedExpiry,
        'traffic_available' => $trafficAvailable,
        'status' => $status,
        'fetched_at' => time(),
        'error' => null,
    ];
}

function importSubDeleteService(string $userId, string $idInvoice, string $username): bool
{
    global $pdo;
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("DELETE FROM service_other WHERE id_user = ? AND username = ? AND type = 'import_sub'");
        $stmt->execute([$userId, $username]);
        $stmt = $pdo->prepare("DELETE FROM invoice WHERE id_invoice = ? AND id_user = ?");
        $stmt->execute([$idInvoice, $userId]);
        if ($stmt->rowCount() !== 1) {
            $pdo->rollBack();
            return false;
        }
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("importSubDeleteService failed: " . $e->getMessage());
        return false;
    }
}

function importSubDeny(int $rid, int $decidedBy, string $reason = ''): string
{
    global $textbotlang;
    $row = select('import_request', '*', 'id', $rid, 'select');
    if (!$row || $row['status'] !== 'pending') {
        return $textbotlang['Admin']['importSub']['alreadyReviewed'] ?? 'This request was already reviewed.';
    }
    update('import_request', 'status', 'denied', 'id', $rid);
    update('import_request', 'decided_by', (string) $decidedBy, 'id', $rid);
    update('import_request', 'decided_at', (string) time(), 'id', $rid);
    $reason = $reason !== '' ? $reason : ($textbotlang['users']['importSub']['deniedDefault'] ?? 'on admin review.');
    $msg = strtr($textbotlang['users']['importSub']['deniedNotify'] ?? "❌ Your import request was not approved ({reason}). Please buy a new subscription from the bot.", [
        '{reason}' => $reason,
    ]);
    sendmessage((int) $row['id_user'], $msg, null, 'HTML');
    return $msg;
}

function maybeRewardReferrer(int $referrerId, int $newCount): void
{
    global $pdo, $setting, $ManagePanel;

    $config = json_decode((string) ($setting['referral_rewards'] ?? '{}'), true);
    $threshold = (int) ($config['threshold'] ?? 0);
    $volume = (int) ($config['volume'] ?? 0);
    $time = (int) ($config['time'] ?? 0);
    if ((string) ($config['status'] ?? 'off') !== 'on' || $threshold <= 0 || $newCount < $threshold) {
        return;
    }
    if ($volume <= 0 && $time <= 0) {
        return;
    }
    $invoices = select('invoice', 'username, Service_location', 'id_user', $referrerId, 'fetchAll');
    if (!is_array($invoices) || $invoices === []) {
        return;
    }
    $username = (string) ($invoices[0]['username'] ?? '');
    $panelName = (string) ($invoices[0]['Service_location'] ?? '');
    if ($username === '' || $panelName === '') {
        return;
    }
    $panel = select('marzban_panel', '*', 'name_panel', $panelName, 'select');
    if (empty($panel['code_panel']) || !isset($ManagePanel)) {
        return;
    }
    $dataForDatabase = json_encode([
        'volume_value' => $volume,
        'time_value' => $time,
    ]);
    $output = ['status' => true];
    if ($volume > 0) {
        $output['volume'] = $ManagePanel->extra_volume($username, $panel['code_panel'], $volume);
    }
    if ($time > 0) {
        $output['time'] = $ManagePanel->extra_time($username, $panel['code_panel'], $time);
    }
    $stmt = $pdo->prepare('INSERT IGNORE INTO service_other (id_user, username, value, type, time, price, output, status) VALUES (:id_user, :username, :value, :type, :time, :price, :output, :status)');
    $stmt->execute([
        ':id_user' => $referrerId,
        ':username' => $username,
        ':value' => $dataForDatabase,
        ':type' => 'referral_reward',
        ':time' => date('Y/m/d H:i:s'),
        ':price' => 0,
        ':output' => json_encode($output),
        ':status' => 'paid',
    ]);
    clearSelectCache('service_other');
    try {
        $lang = languagechange();
        $text = sprintf($lang['users']['affiliates']['referralReward'] ?? '🎁 Referral reward', $newCount, $volume, $time);
        sendmessage($referrerId, $text, null, 'html');
    } catch (\Throwable $e) {
        error_log('Referral reward notify failed: ' . $e->getMessage());
    }
}

function panelHiddenForTier(array $panel, string $agentTier): bool
{
    $hideTiers = json_decode((string) ($panel['hide_tiers'] ?? ''), true);
    if (!is_array($hideTiers) || $hideTiers === []) {
        return false;
    }
    return in_array($agentTier, $hideTiers, true);
}

function extend_product_keyboard(array $invoice, array $user, ?string $category, ?string $month, string $backCallback): string
{
    global $pdo, $textbotlang;
    $sql = "SELECT * FROM product WHERE (Location = :loc OR Location = '/all') AND agent = :agent AND one_buy_status = '0'";
    $params = [':loc' => $invoice['Service_location'], ':agent' => $user['agent']];
    if ($category !== null) {
        $sql .= " AND category = :category";
        $params[':category'] = $category;
    }
    if ($month !== null && $month !== '') {
        $sql .= " AND Service_time = :monthe";
        $params[':monthe'] = $month;
    }
    $sql .= " ORDER BY display_order, id";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $showPrice = select("shopSetting", "value", "Namevalue", "statusshowprice", "select")['value'] ?? '';
    $rows = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $hidden = json_decode((string) ($row['hide_panel'] ?? ''), true);
        if (is_array($hidden) && in_array($invoice['Service_location'], $hidden))
            continue;
        $price = applyGlobalSale($row['price_product']);
        if (intval($user['pricediscount']) != 0)
            $price = $price - ($price * $user['pricediscount']) / 100;
        $label = $row['name_product'];
        if ($showPrice != "offshowprice")
            $label .= " - " . number_format($price) . $textbotlang['common']['labels']['tomanUnit'];
        $rows[] = [
            'code_product' => $row['code_product'],
            'row' => [['text' => $label, 'callback_data' => "serviceextendselect_" . $row['code_product']]],
        ];
    }
    $rows = sortByUserPreference($rows, userActionCounts($invoice['id_user'], 'extend'), 'code_product');
    $favoriteCode = favoriteActionValue($invoice['id_user'], 'extend');
    $kb = ['inline_keyboard' => []];
    foreach ($rows as $index => $row) {
        if ($index === 0 && $favoriteCode !== null && (string) $row['code_product'] === (string) $favoriteCode) {
            $row['row'][0]['text'] = '🔥 ' . $row['row'][0]['text'];
        }
        $kb['inline_keyboard'][] = $row['row'];
    }
    if ($invoice['name_product'] == $textbotlang['users']['customSellVolume']['btnVolume'] || $invoice['name_product'] == $textbotlang['users']['customSellVolume']['btnService']) {
        $kb['inline_keyboard'][] = [['text' => $textbotlang['keyboard']['selectCurrentService'], 'callback_data' => "serviceextendselect_pre"]];
    }
    $kb['inline_keyboard'][] = [['text' => $textbotlang['keyboard']['backToPreviousMenu'], 'callback_data' => $backCallback]];
    return json_encode($kb);
}
