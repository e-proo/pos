<?= view('partial/header') ?>
<?= view('partial/pos_workspace_styles') ?>
<link rel="stylesheet" href="<?= esc(base_url('css/pos-people.css'), 'attr') ?>">
<?php
$id = (int) $supplier->person_id;
$name = html_entity_decode((string) $supplier->company_name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
$inactive = (int) $supplier->deleted === 1;
$arabic = str_starts_with(current_language_code(), 'ar');
$profile = $arabic ? 'ملف المورد' : 'Supplier profile';
$links = ['profile' => ['href' => site_url('suppliers/profile/' . $id), 'label' => $profile]];
if (isset($purchaseLinks['payables'])) {
    $links['payables'] = ['href' => site_url('supplier-payables') . '?' . http_build_query(['supplier' => $id]), 'label' => lang('ReceivingUi.nav_payables')];
}
if (isset($purchaseLinks['reports'])) {
    $links['statement'] = ['href' => site_url('purchase-supplier-reports') . '?' . http_build_query(['supplier_id' => $id]), 'label' => $arabic ? 'كشف حساب المورد' : 'Supplier statement'];
}
?>
<main class="pos-workspace pos-people people-profile supplier-profile" aria-labelledby="supplier-profile-heading">
    <?= view('partial/pos_breadcrumb', ['crumbs' => [
        ['label' => lang('Module.suppliers'), 'href' => site_url('suppliers')],
        ['label' => $name !== '' ? $name : '#' . $id],
    ]]) ?>
    <script src="<?= esc(base_url('js/pos-directory-navigation.js'), 'attr') ?>" defer></script>
    <header class="pw-head">
        <div><a class="pw-link print_hide supplier-return" data-pos-directory-return="suppliers" data-pos-directory-record="<?= $id ?>" href="<?= esc(site_url('suppliers'), 'attr') ?>"><?= esc(lang('CustomerExperience.back_to_list')) ?></a><p class="people-profile-kicker"><?= esc($profile) ?> · #<?= $id ?></p><h1 id="supplier-profile-heading"><bdi><?= esc($name !== '' ? $name : '#' . $id) ?></bdi></h1></div>
        <?php if (!$inactive): ?>
            <button type="button" class="pw-btn pw-secondary modal-dlg" data-href="<?= esc('suppliers/view/' . $id, 'attr') ?>" data-btn-submit="<?= esc(lang('Common.submit'), 'attr') ?>"><?= esc(lang('Suppliers.update')) ?></button>
        <?php endif ?>
    </header>
    <script src="<?= esc(base_url('js/pos-workspace.js'), 'attr') ?>" defer></script>
    <?= view('suppliers/account_nav', ['supplierId' => $id, 'supplierName' => $name, 'active' => 'profile', 'hideContext' => true]) ?>
    <?php if ($balances !== null && $balances !== []): ?>
        <dl class="people-kpis">
            <?php foreach ($balances as $balance): ?>
                <div class="pw-panel"><dt><?= esc($arabic ? 'رصيد المورد المستحق' : 'Supplier balance due') ?> · <bdi><?= esc($balance['currency']) ?></bdi></dt>
                    <dd><bdi><?= esc($balance['closing'] . ' ' . $balance['currency']) ?></bdi></dd></div>
            <?php endforeach ?>
        </dl>
    <?php elseif ($balances === []): ?>
        <p class="supplier-balance-empty"><?= esc($arabic ? 'لا توجد ذمم مسجلة لهذا المورد.' : 'No recorded supplier payables.') ?></p>
    <?php elseif ($balanceLimited): ?>
        <p class="alert alert-warning"><?= esc(lang('PurchaseSupplierReports.limit')) ?></p>
    <?php endif ?>
    <div class="people-profile-grid">
        <section class="pw-panel">
            <h2><?= esc($arabic ? 'معلومات المورد' : 'Supplier information') ?></h2>
            <dl class="people-profile-details">
                <?php foreach (['Suppliers.account_number' => 'account_number', 'Suppliers.agency_name' => 'agency_name', 'Common.phone_number' => 'phone_number', 'Common.email' => 'email'] as $label => $field): ?>
                    <div><dt><?= esc(lang($label)) ?></dt><dd><bdi><?= esc((string) ($supplier->$field ?: '—')) ?></bdi></dd></div>
                <?php endforeach ?>
            </dl>
        </section>
        <?php if (count($links) > 1): ?>
        <section class="pw-panel">
            <h2><?= esc(lang('ReceivingUi.suppliers')) ?></h2>
            <div class="people-service-grid">
                <?php foreach (array_slice($links, 1, null, true) as $link): ?>
                    <a class="people-service" href="<?= esc($link['href'], 'attr') ?>"><strong><?= esc($link['label']) ?></strong><span><?= esc($link['label'] === lang('ReceivingUi.nav_payables') ? ($arabic ? 'راجع الفواتير وسجّل السداد.' : 'Review invoices and record payments.') : ($arabic ? 'اطّلع على رصيد المورد وحركات حسابه.' : 'Review balances and transactions.')) ?></span></a>
                <?php endforeach ?>
            </div>
        </section>
        <?php endif ?>
    </div>
</main>
<?= view('partial/footer') ?>
