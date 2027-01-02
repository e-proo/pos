<?php
/**
 * @var string $controller_name
 * @var string $table_headers
 * @var array $filters
 * @var array $stock_locations
 * @var int $stock_location
 * @var array $config
 * @var string|null $start_date
 * @var string|null $end_date
 * @var array $selected_filters
 */

use App\Libraries\BuiltAssetTags;
use App\Models\Employee;
?>

<?= view('partial/header') ?>
<script src="<?= esc(BuiltAssetTags::versionedUrl('js/pos-item-import.js'), 'attr') ?>" defer></script>
<link rel="stylesheet" href="<?= esc(base_url('css/pos-barcode-sheet.css'), 'attr') ?>">
<script src="<?= esc(base_url('js/pos-barcode-sheet.js'), 'attr') ?>" defer></script>

<script type="text/javascript">
    $(document).ready(function() {
        $('#filters').on('hidden.bs.select', function(e) {
            table_support.refresh();
        });

        if ($('#stock_location').length) {
            $('#stock_location').on('change', function() {
                table_support.refresh();
            });
        }

        // Load the preset daterange picker
        <?= view('partial/daterangepicker') ?>

        $("#daterangepicker").on('apply.daterangepicker', function(ev, picker) {
            table_support.refresh();
        });

        // Set the beginning of time as starting date
        $('#daterangepicker').data('daterangepicker').setStartDate("<?= date($config['dateformat'], mktime(0, 0, 0, 01, 01, 2010)) ?>");
        // Update the hidden inputs with the selected dates before submitting the search data
        start_date = "<?= date('Y-m-d', mktime(0, 0, 0, 01, 01, 2010)) ?>";

        // Override dates from server if provided
        <?php if (isset($start_date) && $start_date): ?>
        start_date = "<?= esc($start_date) ?>";
        <?php endif; ?>
        <?php if (isset($end_date) && $end_date): ?>
        end_date = "<?= esc($end_date) ?>";
        <?php endif; ?>

        <?php
        echo view('partial/bootstrap_tables_locale');
        $employee = model(Employee::class);
        ?>

        table_support.init({
            employee_id: <?= $employee->get_logged_in_employee_info()->person_id ?>,
            resource: '<?= esc($controller_name) ?>',
            headers: <?= $table_headers ?>,
            pageSize: <?= $config['lines_per_page'] ?>,
            uniqueId: 'items.item_id',
            queryParams: function() {
                return $.extend(arguments[0], {
                    "start_date": start_date,
                    "end_date": end_date,
                    "stock_location": $("#stock_location").val(),
                    "filters": $("#filters").val()
                });
            },
            onLoadSuccess: function(response) {
                $('a.rollover').imgPreview({
                    imgCSS: {
                        width: 200
                    },
                    distanceFromCursor: {
                        top: 10,
                        left: -210
                    }
                })
            }
        });
    });
</script>

<?= view('partial/table_filter_persistence', ['additional_params' => ['stock_location']]) ?>

<section class="pos-stock-page pos-stock-catalog pos-section-page">
<?php if (env('POS_MODERN_UI', 'on') !== 'off'): ?>
    <?= view('partial/pos_workspace_styles') ?>
    <script src="<?= esc(base_url('js/pos-workspace.js'), 'attr') ?>" defer></script>
    <?= view('partial/purchase_section_header', ['sectionKey' => 'items', 'headingId' => 'items-section-title']) ?>
<?php endif ?>
<div id="title_bar" class="btn-toolbar print_hide pos-stock-actions pos-section-toolbar">
    <?php if (env('POS_MODERN_UI', 'on') === 'off'): ?><h1><?= esc(lang('Items.inventory')) ?></h1><?php endif ?>
    <button class="btn btn-info btn-sm pull-right modal-dlg" data-btn-submit="<?= esc(lang('ItemImport.import_action'), 'attr') ?>" data-href="<?= "{$controller_name}/csvImport" ?>" title="<?= lang('Items.import_items_csv') ?>">
        <span class="glyphicon glyphicon-import">&nbsp;</span><?= lang('Common.import_csv') ?>
    </button>

    <button class="btn btn-info btn-sm pull-right modal-dlg" data-btn-new="<?= lang('Common.new') ?>" data-btn-submit="<?= lang('Common.submit') ?>" data-href="<?= "$controller_name/view" ?>" title="<?= lang(ucfirst($controller_name) . '.new') ?>">
        <span class="glyphicon glyphicon-tag">&nbsp;</span><?= lang(ucfirst($controller_name) . '.new') ?>
    </button>
    <?php if (env('POS_MODERN_UI', 'on') === 'off'): ?><a class="btn btn-default btn-sm" href="<?= esc(site_url('items/negativeStock'), 'attr') ?>">
        <?= esc(lang('NegativeStock.title')) ?>
    </a><?php endif ?>
</div>

<div id="toolbar">
    <div class="pull-left form-inline pos-stock-catalog-controls" role="toolbar">
        <button id="delete" class="btn btn-default btn-sm print_hide">
            <span class="glyphicon glyphicon-trash">&nbsp;</span><?= lang('Common.delete') ?>
        </button>
        <button id="bulk_edit" class="btn btn-default btn-sm modal-dlg print_hide" data-btn-submit="<?= lang('Common.submit') ?>" data-href="<?= "items/bulkEdit" ?>" title="<?= lang('Items.edit_multiple_items') ?>">
            <span class="glyphicon glyphicon-edit">&nbsp;</span><?= lang('Items.bulk_edit') ?>
        </button>
        <button id="generate_barcodes" class="btn btn-default btn-sm print_hide" data-href="<?= esc(site_url('items/generateBarcodes'), 'attr') ?>" aria-haspopup="dialog" aria-controls="pos-barcode-modal" title="<?= esc(lang('Items.generate_barcodes'), 'attr') ?>">
            <span class="glyphicon glyphicon-barcode">&nbsp;</span><?= lang('Items.generate_barcodes') ?>
        </button>
        <?= form_input(['name' => 'daterangepicker', 'class' => 'form-control input-sm', 'id' => 'daterangepicker', 'aria-label' => lang('Reports.date_range')]) ?>
        <?= form_multiselect('filters[]', $filters, $selected_filters ?? [], [
            'id'                        => 'filters',
            'class'                     => 'selectpicker show-menu-arrow',
            'data-none-selected-text'   => lang('Common.none_selected_text'),
            'data-selected-text-format' => 'count > 1',
            'data-style'                => 'btn-default btn-sm',
            'data-width'                => 'fit'
        ]) ?>
        <?php
        if (count($stock_locations) > 1) {
            echo form_dropdown(
                'stock_location',
                $stock_locations,
                $stock_location,
                [
                    'id'         => 'stock_location',
                    'class'      => 'selectpicker show-menu-arrow',
                    'data-style' => 'btn-default btn-sm',
                    'data-width' => 'fit'
                ]
            );
        }
        ?>
    </div>
</div>

<div id="table_holder">
    <table id="table"></table>
</div>

</section>

<?php $barcodeArabic = str_starts_with(current_language_code(), 'ar'); ?>
<div id="pos-barcode-modal" class="modal fade pos-barcode-modal" tabindex="-1" role="dialog" aria-labelledby="pos-barcode-modal-title"
     data-loading="<?= esc($barcodeArabic ? 'جارٍ تحميل الملصقات…' : 'Loading labels…', 'attr') ?>"
     data-load-error="<?= esc($barcodeArabic ? 'تعذر تحميل الملصقات. أغلِق النافذة وحاول مرة أخرى.' : 'Unable to load the labels. Close this dialog and try again.', 'attr') ?>">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal" aria-label="<?= esc(lang('Common.close'), 'attr') ?>"><span aria-hidden="true">&times;</span></button>
                <h2 id="pos-barcode-modal-title" class="modal-title"><?= esc(lang('Items.generate_barcodes')) ?></h2>
            </div>
            <div class="modal-body" data-barcode-body></div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal"><?= esc(lang('Common.close')) ?></button>
            </div>
        </div>
    </div>
</div>
<?= view('partial/footer') ?>
