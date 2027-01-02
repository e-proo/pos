<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\PurchaseNavigation;
use App\Models\Employee;
use App\Models\SupplierPayable;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class PurchaseNavigationTest extends CIUnitTestCase
{
    public function testDestinationsPreservesExistingReceivingPermissionWithoutSupplierGrant(): void
    {
        helper(['url', 'locale']);
        $employee = $this->createMock(Employee::class);
        $employee->method('has_module_grant')->willReturnCallback(static fn (string $module): bool => $module === 'receivings');
        $employee->method('isAdmin')->willReturn(false);
        $employee->method('has_grant')->willReturnCallback(static fn (string $grant): bool => $grant === SupplierPayable::PERMISSION);
        $available = PurchaseNavigation::destinations($employee, 1);
        $this->assertSame(['register', 'quick', 'payables'], array_keys($available));
        $this->assertSame(['register', 'quick'], array_keys(PurchaseNavigation::sections('register', $available)));
        $this->assertSame(['payables'], array_keys(PurchaseNavigation::sections('payables', $available)));
    }

    public function testDestinationsRejectsChildGrantWithoutReceivingParent(): void
    {
        helper(['url', 'locale']);
        $employee = $this->createMock(Employee::class);
        $employee->method('has_module_grant')->willReturnCallback(static fn (string $module): bool => $module === 'suppliers');
        $employee->method('has_grant')->willReturn(true);
        $employee->method('isAdmin')->willReturn(true);
        $available = PurchaseNavigation::destinations($employee, 1);
        $this->assertSame(['supplier_directory'], array_keys($available));
    }
}
