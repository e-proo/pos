<?php
/**
 * @var object          $user_info
 * @var array           $allowed_modules
 * @var IncomingRequest $request
 * @var array           $config
 */

use App\Libraries\BuiltAssetTags;
use App\Libraries\PrintFontPolicy;
use App\Libraries\TableExportPolicy;
use CodeIgniter\HTTP\IncomingRequest;
use Config\Services;

$request       = Services::request();
$modern        = env('POS_MODERN_UI', 'on') !== 'off';
$salesLayout   = $modern && !empty($salesLayout);
$reportsLayout = $modern && !empty($reportsLayout);
$locale        = current_language_code();
$rtl           = preg_match('/^(ar|fa|he|ur|ckb)(-|$)/i', $locale) === 1;
$printFont     = PrintFontPolicy::selected($config);
$activeModule  = $request->getUri()->getTotalSegments() > 0 ? $request->getUri()->getSegment(1) : 'home';
?>

<!doctype html>
<html data-pos-print-font="<?= esc($printFont, 'attr') ?>" lang="<?= esc($locale, 'attr') ?>"<?= $rtl ? ' dir="rtl"' : '' ?>>

<head>
    <meta charset="utf-8">
    <base href="<?= base_url() ?>">
    <title><?= esc(isset($pageTitle) ? $pageTitle . ' | ' . $config['company'] : $config['company']) ?></title>
    <meta name="robots" content="noindex, nofollow">
    <?= view('partial/app_icon') ?>
    <?php $theme = (empty($config['theme']) ? 'flatly' : esc($config['theme'])); ?>
    <link rel="stylesheet" href="resources/bootswatch/<?= "{$theme}" ?>/bootstrap.min.css">

    <?php if (ENVIRONMENT === 'development' || get_cookie('debug') === 'true' || $request->getGet('debug') === 'true') : ?>
        <?= BuiltAssetTags::render('header-debug-css') ?>
        <?= BuiltAssetTags::render('header-debug-js') ?>
    <?php else : ?>
        <?= BuiltAssetTags::render('header-prod-css') ?>
        <?= BuiltAssetTags::render('header-prod-js') ?>
    <?php endif; ?>

    <?php if (!$modern && !empty($responsivePage)): ?>
        <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php endif ?>
    <?php if ($modern): ?>
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="theme-color" content="#103d31">
        <link rel="stylesheet" href="<?= esc(BuiltAssetTags::versionedUrl('css/pos-modern.css'), 'attr') ?>">
        <link rel="stylesheet" href="<?= esc(BuiltAssetTags::versionedUrl('css/pos-app-header.css'), 'attr') ?>">
        <link rel="stylesheet" href="<?= esc(BuiltAssetTags::versionedUrl('css/pos-navigation.css'), 'attr') ?>">
        <link rel="stylesheet" href="<?= esc(BuiltAssetTags::versionedUrl('css/pos-mobile-customers.css'), 'attr') ?>">
        <link rel="stylesheet" href="<?= esc(BuiltAssetTags::versionedUrl('css/pos-modern-stock.css'), 'attr') ?>">
        <link rel="stylesheet" href="<?= esc(BuiltAssetTags::versionedUrl('css/pos-tables.css'), 'attr') ?>">
        <script src="<?= esc(BuiltAssetTags::versionedUrl('js/pos-modern.js'), 'attr') ?>" defer></script>
        <script src="<?= esc(BuiltAssetTags::versionedUrl('js/pos-tables.js'), 'attr') ?>" defer></script>
    <?php endif; ?>

    <link rel="stylesheet" href="<?= esc(BuiltAssetTags::versionedUrl('css/pos-item-units.css'), 'attr') ?>">
    <script src="<?= esc(BuiltAssetTags::versionedUrl('js/pos-item-units.js'), 'attr') ?>" defer></script>

    <?php if ($rtl): ?>
        <link rel="stylesheet" href="<?= esc(BuiltAssetTags::versionedUrl('css/pos-rtl.css'), 'attr') ?>">
    <?php endif; ?>
    <link rel="stylesheet" href="<?= esc(BuiltAssetTags::versionedUrl('css/pos-form.css'), 'attr') ?>">
    <?php if ($salesLayout || $reportsLayout): ?><link rel="stylesheet" href="<?= esc(BuiltAssetTags::versionedUrl('css/pos-mobile-sales.css'), 'attr') ?>"><?php endif ?>
    <?php if ($modern): ?>
        <meta name="pos-form-required-message" content="<?= esc(lang('FormDesign.required_fields'), 'attr') ?>">
        <meta name="pos-form-cancel" content="<?= esc(lang('FormDesign.cancel'), 'attr') ?>">
        <meta name="pos-dialog-cancel" content="<?= esc(lang('FormDesign.cancel'), 'attr') ?>">
        <meta name="pos-dialog-loading" content="<?= esc(lang('FormDesign.dialog_loading'), 'attr') ?>">
        <meta name="pos-dialog-failed" content="<?= esc(lang('FormDesign.dialog_failed'), 'attr') ?>">
        <meta name="pos-dialog-retry" content="<?= esc(lang('FormDesign.dialog_retry'), 'attr') ?>">
        <link rel="stylesheet" href="<?= esc(BuiltAssetTags::versionedUrl('css/pos-form-adoption.css'), 'attr') ?>">
        <script src="<?= esc(BuiltAssetTags::versionedUrl('js/pos-form-adoption.js'), 'attr') ?>" defer></script>
    <?php endif; ?>

    <?= view('partial/pos_print_font', ['printFont' => $printFont]) ?>
    <?= view('partial/header_js') ?>
    <?= view('partial/lang_lines') ?>

    <style>
        html {
            overflow: auto;
        }

        <?php if (!TableExportPolicy::showsExtraFormats()): ?>
        /* Also applies when an installation still uses its pre-update table bundle. */
        .fixed-table-toolbar .export .dropdown-menu [data-type]:not([data-type="pdf"], [data-type="excel"], [data-type="xlsx"]) {
            display: none !important;
        }
        <?php endif ?>
    </style>
</head>

<body<?= $modern ? ' class="pos-modern' . ($salesLayout || $reportsLayout ? ' pos-sales-shell' : '') . ($reportsLayout ? ' pos-reports-shell' : '') . '"' : '' ?>>
    <?php if ($modern): ?><?= view('partial/pos_table_config') ?><?php endif ?>
    <?php if ($modern): ?>
        <a class="pos-skip" href="<?= esc(current_url() . '#pos-main', 'attr') ?>"><?= str_starts_with($locale, 'ar') ? 'انتقل إلى المحتوى' : 'Skip to content' ?></a>
    <?php endif; ?>
    <div class="wrapper">
        <?php if ($modern): ?>
            <?= view('partial/pos_app_header', ['activeModule' => $activeModule, 'user_info' => $user_info, 'config' => $config]) ?>
        <?php else: ?>
        <div class="topbar">
            <div class="container">
                <div class="navbar-left">
                    <div id="liveclock"><?= date($config['dateformat'] . ' ' . $config['timeformat']) ?></div>
                </div>

                <div class="navbar-right" style="margin: 0;">
                    <?= anchor("home/changePassword/{$user_info->person_id}", esc(html_entity_decode("{$user_info->first_name} {$user_info->last_name}", ENT_QUOTES | ENT_HTML5, 'UTF-8')), ['class' => 'modal-dlg', 'data-btn-submit' => lang('Common.submit'), 'title' => lang('Employees.change_password')]) ?>
                    <span>&nbsp;|&nbsp;</span>
                    <?= form_open('home/logout', ['id' => 'logout_form', 'style' => 'display: inline;']) ?>
                        <button type="submit" id="logout_button" class="btn-link" style="padding: 0; border: none; background: none; color: inherit;"><?= lang('Login.logout') ?></button>
                    <?= form_close() ?>
                </div>

                <div class="navbar-center" style="text-align: center;">
                    <strong><?= esc($config['company']) ?></strong>
                </div>
            </div>
        </div>

        <div class="navbar navbar-default" role="navigation">
            <div class="container">
                <div class="navbar-header">
                    <button type="button" class="navbar-toggle collapsed" data-toggle="collapse" data-target=".navbar-collapse">
                        <span class="sr-only">Toggle navigation</span>
                        <span class="icon-bar"></span>
                        <span class="icon-bar"></span>
                        <span class="icon-bar"></span>
                    </button>

                    <a class="navbar-brand hidden-sm" href="<?= site_url() ?>"><?= esc($config['company']) ?></a>
                </div>

                <div class="navbar-collapse collapse">
                    <ul class="nav navbar-nav navbar-right">
                        <?php foreach ($allowed_modules as $module): ?>
                            <li class="<?= $module->module_id === $request->getUri()->getSegment(1) ? 'active' : '' ?>">
                                <a href="<?= base_url($module->module_id) ?>" title="<?= lang("Module.{$module->module_id}") ?>" class="menu-icon">
                                    <?php if (pluginContentExists("module_icon_{$module->module_id}")): ?>
                                        <?= pluginContent("module_icon_{$module->module_id}") ?>
                                    <?php else: ?>
                                        <img src="<?= base_url("images/menubar/{$module->module_id}.svg") ?>" style="border: none;" alt="Module Icon">
                                    <?php endif; ?><br>
                                    <?= lang('Module.' . $module->module_id) ?>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        </div>

        <?php endif ?>
        <div class="container<?= $modern ? ' pos-content' : '' ?>">
            <div class="row"<?= $modern ? ' id="pos-main" tabindex="-1"' : '' ?>>
