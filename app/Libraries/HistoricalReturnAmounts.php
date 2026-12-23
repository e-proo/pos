<?php

namespace App\Libraries;

/** Allocates stored invoice amounts by cumulative returned quantity. No current tax rate,
 * customer taxability or catalog price participates in the financial result. */
final class HistoricalReturnAmounts
{
    public static function round(string $value, int $scale): string
    {
        $half = '0.' . str_repeat('0', $scale) . '5';
        return bcadd($value, bccomp($value, '0', 8) < 0 ? '-' . $half : $half, $scale);
    }

    private static function share(string $amount, string $quantity, string $whole, int $scale): string
    {
        if (bccomp($quantity, $whole, 3) === 0) return bcadd($amount, '0', $scale);
        return self::round(bcdiv(bcmul($amount, $quantity, 12), $whole, 12), $scale);
    }

    private static function slice(string $amount, string $before, string $quantity, string $whole, int $scale): string
    {
        return bcsub(self::share($amount, bcadd($before, $quantity, 3), $whole, $scale),
            self::share($amount, $before, $whole, $scale), $scale);
    }

    private static function key(array $tax, bool $group): string
    {
        return json_encode([(string)$tax['tax_type'], bcadd((string)$tax[$group ? 'tax_rate' : 'percent'], '0', 4),
            (string)$tax[$group ? 'tax_group' : 'name']], JSON_THROW_ON_ERROR);
    }

    /**
     * Reconstruct original discounted line values using the stored checkout amount and
     * historical tax groups. Reject old/inconsistent records instead of inventing a value.
     * Allocation is cumulative so returning the last unit releases exact residual cents.
     */
    public static function calculate(array $lines, array $groups, array $itemTaxes, array $selected,
        array $priorQuantities, string $originalTotal, ?int $previousScale = null): ?array
    {
        ksort($lines);
        ksort($selected);
        $excluded = '0.0000';
        $groupRows = [];
        foreach ($groups as $group) {
            $type = (string)$group['tax_type'];
            if (!in_array($type, ['0','1'], true) || bccomp((string)$group['sale_tax_amount'], '0', 4) < 0) return null;
            $key = self::key($group, true);
            if (isset($groupRows[$key])) return null;
            $groupRows[$key] = $group;
            if ($type === '1') $excluded = bcadd($excluded, $group['sale_tax_amount'], 4);
        }
        ksort($groupRows);
        $target = bcsub($originalTotal, $excluded, 4);
        if (bccomp($target,'0',4)<0) return null;
        // Sale_lib rounds percentage and fixed discounts at the invoice currency
        // precision. Find a reconstruction matching actual paid + original debt.
        $nets = null;
        $currency = min(2, max(0, (int)totals_decimals()));
        foreach ([0, 1, 2, 3, 4] as $scale) {
            $candidate = [];
            $sum = '0.00000000';
            foreach ($lines as $number => $line) {
                $quantity = (string)$line['quantity_purchased'];
                $gross = bcmul($quantity, $line['item_unit_price'], 8);
                $discount = (string)$line['discount'];
                if (bccomp($gross,'0',8)<0 || bccomp($discount,'0',8)<0 || bccomp($quantity,'0',3)<=0) return null;
                $rawDiscount = (int)$line['discount_type'] === PERCENT
                    ? bcdiv(bcmul($gross, $discount, 12), '100', 12)
                    : bcmul($quantity, $discount, 8);
                $net = bcsub($gross, self::round($rawDiscount, $scale), 8);
                if (bccomp($net,'0',8)<0) return null;
                $candidate[$number] = $net;
                $sum = bcadd($sum,$net,8);
            }
            // Checkout settles at the currency precision. Match its committed amount,
            // then allocate any sub-cent residual across lines deterministically.
            if (bccomp(self::round($sum, max($scale,2)), $target, 4) === 0
                || bccomp($sum, $target, 4) === 0
                || bccomp(self::round($sum, $scale), $target, 4) === 0) {
                $nets = $candidate;
                break;
            }
        }
        if ($nets === null) return null;
        $moneyScale = $previousScale ?? $currency;
        if (bccomp($target, bcadd($target,'0',$moneyScale),4)!==0
            || bccomp($originalTotal, bcadd($originalTotal,'0',$moneyScale),4)!==0) $moneyScale=2;
        foreach ($groupRows as $group) if ((string)$group['tax_type']==='1'
            && bccomp($group['sale_tax_amount'],bcadd($group['sale_tax_amount'],'0',$moneyScale),4)!==0) $moneyScale=2;
        if (bccomp($target,bcadd($target,'0',$moneyScale),4)!==0) return null;
        if ($previousScale !== null && $moneyScale !== $previousScale) return null;
        $sum='0';
        foreach ($nets as $net) $sum=bcadd($sum,$net,8);
        $prefix='0'; $previous='0';
        foreach ($nets as $number=>$net) {
            $prefix=bcadd($prefix,$net,8);
            $cumulative=bccomp($sum,'0',8)===0 ? '0' : self::round(bcdiv(bcmul($target,$prefix,12),$sum,12),$moneyScale);
            $nets[$number]=bcsub($cumulative,$previous,$moneyScale);
            $previous=$cumulative;
        }
        if (bccomp($previous,$target,4)!==0) return null;

        $byGroup=[];
        foreach ($itemTaxes as $index=>$tax) {
            $number=(int)$tax['line'];
            if (!isset($lines[$number]) || (int)$lines[$number]['item_id'] !== (int)$tax['item_id']
                || bccomp($tax['item_tax_amount'],'0',4)<0) return null;
            $key=self::key($tax,false);
            // Zero-rate details are not necessarily recorded in sale_taxes.
            if (!isset($groupRows[$key])) {
                if (bccomp($tax['item_tax_amount'],'0',4)!==0) return null;
                continue;
            }
            $byGroup[$key][$index]=$tax;
        }
        $result=['lines'=>[],'taxDetails'=>[[],[]], 'amount'=>'0.00',
            'net'=>'0.0000','included'=>'0.0000','excluded'=>'0.0000','gross'=>'0.0000','scale'=>$moneyScale];
        foreach ($selected as $number=>$selection) {
            $whole=(string)$lines[$number]['quantity_purchased'];
            $quantity=$selection['returned_quantity']; $before=$priorQuantities[$number]??'0';
            $net=self::slice($nets[$number],$before,$quantity,$whole,$moneyScale);
            $gross=self::slice(self::round(bcmul($whole,$lines[$number]['item_unit_price'],8),$moneyScale),$before,$quantity,$whole,$moneyScale);
            $result['lines'][$number]=$selection + ['net'=>$net,'gross'=>$gross,'included'=>'0.0000','excluded'=>'0.0000'];
            $result['net']=bcadd($result['net'],$net,4);
            $result['gross']=bcadd($result['gross'],$gross,4);
        }
        foreach ($groupRows as $key=>$group) {
            $details=$byGroup[$key]??[];
            uasort($details,static fn($a,$b)=>[(int)$a['line'],(string)$a['name'],(string)$a['percent']]<=>[(int)$b['line'],(string)$b['name'],(string)$b['percent']]);
            $weight='0.0000';
            foreach ($details as $detail) $weight=bcadd($weight,$detail['item_tax_amount'],4);
            if (bccomp($weight,'0',4)===0) {
                if (bccomp($group['sale_tax_amount'],'0',4)!==0) return null;
                continue;
            }
            $isExcluded=(string)$group['tax_type']==='1';
            $taxScale=$isExcluded?$moneyScale:4;
            if (bccomp($group['sale_tax_amount'],bcadd($group['sale_tax_amount'],'0',$taxScale),4)!==0) return null;
            $prefix='0'; $prevTax='0'; $prevBasis='0'; $returnedTax='0'; $returnedBasis='0';
            foreach ($details as $detail) {
                $prefix=bcadd($prefix,$detail['item_tax_amount'],4);
                $cumulativeTax=self::round(bcdiv(bcmul($group['sale_tax_amount'],$prefix,12),$weight,12),$taxScale);
                $cumulativeBasis=self::round(bcdiv(bcmul($group['sale_tax_basis'],$prefix,12),$weight,12),4);
                $allocatedTax=bcsub($cumulativeTax,$prevTax,$taxScale);
                $allocatedBasis=bcsub($cumulativeBasis,$prevBasis,4);
                $prevTax=$cumulativeTax; $prevBasis=$cumulativeBasis;
                $number=(int)$detail['line'];
                if (!isset($selected[$number])) continue;
                $selection=$selected[$number]; $quantity=$selection['returned_quantity'];
                $whole=(string)$lines[$number]['quantity_purchased']; $before=$priorQuantities[$number]??'0';
                $tax=self::slice($allocatedTax,$before,$quantity,$whole,$taxScale);
                $basis=self::slice($allocatedBasis,$before,$quantity,$whole,4);
                $returnedTax=bcadd($returnedTax,$tax,4); $returnedBasis=bcadd($returnedBasis,$basis,4);
                $component=$isExcluded?'excluded':'included';
                $result['lines'][$number][$component]=bcadd($result['lines'][$number][$component],$tax,4);
                // Exact historic group detail, with return cart's line identifier.
                unset($detail['sale_id']);
                $detail['line']=$selection['return_line'];
                $detail['item_tax_amount']=bcsub('0',$tax,4);
                $detail['tax_type']=(string)$detail['tax_type'];
                $result['taxDetails'][1][]=$detail;
            }
            if (bccomp($returnedTax,'0',4)!==0 || bccomp($returnedBasis,'0',4)!==0) {
                unset($group['sale_id'],$group['sales_taxes_id']);
                $group['sale_tax_amount']=bcsub('0',$returnedTax,4);
                $group['sale_tax_basis']=bcsub('0',$returnedBasis,4);
                $group['tax_type']=(string)$group['tax_type'];
                $result['taxDetails'][0][]=$group;
                $component=$isExcluded?'excluded':'included';
                $result[$component]=bcadd($result[$component],$returnedTax,4);
            }
        }
        $result['amount']=bcadd($result['net'],$result['excluded'],2);
        return $result;
    }
}
