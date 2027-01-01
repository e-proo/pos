<?php
use App\Libraries\ItemUnitMath;

$profile = $unit_profile ?? null;
$legacy  = (string) $item_info->receiving_quantity;
$seed    = $profile ? array_values($profile['units']) : [];
if (!$profile && bccomp($legacy, '1', 3) > 0) {
    $seed[] = ['unit_key' => 'u1', 'label' => lang('ItemUnits.pack'), 'factor' => $legacy, 'sale_price' => null, 'barcode' => null];
}
$baseCode = $profile['base_code'] ?? 'piece';
$purchase = $profile['purchase_key'] ?? ($seed ? 'u1' : 'base');
$labels   = [];

foreach (['base', 'piece', 'kg', 'litre', 'metre', 'unit_name', 'factor', 'factor_prompt', 'factor_example', 'price', 'price_auto', 'price_discount', 'price_surcharge', 'price_zero_base', 'barcode', 'remove', 'invalid_profile', 'invalid_quantity', 'sale_options', 'no_units', 'optional', 'summary', 'preset', 'preset_custom', 'preset_carton', 'preset_box', 'preset_bag', 'preset_bundle', 'preset_pack', 'preset_dozen', 'preset_gram', 'preset_millilitre', 'preset_centimetre', 'preset_millimetre', 'preset_help'] as $key) {
    $labels[$key] = lang('ItemUnits.' . $key);
}
?>
<div class="pos-unit-panel" data-pos-unit-profile data-profile="<?= esc(json_encode([
    'configured' => $profile !== null, 'existing_item' => (int) $item_info->item_id > 0, 'base_code' => $baseCode, 'revision' => $profile['revision'] ?? 0, 'purchase_key' => $purchase,
    'units'      => $seed, 'labels' => $labels,
], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'attr') ?>">
    <details open data-unit-details>
        <summary class="pos-unit-summary">
            <span class="pos-unit-icon" aria-hidden="true"><span class="glyphicon glyphicon-th-large"></span></span>
            <span class="pos-unit-summary-copy">
                <strong><?= esc(lang('ItemUnits.title')) ?></strong>
                <small><?= esc(lang('ItemUnits.subtitle')) ?></small>
            </span>
            <span aria-hidden="true" class="glyphicon glyphicon-chevron-down pos-unit-chevron"></span>
        </summary>
        <div class="pos-unit-body">
            <p class="pos-unit-help"><?= esc(lang('ItemUnits.profile_help')) ?></p>
            <div class="pos-unit-two">
                <label class="pos-unit-field pos-field-normal">
                    <span><?= esc(lang('ItemUnits.base')) ?></span>
                    <select class="form-control" data-unit-base <?= $profile ? 'disabled' : '' ?>>
                        <?php foreach (ItemUnitMath::BASE_CODES as $code): ?>
                            <option value="<?= esc($code, 'attr') ?>" <?= $baseCode === $code ? 'selected' : '' ?>><?= esc(lang('ItemUnits.' . $code)) ?></option>
                        <?php endforeach ?>
                    </select>
                </label>
            </div>
            <?php if ($profile): ?><p class="pos-unit-help"><?= esc(lang('ItemUnits.base_locked')) ?></p><?php endif ?>
            <div class="pos-unit-choose">
                <label class="pos-unit-field pos-field-normal">
                    <span><?= esc(lang('ItemUnits.preset_add')) ?></span>
                    <select class="form-control" data-unit-new-preset aria-describedby="pos-unit-preset-help">
                        <option value="carton"><?= esc(lang('ItemUnits.preset_carton')) ?></option>
                    </select>
                </label>
                <button class="btn btn-primary pos-unit-add" type="button" data-unit-add><span class="glyphicon glyphicon-plus" aria-hidden="true"></span> <?= esc(lang('ItemUnits.add')) ?></button>
                <p id="pos-unit-preset-help" class="pos-unit-help"><?= esc(lang('ItemUnits.preset_help')) ?></p>
            </div>
            <p class="pos-unit-help" data-unit-empty><?= esc(lang('ItemUnits.no_units')) ?></p>
            <div class="pos-unit-list" data-unit-list></div>
            <label class="pos-unit-field pos-field-normal">
                <span><?= esc(lang('ItemUnits.purchase_default')) ?></span>
                <select class="form-control" data-unit-purchase></select>
            </label>
            <p class="pos-unit-error" data-unit-error role="alert" hidden></p>
            <p class="pos-unit-help"><?= esc(lang('ItemUnits.base_price')) ?></p>
        </div>
    </details>
    <input type="hidden" name="unit_profile_json" data-unit-payload>
</div>
<script>window.PosItemUnits && window.PosItemUnits.mountAll();</script>
