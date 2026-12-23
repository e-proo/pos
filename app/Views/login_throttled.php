<?php
$locale = current_language_code();
$rtl = preg_match('/^(ar|fa|he|ur|ckb)(-|$)/i', $locale) === 1;
?>
<!doctype html>
<html lang="<?= esc($locale, 'attr') ?>" dir="<?= $rtl ? 'rtl' : 'ltr' ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title><?= esc(lang('Login.login')) ?></title>
    <?= view('partial/app_icon') ?>
    <style>
        body{margin:0;background:#eef4f1;color:#103d31;font-family:system-ui,sans-serif;min-height:100vh;display:grid;place-items:center;padding:16px;box-sizing:border-box}
        main{width:min(100%,420px);box-sizing:border-box;background:white;border:1px solid #cfddd6;border-radius:16px;padding:24px;text-align:center}
        img{width:68px;height:68px} h1{font-size:1.3rem} p{line-height:1.65}
        a{display:inline-flex;min-height:44px;align-items:center;padding:0 18px;border-radius:9px;background:#14634e;color:white;text-decoration:none}
    </style>
</head>
<body>
    <main role="alert">
        <img src="<?= esc(base_url('images/storefront.svg'), 'attr') ?>" alt="">
        <h1><?= esc(lang('Login.login')) ?></h1>
        <p><?= esc($message) ?></p>
        <?php if ($retry > 0): ?>
            <p>⏱ <bdi><?= (int) $retry ?></bdi> <?= $rtl ? 'ثانية' : 'seconds' ?></p>
        <?php endif; ?>
        <a href="<?= esc(site_url('login'), 'attr') ?>"><?= esc(lang('Login.login')) ?></a>
    </main>
</body>
</html>
