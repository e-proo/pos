<?php
use App\Libraries\ReportWorkspace as RW;

$priority = ['total', 'cost', 'profit', 'operations', 'total_inventory_value', 'total_retail', 'stock_items', 'low_items', 'zero_items', 'total_quantity', 'total_low_sell_quantity', 'total_amount', 'total_tax_amount'];
$labels   = ['total' => RW::text('صافي المبيعات', 'Net sales'), 'cost' => RW::text('تكلفة البضاعة', 'Cost of goods'), 'profit' => RW::text('مجمل الربح', 'Gross profit'), 'operations' => RW::text('عدد العمليات', 'Transactions'), 'stock_items' => RW::text('عدد الأصناف', 'Items'), 'low_items' => RW::text('أصناف دون حد الطلب', 'Low stock items'), 'zero_items' => RW::text('رصيد صفري أو سالب', 'Zero or negative stock')];
$keys     = array_values(array_intersect($priority, array_keys($values)));
$keys     = array_merge($keys, array_diff(array_keys($values), $keys));
$keys     = array_slice($keys, 0, 4);
?>
<?php if ($keys): ?><div class="rw-kpis"><?php foreach ($keys as $index => $key):
    $count = in_array($key, ['operations', 'stock_items', 'low_items', 'zero_items', 'total_quantity', 'total_low_sell_quantity', 'count'], true);
    $label = (($overview || in_array($key, ['operations', 'stock_items', 'low_items', 'zero_items'], true)) ? ($labels[$key] ?? null) : ($key === 'cost' || $key === 'profit' ? $labels[$key] : null)) ?? lang('Reports.' . $key);
    ?>
    <section class="rw-card rw-kpi<?= $index === 0 ? ' rw-kpi-main' : '' ?>" data-rw-summary="<?= esc($key, 'attr') ?>"><div><span><?= esc($label) ?></span><span class="rw-icon-tile"><svg class="rw-icon" aria-hidden="true"><use href="#rw-icon-<?= $key === 'profit' ? 'chart' : ($key === 'cost' ? 'cash' : ($count ? 'receipt' : 'sales')) ?>"/></svg></span></div><strong><bdi><?= esc($count ? to_quantity_decimals($values[$key] ?? 0) : to_currency($values[$key] ?? 0)) ?></bdi></strong><small><?= esc($key === 'profit' ? RW::text('قبل المصاريف التشغيلية', 'Before operating expenses') : RW::text('حسب نطاق التقرير', 'Within report scope')) ?></small></section>
<?php endforeach ?></div><?php endif ?>
