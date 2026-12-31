<?php
use App\Libraries\ReportWorkspace as RW;

$numbers = array_merge([0], array_map('floatval', array_column($trendRows, 'total')), array_map('floatval', array_column($trendRows, 'profit')));
$min     = min($numbers);
$max     = max($numbers);
$span    = max(1, $max - $min);
$y       = static fn (float $v): float => 15 + 185 * ($max - $v) / $span;
$step    = 540 / max(1, count($trendRows));
$points  = [];
?>
<?php if (!$trendRows): ?><p class="rw-empty"><?= esc(RW::text('لا توجد مبيعات ضمن الفترة.', 'No sales in this period.')) ?></p><?php else: ?>
<div class="rw-chart-legend"><span><i></i><?= esc(RW::text('صافي المبيعات', 'Net sales')) ?></span><span class="rw-profit-mark"><i></i><?= esc(RW::text('مجمل الربح', 'Gross profit')) ?></span></div>
<svg class="rw-trend" viewBox="0 0 600 242" role="img" aria-label="<?= esc(RW::text('اتجاه المبيعات ومجمل الربح', 'Sales and gross profit trend'), 'attr') ?>">
    <?php for ($i = 0; $i <= 4; $i++): $lineY = 15 + $i * 185 / 4;
        $label                                = $max - $i * $span / 4; ?>
        <line x1="52" y1="<?= $lineY ?>" x2="595" y2="<?= $lineY ?>" stroke="#d9e4dd"/>
        <text x="4" y="<?= $lineY + 4 ?>" font-size="10" fill="#60736b"><?= esc(number_format($label, 0)) ?></text>
    <?php endfor ?>
    <?php foreach ($trendRows as $i => $row): $x = 52 + $step * ($i + .5);
        $value                                   = (float) $row['total'];
        $points[]                                = $x . ',' . $y((float) $row['profit']); ?>
        <rect x="<?= $x - min(23, $step * .3) ?>" y="<?= min($y(0), $y($value)) ?>" width="<?= min(46, $step * .6) ?>" height="<?= max(0.8, abs($y(0) - $y($value))) ?>" rx="3" fill="#267b5c"><title><?= esc($row['sale_date'] . ' · ' . to_currency($value)) ?></title></rect>
        <?php if (count($trendRows) <= 12 || $i % 3 === 0): ?><text x="<?= $x ?>" y="224" text-anchor="middle" font-size="11" fill="#60736b"><?= esc(date('d/m', strtotime($row['sale_date']))) ?></text><?php endif ?>
    <?php endforeach ?>
    <polyline class="rw-profit-mark" points="<?= esc(implode(' ', $points), 'attr') ?>" fill="none" stroke="#92bca6" stroke-width="3"/>
    <?php foreach ($points as $point): [$x,$py] = explode(',', $point); ?><circle class="rw-profit-mark" cx="<?= esc($x, 'attr') ?>" cy="<?= esc($py, 'attr') ?>" r="3.7" fill="white" stroke="#92bca6" stroke-width="2"/><?php endforeach ?>
</svg>
<?php endif ?>
