<?php
use App\Libraries\FinancialPrint;
/** @var bool $manager */
/** @var array $drawers */
/** @var array $employees */
/** @var array $history */
/** @var array|null $detail */
/** @var array $totals */
/** @var array $movements */
$t = static fn (string $key, array $args = []): string => lang('CashDrawers.' . $key, $args);
$amount = static fn ($value): string => $value === null || $value === '' ? '—' : to_currency((string) $value);
$date = static fn ($value): string => $value ? to_datetime(strtotime((string) $value)) : '—';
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
$person = static fn ($value): string => ($assigned_names ?? $employees)[$value] ?? (string) $value;
$varianceLabel = static fn (string $diff): string => match (bccomp($diff, '0', 4)) {
    -1 => $t('short'),
    1 => $t('over'),
    default => $t('difference'),
};

$openCount = count(array_filter($drawers, static fn (array $item): bool => !empty($item['shift_id'])));
$retryId = (int) $oldValue('drawer_id');
$drawerFields = static function (array $drawer) use ($t, $employees, $failedForm, $retryId, $oldValue): void {
    $retry = $failedForm === 'saved' && $retryId === (int) ($drawer['id'] ?? 0);
    $locked = !empty($drawer['shift_id']);
    $employeeId = $retry && !$locked ? $oldValue('employee_id') : ($drawer['employee_id'] ?? '');
    ?>
    <label><span><?= esc($t('name')) ?></span>
        <input required name="name" maxlength="100" value="<?= esc($retry ? $oldValue('name') : ($drawer['name'] ?? ''), 'attr') ?>">
    </label>
    <label><span><?= esc($t('assignee')) ?></span>
        <select name="employee_id" <?= $locked ? 'disabled' : '' ?>>
            <option value=""><?= esc($t('unassigned')) ?></option>
            <?php foreach ($employees as $id => $name): ?>
                <option value="<?= (int) $id ?>" <?= (int) $employeeId === (int) $id ? 'selected' : '' ?>><?= esc($name) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <?php if ($locked): ?>
        <input type="hidden" name="employee_id" value="<?= esc((string) $employeeId, 'attr') ?>">
        <p><?= esc($t('lock_employee')) ?></p>
    <?php endif; ?>
    <?php foreach (['sale_default', 'withdraw_default'] as $key): ?>
        <label class="cd-check">
            <input type="checkbox" name="<?= esc($key, 'attr') ?>" value="1" <?= ($retry ? $oldValue($key) === '1' : !empty($drawer[$key])) ? 'checked' : '' ?>>
            <span><?= esc($t($key === 'sale_default' ? 'sales_default' : 'withdraw_default')) ?></span>
        </label>
    <?php endforeach; ?>
    <button class="cd-btn pw-btn" type="submit"><?= esc($t('save')) ?></button>
<?php };
?>
<?= view('partial/header') ?>
<?= view('partial/pos_workspace_styles') ?>
<link rel="stylesheet" href="<?= esc(base_url('css/pos-cash-drawers.css'), 'attr') ?>">
<script src="<?= esc(base_url('js/pos-cash-drawers.js'), 'attr') ?>" defer></script>
<main class="pos-drawers pos-workspace pw-fields pos-section-page" aria-labelledby="drawer-workspace-heading" data-cancel="<?= esc($t('cancel'), 'attr') ?>">
    <?php if (env('POS_MODERN_UI', 'on') !== 'off'): ?>
        <?php
        $drawerLinks = [
            'today'   => ['href' => $path(), 'label' => $t('today')],
            'history' => ['href' => $path('?tab=history'), 'label' => $t('history')],
        ];
        if ($hasDetail) {
            $drawerLinks['detail'] = ['href' => current_url() . '?' . http_build_query(service('request')->getGet()), 'label' => $t('details')];
        }
        $drawerActive = $hasDetail ? 'detail' : ($isHistory ? 'history' : 'today');
        ob_start();
        ?>
        <?php if ($manager && !$isHistory && !$hasDetail): ?>
            <details class="cd-task" <?= $failedForm === 'saved' && !$retryId ? 'open' : '' ?>>
                <summary class="cd-btn pw-btn"><span aria-hidden="true">＋</span><?= esc($t('create')) ?></summary>
                <form method="post" action="<?= esc($path('/configure'), 'attr') ?>">
                    <h2><?= esc($t('create')) ?></h2>
                    <?= csrf_field() ?>
                    <input type="hidden" name="drawer_id" value="0">
                    <?php if (empty($drawers)): ?><p class="cd-warn"><?= esc($t('cutover_hint')) ?></p><?php endif; ?>
                    <?php $drawerFields([]); ?>
                </form>
            </details>
        <?php elseif ($manager && $isHistory && !$hasDetail): ?>
            <a class="cd-link pw-link" href="<?= esc(site_url('cashups/history'), 'attr') ?>"><?= esc($t('previous')) ?></a>
        <?php endif; ?>
        <?php $drawerActions = ob_get_clean(); ?>
        <script src="<?= esc(base_url('js/pos-workspace.js'), 'attr') ?>" defer></script>
        <?= view('partial/pos_section_header', ['sectionId' => 'cash_drawers', 'sectionTitle' => $t('title'), 'pageTitle' => $drawerLinks[$drawerActive]['label'],
            'headingId'                                     => 'drawer-workspace-heading', 'links' => $drawerLinks, 'activeKey' => $drawerActive, 'listId' => 'drawer-destinations', 'navClass' => 'cd-tabs', 'actionsHtml' => $drawerActions,
            'crumbs'                                        => $hasDetail ? [['label' => $t('title'), 'href' => $path()], ['label' => $t('history'), 'href' => $path('?tab=history')], ['label' => $t('details')]] : []]) ?>
    <?php else: ?>
    <header class="cd-head pw-head">
        <h1 id="drawer-workspace-heading"><?= esc($t('title')) ?></h1>
        <?php if ($manager && !$isHistory && !$hasDetail): ?>
            <details class="cd-task" <?= $failedForm === 'saved' && !$retryId ? 'open' : '' ?>>
                <summary class="cd-btn pw-btn"><span aria-hidden="true">＋</span><?= esc($t('create')) ?></summary>
                <form method="post" action="<?= esc($path('/configure'), 'attr') ?>">
                    <h2><?= esc($t('create')) ?></h2>
                    <?= csrf_field() ?>
                    <input type="hidden" name="drawer_id" value="0">
                    <?php if (empty($drawers)): ?><p class="cd-warn"><?= esc($t('cutover_hint')) ?></p><?php endif; ?>
                    <?php $drawerFields([]); ?>
                </form>
            </details>
        <?php elseif ($manager && $isHistory && !$hasDetail): ?>
            <a class="cd-link pw-link" href="<?= esc(site_url('cashups/history'), 'attr') ?>"><?= esc($t('previous')) ?></a>
        <?php endif; ?>
    </header>
    <nav class="cd-tabs pw-tabs" aria-label="<?= esc($t('title'), 'attr') ?>">
        <a href="<?= esc($path(), 'attr') ?>" <?= !$isHistory && !$hasDetail ? 'aria-current="page"' : '' ?>><?= esc($t('today')) ?></a>
        <a href="<?= esc($path('?tab=history'), 'attr') ?>" <?= $isHistory && !$hasDetail ? 'aria-current="page"' : '' ?>><?= esc($t('history')) ?></a>
        <?php if ($hasDetail): ?><span aria-current="page"><?= esc($t('details')) ?></span><?php endif; ?>
    </nav>
    <?php endif ?>
    <?php foreach (['success', 'error'] as $state): ?>
        <?php if ($flash = session()->getFlashdata($state)): ?>
            <div class="cd-flash cd-flash--<?= esc($state, 'attr') ?>" role="<?= $state === 'error' ? 'alert' : 'status' ?>"><?= esc($flash) ?></div>
        <?php endif; ?>
    <?php endforeach; ?>

    <?php if ($hasDetail): ?>
        <?php $cash = $isActive ? $totals['cash'] : $detail['expected_cash']; ?>
        <section class="cd-panel pw-panel cd-session <?= $isActive ? '' : 'is-closed' ?>" aria-labelledby="drawer-shift-heading">
            <div class="cd-session-head">
                <div>
                    <h2 id="drawer-shift-heading"><?= esc($detail['drawer_name']) ?></h2>
                    <span><?= esc($t('shift_number', [(int) $detail['id']])) ?></span>
                </div>
                <span class="cd-state <?= $isActive ? 'is-live' : '' ?>"><?= esc($t($isActive ? 'active' : 'closed')) ?></span>
            </div>
            <?= view('partial/financial_print_dialog', [
                'pdfDataUrl'=>$path('?shift='.(int)$detail['id'].'&format=pdf-data'),
                'choices'=>['summary'=>FinancialPrint::label('summary'),'all'=>FinancialPrint::label('all_movements')],
                'selectedScope'=>'summary','filename'=>'cash-shift-'.(int)$detail['id'].'.pdf',
            ], ['saveData'=>false]) ?>
            <div class="cd-balance">
                <div><span><?= esc($t('expected_cash')) ?></span><strong><bdi><?= esc($amount($cash)) ?></bdi></strong></div>
                <?php if (!$isActive && isset($detail['counted_cash'], $cash)): ?>
                    <?php $diff = bcsub((string) $detail['counted_cash'], (string) $cash, 4); ?>
                    <div><span><?= esc($t('counted_cash')) ?></span><strong><bdi><?= esc($amount($detail['counted_cash'])) ?></bdi></strong></div>
                    <div><span><?= esc($varianceLabel($diff)) ?></span><strong><bdi><?= esc($amount($diff)) ?></bdi></strong></div>
                <?php endif; ?>
            </div>
            <?php if ($isActive): ?>
                <div class="cd-actions">
                    <details class="cd-task" id="drawer-movement" <?= ($quickWithdrawal || $failedForm === 'movement') ? 'open' : '' ?>>
                        <summary class="cd-btn pw-btn"><?= esc($t('move')) ?></summary>
                        <form method="post" action="<?= esc($path('/movement'), 'attr') ?>">
                            <h2><?= esc($t('move')) ?> · <?= esc($detail['drawer_name']) ?></h2>
                            <?= csrf_field() ?>
                            <input type="hidden" name="shift_id" value="<?= (int) $detail['id'] ?>">
                            <input type="hidden" name="operation_key" value="<?= esc($failedForm === 'movement' && $oldValue('operation_key') !== '' ? $oldValue('operation_key') : bin2hex(random_bytes(16)), 'attr') ?>">
                            <p class="cd-pair"><?= esc($t('expected_cash')) ?><strong><bdi><?= esc($amount($cash)) ?></bdi></strong></p>
                            <label><span><?= esc($t('move')) ?></span>
                                <select name="kind">
                                    <option value="deposit"><?= esc($t('deposit')) ?></option>
                                    <option value="withdraw" <?= ($quickWithdrawal || ($failedForm === 'movement' && $oldValue('kind') === 'withdraw')) ? 'selected' : '' ?>><?= esc($t('withdraw')) ?></option>
                                </select>
                            </label>
                            <label><span><?= esc($t('amount')) ?></span><input required name="amount" inputmode="decimal" dir="ltr" maxlength="24" value="<?= esc($failedForm === 'movement' ? $oldValue('amount') : '', 'attr') ?>"></label>
                            <label><span><?= esc($t('reason')) ?></span><input required name="note" maxlength="240" value="<?= esc($failedForm === 'movement' ? $oldValue('note') : '', 'attr') ?>"></label>
                            <button class="cd-btn pw-btn" type="submit"><?= esc($t('submit_move')) ?></button>
                        </form>
                    </details>
                    <details class="cd-task" id="drawer-close" <?= ($quickClose || $failedForm === 'closed') ? 'open' : '' ?>>
                        <summary class="cd-btn pw-btn cd-secondary pw-secondary"><?= esc($t('close')) ?></summary>
                        <form method="post" action="<?= esc($path('/close'), 'attr') ?>" data-reconcile
                              data-short="<?= esc($t('short'), 'attr') ?>" data-over="<?= esc($t('over'), 'attr') ?>"
                              data-matched="<?= esc($t('matched'), 'attr') ?>" data-invalid="<?= esc($t('error_amount'), 'attr') ?>">
                            <h2><?= esc($t('close_title')) ?> · <?= esc($detail['drawer_name']) ?></h2>
                            <?= csrf_field() ?>
                            <input type="hidden" name="shift_id" value="<?= (int) $detail['id'] ?>">
                            <input type="hidden" name="version" value="<?= esc((string) $detail['version'], 'attr') ?>">
                            <p><?= esc($t('close_hint')) ?></p>
                            <p class="cd-pair"><?= esc($t('expected_cash')) ?><strong><bdi><?= esc($amount($cash)) ?></bdi></strong></p>
                            <label><span><?= esc($t('counted_cash')) ?></span>
                                <input required name="counted_cash" inputmode="decimal" dir="ltr" maxlength="24" data-expected="<?= esc((string) $cash, 'attr') ?>" value="<?= esc($failedForm === 'closed' ? $oldValue('counted_cash') : '', 'attr') ?>">
                                <span class="cd-diff" role="status"></span>
                            </label>
                            <details class="cd-optional" <?= $failedForm === 'closed' || bccomp((string) $totals['bank'], '0', 4) !== 0 || bccomp((string) $totals['check'], '0', 4) !== 0 ? 'open' : '' ?>>
                                <summary><?= esc($t('noncash_count')) ?></summary>
                                <div class="cd-compare">
                                    <?php foreach (['bank', 'check'] as $key): ?>
                                        <label>
                                            <span><?= esc($t($key)) ?></span>
                                            <small><?= esc($t('expected')) ?> <bdi><?= esc($amount($totals[$key])) ?></bdi></small>
                                            <input name="counted_<?= esc($key, 'attr') ?>" data-signed inputmode="text" dir="ltr" maxlength="24" data-expected="<?= esc((string) $totals[$key], 'attr') ?>" value="<?= esc($failedForm === 'closed' ? $oldValue('counted_' . $key) : '', 'attr') ?>">
                                            <span class="cd-diff" role="status"></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </details>
                            <label>
                                <span data-variance-note="<?= esc($t('variance_note'), 'attr') ?>"><?= esc($t('note')) ?></span>
                                <textarea name="note" rows="2" maxlength="240"><?= esc($failedForm === 'closed' ? $oldValue('note') : '') ?></textarea>
                            </label>
                            <button class="cd-btn pw-btn" type="submit"><?= esc($t('confirm_close')) ?></button>
                        </form>
                    </details>
                </div>
            <?php endif; ?>
            <div class="cd-times">
                <span><?= esc($t('opened_by')) ?> · <?= esc($detail['opened_by']) ?> · <bdi><?= esc($date($detail['opened_at'])) ?></bdi></span>
                <?php if (!$isActive): ?>
                    <span><?= esc($t('closed_by')) ?> · <?= esc($detail['closed_by']) ?> · <bdi><?= esc($date($detail['closed_at'])) ?></bdi></span>
                <?php endif; ?>
            </div>
        </section>
        <?php if (!$isActive && !empty($detail['note'])): ?>
            <p class="cd-warn"><strong><?= esc($t('note')) ?></strong> · <?= esc($detail['note']) ?></p>
        <?php endif; ?>
        <?php if (!empty($historicalCorrections)): ?>
            <section class="cd-panel pw-panel">
                <h2><?= esc(lang('CollectionCorrections.audit')) ?></h2>
                <p><?= esc(lang('CollectionCorrections.historical')) ?></p>
                <?php foreach ($historicalCorrections as $entry): ?>
                    <div class="cd-lines">
                        <p><a class="cd-link" href="<?= esc(site_url('collections/receipt/'.$entry['original_receipt_id']),'attr') ?>"><?= esc(lang('CollectionCorrections.original')) ?> #<?= (int)$entry['original_receipt_id'] ?></a>
                            · <a class="cd-link" href="<?= esc(site_url('collections/receipt/'.$entry['reversal_receipt_id']),'attr') ?>"><?= esc(lang('CollectionCorrections.reversal')) ?> #<?= (int)$entry['reversal_receipt_id'] ?></a></p>
                        <p><bdi><?= esc($amount($entry['old_amount'])) ?></bdi> → <bdi><?= esc($amount($entry['new_amount'])) ?></bdi>
                            · <bdi><?= esc($date($entry['recorded_at'])) ?></bdi></p>
                    </div>
                <?php endforeach ?>
            </section>
        <?php endif ?>
        <div class="cd-summaries">
            <section class="cd-panel pw-panel">
                <h2><?= esc($t('cash_breakdown')) ?></h2>
                <dl class="cd-lines">
                    <div><dt><?= esc($t('opening_cash')) ?></dt><dd><bdi><?= esc($amount($detail['opening_cash'])) ?></bdi></dd></div>
                    <?php foreach (['cash_sales', 'cash_collections', 'deposits', 'withdrawals', 'cash_expenses', 'supplier_cash'] as $key): ?>
                        <div><dt><?= esc($t($key)) ?></dt><dd><bdi><?= esc($amount($totals[$key])) ?></bdi></dd></div>
                    <?php endforeach; ?>
                </dl>
            </section>
            <section class="cd-panel pw-panel">
                <h2><?= esc($t('other_balances')) ?></h2>
                <p><?= esc($t('not_cash')) ?></p>
                <dl class="cd-lines">
                    <?php foreach (['bank', 'check'] as $key): ?>
                        <?php $value = $isActive ? $totals[$key] : $detail['expected_' . $key]; $counted = $detail['counted_' . $key] ?? null; ?>
                        <div><dt><?= esc($t($key)) ?></dt><dd><bdi><?= esc($amount($value)) ?></bdi></dd></div>
                        <?php if (!$isActive && $counted !== null): ?>
                            <div class="cd-muted"><dt><?= esc($t('counted')) ?> <bdi><?= esc($amount($counted)) ?></bdi></dt>
                                <dd><?= esc($t('difference')) ?> <bdi><?= esc($amount(bcsub((string) $counted, (string) $value, 4))) ?></bdi></dd></div>
                        <?php elseif (!$isActive && bccomp((string) $value, '0', 4) !== 0): ?>
                            <div class="cd-muted"><dt><?= esc($t('counted')) ?></dt><dd><?= esc($t('not_confirmed')) ?></dd></div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    <?php foreach (['bank_expenses', 'check_expenses', 'other_expenses'] as $key): ?>
                        <?php if (bccomp((string) $totals[$key], '0', 4) !== 0): ?>
                            <div><dt><?= esc($t($key)) ?></dt><dd><bdi><?= esc($amount($totals[$key])) ?></bdi></dd></div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    <?php if (bccomp(bcsub((string) $totals['other'], (string) $totals['other_expenses'], 4), '0', 4) !== 0): ?>
                        <div><dt><?= esc($t('type_other')) ?></dt><dd><bdi><?= esc($amount(bcsub((string) $totals['other'], (string) $totals['other_expenses'], 4))) ?></bdi></dd></div>
                    <?php endif; ?>
                    <div><dt><?= esc($t('debt')) ?></dt><dd><bdi><?= esc($amount($totals['debt'])) ?></bdi></dd></div>
                    <div><dt><?= esc($t('debt_collections')) ?></dt><dd><bdi><?= esc($amount($totals['debt_collections'])) ?></bdi></dd></div>
                    <?php if (bccomp((string) $totals['debt_returns'], '0', 4) !== 0): ?>
                        <div><dt><?= esc($t('type_debt_return')) ?></dt><dd><bdi><?= esc($amount($totals['debt_returns'])) ?></bdi></dd></div>
                    <?php endif; ?>
                </dl>
            </section>
        </div>
        <section class="cd-panel pw-panel" aria-labelledby="drawer-movements-heading">
            <div class="cd-tools">
                <h2 id="drawer-movements-heading"><?= esc($t('moves')) ?></h2>
                <?php if (!empty($movements)): ?>
                    <input type="search" data-filter hidden placeholder="<?= esc($t('search_page'), 'attr') ?>" aria-label="<?= esc($t('search_page'), 'attr') ?>">
                <?php endif; ?>
            </div>
            <?php if (empty($movements)): ?><p><?= esc($t('no_moves')) ?></p><?php endif; ?>
            <ul class="cd-list">
                <?php foreach ($movements as $move): ?>
                    <li class="cd-move" data-row>
                        <div>
                            <strong><?= esc($kindLabel((string) $move['kind'])) ?></strong>
                            <small><?= esc($kindLabel((string) $move['channel'])) ?></small>
                        </div>
                        <div class="cd-actor">
                            <?= esc($move['actor_name']) ?> · <bdi><?= esc($date($move['occurred_at'])) ?></bdi>
                            <?php if (!empty($move['note'])): ?><p><?= esc($move['note']) ?></p><?php endif; ?>
                        </div>
                        <strong class="<?= bccomp((string) $move['amount'], '0', 4) < 0 ? 'cd-short' : '' ?>"><bdi><?= esc($amount($move['amount'])) ?></bdi></strong>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if (!empty($nextMovements)): ?>
                <a class="cd-link pw-link" href="<?= esc($path('?shift=' . (int) $detail['id'] . '&movement_before=' . (int) $nextMovements), 'attr') ?>"><?= esc($t('next')) ?></a>
            <?php endif; ?>
        </section>
    <?php elseif ($isHistory): ?>
        <section class="cd-panel pw-panel" aria-labelledby="drawer-history-heading">
            <div class="cd-tools">
                <h2 id="drawer-history-heading"><?= esc($t('history')) ?></h2>
                <?php if (!empty($history)): ?>
                    <input type="search" data-filter hidden placeholder="<?= esc($t('search_page'), 'attr') ?>" aria-label="<?= esc($t('search_page'), 'attr') ?>">
                <?php endif; ?>
            </div>
            <?= view('partial/financial_print_dialog', [
                'pdfDataUrl'=>$path('?tab=history&format=pdf-data'),'filename'=>'cash-shift-history.pdf',
            ], ['saveData'=>false]) ?>
            <?php if (empty($history)): ?><p><?= esc($t('no_history')) ?></p><?php endif; ?>
            <ul class="cd-list">
                <?php foreach ($history as $row): $active = empty($row['closed_at']); ?>
                    <li class="cd-record" data-row>
                        <div>
                            <strong><?= esc($row['drawer_name']) ?></strong>
                            <small><?= esc($t('shift_number', [(int) $row['id']])) ?></small>
                        </div>
                        <span class="cd-state <?= $active ? 'is-live' : '' ?>"><?= esc($t($active ? 'active' : 'closed')) ?></span>
                        <div class="cd-actor">
                            <div><?= esc($t('opened_by')) ?> · <?= esc($row['opened_by']) ?> · <bdi><?= esc($date($row['opened_at'])) ?></bdi></div>
                            <?php if (!$active): ?>
                                <div><?= esc($t('closed_by')) ?> · <?= esc($row['closed_by']) ?> · <bdi><?= esc($date($row['closed_at'])) ?></bdi></div>
                            <?php endif; ?>
                        </div>
                        <div class="cd-reconciled">
                            <?php if ($active): ?>
                                <div><small><?= esc($t('opening_cash')) ?></small><bdi><?= esc($amount($row['opening_cash'])) ?></bdi></div>
                            <?php elseif (isset($row['counted_cash'], $row['expected_cash'])): ?>
                                <?php $diff = bcsub((string) $row['counted_cash'], (string) $row['expected_cash'], 4); ?>
                                <div><small><?= esc($t('expected')) ?></small><bdi><?= esc($amount($row['expected_cash'])) ?></bdi></div>
                                <div><small><?= esc($t('counted_cash')) ?></small><bdi><?= esc($amount($row['counted_cash'])) ?></bdi></div>
                                <div class="<?= bccomp($diff, '0', 4) !== 0 ? 'cd-short' : '' ?>"><small><?= esc($varianceLabel($diff)) ?></small><strong><bdi><?= esc($amount($diff)) ?></bdi></strong></div>
                            <?php endif; ?>
                        </div>
                        <a class="cd-btn pw-btn cd-secondary pw-secondary" href="<?= esc($path('?shift=' . (int) $row['id']), 'attr') ?>"><?= esc($t('view')) ?></a>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if (!empty($nextHistory)): ?>
                <a class="cd-link pw-link" href="<?= esc($path('?tab=history&before=' . (int) $nextHistory), 'attr') ?>"><?= esc($t('next')) ?></a>
            <?php endif; ?>
        </section>
    <?php else: ?>
        <?php if (empty($drawers)): ?>
            <div class="cd-panel pw-panel cd-empty">
                <h2><?= esc($t('no_drawers')) ?></h2>
                <p><?= esc($t($manager ? 'cutover_hint' : 'no_assignment')) ?></p>
            </div>
        <?php else: ?>
            <?php if ($manager && count($drawers) > 1): ?>
                <div class="cd-tools">
                    <span class="cd-count"><strong><?= $openCount ?></strong> <?= esc($t('active')) ?></span>
                    <span class="cd-count"><strong><?= count($drawers) - $openCount ?></strong> <?= esc($t('inactive')) ?></span>
                    <?php if (count($drawers) > 3): ?>
                        <input type="search" data-filter hidden placeholder="<?= esc($t('search_page'), 'attr') ?>" aria-label="<?= esc($t('search_page'), 'attr') ?>">
                    <?php endif; ?>
                </div>
            <?php endif; ?>
            <div class="cd-directory pw-panel">
                <?php foreach ($drawers as $drawer): $active = !empty($drawer['shift_id']); $drawerId = (int) $drawer['id']; ?>
                    <article class="cd-drawer" data-row aria-labelledby="drawer-card-<?= $drawerId ?>">
                        <div class="cd-title">
                            <span class="cd-icon" aria-hidden="true">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" stroke-linecap="round">
                                    <path d="M4 13V7h13l3 6M7 7V3h8v4M8 10h1m3 0h1"/>
                                    <rect x="2" y="13" width="20" height="8" rx="2"/><path d="M10 17h4"/>
                                </svg>
                            </span>
                            <div>
                                <h2 id="drawer-card-<?= $drawerId ?>"><?= esc($drawer['name']) ?></h2>
                                <p><?= esc(empty($drawer['employee_id']) ? $t('unassigned') : $person($drawer['employee_id'])) ?></p>
                            </div>
                        </div>
                        <div class="cd-status">
                            <span class="cd-state <?= $active ? 'is-live' : '' ?>"><?= esc($t($active ? 'active' : 'inactive')) ?></span>
                            <?php if ($active): ?><small><?= esc($t('shift_number', [(int) $drawer['shift_id']])) ?></small><?php endif; ?>
                        </div>
                        <?php if ($active): ?>
                            <div class="cd-info">
                                <div><small><?= esc($t('opening_cash')) ?></small><strong><bdi><?= esc($amount($drawer['opening_cash'])) ?></bdi></strong></div>
                                <div><small><?= esc($t('opened_at')) ?></small><bdi><?= esc($date($drawer['opened_at'])) ?></bdi></div>
                            </div>
                        <?php endif; ?>
                        <div class="cd-actions">
                            <?php if ($active): ?>
                                <a class="cd-btn pw-btn" href="<?= esc($path('?shift=' . (int) $drawer['shift_id']), 'attr') ?>"><?= esc($t('view')) ?></a>
                                <a class="cd-btn pw-btn cd-secondary pw-secondary" href="<?= esc($path('?shift=' . (int) $drawer['shift_id'] . '&action=close#drawer-close'), 'attr') ?>"><?= esc($t('close')) ?></a>
                            <?php else: ?>
                                <details class="cd-task" <?= $failedForm === 'opened' && $retryId === $drawerId ? 'open' : '' ?>>
                                    <summary class="cd-btn pw-btn"><?= esc($t('open')) ?></summary>
                                    <form method="post" action="<?= esc($path('/open'), 'attr') ?>">
                                        <h2><?= esc($t('open')) ?> · <?= esc($drawer['name']) ?></h2>
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="drawer_id" value="<?= $drawerId ?>">
                                        <label><span><?= esc($t('opening_cash')) ?></span>
                                            <input required name="opening_cash" inputmode="decimal" dir="ltr" maxlength="24" value="<?= esc($failedForm === 'opened' && $retryId === $drawerId ? $oldValue('opening_cash') : '', 'attr') ?>" aria-describedby="drawer-open-help-<?= $drawerId ?>">
                                        </label>
                                        <p id="drawer-open-help-<?= $drawerId ?>"><?= esc($t('opening_hint')) ?></p>
                                        <button class="cd-btn pw-btn" type="submit"><?= esc($t('open')) ?></button>
                                    </form>
                                </details>
                            <?php endif; ?>
                            <?php if ($manager): ?>
                                <details class="cd-task" <?= $failedForm === 'saved' && $retryId === $drawerId ? 'open' : '' ?>>
                                    <summary class="cd-settings pw-link" title="<?= esc($t('configure'), 'attr') ?>">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true">
                                            <path d="M3 6h3m4 0h11M3 12h11m4 0h3M3 18h4m4 0h10"/>
                                            <circle cx="8" cy="6" r="2"/><circle cx="16" cy="12" r="2"/><circle cx="9" cy="18" r="2"/>
                                        </svg>
                                        <span class="sr-only"><?= esc($t('configure')) ?> · <?= esc($drawer['name']) ?></span>
                                    </summary>
                                    <form method="post" action="<?= esc($path('/configure'), 'attr') ?>">
                                        <h2><?= esc($t('configure')) ?> · <?= esc($drawer['name']) ?></h2>
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="drawer_id" value="<?= $drawerId ?>">
                                        <?php $drawerFields($drawer); ?>
                                    </form>
                                </details>
                            <?php endif; ?>
                        </div>
                        <?php if ($active && substr((string) $drawer['opened_at'], 0, 10) < date('Y-m-d')): ?>
                            <p class="cd-warn"><?= esc($t('previous_day')) ?></p>
                        <?php endif; ?>
                        <?php if ($manager && (!empty($drawer['sale_default']) || !empty($drawer['withdraw_default']))): ?>
                            <div class="cd-defaults">
                                <small><?= esc($t('defaults')) ?></small>
                                <?php if (!empty($drawer['sale_default'])): ?><span><?= esc($t('default_sale')) ?></span><?php endif; ?>
                                <?php if (!empty($drawer['withdraw_default'])): ?>
                                    <span><?= esc($t('default_withdraw')) ?></span>
                                    <?php if ($active): ?>
                                        <a class="cd-link pw-link" href="<?= esc($path('?shift=' . (int) $drawer['shift_id'] . '&action=withdraw#drawer-movement'), 'attr') ?>"><?= esc($t('withdraw_default_action')) ?></a>
                                    <?php else: ?>
                                        <small><?= esc($t('withdraw_default_closed')) ?></small>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
            <?php if ($manager && !array_filter($drawers, static fn (array $item): bool => !empty($item['withdraw_default']))): ?>
                <p class="cd-warn"><?= esc($t('withdraw_default_missing')) ?></p>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
    <p hidden role="status" data-empty><?= esc($t('no_results')) ?></p>
</main>
<?= view('partial/footer') ?>
