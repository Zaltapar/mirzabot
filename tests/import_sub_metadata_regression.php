<?php
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void {
    global $fail;
    echo ($ok ? "[PASS] " : "[FAIL] ") . $name . "\n";
    if (!$ok) { $fail++; }
}
function src(string $path): string {
    $content = @file_get_contents($path);
    return $content === false ? '' : $content;
}

$tmp = sys_get_temp_dir() . '/mirza_meta_' . uniqid();
mkdir($tmp);
file_put_contents($tmp . '/config.php', "<?php\n"
    . "\$request_exec_timeout=null;\n"
    . "\$request_ssl_verify=true;\n"
    . "\$panel_socks_proxy='';\n"
    . "try {\$pdo=new PDO('sqlite::memory:');} catch(Exception \$e){die(\$e->getMessage());}\n"
    . "\$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);\n"
    . "\$pdo->exec('CREATE TABLE service_other (id INTEGER PRIMARY KEY AUTOINCREMENT, id_user TEXT, username TEXT, value TEXT, time TEXT, price TEXT, type TEXT, status TEXT, output TEXT, payable_amount TEXT, id_payment TEXT)');\n"
    . "\$APIKEY='';\n\$adminnumber='';\n\$domainhosts='';\n\$usernamebot='';\n\$fx_rate_url='';\n\$options=[];\n\$dsn='';\n");
set_include_path($tmp . PATH_SEPARATOR . $root . PATH_SEPARATOR . get_include_path());
require_once $root . '/function.php';

$raw = mirzaParseSubscriptionUserinfoString('upload=100; download=200; total=1000; expire=1700000000');
check('userinfo semicolon: used=300', $raw['upload'] + $raw['download'] === 300);
check('userinfo semicolon: total=1000', $raw['total'] === 1000);
check('userinfo semicolon: expire parsed', $raw['expire'] === 1700000000);
check('userinfo semicolon: found', $raw['found'] === true);

$raw2 = mirzaParseSubscriptionUserinfoString('upload=10, download=20, total=100, expire=1800000000000');
check('userinfo comma separators work', $raw2['upload'] === 10 && $raw2['download'] === 20 && $raw2['total'] === 100);
check('userinfo expire ms normalized', $raw2['expire'] === 1800000000);

$raw3 = mirzaParseSubscriptionUserinfoString('upload=5; download=5; total=0; expire=0');
check('userinfo zero total => 0', $raw3['total'] === 0);
check('userinfo zero expire => 0', $raw3['expire'] === 0);

$raw4 = mirzaParseSubscriptionUserinfoString('');
check('userinfo empty => not found', $raw4['found'] === false);

$raw5 = mirzaParseSubscriptionUserinfoString('garbage=1; upload=x; download=10');
check('userinfo malformed values ignored, valid parsed', $raw5['download'] === 10 && $raw5['upload'] === 0);

check('CD filename .txt stripped', mirzaExtractUsernameFromSubscription(['url'=>'https://x/sub', 'headers'=>['Content-Disposition'=>'attachment; filename="john.txt"'], 'body'=>'']) === 'john');
check('CD filename* preferred', mirzaExtractUsernameFromSubscription(['url'=>'https://x/sub', 'headers'=>['Content-Disposition'=>"attachment; filename=\"old\"; filename*=UTF-8''newuser"], 'body'=>'']) === 'newuser');
check('CD percent-decode', mirzaExtractUsernameFromSubscription(['url'=>'https://x/sub', 'headers'=>['Content-Disposition'=>"attachment; filename*=UTF-8''a%2db"], 'body'=>'']) === 'a-b');
check('reject generic CD filename', mirzaExtractUsernameFromSubscription(['url'=>'https://x/sub', 'headers'=>['Content-Disposition'=>'attachment; filename="subscription.txt"'], 'body'=>'']) === null);
check('reject UUID CD filename', mirzaExtractUsernameFromSubscription(['url'=>'https://x/sub', 'headers'=>['Content-Disposition'=>'attachment; filename="123e4567-e89b-12d3-a456-426614174000.txt"'], 'body'=>'']) === null);

$jwt = 'eyJhbGciOiJIUzI1NiJ9.' . rtrim(strtr(base64_encode(json_encode(['sub'=>'marzuser'])), '+/', '-_'), '=') . '.sig';
check('Marzban JWT sub extracted', mirzaExtractUsernameFromSubscription(['url'=>'https://panel.example/sub/' . $jwt, 'headers'=>[], 'body'=>'']) === 'marzuser');

check('Marzneshin /sub/user/key', mirzaExtractUsernameFromSubscription(['url'=>'https://panel.example/sub/alice/secretkey', 'headers'=>[], 'body'=>'']) === 'alice');
check('single /sub/bob', mirzaExtractUsernameFromSubscription(['url'=>'https://panel.example/sub/bob', 'headers'=>[], 'body'=>'']) === 'bob');
check('reject uuid single segment', mirzaExtractUsernameFromSubscription(['url'=>'https://panel.example/sub/123e4567-e89b-12d3-a456-426614174000', 'headers'=>[], 'body'=>'']) === null);
check('reject 32-hex single segment', mirzaExtractUsernameFromSubscription(['url'=>'https://panel.example/sub/' . str_repeat('a', 32), 'headers'=>[], 'body'=>'']) === null);

$existing = ['status' => 'imported', 'foo' => 'bar'];
$meta = ['ok' => true, 'username' => 'u', 'traffic_available' => true];
$merged = mirzaMergeImportSubOutput($existing, $meta);
check('merge preserves status imported', ($merged['status'] ?? '') === 'imported');
check('merge preserves other keys', ($merged['foo'] ?? '') === 'bar');
check('merge stores meta', isset($merged['meta']) && $merged['meta'] === $meta);
check('extract meta from output', mirzaImportSubExtractMeta(['output' => json_encode($merged)]) === $meta);

check('stale when no meta', mirzaImportSubMetadataStale(null) === true);
check('stale when old', mirzaImportSubMetadataStale(['fetched_at' => time() - 120]) === true);
check('not stale when fresh', mirzaImportSubMetadataStale(['fetched_at' => time()]) === false);

$bad = mirzaFetchSubscriptionMetadata('http://127.0.0.1/x');
check('fetch unsafe url returns ok false', $bad['ok'] === false);
check('fetch unsafe url error safe', $bad['error'] === 'unsafe_url');

$rawBody = mirzaExtractSubscriptionUserinfoRaw([], "#subscription-userinfo: upload=7; download=3; total=20; expire=0");
$parsedBody = mirzaParseSubscriptionUserinfoString($rawBody);
check('body fallback userinfo parsed', $parsedBody['upload'] === 7 && $parsedBody['download'] === 3 && $parsedBody['total'] === 20);

$miniapp = src($root . '/api/miniapp.php');
$functions = src($root . '/function.php');
$frontendDetail = src($root . '/app-src/src/screens/service-detail.tsx');
$frontendHome = src($root . '/app-src/src/screens/home.tsx');
$frontendServices = src($root . '/app-src/src/screens/services.tsx');
$types = src($root . '/app-src/src/lib/types.ts');

$invoicesSrc = '';
$pos = strpos($miniapp, 'function mini_invoices');
if ($pos !== false) { $end = strpos($miniapp, 'function mini_service'); $invoicesSrc = $end === false ? substr($miniapp, $pos) : substr($miniapp, $pos, $end - $pos); }
check('mini_invoices reads stored metadata', strpos($invoicesSrc, 'mirzaImportSubExtractMeta') !== false);
check('mini_invoices has real_username', strpos($invoicesSrc, "'real_username'") !== false);

$serviceSrc = '';
$pos = strpos($miniapp, 'function mini_service');
if ($pos !== false) { $end = strpos($miniapp, 'function mini_user_info'); $serviceSrc = $end === false ? substr($miniapp, $pos) : substr($miniapp, $pos, $end - $pos); }
check('mini_service uses metadata', strpos($serviceSrc, 'mirzaImportSubExtractMeta') !== false);
check('mini_service has traffic_available', strpos($serviceSrc, "'traffic_available'") !== false);
check('mini_service has real_username', strpos($serviceSrc, "'real_username'") !== false);
check('mini_service gates cached on ok', strpos($serviceSrc, "\$hasMeta = is_array(\$meta) && !empty(\$meta['ok'])") !== false);
check('mini_invoices gates snapshot on ok', strpos($invoicesSrc, "\$hasSnapshot = is_array(\$meta) && !empty(\$meta['ok'])") !== false);

check('import approval stores metadata', strpos($functions, 'mirzaFetchSubscriptionMetadata($subUrl)') !== false);
check('frontend types have real_username', strpos($types, 'real_username?') !== false);
check('frontend detail uses real_username', strpos($frontendDetail, 'data.real_username') !== false);
check('frontend home uses real_username', strpos($frontendHome, 'primary.real_username') !== false);
check('frontend home prefers service.data real_username', strpos($frontendHome, "service.data?.real_username || primary.real_username") !== false);
check('frontend services uses real_username', strpos($frontendServices, 'invoice.real_username') !== false);
check('frontend detail uses traffic_available', strpos($frontendDetail, 'traffic_available') !== false);

if ($fail > 0) { echo "FAILED: $fail\n"; exit(1); }
echo "ALL IMPORT SUB METADATA CHECKS PASSED\n";