<?php
use App\Libraries\ItemUnitMath;
use App\Models\ItemUnitProfile;

$profile   = $unit_profile ?? null;
$primary   = ItemUnitProfile::primaryPack($profile, (string) $item_info->receiving_quantity);
$baseLabel = ItemUnitProfile::baseLabel($profile);
$initial   = (string) ($item_quantities[$stock_location] ?? current($item_quantities));
$countData = ['pack' => $primary, 'revision' => $profile['revision'] ?? 0,
    'whole'          => ($profile['base_code'] ?? null) === 'piece',
    'base_label'     => $baseLabel, 'quantities' => $item_quantities];
?>
<?= form_open("items/saveInventory/{$item_info->item_id}", ['id' => 'item_form', 'class' => 'form-horizontal']) ?>
    <?= form_hidden('inventory_count_key', $inventory_count_key) ?>
    <?= form_hidden('expected_quantity', $initial) ?>
    <input type="hidden" name="count_units" value="">
    <section class="pos-count-panel" data-pos-unit-count data-count="<?= esc(json_encode($countData, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'attr') ?>">
        <header class="pos-count-product">
            <h3><?= esc($item_info->name) ?></h3>
            <div class="pos-count-meta">
                <?php if (!empty($item_info->item_number)): ?><bdi><?= esc($item_info->item_number) ?></bdi><?php endif ?>
                <span><?= esc($item_info->category) ?></span>
            </div>
        </header>
        <?php if (count($stock_locations) > 1): ?>
        <label class="pos-unit-field">
            <span><?= esc(lang('Items.stock_location')) ?></span>
            <?= form_dropdown('stock_location', $stock_locations, $stock_location, ['class' => 'form-control']) ?>
        </label>
        <?php else: ?>
            <input type="hidden" name="stock_location" value="<?= esc((string) $stock_location, 'attr') ?>">
            <span class="pos-unit-help"><?= esc(lang('Items.stock_location')) ?>: <?= esc((string) ($stock_locations[$stock_location] ?? current($stock_locations))) ?></span>
        <?php endif ?>
        <div class="pos-count-card">
            <span><?= esc(lang('ItemUnits.current')) ?></span>
            <strong data-count-current><?= esc(ItemUnitProfile::displayQuantity($initial, $profile, (string) $item_info->receiving_quantity)) ?></strong>
            <?php if ($primary): ?><small class="pos-unit-help"><?= esc(lang('ItemUnits.equivalent')) ?></small><?php endif ?>
        </div>
        <section class="pos-count-section" aria-labelledby="pos-count-heading">
            <h4 class="pos-count-title" id="pos-count-heading"><?= esc(lang('ItemUnits.actual')) ?></h4>
            <p class="pos-unit-help"><?= esc(lang($primary ? 'ItemUnits.count_help' : 'ItemUnits.count_base_only')) ?></p>
            <?php if ($primary): ?>
                <div class="pos-count-inputs">
                    <label class="pos-unit-field">
                        <span><?= esc(lang('ItemUnits.packs')) ?> · <?= esc($primary['label']) ?></span>
                        <input type="text" inputmode="numeric" autocomplete="off" class="form-control" data-count-packs placeholder="0">
                        <small class="pos-unit-help">1 <?= esc($primary['label']) ?> = <?= esc(ItemUnitMath::compact((string) $primary['factor'])) ?> <?= esc($baseLabel) ?></small>
                    </label>
                    <label class="pos-unit-field">
                        <span><?= esc(lang('ItemUnits.loose')) ?> · <?= esc($baseLabel) ?></span>
                        <input type="text" inputmode="decimal" autocomplete="off" class="form-control" data-count-loose placeholder="0">
                    </label>
                </div>
                <input type="hidden" name="counted_quantity" id="counted_quantity" value="">
            <?php else: ?>
                <label class="pos-unit-field">
                    <span><?= esc(lang('InventoryControl.counted')) ?> (<?= esc($baseLabel) ?>)</span>
                    <input type="text" inputmode="decimal" name="counted_quantity" id="counted_quantity" autocomplete="off" class="form-control" required>
                </label>
            <?php endif ?>
            <div class="pos-count-preview" aria-live="polite">
                <div><span><?= esc(lang('ItemUnits.total')) ?></span><strong data-count-total>—</strong></div>
                <div><span><?= esc(lang('ItemUnits.difference')) ?></span><strong data-count-delta>—</strong></div>
            </div>
            <p class="pos-unit-error" data-count-error hidden role="alert"><?= esc(lang('ItemUnits.invalid_quantity')) ?></p>
        </section>
        <label class="pos-unit-field">
            <span><?= esc(lang('ItemUnits.reason')) ?></span>
            <textarea name="trans_comment" id="trans_comment" class="form-control" maxlength="250" required rows="2"></textarea>
        </label>
        <ul id="error_message_box" class="error_message_box"></ul>
    </section>
<?= form_close() ?>

<script type="text/javascript">
    window.PosItemUnits && window.PosItemUnits.mountAll();
    $(document).ready(function() {
        const form = $('#item_form');
        form.validate($.extend({
            submitHandler: function(form) {
                const panel = form.querySelector('[data-pos-unit-count]');
                if (!panel.posValidateCount || !panel.posValidateCount()) { setTimeout(() => $('#submit').prop('disabled', false).css('opacity',1),0); return false; }
                $(form).ajaxSubmit({
                    success: function(response) {
                        if (response.success) dialog_support.hide();
                        table_support.handle_submit("<?= esc($controller_name) ?>", response);
                    },
                    error: function(xhr) {
                        const response = xhr.responseJSON || {success:false, message:form.dataset.countFailure};
                        const error = form.querySelector('[data-count-error]');
                        error.textContent = response.message || "<?= esc(lang('InventoryControl.blocked'), 'js') ?>";
                        error.hidden = false;
                        $('#submit').prop('disabled',false).css('opacity',1);
                    },
                    dataType: 'json'
                });
            },
            errorLabelContainer: '#error_message_box',
            rules: { trans_comment: { required: true, maxlength: 250 } }
        }, form_support.error));
    });
</script>
