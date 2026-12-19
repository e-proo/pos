<?php

/** @var array $fx */
/** @var object $item */
/** @var array $config */

$source = $fx['source'];
$currencyLabels = ['SAR' => 'SAR', 'USD' => 'USD'];
$numberLocale = str_replace('_', '-', $config['number_locale']);
?>
<?php if ($source !== null && !$source['item_card']): ?>
    <div class="form-group form-group-sm">
        <div class="col-xs-8 col-xs-offset-3">
            <?php if (isset($currencyLabels[$source['currency_code']])): ?>
                <p>
                    <?= esc(lang('FxRetail.replacement')) ?>:
                    <bdi><?= esc(\App\Libraries\FxRetailMath::visible($source['source_cost'])) ?> <?= esc($source['currency_code']) ?></bdi>
                </p>
            <?php endif; ?>
            <p class="help-block">
                <?= esc(lang('FxRetail.item_source_locked')) ?>
                <?= anchor('fx-retail?q=' . rawurlencode((string) $item->name), esc(lang('FxRetail.title'))) ?>
            </p>
        </div>
    </div>
<?php else: ?>
    <div class="form-group form-group-sm" data-fx-card
         data-rate-sar="<?= esc($fx['rates']['SAR'] ?? '', 'attr') ?>"
         data-rate-usd="<?= esc($fx['rates']['USD'] ?? '', 'attr') ?>"
         data-number-locale="<?= esc($numberLocale, 'attr') ?>"
         data-pack="<?= esc((string) $item->qty_per_pack, 'attr') ?>"
         data-stock-type="<?= HAS_STOCK ?>" data-item-type="<?= ITEM ?>"
         data-equal="<?= esc(lang('FxRetail.item_card_yer_equal'), 'attr') ?>"
         data-different="<?= esc(lang('FxRetail.item_card_yer_different'), 'attr') ?>"
         data-preview="<?= esc(lang('FxRetail.item_card_yer_only'), 'attr') ?>"
         data-missing="<?= esc(lang('FxRetail.missing_rate'), 'attr') ?>"
         data-invalid="<?= esc(lang('FxRetail.item_card_invalid'), 'attr') ?>">
        <label for="fx_card_cost" class="control-label col-xs-3"><?= esc(lang('FxRetail.item_card_cost')) ?></label>
        <div class="col-xs-8">
            <div class="row">
                <div class="col-xs-7">
                    <input class="form-control input-sm" id="fx_card_cost" name="fx_card_cost" inputmode="decimal" dir="ltr"
                           aria-describedby="fx_card_help fx_card_result" maxlength="24"
                           value="<?= esc(\App\Libraries\FxRetailMath::visible($source['source_cost'] ?? ''), 'attr') ?>">
                </div>
                <div class="col-xs-5">
                    <?= form_dropdown('fx_card_currency', $currencyLabels, $source['currency_code'] ?? 'SAR', [
                        'id' => 'fx_card_currency', 'aria-label' => lang('FxRetail.currency'), 'class' => 'form-control input-sm',
                    ]) ?>
                </div>
            </div>
            <input type="hidden" id="fx_card_revision" name="fx_card_revision" value="<?= (int) ($source['revision'] ?? 0) ?>">
            <p id="fx_card_help" class="help-block"><?= esc(lang('FxRetail.item_card_cost_help')) ?></p>
            <?php if ($source !== null): ?>
                <p id="fx_card_kept" class="help-block"><?= esc(lang('FxRetail.item_card_kept')) ?></p>
            <?php endif; ?>
            <output class="help-block" id="fx_card_result" for="fx_card_cost fx_card_currency cost_price qty_per_pack" role="status" aria-live="polite"></output>
        </div>
    </div>
    <script>
        (() => {
            const group = document.querySelector('#item_form [data-fx-card]');
            if (!group) return;
            const form = group.closest('form');
            const input = group.querySelector('#fx_card_cost');
            const currency = group.querySelector('#fx_card_currency');
            const result = group.querySelector('#fx_card_result');
            const local = form.querySelector('#cost_price');
            let locale;
            try {
                locale = new Intl.NumberFormat(group.dataset.numberLocale, {maximumFractionDigits: 4});
            } catch {
                locale = new Intl.NumberFormat(undefined, {maximumFractionDigits: 4});
            }
            const parts = locale.formatToParts(1234.5);
            const decimal = parts.find(({type}) => type === 'decimal')?.value || '.';
            const thousands = parts.find(({type}) => type === 'group')?.value;
            const digits = (value) => value.replace(/[٠-٩]/g, (digit) => String(digit.charCodeAt(0) - 0x660));
            const factor = 100000000n;
            const scaled = (value) => {
                const normalized = digits(value.trim()).replace('٫', '.');
                if (!/^\d{1,12}(?:\.\d{1,8})?$/.test(normalized)) return null;
                const [whole, fraction = ''] = normalized.split('.');
                return BigInt(whole) * factor + BigInt(fraction.padEnd(8, '0'));
            };
            const localScaled = (value) => {
                if (thousands && thousands !== decimal) value = value.split(thousands).join('');
                return scaled(value.replace(decimal, '.'));
            };
            const format = (fourPlaces) => locale.format(Number(fourPlaces) / 10000);
            const fourPlaces = (left, right) => (left * right + 500000000000n) / 1000000000000n;
            const refresh = () => {
                const type = form.querySelector('[name="item_type"]:checked');
                const stock = form.querySelector('[name="stock_type"]:checked');
                group.hidden = Boolean((type && type.value !== group.dataset.itemType)
                    || (stock && stock.value !== group.dataset.stockType));
                input.disabled = currency.disabled = group.hidden;
                if (group.hidden || !input.value.trim()) {
                    result.textContent = '';
                    return;
                }

                const amount = scaled(input.value);
                const rate = scaled(group.dataset[currency.value === 'USD' ? 'rateUsd' : 'rateSar'] || '');
                if (!amount || !rate) {
                    result.textContent = amount ? group.dataset.missing : group.dataset.invalid;
                    return;
                }

                const proposed = fourPlaces(amount, rate);
                const current = localScaled(local.value);
                const pack = form.querySelector('#qty_per_pack');
                const units = pack ? localScaled(pack.value) : scaled(group.dataset.pack);
                if (current === null || !units) {
                    result.textContent = group.dataset.preview.replace('{cost}', format(proposed));
                    return;
                }
                const comparison = fourPlaces(current, units);
                result.textContent = (comparison === proposed ? group.dataset.equal : group.dataset.different)
                    .replace('{cost}', format(proposed))
                    .replace('{current}', format(comparison));
            };
            form.addEventListener('input', refresh);
            form.addEventListener('change', refresh);
            refresh();
        })();
    </script>
<?php endif; ?>
