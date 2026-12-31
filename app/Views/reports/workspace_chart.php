<?php
use App\Libraries\ReportWorkspace as RW;

$points = [];

foreach ($labels_1 as $i => $label) {
    $value = $series_data_1[$i] ?? null;
    $value = is_array($value) ? ($value['value'] ?? null) : $value;
    if (is_numeric($value) && is_finite((float) $value)) {
        $points[] = ['label' => (string) $label, 'value' => (float) $value];
    }
}
$ranked = $points;
usort($ranked, static fn (array $a, array $b): int => $b['value'] <=> $a['value']);
$maxValue    = max(1, ...array_map(static fn (array $p): float => abs($p['value']), $points ?: [['value' => 0]]));
$formatValue = static fn (float $value): string => $show_currency ? to_currency($value) : to_quantity_decimals($value);
?>
<div class="rw-chart-grid">
    <section class="rw-chart-panel"><div class="rw-section-title"><h2><?= esc($title) ?></h2><small><?= esc($subtitle) ?></small></div>
        <?php if (!empty($workspaceSeries)): ?>
            <?= view('reports/workspace_trend', ['trendRows' => $workspaceSeries]) ?>
        <?php elseif (!$points): ?><p class="rw-empty"><?= esc(RW::text('لا توجد بيانات ضمن الفترة.', 'No data for this period.')) ?></p>
        <?php else: ?><div class="rw-rank-bars" aria-label="<?= esc($title, 'attr') ?>">
            <?php foreach ($points as $point): ?>
                <div class="rw-rank-bar"><span><?= esc($point['label']) ?></span><div class="rw-bar-track"><i class="<?= $point['value'] < 0 ? 'negative' : '' ?>" style="width:<?= abs($point['value']) / $maxValue * 100 ?>%"></i></div><bdi><?= esc($formatValue($point['value'])) ?></bdi></div>
            <?php endforeach ?>
        </div><?php endif ?>
    </section>
    <section class="rw-chart-panel rw-rank-panel"><h2><?= esc(RW::text('القيم حسب الترتيب', 'Values ranked')) ?></h2>
        <?php foreach ($ranked as $i => $point): ?><div class="rw-rank-row"><span><?= $i + 1 ?></span><strong><?= esc($point['label']) ?></strong><bdi><?= esc($formatValue($point['value'])) ?></bdi></div><?php endforeach ?>
    </section>
</div>
