<?php
use App\Libraries\CustomerStatementPrint;

$choices = [];
foreach (!empty($reportScope) ? ['report', ...CustomerStatementPrint::SCOPES] : CustomerStatementPrint::SCOPES as $scope) {
    $choices[$scope] = $scope === 'report' ? lang('CustomerAccountWorkspace.report') : CustomerStatementPrint::label($scope);
}
$labels = [];
foreach (['title', 'select', 'error', 'preparing', 'ready', 'generate', 'cancel', 'view', 'download'] as $key) {
    $labels[$key] = CustomerStatementPrint::label($key);
}
echo view('partial/pos_print_dialog', [
    'printId' => 'statement-pdf',
    'launchId' => 'print-statement',
    'pdfDataUrl' => $pdfDataUrl,
    'renderer' => 'statement',
    'choices' => $choices,
    'selectedScope' => !empty($reportScope) ? 'report' : ($itemized ? 'details' : 'ledger'),
    'labels' => $labels,
    'filename' => 'customer-statement.pdf',
]);
