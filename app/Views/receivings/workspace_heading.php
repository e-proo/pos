<?php // Titles and descriptions passed into this view are already escaped. ?>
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
    <?= view('receivings/workspace_nav', ['sectionKey' => $sectionKey]) ?>
<?php endif ?>
