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
$functions = src($root . '/function.php');
$helper = 'function importSubNotifyAdmins';
$helperSrc = '';
$pos = strpos($functions, $helper);
if ($pos !== false) {
    $end = strpos($functions, "\n}\n", $pos);
    $helperSrc = $end === false ? substr($functions, $pos) : substr($functions, $pos, $end - $pos + 3);
}
check('helper exists', strpos($functions, 'function importSubNotifyAdmins') !== false);
check('helper loops admin ids', strpos($helperSrc, 'foreach ($admin_ids as $notifyAdmin)') !== false);
check('helper skips support admins', strpos($helperSrc, '== "support"') !== false);
check('helper sends to private chats', strpos($helperSrc, 'sendmessage($notifyAdmin') !== false);
check('helper includes approve callback', strpos($helperSrc, "importapprove_") !== false);
check('helper includes deny callback', strpos($helperSrc, "importdeny_") !== false);
check('helper escapes values', strpos($helperSrc, 'htmlspecialchars') !== false);
check('helper catches Throwable', substr_count($helperSrc, 'catch (Throwable') >= 2);
$pendingSrc = '';
$p = strpos($functions, 'function importSubSubmitPending');
if ($p !== false) {
    $e = strpos($functions, "\n}\n", $p);
    $pendingSrc = $e === false ? substr($functions, $p) : substr($functions, $p, $e - $p + 3);
}
$urlSrc = '';
$u = strpos($functions, 'function importSubSubmitUrl');
if ($u !== false) {
    $e = strpos($functions, "\n}\n", $u);
    $urlSrc = $e === false ? substr($functions, $u) : substr($functions, $u, $e - $u + 3);
}
check('pending submit calls helper', strpos($pendingSrc, 'importSubNotifyAdmins(') !== false);
check('url submit calls helper', strpos($urlSrc, 'importSubNotifyAdmins(') !== false);
check('pending submit still calls report', strpos($pendingSrc, 'importSubNotifyReport(') !== false);
check('url submit still calls report', strpos($urlSrc, 'importSubNotifyReport(') !== false);
if ($fail > 0) { echo "FAILED: $fail\n"; exit(1); }
echo "ALL IMPORT ADMIN NOTIFY CHECKS PASSED\n";
