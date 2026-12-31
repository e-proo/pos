<?php
/**
 * @var bool            $hasErrors
 * @var bool            $isLatest
 * @var bool            $isNewInstall
 * @var string          $latestVersion
 * @var bool            $gcaptchaEnabled
 * @var IncomingRequest $request
 * @var array           $config
 * @var $validation
 */

use App\Libraries\BuiltAssetTags;
use App\Libraries\SafeMedia;
use CodeIgniter\HTTP\IncomingRequest;
use Config\Services;

$request      = Services::request();
$modern       = env('POS_MODERN_UI', 'on') !== 'off';
$locale       = current_language_code();
$rtl          = preg_match('/^(ar|fa|he|ur|ckb)(-|$)/i', $locale) === 1;
$storeName    = trim((string) ($config['company'] ?? ''));
$loginLabel   = lang('Login.login');
$pageTitle    = $storeName === '' ? $loginLabel : $storeName . ' | ' . $loginLabel;
$welcome      = $storeName === '' ? $loginLabel : lang('Login.welcome', [$storeName]);
$safeLogoName = SafeMedia::logoName((string) ($config['company_logo'] ?? ''));
?>

<!doctype html>
<html lang="<?= esc($locale, 'attr') ?>"<?= $rtl ? ' dir="rtl"' : '' ?>>

<head>
    <meta charset="utf-8">
    <base href="<?= base_url() ?>">
    <title><?= esc($pageTitle) ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <?= view('partial/app_icon') ?>
    <?php
    $theme = (empty($config['theme'])
        || 'paper' === $config['theme']
        || 'readable' === $config['theme']
        ? 'flatly'
        : $config['theme']);
?>
    <link rel="stylesheet" href="resources/bootswatch5/<?= esc($theme, 'attr') ?>/bootstrap.min.css">
    <link rel="stylesheet" href="css/login.css">
    <?php if ($modern): ?>
        <link rel="stylesheet" href="<?= esc(base_url('css/pos-modern.css'), 'attr') ?>">
        <link rel="stylesheet" href="<?= esc(base_url('css/pos-form.css'), 'attr') ?>">
        <link rel="stylesheet" href="<?= esc(base_url('css/pos-form-adoption.css'), 'attr') ?>">
        <script src="<?= esc(base_url('js/pos-form-adoption.js'), 'attr') ?>" defer></script>
    <?php endif; ?>
    <meta name="theme-color" content="<?= $modern ? '#103d31' : '#2c3e50' ?>">
</head>

<body class="bg-secondary-subtle d-flex flex-column<?= $modern ? ' pos-login' : '' ?>">
    <main class="d-flex justify-content-around align-items-center flex-grow-1">
        <div class="container-login container-fluid d-flex flex-column flex-md-row bg-body shadow rounded m-3 p-4 p-md-0">
            <div class="box-logo d-flex flex-column justify-content-center align-items-center border-end border-secondary-subtle px-4 pb-3 p-md-4">
                <?php if ($safeLogoName !== ''): ?>
                    <img class="logo w-100" src="<?= esc(site_url('login/logo'), 'attr') ?>" alt="<?= esc(trim(lang('Common.logo') . ' ' . $storeName), 'attr') ?>">
                <?php else: ?>
                    <img class="logo pos-store-logo" src="<?= esc(base_url('images/storefront.svg'), 'attr') ?>"
                         width="144" height="144" alt="">
                <?php endif; ?>
            </div>
            <section class="box-login d-flex flex-column justify-content-center align-items-center p-md-4">
                <?= form_open('login', ['id' => 'login-form']) ?>

                <h3 id="form-heading" class="text-center m-0">
                    <?php if ($isNewInstall): ?>
                        <?= lang('Login.initialization_required') ?>
                    <?php elseif (!$isLatest): ?>
                        <?= lang('Login.migration_required') ?>
                    <?php else: ?>
                        <?= esc($welcome) ?>
                    <?php endif; ?>
                </h3>

                <div id="migration-warning" class="alert alert-warning mt-3<?= ($isNewInstall || !$isLatest) ? '' : ' d-none' ?>">
                    <strong>
                        <?php if ($isNewInstall): ?>
                            <?= lang('Login.initialization_message') ?>
                        <?php else: ?>
                            <?= lang('Login.migration_auth_message', [$latestVersion]) ?>
                        <?php endif; ?>
                    </strong>
                </div>

                <?php if ($hasErrors): ?>
                    <?php foreach ($validation->getErrors() as $error): ?>
                        <div class="alert alert-danger mt-3">
                            <?= esc($error) ?>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>

                <div id="migration-success" class="alert alert-success d-none mt-3">
                    <strong><?= lang('Login.migration_complete') ?></strong> <?= lang('Login.migration_complete_login') ?>
                </div>

                <div id="migration-progress" class="d-none mt-4">
                    <h3 class="text-center mb-4"><?= lang('Login.migration_initializing') ?></h3>
                    <div class="progress mb-3" style="height: 30px;">
                        <div class="progress-bar progress-bar-striped progress-bar-animated bg-primary"
                             role="progressbar"
                             style="width: 100%">
                        </div>
                    </div>
                    <p class="text-center text-muted" id="migration-status">
                        <?= lang('Login.migration_running') ?>
                    </p>
                </div>

                <div id="migration-error" class="alert alert-danger d-none mt-3" role="alert">
                    <strong>Error:</strong> <span id="migration-error-message"></span>
                </div>

                <div id="login-fields" class="w-100<?= $isNewInstall ? ' d-none' : '' ?>">
                    <?php if (empty($config['login_form']) || 'floating_labels' === ($config['login_form'])): ?>
                        <div class="form-floating mt-3">
                            <input class="form-control" id="input-username" name="username" autocomplete="username" dir="auto" type="text" placeholder="<?= lang('Login.username') ?>" <?php if (ENVIRONMENT === 'testing') {
                                echo 'value="admin"';
                            } ?>>
                            <label for="input-username"><?= lang('Login.username') ?></label>
                        </div>
                        <div class="form-floating mb-3">
                            <input class="form-control" id="input-password" name="password" autocomplete="current-password" type="password" placeholder="<?= lang('Login.password') ?>" <?php if (ENVIRONMENT === 'testing') {
                                echo 'value="pointofsale"';
                            } ?>>
                            <label for="input-password"><?= lang('Login.password') ?></label>
                        </div>
                    <?php elseif ('input_groups' === ($config['login_form'])): ?>
                        <div class="input-group mt-3">
                            <span class="input-group-text" id="addon-username">
                                <svg class="bi bi-person-fill" fill="currentColor" viewBox="0 0 16 16" xmlns="http://www.w3.org/2000/svg">
                                    <title><?= lang('Common.icon') . '&nbsp;' . lang('Login.username') ?></title>
                                    <path d="M3 14s-1 0-1-1 1-4 6-4 6 3 6 4-1 1-1 1zm5-6a3 3 0 1 0 0-6 3 3 0 0 0 0 6" />
                                </svg>
                            </span>
                            <input class="form-control" id="input-username" name="username" autocomplete="username" dir="auto" type="text" placeholder="<?= lang('Login.username'); ?>" aria-label="<?= lang('Login.username') ?>" aria-describedby="addon-username" <?php if (ENVIRONMENT === 'testing') {
                                echo 'value="admin"';
                            } ?>>
                        </div>
                        <div class="input-group mb-3">
                            <span class="input-group-text" id="addon-password">
                                <svg class="bi bi-key-fill" fill="currentColor" viewBox="0 0 16 16" xmlns="http://www.w3.org/2000/svg">
                                    <title><?= lang('Common.icon') . '&nbsp;' . lang('Login.password') ?></title>
                                    <path d="M3.5 11.5a3.5 3.5 0 1 1 3.163-5H14L15.5 8 14 9.5l-1-1-1 1-1-1-1 1-1-1-1 1H6.663a3.5 3.5 0 0 1-3.163 2M2.5 9a1 1 0 1 0 0-2 1 1 0 0 0 0 2" />
                                </svg>
                            </span>
                            <input class="form-control" id="input-password" name="password" autocomplete="current-password" type="password" placeholder="<?= lang('Login.password') ?>" aria-label="<?= lang('Login.password') ?>" aria-describedby="addon-password" <?php if (ENVIRONMENT === 'testing') {
                                echo 'value="pointofsale"';
                            } ?>>
                        </div>
                    <?php endif; ?>

                    <?php if ($gcaptchaEnabled): ?>
                        <script src="https://www.google.com/recaptcha/api.js"></script>
                        <div class="g-recaptcha mb-3" style="text-align: center;" data-sitekey="<?= esc($config['gcaptcha_site_key']) ?>"></div>
                    <?php endif; ?>
                </div>

                <div class="d-grid">
                    <button id="submit-button" class="btn btn-lg btn-primary" name="login-button" type="submit">
                        <?php if ($isNewInstall): ?>
                            <?= lang('Login.initialize') ?>
                        <?php elseif (!$isLatest): ?>
                            <?= lang('Module.migrate') ?>
                        <?php else: ?>
                            <?= lang('Login.go') ?>
                        <?php endif; ?>
                    </button>
                </div>
                <?= form_close() ?>
            </section>
        </div>
    </main>

    <?php if (ENVIRONMENT === 'development' || get_cookie('debug') === 'true' || $request->getGet('debug') === 'true') : ?>
        <?= BuiltAssetTags::render('login-debug') ?>
    <?php else : ?>
        <?= BuiltAssetTags::render('login-prod') ?>
    <?php endif; ?>
    <script>
        // @noinspection JSInitializingVariableWithUndefined
        const APP_STATE = {
            isNewInstall: <?= $isNewInstall ? 'true' : 'false' ?>,
            isLatest: <?= $isLatest ? 'true' : 'false' ?>,
            csrfToken: '<?= csrf_token() ?>',
            csrfHash: '<?= csrf_hash() ?>',
            migrateUrl: '<?= site_url('migrate') ?>',
            loginUrl: '<?= site_url('login') ?>',
            i18n: {
                welcome: <?= json_encode($welcome, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>,
                initialize: <?= json_encode(lang('Login.initialize')) ?>,
                initializationRequired: <?= json_encode(lang('Login.initialization_required')) ?>,
                initializationMessage: <?= json_encode(lang('Login.initialization_message')) ?>,
                migrate: <?= json_encode(lang('Module.migrate')) ?>,
                go: <?= json_encode(lang('Login.go')) ?>,
                migrationRequired: <?= json_encode(lang('Login.migration_required')) ?>,
                migrationInitializing: <?= json_encode(lang('Login.migration_initializing')) ?>,
                migratingDatabase: <?= json_encode(lang('Login.migrating_database')) ?>,
                migrationRunning: <?= json_encode(lang('Login.migration_running')) ?>,
                migrationComplete: <?= json_encode(lang('Login.migration_complete')) ?>,
                migrationCompleteMigrate: <?= json_encode(lang('Login.migration_complete_migrate')) ?>,
                migrationCompleteLogin: <?= json_encode(lang('Login.migration_complete_login')) ?>,
                migrationFailed: <?= json_encode(lang('Login.migration_failed')) ?>,
                migrationErrorConnection: <?= json_encode(lang('Login.migration_error_connection')) ?>
            }
        };

        $(document).ready(function() {
            const $form = $('#login-form');
            const $heading = $('#form-heading');
            const $warning = $('#migration-warning');
            const $success = $('#migration-success');
            const $progress = $('#migration-progress');
            const $error = $('#migration-error');
            const $errorMessage = $('#migration-error-message');
            const $loginFields = $('#login-fields');
            const $submitButton = $('#submit-button');

            function showMigrationRequired() {
                if (APP_STATE.isNewInstall) {
                    $heading.text(APP_STATE.i18n.initializationRequired);
                    $submitButton.text(APP_STATE.i18n.initialize);
                    $loginFields.addClass('d-none');
                } else {
                    $heading.text(APP_STATE.i18n.migrationRequired);
                    $submitButton.text(APP_STATE.i18n.migrate);
                    $loginFields.removeClass('d-none');
                }
                $warning.removeClass('d-none');
                $success.addClass('d-none');
                $progress.addClass('d-none');
                $error.addClass('d-none');
            }

            function showMigrationProgress() {
                $warning.addClass('d-none');
                $success.addClass('d-none');
                $error.addClass('d-none');
                $loginFields.addClass('d-none');
                $progress.find('h3').text(APP_STATE.isNewInstall ? APP_STATE.i18n.migrationInitializing : APP_STATE.i18n.migratingDatabase);
                $progress.removeClass('d-none');
                $submitButton.prop('disabled', true);
            }

            function showMigrationSuccess() {
                $progress.addClass('d-none');
                $error.addClass('d-none');
                $warning.addClass('d-none');
                $success.find('strong').text(APP_STATE.isNewInstall ? APP_STATE.i18n.migrationComplete : APP_STATE.i18n.migrationCompleteMigrate);
                $success.removeClass('d-none');
                $heading.text(APP_STATE.i18n.welcome);
                $loginFields.removeClass('d-none');
                $submitButton.text(APP_STATE.i18n.go);
                $submitButton.prop('disabled', false);
            }

            function showMigrationError(message) {
                $progress.addClass('d-none');
                $success.addClass('d-none');
                $errorMessage.text(message);
                $error.removeClass('d-none');
                $warning.addClass('d-none');
                if (APP_STATE.isNewInstall) {
                    $loginFields.addClass('d-none');
                    $submitButton.text(APP_STATE.i18n.initialize);
                } else {
                    $loginFields.removeClass('d-none');
                    $submitButton.text(APP_STATE.i18n.migrate);
                }
                $submitButton.prop('disabled', false);
            }

            function showLoginForm() {
                $heading.text(APP_STATE.i18n.welcome);
                $warning.addClass('d-none');
                $progress.addClass('d-none');
                $error.addClass('d-none');
                $success.addClass('d-none');
                $loginFields.removeClass('d-none');
                $submitButton.text(APP_STATE.i18n.go);
            }

            if (!APP_STATE.isNewInstall && APP_STATE.isLatest) {
                showLoginForm();
            } else {
                showMigrationRequired();
            }

            $form.on('submit', function(e) {
                if (APP_STATE.isNewInstall || !APP_STATE.isLatest) {
                    e.preventDefault();

                    showMigrationProgress();

                    $.ajax({
                        url: APP_STATE.migrateUrl,
                        type: 'POST',
                        dataType: 'json',
                        timeout: 3600000,
                        data: {
                            [APP_STATE.csrfToken]: APP_STATE.csrfHash,
                            username: $('#input-username').val(),
                            password: $('#input-password').val(),
                        },
                        success: function(response) {
                            if (response.success) {
                                APP_STATE.isNewInstall = false;
                                APP_STATE.isLatest = true;
                                window.location.assign(APP_STATE.loginUrl);
                            } else {
                                showMigrationError(response.message || APP_STATE.i18n.migrationFailed);
                            }
                        },
                        error: function(xhr, status, error) {
                            let message = APP_STATE.i18n.migrationErrorConnection;
                            if (xhr.responseJSON && xhr.responseJSON.message) {
                                message = xhr.responseJSON.message;
                            }
                            showMigrationError(message);
                        }
                    });
                }
            });
        });
    </script>
</body>

</html>
