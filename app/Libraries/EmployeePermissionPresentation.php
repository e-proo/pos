<?php

namespace App\Libraries;

final class EmployeePermissionPresentation
{
    private const GROUPS = [
        'sales'          => ['home', 'sales', 'customers', 'cashups', 'giftcards'],
        'stock'          => ['items', 'receivings', 'suppliers', 'item_kits', 'attributes'],
        'finance'        => ['reports', 'expenses', 'expenses_categories', 'admin_cashups', 'taxes'],
        'administration' => ['office', 'employees', 'config', 'messages', 'plugins', 'migrate', 'timeclocks', 'timeclocks_categories'],
    ];
    private const SPECIAL_LABELS = [
        'collection_followup_edit'  => 'CollectionFollowup.edit_permission',
        'purchase_supplier_reports' => 'PurchaseSupplierReports.permission',
        'purchase_supplier_pay'     => 'SupplierPayables.permission',
        'sales_stock_exception'     => 'InventoryScoped.exception_permission',
        'purchase_fx_manage'        => 'EmployeePermissions.purchase_fx_manage',
        'quick_receiving_manage'    => 'EmployeePermissions.quick_receiving_manage',
    ];
    private const SENSITIVE = [
        'employees', 'config', 'admin_cashups', 'reports', 'migrate', 'plugins', 'sales_change_price', 'sales_delete',
        'sales_stock_exception', 'purchase_fx_manage', 'purchase_supplier_pay', 'quick_receiving_manage',
    ];

    public static function groups(array $modules, array $subpermissions, array $locations): array
    {
        $byModule = [];

        foreach ($subpermissions as $permission) {
            $permission->label                  = self::permissionName($permission, $locations);
            $permission->sensitive              = in_array($permission->permission_id, self::SENSITIVE, true);
            $byModule[$permission->module_id][] = $permission;
        }
        $groups = array_fill_keys([...array_keys(self::GROUPS), 'other'], []);

        foreach ($modules as $module) {
            $group = 'other';

            foreach (self::GROUPS as $key => $ids) {
                if (in_array($module->module_id, $ids, true)) {
                    $group = $key;
                    break;
                }
            }
            $module->label          = self::translated('EmployeePermissions.module_' . $module->module_id, self::translated('Module.' . $module->module_id, self::readable($module->module_id)));
            $module->description    = self::translated('EmployeePermissions.desc_' . $module->module_id, self::translated('Module.' . $module->module_id . '_desc', ''));
            $module->sensitive      = in_array($module->module_id, self::SENSITIVE, true);
            $module->subpermissions = $byModule[$module->module_id] ?? [];
            $groups[$group][]       = $module;
        }

        return array_filter($groups);
    }

    private static function permissionName(object $permission, array $locations): string
    {
        if ($permission->location_id !== null) {
            $name = $locations[(int) $permission->location_id] ?? self::readable($permission->permission_id);

            return lang('EmployeePermissions.stock_location', [$name]);
        }
        if (isset(self::SPECIAL_LABELS[$permission->permission_id])) {
            return self::translated(self::SPECIAL_LABELS[$permission->permission_id], self::readable($permission->permission_id));
        }
        $prefix = $permission->module_id . '_';
        $suffix = str_starts_with($permission->permission_id, $prefix)
            ? substr($permission->permission_id, strlen($prefix))
            : $permission->permission_id;

        return self::translated('EmployeePermissions.grant_' . $permission->permission_id, self::translated(ucfirst($permission->module_id) . '.' . $suffix, self::readable($suffix)));
    }

    private static function translated(string $key, string $fallback): string
    {
        $text = lang($key);

        return $text === '' || $text === $key ? $fallback : $text;
    }

    private static function readable(string $id): string
    {
        return ucwords(str_replace('_', ' ', $id));
    }
}
