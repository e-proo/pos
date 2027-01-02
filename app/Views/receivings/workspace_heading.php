<?php
use App\Libraries\PurchaseNavigation;
use App\Models\Employee;
// Titles and descriptions passed into this view are already escaped.
?>
<?php if (empty($supplierId) && !empty($sectionKey) && $sectionKey !== 'register' && env('POS_MODERN_UI', 'on') !== 'off'): ?>
    <?php
    $destinations = PurchaseNavigation::destinations(model(Employee::class), (int) session()->get('person_id'));
    $parent = match ($sectionKey) {
        'quick', 'history' => 'register',
        'payables' => 'supplier_directory',
        'reports' => 'report_directory',
        default => 'items',
    };
    $crumbs = isset($destinations[$parent]) ? [$destinations[$parent]] : [];
    $crumbs[] = $destinations[$sectionKey] ?? ['label' => lang('ReceivingUi.nav_' . $sectionKey)];
    if (!empty($backPath) && $backPath !== 'receivings') {
        $crumbs[] = ['label' => strip_tags(html_entity_decode($heading, ENT_QUOTES | ENT_HTML5, 'UTF-8'))];
    }
    ?>
    <?= view('partial/pos_breadcrumb', ['crumbs' => $crumbs]) ?>
<?php elseif (empty($sectionKey) && ($backPath ?? '') === 'office' && env('POS_MODERN_UI', 'on') !== 'off'): ?>
    <?= view('partial/pos_breadcrumb', ['crumbs' => [
        ['label' => lang('Module.office'), 'href' => site_url('office')],
        ['label' => strip_tags(html_entity_decode($heading, ENT_QUOTES | ENT_HTML5, 'UTF-8'))],
    ]]) ?>
<?php endif ?>
<header class="recv-heading pw-head">
    <div>
        <?php if (!empty($backPath) && $backPath !== 'receivings'): ?>
            <a class="recv-back pw-link print_hide" href="<?= esc(site_url($backPath), 'attr') ?>">
                <span class="recv-arrow" aria-hidden="true">←</span>
                <?= $backLabel ?? esc(lang('ReceivingUi.back')) ?>
            </a>
        <?php endif ?>
        <h1 id="<?= esc($headingId, 'attr') ?>"><?= $heading ?></h1>
        <?php if (!empty($intro)): ?>
            <details class="pw-disclosure recv-help">
                <summary><?= esc(lang('ReceivingUi.guide')) ?></summary>
                <p><?= $intro ?></p>
            </details>
        <?php endif ?>
    </div>
</header>
<?php if (!empty($sectionKey)): ?>
    <?php if (!empty($supplierId) && env('POS_MODERN_UI', 'on') !== 'off'): ?>
        <?= view('suppliers/account_nav', ['supplierId' => $supplierId, 'supplierName' => $supplierName ?? '', 'active' => $sectionKey === 'reports' ? 'statement' : 'payables',
            'documentLabel' => $documentLabel ?? null, 'period' => $period ?? []]) ?>
    <?php else: ?>
        <?= view('receivings/workspace_nav', ['sectionKey' => $sectionKey]) ?>
    <?php endif ?>
<?php endif ?>
