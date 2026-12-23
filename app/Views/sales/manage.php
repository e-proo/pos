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

<script type="text/javascript">
    $(document).ready(function() {
        // When any filter is clicked and the dropdown window is closed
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

        table_support.query_params = function() {
            return {
                "start_date": start_date,
                "end_date": end_date,
                "filters": $("#filters").val()
            }
        };

        table_support.init({
            resource: '<?= esc($controller_name) ?>',
            headers: <?= $table_headers ?>,
            pageSize: <?= $config['lines_per_page'] ?>,
            uniqueId: 'sale_id',
            onLoadSuccess: function(response) {
                $("#payment_summary").html(response.payment_summary);
                const totals = response.page_summary;
                $("#daily-sales-page-summary").prop("hidden", !totals);
                $("#daily-sales-total").text(totals?.amount_due ?? "");
                $("#daily-sales-paid").text(totals?.paid_amount ?? "");
                $("#daily-sales-remaining").text(totals?.remaining_amount ?? "");
            },
            queryParams: function() {
                return $.extend(arguments[0], table_support.query_params());
            },
            columns: {
                'invoice': {
                    align: 'center'
                }
            }
        });
     });
</script>

<?= view('partial/table_filter_persistence') ?>


<div id="title_bar" class="print_hide btn-toolbar">
    <?= view('partial/financial_print_dialog', [
        'printMode'=>'grid','pdfDataUrl'=>site_url('sales/search') . '?format=pdf-data',
        'allowedColumns'=>array_merge(array_keys(\App\Libraries\FinancialPrint::headers(salesHeaders())), !empty($config['invoice_enable']) ? ['invoice_number'] : []),
        'filename'=>'sales-report.pdf',
    ], ['saveData'=>false]) ?>
    <?= anchor("sales", '<span class="glyphicon glyphicon-shopping-cart">&nbsp;</span>' . lang('Sales.register'), ['class' => 'btn btn-info btn-sm pull-right', 'id' => 'show_sales_button']) ?>
</div>

<div id="toolbar">
    <div class="pull-left form-inline" role="toolbar">
        <button id="delete" class="btn btn-default btn-sm print_hide">
            <span class="glyphicon glyphicon-trash">&nbsp;</span><?= lang('Common.delete') ?>
        </button>

        <?= form_input(['name' => 'daterangepicker', 'class' => 'form-control input-sm', 'id' => 'daterangepicker']) ?>
        <?= form_multiselect('filters[]', $filters, $selected_filters, [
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

<div id="daily-sales-page-summary" class="well well-sm" hidden>
    <strong><?= esc(lang('DailySales.page_total')) ?></strong>
    <dl class="dl-horizontal">
        <dt><?= esc(lang('DailySales.sale_total')) ?></dt><dd id="daily-sales-total"></dd>
        <dt><?= esc(lang('DailySales.paid')) ?></dt><dd id="daily-sales-paid"></dd>
        <dt><?= esc(lang('DailySales.remaining')) ?></dt><dd id="daily-sales-remaining"></dd>
    </dl>
    <p><?= esc(lang('DailySales.balance_note')) ?></p>
</div>
<div id="payment_summary"></div>

<?= view('partial/footer') ?>
