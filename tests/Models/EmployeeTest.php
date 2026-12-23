<?php

declare(strict_types=1);

namespace Tests\Models;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use App\Models\Employee;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\EmployeeFixtureTrait;

class EmployeeTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use EmployeeFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace    = 'App';

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();
    }

    public function testIsAdminReturnsTrueForPersonId1(): void
    {
        $employeeModel = model(Employee::class);

        $result = $employeeModel->isAdmin(1);

        $this->assertTrue($result);
    }

    public function testIsAdminReturnsTrueForEmployeeWithAllPermissions(): void
    {
        $employeeModel = $this->getMockBuilder(Employee::class)
            ->onlyMethods(['has_grant'])
            ->getMock();

        $employeeModel->method('has_grant')
            ->willReturn(true);

        $result = $employeeModel->isAdmin(2);

        $this->assertTrue($result);
    }

    public function testIsAdminReturnsFalseWhenMissingPermissions(): void
    {
        $employeeModel = $this->getMockBuilder(Employee::class)
            ->onlyMethods(['has_grant'])
            ->getMock();

        $employeeModel->method('has_grant')
            ->willReturnCallback(function($permissionId, $personId) {
                return $permissionId !== 'config';
            });

        $result = $employeeModel->isAdmin(3);

        $this->assertFalse($result);
    }

    public function testCanModifyEmployee_AcceptsOwnAccount(): void
    {
        $employeeModel = model(Employee::class);

        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
            ],
        );

        $this->assertTrue($employeeModel->canModifyEmployee($personId, $personId));
    }

    public function testCanModifyEmployee_AcceptsOwnAdminAccount(): void
    {
        $employeeModel = model(Employee::class);

        $this->assertTrue($employeeModel->canModifyEmployee(1, 1));
    }

    public function testCanModifyEmployee_RejectsNonAdminModifyingAdmin(): void
    {
        $employeeModel = model(Employee::class);

        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
            ],
        );

        $this->assertFalse($employeeModel->canModifyEmployee(1, $personId));
    }

    public function testCanModifyEmployee_AcceptsAdminModifyingNonAdmin(): void
    {
        $employeeModel = model(Employee::class);

        $personId = $this->createEmployee(
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
            ],
        );

        $this->assertTrue($employeeModel->canModifyEmployee($personId, 1));
    }

    public function testCanModifyEmployee_AcceptsEquallyPrivilegedNonAdmin(): void
    {
        $employeeModel = model(Employee::class);

        $grants = [
            ['permission_id' => 'sales', 'menu_group' => 'home'],
            ['permission_id' => 'customers', 'menu_group' => 'home'],
        ];

        $currentPersonId = $this->createEmployee(grants: $grants);
        $targetPersonId  = $this->createEmployee(grants: $grants);

        $this->assertTrue($employeeModel->canModifyEmployee($targetPersonId, $currentPersonId));
    }

    public function testCanModifyEmployee_AcceptsLessPrivilegedNonAdmin(): void
    {
        $employeeModel = model(Employee::class);

        $currentPersonId = $this->createEmployee(
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'customers', 'menu_group' => 'home'],
            ],
        );
        $targetPersonId = $this->createEmployee(
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
            ],
        );

        $this->assertTrue($employeeModel->canModifyEmployee($targetPersonId, $currentPersonId));
    }

    public function testCanModifyEmployee_RejectsMorePrivilegedNonAdmin(): void
    {
        $employeeModel = model(Employee::class);

        $currentPersonId = $this->createEmployee(
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
            ],
        );
        $targetPersonId = $this->createEmployee(
            grants: [
                ['permission_id' => 'sales', 'menu_group' => 'home'],
                ['permission_id' => 'customers', 'menu_group' => 'home'],
            ],
        );

        $this->assertFalse($employeeModel->canModifyEmployee($targetPersonId, $currentPersonId));
    }

    public function testHasGrantReturnsTrueForActualGrant(): void
    {
        $employeeModel = model(Employee::class);

        $result = $employeeModel->has_grant('employees', 1);

        $this->assertTrue($result);
    }

    public function testHasGrantReturnsFalseForMissingGrant(): void
    {
        $employeeModel = model(Employee::class);

        $result = $employeeModel->has_grant('nonexistent_permission', 1);

        $this->assertFalse($result);
    }

    public function testExistingEmployeeKeepsOriginalGrantsWhenGrantChangeDisallowed(): void
    {
        $employeeId = $this->createEmployee(
            first_name: 'Grant',
            last_name:  'Tester',
            grants: [
                ['permission_id' => 'customers', 'menu_group' => 'home']
            ],
        );

        $originalDisallowGrantChange = getenv('DISALLOW_GRANT_CHANGE');
        putenv('DISALLOW_GRANT_CHANGE=true');

        try {
            $employeeModel = model(Employee::class);
            $personData = ['first_name' => 'Grant', 'last_name' => 'Tester', 'email' => "granttester_upd_{$employeeId}@test.com"];
            $employeeData = ['username' => "granttester_upd_{$employeeId}", 'language_code' => 'en', 'language' => 'english'];
            $newGrantsData = [['permission_id' => 'sales', 'menu_group' => 'home']];

            $saveEmployeeResult = $employeeModel->save_employee($personData, $employeeData, $newGrantsData, $employeeId);
            $this->assertTrue($saveEmployeeResult);

            $this->assertTrue($employeeModel->has_grant('customers', $employeeId));
            $this->assertFalse($employeeModel->has_grant('sales', $employeeId));
        } finally {
            $originalDisallowGrantChange === false
                ? putenv('DISALLOW_GRANT_CHANGE')
                : putenv("DISALLOW_GRANT_CHANGE={$originalDisallowGrantChange}");
        }
    }

    public function testNewEmployeeCreationWithGrantsRejectedWhenGrantChangeDisallowed(): void
    {
        $originalDisallowGrantChange = getenv('DISALLOW_GRANT_CHANGE');
        putenv('DISALLOW_GRANT_CHANGE=true');

        try {
            $result = $this->createEmployeeExpectingFailure(
                first_name: 'Rejected',
                last_name:  'Tester',
                grants: [
                    ['permission_id' => 'customers', 'menu_group' => 'home']
                ],
            );

            $this->assertFalse($result);
        } finally {
            $originalDisallowGrantChange === false
                ? putenv('DISALLOW_GRANT_CHANGE')
                : putenv("DISALLOW_GRANT_CHANGE={$originalDisallowGrantChange}");
        }
    }

    public function testExistingEmployeeGrantsUpdateWhenGrantChangeAllowed(): void
    {
        $employeeId = $this->createEmployee(
            first_name: 'Grant',
            last_name:  'Tester',
            grants: [
                ['permission_id' => 'customers', 'menu_group' => 'home']
            ],
        );

        $employeeModel = model(Employee::class);
        $personData = ['first_name' => 'Grant', 'last_name' => 'Tester', 'email' => "granttester_upd_{$employeeId}@test.com"];
        $employeeData = ['username' => "granttester_upd_{$employeeId}", 'language_code' => 'en', 'language' => 'english'];
        $newGrantsData = [['permission_id' => 'sales', 'menu_group' => 'home']];

        $employeeModel->save_employee($personData, $employeeData, $newGrantsData, $employeeId);

        $this->assertFalse($employeeModel->has_grant('customers', $employeeId));
        $this->assertTrue($employeeModel->has_grant('sales', $employeeId));
    }

    public function testNewEmployeeCreationWithGrantsSucceedsWhenGrantChangeAllowed(): void
    {
        $result = $this->createEmployeeExpectingFailure(
            first_name: 'Granted',
            last_name:  'Tester',
            grants: [
                ['permission_id' => 'customers', 'menu_group' => 'home']
            ],
        );

        $this->assertTrue((bool) $result);
    }

    public function testIsLoggedIn_RejectsLegacySessionWithoutCredentialProof(): void
    {
        session()->set('person_id', 1);
        session()->remove(Employee::SESSION_PROOF);
        $this->assertFalse(model(Employee::class)->is_logged_in());
    }

    public function testIsLoggedIn_RejectsOldProofAfterPasswordChange(): void
    {
        $employeeId = $this->createEmployee();
        $employee = model(Employee::class);
        $username = $employee->getInfo($employeeId)->username;
        $this->assertTrue($employee->login($username, 'password123'));
        $this->assertTrue($employee->is_logged_in());
        $this->assertTrue($employee->change_password([
            'password' => password_hash('newpassword123', PASSWORD_DEFAULT),
            'hash_version' => 2,
        ], $employeeId));
        $this->assertFalse($employee->is_logged_in());
        $employee->clearInvalidSession();
        $this->assertNull(session('person_id'));
        $this->assertNull(session(Employee::SESSION_PROOF));
        $this->assertFalse($employee->login($username, 'password123'));
        $this->assertTrue($employee->login($username, 'newpassword123'));
        $this->assertTrue($employee->is_logged_in());
    }

    public function testIsLoggedIn_RejectsDisabledAccountEvenWithExistingProof(): void
    {
        $employeeId = $this->createEmployee();
        $employee = model(Employee::class);
        $username = $employee->getInfo($employeeId)->username;
        $this->assertTrue($employee->login($username, 'password123'));
        $this->assertTrue($employee->is_logged_in());
        $this->db->table('employees')->where('person_id', $employeeId)->update(['deleted' => 1]);
        $this->assertFalse($employee->is_logged_in());
        $this->assertFalse($employee->login($username, 'password123'));
        $employee->clearInvalidSession();
        $this->assertNull(session('person_id'));
    }
    public function testModuleGrantCannotBeInferredFromTwoChildGrants(): void
    {
        $id = $this->createEmployee(grants: [
            ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
            ['permission_id' => 'sales_change_price', 'menu_group' => 'home'],
        ]);
        $employee = model(Employee::class);
        $this->assertFalse($employee->has_module_grant('sales', $id));
        $this->assertFalse($employee->has_module_grant('', $id));
        $this->assertTrue($employee->has_grant('sales_stock', $id));
    }

    public function testModuleGrantUsesExactOwnerAndMaintainsScopedAccess(): void
    {
        $id = $this->createEmployee(grants: [
            ['permission_id' => 'expenses_categories', 'menu_group' => 'home'],
            ['permission_id' => 'sales', 'menu_group' => 'home'],
            ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
        ]);
        $employee = model(Employee::class);
        $this->assertFalse($employee->has_module_grant('expenses', $id));
        $this->assertTrue($employee->has_module_grant('expenses_categories', $id));
        $this->assertTrue($employee->has_module_grant('sales', $id));
        $this->assertFalse($employee->has_module_grant('sales', 0));
    }
    public function testSessionTimeoutsAreEnforcedWithValidCredentialProof(): void
    {
        $employee = model(Employee::class);
        $this->assertTrue($employee->login('admin', 'pointofsale'));
        $this->assertTrue($employee->is_logged_in());
        session()->set(Employee::AUTH_CREATED, time() - 90000);
        session()->set(Employee::AUTH_ACTIVITY, time());
        $this->assertFalse($employee->is_logged_in(), 'absolute limit is not extended by activity');
        $employee->clearInvalidSession();
        $this->assertFalse(session()->has('person_id'));

        $this->assertTrue($employee->login('admin', 'pointofsale'));
        session()->set(Employee::AUTH_CREATED, time() - 7300);
        session()->set(Employee::AUTH_ACTIVITY, time() - 7201);
        $this->assertFalse($employee->is_logged_in(), 'idle timeout is enforced before GC');
        $employee->clearInvalidSession();
    }
}
