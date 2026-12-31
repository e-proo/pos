// Presentation defaults only; server report grants remain authoritative.
const compactFields = <?= json_encode(
    in_array($workspaceReport['route'] ?? '', ['summary_sales', 'summary_items', 'summary_categories', 'summary_suppliers', 'summary_customers', 'summary_employees', 'detailed_sales', 'specific_customers', 'specific_employees', 'specific_discounts'], true) ? ['subtotal', 'tax'] : [],
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
) ?>;
function applyColumnVisibility(columns) {
    return columns.map(column => compactFields.includes(column.field) ? {...column, visible: false} : column);
}
const init_dialog = function () {
<?php if (isset($editable)): ?>
    table_support.submit_handler(<?= json_encode(site_url("reports/get_detailed_{$editable}_row"), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);
    dialog_support.init("a.modal-dlg");
<?php endif; ?>
};
