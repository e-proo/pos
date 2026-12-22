<?php

namespace Tests\Support;

use App\Models\Employee;

final class EmployeeSessionFixture
{
    public static function data(array $session): array
    {
        $personId = (int) $session['person_id'];
        $employee = model(Employee::class)->getInfo($personId);
        $session[Employee::SESSION_PROOF] = Employee::sessionProof($personId, $employee->password);

        return $session;
    }
}
