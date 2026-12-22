<?php

// Include-only library (loaded by run.php, function.php, keyboard.php and
// the installer checks) with no side effects: it is deliberately NOT passed
// through cronbot/guard.php, which would break web pages that merely include
// it to build cron commands. Each job entrypoint guards itself instead.

function mirza_cron_jobs(): array
{
    return [
        ['job' => 'croncard', 'schedule' => '*/1 * * * *', 'title' => 'تأیید خودکار رسید کارت به کارت'],
        ['job' => 'NoticationsService', 'schedule' => '*/1 * * * *', 'title' => 'ارسال اعلان‌های ربات'],
        ['job' => 'sendmessage', 'schedule' => '*/1 * * * *', 'title' => 'صف ارسال پیام همگانی'],
        ['job' => 'smartmessage', 'schedule' => '*/1 * * * *', 'title' => 'قوانین پیام‌رسانی هوشمند'],
        ['job' => 'activeconfig', 'schedule' => '*/1 * * * *', 'title' => 'فعال‌سازی سرویس‌های خریداری‌شده'],
        ['job' => 'disableconfig', 'schedule' => '*/1 * * * *', 'title' => 'غیرفعال‌سازی سرویس‌های منقضی'],
        ['job' => 'iranpay1', 'schedule' => '*/1 * * * *', 'title' => 'پیگیری پرداخت‌های ایران‌پی'],
        ['job' => 'gift', 'schedule' => '*/2 * * * *', 'title' => 'پردازش کدهای هدیه'],
        ['job' => 'configtest', 'schedule' => '*/2 * * * *', 'title' => 'مدیریت سرویس‌های تست'],
        ['job' => 'plisio', 'schedule' => '*/3 * * * *', 'title' => 'پیگیری پرداخت‌های ارز دیجیتال'],
        ['job' => 'payment_expire', 'schedule' => '*/5 * * * *', 'title' => 'انقضای فاکتورهای پرداخت‌نشده'],
        ['job' => 'payment_reconcile', 'schedule' => '*/5 * * * *', 'title' => 'پیگیری پرداخت‌های موفق بدون تحویل سرویس'],
        // Cron schedule for autoextend is */5 * * * * (selection gate: now - 240).
        ['job' => 'autoextend', 'schedule' => '*/5 * * * *', 'title' => 'تمدید خودکار سرویس‌ها'],
        ['job' => 'alert_balance', 'schedule' => '*/2 * * * *', 'title' => 'هشدار کمبود موجودی کیف پول'],
        ['job' => 'optimize_order', 'schedule' => '*/30 * * * *', 'title' => 'پاکسازی فاکتورهای رها شده'],
        ['job' => 'statusday', 'schedule' => '*/15 * * * *', 'title' => 'گزارش وضعیت روزانه'],
        ['job' => 'on_hold', 'schedule' => '*/15 * * * *', 'title' => 'سرویس‌های در حالت انتظار'],
        ['job' => 'uptime_node', 'schedule' => '*/15 * * * *', 'title' => 'پایش وضعیت نودها'],
        ['job' => 'uptime_panel', 'schedule' => '*/15 * * * *', 'title' => 'پایش وضعیت پنل‌ها'],
        ['job' => 'expireagent', 'schedule' => '*/30 * * * *', 'title' => 'انقضای اشتراک نمایندگان'],
        ['job' => 'agent_payg', 'schedule' => '*/10 * * * *', 'title' => 'تسویه PAYG نمایندگان'],
        ['job' => 'agentfloor', 'schedule' => '*/10 * * * *', 'title' => 'حداقل فروش دوره نمایندگان'],
        ['job' => 'backupbot', 'schedule' => '0 */5 * * *', 'title' => 'پشتیبان‌گیری ربات‌ساز'],
        ['job' => 'lottery', 'schedule' => '*/1 * * * *', 'title' => 'قرعه‌کشی و امتیازات'],
        ['job' => 'owner_inactive', 'schedule' => '0 4 * * *', 'title' => 'غیرفعال‌سازی ربات در صورت عدم فعالیت مدیر'],
        ['job' => 'cleanup_unused', 'schedule' => '30 4 * * *', 'title' => 'پاک‌سازی اشتراک‌های بلااستفاده'],
    ];
}

function mirza_cron_dispatcher_path(): string
{
    return __DIR__ . '/run.php';
}

function mirza_cron_stagger_seconds(string $seed = ''): int
{
    if ($seed === '') {
        $seed = dirname(__DIR__);
    }

    return (int) (sprintf('%u', crc32($seed)) % 20);
}

function mirza_cron_php_binary(): string
{
    $php = PHP_BINDIR . '/php';
    if (is_executable($php)) {
        return $php;
    }
    if (defined('PHP_BINARY') && PHP_BINARY !== '' && is_executable(PHP_BINARY)) {
        return PHP_BINARY;
    }
    if (is_executable('/usr/bin/php')) {
        return '/usr/bin/php';
    }

    return 'php';
}

function mirza_cron_dispatcher_command(string $seed = ''): string
{
    $sleep = mirza_cron_stagger_seconds($seed);
    $php = mirza_cron_php_binary();
    $path = mirza_cron_dispatcher_path();

    return '* * * * * sleep ' . $sleep . '; ' . $php . ' ' . $path . ' >/dev/null 2>&1';
}

function mirza_cron_dispatcher_curl_command(string $baseUrl): string
{
    $url = rtrim($baseUrl, '/') . '/cronbot/run.php';

    // Web (curl) dispatch is only accepted by cronbot/run.php when the
    // request carries the configured cron secret (see cronbot/guard.php).
    // Append it when one is configured; the CLI dispatcher command above
    // needs no secret because the guard always allows the CLI SAPI.
    require_once __DIR__ . '/guard.php';
    $secret = mirza_cron_configured_secret();
    if ($secret !== '') {
        $url .= (strpos($url, '?') === false ? '?' : '&') . 'secret=' . rawurlencode($secret);
    }

    return '* * * * * curl -s ' . $url . ' > /dev/null 2>&1';
}
