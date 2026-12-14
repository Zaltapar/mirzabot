<?php
/**
 * Shared CLI-or-secret guard for cronbot entrypoints (and table.php).
 *
 * Include-only library: loading this file has no side effects beyond function
 * definitions, so it is safe to require from entrypoints AND from test
 * harnesses. Enforcement is explicit via mirza_cron_guard_or_exit().
 *
 * Access rule:
 *  - CLI SAPI (cli/phpdbg): always allowed.
 *  - Any other SAPI (web): allowed only when a non-empty operator secret is
 *    configured AND the request presents the same secret. Fails closed
 *    (403 + exit) when no secret is configured.
 *
 * Secret sources, in order:
 *  1. Environment variable MIRZA_CRON_SECRET (getenv / $_SERVER / $_ENV).
 *  2. $cron_secret / $MIRZA_CRON_SECRET / $mirza_cron_secret already present
 *     in $GLOBALS (i.e. config.php was loaded before the guard ran).
 *  3. A literal string assignment `$cron_secret = '...';` (or the $GLOBALS
 *     form) parsed out of ../config.php WITHOUT executing it, so the guard
 *     can run before the config/database bootstrap.
 *
 * The presented secret is read from the `secret` / `cron_secret` /
 * `mirza_cron_secret` GET or POST parameter, or the
 * X-Mirza-Cron-Secret / X-Cron-Secret header. Cookies are never consulted.
 */

function mirza_cron_configured_secret(): string
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }

    $candidates = [];
    $env = getenv('MIRZA_CRON_SECRET');
    if (is_string($env) && $env !== '') {
        $candidates[] = $env;
    }
    foreach ([$_SERVER['MIRZA_CRON_SECRET'] ?? null, $_ENV['MIRZA_CRON_SECRET'] ?? null] as $value) {
        if (is_string($value) && $value !== '') {
            $candidates[] = $value;
        }
    }
    foreach (['cron_secret', 'MIRZA_CRON_SECRET', 'mirza_cron_secret'] as $key) {
        $value = $GLOBALS[$key] ?? null;
        if (is_string($value) && $value !== '') {
            $candidates[] = $value;
        }
    }
    if ($candidates !== []) {
        $cached = $candidates[0];
        return $cached;
    }

    $cached = mirza_cron_secret_from_config_file();
    return $cached;
}

/** Parse a literal `$cron_secret = '...';` assignment from ../config.php. */
function mirza_cron_secret_from_config_file(): string
{
    $configFile = dirname(__DIR__) . '/config.php';
    if (!is_file($configFile)) {
        return '';
    }
    $source = @file_get_contents($configFile);
    if (!is_string($source) || $source === '') {
        return '';
    }

    $var = '(?:cron_secret|MIRZA_CRON_SECRET|mirza_cron_secret)';
    $literal = '\'([^\']*)\'|"((?:[^"\\\\]|\\\\.)*)"';
    // Anchored to line starts so a commented-out example assignment in
    // config.php cannot shadow the real one.
    $patterns = [
        '/^[ \t]*\$' . $var . '\s*=\s*(?:' . $literal . ')/m',
        '/^[ \t]*\$GLOBALS\s*\[\s*[\'"]' . $var . '[\'"]\s*\]\s*=\s*(?:' . $literal . ')/m',
    ];
    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $source, $m) !== 1) {
            continue;
        }
        if (isset($m[1]) && $m[1] !== '') {
            return $m[1];
        }
        if (isset($m[2]) && $m[2] !== '') {
            $decoded = @stripcslashes($m[2]);
            return is_string($decoded) ? $decoded : $m[2];
        }
        // An explicitly configured empty string is still "not configured".
        return '';
    }
    return '';
}

/** The secret presented by the current request, or '' when none was sent. */
function mirza_cron_provided_secret(): string
{
    foreach ([ $_GET, $_POST ] as $bag) {
        foreach (['secret', 'cron_secret', 'mirza_cron_secret'] as $key) {
            $value = $bag[$key] ?? null;
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }
    }
    foreach (['HTTP_X_MIRZA_CRON_SECRET', 'HTTP_X_CRON_SECRET'] as $key) {
        $value = $_SERVER[$key] ?? null;
        if (is_string($value) && $value !== '') {
            return $value;
        }
    }
    return '';
}

/**
 * Pure access predicate (extractable for offline tests): CLI always passes;
 * web passes only with a configured secret matched via hash_equals.
 */
function mirza_cron_access_allowed(string $sapi, string $provided, string $configured): bool
{
    if ($sapi === 'cli' || $sapi === 'phpdbg') {
        return true;
    }
    if ($configured === '' || $provided === '') {
        return false;
    }
    return hash_equals($configured, $provided);
}

/** Enforce the guard for the current request; fail closed with 403 + exit. */
function mirza_cron_guard_or_exit(): void
{
    if (mirza_cron_access_allowed(PHP_SAPI, mirza_cron_provided_secret(), mirza_cron_configured_secret())) {
        return;
    }
    if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
    }
    exit('Forbidden');
}
