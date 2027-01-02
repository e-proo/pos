<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Models\Employee;
use App\Models\PurchaseFxRate;
use App\Models\PurchaseSupplierReport;
use App\Models\SupplierPayable;

/**
 * Navigation placement does not alter the legacy receiving grants enforced by
 * the purchase controllers. Users with only those grants keep their destinations.
 */
final class PurchaseNavigation
{
    public static function destinations(Employee $employee, int $person): array
    {
        $receiving = $employee->has_module_grant('receivings', $person);
        $admin     = $receiving && $employee->isAdmin($person);
        $allowed   = static fn (string $grant): bool => $receiving && ($admin || $employee->has_grant($grant, $person));

        $destinations = array_filter([
            'register' => $receiving ? self::entry('receivings', 'Module.receivings') : null,
            'quick'    => $receiving ? self::entry('quick_receipts', 'ReceivingUi.nav_quick') : null,
            'history'  => $employee->has_module_grant('reports', $person) && $employee->has_grant('reports_receivings', $person)
                ? self::entry('reports/detailed_receivings', 'Reports.detailed_receivings_report') : null,
            'supplier_directory' => $employee->has_module_grant('suppliers', $person) ? self::entry('suppliers', 'Module.suppliers') : null,
            'payables'           => $allowed(SupplierPayable::PERMISSION) ? self::entry('supplier-payables', 'ReceivingUi.nav_payables') : null,
            'reports'            => $allowed(PurchaseSupplierReport::PERMISSION) ? self::entry('purchase-supplier-reports', 'ReceivingUi.nav_reports') : null,
            'items'              => $employee->has_module_grant('items', $person) ? self::entry('items', 'Module.items') : null,
            'negative'           => $employee->has_module_grant('items', $person) ? self::entry('items/negativeStock', 'NegativeStock.title') : null,
            'rates'              => $allowed(PurchaseFxRate::PERMISSION) ? self::entry('purchase-fx', 'ReceivingUi.nav_rates') : null,
            'pricing'            => $admin ? self::entry('fx-retail', 'ReceivingUi.nav_pricing') : null,
            'controls'           => $admin ? self::entry('receivings/stockControl', 'ReceivingUi.nav_controls') : null,
            'report_directory'   => $employee->has_module_grant('reports', $person) ? self::entry('reports', 'Module.reports') : null,
        ], static fn (?array $entry): bool => $entry !== null);
        $arabic = str_starts_with(current_language_code(), 'ar');

        foreach (['items' => ['قائمة الأصناف', 'Item catalog'], 'register' => ['استلام فاتورة', 'Receive invoice'], 'supplier_directory' => ['قائمة الموردين', 'Supplier directory']] as $key => [$ar, $en]) {
            if (isset($destinations[$key])) {
                $destinations[$key]['label'] = $arabic ? $ar : $en;
            }
        }
        if (isset($destinations['history'])) {
            $destinations['history']['label'] = str_starts_with(current_language_code(), 'ar') ? 'سجل الاستلام والمرتجعات' : 'Receiving and returns history';
        }

        return $destinations;
    }

    public static function sections(string $active, array $available): array
    {
        $keys = match ($active) {
            'register', 'quick', 'history'   => ['register', 'quick'],
            'supplier_directory', 'payables' => ['supplier_directory', 'payables'],
            'reports', 'report_directory'    => ['report_directory', 'reports'],
            default                          => ['items', 'negative', 'pricing', 'rates', 'controls'],
        };
        // Link order is defined by task order rather than database sort.
        $result = [];

        foreach ($keys as $key) {
            if (isset($available[$key])) {
                $result[$key] = $available[$key];
            }
        }

        return $result;
    }

    private static function entry(string $path, string $label): array
    {
        return ['path' => $path, 'href' => site_url($path), 'label' => lang($label)];
    }
}
