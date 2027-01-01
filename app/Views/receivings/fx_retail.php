<?php
use App\Libraries\FxRetailMath;

$t            = static fn (string $name): string => esc(lang('FxRetail.' . $name));
$money        = static fn (string $value): string => '<bdi>' . esc(FxRetailMath::visible($value)) . ' YER</bdi>';
$unit         = static fn (array $row): string => esc($row['name']) . ' · <bdi>#' . (int) $row['item_id'] . ' ' . esc($row['sku'] ?? $row['item_number'] ?? '') . '</bdi> ' . esc($row['unit'] ?? $row['pack_name'] ?? '');
$label        = static fn (string $key): string => esc(lang('ReceivingUi.' . $key));
$amount       = static fn (string $value): array => ['sort' => $value, 'html' => $money($value)];
$itemLabel    = esc(lang('Items.name'));
$actionsLabel = esc(lang('ReceivingUi.table_actions'));
?>
<?= view('partial/header') ?>
<?= view('receivings/workspace_styles') ?>
<link rel="stylesheet" href="<?= esc(base_url('css/pos-fx-cost-dialog.css'), 'attr') ?>">
<section class="pos-stock-page recv-workspace pos-workspace" data-pos-cards="<?= esc(lang('ReceivingUi.sort'), 'attr') ?>" aria-labelledby="fx-retail-title">
<?= view('receivings/workspace_heading', ['headingId' => 'fx-retail-title', 'sectionKey' => 'pricing', 'heading' => $t('title'),
    'intro'                                           => $t('scope'), 'backPath' => 'receivings']) ?>
<div class="recv-local-bar">
<?= view('receivings/fx_retail_nav', ['tab' => $tab], ['saveData' => false]) ?>
<div class="recv-fx-toolbar print_hide">
    <button class="btn btn-primary pw-btn" id="fx-add-source" type="button" aria-haspopup="dialog" aria-controls="fx-cost-source"><?= $t('add_source') ?></button>
</div>
</div>
<?php if ($saved): ?><p class="alert alert-success print_hide" role="status"><?= $t('saved') ?></p><?php endif ?>
<?php if ($error && !$openSource): ?><p class="alert alert-danger" role="alert"><?= $t($error) ?></p><?php endif ?>
<?php if ($batch): ?>
<section class="pos-stock-module pw-panel" id="fx-printed-batch">
<h2><?= $t('batch') ?> #<?= (int) $batch['batch_id'] ?></h2>
<p><bdi><?= esc($batch['recorded_at']) ?> UTC</bdi></p>
<?php if ($batch['reason']): ?><p><?= $t('reason') ?>: <?= esc($batch['reason']) ?></p><?php endif ?>
<?= view('partial/pos_data_table', [
    'id'      => 'fx-batch-lines', 'mode' => 'style',
    'headers' => ['item' => $itemLabel, 'old' => $t('price'), 'new' => $t('new')],
    'rows'    => array_map(static fn (array $line): array => [
        'item' => $unit($line), 'old' => $amount($line['old_price']), 'new' => $amount($line['new_price']),
    ], $batch['lines']),
], ['saveData' => false]) ?>
<?= view('partial/financial_print_dialog', [
    'pdfDataUrl' => site_url('fx-retail/batch/' . (int) $batch['batch_id']) . '?format=pdf-data', 'filename' => 'fx-price-batch-' . (int) $batch['batch_id'] . '.pdf',
], ['saveData' => false]) ?>
<?php if ($batch['reversed']): ?><p class="print_hide"><?= $t('reversed') ?></p>
<?php elseif ($batch['reverses_batch_id'] === null): ?>
<details class="pw-disclosure pw-danger print_hide">
<summary><?= $t('reverse') ?></summary>
<?= form_open('fx-retail/reverse/' . (int) $batch['batch_id'], ['class' => 'pos-stock-form pw-fields print_hide', 'id' => 'fx-reverse-form']) ?>
<?= form_hidden('request_key', $batch_key) ?>
<label for="fx-reason"><?= $t('reason') ?></label>
<input id="fx-reason" class="form-control" name="reason" minlength="2" maxlength="160" required>
<button type="submit" class="btn btn-default pw-btn pw-secondary"><?= $t('reverse') ?></button>
<?= form_close() ?>
</details>
<?php endif ?>
</section>
<?php endif ?>
<div class="print_hide">
<?php if ($showQueue): ?>
<section class="pos-stock-module pw-panel" id="fx-proposals" aria-labelledby="fx-proposals-title">
    <h2 id="fx-proposals-title"><?= $t('automatic_proposals') ?></h2>
    <p><?= $t('automatic_help') ?></p>
    <nav class="pos-stock-actions" aria-label="<?= $t('automatic_proposals') ?>">
        <?php foreach (['', 'SAR', 'USD'] as $code): ?>
            <?= anchor('fx-retail' . ($code === '' ? '' : '?currency=' . $code) . '#fx-proposals',
                $code === '' ? $t('all_currencies') : $code,
                ['class'           => 'btn ' . (($queueCurrency ?? '') === $code ? 'btn-primary pw-btn' : 'btn-default pw-btn pw-secondary'),
                    'aria-current' => ($queueCurrency ?? '') === $code ? 'true' : 'false']) ?>
        <?php endforeach ?>
    </nav>
    <?php if (!$preview): ?><p class="recv-empty"><?= $t('no_proposals') ?></p><?php endif ?>
    <?php if ($queueNext): ?>
        <?= anchor('fx-retail?queue_after=' . (int) $queueNext . ($queueCurrency ? '&currency=' . $queueCurrency : '') . '#fx-proposals',
            $t('next'), ['class' => 'btn btn-default pw-btn pw-secondary']) ?>
    <?php endif ?>
</section>
<?php endif ?>
<?php if ($preview): ?>
<style>
    #fx-review-table > :is(thead, tbody) > tr > :is(th, td) {
        padding: .4rem .55rem;
        vertical-align: middle;
    }
    @media (min-width: 768px) {
        /* Never let a ready checkmark set the width of the entire status column.
           Blocked rows need enough room for a readable label, too. */
        #fx-review-table th[data-pos-field="status"],
        #fx-review-table td:nth-child(2) {
            min-inline-size: 142px;
            inline-size: 142px;
            text-align: start;
        }
        #fx-review-table th[data-pos-field="actions"],
        #fx-review-table td:last-child {
            min-inline-size: 72px;
            inline-size: 72px;
            text-align: center;
        }
        #fx-review-table > :is(thead, tbody) > tr > :is(th, td) {
            overflow-wrap: normal;
            word-break: normal;
        }
        #fx-review-table td:first-child { overflow-wrap: anywhere; }
    }
    #fx-review-table .fx-review-status--ready {
        display: inline-grid;
        place-items: center;
        inline-size: 21px;
        block-size: 21px;
        border-radius: .28rem;
        color: #fff;
        background: #166534;
        font-weight: 700;
        line-height: 1;
    }
    #fx-review-table .fx-review-status {
        display: block;
        max-inline-size: 100%;
        min-inline-size: 0;
        text-align: start;
        overflow-wrap: normal;
        word-break: normal;
    }
    #fx-review-table .fx-review-status summary {
        display: flex;
        align-items: center;
        gap: .25rem;
        min-block-size: 44px;
        color: #74521b;
        font-weight: 700;
        font-size: .92em;
        cursor: pointer;
        list-style: none;
    }
    #fx-review-table .fx-review-status summary::-webkit-details-marker { display: none; }
    #fx-review-table .fx-review-status summary::after {
        content: "▾";
        flex: none;
        margin-inline-start: auto;
    }
    #fx-review-table .fx-review-status[open] summary::after { content: "▴"; }
    #fx-review-table .fx-review-status a { display: inline-block; min-block-size: 32px; text-decoration: underline; }
    #fx-review-table .fx-review-status p {
        margin: .15rem 0 .3rem;
        color: #51665f;
        font-size: .86em;
        line-height: 1.5;
    }
    #fx-review-table .fx-review-source {
        display: block;
        font-size: .86em;
        color: #416252;
        white-space: normal;
        overflow-wrap: normal;
        word-break: normal;
    }
    #fx-review-table .fx-review-trigger {
        display: inline-grid;
        place-items: center;
        inline-size: 32px;
        block-size: 32px;
        padding: 0;
        border: 1px solid #b6cbc2;
        border-radius: .4rem;
        background: #f3f8f5;
        color: #163e32;
        line-height: 1;
        font-size: 16px;
        cursor: pointer;
    }
    #fx-review-table .fx-review-trigger:is([data-picked], :hover, :focus-visible) {
        background: #e0f2e8;
        border-color: #166534;
    }
    #fx-review-table .fx-review-trigger[data-picked] { box-shadow: inset 0 -3px #166534; }
    #fx-review-table bdi { white-space: nowrap; }
    #fx-review-table .fx-review-popover {
        position: fixed;
        inset: auto;
        top: var(--fx-menu-top, 0px);
        left: var(--fx-menu-left, 8px);
        margin: 0;
        box-sizing: border-box;
        inline-size: min(304px, calc(100vw - 16px));
        max-block-size: var(--fx-menu-height, 75vh);
        overflow: auto;
        overscroll-behavior: contain;
        padding: 10px 12px;
        border: 1px solid #b6cbc2;
        border-radius: .65rem;
        color: #163e32;
        background: #fff;
        box-shadow: 0 8px 28px rgb(21 56 44 / .2);
        text-align: start;
        white-space: normal;
        overflow-wrap: anywhere;
    }
    #fx-review-table .fx-review-popover bdi { white-space: normal; }
    #fx-review-table .fx-review-popover label { display: block; margin-bottom: .35rem; }
    #fx-review-table .fx-review-options { display: grid; gap: 2px; }
    #fx-review-table .fx-review-options button {
        padding: 5px 8px;
        border: 1px solid transparent;
        border-radius: 5px;
        background: transparent;
        color: inherit;
        text-align: start;
        white-space: normal;
    }
    #fx-review-table .fx-review-options button:is(:hover, :focus-visible, [aria-pressed="true"]) {
        background: #e0f2e8;
        border-color: #b6cbc2;
    }
    #fx-review-table .fx-review-popover details { margin-top: .55rem; }
    #fx-review-table .fx-review-popover summary { cursor: pointer; }
    #fx-review-table .fx-review-popover p { margin: .35rem 0; }
    #fx-review-table .fx-review-custom { margin-top: .55rem; }
    #fx-review-table .fx-review-custom[hidden] { display: none; }
</style>
<section class="pos-stock-module pw-panel" aria-labelledby="fx-review">
<h2 id="fx-review"><?= $t('preview') ?> · <bdi><?= (int) $preview['step'] ?> YER</bdi></h2>
<?php if (!$preview['enabled']): ?><p class="alert alert-info"><?= $t('disabled') ?></p><?php endif ?>
<?= form_open('fx-retail/approve', ['class' => 'recv-price-review', 'id' => 'fx-approve-form']) ?>
<?= form_hidden('request_key', $preview['key']) ?>
<?php
    $hasChoices = false;
    $reviewRows = [];

    foreach ($preview['lines'] as $row):
        $ready      = $row['status'] === 'ready';
        $hasChoices = $hasChoices || $ready;
        $c          = $ready ? $row['calculation'] : null;
        $statusText = match ($row['status']) {
            'source_unit_changed'                        => $t('source_unit_changed_short'),
            'invoice_unavailable', 'excluded', 'invalid' => $t('review_required'),
            default                                      => $t($row['status']),
        };
        $sourceLink = $row['status'] === 'source_unit_changed'
            ? '<a href="' . esc(site_url('fx-retail') . '?' . http_build_query(['tab' => 'sources', 'q' => $row['sku'] ?: $row['name']]), 'attr')
                . '">' . $t('review_cost_source') . '</a>' : '';
        $line = [
            'item'   => $unit($row),
            'status' => ['sort' => $t($row['status']), 'html' => $ready
                ? '<span class="fx-review-status--ready" title="' . esc(lang('FxRetail.ready'), 'attr') . '"><span aria-hidden="true">✓</span><span class="sr-only">' . $t('ready') . '</span></span>'
                : ($statusText === $t($row['status'])
                    ? '<span class="fx-review-status">' . $statusText . '</span>'
                    : '<details class="fx-review-status"><summary>' . $statusText . '</summary><p>'
                        . $t($row['status']) . '</p>' . $sourceLink . '</details>')],
            'old' => $amount($row['old_price']),
        ];
        if ($ready):
            $difference    = bcsub($c['safe'], $row['old_price'], 2);
            $percent       = bccomp($row['old_price'], '0', 2) > 0 ? bcdiv(bcmul($difference, '100', 4), $row['old_price'], 2) : null;
            $sign          = bccomp($difference, '0', 2) > 0 ? '+' : '';
            $line['delta'] = ['sort' => $difference, 'html' => '<bdi>' . $sign . esc(FxRetailMath::visible($difference))
                . ' YER' . ($percent === null ? '' : ' · ' . $sign . esc(FxRetailMath::visible($percent)) . '%') . '</bdi>'];
            $line['cost'] = ['sort' => $c['replacement'], 'html' => $money($c['replacement'])
                . '<small class="fx-review-source"><bdi>' . esc(FxRetailMath::visible($row['source']['source_cost']))
                . ' ' . esc($row['source']['currency_code']) . ' × ' . esc(FxRetailMath::visible($row['rate']['yer_per_unit']))
                . '</bdi></small>'];
            $line['nearest'] = ['sort' => $c['nearest'], 'html' => $money($c['nearest'])
                . '<small class="pos-table-unit">' . $t('gain') . ': ' . $money($c['nearest_margin']) . '</small>'
                . ($c['nearest_eligible'] ? '' : ' <span class="text-danger" title="' . esc(lang('FxRetail.below_target'), 'attr')
                    . '"><span aria-hidden="true">⚠</span><span class="sr-only">' . $t('below_target') . '</span></span>')];
            $line['safe'] = ['sort' => $c['safe'], 'html' => $money($c['safe'])
                . '<small class="pos-table-unit">' . $t('gain') . ': ' . $money($c['safe_margin']) . '</small>'];
            ob_start();
            ?>
        <button type="button" class="fx-review-trigger" popovertarget="fx-action-<?= (int) $row['item_id'] ?>"
                aria-label="<?= esc(lang('ReceivingUi.table_actions') . ': ' . $row['name'], 'attr') ?>"
                title="<?= esc(lang('ReceivingUi.table_actions'), 'attr') ?>"><span aria-hidden="true">☰</span></button>
        <div class="fx-review-popover" id="fx-action-<?= (int) $row['item_id'] ?>" popover="auto">
            <?php if ($preview['enabled']): ?>
                <label class="fx-review-select-label" for="fx-choice-<?= (int) $row['item_id'] ?>"><?= $t('select') ?></label>
                <select class="form-control" name="choice[<?= (int) $row['item_id'] ?>]" id="fx-choice-<?= (int) $row['item_id'] ?>">
                    <option value="skip"><?= $t('skip') ?></option>
                    <?php if ($c['nearest_eligible']): ?><option value="nearest"><?= $t('nearest') ?> · <?= esc(FxRetailMath::visible($c['nearest'])) ?> YER</option><?php endif ?>
                    <option value="safe"><?= $t('safe') ?> · <?= esc(FxRetailMath::visible($c['safe'])) ?> YER</option>
                    <option value="custom"><?= $t('custom_price') ?></option>
                </select>
                <div class="fx-review-custom" hidden>
                    <label for="fx-custom-<?= (int) $row['item_id'] ?>"><?= $t('manual_value') ?></label>
                    <input class="form-control" type="text" dir="ltr" inputmode="decimal" maxlength="16"
                        id="fx-custom-<?= (int) $row['item_id'] ?>" name="custom_price[<?= (int) $row['item_id'] ?>]" autocomplete="off">
                    <small><?= $t('custom_warning') ?></small>
                </div>
            <?php endif ?>
            <details>
                <summary><?= esc(lang('ReceivingUi.rate_details')) ?></summary>
                <p><?= $t('reference') ?>: <?= esc($row['source']['source_reference']) ?> · <bdi><?= esc($row['source']['source_cost']) ?> <?= esc($row['source']['currency_code']) ?></bdi></p>
                <p><bdi>1 <?= esc($row['rate']['currency_code']) ?> = <?= esc($row['rate']['yer_per_unit']) ?> YER</bdi> · <?= esc($row['rate']['source_reference']) ?> · <bdi><?= esc($row['rate']['effective_at']) ?> UTC</bdi></p>
                <p><?= $t('before') ?>: <?= $money($c['raw']) ?></p>
                <?php if (!$c['nearest_eligible']): ?><p class="text-danger"><?= $t('below_target') ?></p><?php endif ?>
            </details>
        </div>
<?php
                    $line['actions'] = ob_get_clean();
        endif;
        $reviewRows[] = $line;
    endforeach;
    echo view('partial/pos_data_table', [
        'id'      => 'fx-review-table', 'labelledBy' => 'fx-review',
        'headers' => ['item' => $itemLabel, 'status' => $label('table_status'), 'old' => $t('price'), 'cost' => $t('replacement'),
            'nearest'        => $t('nearest'), 'safe' => $t('safe'), 'delta' => $t('safe_delta'), 'actions' => $actionsLabel],
        'essential' => ['status'],
        'rows'      => $reviewRows,
    ], ['saveData' => false]);
    ?>
<?php if ($preview['enabled'] && $hasChoices): ?><div class="recv-price-actions"><button class="btn btn-primary pw-btn" type="submit"><?= $t('approve') ?></button></div><?php endif ?>
<?= form_close() ?>
</section>
<script>
(() => {
    const table = document.getElementById('fx-review-table');
    const panels = [...table.querySelectorAll('.fx-review-popover')];
    const position = (panel) => {
        const trigger = panel.previousElementSibling;
        const rect = trigger.getBoundingClientRect();
        const viewport = table.closest('.pos-data-viewport').getBoundingClientRect();
        const width = document.documentElement.clientWidth;
        const height = document.documentElement.clientHeight;
        if (!rect.width || rect.bottom <= 0 || rect.top >= height ||
            rect.right <= Math.max(0, viewport.left) || rect.left >= Math.min(width, viewport.right)) {
            panel.hidePopover();
            return;
        }
        const edge = 8;
        const below = height - rect.bottom - edge * 2;
        const above = rect.top - edge * 2;
        const maxHeight = Math.min(height - edge * 2, panel.scrollHeight);
        const opensUp = below < maxHeight && above > below;
        const available = Math.max(0, opensUp ? above : below);
        panel.style.setProperty('--fx-menu-height', available + 'px');
        const panelWidth = panel.offsetWidth;
        const preferredLeft = getComputedStyle(trigger).direction === 'rtl' ? rect.right - panelWidth : rect.left;
        panel.style.setProperty('--fx-menu-left', Math.max(edge, Math.min(preferredLeft, width - panelWidth - edge)) + 'px');
        panel.style.setProperty('--fx-menu-top', (opensUp ? rect.top - edge - panel.offsetHeight : rect.bottom + edge) + 'px');
    };
    for (const panel of panels) {
        const trigger = panel.previousElementSibling;
        const select = panel.querySelector('select');
        if (select) {
            const choices = document.createElement('div');
            choices.className = 'fx-review-options';
            choices.setAttribute('role', 'group');
            const label = panel.querySelector('.fx-review-select-label');
            choices.setAttribute('aria-label', label.textContent);
            const buttons = Array.from(select.options, (option) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.textContent = option.textContent;
                button.addEventListener('click', () => {
                    select.value = option.value;
                    select.dispatchEvent(new Event('change', {bubbles: true}));
                    if (option.value === 'custom') {
                        panel.querySelector('.fx-review-custom input').focus({preventScroll: true});
                    } else {
                        panel.hidePopover();
                        trigger.focus({preventScroll: true});
                    }
                });
                choices.append(button);
                return button;
            });
            select.after(choices);
            select.hidden = true;
            select.style.display = 'none';
            label.hidden = true;
            label.style.display = 'none';
            const originalLabel = trigger.getAttribute('aria-label');
            const update = () => {
                panel.querySelector('.fx-review-custom').hidden = select.value !== 'custom';
                trigger.toggleAttribute('data-picked', select.value !== 'skip');
                buttons.forEach((button, index) => button.setAttribute('aria-pressed', String(index === select.selectedIndex)));
                const choice = select.options[select.selectedIndex].textContent;
                trigger.title = choice;
                trigger.setAttribute('aria-label', originalLabel + ' · ' + choice);
                if (panel.matches(':popover-open')) position(panel);
            };
            select.addEventListener('change', update);
            update();
        }
        panel.addEventListener('beforetoggle', (event) => {
            if (event.newState === 'open') requestAnimationFrame(() => {
                if (panel.matches(':popover-open')) position(panel);
            });
        });
        panel.querySelector('details').addEventListener('toggle', () => {
            if (panel.matches(':popover-open')) position(panel);
        });
    }
    const reposition = (event) => {
        const open = table.querySelector('.fx-review-popover:popover-open');
        if (open && (!(event.target instanceof Node) || !open.contains(event.target))) position(open);
    };
    if (typeof HTMLElement.prototype.showPopover === 'function') {
        window.addEventListener('scroll', reposition, true);
        window.addEventListener('resize', () => {
            const open = table.querySelector('.fx-review-popover:popover-open');
            if (open) position(open);
        });
    }
})();
</script>
<?php endif ?>

<?php if ($tab === 'attention'): ?>
<section class="pos-stock-module pw-panel" id="fx-attention" aria-labelledby="fx-attention-title">
    <h2 id="fx-attention-title"><?= $t('tracking_review') ?></h2>
    <p><?= $t('tracking_review_help') ?></p>
    <?php if (!$attention): ?><p class="recv-empty"><?= $t('no_attention') ?></p><?php else: ?>
    <?= view('partial/pos_data_table', [
            'id'      => 'fx-tracking-attention', 'labelledBy' => 'fx-attention-title', 'mode' => 'page', 'exportUrl' => site_url('fx-retail') . '?tab=attention&format=pdf-data',
            'headers' => ['item' => $itemLabel, 'reference' => $t('reference'), 'reason' => $t('attention_reason'), 'actions' => $actionsLabel],
            'rows'    => array_map(static fn (array $row): array => [
                'item'      => esc($row['name']),
                'reference' => '<bdi>' . esc($row['invoice_reference'] . ' · ' . $row['currency_code']) . '</bdi>',
                'reason'    => $t($row['reason']),
                'actions'   => '<a class="btn btn-default pw-btn pw-secondary" id="fx-attention-review-' . (int) $row['item_id']
                    . '" href="' . esc(site_url('fx-retail') . '?' . http_build_query([
                        'tab'             => 'attention', 'item' => (int) $row['item_id'], 'line' => (int) $row['line_id'],
                        'attention_after' => $attentionAfter,
                    ]), 'attr') . '" aria-haspopup="dialog">' . $t('review_source') . '</a>',
            ], $attention),
        ], ['saveData' => false]) ?>
    <?php endif ?>
    <?php if ($attentionNext): ?>
        <?= anchor('fx-retail?tab=attention&attention_after=' . (int) $attentionNext . '#fx-attention', $t('next'), ['class' => 'btn btn-default pw-btn pw-secondary']) ?>
    <?php endif ?>
</section>
<?php endif ?>

<?php if ($tab === 'sources'): ?>
<section class="pos-stock-module pw-panel" aria-labelledby="fx-candidates">
<h2 id="fx-candidates"><?= $t('sources') ?></h2>
<?php if ($sources): ?>
<p><?= esc(lang('ReceivingUi.pick_hint')) ?></p>
<?= form_open('fx-retail/preview', ['class' => 'recv-price-picker', 'id' => 'fx-preview-form']) ?>
<?php
    $candidateRows = array_map(static function (array $row) use ($amount, $t): array {
        $itemId = (int) $row['item_id'];

        return [
            'actions' => '<label class="pos-table-choice"><input type="checkbox" name="items[]" value="' . $itemId . '">'
                . '<span class="sr-only">' . $t('select') . ' ' . esc($row['name']) . '</span></label>',
            'item' => '<strong>' . esc($row['name']) . '</strong>'
                . '<small class="pos-table-unit"><bdi>#' . $itemId . '</bdi> ' . esc($row['pack_name'] ?? '') . '</small>',
            'barcode'  => empty($row['item_number']) ? '—' : '<bdi>' . esc($row['item_number']) . '</bdi>',
            'currency' => '<bdi>' . esc($row['currency_code']) . '</bdi>',
            'price'    => $amount($row['unit_price']),
        ];
    }, $sources);
    echo view('partial/pos_data_table', [
        'id'      => 'fx-candidate-table', 'labelledBy' => 'fx-candidates', 'mode' => 'page', 'essential' => ['item'], 'exportUrl' => site_url('fx-retail') . '?tab=sources&format=pdf-data',
        'headers' => ['actions' => $t('select'), 'item' => $itemLabel, 'barcode' => esc(lang('Items.item_number')),
            'currency'          => $label('currency'), 'price' => $t('price')],
        'rows' => $candidateRows,
    ], ['saveData' => false]);
    ?>
<div class="recv-price-actions">
    <button class="btn btn-primary pw-btn" type="submit"><?= $t('preview') ?></button>
    <span class="recv-price-count" hidden><?= esc(lang('ReceivingUi.picked')) ?>: <output>0</output></span>
</div>
<?= form_close() ?>
<script src="<?= esc(base_url('js/pos-receiving-prices.js'), 'attr') ?>" defer></script>
<?php else: ?><p class="recv-empty"><?= esc(lang('ReceivingUi.no_pricing')) ?></p><?php endif ?>
<nav class="pos-stock-actions recv-price-pagination" aria-label="<?= $t('sources') ?>">
    <?php if ($next): ?><?= anchor('fx-retail?tab=sources&after=' . (int) $next . '#fx-candidates', $t('next'), ['class' => 'btn btn-default pw-btn pw-secondary']) ?><?php endif ?>
    <?php if ($paged): ?><?= anchor('fx-retail?tab=sources#fx-candidates', $t('first'), ['class' => 'btn btn-default pw-btn pw-secondary']) ?><?php endif ?>
</nav>
</section>

<?php endif ?>

<?php if ($tab === 'history' && !$batch): ?>
<section class="pos-stock-module pw-panel">
<h2><?= $t('history') ?></h2>
<?php if ($recent === []): ?><p class="recv-empty"><?= $label('no_batches') ?></p><?php else: ?>
<?= view('partial/pos_data_table', [
        'id'      => 'fx-batch-history', 'mode' => 'page', 'exportUrl' => site_url('fx-retail') . '?tab=history&format=pdf-data',
        'headers' => ['batch' => $t('batch'), 'date' => esc(lang('Common.date'))],
        'rows'    => array_map(static fn (array $row): array => [
            'batch' => ['sort' => $row['batch_id'], 'html' => anchor('fx-retail/batch/' . (int) $row['batch_id'], $t('batch') . ' #' . (int) $row['batch_id'])],
            'date'  => '<time class="pos-table-date"><bdi>' . esc($row['recorded_at']) . ' UTC</bdi></time>',
        ], $recent),
    ], ['saveData' => false]) ?>
<?php endif ?>
</section>
<?php endif ?>
<?= view('receivings/fx_cost_dialog', compact('t', 'label', 'itemLabel', 'openSource', 'error', 'tab',
    'lookup', 'items', 'invoiceChoices', 'linkedItem', 'linkedInvoiceLine', 'linkedMarginKind', 'linkedMargin',
    'sourceInput', 'attentionReview', 'attentionAfter'), ['saveData' => false]) ?>
</div>
</section>
<?= view('partial/footer') ?>
