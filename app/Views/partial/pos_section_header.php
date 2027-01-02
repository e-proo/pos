<?php
/**
 * All workspace families use this exact title + navigation order.
 * Titles and descriptions are plain text; action HTML is an explicitly rendered local partial.
 */
$sectionTitle = (string) $sectionTitle;
$pageTitle    = (string) ($pageTitle ?? $sectionTitle);
$activeKey    = (string) ($activeKey ?? '');
$nav          = $links ?? [];
?>
<section class="pos-section-header print_hide" data-pos-section="<?= esc($sectionId, 'attr') ?>" data-pos-subsection="<?= esc($activeKey, 'attr') ?>">
    <header class="pos-section-titlebar pw-head">
        <div class="pos-section-identity">
            <h1 id="<?= esc($headingId, 'attr') ?>"><?= esc($sectionTitle) ?></h1>
            <p class="pos-section-current"><?= esc($pageTitle) ?></p>
            <?php if (!empty($description)): ?><p class="pos-section-description"><?= esc($description) ?></p><?php endif ?>
        </div>
    </header>
    <?php if ($nav !== []): ?>
        <?= view('partial/pos_workspace_nav', [
            'active'           => $activeKey, 'links' => $nav, 'listId' => $listId ?? 'pos-section-destinations',
            'navClass'         => 'pos-workspace pos-section-nav' . (!empty($navClass) ? ' ' . $navClass : ''),
            'navLabel'         => $sectionTitle, 'switchLabel' => lang('ReceivingUi.sections'),
            'sectionAttribute' => $sectionAttribute ?? 'data-pos-destination',
            'currentType'      => 'page',
        ]) ?>
    <?php endif ?>
        <?php if (!empty($help) || !empty($actionsHtml)): ?>
            <div class="pos-section-actions">
                <?= $actionsHtml ?? '' ?>
                <?php if (!empty($help)): ?>
                    <details class="pos-section-help pw-disclosure">
                        <summary><?= esc(lang('ReceivingUi.guide')) ?></summary>
                        <p><?= esc($help) ?></p>
                    </details>
                <?php endif ?>
            </div>
        <?php endif ?>
    <?php if (!empty($crumbs)): ?><?= view('partial/pos_breadcrumb', ['crumbs' => $crumbs]) ?><?php endif ?>
</section>
