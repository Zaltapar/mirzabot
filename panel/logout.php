<?php
require_once __DIR__ . '/inc/config.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    if (empty($_SESSION['admin_user'])) {
        header('Location: login.php');
        exit;
    }
    ?>
    <!DOCTYPE html>
    <html lang="fa" dir="rtl">

    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width,initial-scale=1">
        <title><?= $textbotlang['panel']['layoutPageTitleLogout'] ?></title>
        <link rel="stylesheet" href="css/style.css">
    </head>

    <body>
        <main class="content" style="max-width:420px;margin:12vh auto">
            <div class="card" style="padding:28px;text-align:center">
                <h1 style="margin-bottom:10px"><?= $textbotlang['panel']['layoutPageTitleLogout'] ?></h1>
                <p class="lede" style="margin-bottom:20px"><?= $textbotlang['panel']['layoutNavUsers'] ?></p>
                <form method="POST" action="logout.php" style="display:flex;gap:10px;justify-content:center">
                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                    <button type="submit"
                        class="btn btn-no"><?= $textbotlang['panel']['layoutPageTitleLogout'] ?></button>
                    <a href="index.php" class="btn btn-ghost"><?= $textbotlang['panel']['layoutNavServices'] ?></a>
                </form>
            </div>
        </main>
    </body>

    </html>
    <?php
    exit;
}

csrf_check_post();

$_SESSION = [];
setcookie(session_name(), '', [
    'expires' => time() - 42000,
    'path' => '/',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_destroy();

header('Location: login.php');
exit;
