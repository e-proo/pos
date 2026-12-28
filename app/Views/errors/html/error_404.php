<?php

use Config\App;

$app = config(App::class);
$basePath = trim((string) parse_url($app->baseURL, PHP_URL_PATH), '/');
$indexPage = trim($app->indexPage, '/');
$homePath = '/' . ($basePath === '' ? '' : $basePath . '/') . $indexPage;
?>
<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>الصفحة غير موجودة | نقاط البيع</title>
    <style>
        * { box-sizing: border-box; }
        body {
            display: grid;
            place-items: center;
            min-height: 100vh;
            min-height: 100svh;
            margin: 0;
            padding: 1rem;
            background: #edf4f0;
            color: #193c32;
            font: 1rem/1.7 system-ui, Tahoma, Arial, sans-serif;
        }
        main {
            width: min(100%, 33rem);
            padding: clamp(1.5rem, 6vw, 3rem);
            border: 1px solid #cbded4;
            border-radius: 1.25rem;
            background: #fff;
            text-align: center;
            box-shadow: 0 12px 36px #193c3212;
        }
        p { margin: 0 0 1.25rem; }
        .code {
            display: inline-block;
            margin-bottom: .5rem;
            padding: .15rem .75rem;
            border-radius: 2rem;
            background: #e4f1ea;
            color: #145440;
            font-weight: 700;
        }
        h1 { margin: 0 0 .5rem; font-size: clamp(1.5rem, 5vw, 2rem); line-height: 1.4; }
        .home {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 44px;
            padding: .6rem 1.25rem;
            border-radius: .65rem;
            background: #105a43;
            color: #fff;
            font-weight: 700;
            text-decoration: none;
        }
        .home:hover { background: #0b4634; }
        .home:focus-visible { outline: 3px solid #105a43; outline-offset: 4px; }
    </style>
</head>
<body>
    <main>
        <p class="code" dir="ltr">404</p>
        <h1>الصفحة غير موجودة</h1>
        <p>قد يكون الرابط غير صحيح أو تغيّر عنوان الصفحة. ارجع إلى الشاشة الرئيسية واختر القسم من القائمة.</p>
        <a class="home" href="<?= esc($homePath, 'attr') ?>">العودة إلى الشاشة الرئيسية</a>
        <footer dir="ltr" style="margin: 1.5rem auto 1rem; text-align: center;">
            <a href="https://opensourcepos.org" target="_blank" rel="noopener noreferrer">Open Source Point of Sale</a>
        </footer>
    </main>
</body>
</html>
