<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * Presentation map only. The route controllers and existing module grants own authorization.
 */
final class AppNavigation
{
    private const GROUPS = [
        'overview'  => ['home'],
        'selling'   => ['sales', 'customers', 'giftcards'],
        'stock'     => ['items', 'receivings', 'item_kits', 'attributes', 'fx-retail', 'purchase-fx', 'stock-controls'],
        'suppliers' => ['suppliers', 'supplier-payables'],
        'accounts'  => ['cash_drawers', 'cashups', 'admin_cashups', 'expenses', 'expenses_categories'],
        'reports'   => ['reports', 'purchase-supplier-reports'],
        'office'    => ['office', 'employees', 'config', 'taxes', 'messages', 'plugins', 'timeclocks', 'timeclocks_categories'],
    ];

    /**
     * Every authorized destination occurs exactly once; extension modules are never lost.
     *
     * @param list<string> $visible
     */
    public static function groups(array $visible): array
    {
        $remaining = array_values(array_unique($visible));
        $groups    = [];

        foreach (self::GROUPS as $group => $modules) {
            $matched = array_values(array_intersect($modules, $remaining));
            if ($matched !== []) {
                $groups[$group] = $matched;
            }
            $remaining = array_values(array_diff($remaining, $matched));
        }
        if ($remaining !== []) {
            $groups['other'] = $remaining;
        }

        return $groups;
    }

    public static function active(string $prefix, array $visible, string $action = ''): ?string
    {
        $parents = match ($prefix) {
            'quick_receipts', 'purchase-invoices' => ['receivings'],
            'receivings'                          => strtolower($action) === 'stockcontrol' ? ['stock-controls', 'items', 'receivings'] : ['receivings'],
            'purchase-fx', 'fx-retail'            => [$prefix, 'items', 'receivings'],
            'supplier-payables'                   => ['supplier-payables', 'suppliers', 'receivings'],
            'purchase-supplier-reports'           => ['purchase-supplier-reports', 'reports', 'receivings'],
            'opening-balances'                    => ['customers'],
            'collections'                         => ['customers', 'sales'],
            'inventory'                           => ['items'],
            'configs'                             => ['config'],
            default                               => [$prefix],
        };

        foreach ($parents as $parent) {
            if (in_array($parent, $visible, true)) {
                return $parent;
            }
        }

        return null;
    }

    public static function groupLabel(string $group, bool $rtlArabic): string
    {
        [$arabic, $english] = match ($group) {
            'overview'  => ['الرئيسية', 'Overview'],
            'selling'   => ['البيع والعملاء', 'Sales and customers'],
            'stock'     => ['المخزون والمشتريات', 'Inventory and purchases'],
            'suppliers' => ['الموردون', 'Suppliers'],
            'accounts'  => ['الحسابات والصندوق', 'Accounts and cash'],
            'reports'   => ['التقارير', 'Reports'],
            'office'    => ['الإدارة', 'Administration'],
            default     => ['أقسام أخرى', 'Other sections'],
        };

        return $rtlArabic ? $arabic : $english;
    }
}
