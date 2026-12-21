<?php

namespace App\Controllers;

use App\Models\Employee;
use CodeIgniter\HTTP\RedirectResponse;

/**
 * @property Employee employee
 */
class Office extends Secure_Controller
{
    protected Employee $employee;

    public function __construct()
    {
        parent::__construct('office', null, 'office');
    }

    public function getIndex(): string
    {
        $person = (int)$this->session->get('person_id');
        return view('home/office', [
            'canManageSaleTenders' => $this->employee->isAdmin($person),
            'canManagePricing' => $this->employee->isAdmin($person) && $this->employee->has_module_grant('receivings', $person),
        ]);
    }

    public function postLogout(): RedirectResponse
    {
        $this->employee = model(Employee::class);

        $this->employee->logout();

        return redirect()->to('login');
    }
}
