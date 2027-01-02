<?php
/** @var array $importHeaders */
$importMessages = [];

foreach (['barcode', 'cells', 'duplicate', 'format', 'foreign_cost', 'headers', 'number', 'required', 'row', 'size', 'unavailable', 'unit_fields', 'review_heading', 'review_reading', 'review_ready', 'review_blocked', 'review_unavailable', 'review_total', 'review_ready_count', 'review_bad_count', 'review_new', 'review_update', 'review_issue_list', 'review_row', 'review_item', 'review_barcode', 'review_field', 'review_problem', 'review_conflict', 'review_file_rows', 'review_owner_item', 'review_owner_unit', 'review_owner_kit', 'review_deleted', 'review_sample', 'review_more', 'review_download', 'review_limit', 'review_import', 'review_importing', 'review_completed', 'review_done', 'review_unknown', 'review_change_file', 'review_qty_warning', 'review_permission', 'review_attribute', 'barcode_existing', 'duplicate_id', 'import_action'] as $key) {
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

        <section class="pos-item-import-step pos-import-review" data-import-review hidden aria-labelledby="pos_import_review_heading">
            <div class="pos-item-import-heading" id="pos_import_review_heading">
                <span class="pos-item-import-number" aria-hidden="true">3</span>
                <?= esc(lang('ItemImport.review_heading')) ?>
            </div>
            <p class="pos-import-status" data-review-message role="status" aria-live="polite" aria-atomic="true"></p>
            <div class="pos-import-summary" data-review-summary hidden></div>
            <p class="help-block" data-review-warning hidden></p>
            <div data-review-issues hidden>
                <div class="pos-import-issues-head">
                    <strong><?= esc(lang('ItemImport.review_issue_list')) ?></strong>
                    <button type="button" class="btn btn-default" data-review-download><?= esc(lang('ItemImport.review_download')) ?></button>
                </div>
                <p class="help-block" data-review-limit hidden></p>
                <div class="pos-import-issue-list" data-review-list role="list"></div>
                <button type="button" class="btn btn-default btn-block" data-review-more hidden><?= esc(lang('ItemImport.review_more')) ?></button>
            </div>
            <details class="pos-item-import-advanced" data-review-sample hidden>
                <summary><?= esc(lang('ItemImport.review_sample')) ?></summary>
                <ul class="pos-import-sample-list" data-review-sample-list></ul>
            </details>
        </section>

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
        const $review = $form.find('[data-import-review]');
        const $submit = () => $form.closest('.modal').find('#submit');
        let generation = 0;
        let reviewedFile = null, prepared = null, report = null, finished = false, uncertain = false, shown = 0;
        const setButton = (label, disabled) => $submit().text(label).prop('disabled', disabled).css('opacity', '');
        const status = (message, state) => {
            $review.prop('hidden', false).attr('data-state', state);
            $review.find('[data-review-message]').text(message);
        };
        const resetPanel = () => {
            $form.closest('.modal').find('#error_message_box').empty().hide();
            $review.find('[data-review-summary], [data-review-warning], [data-review-issues], [data-review-sample], [data-review-limit], [data-review-more]').prop('hidden', true);
            $review.find('[data-review-list], [data-review-sample-list], [data-review-summary]').empty();
        };
        const fieldLabel = field => labels[field] || field || '—';
        const conflictText = issue => {
            const c = issue.conflict || {};
            const parts = [];
            if (c.name) parts.push((messages['review_owner_' + c.kind] || '') + ': ' + c.name + (c.id ? ' #' + c.id : '') + (c.unit ? ' · ' + c.unit : '') + (c.deleted ? ' · ' + messages.review_deleted : ''));
            if (Array.isArray(c.rows) && c.rows.length) parts.push(messages.review_file_rows + ': ' + c.rows.join(', ') + (c.count > c.rows.length ? ' … (' + c.count + ')' : ''));
            return parts.join(' · ');
        };
        const displayIssues = () => {
            if (!report) return;
            const target = $review.find('[data-review-list]');
            for (const issue of report.issues.slice(shown, shown + 20)) {
                const card = $('<article>').addClass('pos-import-issue').attr('role','listitem');
                $('<span>').addClass('pos-import-row-number').text(messages.review_row + ' ' + issue.row).appendTo(card);
                const detail = $('<div>').addClass('pos-import-issue-detail').appendTo(card);
                $('<strong>').text(issue.name || '—').appendTo(detail);
                const code = $('<div>').addClass('pos-import-issue-code').appendTo(detail);
                $('<span>').text(fieldLabel(issue.field)).appendTo(code);
                if (issue.barcode) $('<bdi>').attr('dir','ltr').text(issue.barcode).appendTo(code);
                $('<p>').addClass('pos-import-issue-message').text(issue.message || messages[issue.key] || messages.format).appendTo(detail);
                if (conflictText(issue)) $('<p>').addClass('pos-import-issue-conflict').text(conflictText(issue)).appendTo(detail);
                card.appendTo(target);
            }
            shown = Math.min(shown + 20, report.issues.length);
            $review.find('[data-review-more]').prop('hidden', shown >= report.issues.length);
        };
        const render = result => {
            resetPanel();
            report = result;
            shown = 0;
            const summary = $review.find('[data-review-summary]').prop('hidden', false);
            for (const [key, value, tone] of [['review_total',result.total,''],['review_ready_count',result.ready,'ready'],['review_bad_count',result.blocked,'blocked'],['review_new',result.new,''],['review_update',result.updates,'']]) {
                const card = $('<div>').addClass('pos-import-metric').attr('data-tone',tone).appendTo(summary);
                $('<span>').text(messages[key]).appendTo(card);
                $('<strong>').text(value || 0).appendTo(card);
            }
            const state = result.can_import ? 'ready' : 'blocked';
            status(result.file_error || messages[result.can_import ? 'review_ready' : 'review_blocked'],state);
            const warning = $review.find('[data-review-warning]');
            if (result.updates) warning.text(messages.review_qty_warning).prop('hidden',false);
            if (!result.can_import) warning.text(messages.review_change_file).prop('hidden',false);
            if (result.issues.length) {
                $review.find('[data-review-issues]').prop('hidden',false);
                $review.find('[data-review-limit]').text(messages.review_limit).prop('hidden',result.issue_count <= result.issues.length);
                displayIssues();
            }
            if (result.sample.length) {
                const list = $review.find('[data-review-sample-list]');
                for (const row of result.sample) {
                    const li = $('<li>').appendTo(list);
                    $('<bdi>').text('#' + row.row).appendTo(li);
                    $('<span>').text(row.name).appendTo(li);
                    $('<bdi>').attr('dir','ltr').text(row.barcode || '').appendTo(li);
                    $('<small>').text(messages[row.operation === 'update' ? 'review_update' : 'review_new']).appendTo(li);
                }
                $review.find('[data-review-sample]').prop('hidden',false);
            }
            setButton(result.can_import ? messages.review_import + ' (' + result.ready + ')' : messages.import_action, !result.can_import);
            $review[0]?.scrollIntoView({block:'nearest'});
        };
        $form.on('click','[data-review-more]',displayIssues);
        $form.on('click','[data-review-download]',() => {
            if (!report || !report.issues.length || !window.XLSX) return;
            const rows = [[messages.review_row,messages.review_item,messages.review_barcode,messages.review_field,messages.review_problem,messages.review_conflict]];
            for (const issue of report.issues) rows.push([issue.row,issue.name || '',String(issue.barcode || ''),fieldLabel(issue.field),issue.message || messages[issue.key] || messages.format,conflictText(issue)]);
            const sheet = XLSX.utils.aoa_to_sheet(rows);
            sheet['!cols'] = [{wch:12},{wch:38},{wch:25},{wch:24},{wch:60},{wch:60}];
            const book = XLSX.utils.book_new();
            book.Workbook = {Views:[{RTL:document.documentElement.dir === 'rtl'}]};
            XLSX.utils.book_append_sheet(book,sheet,messages.review_heading.slice(0,31));
            XLSX.writeFile(book,'POS-Import-Issues.xlsx',{bookType:'xlsx',compression:true});
        });
        const reviewFile = async () => {
            if (busy || uncertain || finished) return;
            const form = $form[0], file = form.elements.file_path.files[0], current = ++generation;
            reviewedFile = null; prepared = null; report = null; finished = false; uncertain = false;
            resetPanel();
            if (!file) { $review.prop('hidden',true); setButton(messages.import_action,true); return; }
            status(messages.review_reading,'loading');
            setButton(messages.review_reading,true);
            try {
                if (file.size > 5 * 1024 * 1024) throw new Error('size');
                let serverFile = file, schema = '', local = {issues:[],total:null,valid:null};
                if (/\.xlsx$/i.test(file.name)) {
                    if (!window.XLSX || typeof window.posItemImport?.reviewWorkbook !== 'function') throw new Error('unavailable');
                    local = posItemImport.reviewWorkbook(XLSX,await file.arrayBuffer(),labels);
                    serverFile = new File([local.csv],'items.csv',{type:'text/csv'});
                    schema = local.schema;
                } else if (!/\.csv$/i.test(file.name)) throw new Error('format');
                if (current !== generation || !form.isConnected) return;
                let result = {total:0,ready:0,new:0,updates:0,blocked:0,issue_count:0,issues:[],sample:[],can_import:false};
                if (local.valid !== 0) {
                    const data = new FormData(form);
                    data.set('file_path',serverFile);
                    if (schema) data.set('item_import_schema',schema);
                    data.set('item_import_review','preview');
                    const response = await fetch(form.action,{method:'POST',body:data,credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest'}});
                    const body = await response.json();
                    if (!response.ok || !body.review) throw new Error('review_unavailable');
                    result = body.review;
                }
                if (current !== generation || !form.isConnected) return;
                result.total += local.issues.length;
                result.blocked += local.issues.length;
                if (result.file_error && local.total !== null) {
                    result.total = local.total;
                    result.blocked = local.total;
                }
                result.issue_count += local.issues.length;
                result.issues = local.issues.map(i => ({...i,message:messages[i.key] || messages.format})).concat(result.issues).sort((a,b)=>a.row-b.row);
                result.can_import = result.can_import && local.issues.length === 0;
                reviewedFile = file;
                prepared = result.can_import ? {serverFile,schema} : null;
                render(result);
            } catch (error) {
                if (current !== generation || !form.isConnected) return;
                status(messages[error.message] || messages.review_unavailable,'blocked');
                showError(error);
                setButton(messages.import_action,true);
            }
        };
        $form.on('click','#file_path',function() {
            if (!busy && !finished && !uncertain && this.value) {
                // Browsers do not emit change when the same corrected filename
                // is selected again unless the input is reset.
                this.value = '';
                reviewFile();
            }
        });
        $form.on('change','#file_path',reviewFile);
        $form.on('clear.bs.fileinput',reviewFile);
        setButton(messages.import_action,true);
        $('#csv_form').validate($.extend({
            submitHandler: function(form) {
                if (finished) { dialog_support.hide(); return false; }
                if (busy || uncertain || !prepared || reviewedFile !== form.elements.file_path.files[0]) return false;
                busy = true;
                status(messages.review_importing,'loading');
                setButton(messages.review_importing,true);
                const data = new FormData(form);
                data.set('file_path',prepared.serverFile);
                if (prepared.schema) data.set('item_import_schema',prepared.schema);
                data.set('item_import_review','commit');
                $form.find('#file_path').prop('disabled',true);
                $(form).ajaxSubmit({
                    formData:data,dataType:'json',
                    success: function(response) {
                        if (!form.isConnected) return;
                        if (response.success) {
                            finished = true;
                            resetPanel();
                            status(messages.review_completed + ' (' + (response.count ?? report.ready) + ')','complete');
                            const summary = $review.find('[data-review-summary]').prop('hidden', false);
                            for (const [key,value] of [['review_total',response.count ?? report.ready],['review_new',response.new_count ?? report.new],['review_update',response.updated_count ?? report.updates]]) {
                                const card = $('<div>').addClass('pos-import-metric').appendTo(summary);
                                $('<span>').text(messages[key]).appendTo(card);
                                $('<strong>').text(value).appendTo(card);
                            }
                            table_support.handle_submit('<?= esc('items') ?>',response);
                            setButton(messages.review_done,false);
                        } else if (response.review) {
                            prepared = null; render(response.review);
                        } else {
                            prepared = null;
                            status(response.message || messages.review_blocked,'blocked');
                            if (response.row_detail) {
                                render({...report,ready:Math.max(0,report.ready-1),blocked:1,can_import:false,issue_count:1,issues:[{...response.row_detail,field:'',conflict:{}}],sample:[]});
                                status(response.message,'blocked');
                            }
                            showMessage(response.message || messages.review_blocked);
                            setButton(messages.import_action,true);
                        }
                    },
                    error: function() {
                        uncertain = true;
                        status(messages.review_unknown,'blocked');
                        setButton(messages.import_action,true);
                    },
                    complete: function() {
                        busy = false;
                        if (finished) setButton(messages.review_done,false);
                        else if (!uncertain) $form.find('#file_path').prop('disabled',false);
                    }
                });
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
