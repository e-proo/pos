<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\AppNavigation;
use CodeIgniter\Test\CIUnitTestCase;

final class AppNavigationTest extends CIUnitTestCase
{
    public function testGroups_PreservesOnlyVisibleModulesExactlyOnce(): void
    {
        $input = ['sales', 'suppliers', 'items', 'reports', 'cash_drawers', 'office', 'extension_example', 'sales'];
        $groups = AppNavigation::groups($input);
        $this->assertSame(['selling', 'stock', 'accounts', 'reports', 'office', 'other'], array_keys($groups));
        $this->assertSame(['sales'], $groups['selling']);
        $this->assertSame(['items', 'suppliers'], $groups['stock']);
        $this->assertEqualsCanonicalizing(array_unique($input), array_merge(...array_values($groups)));
        $this->assertSame([], AppNavigation::groups([]));
    }

    public function testActive_UsesLogicalParentWithoutInventingPermission(): void
    {
        $this->assertSame('receivings', AppNavigation::active('quick_receipts', ['receivings']));
        $this->assertSame('customers', AppNavigation::active('opening-balances', ['customers']));
        $this->assertSame('customers', AppNavigation::active('collections', ['customers', 'sales']));
        $this->assertSame('sales', AppNavigation::active('collections', ['sales']));
        $this->assertNull(AppNavigation::active('supplier-payables', ['suppliers']));
        $this->assertNull(AppNavigation::active('opening-balances', ['sales']));
        $this->assertSame('extension_example', AppNavigation::active('extension_example', ['extension_example']));
    }
}
