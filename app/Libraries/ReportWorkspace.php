<?php

namespace App\Libraries;

use Config\ReportPermissions;

final class ReportWorkspace
{
    private static ?bool $arabic = null;

    public static function useLocale(string $locale): void
    {
        self::$arabic = str_starts_with($locale, 'ar');
    }

    public static function arabic(): bool
    {
        return self::$arabic ??= str_starts_with(current_language_code(), 'ar');
    }

    public static function text(string $ar, string $en): string
    {
        return self::arabic() ? $ar : $en;
    }

    public static function groups(): array
    {
        return [
            'sales'     => [self::text('المبيعات والأرباح', 'Sales and profit'), 'sales', self::text('حركة البيع، الأصناف، التصنيفات والخصومات.', 'Sales, items, categories and discounts.')],
            'inventory' => [self::text('المخزون والمشتريات', 'Inventory and purchases'), 'box', self::text('الأرصدة والنواقص والاستلام ومبيعات أصناف الموردين.', 'Stock, shortages, receivings and supplier item sales.')],
            'customers' => [self::text('العملاء', 'Customers'), 'people', self::text('مبيعات العملاء ومراجعة عملياتهم.', 'Customer sales and transactions.')],
            'finance'   => [self::text('الحسابات والمدفوعات', 'Accounts and payments'), 'wallet', self::text('طرق الدفع والمصروفات والضرائب وحسابات الموردين.', 'Payments, expenses, taxes and supplier accounts.')],
            'employees' => [self::text('الموظفون', 'Employees'), 'user', self::text('أداء المبيعات والعمليات حسب الموظف.', 'Sales performance and transactions by employee.')],
        ];
    }

    public static function catalog(array $grants, bool $supplierReport = false): array
    {
        $rows = [
            'summary_sales'               => ['sales', 'sale', true, 'sales', 'ملخص المبيعات', 'الإجمالي والتكلفة ومجمل الربح حسب التاريخ.', 'Sales summary', 'Revenue, cost and gross profit by date.'],
            'detailed_sales'              => ['sales', 'sale', false, 'receipt', 'المبيعات التفصيلية', 'كل عملية بيع أو مرتجع مع تفاصيل أصنافها ووسيلة الدفع.', 'Detailed sales', 'Sales and returns with line details and payment method.'],
            'detailed_item_sales'         => ['sales', 'itemSale', false, 'tag', 'مبيعات الأصناف التفصيلية', 'كل صنف داخل عمليات البيع، بالكمية والسعر والخصم.', 'Detailed item sales', 'Items sold, quantities, prices and discounts.'],
            'summary_items'               => ['sales', 'sale', true, 'tag', 'ملخص مبيعات الأصناف', 'الكميات والإيرادات والتكلفة والربح حسب الصنف.', 'Item sales summary', 'Quantities and revenue by item.'],
            'summary_categories'          => ['sales', 'sale', true, 'grid', 'مبيعات حسب التصنيف', 'مقارنة أداء مجموعات الأصناف والتصنيفات.', 'Sales by category', 'Compare item categories.'],
            'summary_discounts'           => ['sales', 'discountSummary', true, 'percent', 'ملخص الخصومات', 'أثر الخصومات الثابتة والنسبية على المبيعات.', 'Discount summary', 'Fixed and percentage discounts.'],
            'specific_discounts'          => ['sales', 'discountSpecific', false, 'percent', 'تفاصيل الخصومات', 'البحث عن العمليات التي استُخدم فيها خصم محدد.', 'Discount details', 'Transactions with a selected discount.'],
            'inventory_summary'           => ['inventory', 'inventory', false, 'box', 'ملخص المخزون', 'الأرصدة الفعلية وقيمة المخزون وسعر البيع لكل صنف.', 'Inventory summary', 'Stock balances and inventory value.'],
            'inventory_low'               => ['inventory', 'none', false, 'alert', 'نواقص المخزون', 'الأصناف التي وصلت إلى حد إعادة الطلب أو أقل.', 'Low stock', 'Items at or below the reorder level.'],
            'detailed_receivings'         => ['inventory', 'receive', false, 'receipt', 'استلام البضاعة بالتفصيل', 'سجلات الاستلام والمرتجع وطلبات الشراء.', 'Detailed receivings', 'Receivings, returns and requisitions.'],
            'summary_suppliers'           => ['inventory', 'sale', true, 'box', 'ملخص مبيعات أصناف الموردين', 'مبيعات البضائع حسب المورد المرتبط بالصنف، لا مديونية المورد.', 'Supplier item sales summary', 'Sales by item supplier, not supplier debt.'],
            'specific_suppliers'          => ['inventory', 'supplier', false, 'receipt', 'مبيعات أصناف مورد محدد', 'تفاصيل الأصناف المباعة لمورد بعينه.', 'Sales of items from a supplier', 'Items sold from a selected supplier.'],
            'summary_customers'           => ['customers', 'sale', true, 'people', 'ملخص مبيعات العملاء', 'مقارنة المبيعات والربح وعدد العمليات حسب العميل.', 'Customer sales summary', 'Compare sales by customer.'],
            'specific_customers'          => ['customers', 'customer', false, 'receipt', 'عمليات عميل محدد', 'البيع والمرتجع المرتبطان بعميل وطريقة دفع مختارة.', 'Customer transactions', 'Sales and returns for one customer.'],
            'summary_payments'            => ['finance', 'payment', true, 'cash', 'ملخص المدفوعات', 'مبالغ العمليات والمقبوض والمرتجع والمستحق حسب نوع الدفع.', 'Payment summary', 'Transaction amounts, payments, refunds and balances.'],
            'summary_expenses_categories' => ['finance', 'expense', true, 'wallet', 'المصاريف حسب الفئات', 'إجمالي المصاريف وعددها حسب التصنيف.', 'Expenses by category', 'Expense totals by category.'],
            'summary_taxes'               => ['finance', 'sale', true, 'percent', 'ملخص الضرائب', 'مجموع الضرائب المسجلة حسب الاسم والمعدل.', 'Tax summary', 'Taxes by name and rate.'],
            'summary_sales_taxes'         => ['finance', 'sale', true, 'file', 'ضرائب المبيعات حسب الفئة', 'الضريبة حسب الجهة والفئة والمعدل المسجل.', 'Sales taxes by category', 'Tax by jurisdiction, category and rate.'],
            'summary_employees'           => ['employees', 'sale', true, 'user', 'ملخص مبيعات الموظفين', 'عدد عمليات البيع والكمية والإيراد حسب الموظف.', 'Employee sales summary', 'Sales performance by employee.'],
            'specific_employees'          => ['employees', 'employee', false, 'receipt', 'عمليات موظف محدد', 'استعراض عمليات البيع والمرتجع لموظف واحد.', 'Employee transactions', 'Sales and returns for one employee.'],
        ];
        $result      = [];
        $permissions = config(ReportPermissions::class)->routes;

        foreach ($rows as $route => [$group, $filter, $chart, $icon, $ar, $descAr, $en, $descEn]) {
            if (!in_array($permissions[$route] ?? null, $grants, true)) {
                continue;
            }
            $result[$route] = [
                'route'       => $route, 'group' => $group, 'filter' => $filter,
                'chart'       => $chart, 'icon' => $icon, 'title' => self::text($ar, $en),
                'description' => self::text($descAr, $descEn),
            ];
        }

        if ($supplierReport) {
            $result['purchase-supplier-reports'] = [
                'route'       => 'purchase-supplier-reports', 'group' => 'finance', 'filter' => 'external',
                'chart'       => false, 'icon' => 'wallet', 'title' => lang('PurchaseSupplierReports.title'),
                'description' => self::text('أرصدة الموردين والاستحقاقات وفروقات الصرف وحركات السداد.', 'Supplier balances, due dates, FX differences and payments.'),
            ];
        }

        return $result;
    }

    public static function period(string $period): array
    {
        $today = date('Y-m-d');

        return match ($period) {
            'today'     => [$today, $today],
            'yesterday' => [date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('-1 day'))],
            'month'     => [date('Y-m-01'), $today],
            default     => [date('Y-m-d', strtotime('-6 days')), $today],
        };
    }

    public static function dateParameter(string $value, bool $time, bool $end): string
    {
        return $time ? str_replace('T', ' ', $value) . (strlen($value) === 10 ? ($end ? ' 23:59:59' : ' 00:00:00') : (strlen($value) === 16 ? ':00' : '')) : substr($value, 0, 10);
    }

    public static function url(array $report, array $dates, bool $time, bool $graph = false): string
    {
        if ($report['route'] === 'purchase-supplier-reports' && $report['filter'] === 'external') {
            return site_url('purchase-supplier-reports') . '?' . http_build_query([
                'from' => substr($dates[0], 0, 10), 'through' => substr($dates[1], 0, 10),
            ]);
        }
        $route  = ($graph ? 'graphical_' : '') . $report['route'];
        $filter = $report['filter'];
        $base   = site_url('reports/' . $route);
        if ($filter === 'none' || in_array($filter, ['customer', 'supplier', 'employee', 'discountSpecific'], true)) {
            return $base;
        }
        if ($filter === 'inventory') {
            return $base . '/all/all';
        }
        $params = [self::dateParameter($dates[0], $time, false), self::dateParameter($dates[1], $time, true)];
        if ($filter === 'expense') {
            $params[] = 'complete';
        } else {
            $params[] = $filter === 'itemSale' ? 'sales' : ($filter === 'receive' ? 'all' : 'complete');
            $params[] = 'all';
            if ($filter === 'discountSummary' || $filter === 'itemSale') {
                $params[] = $filter === 'itemSale' ? 'all' : '0';
            }
        }

        return $base . '/' . implode('/', array_map('rawurlencode', $params));
    }
}
