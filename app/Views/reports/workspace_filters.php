<?php
use App\Libraries\ReportWorkspace as RW;

$kind             = $report['filter'];
$p                = $workspaceParams;
$o                = $workspaceOptions;
$entity           = in_array($kind, ['customer', 'supplier', 'employee', 'discountSpecific'], true);
$hasDates         = !in_array($kind, ['none', 'inventory'], true);
$hasSale          = in_array($kind, ['sale', 'itemSale', 'discountSummary', 'customer', 'supplier', 'employee', 'discountSpecific'], true) || $kind === 'payment';
$location         = isset($o['locations']);
$hasDiscount      = in_array($kind, ['discountSpecific', 'discountSummary', 'itemSale'], true);
$selectedSale     = $p[$entity ? 3 : 2] ?? ($kind === 'itemSale' ? 'sales' : 'complete');
$selectedLocation = $p[$kind === 'inventory' ? 0 : 3] ?? 'all';
$selectedDiscount = $p[4] ?? ($kind === 'itemSale' ? 'all' : '0');
$selectedEntity   = $p[2] ?? '';
$inputDate        = static fn (string $value): string => $workspaceTime ? str_replace(' ', 'T', substr($value, 0, 19)) : substr($value, 0, 10);
$start            = $inputDate($p[0] ?? RW::dateParameter($workspaceDates[0], $workspaceTime, false));
$end              = $inputDate($p[1] ?? RW::dateParameter($workspaceDates[1], $workspaceTime, true));
$dropdown         = static function (string $id, string $label, array $opts, string $selected, bool $required = false): void {
    echo '<label class="rw-field"><span>' . esc($label) . '</span><select id="rw-' . esc($id, 'attr') . '" name="' . esc($id, 'attr') . '"' . ($required ? ' required' : '') . '>';
    if ($required) {
        echo '<option value="">' . esc(RW::text('اختر...', 'Select...')) . '</option>';
    }

    foreach ($opts as $key => $value) {
        echo '<option value="' . esc((string) $key, 'attr') . '"' . ((string) $key === $selected ? ' selected' : '') . '>' . esc(html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8')) . '</option>';
    }
    echo '</select></label>';
};
?>
<?php if ($kind !== 'none'): ?>
<form class="rw-card rw-filter" id="rw-filter" data-route="<?= esc(site_url('reports/' . $report['route']), 'attr') ?>" data-chart-route="<?= esc(site_url('reports/graphical_' . $report['route']), 'attr') ?>" data-kind="<?= esc($kind, 'attr') ?>" data-mode="<?= $workspaceGraph ? 'chart' : 'table' ?>" data-time="<?= $workspaceTime ? '1' : '0' ?>">
    <div class="rw-filter-top"><h2><?= $icon('filter') ?> <?= $tr('نطاق التقرير', 'Report scope') ?></h2>
        <?php if ($hasDates): ?><div class="rw-periods"><?php foreach ($periods as $key => $label): $range = RW::period($key); ?><button type="button" data-start="<?= esc($range[0], 'attr') ?>" data-end="<?= esc($range[1], 'attr') ?>" class="<?= substr($start, 0, 10) === $range[0] && substr($end, 0, 10) === $range[1] ? 'active' : '' ?>"><?= esc($label) ?></button><?php endforeach ?><button type="button" data-custom><?= $tr('مخصص', 'Custom') ?></button></div><?php endif ?>
    </div>
    <div class="rw-filter-grid">
        <?php if ($hasDates): ?>
            <div class="rw-field rw-date-field"><label for="rw-start"><?= $tr('من تاريخ — إلى تاريخ', 'From — to') ?></label><div><input type="<?= $workspaceTime ? 'datetime-local' : 'date' ?>" name="start" id="rw-start" <?= $workspaceTime ? 'step="1"' : '' ?> aria-label="<?= $tr('من تاريخ', 'From') ?>" value="<?= esc($start, 'attr') ?>" required><span>–</span><input type="<?= $workspaceTime ? 'datetime-local' : 'date' ?>" name="end" id="rw-end" <?= $workspaceTime ? 'step="1"' : '' ?> aria-label="<?= $tr('إلى تاريخ', 'To') ?>" value="<?= esc($end, 'attr') ?>" required></div></div>
        <?php endif ?>
        <?php if ($hasSale): $dropdown('sale', lang('Reports.sale_type'), $o['saleTypes'], (string) $selectedSale); endif ?>
        <?php if ($kind === 'receive'): $dropdown('receive', lang('Reports.receiving_type'), ['all' => lang('Reports.all'), 'receiving' => lang('Reports.receivings'), 'returns' => lang('Reports.returns'), 'requisitions' => lang('Reports.requisitions')], (string) ($p[2] ?? 'all')); endif ?>
        <?php if ($location): $dropdown('location', lang('Reports.stock_location'), $o['locations'], (string) $selectedLocation); endif ?>
        <?php if ($kind === 'inventory'): $dropdown('count', lang('Reports.item_count'), $o['itemCount'], (string) ($p[1] ?? 'all')); endif ?>
        <?php if ($hasDiscount): $discountTypes = ['0' => lang('Reports.discount_percent'), '1' => lang('Reports.discount_fixed')];
            if ($kind === 'itemSale') {
                $discountTypes = ['all' => lang('Reports.all')] + $discountTypes;
            } $dropdown('discount-type', lang('Reports.discount_type'), $discountTypes, (string) $selectedDiscount); endif ?>
        <?php if ($kind === 'discountSpecific'): ?>
            <label class="rw-field"><span><?= $tr('قيمة الخصم', 'Discount value') ?></span><input name="discount" id="rw-discount" type="number" required min="0" step="any" value="<?= esc($selectedEntity === '' ? '10' : (string) $selectedEntity, 'attr') ?>"></label>
        <?php elseif ($entity): $dropdown('entity', lang('Reports.' . $kind), $o['entities'], (string) $selectedEntity, true); endif ?>
        <?php if ($kind === 'customer'): $dropdown('payment', lang('Reports.payment_type'), $o['paymentTypes'], (string) ($p[4] ?? 'all')); endif ?>
    </div>
    <div class="rw-filter-footer"><span class="rw-scope"><i></i><?= $workspaceInput ? $tr('لم يتم عرض النتائج بعد', 'No results loaded') : $tr('النطاق المعروض', 'Current scope') ?> <?php if (!$workspaceInput && $hasDates): ?><bdi><?= esc(substr($p[0] ?? $start, 0, 10) . ' – ' . substr($p[1] ?? $end, 0, 10)) ?></bdi><?php endif ?></span><div><button type="submit" class="rw-primary"><?= $icon('check') ?> <?= $tr('عرض التقرير', 'Run report') ?></button><button type="button" class="rw-reset" id="rw-reset"><?= $tr('إعادة ضبط', 'Reset') ?></button></div></div>
</form>
<?php endif ?>
