<?php
/**
 * @var string $controller_name
 * @var string $table_headers
 * @var array $config
 */
?>

<?= view('partial/header') ?>

<?php $peopleModern = env('POS_MODERN_UI', 'on') !== 'off'; ?>
<?php if ($peopleModern): ?>
    <?= view('partial/pos_workspace_styles') ?>
    <link rel="stylesheet" href="<?= esc(base_url('css/pos-people.css'), 'attr') ?>">
    <section class="pos-workspace pos-people" aria-labelledby="people-heading">
        <header class="pw-head people-heading">
            <h1 id="people-heading"><?= esc(lang('Module.' . $controller_name)) ?></h1>
        </header>
        <?php if ($controller_name === 'customers' && !empty($show_receivables)): ?>
            <nav class="pw-tabs" aria-label="<?= esc(lang('Module.customers'), 'attr') ?>">
                <a aria-current="page" href="<?= esc(site_url('customers'), 'attr') ?>"><?= esc(lang('Module.customers')) ?></a>
                <a href="<?= esc(site_url('customers/receivables'), 'attr') ?>"><?= esc(lang('ReceivableAging.title')) ?></a>
                <a href="<?= esc(site_url('customers/collectionQueue'), 'attr') ?>"><?= esc(lang('CollectionFollowup.queue')) ?></a>
            </nav>
            <?php if (isset($people_debt_summary)): ?>
                <dl class="people-kpis">
                    <div class="pw-panel"><dt><?= esc(lang('ReceivableAging.matching', ['count' => $people_debt_summary['count']])) ?></dt><dd><bdi><?= (int) $people_debt_summary['count'] ?></bdi></dd></div>
                    <div class="pw-panel"><dt><?= esc(lang('ReceivableAging.balance')) ?></dt><dd><bdi><?= esc(to_currency($people_debt_summary['outstanding'])) ?></bdi></dd></div>
                    <div class="pw-panel"><dt><?= esc(lang('ReceivableAging.overdue')) ?></dt><dd><bdi><?= esc(to_currency($people_debt_summary['overdue'])) ?></bdi></dd></div>
                </dl>
                <div class="people-debt-links pw-actions">
                    <?php foreach (['overdue', 'today', 'undated'] as $debtFilter): ?>
                        <a class="pw-btn pw-secondary" href="<?= esc(site_url('customers/receivables') . '?' . http_build_query(['filter' => $debtFilter]), 'attr') ?>"><?= esc(lang('ReceivableAging.' . $debtFilter)) ?></a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
<?php endif; ?>

<script type="text/javascript">
    $(document).ready(function() {
        <?= view('partial/bootstrap_tables_locale') ?>

        table_support.init({
            resource: '<?= esc($controller_name) ?>',
            headers: <?= $table_headers ?>,
            pageSize: <?= $config['lines_per_page'] ?>,
            uniqueId: 'people.person_id',
            enableActions: function() {
                const email_disabled = $("td input:checkbox:checked").parents("tr").find("td a[href^='mailto:']").length == 0;
                $("#email").prop('disabled', email_disabled);
            }
        });

        <?php if ($peopleModern): ?>
        const peopleTable = $('#table');
        const peopleMobile = window.matchMedia('(max-width: 767px)');
        function syncPeopleView() {
            const options = peopleTable.bootstrapTable('getOptions');
            if (options && typeof options.cardView === 'boolean' && options.cardView !== peopleMobile.matches) {
                peopleTable.bootstrapTable('toggleView');
            }
        }
        syncPeopleView();
        if (peopleMobile.addEventListener) peopleMobile.addEventListener('change', syncPeopleView);
        else if (peopleMobile.addListener) peopleMobile.addListener(syncPeopleView);
        <?php endif; ?>

        <?php if ($controller_name === 'customers'): ?>
        $('#customer-contact-export').on('submit', function () {
            const options = $('#table').bootstrapTable('getOptions');
            this.elements.search.value = options?.searchText ?? '';
        });
        <?php endif ?>

        $("#email").click(function(event) {
            const recipients = $.map($("tr.selected a[href^='mailto:']"), function(element) {
                return $(element).attr('href').replace(/^mailto:/, '');
            });
            location.href = "mailto:" + recipients.join(",");
        });
    });
</script>

<div id="title_bar" class="btn-toolbar<?= $peopleModern ? ' people-actions' : '' ?>">
    <?php if ($controller_name === 'customers') { ?>
        <?php if (!empty($show_receivables)) { ?>
            <a class="btn btn-default btn-sm" href="<?= esc(site_url('customers/receivables'), 'attr') ?>">
                <?= esc(lang('ReceivableAging.title')) ?>
            </a>
        <?php } ?>
        <?php
        $showCsvExport = \App\Libraries\TableExportPolicy::showsExtraFormats();
        $showXlsxExport = class_exists(ZipArchive::class);
        ?>
        <?php if ($showXlsxExport || $showCsvExport): ?>
            <form id="customer-contact-export" method="get" action="<?= esc(site_url('customers/contactExport'), 'attr') ?>" class="pull-right">
                <input type="hidden" name="search" value="">
                <?php if ($showXlsxExport && $showCsvExport): ?>
                    <label for="customer-contact-format" class="sr-only"><?= esc(\App\Libraries\CustomerStatementExport::label('contact_exports')) ?></label>
                    <select name="format" id="customer-contact-format">
                        <option value="xlsx">Excel (XLSX)</option>
                        <option value="csv">CSV</option>
                    </select>
                <?php else: ?>
                    <input type="hidden" name="format" value="<?= $showXlsxExport ? 'xlsx' : 'csv' ?>">
                <?php endif ?>
                <button type="submit" class="btn btn-default btn-sm"><?= esc(\App\Libraries\CustomerStatementExport::label('contact_exports')) ?></button>
            </form>
        <?php endif ?>
        <button class="btn btn-info btn-sm pull-right modal-dlg" data-btn-submit="<?= lang('Common.submit') ?>" data-href="<?= "$controller_name/csvImport" ?>" title="<?= lang(ucfirst($controller_name) . '.import_items_csv') ?>">
            <span class="glyphicon glyphicon-import">&nbsp;</span><?= lang('Common.import_csv') ?>
        </button>
    <?php } ?>
    <button class="btn btn-info btn-sm pull-right modal-dlg" data-btn-submit="<?= lang('Common.submit') ?>" data-href="<?= "$controller_name/view" ?>" title="<?= lang(ucfirst($controller_name) . '.new') ?>">
        <span class="glyphicon glyphicon-user">&nbsp;</span><?= lang(ucfirst($controller_name) . '.new') ?>
    </button>
</div>

<?php if ($peopleModern): ?><div class="pw-panel people-list"><?php endif; ?>
<div id="toolbar">
    <div class="pull-left btn-toolbar">
        <button id="delete" class="btn btn-default btn-sm">
            <span class="glyphicon glyphicon-trash">&nbsp;</span><?= lang('Common.delete') ?>
        </button>
        <button id="email" class="btn btn-default btn-sm">
            <span class="glyphicon glyphicon-envelope">&nbsp;</span><?= lang('Common.email') ?>
        </button>
    </div>
</div>

<?php if ($peopleModern && $controller_name === 'customers'): ?>
    <p class="people-search-hint"><?= esc(lang('ReceivableAging.search')) ?> · <?= esc(lang('Common.email')) ?> · <?= esc(lang('Customers.company_name')) ?></p>
<?php endif; ?>
<div id="table_holder">
    <table id="table"></table>
</div>

<?php if ($peopleModern): ?>
    </div>
    </section>
<?php endif; ?>

<?= view('partial/footer') ?>
