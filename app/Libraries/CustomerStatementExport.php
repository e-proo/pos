<?php

namespace App\Libraries;

use RuntimeException;
use ZipArchive;

final class CustomerStatementExport
{
    public const MAX_MOVEMENTS = 5000;

    public static function label(string $key): string
    {
        $domain = in_array($key, ['all', 'customer', 'limit', 'movement_reference', 'xlsx_unavailable', 'contact_exports', 'contact_limit'], true)
            ? 'CustomerStatementExport' : 'ReceivableStatement';
        $tag = $domain . '.' . $key;
        $text = lang($tag);
        return $text === $tag ? lang($tag, [], 'en') : $text;
    }

    public static function kindLabel(string $kind, ?array $entry = null): string
    {
        if ($kind === 'collection' && !empty($entry['correction_scope'])) {
            return lang('CollectionCorrections.' . (bccomp($entry['amount'],'0',2)>0
                ? ($entry['correction_scope']==='refund'?'returned':'reversal') : 'replacement'));
        }
        return match ($kind) {
            'invoice' => lang('AccountPayment.invoice_debt'),
            'opening_entry' => lang('OpeningBalances.record'),
            default => lang('ReceivableStatement.' . $kind),
        };
    }

    /** @return array{original:string, movement:string} */
    public static function reference(array $entry): array
    {
        if ($entry['kind'] === 'collection' && $entry['sale_id'] === null && $entry['opening_id'] === null) {
            return ['original' => lang('AccountPayment.account'), 'movement' => '#' . $entry['entry_id']];
        }
        $original = (string) ($entry['invoice_number'] ?? '');
        if ($original === '') {
            $original = $entry['sale_id'] !== null ? 'POS ' . $entry['sale_id']
                : lang('OpeningBalances.record') . ($entry['opening_id'] === null ? '' : ' #' . $entry['opening_id']);
        }
        return [
            'original' => $original,
            'movement' => match ($entry['kind']) {
                'collection' => '#' . $entry['entry_id'],
                'return' => 'POS ' . $entry['entry_id'],
                default => '',
            },
        ];
    }

    /** A single presentation matrix; positions marked numeric never contain user text. */
    private static function rows(array $data): iterable
    {
        $label = self::label(...);
        $period = $data['period'];
        yield [[$label('customer'), $data['customerName'], '#' . $data['customerId']], []];
        yield [[$label('from'), $data['all'] ? $label('all') : $data['from'], $label('to'), $data['to'], $data['currencyCode']], []];
        if (isset($data['flat'])) {
            $flat = $data['flat'];
            $fields = array_keys($flat['columns']);
            $numeric = array_keys(array_filter($fields, static fn ($key) => in_array($key, CustomerStatementFlat::NUMERIC, true)));
            yield [[lang('AccountPayment.purchases'), CustomerStatementFlat::label('note')], []];
            yield [array_values($flat['columns']), []];
            foreach ($flat['rows'] as $row) {
                yield [array_map(static fn ($key) => $row[$key] ?? '—', $fields), $numeric];
            }
            yield [[CustomerStatementFlat::label('collections')], []];
            yield [$flat['collectionColumns'], []];
            foreach ($flat['collections'] as $row) yield [$row, [3]];
            yield [[CustomerStatementFlat::label('summary'), CustomerStatementFlat::label('whole_period')], []];
            foreach ($flat['summary'] as [$title, $amount]) yield [[$title, $amount ?? '—'], [1]];
            return;
        }
        yield [[lang('AccountPayment.period_start'), $period['opening']], [1]];
        if (!empty($data['purchaseSummary'])) {
            yield [[CustomerStatementFlat::label('purchase_total'), $data['purchaseSummary']['invoice_total']], [1]];
            yield [[lang('CustomerActivity.paid_at_sale'), $data['purchaseSummary']['paid_at_sale']], [1]];
            yield [[CustomerStatementFlat::label('refund'), $data['purchaseSummary']['cash_refunded'] ?? '—'], [1]];
        }
        yield [[lang('AccountPayment.debts'), $period['totals']['invoice']], [1]];
        yield [[lang('AccountPayment.opening_entries'), $period['totals']['opening_entry']], [1]];
        yield [[lang('Receivables.collected'), $period['totals']['collection']], [1]];
        yield [[lang('Receivables.credited'), $period['totals']['return']], [1]];
        yield [[$label('closing'), $period['closing']], [1]];
        yield [[lang('Receivables.date'), $label('type'), $label('reference'), $label('movement_reference'), $label('amount'), $label('running')], []];
        foreach ($period['entries'] as $entry) {
            $ref = self::reference($entry);
            yield [[$entry['occurred_at'], self::kindLabel($entry['kind'], $entry), $ref['original'], $ref['movement'], $entry['amount'], $entry['balance']], [4, 5]];
        }
        if (!empty($data['purchases'])) {
            yield [[lang('AccountPayment.purchases'), lang('AccountPayment.note')], []];
            foreach ($data['purchases'] as $document) {
                $info = self::document($document);
                yield [[$info['title'], $info['reference'], $document['occurred_at'], $info['original']], []];
                yield [array_values(self::columns()), []];
                foreach ($document['lines'] as $line) {
                    yield [[$line['product'], $line['quantity'], $line['price'], $line['discount'], $line['subtotal']], [1, 2, 3, 4]];
                }
                foreach ($info['summary'] as $key => $value) {
                    yield [[lang('AccountPayment.' . $key), $value ?? '—'], [1]];
                }
            }
        }
    }

    public static function columns(): array
    {
        $columns = [];
        foreach (['product', 'quantity', 'price', 'discount', 'subtotal'] as $key) {
            $columns[$key] = lang('AccountPayment.' . $key);
        }
        return $columns;
    }

    public static function document(array $row): array
    {
        $return = $row['kind'] === 'returns';
        $title = $return ? lang('AccountPayment.return')
            : lang('AccountPayment.invoice') . ' · ' . lang('CustomerActivity.' . $row['payment_class']);
        if ($return && isset($row['refund_channel']) && in_array($row['refund_channel'], ['cash', 'bank'], true)) {
            $title .= ' · ' . lang('LinkedReturn.channel') . ': ' . lang('CustomerActivity.' . $row['refund_channel']);
        }
        $reference = $row['reference'] ?: 'POS ' . $row['id'];
        $original = !empty($row['original_sale_id']) ? lang('AccountPayment.original') . ' '
            . ($row['original_reference'] ?: 'POS ' . $row['original_sale_id']) : '';
        $summary = [];
        foreach (['tax', 'adjustment'] as $key) {
            if (bccomp($row[$key], '0', 4) !== 0) {
                $summary[$key] = $row[$key];
            }
        }
        $summary += $return
            ? ['return_total' => $row['return_total'], 'refund' => $row['cash_refunded'], 'credit' => $row['debt_credit']]
            : ['total' => $row['invoice_total'], 'paid' => $row['paid_at_sale'], 'debt' => $row['original_due']];
        return compact('title', 'reference', 'original', 'summary');
    }

    private static function csvText(string $value): string
    {
        // Check after leading whitespace, formatting marks and control characters.
        return preg_match('/\A[\p{Z}\p{C}]*[=+@-]|\A[\t\r\n]/u', $value) ? "'" . $value : $value;
    }

    public static function csv(array $data): string
    {
        return self::csvRows(self::rows($data));
    }

    public static function csvRows(iterable $rows): string
    {
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, "\xEF\xBB\xBF");
        foreach ($rows as [$values, $numeric]) {
            foreach ($values as $i => &$value) {
                if (!in_array($i, $numeric, true)) {
                    $value = self::csvText((string) $value);
                }
            }
            unset($value);
            fputcsv($stream, $values, ',', '"', '', "\r\n");
        }
        rewind($stream);
        $content = stream_get_contents($stream);
        fclose($stream);
        return $content;
    }

    public static function xlsx(array $data, bool $rtl): string
    {
        return self::xlsxRows(self::rows($data), $rtl);
    }

    public static function xlsxRows(iterable $rows, bool $rtl): string
    {
        $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/';
        $pkg = 'http://schemas.openxmlformats.org/package/2006/relationships';
        $sheet = '<worksheet xmlns="' . $ns . '"><sheetViews><sheetView workbookViewId="0" rightToLeft="'
            . (int) $rtl . '"/></sheetViews><cols><col min="1" max="4" width="25" customWidth="1"/>'
            . '<col min="5" max="11" width="19" customWidth="1"/></cols><sheetData>';
        $number = 0;
        foreach ($rows as [$values, $numeric]) {
            $sheet .= '<row r="' . ++$number . '">';
            foreach ($values as $i => $value) {
                $cell = chr(65 + $i) . $number;
                $text = htmlspecialchars((string) $value, ENT_XML1 | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8');
                // Do not turn arbitrary text into formulas or identifiers into numbers.
                // Excel has at most 15 significant decimal digits; retain large exact amounts as text.
                $sheet .= in_array($i, $numeric, true) && preg_match('/\A-?\d{1,13}\.\d{2}\z/', $text)
                    ? '<c r="' . $cell . '"><v>' . $text . '</v></c>'
                    : '<c r="' . $cell . '" t="inlineStr"><is><t xml:space="preserve">' . $text . '</t></is></c>';
            }
            $sheet .= '</row>';
        }
        $files = [
            '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
            '_rels/.rels' => '<Relationships xmlns="' . $pkg . '"><Relationship Id="rId1" Type="' . $rel
                . 'officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => '<workbook xmlns="' . $ns . '" xmlns:r="' . rtrim($rel, '/') . '"><sheets>'
                . '<sheet name="Statement" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="' . $pkg . '"><Relationship Id="rId1" Type="' . $rel
                . 'worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
            'xl/worksheets/sheet1.xml' => $sheet . '</sheetData></worksheet>',
        ];
        $file = tempnam(sys_get_temp_dir(), 'pos-xlsx-');
        if ($file === false) {
            throw new RuntimeException('Could not create statement workbook.');
        }
        try {
            $zip = new ZipArchive();
            if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not open statement workbook.');
            }
            try {
                foreach ($files as $name => $xml) {
                    if (!$zip->addFromString($name, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . $xml)) {
                        throw new RuntimeException('Could not write statement workbook.');
                    }
                }
            } finally {
                $closed = $zip->close();
            }
            if (!$closed || ($bytes = file_get_contents($file)) === false) {
                throw new RuntimeException('Could not finish statement workbook.');
            }
            return $bytes;
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }
}
