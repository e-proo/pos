<?php
use App\Libraries\PurchasePrint;
$ar = str_starts_with(current_language_code(), 'ar');
$t = static fn (string $english, string $arabic): string => esc($ar ? $arabic : $english);
$base = 'quick_receipts/';
$states = ['draft' => ['Draft', 'مسودة'], 'received' => ['Received', 'مستلم'], 'reversed' => ['Reversed', 'معكوس']];
$errors = [
    'invalid' => ['Check the required fields, supplier and item.', 'تحقق من الحقول والمورد والصنف.'],
    'invalid_quantity' => ['Check the quantity precision and unit price.', 'تحقق من الكمية ودقتها وسعر الوحدة.'],
    'invalid_date' => ['Check the date or time; the arrival must be within the last seven days.', 'تحقق من التاريخ والوقت؛ يجب أن يكون الوصول خلال الأيام السبعة الماضية.'],
    'forbidden' => ['You are not authorised for this action.', 'لا تملك صلاحية لهذا الإجراء.'],
    'not_found' => ['Receipt not found.', 'لم يوجد الاستلام.'],
    'reference_conflict' => ['This supplier reference already records different details.', 'هذا المرجع للمورد مسجل ببيانات مختلفة.'],
    'allocation_exceeds' => ['Invoiced quantity exceeds the remaining receipt quantity.', 'الكمية المفوترة تتجاوز الكمية المتبقية.'],
    'state_conflict' => ['This action is not available in the current state.', 'هذا الإجراء غير متاح في الحالة الحالية.'],
    'linked_reversal' => ['This receipt has invoice allocations. Use the governed correction process.', 'استلام مرتبط بفاتورة. يلزم تصحيح موثق وفق إجراءات النظام.'],
    'active_cost' => ['Reverse active cost settlements before cancelling this allocation.', 'اعكس تسويات التكلفة النشطة قبل إلغاء هذا التخصيص.'],
    'historical_window' => ['Only an administrator may post a prior-day draft in an open inventory window with a reason.', 'الاستلام المؤرخ بيوم سابق يتطلب نافذة مخزون مفتوحة واعتماد المدير مع ذكر السبب.'],
    'would_create_deficit' => ['This reversal would cause an inventory deficit.', 'عكس الاستلام سيؤدي إلى عجز في المخزون.'],
    'purchase_rate_missing' => ['No exchange rate for the invoice date.', 'لا يوجد سعر صرف بتاريخ الفاتورة.'],
    'invoice_amount_exceeds' => ['Allocated amounts exceed the invoice total.', 'مبالغ التخصيص تتجاوز إجمالي الفاتورة.'],
    'invoice_full_void_required' => ['Cancel the full currency invoice to reverse multiple posted allocations.', 'ألغِ الفاتورة كاملة لعكس عدة تخصيصات معتمدة.'],
    'active_payment' => ['Reverse supplier payments before voiding this invoice.', 'اعكس دفعات المورد قبل إلغاء هذه الفاتورة.'],
    'write_failed' => ['Nothing was committed. Reload and retry.', 'لم يعتمد أي تغيير. أعد تحميل الصفحة وحاول مجددًا.'],
];
?>
<?= view('partial/header') ?>
<?= view('receivings/workspace_styles') ?>
<main class="pos-stock-page recv-workspace pos-workspace pos-section-page" data-pos-cards="<?= esc(lang('ReceivingUi.sort'), 'attr') ?>" dir="<?= $ar ? 'rtl' : 'ltr' ?>" aria-labelledby="quick-recv-title">
<?= view('receivings/workspace_heading', ['headingId' => 'quick-recv-title', 'sectionKey' => 'quick', 'heading' => $t('Quick receiving', 'الاستلام السريع'), 'backPath' => 'receivings']) ?>
    <?php if (isset($errorKey)): ?>
        <p role="alert" class="alert alert-danger"><?= $t(...($errors[$errorKey] ?? $errors['write_failed'])) ?></p>
        <p><a class="pw-link" href="<?= esc(site_url('quick_receipts'), 'attr') ?>"><?= $t('Quick receiving list', 'قائمة الاستلام السريع') ?></a></p>
    <?php elseif ($receipt === null): ?>
        <div class="recv-split">
        <?php if ($locations !== []): ?>
            <nav class="recv-shortcuts" aria-label="<?= esc(lang('ReceivingUi.nav_quick'), 'attr') ?>">
                <a data-pw-jump="quick-draft-title" href="<?= esc(current_url() . '#quick-draft-title', 'attr') ?>" class="pw-link"><?= esc(lang('ReceivingUi.new_draft')) ?></a>
                <a data-pw-jump="quick-recent" href="<?= esc(current_url() . '#quick-recent', 'attr') ?>" class="pw-link"><?= $t('Recent receipts', 'آخر الاستلامات') ?> (<?= count($receipts) ?>)</a>
            </nav>
        <?php endif ?>
        <?php if ($locations !== []): ?>
            <section class="pos-stock-module pw-panel" aria-labelledby="quick-draft-title">
            <h2 id="quick-draft-title" tabindex="-1"><?= esc(lang('ReceivingUi.new_draft')) ?></h2>
            <p><?= $t('Use one stock item and a unique delivery-line reference per supplier. The draft does not affect stock. The item’s receiving factor is captured when the draft is saved.', 'استخدم صنفًا واحدًا ومرجع سطر توريد فريدًا لكل مورد. المسودة لا تؤثر في المخزون. يُحفظ معامل استلام الصنف عند حفظ المسودة.') ?></p>
            <?= form_open($base . 'draft', ['id' => 'quick-receipt-draft', 'class' => 'pos-stock-form pw-fields']) ?>
                <div class="recv-pair"><label><?= $t('Find a supplier by name', 'ابحث عن المورد بالاسم') ?> <input type="search" id="quick-supplier-search" autocomplete="off"></label>
                    <label><?= $t('Supplier ID', 'رقم المورد') ?> <input type="number" name="supplier_id" id="quick-supplier-id" min="1" required></label></div>
                <div class="recv-pair"><label><?= $t('Find an item by name or barcode', 'ابحث عن الصنف بالاسم أو الباركود') ?> <input type="search" id="quick-item-search" autocomplete="off"></label>
                    <label><?= $t('Stock item ID', 'رقم الصنف المخزني') ?> <input type="number" name="item_id" id="quick-item-id" min="1" required></label></div>
                <p><label><?= $t('Location', 'الموقع') ?> <?= form_dropdown('location_id', $locations) ?></label></p>
                <p><label><?= $t('Delivery-line reference', 'مرجع سطر التوريد') ?> <input name="receiving_reference" maxlength="80" required></label></p>
                <p><label><?= $t('Received packages', 'الكمية بوحدة الشراء الافتراضية') ?> <input type="number" name="units_received" step=".001" min=".001" required></label></p>
                <p><label><?= $t('Arrival time', 'وقت الوصول الفعلي') ?> <input type="datetime-local" name="effective_at" value="<?= esc(date('Y-m-d\TH:i'), 'attr') ?>" required></label></p>
                <p><label><?= $t('Known provisional cost per base unit (optional)', 'التكلفة المبدئية المعروفة للوحدة الأساسية (اختياري)') ?> <input type="number" name="provisional_unit_cost" step=".0001" min="0"></label></p>
                <button type="submit" class="btn btn-primary pw-btn"><?= $t('Save draft', 'حفظ مسودة') ?></button>
            <?= form_close() ?>
            </section>
        <?php endif ?>
        <section class="pos-stock-module pw-panel pos-stock-recent" aria-labelledby="quick-recent">
            <h2 id="quick-recent" tabindex="-1"><?= $t('Recent receipts', 'آخر الاستلامات') ?></h2>
            <?php if ($receipts === []): ?><p class="recv-empty"><?= esc(lang('ReceivingUi.no_recent')) ?></p><?php else: ?>
            <?= view('partial/pos_data_table', [
                'id' => 'quick-receipts', 'labelledBy' => 'quick-recent', 'mode'=>'page', 'exportUrl'=>site_url('quick_receipts').'?format=pdf-data',
                'headers' => ['reference' => $t('Delivery-line reference', 'مرجع سطر التوريد'), 'state' => $t('State', 'الحالة')],
                'rows' => array_map(static fn(array $row): array => [
                    'reference' => [
                        'sort' => $row['quick_receipt_id'],
                        'html' => anchor($base . 'view/' . (int) $row['quick_receipt_id'],
                            '<bdi>#' . (int) $row['quick_receipt_id'] . '</bdi> · ' . esc($row['receiving_reference'])),
                    ],
                    'state' => '<span class="pos-stock-badge" data-state="' . esc($row['state'], 'attr') . '">' . $t(...$states[$row['state']]) . '</span>',
                ], $receipts),
            ], ['saveData' => false]) ?>
            <?php endif ?>

        </section>
        </div>
    <?php else:
        $id = (int) $receipt['quick_receipt_id'];
        $allocated = '0.000';
        foreach ($invoiceLines as $line) {
            if ($line['reversed_at'] === null) {
                $allocated = bcadd($allocated, $line['base_quantity'], 3);
            }
        }
        $remaining = bcsub($receipt['base_quantity'], $allocated, 3);
    ?>
        <p><a class="pw-link" href="<?= esc(site_url('quick_receipts'), 'attr') ?>"><?= $t('Quick receiving list', 'قائمة الاستلام السريع') ?></a></p>
        <section class="pos-stock-module pw-panel">
        <h2><bdi>#<?= $id ?> · <?= esc($receipt['receiving_reference']) ?></bdi></h2>
        <dl id="quick-receipt">
            <dt><?= $t('State', 'الحالة') ?></dt><dd><span class="pos-stock-badge" data-state="<?= esc($receipt['state'], 'attr') ?>"><?= $t(...$states[$receipt['state']]) ?></span></dd>
            <dt><?= $t('Supplier / item / location', 'المورد / الصنف / الموقع') ?></dt><dd><?= esc($supplierName) ?> #<?= (int) $receipt['supplier_id'] ?> / <?= esc($itemName) ?> #<?= (int) $receipt['item_id'] ?> / #<?= (int) $receipt['location_id'] ?></dd>
            <dt><?= $t('Packages × captured factor = base units', 'العبوات × المعامل المحفوظ = الوحدات الأساسية') ?></dt><dd><bdi><?= esc($receipt['units_received']) ?> <?= esc($receipt['unit_label'] ?? '') ?> × <?= esc($receipt['pack_factor']) ?> = <?= esc($receipt['base_quantity']) ?> <?= esc($receipt['base_unit']) ?></bdi></dd>
            <dt><?= $t('Provisional cost per base unit', 'التكلفة المبدئية للوحدة الأساسية') ?></dt><dd><?= $receipt['provisional_unit_cost'] === null ? $t('Unknown', 'غير معروفة') : esc($receipt['provisional_unit_cost']) ?></dd>
            <dt><?= $t('Arrival / draft recording / stock posting', 'الوصول / تسجيل المسودة / اعتماد المخزون') ?></dt><dd><bdi><?= esc($receipt['effective_at']) ?> / <?= esc($receipt['recorded_at']) ?> / <?= esc($receipt['authorised_at'] ?? '') ?></bdi></dd>
            <?php if ($receipt['historical_reason'] !== null): ?>
                <dt><?= $t('Historical posting reason', 'سبب القيد بتاريخ سابق') ?></dt><dd><?= esc($receipt['historical_reason']) ?></dd>
            <?php endif ?>
            <?php if ($receipt['state'] === 'reversed'): ?>
                <dt><?= $t('Reversal', 'العكس') ?></dt><dd><?= esc($receipt['reversed_at']) ?> : <?= esc($receipt['reversal_reason']) ?></dd>
            <?php endif ?>
        </dl>
        <?= view('partial/pos_receipt_print', [
            'nativeReceipt'=>$nativeReceipt ?? null,
            'errorText'=>PurchasePrint::label('error'),
            'filename'=>'quick-receipt-' . $id . '.pdf',
        ]) ?>
        </section>

        <?php if ($receipt['state'] === 'draft' && $canManage): ?>
            <?= form_open($base . 'authorise/' . $id, ['id' => 'quick-authorise', 'class' => 'pos-stock-form pw-fields']) ?>
                <?php if (substr($receipt['effective_at'], 0, 10) < date('Y-m-d')): ?>
                    <p><label><?= $t('Historical posting reason', 'سبب القيد بتاريخ سابق') ?> <input name="historical_reason" maxlength="250" required></label></p>
                <?php endif ?>
                <button type="submit" class="btn btn-primary pw-btn"><?= $t('Authorise stock posting', 'اعتماد وإضافة المخزون') ?></button>
            <?= form_close() ?>
        <?php endif ?>

        <?php if ($invoiceLines !== [] || $receipt['state'] === 'received'): ?>
            <section class="pos-stock-module pw-panel">
            <h2><?= $t('Supplier invoice allocations', 'تخصيصات فواتير المورد') ?></h2>
            <p><?= $t('Invoiced / remaining base units', 'المفوترة / المتبقية بالوحدة الأساسية') ?>: <bdi><?= esc($allocated) ?> / <?= esc($remaining) ?></bdi></p>
            <?php if ($invoiceLines !== []): ?>
            <div class="table-responsive pos-data-viewport">
            <table id="quick-invoice-allocations" class="table table-striped table-hover table-bordered pos-data-table" data-pos-grid="local">
                <thead><tr>
                    <th scope="col"><?= $t('Invoice reference', 'مرجع الفاتورة') ?></th>
                    <th scope="col"><?= $t('Base units', 'الوحدات الأساسية') ?></th>
                    <th scope="col"><?= $t('Net unit price', 'صافي سعر الوحدة') ?></th>
                    <th scope="col"><?= $t('Amount / state', 'المبلغ / الحالة') ?></th>
                    <th scope="col" data-pos-essential data-pos-nosort><?= esc(lang('ReceivingUi.table_actions')) ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($invoiceLines as $line): ?>
                <tr>
                    <td><?= esc($line['invoice_reference']) ?></td>
                    <td><bdi><?= esc($line['base_quantity']) ?></bdi></td>
                    <td><bdi><?= esc($line['net_unit_price']) ?></bdi></td>
                    <td><?php if ($line['currency_code'] !== null): ?>
                        <p><bdi><?= esc($line['original_line_total'] . ' ' . $line['currency_code'] . ' → ' . $line['historical_yer_total'] . ' YER') ?></bdi> · <?= esc(lang('PurchaseFx.invoice_' . $line['invoice_status'])) ?></p>
                    <?php endif ?>
                    </td>
                    <td class="pos-table-row-actions">
                    <?php if (!empty($line['currency_invoice_id']) && $canPrintInvoice): ?>
                        <?= anchor('purchase-invoices/' . (int) $line['currency_invoice_id'] . '/document?quick=' . $id, esc(PurchasePrint::label('open_invoice')), ['class'=>'btn btn-default pw-btn pw-secondary']) ?>
                    <?php endif ?>
                    <?php if ($line['reversed_at'] !== null): ?>
                        <p><?= $t('Cancelled with supplier credit', 'ملغى مقابل مرجع إشعار دائن') ?>: <?= esc($line['credit_reference']) ?> · <?= esc($line['reason']) ?></p>
                    <?php elseif ($canManage && $receipt['state'] === 'received' && ($line['currency_code'] === null || $canPurchaseInvoice)): ?>
                        <details class="pw-disclosure pw-danger">
                            <summary><?= esc(lang('ReceivingUi.cancel_allocation')) ?></summary>
                            <?= form_open($base . 'reverseInvoice/' . $id . '/' . (int) $line['invoice_line_id'], ['class' => 'quick-invoice-reverse pos-stock-form pw-fields']) ?>
                            <p><label><?= $t('Supplier credit reference', 'مرجع إشعار المورد الدائن') ?> <input name="credit_reference" maxlength="80" required></label></p>
                            <p><label><?= $t('Cancellation reason', 'سبب الإلغاء') ?> <input name="reason" maxlength="250" required></label></p>
                            <?php if ($line['currency_code'] !== null): ?>
                                <p><label class="recv-check"><input type="checkbox" name="full_purchase_invoice" value="1"> <?= esc(lang('PurchaseFx.invoice_full_void')) ?></label></p>
                            <?php endif ?>
                            <button type="submit" class="btn btn-default pw-btn pw-secondary"><?= $t('Cancel invoice allocation (no stock movement)', 'إلغاء تخصيص الفاتورة (دون حركة مخزون)') ?></button>
                        <?= form_close() ?>
                        </details>
                    <?php endif ?>
                    </td>
                </tr>
                <?php endforeach ?>
                </tbody>
            </table>
            </div>
            <?php endif ?>
            </section>
        <?php endif ?>

        <?php if ($receipt['state'] === 'received' && $canManage && bccomp($remaining, '0', 3) > 0): ?>
            <section class="pos-stock-module pw-panel">
            <h2><?= $t('Link invoice', 'ربط الفاتورة') ?></h2>
            <p><?= $t('Linking an invoice does not add stock. Enter the net price per base unit after line discounts.', 'ربط الفاتورة لا يضيف مخزونًا. أدخل السعر الصافي للوحدة الأساسية بعد خصم السطر.') ?></p>
            <?= form_open($base . 'invoice/' . $id, ['id' => 'quick-invoice', 'class' => 'pos-stock-form pw-fields']) ?>
                <p><label><?= $t('Invoice reference', 'مرجع الفاتورة') ?> <input name="invoice_reference" maxlength="80" required></label></p>
                <p><label><?= $t('Invoice date', 'تاريخ الفاتورة') ?> <input name="invoice_date" type="date" value="<?= esc(date('Y-m-d'), 'attr') ?>" required></label></p>
                <p><label><?= $t('Allocated base units', 'الكمية المخصصة بالوحدة الأساسية') ?> <input name="base_quantity" type="number" min=".001" max="<?= esc($remaining, 'attr') ?>" step=".001" required></label></p>
                <?php if ($canPurchaseInvoice): ?>
                    <p><label><?= esc(lang('PurchaseFx.currency')) ?>
                        <select name="purchase_currency" id="quick-purchase-currency">
                            <option value=""><?= esc(lang('PurchaseFx.invoice_legacy')) ?></option>
                            <option value="YER">YER</option><option value="SAR">SAR</option><option value="USD">USD</option>
                        </select>
                    </label></p>
                    <fieldset id="quick-purchase-fields" hidden disabled>
                        <p><?= esc(lang('PurchaseFx.invoice_quick_scope')) ?></p>
                        <p><label><?= esc(lang('PurchaseFx.invoice_total')) ?> <input name="purchase_invoice_total" inputmode="decimal" dir="ltr" required></label></p>
                        <p><label><?= esc(lang('PurchaseFx.invoice_charges')) ?> <input name="purchase_charges" inputmode="decimal" dir="ltr" value="0" required></label></p>
                    </fieldset>
                <?php endif ?>
                <p><label><?= $t('Net unit cost in selected currency (YER for stock-only linkage)', 'التكلفة الصافية للوحدة بالعملة المحددة (يمني لربط المخزون فقط)') ?> <input name="net_unit_price" inputmode="decimal" dir="ltr" required></label></p>
                <button type="submit" class="btn btn-primary pw-btn"><?= $t('Link invoice', 'ربط الفاتورة') ?></button>
            <?= form_close() ?>
            </section>
        <?php endif ?>

        <?php if ($receipt['state'] === 'received' && $canManage): ?>
            <?php if (bccomp($allocated, '0', 3) > 0): ?>
                <p><?= $t(...$errors['linked_reversal']) ?></p>
            <?php else: ?>
                <details class="pw-panel pw-disclosure pw-danger">
                    <summary><?= $t('Reverse posted stock', 'عكس المخزون المعتمد') ?></summary>
                    <?= form_open($base . 'reverse/' . $id, ['id' => 'quick-reverse', 'class' => 'pos-stock-form pw-fields']) ?>
                    <p><label><?= $t('Reversal reason', 'سبب العكس') ?> <input name="reason" maxlength="250" required></label></p>
                    <button type="submit" class="btn btn-danger"><?= $t('Reverse posted stock', 'عكس المخزون المعتمد') ?></button>
                <?= form_close() ?>
                </details>
            <?php endif ?>
        <?php endif ?>
    <?php endif ?>
</main>
<script>
    $(function () {
        const currency = document.getElementById('quick-purchase-currency');
        if (currency) {
            const fields = document.getElementById('quick-purchase-fields');
            const toggle = () => {
                fields.hidden = !currency.value;
                fields.disabled = !currency.value;
            };
            currency.addEventListener('change', toggle);
            toggle();
        }
        const configure = (search, id, url) => {
            $(id).on('input', function () { $(search).val(''); });
            $(search).on('input', function () { $(id).val(''); }).autocomplete({
                source: url,
                minLength: 2,
                delay: 150,
                select: function (event, result) {
                    $(search).val(result.item.label);
                    $(id).val(result.item.value);
                    return false;
                }
            });
        };
        configure('#quick-supplier-search', '#quick-supplier-id', <?= json_encode(site_url($base . 'supplierMatches'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);
        configure('#quick-item-search', '#quick-item-id', <?= json_encode(site_url($base . 'stockMatches'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);
    });
</script>
<?= view('partial/footer') ?>
