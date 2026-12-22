<div class="account-balance-ribbon">
    <div><span><?= esc(lang('CustomerAccountWorkspace.period_balance')) ?><?php if ($currencyCode): ?> <bdi>(<?= esc($currencyCode) ?>)</bdi><?php endif ?></span>
        <strong id="closing-balance"><bdi><?= $flatMoney($period['closing']) ?></bdi></strong>
    </div>
    <a class="pw-btn pw-secondary" href="<?= esc($statementUrl . '?' . http_build_query($periodOptions + ['tab'=>'collections']), 'attr') ?>"><?= esc(lang('CustomerAccountWorkspace.collections')) ?></a>
</div>
