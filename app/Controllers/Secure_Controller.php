<?php

namespace App\Controllers;

use App\Models\Employee;
use App\Models\Module;
use CodeIgniter\HTTP\Exceptions\RedirectException;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Model;
use CodeIgniter\Session\Session;
use Config\OSPOS;
use Config\Services;

/**
 * Controllers that are considered secure extend Secure_Controller, optionally a $module_id can
 * be set to also check if a user can access a particular module in the system.
 *
 * @property employee employee
 * @property module module
 * @property array global_view_data
 * @property session session
 *
 */
abstract class Secure_Controller extends BaseController
{
    public array $global_view_data;
    protected Employee $employee;
    protected Module $module;
    protected Session $session;

    public function __construct(string $module_id = '', ?string $submodule_id = null, ?string $menuGroup = null)
    {
        $this->employee = model(Employee::class);
        $this->module = model(Module::class);
        $config = config(OSPOS::class)->settings;
        $validation = Services::validation();

        $loggedInEmployeeInfo = $this->employee->get_logged_in_employee_info();
        if (!$loggedInEmployeeInfo) {
            throw new RedirectException('login');
        }
        if (
            !$this->employee->has_module_grant($module_id, $loggedInEmployeeInfo->person_id)
            || (isset($submodule_id) && !$this->employee->has_grant($submodule_id, $loggedInEmployeeInfo->person_id))
        ) {
            throw new RedirectException("no_access/$module_id/$submodule_id");
        }

        // Load up global global_view_data visible to all the loaded views
        $this->session = session();
        if ($menuGroup == null) {
            $menuGroup = $this->session->get('menu_group');
        } else {
            $this->session->set('menu_group', $menuGroup);
        }

        $allowedModules = $this->module->getNavigationModules(
            $loggedInEmployeeInfo->person_id,
            $menuGroup,
            $this->employee->has_module_grant('office', $loggedInEmployeeInfo->person_id)
        );

        $this->global_view_data = [
            'allowed_modules' => $allowedModules
        ];

        // Views do not need the stored password hash or its hash version.
        $viewUser = clone $loggedInEmployeeInfo;
        unset($viewUser->password, $viewUser->hash_version);
        $this->global_view_data += [
            'user_info'       => $viewUser,
            'controller_name' => $module_id,
            'config'          => $config
        ];
        view('viewData', $this->global_view_data);
    }

    public function sanitizeSortColumn($headers, $field, $default): string
    {
        if (!is_string($field)) {
            return $default;
        }

        // Flatten keys directly as array_merge() renumbers numeric string keys
        $validColumns = [];
        foreach ($headers as $header) {
            $validColumns[] = (string) array_key_first($header);
        }

        return in_array((string) $field, $validColumns, true) ? $field : $default;
    }

    protected function sanitizeSortOrder(mixed $order): string
    {
        return is_string($order) && strtolower($order) === 'desc' ? 'desc' : 'asc';
    }

    /** Request filters can enable only named boolean selectors, never replace scope/date/location. */
    protected function safeTableFilters(mixed $input, array $allowed): ?array
    {
        if (!is_array($input)) {
            return null;
        }
        $result = [];
        foreach ($input as $key) {
            if (!is_string($key) || !in_array($key, $allowed, true)) {
                return null;
            }
            $result[$key] = true;
        }
        return $result;
    }

    /**
     * Validates the given rules and, on failure, returns a JSON error response.
     *
     * @param mixed $id
     */
    protected function validateFields(array $rules, array $messages, $id = NEW_ENTRY): ?ResponseInterface
    {
        if (!$this->validate($rules, $messages)) {
            $errors = $this->validator->getErrors();

            return $this->response->setJSON(['success' => false, 'message' => reset($errors), 'id' => $id]);
        }

        return null;
    }

    /**
     * AJAX function used to confirm whether values sent in the request are numeric
     * @noinspection PhpUnused
     */
    public function getCheckNumeric(): ResponseInterface
    {
        foreach ($this->request->getGet() as $value) {
            if (parse_decimals($value) === false) {
                return $this->response->setJSON('false');
            }
        }
        return $this->response->setJSON('true');
    }

    /**
     * @return mixed|void
     */
    public function getConfig(string $key)
    {
        if (isset($config[$key])) {
            return $config[$key];
        }
    }

    /**
     * @return false
     */
    public function getIndex()
    {
        return false;
    }

    /**
     * @return false
     */
    public function getSearch()
    {
        return false;
    }

    /**
     * @return false
     */
    public function suggest_search()
    {
        return false;
    }

    /**
     * @return false
     */
    public function getView(int $data_item_id = -1)
    {
        return false;
    }

    public function postSave(int $data_item_id = -1): ResponseInterface|false
    {
        return false;
    }

    /**
     * @return false
     */
    public function postDelete()
    {
        return false;
    }
}
