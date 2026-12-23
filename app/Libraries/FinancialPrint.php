<?php

namespace App\Libraries;

use InvalidArgumentException;
use Normalizer;
use OverflowException;

/** Read-only projections of the same authorized financial rows used by the screens. */
final class FinancialPrint
{
    public const LIMIT = 5000;
    public const SUPPLIER_COLUMNS = [
        'balances'=>['supplier'=>'supplier','currency'=>'currency','opening'=>'opening','movement'=>'movement','closing'=>'closing',
            'opening_yer'=>'opening_yer','movement_yer'=>'movement_yer','closing_yer'=>'closing_yer','payments_yer'=>'paid_yer','realized'=>'realized'],
        'activity'=>['date'=>'date','supplier'=>'supplier','reference'=>'invoice_ref','invoice_date'=>'invoice_date','kind'=>'kind','currency'=>'currency','amount'=>'movement',
            'historical_yer'=>'historical_yer','payment_reference'=>'payment_ref','original_paid'=>'original_paid','actual_yer'=>'paid_yer','realized'=>'realized'],
        'aging_totals'=>['supplier'=>'supplier','currency'=>'currency','current'=>'current','undated'=>'undated','day_1_30'=>'day_1_30',
            'day_31_60'=>'day_31_60','day_61_90'=>'day_61_90','day_91'=>'day_91','closing'=>'closing'],
        'aging'=>['supplier'=>'supplier','reference'=>'invoice_ref','recognized_date'=>'recognized_date','due_date'=>'due','bucket'=>'bucket','currency'=>'currency','open'=>'open',
            'open_yer'=>'historical_yer','estimate_rate'=>'rate','estimate_yer'=>'estimate_yer','unrealized'=>'unrealized'],
        'drawer'=>['cashup_id'=>'drawer_id','count'=>'count','out'=>'out','returned'=>'returned','net'=>'net'],
    ];

    public static function label(string $key): string
    {
        $tag = 'FinancialPrint.' . $key;
        $text = lang($tag);
        return ($text === $tag || $text === '') ? lang($tag, [], 'en') : $text;
    }

    public static function plain(mixed $value): string
    {
        if ($value === null) return '—';
        return trim(html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public static function headers(array $headers): array
    {
        $result = [];
        foreach ($headers as $header) {
            $key = array_key_first($header);
            $label = (string) $header[$key];
            if ($label !== '' && !in_array($key, ['edit','delete','receipt','invoice','checkbox'], true)) {
                $result[$key] = self::plain($label);
            }
        }
        return $result;
    }

    public static function selected(array $allowed, mixed $selection): array
    {
        if ($selection === null) return $allowed;
        if (!is_array($selection) || $selection === [] || count($selection) > count($allowed)) throw new InvalidArgumentException('columns');
        $selected = [];
        foreach ($selection as $key) {
            if (!is_string($key) || !array_key_exists($key, $allowed) || array_key_exists($key, $selected)) throw new InvalidArgumentException('columns');
            $selected[$key] = $allowed[$key];
        }
        return $selected;
    }

    public static function table(array $headers, array $rows, string $title = '', array $numeric = []): array
    {
        $keys = array_keys($headers);
        $indices = [];
        foreach ($keys as $index => $key) if (in_array($key,$numeric,true)) $indices[] = $index;
        $weights = array_map(static fn($key) => in_array($key,['description','customer_name','supplier','supplier_name','reference','payment_reference','payment_type','note'],true) ? 1.7 : 1, $keys);
        return ['type'=>'table','title'=>$title,'columns'=>array_values($headers),'rows'=>array_map(
            static fn($row)=>array_map(static fn($key)=>self::plain($row[$key] ?? null),$keys),$rows),
            'numeric'=>$indices,'weights'=>$weights,'empty'=>self::label('empty')];
    }

    public static function money(mixed $value, array $settings): string
    {
        return PurchasePrint::decimal($value,$settings);
    }

    public static function pairs(array $values, string $title = ''): array
    {
        return ['type'=>'summary','title'=>$title,'values'=>$values,'emphasizeLast'=>true];
    }

    public static function document(array $settings, string $title, array $sections, array $options = []): array
    {
        $count = 0;
        foreach ($sections as $section) if ($section['type'] === 'table') $count += count($section['rows']);
        if ($count > self::LIMIT) throw new OverflowException('print_limit');
        return PrintDocument::document($settings,$title,$sections,$options);
    }

    public static function filterNote(array $filters, string $search, array $labels): string
    {
        $values = [];
        foreach ($labels as $key=>$label) if (!empty($filters[$key])) $values[] = $label;
        return self::label('filter') . ': ' . ($values ? implode(' · ',$values) : self::label('all')) .
            ($search !== '' ? ' · ' . self::label('search') . ': ' . self::plain($search) : '');
    }

    public static function grid(array $settings, string $title, array $headings, array $rows, array $summary,
        array $payments, array $filters, string $search, array $filterLabels, array $numeric, mixed $columns, string $note = ''): array
    {
        $headers = self::selected(self::headers($headings),$columns);
        $sections = [['type'=>'text','text'=>self::filterNote($filters,$search,$filterLabels)],self::table($headers,$rows,'',$numeric)];
        if ($summary !== []) $sections[] = self::pairs($summary,self::label('full_totals'));
        if ($payments !== []) $sections[] = self::pairs($payments,self::label('payment_breakdown'));
        if ($note !== '') $sections[] = ['type'=>'text','text'=>$note];
        return self::document($settings,$title,$sections,[
            'period'=>rawurldecode((string)($filters['start_date'] ?? '')) . ' – ' . rawurldecode((string)($filters['end_date'] ?? '')),
            'currency'=>(string)($settings['currency_code'] ?? ''), 'paper'=>'a4',
        ]);
    }

    public static function supplierRows(array $data, string $section): array
    {
        return match($section) {
            'balances'=>$data['totals'],
            'activity'=>array_map(static fn($event)=>$event+['original_paid'=>isset($event['payment_amount']) ?
                $event['payment_amount'] . ' ' . $event['payment_currency'] : null],$data['activity']),
            'drawer'=>$data['cash'],
            default=>$data[$section],
        };
    }

    public static function supplierCell(string $section, string $key, mixed $value): string
    {
        if ($section === 'aging' && $key === 'estimate_yer' && $value === null) return lang('PurchaseSupplierReports.missing');
        return in_array($key,['kind','bucket'],true) && $value !== null ? lang('PurchaseSupplierReports.' . $value) : self::plain($value);
    }

    private static function normalize(string $value): string
    {
        $value = Normalizer::normalize($value,Normalizer::FORM_KD) ?: $value;
        $value = preg_replace('/[\x{061c}\x{200e}\x{200f}\x{0640}\p{M}]/u','',$value);
        return mb_strtolower(trim(strtr($value,array_combine(
            preg_split('//u','٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹',-1,PREG_SPLIT_NO_EMPTY),str_split('01234567890123456789')
        ))));
    }

    public static function supplier(array $settings, array $data, array $filters, array $scopes, string $scope,
        mixed $selected = null, string $search = '', string $sort = '', string $order = 'asc'): array
    {
        if ($scope !== 'all' && !in_array($scope,$scopes,true)) throw new InvalidArgumentException('scope');
        $wanted = $scope === 'all' ? $scopes : [$scope];
        $sections = [];
        $supplier = $filters['supplier_id'] === '' ? self::label('all') : '#' . $filters['supplier_id'];
        $currency = $filters['currency'] === '' ? self::label('all') : $filters['currency'];
        $sections[] = ['type'=>'text','text'=>lang('PurchaseSupplierReports.supplier_id') . ': ' . $supplier . ' · ' .
            lang('PurchaseSupplierReports.currency') . ': ' . $currency . ($search !== '' && $scope !== 'all' ? ' · ' . self::label('search') . ': ' . self::plain($search) : '')];
        foreach ($wanted as $section) {
            $columns = self::SUPPLIER_COLUMNS[$section];
            $labels = array_map(static fn($key)=>lang('PurchaseSupplierReports.' . $key),$columns);
            $headers = self::selected($labels,$scope === 'all' ? null : $selected);
            $dataRows = [];
            foreach (self::supplierRows($data,$section) as $row) {
                $formatted = [];
                foreach ($columns as $key=>$label) $formatted[$key] = self::supplierCell($section,$key,$row[$key] ?? null);
                $dataRows[] = $formatted;
            }
            if ($scope !== 'all' && $search !== '') {
                $words = preg_split('/\s+/u',self::normalize($search),-1,PREG_SPLIT_NO_EMPTY);
                $dataRows = array_values(array_filter($dataRows,static function ($row) use ($words) {
                    $text = self::normalize(implode(' ',$row));
                    foreach ($words as $word) if (!str_contains($text,$word)) return false;
                    return true;
                }));
            }
            if ($scope !== 'all' && isset($columns[$sort])) {
                $collator = new \Collator(current_language_code());
                usort($dataRows,static function ($a,$b) use ($sort,$order,$collator) {
                    $left=$a[$sort];$right=$b[$sort];
                    $cmp = is_numeric($left) && is_numeric($right) ? bccomp($left,$right,8) : $collator->compare($left,$right);
                    return ($order === 'desc' ? -1 : 1) * $cmp;
                });
            }
            $numeric=array_values(array_diff(array_keys($headers),['supplier','currency','reference','invoice_date','date','kind','payment_reference','recognized_date','due_date','bucket','cashup_id']));
            $table=self::table($headers,$dataRows,lang('PurchaseSupplierReports.' . $section),$numeric);
            if ($section === 'drawer' || $section === 'aging') $table['note']=lang('PurchaseSupplierReports.' . ($section === 'drawer' ? 'drawer_note' : 'estimates_note'));
            $sections[]=$table;
            // The outside-drawer amount belongs to the entire server-filtered report, not a local table search.
            if ($section==='drawer' && !empty($data['cash_excluded']) && ($scope==='all' || $search==='')) {
                $pairs=[];foreach ($data['cash_excluded'] as $code=>$amount) $pairs[]=[$code,(string)$amount];
                $sections[]=self::pairs($pairs,lang('PurchaseSupplierReports.cash_excluded'));
            }
        }
        return self::document($settings,lang('PurchaseSupplierReports.title'),$sections,[
            'period'=>$filters['from'].' – '.$filters['through'],'orientation'=>'landscape','paper'=>'a4',
            'scopeLabel'=>$scope === 'all' ? self::label('all_sections') : lang('PurchaseSupplierReports.' . $scope),
        ]);
    }

    private static function drawerKind(string $type): string
    {
        $key=match($type) {
            'deposit','withdraw'=>$type,'return'=>'type_refund','supplier'=>'type_supplier_payment','supplier_reversal'=>'type_supplier_reversal',
            'sale','collection','refund','expense','supplier_payment','opening_collection','cash','bank','check','other','debt'=>'type_'.$type,default=>null,
        };
        return $key === null ? $type : lang('CashDrawers.' . $key);
    }

    public static function shift(array $settings,array $detail,array $totals,array $movements,string $scope = 'all',array $historicalCorrections = []): array
    {
        $t=static fn($k)=>lang('CashDrawers.'.$k);
        $m=static fn($v)=>self::money($v,$settings);
        $active=empty($detail['closed_at']);
        $meta=[[$t('opened_by'),$detail['opened_by'].' · '.$detail['opened_at']]];
        if (!$active) $meta[]=[$t('closed_by'),($detail['closed_by'] ?? '').' · '.$detail['closed_at']];
        if (!$active && !empty($detail['note'])) $meta[]=[$t('note'),self::plain($detail['note'])];
        $channels=[];
        foreach (['cash','bank','check'] as $key) {
            $expected=$active?$totals[$key]:$detail['expected_'.$key];
            $counted=$active?null:($detail['counted_'.$key]??null);
            $channels[]=['channel'=>$t($key==='cash'?'type_cash':$key),'expected'=>$m($expected),'counted'=>$counted===null?'—':$m($counted),
                'difference'=>$counted===null?'—':$m(bcsub((string)$counted,(string)$expected,4))];
        }
        $cash=[[$t('opening_cash'),$m($detail['opening_cash'])]];
        foreach(['cash_sales','cash_collections','deposits','withdrawals','cash_expenses','supplier_cash'] as $key) $cash[]=[$t($key),$m($totals[$key])];
        $cash[]=[$t('expected_cash'),$m($active?$totals['cash']:$detail['expected_cash'])];
        $other=[];
        foreach(['bank_expenses','check_expenses','other_expenses','debt','debt_collections','debt_returns'] as $key) {
            $other[]=[$t($key==='debt_returns'?'type_debt_return':$key),$m($totals[$key])];
        }
        $other[]=[$t('type_other'),$m(bcsub($totals['other'],$totals['other_expenses'],4))];
        $sections=[self::pairs($meta),self::table(['channel'=>$t('other_balances'),'expected'=>$t('expected'),'counted'=>$t('counted'),'difference'=>$t('difference')],$channels,self::label('reconciliation'),['expected','counted','difference']),
            self::pairs($cash,$t('cash_breakdown')),self::pairs($other,$t('other_balances')),['type'=>'text','text'=>$t('not_cash')]];
        if ($scope==='all') {
            $rows=array_map(static fn($r)=>['id'=>$r['id'],'date'=>$r['occurred_at'],'kind'=>self::drawerKind($r['kind']),
                'channel'=>self::drawerKind($r['channel']),'actor'=>$r['actor_name'],'amount'=>$m($r['amount']),'note'=>$r['note']??''],$movements);
            $sections[]=self::table(['id'=>lang('Common.id'),'date'=>lang('Common.date'),'kind'=>$t('move'),'channel'=>lang('Sales.payment_type'),'actor'=>lang('Employees.employee'),'amount'=>$t('amount'),'note'=>$t('note')],$rows,$t('moves'),['amount']);
        }
        if ($historicalCorrections !== []) {
            $sections[]=['type'=>'text','text'=>lang('CollectionCorrections.historical')];
            $corrections=array_map(static fn($r)=>['original'=>'#'.$r['original_receipt_id'],'reversal'=>'#'.$r['reversal_receipt_id'],
                'date'=>$r['recorded_at'],'old'=>$m($r['old_amount']),'new'=>$m($r['new_amount'])],$historicalCorrections);
            $sections[]=self::table(['original'=>lang('CollectionCorrections.original'),'reversal'=>lang('CollectionCorrections.reversal'),'date'=>lang('Common.date'),
                'old'=>lang('CollectionCorrections.old_amount'),'new'=>lang('CollectionCorrections.new_amount')],$corrections,lang('CollectionCorrections.audit'),['old','new']);
        }
        return self::document($settings,self::label('shift'),$sections,['subtitle'=>$detail['drawer_name'].' · #'.$detail['id'],'scopeLabel'=>$t($active?'active':'closed'),
            'period'=>$detail['opened_at'].' – '.($detail['closed_at']??date('Y-m-d H:i:s')),'currency'=>(string)($settings['currency_code']??'YER')]);
    }

    public static function drawerHistory(array $settings,array $history): array
    {
        $t=static fn($k)=>lang('CashDrawers.'.$k);
        $m=static fn($v)=>self::money($v,$settings);
        $rows=array_map(static function($r) use($t,$m) {
            $active=empty($r['closed_at']);$counted=$r['counted_cash']??null;$expected=$r['expected_cash']??null;
            return ['id'=>$r['id'],'drawer'=>$r['drawer_name'],'state'=>$t($active?'active':'closed'),'opened'=>$r['opened_at'],'closed'=>$r['closed_at'],
                'opening'=>$m($r['opening_cash']),'expected'=>$active?'—':$m($expected),'counted'=>$active?'—':$m($counted),
                'difference'=>$active||$counted===null||$expected===null?'—':$m(bcsub($counted,$expected,4))];
        },$history);
        return self::document($settings,$t('history'),[self::table(['id'=>lang('Common.id'),'drawer'=>$t('name'),'state'=>self::label('state'),'opened'=>$t('opened_at'),'closed'=>$t('closed_at'),'opening'=>$t('opening_cash'),'expected'=>$t('expected_cash'),'counted'=>$t('counted_cash'),'difference'=>$t('difference')],$rows,'',['opening','expected','counted','difference'])],['orientation'=>'landscape']);
    }

    public static function fxBatch(array $settings,array $batch): array
    {
        $t=static fn($k)=>lang('FxRetail.'.$k);
        $rows=array_map(static fn($line)=>['item'=>$line['name'].' · #'.$line['item_id'].' '.($line['sku']??$line['item_number']??'').' '.($line['unit']??$line['pack_name']??''),
            'old'=>self::money($line['old_price'],$settings),'new'=>self::money($line['new_price'],$settings)],$batch['lines']);
        $sections=[self::table(['item'=>lang('Items.name'),'old'=>$t('price'),'new'=>$t('new')],$rows,'',['old','new'])];
        if (!empty($batch['reason'])) $sections[]=['type'=>'text','text'=>$t('reason').': '.self::plain($batch['reason'])];
        return self::document($settings,$t('batch'),$sections,['subtitle'=>'#'.$batch['batch_id'],'period'=>$batch['recorded_at'].' UTC',
            'scopeLabel'=>!empty($batch['reversed'])?$t('reversed'):(!empty($batch['reverses_batch_id'])?$t('reverse').' #'.$batch['reverses_batch_id']:''),'currency'=>'YER']);
    }
}
