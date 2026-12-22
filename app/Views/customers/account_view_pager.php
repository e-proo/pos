<?php
use App\Libraries\CustomerStatementFlat;
$size=CustomerStatementFlat::PAGE_SIZE;
$total=max(1,(int) ceil($count/$size));
$link=static fn ($page)=>esc($url . '?' . http_build_query($options + [$pageKey=>$page]), 'attr');
?>
<?php if ($total>1): ?>
<nav class="statement-flat-pages print_hide" aria-label="<?= esc(lang('CustomerActivity.history'),'attr') ?>">
    <span><?= esc(lang('CustomerActivity.page')) ?> <bdi><?= $currentPage ?> / <?= $total ?></bdi></span>
    <div class="pw-actions">
        <?php if ($currentPage>1): ?><a class="pw-btn pw-secondary" href="<?= $link($currentPage-1) ?>"><?= esc(lang('CustomerActivity.previous')) ?></a><?php endif ?>
        <?php if ($currentPage<$total): ?><a class="pw-btn pw-secondary" href="<?= $link($currentPage+1) ?>"><?= esc(lang('CustomerActivity.next')) ?></a><?php endif ?>
    </div>
</nav>
<?php endif ?>
