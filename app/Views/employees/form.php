<?php

/**
 * @var string $controller_name
 * @var object $person_info
 * @var array  $permissionGroups
 * @var bool   $permissionChangesDisabled
 * @var bool   $hasExistingGrants
 * @var int    $employee_id
 */
?>

<?= form_open("{$controller_name}/save/{$person_info->person_id}", ['id' => 'employee_form', 'class' => 'form-horizontal pos-form employee-form']) ?>
    <div id="employee-cancel" data-dialog-button data-label="<?= esc(lang('EmployeePermissions.form_cancel'), 'attr') ?>" data-css-class="btn-default" hidden></div>

    <ul class="nav nav-tabs pos-form-tabs" data-tabs="tabs" role="tablist">
        <li class="active" role="presentation">
            <a id="employee-basic-tab" data-toggle="tab" href="#employee_basic_info" role="tab" aria-controls="employee_basic_info" aria-selected="true"><span class="glyphicon glyphicon-user" aria-hidden="true"></span><?= esc(lang('EmployeePermissions.form_personal')) ?></a>
        </li>
        <li role="presentation">
            <a id="employee-login-tab" data-toggle="tab" href="#employee_login_info" role="tab" aria-controls="employee_login_info" aria-selected="false" tabindex="-1"><span class="glyphicon glyphicon-lock" aria-hidden="true"></span><?= esc(lang('EmployeePermissions.form_account')) ?></a>
        </li>
        <li role="presentation">
            <a id="employee-permissions-tab" data-toggle="tab" href="#employee_permission_info" role="tab" aria-controls="employee_permission_info" aria-selected="false" tabindex="-1"><span class="glyphicon glyphicon-check" aria-hidden="true"></span><?= esc(lang('EmployeePermissions.tab')) ?></a>
        </li>
    </ul>

    <p id="required_fields_message" class="pos-form-required"><?= esc(lang('EmployeePermissions.form_required')) ?></p>
    <ul id="error_message_box" class="error_message_box pos-form-errors" role="alert"></ul>
    <div id="employee-save-error" class="alert alert-danger" role="alert" tabindex="-1" hidden></div>
    <div class="tab-content pos-form-content">
        <div class="tab-pane active" id="employee_basic_info" role="tabpanel" aria-labelledby="employee-basic-tab">
            <div class="pos-form-pane-heading"><h3><?= esc(lang('EmployeePermissions.form_personal')) ?></h3><p><?= esc(lang('EmployeePermissions.form_personal_hint')) ?></p></div>
            <fieldset class="pos-form-sections">
                <?= view('people/form_basic_info', ['employeeProfileForm' => true]) ?>
            </fieldset>
        </div>

        <div class="tab-pane" id="employee_login_info" role="tabpanel" aria-labelledby="employee-login-tab">
            <div class="pos-form-pane-heading"><h3><?= esc(lang('EmployeePermissions.form_account')) ?></h3><p><?= esc(lang('EmployeePermissions.form_account_hint')) ?></p></div>
            <fieldset class="pos-form-card pos-form-grid" aria-label="<?= esc(lang('EmployeePermissions.form_account'), 'attr') ?>">
                <div class="form-group form-group-sm">
                    <?= form_label(lang('Employees.username'), 'username', ['class' => 'control-label col-xs-3 text-danger required']) ?>
                    <div class="col-xs-8">
                        <div class="input-group">
                            <span class="input-group-addon input-sm"><span class="glyphicon glyphicon-user"></span></span>
                            <?= form_input([
                                'name'          => 'username',
                                'id'            => 'username',
                                'class'         => 'form-control input-sm',
                                'value'         => $person_info->username,
                                'autocomplete'  => 'username',
                                'aria-required' => 'true',
                            ]) ?>
                        </div>
                    </div>
                </div>

                <?php $passwordRequired = $employee_id === NEW_ENTRY; ?>
                <p class="pos-form-help pos-form-span"><?= esc(lang($passwordRequired ? 'EmployeePermissions.form_password_new' : 'EmployeePermissions.form_password_edit')) ?></p>

                <div class="form-group form-group-sm">
                    <?= form_label(lang('Employees.password'), 'password', ['class' => 'control-label col-xs-3' . ($passwordRequired ? ' text-danger required' : '')]) ?>
                    <div class="col-xs-8">
                        <div class="input-group">
                            <span class="input-group-addon input-sm"><span class="glyphicon glyphicon-lock"></span></span>
                            <?= form_password([
                                'name'         => 'password',
                                'id'           => 'password',
                                'class'        => 'form-control input-sm',
                                'autocomplete' => 'new-password',
                            ] + ($passwordRequired ? ['aria-required' => 'true'] : [])) ?>
                        </div>
                    </div>
                </div>

                <div class="form-group form-group-sm">
                    <?= form_label(lang('Employees.repeat_password'), 'repeat_password', ['class' => 'control-label col-xs-3' . ($passwordRequired ? ' text-danger required' : '')]) ?>
                    <div class="col-xs-8">
                        <div class="input-group">
                            <span class="input-group-addon input-sm"><span class="glyphicon glyphicon-lock"></span></span>
                            <?= form_password([
                                'name'         => 'repeat_password',
                                'id'           => 'repeat_password',
                                'class'        => 'form-control input-sm',
                                'autocomplete' => 'new-password',
                            ] + ($passwordRequired ? ['aria-required' => 'true'] : [])) ?>
                        </div>
                    </div>
                </div>

                <div class="form-group form-group-sm">
                    <?= form_label(lang('Employees.language'), 'language', ['class' => 'control-label col-xs-3']) ?>
                    <div class="col-xs-8">
                        <div class="input-group">
                            <?php
                            $languages = get_languages();
$languages[':']                        = lang('Employees.system_language');
$language_code                         = current_language_code();
$language                              = current_language();

// If No language is set then it will display "System Language"
if ($language_code === current_language_code(true)) {
    $language_code = '';
    $language      = '';
}

echo form_dropdown(
    'language',
    $languages,
    "{$language_code}:{$language}",
    ['class' => 'form-control input-sm', 'id' => 'language'],
);
?>
                        </div>
                    </div>
                </div>
            </fieldset>
        </div>

        <div class="tab-pane" id="employee_permission_info" role="tabpanel" aria-labelledby="employee-permissions-tab">
            <?= view('employees/permissions', compact('permissionGroups', 'permissionChangesDisabled', 'hasExistingGrants', 'employee_id')) ?>
        </div>
    </div>

<?= form_close() ?>

<script type="text/javascript">
    // Validation and submit handling
    $(document).ready(function() {
        $.validator.setDefaults({
            ignore: []
        });

        const form = $('#employee_form');
        form.closest('.bootstrap-dialog-message').on('dialog-button:click.employeeForm', function(event, id) {
            if (id === 'employee-cancel') {
                form.closest('.bootstrap-dialog').find('.bootstrap-dialog-close-button button').trigger('click');
            }
        });
        form.find('[role="tab"]').on('shown.bs.tab', function() {
            form.find('[role="tab"]').attr({'aria-selected': 'false', tabindex: '-1'});
            $(this).attr({'aria-selected': 'true', tabindex: '0'});
            form.closest('.modal-body').scrollTop(0);
        });
        form.find('[role="tab"]').on('keydown', function(event) {
            const tabs = form.find('[role="tab"]');
            const index = tabs.index(this);
            const rtl = getComputedStyle(this).direction === 'rtl';
            let next;
            if (event.key === 'Home') next = 0;
            else if (event.key === 'End') next = tabs.length - 1;
            else if (event.key === 'ArrowLeft') next = (index + (rtl ? 1 : -1) + tabs.length) % tabs.length;
            else if (event.key === 'ArrowRight') next = (index + (rtl ? -1 : 1) + tabs.length) % tabs.length;
            else return;
            event.preventDefault();
            tabs.eq(next).tab('show').focus();
        });
        const permissionPanel = document.getElementById('permission_list');
        const permissionEditor = window.posEmployeePermissions.init(permissionPanel);
        $.validator.addMethod('employeePermissions', function() {
            return permissionEditor.valid();
        }, <?= json_encode(lang('EmployeePermissions.min_one'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);

        $('#employee_form').validate($.extend({
            submitHandler: function(form) {
                const failure = function(message) {
                    $('#employee-save-error').text(message).prop('hidden', false).focus();
                    $('#submit').prop('disabled', false).css('opacity', '');
                };
                $('#employee-save-error').prop('hidden', true);
                $(form).ajaxSubmit({
                    success: function(response) {
                        if (response && response.success) {
                            dialog_support.hide();
                            table_support.handle_submit("<?= esc($controller_name) ?>", response);
                        } else {
                            failure(response?.message || <?= json_encode(lang('EmployeePermissions.save_failed'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);
                        }
                    },
                    error: function() {
                        failure(<?= json_encode(lang('EmployeePermissions.save_failed'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);
                    },
                    dataType: 'json'
                });
            },

            errorLabelContainer: '#error_message_box',
            invalidHandler: function(event, validator) {
                const firstInvalid = validator.errorList[0]?.element;
                if (firstInvalid?.name === 'module_validation') {
                    $('#employee_form a[href="#employee_permission_info"]').tab('show');
                    permissionEditor.showError();
                } else if (firstInvalid) {
                    const pane = firstInvalid.closest('.tab-pane');
                    if (pane) {
                        $('#employee_form a[href="#' + pane.id + '"]').tab('show');
                    }
                }
            },

            rules: {
                module_validation: {employeePermissions: true},
                first_name: 'required',
                last_name: 'required',
                username: {

                    required: true,
                    minlength: 5,
                    remote: '<?= esc("{$controller_name}/checkUsername/{$employee_id}") ?>'
                },
                password: {
                    <?php if ($passwordRequired) { ?>
                        required: true,
                    <?php } ?>
                    minlength: 8
                },
                repeat_password: {
                    equalTo: '#password'
                },
                email: 'email'
            },

            messages: {
                first_name: "<?= lang('Common.first_name_required') ?>",
                last_name: "<?= lang('Common.last_name_required') ?>",
                username: {
                    required: "<?= lang('Employees.username_required') ?>",
                    minlength: "<?= lang('Employees.username_minlength') ?>",
                    remote: "<?= lang('Employees.username_duplicate') ?>"
                },
                password: {
                    <?php if ($passwordRequired) { ?>
                        required: "<?= lang('Employees.password_required') ?>",
                    <?php } ?>
                    minlength: "<?= lang('Employees.password_minlength') ?>"
                },
                repeat_password: {
                    equalTo: "<?= lang('Employees.password_must_match') ?>"
                },
                email: "<?= lang('Common.email_invalid_format') ?>"
            }
        }, form_support.error));
    });
</script>
