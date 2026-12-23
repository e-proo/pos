<?php

namespace App\Libraries;

/** Only the authorized, selected statement content is sent to the local PDF renderer. */
final class CustomerStatementPrint
{
    public const SCOPES = ['ledger', 'details', 'all'];

    public static function label(string $key): string
    {
        return PrintDocument::label($key);
    }

    private static function branding(array $settings, string $customerName, string $currency): array
    {
        return PrintDocument::branding($settings, lang('Receivables.statement'), $currency ?: ($settings['currency_symbol'] ?? '')) + [
            'customerName' => $customerName,
        ];
    }

    /** The filtered operational report uses the identical source rows as its XLSX export. */
    public static function activityPayload(array $data, array $settings): array
    {
        $kind = $data['kind'];
        $money = PrintDocument::formatter($settings);
        $customer = trim($data['customer']->first_name . ' ' . $data['customer']->last_name);
        $label = CustomerActivityReport::label(...);
        $summary = [];
        $rows = $columns = $fields = [];
        if ($kind === 'aging') {
            foreach (CustomerActivityReport::aging($data['history']['rows'][0] ?? []) as $field => $amount) {
                $summary[] = [lang('ReceivableAging.' . $field), $money($amount)];
            }
            $period = $label('as_of') . ' ' . $data['today'];
        } else {
            foreach ($data['history']['summary'] as $field => $amount) {
                $summary[] = [$label($field), in_array($field, ['count', 'unknown_returns'], true) ? (string) $amount : $money($amount)];
            }
            $fields = CustomerActivityReport::columns($kind);
            $columns = array_map($label, $fields);
            foreach ($data['history']['rows'] as $entry) {
                $rows[] = array_map(static function ($field) use ($entry, $money) {
                    if (CustomerActivityReport::isNumeric($field)) return $money($entry[$field] ?? null);
                    return CustomerActivityReport::cell($field, $entry);
                }, $fields);
            }
            $period = ($data['all'] ? CustomerStatementExport::label('all') : $label('from') . ' ' . $data['from'])
                . ' · ' . $label('to') . ' ' . ($data['to'] ?: $data['today']);
            $period .= ' · ' . $label('report_filter') . ': ' . $label($kind === 'collections' ? $data['channel'] : $data['type']);
            if ($data['search'] !== '') $period .= ' · ' . $label('reference') . ': ' . $data['search'];
        }
        return self::branding($settings, $customer, $data['currency']) + [
            'scope' => 'report', 'scopeLabel' => $label($kind), 'period' => $period,
            'summary' => $summary, 'ledger' => null, 'details' => null,
            'report' => ['title' => $label($kind), 'note' => $label($kind . '_basis'),
                'columns' => $columns, 'fields' => $fields, 'rows' => $rows, 'empty' => $label('empty')],
            'orientation' => count($columns) > 6 ? 'landscape' : 'portrait',
        ];
    }

    public static function payload(array $data, array $settings, string $scope): array
    {
        $period = $data['period'];
        $money = PrintDocument::formatter($settings);
        $label = CustomerStatementExport::label(...);
        $summary = [
            [lang('AccountPayment.period_start'), $money($period['opening'])],
            [lang('AccountPayment.debts'), $money($period['totals']['invoice'])],
        ];
        if (!empty($data['purchaseSummary'])) {
            $summary[] = [CustomerStatementFlat::label('purchase_total'), $money($data['purchaseSummary']['invoice_total'])];
            $summary[] = [lang('CustomerActivity.paid_at_sale'), $money($data['purchaseSummary']['paid_at_sale'])];
            $summary[] = [CustomerStatementFlat::label('refund'), $money($data['purchaseSummary']['cash_refunded'])];
        }
        if (bccomp($period['totals']['opening_entry'], '0', 2) > 0) {
            $summary[] = [lang('AccountPayment.opening_entries'), $money($period['totals']['opening_entry'])];
        }
        $summary[] = [lang('Receivables.collected'), $money($period['totals']['collection'])];
        $summary[] = [lang('Receivables.credited'), $money($period['totals']['return'])];
        $summary[] = [$label('closing'), $money($period['closing'])];

        $ledger = null;
        if ($scope !== 'details') {
            $ledger = ['title' => lang('CustomerActivity.history'), 'empty' => $label('empty'),
                'columns' => [lang('Receivables.date'), $label('type'), $label('reference'), $label('amount'), $label('running')],
                'rows' => []];
            foreach ($period['entries'] as $entry) {
                $ref = CustomerStatementExport::reference($entry);
                $reference = $ref['original'];
                if ($ref['movement'] !== '') {
                    $originalLabel = $entry['sale_id'] !== null ? lang('Receivables.invoice')
                        : ($entry['opening_id'] !== null ? lang('OpeningBalances.record') : '');
                    $reference = $ref['movement'] . "\n" . ($originalLabel !== '' ? $originalLabel . ': ' : '') . $reference;
                }
                $ledger['rows'][] = [$entry['occurred_at'], CustomerStatementExport::kindLabel($entry['kind'], $entry),
                    $reference, $money($entry['amount']), $money($entry['balance'])];
            }
        }
        $details = null;
        if ($scope !== 'ledger') {
            $flat = $data['flat'];
            $columns = CustomerStatementFlat::columns(implode(',', array_keys($flat['columns'])), true);
            $fields = array_keys($columns);
            $details = [
                'title' => lang('AccountPayment.purchases'), 'note' => CustomerStatementFlat::label('note'),
                'empty' => CustomerStatementFlat::label('no_rows'), 'columns' => array_values($columns), 'fields' => $fields,
                'rows' => array_map(static fn ($row) => array_map(static fn ($key) =>
                    in_array($key, CustomerStatementFlat::NUMERIC, true) && $key !== 'quantity'
                        ? $money($row[$key]) : ($key === 'date' ? substr($row[$key], 0, 10) : (string) $row[$key]), $fields), $flat['rows']),
                'collections' => [
                    'title' => CustomerStatementFlat::label('collections'), 'columns' => $flat['collectionColumns'],
                    'rows' => array_map(static fn ($row) => [$row[0], $row[1], $row[2], $money($row[3])], $flat['collections']),
                    'empty' => lang('CustomerActivity.empty'),
                ],
                'summaryTitle' => CustomerStatementFlat::label('summary'),
                'filterNote' => $data['search'] !== '' ? CustomerStatementFlat::label('filter_note') : '',
            ];
            $summary = array_map(static fn ($pair) => [$pair[0], $money($pair[1])], $flat['summary']);
        }
        $settings['company'] = $data['storeName'];
        return self::branding($settings, $data['customerName'], $data['currencyCode']) + [
            'scope' => $scope, 'scopeLabel' => self::label($scope),
            'period' => $data['all'] ? $label('all') . ' · ' . $label('to') . ' ' . $data['to']
                : $label('from') . ' ' . $data['from'] . ' · ' . $label('to') . ' ' . $data['to'],
            'summary' => $summary, 'ledger' => $ledger,
            'details' => $details, 'orientation' => $details !== null && count($details['fields']) > 8 ? 'landscape' : 'portrait',
        ];
    }
}
