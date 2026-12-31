<?php
/**
 * @var object $person_info
 * @var array $config
 */
?>

<?php if (!empty($employeeProfileForm)): ?>
<section class="pos-form-card" aria-labelledby="employee-identity-heading">
    <h4 id="employee-identity-heading"><?= esc(lang('EmployeePermissions.form_identity')) ?></h4>
    <div class="pos-form-grid">
<?php endif ?>
<div class="form-group form-group-sm">
    <?= form_label(lang('Common.first_name'), 'first_name', ['class' => 'control-label col-xs-3 text-danger required']) ?>
    <div class="col-xs-8">
        <?= form_input([
            'name'  => 'first_name',
            'id'    => 'first_name',
            'class' => 'form-control input-sm',
            'value' => $person_info->first_name,
        ] + (!empty($employeeProfileForm) ? ['aria-required' => 'true'] : [])) ?>
    </div>
</div>

<div class="form-group form-group-sm">
    <?= form_label(lang('Common.last_name'), 'last_name', ['class' => 'control-label col-xs-3 text-danger required']) ?>
    <div class="col-xs-8">
        <?= form_input([
            'name'  => 'last_name',
            'id'    => 'last_name',
            'class' => 'form-control input-sm',
            'value' => $person_info->last_name,
        ] + (!empty($employeeProfileForm) ? ['aria-required' => 'true'] : [])) ?>
    </div>
</div>

<?php if (!empty($compactCustomer)): ?>
    <?= view('people/contact_fields', ['person_info' => $person_info]) ?>
    <details class="pw-disclosure customer-fields">
        <summary><?= esc(lang('CustomerExperience.details')) ?></summary>
<?php endif ?>
<div class="form-group form-group-sm">
    <span id="gender-label" class="control-label col-xs-3<?= !empty($basic_version) ? ' text-danger required' : '' ?>"><?= esc(lang('Common.gender')) ?></span>
    <div class="col-xs-8" role="group" aria-labelledby="gender-label">
        <label class="radio-inline">
            <?= form_radio([
                'name'    => 'gender',
                'type'    => 'radio',
                'id'      => 'gender-male',
                'value'   => 1,
                'checked' => $person_info->gender === '1'
            ]) ?> <?= lang('Common.gender_male') ?>
        </label>
        <label class="radio-inline">
            <?= form_radio([
                'name'    => 'gender',
                'type'    => 'radio',
                'id'      => 'gender-female',
                'value'   => 0,
                'checked' => $person_info->gender === '0'
            ]) ?> <?= lang('Common.gender_female') ?>
        </label>

    </div>
</div>

<?php if (!empty($employeeProfileForm)): ?>
    </div>
</section>
<section class="pos-form-card" aria-labelledby="employee-contact-heading">
    <h4 id="employee-contact-heading"><?= esc(lang('EmployeePermissions.form_contact')) ?></h4>
    <div class="pos-form-grid">
<?php endif ?>
<?php if (empty($compactCustomer)): ?>
    <?= view('people/contact_fields', ['person_info' => $person_info, 'emailFirst' => true]) ?>
<?php endif ?>
<?php if (!empty($employeeProfileForm)): ?>
    </div>
</section>
<details class="pos-form-card pos-form-disclosure">
    <summary><?= esc(lang('EmployeePermissions.form_extra')) ?></summary>
    <div class="pos-form-grid">
<?php endif ?>

<div class="form-group form-group-sm">
    <?= form_label(lang('Common.address_1'), 'address_1', ['class' => 'control-label col-xs-3']) ?>
    <div class="col-xs-8">
        <?= form_input([
            'name'  => 'address_1',
            'id'    => 'address_1',
            'class' => 'form-control input-sm',
            'value' => $person_info->address_1
        ]) ?>
    </div>
</div>

<div class="form-group form-group-sm">
    <?= form_label(lang('Common.address_2'), 'address_2', ['class' => 'control-label col-xs-3']) ?>
    <div class="col-xs-8">
        <?= form_input([
            'name'  => 'address_2',
            'id'    => 'address_2',
            'class' => 'form-control input-sm',
            'value' => $person_info->address_2
        ]) ?>
    </div>
</div>

<div class="form-group form-group-sm">
    <?= form_label(lang('Common.city'), 'city', ['class' => 'control-label col-xs-3']) ?>
    <div class="col-xs-8">
        <?= form_input([
            'name'  => 'city',
            'id'    => 'city',
            'class' => 'form-control input-sm',
            'value' => $person_info->city
        ]) ?>
    </div>
</div>

<div class="form-group form-group-sm">
    <?= form_label(lang('Common.state'), 'state', ['class' => 'control-label col-xs-3']) ?>
    <div class="col-xs-8">
        <?= form_input([
            'name'  => 'state',
            'id'    => 'state',
            'class' => 'form-control input-sm',
            'value' => $person_info->state
        ]) ?>
    </div>
</div>

<div class="form-group form-group-sm">
    <?= form_label(lang('Common.zip'), 'zip', ['class' => 'control-label col-xs-3']) ?>
    <div class="col-xs-8">
        <?= form_input([
            'name'  => 'zip',
            'id'    => 'postcode',
            'class' => 'form-control input-sm',
            'value' => $person_info->zip
        ]) ?>
    </div>
</div>

<div class="form-group form-group-sm">
    <?= form_label(lang('Common.country'), 'country', ['class' => 'control-label col-xs-3']) ?>
    <div class="col-xs-8">
        <?= form_input([
            'name'  => 'country',
            'id'    => 'country',
            'class' => 'form-control input-sm',
            'value' => $person_info->country
        ]) ?>
    </div>
</div>

<div class="form-group form-group-sm">
    <?= form_label(lang('Common.comments'), 'comments', ['class' => 'control-label col-xs-3']) ?>
    <div class="col-xs-8">
        <?= form_textarea([
            'name'  => 'comments',
            'id'    => 'comments',
            'class' => 'form-control input-sm',
            'value' => $person_info->comments
        ]) ?>
    </div>
</div>

<?php if (!empty($compactCustomer)): ?>
    </details>
<?php endif ?>
<?php if (!empty($employeeProfileForm)): ?>
    </div>
</details>
<?php endif ?>

<script type="text/javascript">
    // Validation and submit handling
    $(document).ready(function() {
        nominatim.init({
            fields: {
                postcode: {
                    dependencies: ["postcode", "city", "state", "country"],
                    response: {
                        field: 'postalcode',
                        format: ["postcode", "village|town|hamlet|city_district|city", "state", "country"]
                    }
                },

                city: {
                    dependencies: ["postcode", "city", "state", "country"],
                    response: {
                        format: ["postcode", "village|town|hamlet|city_district|city", "state", "country"]
                    }
                },

                state: {
                    dependencies: ["state", "country"]
                },

                country: {
                    dependencies: ["state", "country"]
                }
            },
            language: '<?= current_language_code() ?>',
            country_codes: '<?= esc($config['country_codes'], 'js') ?>'
        });
    });
</script>
