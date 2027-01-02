<?php
$directory = ['href' => site_url('customers'), 'label' => lang('Module.customers')];
$id        = (int) ($customerId ?? 0);
$canRead ??= true;
$modern = env('POS_MODERN_UI', 'on') !== 'off';
if ($id) {
    $directory['customerOrigin'] = $id;
    $directory['label']          = lang('CustomerExperience.back_to_list');
    $links                       = [
        'directory' => $directory,
        'profile'   => ['href' => site_url('customers/profile/' . $id), 'label' => lang('CustomerProfile.title')],
    ];
    if ($canRead) {
        $links['statement'] = ['href' => site_url('customers/statement/' . $id), 'label' => lang('CustomerExperience.outstanding')];
        $accountBase        = site_url('customers/statementPrint/' . $id);
        $period             = $periodOptions ?? [];
        if ($modern) {
            $links['purchases']         = ['href' => $accountBase . '?' . http_build_query($period + ['tab' => 'purchases', 'items' => 1, 'layout' => 'table']), 'label' => lang('CustomerAccountWorkspace.purchases'), 'accountTab' => 'purchases'];
            $links['collections']       = ['href' => $accountBase . '?' . http_build_query($period + ['tab' => 'collections']), 'label' => lang('CustomerAccountWorkspace.collections'), 'accountTab' => 'collections'];
            $links['account_statement'] = ['href' => $accountBase . '?' . http_build_query($period + ['tab' => 'summary', 'items' => 0]), 'label' => lang('Receivables.statement'), 'accountTab' => 'summary'];
        } else {
            $links['account_statement'] = ['href' => $accountBase, 'label' => lang('Receivables.statement')];
        }
        $links['followup'] = ['href' => site_url('customers/collectionFollowup/' . $id), 'label' => lang('CollectionFollowup.title')];
    }
} else {
    $links = [
        'directory'   => ['href' => $directory['href'], 'label' => $directory['label']],
        'receivables' => ['href' => site_url('customers/receivables'), 'label' => lang('ReceivableAging.title')],
        'queue'       => ['href' => site_url('customers/collectionQueue'), 'label' => lang('CollectionFollowup.queue')],
    ];
}
$label = lang('CustomerCollectionWorkspace.sections');
if ($label === 'CustomerCollectionWorkspace.sections') {
    $label = lang('CustomerCollectionWorkspace.sections', [], 'en');
}
$active = match ($section) {
    'sales', 'returns', 'purchases' => $modern ? 'purchases' : 'account_statement',
    'collections'                   => $modern ? 'collections' : 'account_statement',
    'aging', 'summary'              => 'account_statement',
    default                         => $section,
};
$crumbs = [['label' => lang('Module.customers'), 'href' => site_url('customers')]];
if ($id) {
    $name        = trim((string) ($customerName ?? ''));
    $entityLabel = $name !== '' ? $name : lang('CustomerProfile.title') . ' #' . $id;
    $crumbs[]    = ['label' => $entityLabel, 'href' => site_url('customers/profile/' . $id)];
    if ($active !== 'profile') {
        $crumbs[] = ['label' => $links[$active]['label'] ?? lang('CustomerProfile.title')];
    }
} elseif ($active !== 'directory') {
    $crumbs[] = ['label' => $links[$active]['label']];
}
if (!empty($operationLabel)) {
    $crumbs[] = ['label' => $operationLabel];
}

?>
<script src="<?= esc(base_url('js/pos-customer-navigation.js'), 'attr') ?>" defer></script>
<script src="<?= esc(base_url('js/pos-workspace.js'), 'attr') ?>" defer></script>
<?php if ($modern): ?>
    <?php
    $pageLabel = $links[$active]['label'] ?? lang('CustomerProfile.title');
    if (!$id) {
        $links['directory']['label'] = str_starts_with(current_language_code(), 'ar') ? 'قائمة العملاء' : 'Customer directory';
        if ($active === 'directory') {
            $pageLabel = $links['directory']['label'];
        }
    }
    if ($id) {
        $pageLabel = $entityLabel . ' · ' . ($operationLabel ?? $pageLabel);
    } elseif (!empty($operationLabel)) {
        $pageLabel = $operationLabel;
    }
?>
    <?= view('partial/pos_section_header', [
        'sectionId'   => 'customers', 'sectionTitle' => lang('Module.customers'), 'pageTitle' => $pageLabel,
        'headingId'   => $headingId ?? 'customers-section-heading', 'activeKey' => $active, 'links' => $links,
        'listId'      => 'customer-destinations', 'navClass' => 'customer-section-nav', 'crumbs' => $id ? $crumbs : [],
        'actionsHtml' => $actionsHtml ?? '', 'help' => $help ?? '',
    ]) ?>
<?php else: ?>
    <?= view('partial/pos_workspace_nav', [
        'active'      => $active, 'links' => $links, 'listId' => 'customer-destinations',
        'navClass'    => 'pos-workspace customer-section-nav', 'navLabel' => $id ? lang('CustomerProfile.title') : lang('Module.customers'),
        'switchLabel' => $label,
    ]) ?>
<?php endif ?>
