<?php
use App\Libraries\CustomerStatementExport;
$l = static fn ($key) => esc(lang('CustomerAccountWorkspace.' . $key));
$label = static fn ($key) => esc(CustomerStatementExport::label($key));
$shortcutUrl = static fn (array $period) => esc($statementUrl . '?' . http_build_query($period + $viewOptions), 'attr');
$selectedFrom = $all ? date('Y-m-01') : ($from ?: date('Y-m-01'));
$selectedTo = $to ?: $today;
?>
<section class="controls pw-panel account-workspace-period print_hide" aria-label="<?= $l('date_period') ?>">
    <div class="account-period-head">
        <div><strong><?= $l('date_period') ?></strong>
            <?php if ($all): ?><span><?= $l('all_period') ?></span><?php else: ?><bdi class="account-period-value"><?= esc($selectedFrom === $selectedTo ? $selectedFrom : $selectedFrom . ' – ' . $selectedTo) ?></bdi><?php endif ?>
        </div>
        <div class="statement-periods activity-period" role="group" aria-label="<?= $l('date_period') ?>">
            <?php foreach (['week' => date('Y-m-d', strtotime('-6 days')), 'month' => date('Y-m-01')] as $shortcut => $start): ?>
                <a class="pw-btn pw-secondary" href="<?= $shortcutUrl(['from' => $start, 'to' => $today]) ?>"<?= !$all && $selectedFrom === $start && $selectedTo === $today ? ' aria-current="page"' : '' ?>><?= esc(lang('CustomerExperience.' . $shortcut)) ?></a>
            <?php endforeach ?>
            <a class="pw-btn pw-secondary" href="<?= $shortcutUrl(['range' => 'all']) ?>"<?= $all ? ' aria-current="page"' : '' ?>><?= $l('all_period') ?></a>
        </div>
    </div>
    <details class="account-custom-period">
        <summary><?= $l('custom_period') ?></summary>
        <form class="pw-fields statement-date-form" method="get" action="<?= esc($statementUrl, 'attr') ?>">
            <?php foreach ($viewOptions as $name => $value): ?><input type="hidden" name="<?= esc($name, 'attr') ?>" value="<?= esc($value, 'attr') ?>"><?php endforeach ?>
            <label><?= $label('from') ?><input class="form-control" name="from" type="date" required value="<?= esc($selectedFrom, 'attr') ?>" max="<?= esc($today, 'attr') ?>"></label>
            <label><?= $label('to') ?><input class="form-control" name="to" type="date" required value="<?= esc($selectedTo, 'attr') ?>" max="<?= esc($today, 'attr') ?>"></label>
            <button class="pw-btn" type="submit"><?= $l('apply') ?></button>
        </form>
    </details>
</section>
