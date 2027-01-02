<?php
/**
 * @var string $controller_name
 * @var string $table_headers
 * @var array $filters
 * @var array $selected_filters
 * @var array $config
 * @var string|null $start_date
 * @var string|null $end_date
 */
?>

<?= view('partial/header') ?>
<?php if (env('POS_MODERN_UI', 'on') !== 'off'): ?>
    <?= view('partial/pos_workspace_styles') ?>
    <?= view('partial/management_section_header', ['module' => 'cashups']) ?>
<?php endif ?>


<script type="text/javascript">
    $(document).ready(function() {
        $('#filters').on('hidden.bs.select', function(e) {
            table_support.refresh();
        });

        // Load the preset datarange picker
        <?= view('partial/daterangepicker') ?>

        $("#daterangepicker").on('apply.daterangepicker', function(ev, picker) {
            table_support.refresh();
        });

        <?= view('partial/bootstrap_tables_locale') ?>

        // Override dates from server if provided
        <?php if (isset($start_date) && $start_date): ?>
        start_date = "<?= esc($start_date) ?>";
        <?php endif; ?>
        <?php if (isset($end_date) && $end_date): ?>
        end_date = "<?= esc($end_date) ?>";
        <?php endif; ?>

        table_support.init({
            resource: '<?= esc($controller_name) ?>',
            headers: <?= $table_headers ?>,
            pageSize: <?= $config['lines_per_page'] ?>,
            uniqueId: 'cashup_id',
            queryParams: function() {
                return $.extend(arguments[0], {
                    "end_date": end_date,
                    "filters": $("#filters").val(),
                    "start_date": start_date
                });
            }
        });
    });
</script>
<?= view('partial/table_filter_persistence') ?>


<?php if (!empty($legacy_read_only)): ?>
    <p class="alert alert-info"><?= esc(lang('CashDrawers.error_legacy_read_only')) ?></p>
<?php endif ?>
<div id="title_bar" class="print_hide btn-toolbar">
    <?= view('partial/financial_print_dialog', [
        'printMode'=>'grid','pdfDataUrl'=>site_url('cashups/search') . '?format=pdf-data',
        'allowedColumns'=>array_keys(\App\Libraries\FinancialPrint::headers(cashup_headers())),
        'filename'=>'cashups-report.pdf',
    ], ['saveData'=>false]) ?>
    <?php if (empty($legacy_read_only)): ?><button class="btn btn-info btn-sm pull-right modal-dlg" data-btn-submit="<?= lang('Common.submit') ?>" data-href="<?= "$controller_name/view" ?>" title="<?= lang(ucfirst($controller_name) . ".new") ?>">
        <span class="glyphicon glyphicon-tags">&nbsp;</span><?= lang(esc(ucfirst($controller_name)) . '.new') ?>
    </button><?php endif ?>
</div>

<div id="toolbar">
    <div class="pull-left form-inline" role="toolbar">
        <?php if (empty($legacy_read_only)): ?><button id="delete" class="btn btn-default btn-sm print_hide">
            <span class="glyphicon glyphicon-trash">&nbsp;</span><?= lang('Common.delete') ?>
        </button><?php endif ?>
        <?= form_input(['name' => 'daterangepicker', 'class' => 'form-control input-sm', 'id' => 'daterangepicker']) ?>
        <?= form_multiselect('filters[]', $filters, $selected_filters ?? [], [
            'id'                        => 'filters',
            'data-none-selected-text'   => lang('Common.none_selected_text'),
            'class'                     => 'selectpicker show-menu-arrow',
            'data-selected-text-format' => 'count > 1',
            'data-style'                => 'btn-default btn-sm',
            'data-width'                => 'fit'
        ]) ?>
    </div>
</div>

<div id="table_holder">
    <table id="table"></table>
</div>

<?= view('partial/footer') ?>
