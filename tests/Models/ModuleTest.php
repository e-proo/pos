<?php

declare(strict_types=1);

namespace Tests\Models;

use App\Models\Module;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\EmployeeFixtureTrait;

class ModuleTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use EmployeeFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace  = 'App';

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();
    }

    public function testGetNavigationModules_AddsOfficeForOfficeOnlyEmployee(): void
    {
        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'home', 'menu_group' => 'office'],
                ['permission_id' => 'office', 'menu_group' => 'office'],
                ['permission_id' => 'config', 'menu_group' => 'office'],
            ]
        );

        $modules = model(Module::class)->getNavigationModules($personId, 'home', true);

        $this->assertSame(['office'], array_column($modules, 'module_id'));
    }

    public function testGetNavigationModules_OmitsOfficeWithoutOfficeGrant(): void
    {
        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'home', 'menu_group' => 'office'],
                ['permission_id' => 'config', 'menu_group' => 'office'],
            ]
        );

        $modules = model(Module::class)->getNavigationModules($personId, 'home', false);

        $this->assertSame([], $modules);
    }

    public function testGetNavigationModules_OmitsOfficeWhenOfficeGroupHidden(): void
    {
        $module = model(Module::class);
        $originalSort = $module->get_show_office_group();

        try {
            $module->set_show_office_group(false);

            $personId = $this->createEmployee(
                grants: [
                    ['permission_id' => 'home', 'menu_group' => 'office'],
                    ['permission_id' => 'office', 'menu_group' => 'office'],
                    ['permission_id' => 'config', 'menu_group' => 'office'],
                ]
            );

            $modules = $module->getNavigationModules($personId, 'home', true);

            $this->assertSame([], $modules);
        } finally {
            $module->set_show_office_group($originalSort > 0);
        }
    }

    public function testGetNavigationModules_ReturnsHomeModulesWithoutOfficeFallback(): void
    {
        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'home', 'menu_group' => 'home'],
                ['permission_id' => 'sales', 'menu_group' => 'home'],
            ]
        );

        $modules = model(Module::class)->getNavigationModules($personId, 'home', true);

        $moduleIds = array_column($modules, 'module_id');

        $this->assertContains('sales', $moduleIds);
        $this->assertNotContains('office', $moduleIds);
    }

    public function testGetNavigationModules_ReturnsEmptyArrayForEmptyOfficeMenu(): void
    {
        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'home', 'menu_group' => 'home'],
            ]
        );

        $modules = model(Module::class)->getNavigationModules($personId, 'office', true);

        $this->assertSame([], $modules);
    }

    public function testGetGlobalNavigationModules_CombinesAuthorizedVisibleGroupsWithoutScopeLeaks(): void
    {
        $personId = $this->createEmployee(grants: [
            ['permission_id' => 'home', 'menu_group' => 'home'],
            ['permission_id' => 'sales', 'menu_group' => 'home'],
            ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
            ['permission_id' => 'customers', 'menu_group' => 'both'],
            ['permission_id' => 'reports', 'menu_group' => 'office'],
            ['permission_id' => 'reports_sales', 'menu_group' => 'office'],
            ['permission_id' => 'items', 'menu_group' => 'office'],
        ]);

        $module = model(Module::class);
        $ids = array_column($module->getGlobalNavigationModules($personId), 'module_id');
        $this->assertContains('sales', $ids);
        $this->assertContains('customers', $ids);
        $this->assertContains('reports', $ids);
        $this->assertNotContains('items', $ids, 'A scoped module needs its actual child grant.');
        $this->assertNotContains('employees', $ids);
        $this->assertSame($ids, array_values(array_unique($ids)));
    }

    public function testGetGlobalNavigationModules_RespectsHiddenModuleAndNoGrants(): void
    {
        $module = model(Module::class);
        $originalSort = $module->get_show_office_group();
        $personId = $this->createEmployee(grants: [
            ['permission_id' => 'office', 'menu_group' => 'both'],
        ]);

        try {
            $module->set_show_office_group(true);
            $this->assertContains('office', array_column($module->getGlobalNavigationModules($personId), 'module_id'));
            $module->set_show_office_group(false);
            $this->assertNotContains('office', array_column($module->getGlobalNavigationModules($personId), 'module_id'));
            $this->assertSame([], $module->getGlobalNavigationModules(-1));
        } finally {
            $module->set_show_office_group($originalSort > 0);
        }
    }

    public function testRegisterModule_IsIdempotent(): void
    {
        $module = model(Module::class);

        $this->assertTrue($module->registerModule('zzplug', 500));
        $this->assertTrue($module->registerModule('zzplug', 500));

        $this->assertSame(1, $this->db->table('modules')->where('module_id', 'zzplug')->countAllResults());

        $module->unregisterModule('zzplug');
    }

    public function testUnregisterForPlugin_RemovesOnlyPluginPrefixedModules(): void
    {
        $module = model(Module::class);
        $module->registerModule('zzplug', 500);
        $module->registerModule('zzplug_extra', 500);
        $module->registerModule('zzplugin', 500);

        $this->assertTrue($module->unregisterForPlugin('zzplug'));

        $this->assertSame(0, $this->db->table('modules')->where('module_id', 'zzplug')->countAllResults());
        $this->assertSame(0, $this->db->table('modules')->where('module_id', 'zzplug_extra')->countAllResults());
        $this->assertSame(1, $this->db->table('modules')->where('module_id', 'zzplugin')->countAllResults());

        $module->unregisterModule('zzplugin');
    }
}
