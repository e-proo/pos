<?php

namespace App\Libraries;

use DomainException;

/** Decides how to settle a register cart without writing to its session or ledger. */
final class RegisterCheckout
{
    public static function tender(string $input, int $scale): ?string
    {
        $input = strtr(trim($input), [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٫' => '.', ',' => '.',
        ]);
        if ($input === '') {
            return null;
        }

        $fraction = $scale > 0 ? '(?:\.[0-9]{1,' . $scale . '})?' : '';
        if (!preg_match('/\A[0-9]{1,12}' . $fraction . '\z/D', $input)) {
            throw new DomainException('SalesCheckout.invalid_amount');
        }
        return bcadd($input, '0', $scale);
    }

    public static function settle(
        ?string $entered,
        string $total,
        string $cashTotal,
        string $paid,
        bool $credit,
        int $scale
    ): array {
        $cashDue = bcsub($cashTotal, $paid, $scale);
        $tender = $entered ?? ($credit ? '0' : (bccomp($cashDue, '0', $scale) > 0 ? $cashDue : '0'));
        $paidAfter = bcadd($paid, $tender, $scale);
        if ($credit) {
            $due = bcsub($total, $paidAfter, $scale);
            if (bccomp($due, '0', $scale) <= 0 || bccomp($cashDue, $tender, $scale) <= 0) {
                throw new DomainException('SalesCheckout.credit_not_needed');
            }
        } else {
            $due = bcsub($cashTotal, $paidAfter, $scale);
            if (bccomp($due, '0', $scale) > 0) {
                throw new DomainException('SalesCheckout.short_payment');
            }
        }
        return ['tender' => $tender, 'paid' => $paidAfter, 'due' => $due];
    }
}
