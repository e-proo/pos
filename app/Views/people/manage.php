<?php
/**
 * @var string $controller_name
 * @var string $table_headers
 * @var array $config
 */
?>

<?= view('partial/header') ?>
<?php if ($controller_name === 'employees'): ?>
    <link rel="stylesheet" href="<?= esc(base_url('css/pos-employee-permissions.css'), 'attr') ?>">
    <script src="<?= esc(base_url('js/pos-employee-permissions.js'), 'attr') ?>" defer></script>
<?php endif ?>


<?php
$peopleModern = env('POS_MODERN_UI', 'on') !== 'off';
$customerDirectory = $peopleModern && $controller_name === 'customers';
?>
<?php if ($peopleModern): ?>
    <?= view('partial/pos_workspace_styles') ?>
    <?php if ($controller_name === 'customers'): ?>
        <?php if (empty($show_receivables)): ?>
            <script src="<?= esc(base_url('js/pos-customer-navigation.js'), 'attr') ?>" defer></script>
        <?php endif ?>
        <script src="<?= esc(base_url('js/pos-customer-row-actions.js'), 'attr') ?>" defer></script>
    <?php endif ?>
    <link rel="stylesheet" href="<?= esc(base_url('css/pos-people.css'), 'attr') ?>">
    <section class="pos-workspace pos-people pos-section-page<?= $controller_name === 'customers' ? ' customer-directory' : '' ?>" <?php if ($controller_name === 'customers'): ?>data-customer-list="directory" <?= view('customers/navigation_context') ?><?php endif ?> aria-labelledby="people-heading">
        <?php if ($controller_name !== 'suppliers' && $controller_name !== 'customers'): ?>
            <?= view('partial/management_section_header', ['module' => $controller_name, 'headingId' => 'people-heading']) ?>
        <?php endif ?>
        <?php if ($controller_name === 'suppliers'): ?>
            <script src="<?= esc(base_url('js/pos-directory-navigation.js'), 'attr') ?>" defer></script>
            <div data-pos-directory="suppliers" data-pos-directory-url="<?= esc(site_url('suppliers'), 'attr') ?>" hidden></div>
            <script src="<?= esc(base_url('js/pos-workspace.js'), 'attr') ?>" defer></script>
            <?= view('partial/purchase_section_header', ['sectionKey' => 'supplier_directory', 'headingId' => 'people-heading']) ?>
        <?php endif ?>
        <?php if ($controller_name === 'customers'): ?>
            <?php ob_start(); ?>
            <?php if (!empty($can_open_balances)): ?><a class="pw-btn pw-secondary" href="<?= esc(site_url('opening-balances'), 'attr') ?>"><?= esc(lang('OpeningBalances.add_debt')) ?></a><?php endif ?>
            <?= view('people/new_button', ['controller' => $controller_name, 'primary' => true]) ?>
            <?php $directoryActions = ob_get_clean(); ?>
            <?php if (!empty($show_receivables)): ?>
                <?= view('customers/workspace_nav', ['section' => 'directory', 'headingId' => 'people-heading', 'actionsHtml' => $directoryActions]) ?>
            <?php else: ?>
                <?= view('partial/pos_section_header', ['sectionId' => 'customers', 'sectionTitle' => lang('Module.customers'), 'pageTitle' => str_starts_with(current_language_code(), 'ar') ? 'قائمة العملاء' : 'Customer directory', 'headingId' => 'people-heading', 'actionsHtml' => $directoryActions]) ?>
            <?php endif ?>
        <?php endif ?>
        <?php if ($controller_name === 'customers' && !empty($show_receivables)): ?>
            <?php if (isset($people_debt_summary)): ?>
                <details class="pw-disclosure directory-summary">
                    <summary><?= esc(lang('CustomerExperience.summary')) ?> · <bdi><?= esc(to_currency($people_debt_summary['outstanding'])) ?></bdi></summary>
                    <dl class="people-kpis">
                        <div class="pw-panel"><dt><?= esc(lang('CustomerExperience.debtor_count')) ?></dt><dd><bdi><?= (int) $people_debt_summary['count'] ?></bdi></dd></div>
                        <div class="pw-panel"><dt><?= esc(lang('ReceivableAging.balance')) ?></dt><dd><bdi><?= esc(to_currency($people_debt_summary['outstanding'])) ?></bdi></dd></div>
                        <div class="pw-panel"><dt><?= esc(lang('ReceivableAging.overdue')) ?></dt><dd><bdi><?= esc(to_currency($people_debt_summary['overdue'])) ?></bdi></dd></div>
                    </dl>
                    <div class="people-debt-links pw-actions">
                        <?php foreach (['overdue', 'today', 'undated'] as $debtFilter): ?>
                            <a class="pw-btn pw-secondary" href="<?= esc(site_url('customers/receivables') . '?' . http_build_query(['filter' => $debtFilter]), 'attr') ?>"><?= esc(lang('ReceivableAging.' . $debtFilter)) ?></a>
                        <?php endforeach; ?>
                    </div>
                </details>
            <?php endif; ?>
        <?php endif; ?>
<?php endif; ?>

<script type="text/javascript">
    $(document).ready(function() {
        <?= view('partial/bootstrap_tables_locale') ?>

        <?php if ($peopleModern && $controller_name === 'customers'): ?>
        const directoryState = window.posCustomerNavigation?.getOptions() ?? {};
        let returnRow = new URL(location.href).searchParams.get('row');
        <?php endif ?>
        <?php if ($peopleModern && $controller_name === 'suppliers'): ?>
        const supplierState = window.posDirectoryNavigation?.options() ?? {};
        <?php endif ?>
        table_support.init({
            resource: '<?= esc($controller_name) ?>',
            headers: <?= $table_headers ?>,
            pageSize: <?= $config['lines_per_page'] ?>,
            uniqueId: 'people.person_id',
            <?php if ($peopleModern && $controller_name === 'suppliers'): ?>
            ...supplierState,
            pageSize: supplierState.pageSize ?? <?= (int) $config['lines_per_page'] ?>,
            <?php endif ?>
            <?php if ($peopleModern && $controller_name === 'customers'): ?>
            ...directoryState,
            pageSize: directoryState.pageSize ?? <?= (int) $config['lines_per_page'] ?>,
            cardView: matchMedia('(max-width: 767px)').matches,
            stickyHeader: false,
            onLoadError: function () {
                document.getElementById('directory-error').hidden = false;
            },
            onLoadSuccess: function () {
                document.getElementById('directory-error').hidden = true;
                if (!returnRow || !/^\d+$/.test(returnRow)) return;
                const button = document.querySelector('[popovertarget="customer-row-actions-' + returnRow + '"]');
                returnRow = null;
                if (button) requestAnimationFrame(() => {
                    button.focus({preventScroll: true});
                    button.scrollIntoView({block: 'center'});
                });
            },
            ignoreClickToSelectOn: (target) => Boolean(target.closest('a, button, .people-row-menu')),
            <?php endif ?>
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
        <?php if ($customerDirectory): ?>
        const search = document.querySelector('.customer-directory .fixed-table-toolbar .search input');
        if (search) {
            search.type = 'search';
            search.maxLength = 100;
            search.enterKeyHint = 'search';
            search.placeholder = <?= json_encode(lang('ReceivableAging.search'), JSON_HEX_TAG) ?>;
            search.setAttribute('aria-label', <?= json_encode(lang('CustomerExperience.find_customer'), JSON_HEX_TAG) ?>);
            search.setAttribute('aria-describedby', 'directory-fields');
        }
        $('#directory-error button').on('click', () => peopleTable.bootstrapTable('refresh'));
        <?php endif ?>
        if (peopleMobile.addEventListener) peopleMobile.addEventListener('change', syncPeopleView);
        else if (peopleMobile.addListener) peopleMobile.addListener(syncPeopleView);
        <?php endif; ?>

        <?php if ($controller_name === 'customers'): ?>
        <?php if (!empty($show_receivables)): ?>
        // The back/forward cache can restore rows rendered before a collection.
        window.addEventListener('pageshow', function (event) {
            if (event.persisted) $('#table').bootstrapTable('refresh');
        });
        <?php endif; ?>
        $('#customer-contact-export').on('submit', function () {
            const options = $('#table').bootstrapTable('getOptions');
            this.elements.search.value = document.querySelector('.customer-directory .search input')?.value ?? options?.searchText ?? '';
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
        <?php if ($customerDirectory): ?>
            <details class="pw-disclosure customer-directory-tools">
                <summary class="pw-btn pw-secondary"><?= esc(lang('CustomerExperience.data_tools')) ?></summary>
                <div class="pw-actions">
        <?php endif ?>
        <?php if (!$customerDirectory && !empty($show_receivables)) { ?>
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
            <span class="glyphicon glyphicon-import">&nbsp;</span><?= esc(lang('CustomerExperience.csv_import')) ?>
        </button>
        <?php if ($customerDirectory): ?></div></details><?php endif ?>
    <?php } ?>
    <?php if (!$customerDirectory): ?>
    <?= view('people/new_button', ['controller' => $controller_name]) ?>
    <?php endif ?>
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
    <div id="directory-error" role="alert" hidden>
        <button type="button" class="pw-btn pw-secondary"><?= esc(lang('CustomerExperience.load_error')) ?></button>
    </div>
    <p class="sr-only" id="directory-fields"><?= esc(lang('ReceivableAging.search')) ?> · <?= esc(lang('Common.email')) ?> · <?= esc(lang('Customers.company_name')) ?></p>
<?php endif; ?>
<div id="table_holder">
    <table id="table"></table>
</div>

<?php if ($peopleModern): ?>
    </div>
    </section>
<?php endif; ?>

<?= view('partial/footer') ?>
