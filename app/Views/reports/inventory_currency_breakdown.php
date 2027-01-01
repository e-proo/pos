<?php

use App\Libraries\ReportWorkspace as RW;
use Config\OSPOS;

$foreign = static function (string $value, string $currency): string {
    $formatter = new NumberFormatter(config(OSPOS::class)->settings['number_locale'], NumberFormatter::DECIMAL);
    $formatter->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, 2);
    $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, 2);

    return $formatter->format((float) $value) . ' ' . $currency;
};
?>
<section class="rw-inventory-currency" data-rw-summary="inventory_currency_breakdown">
    <h2><?= esc(RW::text('تفصيل تكلفة المخزون حسب عملة الشراء', 'Inventory cost by purchase currency')) ?></h2>
    <p><?= esc(RW::text('المبالغ الأجنبية تقديرية: تكلفة الشراء المرجعية لكل وحدة × الكمية، وليست تكلفة الدفعات الفعلية. القيمة المحاسبية باليمني لا تتغير بتغيّر سعر الصرف.', 'Foreign amounts are estimates: reference purchase cost per unit × quantity, not actual lot costs. Accounting values in YER do not change with exchange rates.')) ?></p>
    <div class="rw-kpis">
        <section class="rw-card rw-kpi">
            <div><?= esc(RW::text('تكلفة المخزون باليمني', 'Inventory cost in YER')) ?></div>
            <strong><bdi><?= esc(to_currency($breakdown['YER']['accounting'])) ?></bdi></strong>
            <small><?= esc(RW::text('موثق محليًا:', 'Documented local:')) ?> <bdi><?= esc(to_currency($breakdown['YER']['documented'])) ?></bdi></small>
            <small><?= esc(RW::text('مصدر الشراء غير موثق:', 'Undocumented purchase source:')) ?> <bdi><?= esc(to_currency($breakdown['YER']['undocumented'])) ?></bdi></small>
        </section>
        <?php foreach (['SAR' => RW::text('تكلفة المخزون بالريال السعودي', 'Inventory cost in SAR'), 'USD' => RW::text('تكلفة المخزون بالدولار', 'Inventory cost in USD')] as $currency => $label): ?>
            <section class="rw-card rw-kpi">
                <div><?= esc($label) ?></div>
                <strong><bdi><?= esc($foreign($breakdown[$currency]['estimate'], $currency)) ?></bdi></strong>
                <small><?= esc(RW::text('القيمة المحاسبية:', 'Accounting value:')) ?> <bdi><?= esc(to_currency($breakdown[$currency]['accounting'])) ?></bdi></small>
            </section>
        <?php endforeach ?>
        <section class="rw-card rw-kpi">
            <div><?= esc(RW::text('تكلفة غير مصنفة', 'Unclassified cost')) ?></div>
            <strong><bdi><?= esc(to_currency($breakdown['unknown']['accounting'])) ?></bdi></strong>
            <small><?= esc(RW::text('مصادر متضاربة أو غير صالحة', 'Conflicting or invalid sources')) ?></small>
        </section>
    </div>
</section>
