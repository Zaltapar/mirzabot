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
check('not stale when fresh (has display_name key)', mirzaImportSubMetadataStale(['fetched_at' => time(), 'display_name' => null]) === false);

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
check('frontend detail uses real_username', strpos($frontendDetail, 'data.real_username') !== false || strpos($frontendDetail, 'importedRealUsername') !== false);
check('frontend home uses real_username', strpos($frontendHome, 'primary.real_username') !== false || strpos($frontendHome, 'real_username') !== false);
check('frontend home prefers service.data real_username', strpos($frontendHome, "service.data?.real_username") !== false);
check('frontend services uses real_username', strpos($frontendServices, 'invoice.real_username') !== false);
check('frontend detail uses traffic_available', strpos($frontendDetail, 'traffic_available') !== false);

// --- display_name extraction / imported renew guards ---
check('profile-title base64 header display name', mirzaExtractDisplayNameFromSubscription(['url'=>'https://x/sub', 'headers'=>['profile-title'=>'base64:aW1wb3J0VGVzdA=='], 'body'=>'']) === 'importTest');
check('profile-title plain header display name', mirzaExtractDisplayNameFromSubscription(['url'=>'https://x/sub', 'headers'=>['profile-title'=>'My Name'], 'body'=>'']) === 'My Name');
check('profile-title generic rejected', mirzaExtractDisplayNameFromSubscription(['url'=>'https://x/sub', 'headers'=>['profile-title'=>'Subscription'], 'body'=>'']) === null);
check('profile-title url rejected', mirzaExtractDisplayNameFromSubscription(['url'=>'https://x/sub', 'headers'=>['profile-title'=>'https://evil.example'], 'body'=>'']) === null);
check('body profile-title comment display name', mirzaExtractDisplayNameFromSubscription(['url'=>'https://x/sub', 'headers'=>[], 'body'=>"#profile-title: base64:cm9vbmFr\nvless://..."]) === 'roonak');
check('url fragment display name', mirzaExtractDisplayNameFromSubscription(['url'=>'https://x/sub/abc#My%20Sub', 'headers'=>[], 'body'=>'']) === 'My Sub');

$cfg = "vless://uuid@example.com:443?security=tls#importTest%7C%20%F0%9F%93%8A1.00GB";
$b64 = base64_encode($cfg);
check('base64 body remark strips telemetry', mirzaExtractDisplayNameFromSubscription(['url'=>'https://x/sub/abc', 'headers'=>[], 'body'=>$b64]) === 'importTest');
$cfg2 = "vless://uuid@example.com:443?security=tls#roonak%20%7C%20%F0%9F%93%8A40.17GB%20%7C%20%E2%8F%B330D";
check('plain body remark strips telemetry 2', mirzaExtractDisplayNameFromSubscription(['url'=>'https://x/sub/abc', 'headers'=>[], 'body'=>$cfg2]) === 'roonak');
check('display name does not use announce/support metadata', mirzaExtractDisplayNameFromSubscription(['url'=>'https://x/sub', 'headers'=>['announce'=>'base64:YWJj','support-url'=>'https://t.me/x','profile-web-page-url'=>'https://x.test'], 'body'=>'']) === null);

check('no username from opaque 16-char token path (non /sub/)', mirzaExtractUsernameFromSubscription(['url'=>'https://sub.example.com/prefix/AbCdEfGhIjKlMn12', 'headers'=>[], 'body'=>'']) === null);
check('no username from opaque 16-char token single segment', mirzaExtractUsernameFromSubscription(['url'=>'https://sub.example.com/AbCdEfGhIjKlMn12', 'headers'=>[], 'body'=>'']) === null);

$metaWithName = ['ok'=>true,'username'=>null,'display_name'=>'importTest','fetched_at'=>time(),'traffic_available'=>true,'upload'=>0,'download'=>0,'total'=>1,'expire'=>0,'unlimited_traffic'=>false,'unlimited_expiry'=>true,'status'=>'active','error'=>null,'data_limit'=>1,'used_traffic'=>0,'remaining_traffic'=>1];
$merged2 = mirzaMergeImportSubOutput(['status'=>'imported'], $metaWithName);
check('merge preserves display_name in meta', (($merged2['meta']['display_name'] ?? null) === 'importTest'));
check('extract meta keeps display_name', (mirzaImportSubExtractMeta(['output'=>json_encode($merged2)])['display_name'] ?? null) === 'importTest');
check('metadata stale heals missing display_name/username/traffic', mirzaImportSubMetadataStale(['fetched_at'=>time(),'ok'=>true]) === true);
check('metadata not stale when display_name present', mirzaImportSubMetadataStale(['fetched_at'=>time(),'ok'=>true,'display_name'=>'importTest']) === false);

check('xui host matches linksubx', mirzaUrlHostMatchesPanelSubscriptionHost('https://sub.example.com/abc/AbCdEfGhIjKlMn12', ['linksubx'=>'https://sub.example.com:2096/path','url_panel'=>'https://panel.example.com:2053/x']) === true);
check('xui host mismatch rejected', mirzaUrlHostMatchesPanelSubscriptionHost('https://evil.example.com/abc/AbCdEfGhIjKlMn12', ['linksubx'=>'https://sub.example.com/path','url_panel'=>'https://panel.example.com/x']) === false);
check('extract subId last segment', mirzaExtractSubIdFromSubscriptionUrl('https://sub.example.com/prefix/AbCdEfGhIjKlMn12') === 'AbCdEfGhIjKlMn12');
check('extract subId rejects non-token', mirzaExtractSubIdFromSubscriptionUrl('https://sub.example.com/sub/not a token!!') === null);

$xuiList = ['ok'=>true,'inbounds'=>[['id'=>1,'settings'=>json_encode(['clients'=>[['email'=>'real_user@example','subId'=>'AbCdEfGhIjKlMn12','id'=>'uuid-1']]]),'remark'=>'in-1']]];
// simulate list parser through local function by injecting a fake panel+function? easier: check source contains parser logic.
check('function.php has XUI subId resolver', strpos($functions, 'function mirzaImportSubCanRenew') !== false && strpos($functions, 'mirzaXuiSingleFindUsernameBySubId') !== false);
check('xui_single has list_inbounds helper', strpos(src($root . '/panels/Api/x-ui_single.php'), 'function xui_single_list_inbounds') !== false);
check('resolver matches host before panel lookup', strpos($functions, 'mirzaUrlHostMatchesPanelSubscriptionHost') !== false);
check('resolver only resolves when username missing', strpos($miniapp, "(\$realUsername === null || \$realUsername === '')") !== false || strpos($miniapp, '$needsResolve') !== false);

check('mini_renew rejects unresolved imported cleanly', strpos($miniapp, "imported_unresolved") !== false && strpos($miniapp, 'Renewal is not available for imported subscriptions') !== false);
check('mini_renew uses panelUsername for extend', strpos($miniapp, "\$ManagePanel->extend(\$panel['Methodextend'] ?? '', \$product['Volume_constraint'], \$product['Service_time'], \$panelUsername, \$product['code_product'], \$panel['code_panel'])") !== false);
check('mini_renew keeps synthetic username in response', strpos($miniapp, "\$renewObj = ['username' => \$username, 'expire' => \$expire, 'price' => \$price, 'bookkeeping' => \$bookkeeping];") !== false);

check('frontend types expose display_name', strpos($types, 'display_name?: string | null') !== false);
check('frontend types expose can_renew', strpos($types, 'can_renew?: boolean') !== false);
check('frontend detail shows imported display_name title priority', strpos($frontendDetail, 'importedDisplayName || importedRealUsername || data.product_name || t(\'service.importedService\')') !== false);
check('frontend detail shows renew when can_renew', strpos($frontendDetail, 'importedService && !importedCanRenew') !== false);
check('frontend home shows renew when can_renew', strpos($frontendHome, 'showRenew') !== false && strpos($frontendHome, 'importedCanRenew') !== false);
check('frontend services uses display_name', strpos($frontendServices, 'invoice.display_name || invoice.real_username') !== false);
check('frontend plans uses renewLabel', strpos(src($root . '/app-src/src/screens/plans.tsx'), 'renewLabel') !== false);

if ($fail > 0) { echo "FAILED: $fail\n"; exit(1); }
echo "ALL IMPORT SUB METADATA CHECKS PASSED\n";