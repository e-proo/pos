<?php if (env('POS_MODERN_UI', 'on') !== 'off'): ?>
    <script src="<?= esc(base_url('js/pos-customer-navigation.js'), 'attr') ?>" defer></script>
<?php endif ?>
<?php if (env('POS_MODERN_UI', 'on') !== 'off'): ?>
    <?= view('partial/pos_breadcrumb', ['crumbs' => [
        ['label' => lang('Module.customers'), 'href' => site_url('customers')],
        ['label' => !empty($customerName) ? $customerName : lang('CustomerProfile.title') . ' #' . (int) $customerId, 'href' => site_url('customers/profile/' . (int) $customerId)],
        ['label' => lang('CustomerExperience.outstanding'), 'href' => site_url('customers/statement/' . (int) $customerId)],
        ['label' => $operationLabel ?? lang('Collections.title')],
    ]]) ?>
<?php endif ?>
<div class="customer-flow-back hidden-print">
    <a class="btn btn-default" href="<?= esc(site_url('customers/statement/' . (int) $customerId), 'attr') ?>"><?= esc(lang('CustomerExperience.back_to_account')) ?></a>
    <a class="btn btn-link" data-customer-origin="<?= (int) $customerId ?>" <?= view('customers/navigation_context') ?> href="<?= esc(site_url('customers'), 'attr') ?>"><?= esc(lang('CustomerExperience.back_to_list')) ?></a>
</div>
