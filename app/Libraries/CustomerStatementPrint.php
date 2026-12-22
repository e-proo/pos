<?php

namespace App\Libraries;

use NumberFormatter;

/** Only the authorized, selected statement content is sent to the local PDF renderer. */
final class CustomerStatementPrint
{
    public const SCOPES = ['ledger', 'details', 'all'];

    public static function label(string $key): string
    {
        $name = 'CustomerStatementPrint.' . $key;
        $text = lang($name);
        return $text === $name ? lang($name, [], 'en') : $text;
    }

    private static function logoData(string $name): string
    {
        // Never read an arbitrary path, SVG, or remote URL from store configuration.
        $root = realpath(FCPATH . 'uploads');
        $file = $name !== '' && basename($name) === $name && $root !== false
            ? realpath($root . DIRECTORY_SEPARATOR . $name) : false;
        if ($file === false || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || !is_file($file)
            || filesize($file) > 1048576) {
            $file = FCPATH . 'images/logo.png';
        }
        $size = @getimagesize($file);
        if ($size === false || $size[0] > 2000 || $size[1] > 2000 || !in_array($size[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF], true)) {
            $file = FCPATH . 'images/logo.png';
            $size = @getimagesize($file);
        }
        return $size === false ? '' : 'data:' . $size['mime'] . ';base64,' . base64_encode(file_get_contents($file));
    }

    public static function payload(array $data, array $settings, string $scope): array
    {
        $period = $data['period'];
        $formatter = new NumberFormatter($settings['number_locale'], NumberFormatter::DECIMAL);
        $precision = max(2, totals_decimals());
        $formatter->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, $precision);
        $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $precision);
        $formatter->setAttribute(NumberFormatter::GROUPING_USED, !empty($settings['thousands_separator']) ? 1 : 0);
        // The document declares its currency once. Keeping signs attached to numbers
        // avoids ambiguous currency/sign ordering in an RTL financial table.
        $money = static fn ($value): string => $value === null ? '—' : $formatter->format((float) $value);
        $label = CustomerStatementExport::label(...);
        $summary = [
            [lang('AccountPayment.period_start'), $money($period['opening'])],
            [lang('AccountPayment.debts'), $money($period['totals']['invoice'])],
        ];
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
                $ledger['rows'][] = [$entry['occurred_at'], CustomerStatementExport::kindLabel($entry['kind']),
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
        return [
            'scope' => $scope, 'printFont' => PrintFontPolicy::selected($settings), 'rtl' => preg_match('/^(ar|fa|he|ur|ckb)(-|$)/i', current_language_code()) === 1,
            'title' => lang('Receivables.statement'), 'scopeLabel' => self::label($scope),
            'storeName' => $data['storeName'], 'address' => $settings['address'] ?? '', 'phone' => $settings['phone'] ?? '',
            'logo' => self::logoData((string) ($settings['company_logo'] ?? '')),
            'customerName' => $data['customerName'],
            'period' => $data['all'] ? $label('all') . ' · ' . $label('to') . ' ' . $data['to']
                : $label('from') . ' ' . $data['from'] . ' · ' . $label('to') . ' ' . $data['to'],
            'currency' => $data['currencyCode'] ?: $settings['currency_symbol'], 'summary' => $summary, 'ledger' => $ledger,
            'details' => $details, 'orientation' => $details !== null && count($details['fields']) > 8 ? 'landscape' : 'portrait', 'page' => self::label('page'),
        ];
    }
}
