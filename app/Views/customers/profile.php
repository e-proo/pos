<?= view('partial/header') ?>
<?= view('partial/pos_workspace_styles') ?>
<link rel="stylesheet" href="<?= esc(base_url('css/pos-people.css'), 'attr') ?>">
<?php
$id = (int) $customer->person_id;
$name = trim(html_entity_decode($customer->first_name . ' ' . $customer->last_name, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
$inactive = (int) $customer->deleted === 1;
?>
<section class="pos-workspace pos-people people-profile" aria-labelledby="profile-heading">
    <header class="pw-head">
        <div>
            <a class="pw-link" data-customer-origin <?= view('customers/navigation_context') ?> href="<?= esc(site_url('customers'), 'attr') ?>"><?= esc(lang('Module.customers')) ?></a>
            <p class="people-profile-kicker"><?= esc(lang('CustomerProfile.title')) ?> · #<?= $id ?></p>
            <h1 id="profile-heading"><bdi><?= esc($name !== '' ? $name : '#' . $id) ?></bdi></h1>
            <?php if ($inactive): ?><span class="label label-default"><?= esc(lang('ReceivableAging.inactive')) ?></span><?php endif ?>
        </div>
        <?php if (!$inactive): ?>
            <button type="button" class="pw-btn btn btn-default modal-dlg" data-href="<?= esc('customers/view/' . $id, 'attr') ?>" data-btn-submit="<?= esc(lang('Common.submit'), 'attr') ?>"><?= esc(lang('Customers.update')) ?></button>
        <?php endif ?>
    </header>
    <?= view('customers/workspace_nav', ['section' => 'profile', 'customerId' => $id, 'canRead' => $canRead]) ?>
    <?php if ($canRead): ?>
        <dl class="people-kpis">
            <div class="pw-panel"><dt><?= esc(lang('Receivables.remaining')) ?></dt><dd><bdi><?= esc(to_currency($summary['outstanding'])) ?></bdi></dd></div>
            <div class="pw-panel"><dt><?= esc(lang('CustomerProfile.open_entries')) ?></dt><dd><?= (int) $summary['open_count'] ?></dd></div>
            <div class="pw-panel"><dt><?= esc(lang('ReceivableAging.overdue')) ?></dt><dd><bdi><?= esc(to_currency($summary['overdue'])) ?></bdi></dd></div>
        </dl>
    <?php endif ?>
    <div class="people-profile-grid">
        <section class="pw-panel" id="profile-details" aria-labelledby="profile-details-heading">
            <h2 id="profile-details-heading"><?= esc(lang('Customers.basic_information')) ?></h2>
            <dl class="people-profile-details">
                <?php foreach (['Customers.account_number' => 'account_number', 'Customers.company_name' => 'company_name', 'Common.phone_number' => 'phone_number', 'Common.email' => 'email'] as $label => $field): ?>
                    <div><dt><?= esc(lang($label)) ?></dt><dd><bdi><?= esc((string) ($customer->$field ?: '—')) ?></bdi></dd></div>
                <?php endforeach ?>
            </dl>
        </section>
        <?php if ($canRead): ?>
            <section class="pw-panel" aria-labelledby="profile-services">
                <h2 id="profile-services"><?= esc(lang('CustomerProfile.services')) ?></h2>
                <div class="people-service-grid">
                    <a class="people-service" href="<?= esc(site_url('customers/statement/' . $id), 'attr') ?>"><strong><?= esc(lang('CustomerExperience.outstanding')) ?></strong><span><?= esc(lang('CustomerProfile.debt_hint')) ?></span></a>
                    <a class="people-service" href="<?= esc(site_url('customers/statementPrint/' . $id), 'attr') ?>"><strong><?= esc(lang('ReceivableStatement.period_statement')) ?></strong><span><?= esc(lang('CustomerProfile.period_hint')) ?></span></a>
                    <?php if ($canCollect && $summary['open_count'] > 0): ?>
                        <a class="people-service" href="<?= esc(site_url('customers/statement/' . $id) . '?collect=1#choose-balance', 'attr') ?>"><strong><?= esc(lang('CustomerExperience.collect_now')) ?></strong><span><?= esc(lang('CustomerProfile.collect_hint')) ?></span></a>
                    <?php endif ?>
                    <a class="people-service" href="<?= esc(site_url('customers/collectionFollowup/' . $id), 'attr') ?>"><strong><?= esc(lang('CollectionFollowup.title')) ?></strong><span><?= esc(lang('CustomerProfile.followup_hint')) ?></span></a>
                </div>
            </section>
        <?php endif ?>
    </div>
</section>
<?= view('partial/footer') ?>
