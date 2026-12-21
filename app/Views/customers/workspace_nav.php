<?php
$directory = ['href' => site_url('customers'), 'label' => lang('Module.customers')];
$id = (int) ($customerId ?? 0);
$canRead = $canRead ?? true;
if ($id) {
    $links = [
        'directory' => $directory,
        'profile' => ['href' => site_url('customers/profile/' . $id), 'label' => lang('CustomerProfile.title')],
    ];
    if ($canRead) {
        foreach (['sales', 'collections', 'returns', 'aging'] as $kind) {
            $query = array_filter(['kind' => $kind, 'from' => $from ?? '', 'to' => $to ?? ''], static fn ($value) => $value !== '');
            $links[$kind] = ['href' => site_url('customers/activity/' . $id) . '?' . http_build_query($query), 'label' => lang('CustomerActivity.' . $kind)];
        }
        $links['statement'] = ['href' => site_url('customers/statement/' . $id), 'label' => lang('Receivables.statement')];
        $links['followup'] = ['href' => site_url('customers/collectionFollowup/' . $id), 'label' => lang('CollectionFollowup.title')];
    }
} else {
    $links = [
        'directory' => $directory,
        'receivables' => ['href' => site_url('customers/receivables'), 'label' => lang('ReceivableAging.title')],
        'queue' => ['href' => site_url('customers/collectionQueue'), 'label' => lang('CollectionFollowup.queue')],
    ];
}
$label = lang('CustomerCollectionWorkspace.sections');
if ($label === 'CustomerCollectionWorkspace.sections') {
    $label = lang('CustomerCollectionWorkspace.sections', [], 'en');
}
?>
<script src="<?= esc(base_url('js/pos-workspace.js'), 'attr') ?>" defer></script>
<?= view('partial/pos_workspace_nav', [
    'active' => $section,
    'links' => $links,
    'listId' => 'customer-destinations',
    'navClass' => 'pos-workspace customer-section-nav',
    'navLabel' => $id ? lang('CustomerProfile.title') : lang('Module.customers'),
    'switchLabel' => $label,
]) ?>
