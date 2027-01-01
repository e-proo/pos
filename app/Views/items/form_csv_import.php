<?php
/** @var array $importHeaders */
$importMessages = [];

foreach (['barcode', 'cells', 'duplicate', 'format', 'foreign_cost', 'headers', 'number', 'required', 'row', 'size', 'unavailable', 'unit_fields'] as $key) {
    $importMessages[$key] = lang('ItemImport.' . $key);
}
?>
<ul id="error_message_box" class="error_message_box" role="alert"></ul>

<?= form_open_multipart('items/importCsvFile/', ['id' => 'csv_form', 'class' => 'form-horizontal pos-item-import', 'data-plugin-form' => 'true']) ?>
    <fieldset id="item_basic_info">

        <div class="form-group form-group-sm">
            <div class="col-xs-12">
                <section class="pos-item-import-step" aria-labelledby="item_import_download_heading">
                    <div class="pos-item-import-heading" id="item_import_download_heading">
                        <span class="pos-item-import-number" aria-hidden="true">1</span>
                        <?= esc(lang('ItemImport.download_heading')) ?>
                    </div>
                    <button type="button" id="item_import_template" data-import-template="short" class="btn btn-primary btn-block">
                        <span class="glyphicon glyphicon-download-alt" aria-hidden="true"></span>
                        <?= esc(lang('ItemImport.download_short')) ?>
                    </button>
                    <p class="help-block"><?= esc(lang('ItemImport.short_help')) ?></p>
                    <button type="button" id="item_import_template_full" data-import-template="full" class="btn btn-default btn-block">
                        <span class="glyphicon glyphicon-download-alt" aria-hidden="true"></span>
                        <?= esc(lang('ItemImport.download_full')) ?>
                    </button>
                    <details class="pos-item-import-advanced pos-item-import-custom">
                        <summary><?= esc(lang('ItemImport.custom')) ?></summary>
                        <p class="help-block"><?= esc(lang('ItemImport.custom_help')) ?></p>
                        <div class="pos-import-fields">
                        <?php
                            $groups = [
                                'field_general' => ['Item Name', 'Id', 'Barcode', 'Category', 'Supplier ID', 'HSN'],
                                'field_prices'  => ['Cost Price', 'Unit Price', 'Cost SAR', 'Cost USD'],
                                'field_stock'   => [...array_filter(array_keys($importHeaders), static fn ($key) => str_starts_with($key, 'location_')), 'Reorder Level', 'Tax 1 Name', 'Tax 1 Percent', 'Tax 2 Name', 'Tax 2 Percent'],
                                'field_other'   => ['Description', 'Allow Alt Description', 'Item has Serial Number', 'Image', ...array_filter(array_keys($importHeaders), static fn ($key) => str_starts_with($key, 'attribute_'))],
                            ];
$defaults = ['Item Name', 'Category', 'Cost Price', 'Unit Price', 'Barcode'];

foreach ($groups as $group => $fields): ?>
                            <fieldset class="pos-import-field-group">
                                <legend><?= esc(lang('ItemImport.' . $group)) ?></legend>
                                <?php foreach ($fields as $field): if (!isset($importHeaders[$field])) {
                                    continue;
                                } ?>
                                    <label class="pos-import-check">
                                        <input type="checkbox" data-import-field value="<?= esc($field, 'attr') ?>" <?= in_array($field, $defaults, true) || str_starts_with($field, 'location_') ? 'checked data-default-checked' : '' ?>>
                                        <span><?= esc($importHeaders[$field]) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </fieldset>
                        <?php endforeach; ?>
                        </div>
                        <?php if ($importUnitsAvailable): ?>
                            <fieldset class="pos-import-field-group pos-import-units">
                                <legend><?= esc(lang('ItemImport.units_heading')) ?></legend>
                                <label class="pos-import-check"><input type="checkbox" data-import-field value="Base Unit"><span><?= esc($importHeaders['Base Unit']) ?></span></label>
                                <label class="pos-import-check"><input type="checkbox" data-import-field value="Purchase Unit"><span><?= esc($importHeaders['Purchase Unit']) ?></span></label>
                                <label for="import_unit_count"><?= esc(lang('ItemImport.units_count')) ?></label>
                                <select class="form-control" id="import_unit_count" data-import-unit-count>
                                <?php for ($i = 0; $i <= 12; $i++): ?>
                                    <option value="<?= $i ?>"><?= $i ?></option>
                                <?php endfor; ?>
                                </select>
                                <div class="pos-import-unit-extras" data-import-unit-extras hidden>
                                    <label class="pos-import-check"><input type="checkbox" data-import-unit-price checked><span><?= esc(lang('ItemImport.unit_prices')) ?></span></label>
                                    <label class="pos-import-check"><input type="checkbox" data-import-unit-barcode checked><span><?= esc(lang('ItemImport.unit_barcodes')) ?></span></label>
                                </div>
                                <p class="help-block"><?= esc(lang('ItemImport.unit_help')) ?></p>
                            </fieldset>
                        <?php endif; ?>
                        <p class="help-block"><?= esc(lang('ItemImport.custom_update_help')) ?></p>
                        <?php if ($importUnitsAvailable): ?><p class="help-block"><?= esc(lang('ItemImport.foreign_help')) ?></p><?php endif; ?>
                        <div class="pos-import-custom-actions">
                            <button type="button" class="btn btn-default" data-import-reset><?= esc(lang('ItemImport.reset_fields')) ?></button>
                            <span role="status" aria-live="polite" data-import-selected-count></span>
                        </div>
                        <button type="button" id="item_import_template_custom" data-import-template="custom" class="btn btn-primary btn-block">
                            <span class="glyphicon glyphicon-download-alt" aria-hidden="true"></span>
                            <?= esc(lang('ItemImport.custom_download')) ?>
                        </button>
                    </details>
                    <details class="pos-item-import-advanced">
                        <summary><?= esc(lang('ItemImport.advanced')) ?></summary>
                        <div class="pos-item-import-advanced-content">
                            <p class="help-block"><?= esc(lang('ItemImport.instructions')) ?></p>
                            <p class="help-block"><?= esc(lang('ItemImport.barcode_help')) ?></p>
                            <a href="<?= esc('items/generateCsvFile', 'attr') ?>"><?= esc(lang('Common.download_import_template')) ?></a>
                        </div>
                    </details>
                </section>
            </div>
        </div>

        <div class="form-group form-group-sm">
            <div class="col-xs-12">
                <section class="pos-item-import-step" aria-labelledby="item_import_upload_heading">
                    <div class="pos-item-import-heading" id="item_import_upload_heading">
                        <span class="pos-item-import-number" aria-hidden="true">2</span>
                        <?= esc(lang('ItemImport.upload_heading')) ?>
                    </div>
                    <p class="help-block"><?= esc(lang('ItemImport.upload_help')) ?></p>
                    <div class="fileinput fileinput-new input-group" data-provides="fileinput">
                        <div class="form-control" data-trigger="fileinput"><i class="glyphicon glyphicon-file fileinput-exists"></i><span class="fileinput-filename"></span></div>
                        <span class="input-group-addon input-sm btn btn-default btn-file">
                            <span class="fileinput-new"><?= lang('Common.import_select_file') ?></span><span class="fileinput-exists"><?= lang('Common.import_change_file') ?></span><input type="file" id="file_path" name="file_path" accept=".xlsx,.csv">
                        </span>
                        <a href="#" class="input-group-addon input-sm btn btn-default fileinput-exists" data-dismiss="fileinput"><?= lang('Common.import_remove_file') ?></a>
                    </div>
                </section>
            </div>
        </div>

        <?= pluginContent('item_csv_import_form_fields') ?>

    </fieldset>
<?= form_close() ?>

<script type="text/javascript">
    $(document).ready(function() {
        const labels = <?= json_encode($importHeaders, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const messages = <?= json_encode($importMessages, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        let busy = false;
        const $form = $('#csv_form');
        const showMessage = function(message) {
            const box = $form.closest('.modal').find('#error_message_box').empty().append($('<li>').text(message)).show();
            box[0]?.scrollIntoView({block: 'nearest'});
        };
        const showError = function(error) {
            const key = typeof error === 'string' ? error : error.message;
            const prefix = Number.isInteger(error.row) ? messages.row + ' ' + error.row + ': ' : '';
            showMessage(prefix + (messages[key] || messages.format));
        };
        const unlock = function() {
            busy = false;
            $form.closest('.modal').find('#submit').prop('disabled', false).css('opacity', '');
        };
        const selected = () => {
            const keys = $form.find('[data-import-field]:checked').map(function() { return this.value; }).get();
            const count = Number($form.find('[data-import-unit-count]').val() || 0);
            if (count && !keys.includes('Base Unit')) keys.push('Base Unit');
            for (let slot = 1; slot <= count; slot++) {
                keys.push('Unit ' + slot + ' Name', 'Unit ' + slot + ' Factor');
                if ($form.find('[data-import-unit-price]').prop('checked')) keys.push('Unit ' + slot + ' Price');
                if ($form.find('[data-import-unit-barcode]').prop('checked')) keys.push('Unit ' + slot + ' Barcode');
            }
            return keys;
        };
        const updateSelection = () => {
            const count = Number($form.find('[data-import-unit-count]').val() || 0);
            $form.find('[data-import-unit-extras]').prop('hidden', count === 0);
            const baseField = $form.find('[data-import-field][value="Base Unit"]');
            if (count > 0) baseField.prop('checked', true);
            baseField.prop('disabled', count > 0);
            const keys = selected();
            $form.find('[data-import-selected-count]').text(<?= json_encode(lang('ItemImport.selected_columns'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?> + ': ' + keys.length);
            $form.find('#item_import_template_custom').prop('disabled', !keys.includes('Item Name') && !keys.includes('Id'));
        };
        $form.find('[data-import-field], [data-import-unit-count], [data-import-unit-price], [data-import-unit-barcode]').on('change', function() {
            const tax = /^Tax ([12]) (Name|Percent)$/.exec(this.value || '');
            if (tax) {
                const partner = 'Tax ' + tax[1] + ' ' + (tax[2] === 'Name' ? 'Percent' : 'Name');
                $form.find('[data-import-field]').filter(function() { return this.value === partner; }).prop('checked', this.checked);
            }
            updateSelection();
        });
        $form.find('[data-import-reset]').on('click', function() {
            $form.find('[data-import-field]').each(function() { this.checked = this.hasAttribute('data-default-checked'); });
            $form.find('[data-import-unit-count]').val('0');
            $form.find('[data-import-unit-price], [data-import-unit-barcode]').prop('checked', true);
            updateSelection();
        });
        updateSelection();
        $form.find('[data-import-template]').on('click', function() {
            try {
                if (!window.XLSX || !window.posItemImport) throw new Error('unavailable');
                const mode = this.dataset.importTemplate;
                const filename = mode === 'short' ? 'قالب-الأصناف-المختصر.xlsx' : mode === 'custom' ? 'قالب-الأصناف-المخصص.xlsx' : 'قالب-الأصناف-الكامل.xlsx';
                XLSX.writeFile(posItemImport.template(XLSX, labels, mode, mode === 'custom' ? selected() : []), filename, {bookType: 'xlsx', compression: true, cellStyles: true});
            } catch (error) {
                showError(error);
            }
        });
        $('#csv_form').validate($.extend({
            submitHandler: function(form) {
                (async function() {
                    if (busy) return false;
                    busy = true;
                    const file = form.elements.file_path.files[0];
                    const options = {
                        success: function(response) {
                            if (!form.isConnected) return;
                            if (response.success) {
                                dialog_support.hide();
                                table_support.handle_submit('<?= esc('items') ?>', response);
                            } else {
                                showMessage(response.message || messages.format);
                            }
                        },
                        error: function() { showError('format'); },
                        complete: unlock,
                        dataType: 'json'
                    };
                    try {
                        if (!file || file.size > 5 * 1024 * 1024) throw new Error('size');
                        if (/\.xlsx$/i.test(file.name)) {
                            if (!window.XLSX || !window.posItemImport) throw new Error('unavailable');
                            const imported = posItemImport.workbookImport(XLSX, await file.arrayBuffer(), labels);
                            if (!form.isConnected) { unlock(); return; }
                            if (form.elements.file_path.files[0] !== file) throw new Error('format');
                            options.formData = new FormData(form);
                            options.formData.set('file_path', new File([imported.csv], 'items.csv', {type: 'text/csv'}));
                            if (imported.schema) options.formData.set('item_import_schema', imported.schema);
                        } else if (!/\.csv$/i.test(file.name)) {
                            throw new Error('format');
                        }
                        $(form).ajaxSubmit(options);
                    } catch (error) {
                        showError(error);
                        // The dialog disables submit immediately after form validation.
                        setTimeout(unlock, 0);
                    }
                })();
                return false;
            },

            errorLabelContainer: '#error_message_box',

            rules: {
                file_path: 'required'
            },

            messages: {
                file_path: <?= json_encode(lang('ItemImport.select_file'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>
            }
        }, form_support.error));
    });
</script>
