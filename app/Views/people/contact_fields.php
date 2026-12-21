<?php
$phone = ['phone_number', 'phone-alt'];
$email = ['email', 'envelope'];
?>
<?php foreach (!empty($emailFirst) ? [$email, $phone] : [$phone, $email] as [$field, $icon]): ?>
    <div class="form-group form-group-sm">
        <?= form_label(lang('Common.' . $field), $field, ['class' => 'control-label col-xs-3']) ?>
        <div class="col-xs-8">
            <div class="input-group">
                <span class="input-group-addon input-sm"><span class="glyphicon glyphicon-<?= esc($icon, 'attr') ?>"></span></span>
                <?= form_input([
                    'name'  => $field,
                    'id'    => $field,
                    'class' => 'form-control input-sm',
                    'value' => $person_info->$field,
                ] + ($field === 'phone_number' ? ['inputmode' => 'tel'] : [])) ?>
            </div>
        </div>
    </div>
<?php endforeach ?>
