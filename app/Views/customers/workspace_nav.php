<?php
$directory = ['href' => site_url('customers'), 'label' => lang('Module.customers')];
$id = (int) ($customerId ?? 0);
$canRead = $canRead ?? true;
if ($id) {
    $directory['customerOrigin'] = $id;
    $directory['label'] = lang('CustomerExperience.back_to_list');
    $links = [
        'directory' => $directory,
        'profile' => ['href' => site_url('customers/profile/' . $id), 'label' => lang('CustomerProfile.title')],
    ];
    if ($canRead) {
        $links['statement'] = ['href' => site_url('customers/statement/' . $id), 'label' => lang('CustomerExperience.outstanding')];
        $links['account_statement'] = ['href' => site_url('customers/statementPrint/' . $id), 'label' => lang('Receivables.statement')];
        $activityLinks = [];
        foreach (['sales', 'collections', 'returns', 'aging'] as $kind) {
            $query = array_filter(['kind' => $kind, 'from' => $from ?? '', 'to' => $to ?? ''], static fn ($value) => $value !== '');
            $activityLinks[$kind] = ['href' => site_url('customers/activity/' . $id) . '?' . http_build_query($query), 'label' => lang('CustomerActivity.' . $kind)];
        }
        $links['activity'] = ['href' => $activityLinks['sales']['href'], 'label' => lang('CustomerExperience.activity')];
        $links['followup'] = ['href' => site_url('customers/collectionFollowup/' . $id), 'label' => lang('CollectionFollowup.title')];
    }
} else {
    $links = [
        'directory' => ['href' => $directory['href'], 'label' => $directory['label']],
        'receivables' => ['href' => site_url('customers/receivables'), 'label' => lang('ReceivableAging.title')],
        'queue' => ['href' => site_url('customers/collectionQueue'), 'label' => lang('CollectionFollowup.queue')],
    ];
}
$label = lang('CustomerCollectionWorkspace.sections');
if ($label === 'CustomerCollectionWorkspace.sections') {
    $label = lang('CustomerCollectionWorkspace.sections', [], 'en');
}
$inActivity = isset($activityLinks[$section]);
?>
<script src="<?= esc(base_url('js/pos-customer-navigation.js'), 'attr') ?>" defer></script>
<script src="<?= esc(base_url('js/pos-workspace.js'), 'attr') ?>" defer></script>
<?= view('partial/pos_workspace_nav', [
    'active' => $inActivity ? 'activity' : $section,
    'links' => $links,
    'listId' => 'customer-destinations',
    'navClass' => 'pos-workspace customer-section-nav',
    'navLabel' => $id ? lang('CustomerProfile.title') : lang('Module.customers'),
    'switchLabel' => $label,
]) ?>
<?php if ($inActivity): ?>
    <?= view('partial/pos_workspace_nav', [
        'active' => $section,
        'links' => $activityLinks,
        'listId' => 'customer-activity-destinations',
        'navClass' => 'pos-workspace customer-section-nav customer-activity-nav',
        'navLabel' => lang('CustomerExperience.activity'),
        'switchLabel' => lang('CustomerExperience.activity'),
    ]) ?>
<?php endif ?>
