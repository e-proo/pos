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

<div id="required_fields_message"><?= lang('Common.fields_required_message') ?></div>
<ul id="error_message_box" class="error_message_box" role="alert"></ul>
<div id="employee-save-error" class="alert alert-danger" role="alert" tabindex="-1" hidden></div>

<?= form_open("$controller_name/save/$person_info->person_id", ['id' => 'employee_form', 'class' => 'form-horizontal']) ?>

    <ul class="nav nav-tabs nav-justified" data-tabs="tabs">
        <li class="active" role="presentation">
            <a data-toggle="tab" href="#employee_basic_info"><?= lang('Employees.basic_information') ?></a>
        </li>
        <li role="presentation">
            <a data-toggle="tab" href="#employee_login_info"><?= lang('Employees.login_info') ?></a>
        </li>
        <li role="presentation">
            <a data-toggle="tab" href="#employee_permission_info"><?= esc(lang('EmployeePermissions.tab')) ?></a>
        </li>
    </ul>

    <div class="tab-content">
        <div class="tab-pane active" id="employee_basic_info">
            <fieldset>
                <?= view('people/form_basic_info') ?>
            </fieldset>
        </div>

        <div class="tab-pane" id="employee_login_info">
            <fieldset>
                <div class="form-group form-group-sm">
                    <?= form_label(lang('Employees.username'), 'username', ['class' => 'control-label col-xs-3 text-danger required']) ?>
                    <div class="col-xs-8">
                        <div class="input-group">
                            <span class="input-group-addon input-sm"><span class="glyphicon glyphicon-user"></span></span>
                            <?= form_input([
                                'name'  => 'username',
                                'id'    => 'username',
                                'class' => 'form-control input-sm',
                                'value' => $person_info->username
                            ]) ?>
                        </div>
                    </div>
                </div>

                <?php $password_label_attributes = $person_info->person_id == "" ? ['class' => 'required'] : []; ?>

                <div class="form-group form-group-sm">
                    <?= form_label(lang('Employees.password'), 'password', array_merge($password_label_attributes, ['class' => 'control-label col-xs-3'])) ?>
                    <div class="col-xs-8">
                        <div class="input-group">
                            <span class="input-group-addon input-sm"><span class="glyphicon glyphicon-lock"></span></span>
                            <?= form_password([
                                'name'  => 'password',
                                'id'    => 'password',
                                'class' => 'form-control input-sm'
                            ]) ?>
                        </div>
                    </div>
                </div>

                <div class="form-group form-group-sm">
                    <?= form_label(lang('Employees.repeat_password'), 'repeat_password', array_merge($password_label_attributes, ['class' => 'control-label col-xs-3'])) ?>
                    <div class="col-xs-8">
                        <div class="input-group">
                            <span class="input-group-addon input-sm"><span class="glyphicon glyphicon-lock"></span></span>
                            <?= form_password([
                                'name'  => 'repeat_password',
                                'id'    => 'repeat_password',
                                'class' => 'form-control input-sm'
                            ]) ?>
                        </div>
                    </div>
                </div>

                <div class="form-group form-group-sm">
                    <?= form_label(lang('Employees.language'), 'language', ['class' => 'control-label col-xs-3']) ?>
                    <div class="col-xs-8">
                        <div class="input-group">
                            <?php
                            $languages = get_languages();
                            $languages[':'] = lang('Employees.system_language');
                            $language_code = current_language_code();
                            $language = current_language();

                            // If No language is set then it will display "System Language"
                            if ($language_code === current_language_code(true)) {
                                $language_code = '';
                                $language = '';
                            }

                            echo form_dropdown(
                                'language',
                                $languages,
                                "$language_code:$language",
                                ['class' => 'form-control input-sm']
                            );
                            ?>
                        </div>
                    </div>
                </div>
            </fieldset>
        </div>

        <div class="tab-pane" id="employee_permission_info">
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
                    remote: '<?= esc("$controller_name/checkUsername/$employee_id") ?>'
                },
                password: {
                    <?php if ($person_info->person_id == '') { ?>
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
                    <?php if ($person_info->person_id == "") { ?>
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
