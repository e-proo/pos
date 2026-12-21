<nav class="recv-section-nav recv-fx-nav print_hide" aria-label="<?= esc(lang('FxRetail.title'), 'attr') ?>">
    <ul class="recv-subnav">
        <?php foreach (['proposals', 'attention', 'sources', 'history'] as $section): ?>
            <li><a href="<?= esc(site_url('fx-retail') . ($section === 'proposals' ? '' : '?tab=' . $section), 'attr') ?>"
                data-fx-tab="<?= $section ?>"<?= $section === $tab ? ' aria-current="page"' : '' ?>>
                <?= esc(lang('FxRetail.tab_' . $section)) ?>
            </a></li>
        <?php endforeach ?>
    </ul>
</nav>
