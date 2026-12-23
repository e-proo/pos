<?= view('partial/header') ?>
<?= view('partial/pos_workspace_styles') ?>
<link rel="stylesheet" href="<?= esc(base_url('css/pos-people.css'), 'attr') ?>">
<?php
use App\Libraries\CustomerActivityReport;

$label = static fn (string $key): string => esc(lang('CustomerActivity.' . $key));
$url = site_url('customers/activity/' . $customerId);
$link = static fn (array $changes): string => esc($url . '?' . http_build_query(array_merge(['kind' => $kind, 'type' => $type, 'channel' => $channel, 'from' => $from, 'to' => $to, 'search' => $search, 'page' => $page], $changes)), 'attr');
?>
<section class="pos-workspace pos-people people-profile customer-report" aria-labelledby="activity-heading">
    <header class="pw-head"><div>
        <?php if (!$print): ?>
            <a class="pw-link report-controls" href="<?= esc(site_url('customers/profile/' . $customerId), 'attr') ?>"><?= esc(lang('CustomerProfile.title')) ?></a>
        <?php endif ?>
        <p class="people-profile-kicker"><?= $label('report_for') ?> · <bdi><?= esc(trim($customer->first_name . ' ' . $customer->last_name)) ?> · #<?= (int) $customerId ?></bdi></p>
        <h1 id="activity-heading"><?= $label($kind) ?></h1>
        <p><?= $label($kind . '_basis') ?></p>
        <?php if ($print || $kind === 'aging'): ?>
            <p><bdi><?= esc($currency) ?></bdi>
                <?php if ($kind === 'aging'): ?>
                    · <?= $label('as_of') ?> <bdi><?= esc($today) ?></bdi>
                <?php elseif ($from !== '' || $to !== ''): ?>
                    · <bdi><?= esc(($from ?: '—') . ' – ' . ($to ?: '—')) ?></bdi>
                <?php endif ?>
            </p>
        <?php endif ?>
        <?php if ($print && $kind !== 'aging'): ?>
            <p><?= $label('report_filter') ?>: <?= $label($kind === 'collections' ? $channel : $type) ?>
                <?php if ($search !== ''): ?> · <?= $label('reference') ?>: <bdi><?= esc($search) ?></bdi><?php endif ?>
            </p>
        <?php endif ?>
    </div>
    <div class="pw-actions report-controls">
        <?php if ($print): ?>
            <button type="button" class="pw-btn btn btn-primary" id="print-statement"><?= $label('print_now') ?></button>
            <a class="pw-btn btn btn-default" href="<?= $link(['page' => 1]) ?>"><?= $label('report') ?></a>
        <?php else: ?>
            <a class="pw-btn btn btn-default" href="<?= $link(['page' => 1, 'format' => 'print']) ?>"><?= $label('print') ?></a>
            <?php if ($xlsxEnabled): ?><a class="pw-btn btn btn-default" href="<?= $link(['page' => 1, 'format' => 'xlsx']) ?>"><?= $label('xlsx') ?></a><?php endif ?>
            <?php if ($csvEnabled): ?><a class="pw-btn btn btn-default" href="<?= $link(['page' => 1, 'format' => 'csv']) ?>"><?= $label('csv') ?></a><?php endif ?>
            <a class="pw-btn btn btn-default" href="<?= esc(site_url('customers'), 'attr') ?>"><?= $label('choose_customer') ?></a>
        <?php endif ?>
    </div></header>
    <?php if (!$print): ?>
        <?= view('customers/workspace_nav', ['section' => $kind, 'customerId' => $customerId, 'from' => $from, 'to' => $to]) ?>
        <div class="pw-actions report-controls">
            <a class="pw-link" href="<?= esc(site_url('customers/statementPrint/' . $customerId) . '?items=1&' . http_build_query(['from' => $from, 'to' => $to]), 'attr') ?>"><?= esc(lang('AccountPayment.details')) ?></a>
        </div>
    <?php endif ?>
    <?php if ($kind === 'aging'): ?>
        <dl class="people-kpis">
            <?php foreach (CustomerActivityReport::aging($history['rows'][0] ?? []) as $key => $value): ?>
                <div class="pw-panel" data-aging="<?= esc($key, 'attr') ?>"><dt><?= esc(lang('ReceivableAging.' . $key)) ?></dt><dd><bdi><?= esc(to_currency($value)) ?></bdi></dd></div>
            <?php endforeach ?>
        </dl>
    <?php else: ?>
    <?php if (!$print): ?>
    <form method="get" action="<?= esc($url, 'attr') ?>" class="pw-panel people-activity-filter report-controls">
        <input type="hidden" name="kind" value="<?= esc($kind, 'attr') ?>">
        <div class="pw-actions activity-period">
            <?php foreach (['week' => date('Y-m-d', strtotime('-6 days')), 'month' => date('Y-m-01')] as $shortcut => $start): ?>
                <a class="pw-link" href="<?= $link(['from' => $start, 'to' => $today, 'page' => 1]) ?>"><?= esc(lang('CustomerExperience.' . $shortcut)) ?></a>
            <?php endforeach ?>
        </div>
        <label><?= $label('from') ?><input class="form-control" type="date" name="from" value="<?= esc($from, 'attr') ?>"></label>
        <label><?= $label('to') ?><input class="form-control" type="date" name="to" value="<?= esc($to, 'attr') ?>"></label>
        <label><?= $label('reference') ?><input class="form-control" type="search" name="search" maxlength="100" value="<?= esc($search, 'attr') ?>"></label>
        <?php if ($kind === 'sales'): ?>
            <label><?= $label('sale_type') ?><select class="form-control" name="type">
                <?php foreach (['all', 'paid', 'credit', 'mixed'] as $option): ?>
                    <option value="<?= $option ?>" <?= $type === $option ? 'selected' : '' ?>><?= $label($option) ?></option>
                <?php endforeach ?>
            </select></label>
        <?php elseif ($kind === 'collections'): ?>
            <label><?= $label('channel') ?><select class="form-control" name="channel">
                <?php foreach (['all', 'cash', 'bank'] as $option): ?>
                    <option value="<?= $option ?>" <?= $channel === $option ? 'selected' : '' ?>><?= $label($option) ?></option>
                <?php endforeach ?>
            </select></label>
        <?php endif ?>
        <button class="pw-btn btn btn-primary" type="submit"><?= $label('filter') ?></button>
        <a class="pw-btn btn btn-default" href="<?= esc($url . '?kind=' . $kind, 'attr') ?>"><?= $label('reset') ?></a>
    </form>
    <script>
        (() => {
            const form = document.querySelector('.people-activity-filter');
            const {from, to} = form.elements;
            const constrainPeriod = () => {
                to.min = from.value;
                from.max = to.value;
            };
            form.addEventListener('input', constrainPeriod);
            constrainPeriod();
        })();
    </script>
    <?php endif ?>
    <dl class="people-kpis">
        <?php foreach ($history['summary'] as $key => $value): ?>
            <div class="pw-panel" data-report-total="<?= esc($key, 'attr') ?>"><dt><?= $label($key) ?></dt><dd><bdi><?= esc(in_array($key, ['count', 'unknown_returns'], true) ? (string) $value : ($value === null ? '—' : to_currency($value))) ?></bdi></dd></div>
        <?php endforeach ?>
    </dl>
    <section class="pw-panel">
        <h2><?= $label($kind) ?></h2>
        <?php if (!$history['rows']): ?><p role="status"><?= $label('empty') ?></p><?php endif ?>
        <div class="people-activity-list">
            <?php foreach ($history['rows'] as $entry): ?>
                <article class="people-activity-entry" data-document="<?= (int) $entry['id'] ?>">
                    <div class="report-line-head">
                        <div><strong><bdi>#<?= (int) $entry['id'] ?></bdi></strong>
                            <?php if (isset($entry['reference']) && $entry['reference'] !== ''): ?><p><bdi><?= esc($entry['reference']) ?></bdi></p><?php endif ?>
                        </div>
                        <div><span><?= $label('date') ?></span><bdi><?= esc($entry['occurred_at']) ?></bdi></div>
                        <?php $amountField = ['sales' => 'original_due', 'collections' => 'amount', 'returns' => 'debt_credit'][$kind]; ?>
                        <div><span><?= $label($amountField) ?></span><strong><bdi><?= esc(isset($entry[$amountField]) ? to_currency($entry[$amountField]) : '—') ?></bdi></strong></div>
                    <?php if ($kind === 'collections'): ?>
                        <div><span><?= $label('channel') ?></span><bdi><?= $label($entry['channel'] ?? 'unknown') ?></bdi></div>
                        <?php if (!empty($entry['reference_code'])): ?><div><span><?= $label('reference_code') ?></span><bdi><?= esc($entry['reference_code']) ?></bdi></div><?php endif ?>
                    <?php elseif ($kind === 'sales'): ?>
                        <div><span><?= $label('sale_type') ?></span><?= $label($entry['payment_class']) ?></div>
                    <?php endif ?>
                    </div>
                    <?php if ($kind === 'sales' || $kind === 'returns'): ?>
                        <dl class="people-profile-details">
                            <?php foreach ($kind === 'sales' ? ['invoice_total', 'paid_at_sale', 'collected', 'remaining'] : ['return_total', 'cash_refunded', 'refund_channel', 'refund_reference', 'original_sale_id', 'original_reference'] as $field): ?>
                                <div><dt><?= $label($field) ?></dt><dd><bdi><?= esc(!isset($entry[$field]) ? '—' : ($field === 'refund_channel' ? $label($entry[$field]) :
                                    (in_array($field, ['original_sale_id', 'original_reference', 'refund_reference'], true) ? (string)$entry[$field] : to_currency($entry[$field])))) ?></bdi></dd></div>
                            <?php endforeach ?>
                        </dl>
                    <?php endif ?>
                    <?php if (!$print && $canDocument): ?>
                        <div class="pw-actions report-controls">
                            <a class="pw-btn btn btn-default" href="<?= esc(site_url(($kind === 'collections' ? 'collections/receipt/' : 'sales/receipt/') . (int) $entry['id']), 'attr') ?>"><?= $label('document') ?></a>
                            <?php if ($kind === 'returns' && isset($entry['original_sale_id'])): ?>
                                <a class="pw-btn btn btn-default" href="<?= esc(site_url('sales/receipt/' . (int) $entry['original_sale_id']), 'attr') ?>"><?= $label('original_document') ?></a>
                            <?php endif ?>
                        </div>
                    <?php endif ?>
                </article>
            <?php endforeach ?>
        </div>
        <?php if (!$print): ?>
        <nav class="pw-actions report-controls" aria-label="<?= $label('history') ?>">
            <?php if ($page > 1): ?><a class="pw-btn btn btn-default" href="<?= $link(['page' => $page - 1]) ?>"><?= $label('previous') ?></a><?php endif ?>
            <span><?= $label('page') ?> <?= $page ?></span>
            <?php if ($history['more'] && $page < 10000): ?><a class="pw-btn btn btn-default" href="<?= $link(['page' => $page + 1]) ?>"><?= $label('next') ?></a><?php endif ?>
        </nav>
        <?php endif ?>
    </section>
    <?php endif ?>
</section>
<?php if ($print): ?>
<?= view('customers/statement_pdf_dialog', [
    'pdfDataUrl'=>site_url('customers/statementPrint/'.$customerId).'?'.http_build_query(
        $periodOptions+$activityOptions+['type'=>$type,'channel'=>$channel,'search'=>$search,'format'=>'pdf-data']
    ), 'itemized'=>false,'reportScope'=>true,
]) ?>
<script src="<?= esc(base_url('js/pos-statement-pdf.js'), 'attr') ?>" defer></script>
<?php endif ?>
<?= view('partial/footer') ?>
