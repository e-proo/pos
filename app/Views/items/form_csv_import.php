<?php
/** @var array $importHeaders */
$importMessages = [];

foreach (['barcode', 'cells', 'duplicate', 'format', 'headers', 'number', 'required', 'row', 'size', 'unavailable'] as $key) {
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
                    <details class="pos-item-import-advanced">
                        <summary><?= esc(lang('ItemImport.advanced')) ?></summary>
                        <div class="pos-item-import-advanced-content">
                            <button type="button" id="item_import_template_full" data-import-template="full" class="btn btn-default btn-block">
                                <span class="glyphicon glyphicon-download-alt" aria-hidden="true"></span>
                                <?= esc(lang('ItemImport.download_full')) ?>
                            </button>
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
        $form.find('[data-import-template]').on('click', function() {
            try {
                if (!window.XLSX || !window.posItemImport) throw new Error('unavailable');
                const mode = this.dataset.importTemplate;
                const filename = mode === 'short' ? 'قالب-الأصناف-المختصر.xlsx' : 'قالب-الأصناف-الكامل.xlsx';
                XLSX.writeFile(posItemImport.template(XLSX, labels, mode), filename, {bookType: 'xlsx', compression: true, cellStyles: true});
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
                            const csv = posItemImport.workbookCsv(XLSX, await file.arrayBuffer(), labels);
                            if (!form.isConnected) { unlock(); return; }
                            if (form.elements.file_path.files[0] !== file) throw new Error('format');
                            options.formData = new FormData(form);
                            options.formData.set('file_path', new File([csv], 'items.csv', {type: 'text/csv'}));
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
