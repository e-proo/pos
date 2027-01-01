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
    <h2><?= esc(RW::text('تفصيل تكلفة المخزون حسب عملة الشراء المسجلة', 'Inventory cost by recorded purchase currency')) ?></h2>
    <p><?= esc(RW::text('يُصنف الصنف حسب عملة تكلفة الشراء المسجلة، حتى إذا أُدخلت تكلفة تقريبية باليمني. المبالغ الأجنبية تقديرية حسب تكلفة الوحدة المرجعية × الكمية، وليست تكلفة الدفعات الفعلية.', 'Items follow their recorded purchase-cost currency, even with an approximate YER accounting cost. Foreign amounts are reference unit cost × quantity estimates, not actual lot costs.')) ?></p>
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
                <strong><bdi><?= esc($breakdown[$currency]['missing_count'] > 0 && bccomp($breakdown[$currency]['estimate'], '0', 12) === 0
                    ? RW::text('غير مكتمل', 'Incomplete') : $foreign($breakdown[$currency]['estimate'], $currency)) ?></bdi></strong>
                <small><?= esc(RW::text('القيمة المحاسبية:', 'Accounting value:')) ?> <bdi><?= esc(to_currency($breakdown[$currency]['accounting'])) ?></bdi></small>
                <?php if ($breakdown[$currency]['missing_count'] > 0): ?>
                    <small><?= esc(RW::text('التقدير غير مكتمل؛ تكلفة تحتاج مراجعة:', 'Estimate incomplete; cost needs review:')) ?> <bdi><?= esc(to_currency($breakdown[$currency]['missing_accounting'])) ?></bdi></small>
                <?php endif ?>
            </section>
        <?php endforeach ?>
        <section class="rw-card rw-kpi">
            <div><?= esc(RW::text('تكلفة غير مصنفة', 'Unclassified cost')) ?></div>
            <strong><bdi><?= esc(to_currency($breakdown['unknown']['accounting'])) ?></bdi></strong>
            <small><?= esc(RW::text('لم تُحدد عملة شراء واضحة', 'No clear purchase currency recorded')) ?></small>
        </section>
    </div>
</section>
