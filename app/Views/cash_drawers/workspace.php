<?php
/** @var bool $manager */
/** @var array $drawers */
/** @var array $employees */
/** @var array $history */
/** @var array|null $detail */
/** @var array $totals */
/** @var array $movements */
$t = static fn(string $key, array $args = []): string => lang('CashDrawers.' . $key, $args);
$amount = static fn($value): string => $value === null || $value === '' ? '—' : to_currency((string) $value);
$date = static fn($value): string => $value ? to_datetime(strtotime((string) $value)) : '—';
$path = static function (string $suffix = ''): string {
    [$slug, $query] = array_pad(explode('?', $suffix, 2), 2, null);
    return site_url('cash_drawers' . $slug) . ($query === null ? '' : '?' . $query);
};
$isHistory = isset($tab) ? $tab === 'history' : service('request')->getGet('tab') === 'history';
$hasDetail = !empty($detail);
$isActive = $hasDetail && empty($detail['closed_at']);
$old = session()->getFlashdata('cash_form_old') ?? [];
$failedForm = session()->getFlashdata('cash_form_error');
$oldValue = static fn (string $key): string => is_string($old[$key] ?? null) ? $old[$key] : '';
$quickWithdrawal = $manager && $isActive && service('request')->getGet('action') === 'withdraw';
$quickClose = $isActive && service('request')->getGet('action') === 'close';
$withdrawalDrawer = null;
foreach ($drawers as $availableDrawer) {
    if (!empty($availableDrawer['withdraw_default'])) {
        $withdrawalDrawer = $availableDrawer;
        break;
    }
}
$kindLabel = static function (string $type) use ($t): string {
    $key = match ($type) {
        'deposit', 'withdraw' => $type,
        'return' => 'type_refund',
        'supplier' => 'type_supplier_payment',
        'supplier_reversal' => 'type_supplier_reversal',
        'sale', 'collection', 'refund', 'expense', 'supplier_payment', 'opening_collection', 'cash', 'bank', 'check', 'other', 'debt' => 'type_' . $type,
        default => null,
    };
    return $key === null ? $type : $t($key);
};
$person = static fn($value): string => ($assigned_names ?? $employees)[$value ?? 0] ?? ($value !== null && $value !== '' ? (string) $value : '—');
?>
<?= view('partial/header') ?>
<link rel="stylesheet" href="<?= esc(base_url('css/pos-cash-drawers.css'), 'attr') ?>">
<main class="pos-drawers" aria-labelledby="drawer-workspace-heading">
    <header class="pos-drawers__header">
        <div>
            <h1 id="drawer-workspace-heading"><?= esc($t('title')) ?></h1>
            <p><?= esc($t('subtitle')) ?></p>
            <?php if ($manager && $drawers === []): ?><p><?= esc($t('cutover_hint')) ?></p><?php endif ?>
        </div>
    </header>
    <nav class="pos-drawers__nav" aria-label="<?= esc($t('title'), 'attr') ?>">
        <a href="<?= esc($path(), 'attr') ?>" <?= !$isHistory && !$hasDetail ? 'aria-current="page"' : '' ?>><?= esc($t('today')) ?></a>
        <a href="<?= esc($path('?tab=history'), 'attr') ?>" <?= $isHistory && !$hasDetail ? 'aria-current="page"' : '' ?>><?= esc($t('history')) ?></a>
        <?php if ($hasDetail): ?><span aria-current="page"><?= esc($t('details')) ?></span><?php endif; ?>
    </nav>

    <?php foreach (['success', 'error'] as $state): ?>
        <?php if ($flash = session()->getFlashdata($state)): ?>
            <div class="pos-drawers__flash pos-drawers__flash--<?= esc($state, 'attr') ?>" role="<?= $state === 'error' ? 'alert' : 'status' ?>"><?= esc($flash) ?></div>
        <?php endif; ?>
    <?php endforeach; ?>

    <?php if ($hasDetail): ?>
        <section class="pos-drawers__panel pos-drawers__identity" aria-labelledby="drawer-shift-heading">
            <div class="pos-drawers__split">
                <div><h2 id="drawer-shift-heading"><?= esc($detail['drawer_name']) ?></h2><p><?= esc($t('shift_number', [(int) $detail['id']])) ?></p></div>
                <span class="pos-drawers__state <?= $isActive ? 'pos-drawers__state--active' : '' ?>"><?= esc($t($isActive ? 'active' : 'closed')) ?></span>
            </div>
            <dl class="pos-drawers__metadata">
                <div><dt><?= esc($t('opened_at')) ?></dt><dd><bdi><?= esc($date($detail['opened_at'])) ?></bdi></dd></div>
                <div><dt><?= esc($t('opened_by')) ?></dt><dd><?= esc($person($detail['opened_by'] ?? null)) ?></dd></div>
                <?php if (!$isActive): ?>
                    <div><dt><?= esc($t('closed_at')) ?></dt><dd><bdi><?= esc($date($detail['closed_at'])) ?></bdi></dd></div>
                    <div><dt><?= esc($t('closed_by')) ?></dt><dd><?= esc($person($detail['closed_by'] ?? null)) ?></dd></div>
                <?php endif; ?>
            </dl>
        </section>
        <div class="pos-drawers__metrics">
            <section class="pos-drawers__panel pos-drawers__metric pos-drawers__metric--cash">
                <h2><?= esc($t('expected_cash')) ?></h2>
                <strong><bdi><?= esc($amount($isActive ? ($totals['cash'] ?? null) : $detail['expected_cash'])) ?></bdi></strong>
                <dl class="pos-drawers__mini">
                    <div><dt><?= esc($t('opening_cash')) ?></dt><dd><bdi><?= esc($amount($detail['opening_cash'])) ?></bdi></dd></div>
                    <?php foreach (['cash_sales', 'cash_collections', 'deposits', 'withdrawals', 'cash_expenses', 'supplier_cash'] as $key): ?>
                        <?php if (array_key_exists($key, $totals)): ?><div><dt><?= esc($t($key)) ?></dt><dd><bdi><?= esc($amount($totals[$key])) ?></bdi></dd></div><?php endif; ?>
                    <?php endforeach; ?>
                    <?php if (!$isActive): ?>
                        <div><dt><?= esc($t('counted_cash')) ?></dt><dd><bdi><?= esc($amount($detail['counted_cash'])) ?></bdi></dd></div>
                        <?php if (isset($detail['expected_cash'], $detail['counted_cash'])): ?>
                            <div><dt><?= esc($t('cash_difference')) ?></dt><dd><bdi><?= esc($amount(bcsub((string) $detail['counted_cash'], (string) $detail['expected_cash'], 4))) ?></bdi></dd></div>
                        <?php endif; ?>
                    <?php endif; ?>
                </dl>
            </section>
            <?php foreach (['bank', 'check', 'debt'] as $key): ?>
                <?php $value = $isActive ? ($totals[$key] ?? null) : ($detail['expected_' . $key] ?? $totals[$key] ?? null); ?>
                <section class="pos-drawers__panel pos-drawers__metric">
                    <h2><?= esc($t($key)) ?></h2>
                    <strong><bdi><?= esc($amount($value)) ?></bdi></strong>
                    <?php if ($key !== 'debt' && !$isActive): ?>
                        <?php $counted = $detail['counted_' . $key] ?? null; ?>
                        <dl class="pos-drawers__mini">
                            <div><dt><?= esc($t('counted')) ?></dt><dd><?= $counted === null && $value !== null && bccomp((string) $value, '0', 4) !== 0 ? esc($t('not_confirmed')) : '<bdi>' . esc($amount($counted)) . '</bdi>' ?></dd></div>
                            <?php if ($counted !== null && $value !== null): ?>
                                <div><dt><?= esc($t('difference')) ?></dt><dd><bdi><?= esc($amount(bcsub((string) $counted, (string) $value, 4))) ?></bdi></dd></div>
                            <?php endif; ?>
                        </dl>
                    <?php elseif ($key === 'debt' && array_key_exists('debt_collections', $totals)): ?>
                        <dl class="pos-drawers__mini"><div><dt><?= esc($t('debt_collections')) ?></dt><dd><bdi><?= esc($amount($totals['debt_collections'])) ?></bdi></dd></div></dl>
                    <?php endif; ?>
                </section>
            <?php endforeach; ?>
        </div>
        <p class="pos-drawers__hint"><?= esc($t('not_cash')) ?></p>
        <?php if ($isActive): ?>
            <div class="pos-drawers__actions">
                <details class="pos-drawers__panel" id="drawer-movement" <?= ($quickWithdrawal || $failedForm === 'movement') ? 'open' : '' ?>>
                    <summary><?= esc($t('move')) ?></summary>
                    <form method="post" action="<?= esc($path('/movement'), 'attr') ?>" class="pos-drawers__form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="shift_id" value="<?= (int) $detail['id'] ?>">
                        <input type="hidden" name="operation_key" value="<?= esc($failedForm === 'movement' && $oldValue('operation_key') !== '' ? $oldValue('operation_key') : bin2hex(random_bytes(16)), 'attr') ?>">
                        <label><span><?= esc($t('move')) ?></span><select name="kind"><option value="deposit"><?= esc($t('deposit')) ?></option><option value="withdraw" <?= ($quickWithdrawal || ($failedForm === 'movement' && $oldValue('kind') === 'withdraw')) ? 'selected' : '' ?>><?= esc($t('withdraw')) ?></option></select></label>
                        <label><span><?= esc($t('amount')) ?></span><input required name="amount" inputmode="decimal" dir="ltr" maxlength="24" value="<?= esc($failedForm === 'movement' ? $oldValue('amount') : '', 'attr') ?>"></label>
                        <label><span><?= esc($t('reason')) ?></span><input required name="note" maxlength="240" value="<?= esc($failedForm === 'movement' ? $oldValue('note') : '', 'attr') ?>"></label>
                        <button class="pos-drawers__button" type="submit"><?= esc($t('submit_move')) ?></button>
                    </form>
                </details>
                <details class="pos-drawers__panel pos-drawers__close" id="drawer-close" <?= ($quickClose || $failedForm === 'closed') ? 'open' : '' ?>>
                    <summary><?= esc($t('close_title')) ?></summary>
                    <form method="post" action="<?= esc($path('/close'), 'attr') ?>" class="pos-drawers__form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="shift_id" value="<?= (int) $detail['id'] ?>">
                        <input type="hidden" name="version" value="<?= esc((string) ($detail['version'] ?? ''), 'attr') ?>">
                        <p><?= esc($t('close_hint')) ?></p>
                        <label><span><?= esc($t('counted_cash')) ?></span><input required name="counted_cash" inputmode="decimal" dir="ltr" maxlength="24" value="<?= esc($failedForm === 'closed' ? $oldValue('counted_cash') : '', 'attr') ?>"></label>
                        <details class="pos-drawers__nested">
                            <summary><?= esc($t('noncash_count')) ?></summary>
                            <div class="pos-drawers__form-grid">
                                <label><span><?= esc($t('bank')) ?></span><input name="counted_bank" inputmode="decimal" dir="ltr" maxlength="24" value="<?= esc($failedForm === 'closed' ? $oldValue('counted_bank') : '', 'attr') ?>"></label>
                                <label><span><?= esc($t('check')) ?></span><input name="counted_check" inputmode="decimal" dir="ltr" maxlength="24" value="<?= esc($failedForm === 'closed' ? $oldValue('counted_check') : '', 'attr') ?>"></label>
                            </div>
                        </details>
                        <label><span><?= esc($t('note')) ?></span><textarea name="note" rows="2" maxlength="240"><?= esc($failedForm === 'closed' ? $oldValue('note') : '') ?></textarea></label>
                        <button class="pos-drawers__button" type="submit"><?= esc($t('close')) ?></button>
                    </form>
                </details>
            </div>
        <?php elseif (!empty($detail['note'])): ?>
            <section class="pos-drawers__panel"><h2><?= esc($t('note')) ?></h2><p><?= esc($detail['note']) ?></p></section>
        <?php endif; ?>

        <section class="pos-drawers__panel" aria-labelledby="drawer-movements-heading">
            <h2 id="drawer-movements-heading"><?= esc($t('moves')) ?></h2>
            <?php if (empty($movements)): ?>
                <p><?= esc($t('no_moves')) ?></p>
            <?php else: ?>
                <ul class="pos-drawers__list">
                <?php foreach ($movements as $move): ?>
                    <li><div><strong><?= esc($kindLabel((string) $move['kind'])) ?></strong><p><?= esc($move['actor_name'] ?? '') ?> · <bdi><?= esc($date($move['occurred_at'] ?? null)) ?></bdi><?php if (!empty($move['note'])): ?> · <?= esc($move['note']) ?><?php endif; ?></p></div><div class="pos-drawers__list-amount"><strong><bdi><?= esc($amount($move['amount'])) ?></bdi></strong><span><?= esc($kindLabel((string) ($move['channel'] ?? 'cash'))) ?></span></div></li>
                <?php endforeach; ?>
                </ul>
                <?php if (!empty($nextMovements)): ?>
                    <p><a class="pos-drawers__button pos-drawers__button--quiet" href="<?= esc($path('?shift=' . (int) $detail['id'] . '&movement_before=' . (int) $nextMovements), 'attr') ?>"><?= esc($t('next')) ?></a></p>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php elseif ($isHistory): ?>
        <section class="pos-drawers__panel" aria-labelledby="drawer-history-heading">
            <div class="pos-drawers__split">
                <h2 id="drawer-history-heading"><?= esc($t('history')) ?></h2>
                <?php if ($manager): ?><a href="<?= esc(site_url('cashups/history'), 'attr') ?>"><?= esc($t('previous')) ?></a><?php endif; ?>
            </div>
            <?php if (empty($history)): ?>
                <p><?= esc($t('no_history')) ?></p>
            <?php else: ?>
                <ul class="pos-drawers__list">
                    <?php foreach ($history as $row): $active = empty($row['closed_at']); ?>
                        <li class="pos-drawers__history-row">
                            <div><strong><?= esc($row['drawer_name']) ?></strong><p><?= esc($t('shift_number', [(int) $row['id']])) ?> · <bdi><?= esc($date($row['opened_at'])) ?></bdi> · <?= esc($person($row['opened_by'] ?? null)) ?></p></div>
                            <div class="pos-drawers__history-totals">
                                <?php if (!$active): ?>
                                    <span><?= esc($t('closed_at')) ?> <bdi><?= esc($date($row['closed_at'])) ?></bdi></span>
                                    <span><?= esc($t('expected')) ?> <bdi><?= esc($amount($row['expected_cash'])) ?></bdi></span>
                                    <span><?= esc($t('counted_cash')) ?> <bdi><?= esc($amount($row['counted_cash'])) ?></bdi></span>
                                    <?php if (isset($row['counted_cash'], $row['expected_cash'])): ?>
                                        <span><?= esc($t('difference')) ?> <bdi><?= esc($amount(bcsub((string) $row['counted_cash'], (string) $row['expected_cash'], 4))) ?></bdi></span>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                            <span class="pos-drawers__state <?= $active ? 'pos-drawers__state--active' : '' ?>"><?= esc($t($active ? 'active' : 'closed')) ?></span>
                            <a class="pos-drawers__button pos-drawers__button--quiet" href="<?= esc($path('?shift=' . (int) $row['id']), 'attr') ?>"><?= esc($t('view')) ?></a>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php if (!empty($nextHistory)): ?>
                    <p><a class="pos-drawers__button pos-drawers__button--quiet" href="<?= esc($path('?tab=history&before=' . (int) $nextHistory), 'attr') ?>"><?= esc($t('next')) ?></a></p>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php else: ?>
        <?php
        $drawerFields = static function (array $drawer) use ($t, $employees): void { ?>
            <div class="pos-drawers__form-grid">
                <label><span><?= esc($t('name')) ?></span><input required name="name" maxlength="100" value="<?= esc($drawer['name'] ?? '', 'attr') ?>"></label>
                <label><span><?= esc($t('assignee')) ?></span><select name="employee_id"><option value=""><?= esc($t('unassigned')) ?></option>
                    <?php foreach ($employees as $id => $name): ?>
                        <option value="<?= (int) $id ?>" <?= (int) ($drawer['employee_id'] ?? 0) === (int) $id ? 'selected' : '' ?>><?= esc($name) ?></option>
                    <?php endforeach; ?>
                </select></label>
            </div>
            <label class="pos-drawers__check"><input type="checkbox" name="sale_default" value="1" <?= !empty($drawer['sale_default']) ? 'checked' : '' ?>><span><?= esc($t('sales_default')) ?></span></label>
            <label class="pos-drawers__check"><input type="checkbox" name="withdraw_default" value="1" <?= !empty($drawer['withdraw_default']) ? 'checked' : '' ?>><span><?= esc($t('withdraw_default')) ?></span></label>
            <button class="pos-drawers__button" type="submit"><?= esc($t('save')) ?></button>
        <?php };
        ?>
        <?php if ($manager): ?>
            <div class="pos-drawers__panel pos-drawers__shortcut">
                <?php if (!empty($withdrawalDrawer['shift_id'])): ?>
                    <a class="pos-drawers__button pos-drawers__button--quiet" href="<?= esc($path('?shift=' . (int) $withdrawalDrawer['shift_id'] . '&action=withdraw#drawer-movement'), 'attr') ?>"><?= esc($t('withdraw_default_action')) ?></a>
                    <p><?= esc($withdrawalDrawer['name']) ?></p>
                <?php else: ?>
                    <p><?= esc($t($withdrawalDrawer === null ? 'withdraw_default_missing' : 'withdraw_default_closed')) ?></p>
                <?php endif; ?>
            </div>
            <details class="pos-drawers__panel pos-drawers__create">
                <summary><?= esc($t('create')) ?></summary>
                <form method="post" action="<?= esc($path('/configure'), 'attr') ?>" class="pos-drawers__form">
                    <?= csrf_field() ?><input type="hidden" name="drawer_id" value="0">
                    <?php $drawerFields([]); ?>
                </form>
            </details>
        <?php endif; ?>
        <?php if (empty($drawers)): ?>
            <div class="pos-drawers__panel"><h2><?= esc($t('no_drawers')) ?></h2><?php if (!$manager): ?><p><?= esc($t('no_assignment')) ?></p><?php endif; ?></div>
        <?php else: ?>
            <div class="pos-drawers__cards">
                <?php foreach ($drawers as $drawer): $active = !empty($drawer['shift_id']); $drawerId = (int) $drawer['id']; ?>
                    <article class="pos-drawers__panel pos-drawers__card" aria-labelledby="drawer-card-<?= $drawerId ?>">
                        <div class="pos-drawers__split">
                            <h2 id="drawer-card-<?= $drawerId ?>"><?= esc($drawer['name']) ?></h2>
                            <span class="pos-drawers__state <?= $active ? 'pos-drawers__state--active' : '' ?>"><?= esc($t($active ? 'active' : 'inactive')) ?></span>
                        </div>
                        <?php if ($active && substr((string) $drawer['opened_at'], 0, 10) < date('Y-m-d')): ?>
                            <p class="pos-drawers__hint"><?= esc($t('previous_day')) ?></p>
                        <?php endif ?>
                        <dl class="pos-drawers__mini">
                            <div><dt><?= esc($t('assignee')) ?></dt><dd><?= esc(empty($drawer['employee_id']) ? $t('unassigned') : $person($drawer['employee_id'])) ?></dd></div>
                            <?php if ($active): ?>
                                <div><dt><?= esc($t('opened_at')) ?></dt><dd><bdi><?= esc($date($drawer['opened_at'])) ?></bdi></dd></div>
                                <div><dt><?= esc($t('opening_cash')) ?></dt><dd><bdi><?= esc($amount($drawer['opening_cash'])) ?></bdi></dd></div>
                            <?php endif; ?>
                        </dl>
                        <?php if ($manager && (!empty($drawer['sale_default']) || !empty($drawer['withdraw_default']))): ?>
                            <div class="pos-drawers__tags">
                                <?php if (!empty($drawer['sale_default'])): ?><span><?= esc($t('sales_default')) ?></span><?php endif; ?>
                                <?php if (!empty($drawer['withdraw_default'])): ?><span><?= esc($t('withdraw_default')) ?></span><?php endif; ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($active): ?>
                            <div class="pos-drawers__card-actions">
                                <a class="pos-drawers__button" href="<?= esc($path('?shift=' . (int) $drawer['shift_id'] . '&action=close#drawer-close'), 'attr') ?>"><?= esc($t('close')) ?></a>
                                <a class="pos-drawers__button pos-drawers__button--quiet" href="<?= esc($path('?shift=' . (int) $drawer['shift_id']), 'attr') ?>"><?= esc($t('view')) ?></a>
                            </div>
                        <?php else: ?>
                            <details class="pos-drawers__nested">
                                <summary class="pos-drawers__button"><?= esc($t('open')) ?></summary>
                                <form method="post" action="<?= esc($path('/open'), 'attr') ?>" class="pos-drawers__form">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="drawer_id" value="<?= $drawerId ?>">
                                    <label><span><?= esc($t('opening_cash')) ?></span><input required name="opening_cash" inputmode="decimal" dir="ltr" maxlength="24" aria-describedby="drawer-open-help-<?= $drawerId ?>"></label>
                                    <p id="drawer-open-help-<?= $drawerId ?>"><?= esc($t('opening_hint')) ?></p>
                                    <button class="pos-drawers__button" type="submit"><?= esc($t('open')) ?></button>
                                </form>
                            </details>
                        <?php endif; ?>
                        <?php if ($manager): ?>
                            <details class="pos-drawers__nested pos-drawers__edit">
                                <summary><?= esc($t('configure')) ?></summary>
                                <form method="post" action="<?= esc($path('/configure'), 'attr') ?>" class="pos-drawers__form">
                                    <?= csrf_field() ?><input type="hidden" name="drawer_id" value="<?= $drawerId ?>">
                                    <?php $drawerFields($drawer); ?>
                                </form>
                            </details>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</main>
<?= view('partial/footer') ?>
