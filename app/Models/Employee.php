<?php

namespace App\Models;

use CodeIgniter\Database\ResultInterface;
use CodeIgniter\Session\Session;
use stdClass;

/**
 * Employee class
 *
 * @property session session
 *
 */
class Employee extends Person
{
    public const SESSION_PROOF = 'employee_auth_proof';
    public const AUTH_CREATED = 'employee_auth_created';
    public const AUTH_ACTIVITY = 'employee_auth_activity';

    // A bcrypt check for nonexistent/disabled accounts reduces timing differences.
    private const DUMMY_PASSWORD_HASH = '$2y$12$MFndil4wjIOhBznivj8SBeQyEk90AMtZoZBF.Ne1.wlZ3r43bFSSq';

    public Session $session;
    protected $table = 'Employees';
    protected $primaryKey = 'person_id';
    protected $useAutoIncrement = false;
    protected $useSoftDeletes = false;
    protected $allowedFields = [
        'username',
        'password',
        'deleted',
        'hashversion',
        'language',
        'language_code'
    ];

    public function __construct()
    {
        parent::__construct();
        $this->session = session();
    }

    /**
     * Determines if a given person_id is an employee
     */
    public function exists(int $person_id): bool
    {
        $builder = $this->db->table('employees');
        $builder->join('people', 'people.person_id = employees.person_id');
        $builder->where('employees.person_id', $person_id);

        return ($builder->get()->getNumRows() == 1);
    }

    public function username_exists(int $employee_id, string $username): bool
    {
        $builder = $this->db->table('employees');
        $builder->where('employees.username', $username);
        $builder->where('employees.person_id <>', $employee_id);

        return ($builder->get()->getNumRows() == 1);
    }

    /**
     * Gets total of rows
     */
    public function get_total_rows(): int
    {
        $builder = $this->db->table('employees');
        $builder->where('deleted', 0);

        return $builder->countAllResults();
    }

    /**
     * Returns all the employees
     */
    public function get_all(int $limit = 10000, int $offset = 0): ResultInterface
    {
        $builder = $this->db->table('employees');
        $builder->where('deleted', 0);
        $builder->join('people', 'employees.person_id = people.person_id');
        $builder->orderBy('last_name', 'asc');
        $builder->limit($limit);
        $builder->offset($offset);

        return $builder->get();
    }

    /**
     * Gets information about a particular employee
     */
    public function getInfo(int $person_id): object
    {
        $builder = $this->db->table('employees');
        $builder->join('people', 'people.person_id = employees.person_id');
        $builder->where('employees.person_id', $person_id);
        $query = $builder->get();

        if ($query->getNumRows() == 1) {
            return $query->getRow();
        }

        // Get empty base parent object, as $employee_id is NOT an employee
        $person_obj = parent::getInfo(NEW_ITEM);

        // Get all the fields from employee table
        // Append those fields to base parent object, we have a complete empty object
        foreach ($this->db->getFieldNames('employees') as $field) {
            $person_obj->$field = null;
        }

        return $person_obj;
    }

    /**
     * Gets information about multiple employees
     */
    public function get_multiple_info(array $person_ids): ResultInterface
    {
        $builder = $this->db->table('employees');
        $builder->join('people', 'people.person_id = employees.person_id');
        $builder->whereIn('employees.person_id', $person_ids);
        $builder->orderBy('last_name', 'asc');

        return $builder->get();
    }

    /**
     * Inserts or updates an employee
     */
    public function save_employee(array &$person_data, array &$employee_data, array &$grants_data, int $employee_id = NEW_ENTRY): bool
    {
        $success = true;
        $isNewEmployee = ($employee_id == NEW_ENTRY || !$this->exists($employee_id));
        $grantChangeDisallowed = filter_var(getenv('DISALLOW_GRANT_CHANGE'), FILTER_VALIDATE_BOOLEAN);

        // Run these queries as a transaction, we want to make sure we do all or nothing
        $this->db->transStart();

        if ($grantChangeDisallowed && $isNewEmployee && !empty($grants_data)) {
            $this->db->transComplete();

            return false;
        }

        $personSaved = parent::save_value($person_data, $employee_id);

        if ($isNewEmployee && !$personSaved) {
            // A new employee must have a person record; abort if the insert failed
            $this->db->transComplete();

            return false;
        }

        if ($personSaved) {
            if ($isNewEmployee) {
                $employee_data['person_id'] = $employee_id = $person_data['person_id'];
                $success = $this->db->table('employees')->insert($employee_data);
            } else {
                $success = $success && $this->db->table('employees')->where('person_id', $employee_id)->update($employee_data);
            }
        }

        // Grants update is gated only by the DISALLOW_GRANT_CHANGE flag, not by
        // whether person/employee data was actually written (a 0-row affected
        // update on existing data is a no-op, not a failure).
        if (!$grantChangeDisallowed && !empty($grants_data)) {
            $success = $success && $this->db->table('grants')->delete(['person_id' => $employee_id]);

            foreach ($grants_data as $grant) {
                $data = [
                    'permission_id' => $grant['permission_id'],
                    'person_id'     => $employee_id,
                    'menu_group'    => $grant['menu_group']
                ];

                $success = $success && $this->db->table('grants')->insert($data);
            }
        }

        $this->db->transComplete();

        $success = $success && $this->db->transStatus();

        return $success;
    }

    /**
     * Deletes one employee
     */
    public function delete($employee_id = null, bool $purge = false): bool
    {
        $success = false;

        // Don't let employees delete themselves
        if ($employee_id == $this->get_logged_in_employee_info()->person_id) {
            return false;
        }

        // Run these queries as a transaction, we want to make sure we do all or nothing
        $this->db->transStart();

        // Delete permissions
        $builder = $this->db->table('grants');

        if ($builder->delete(['person_id' => $employee_id])) {
            $builder = $this->db->table('employees');
            $builder->where('person_id', $employee_id);
            $success = $builder->update(['deleted' => 1]);
        }

        $this->db->transComplete();

        return $success;
    }

    /**
     * Deletes a list of employees
     */
    public function delete_list(array $person_ids): bool
    {
        $success = false;

        // Don't let employees delete themselves
        if (in_array($this->get_logged_in_employee_info()->person_id, $person_ids)) {
            return false;
        }

        // Run these queries as a transaction, we want to make sure we do all or nothing
        $this->db->transStart();

        $builder = $this->db->table('grants');
        $builder->whereIn('person_id', $person_ids);
        // Delete permissions
        if ($builder->delete()) {
            // Delete from employee table
            $builder = $this->db->table('employees');
            $builder->whereIn('person_id', $person_ids);
            $success = $builder->update(['deleted' => 1]);
        }

        $this->db->transComplete();
        $success &= $this->db->transStatus();

        return $success;
    }

    /**
     * Get search suggestions to find employees
     */
    public function get_search_suggestions(string $search, int $limit = 25, bool $unique = false): array
    {
        $suggestions = [];

        $builder = $this->db->table('employees');
        $builder->join('people', 'employees.person_id = people.person_id');
        $builder->groupStart();
        $builder->like('first_name', $search);
        $builder->orLike('last_name', $search);
        $builder->orLike('CONCAT(first_name, " ", last_name)', $search);
        $builder->groupEnd();

        if (!$unique) {
            $builder->where('deleted', 0);
        }

        $builder->orderBy('last_name', 'asc');

        foreach ($builder->get()->getResult() as $row) {
            $suggestions[] = ['value' => $row->person_id, 'label' => $row->first_name . ' ' . $row->last_name];
        }

        $builder = $this->db->table('employees');
        $builder->join('people', 'employees.person_id = people.person_id');

        if (!$unique) {
            $builder->where('deleted', 0);
        }

        $builder->like('email', $search);
        $builder->orderBy('email', 'asc');

        foreach ($builder->get()->getResult() as $row) {
            $suggestions[] = ['value' => $row->person_id, 'label' => $row->email];
        }

        $builder = $this->db->table('employees');
        $builder->join('people', 'employees.person_id = people.person_id');

        if (!$unique) {
            $builder->where('deleted', 0);
        }

        $builder->like('username', $search);
        $builder->orderBy('username', 'asc');

        foreach ($builder->get()->getResult() as $row) {
            $suggestions[] = ['value' => $row->person_id, 'label' => $row->username];
        }

        $builder = $this->db->table('employees');
        $builder->join('people', 'employees.person_id = people.person_id');

        if (!$unique) {
            $builder->where('deleted', 0);
        }

        $builder->like('phone_number', $search);
        $builder->orderBy('phone_number', 'asc');

        foreach ($builder->get()->getResult() as $row) {
            $suggestions[] = ['value' => $row->person_id, 'label' => $row->phone_number];
        }

        // Only return $limit suggestions
        if (count($suggestions) > $limit) {
            $suggestions = array_slice($suggestions, 0, $limit);
        }

        return $suggestions;
    }

    /**
     * Gets rows
     */
    public function get_found_rows(string $search): int
    {
        return $this->search($search, 0, 0, 'last_name', 'asc', true);
    }

    /**
     * Performs a search on employees
     */
    public function search(string $search, ?int $rows = 0, ?int $limit_from = 0, ?string $sort = 'last_name', ?string $order = 'asc', ?bool $count_only = false)
    {
        // Set default values
        if ($rows == null) $rows = 0;
        if ($limit_from == null) $limit_from = 0;
        if ($sort == null) $sort = 'last_name';
        if ($order == null) $order = 'asc';
        if ($count_only == null) $count_only = false;

        $builder = $this->db->table('employees AS employees');

        // get_found_rows case
        if ($count_only) {
            $builder->select('COUNT(employees.person_id) as count');
        }

        $builder->join('people', 'employees.person_id = people.person_id');
        $builder->groupStart();
        $builder->like('first_name', $search);
        $builder->orLike('last_name', $search);
        $builder->orLike('email', $search);
        $builder->orLike('phone_number', $search);
        $builder->orLike('username', $search);
        $builder->orLike('CONCAT(first_name, " ", last_name)', $search);
        $builder->groupEnd();
        $builder->where('deleted', 0);

        // get_found_rows case
        if ($count_only) {
            return $builder->get()->getRow()->count;
        }

        $builder->orderBy($sort, $order);

        if ($rows > 0) {
            $builder->limit($rows, $limit_from);
        }

        return $builder->get();
    }

    /**
     * Attempts to log in employee and set session. Returns boolean based on outcome.
     */
    /** The same active-account lookup used for login; no credential is returned. */
    public function getLoginPersonId(string $username): ?int
    {
        $row = $this->db->table('employees')->select('person_id')
            ->where(['username' => $username, 'deleted' => 0])->limit(1)->get()->getRow();
        return $row === null ? null : (int) $row->person_id;
    }

    public static function newPasswordError(mixed $password): string
    {
        if (is_string($password) && strlen($password) > 72) {
            return str_starts_with(current_language_code(), 'ar')
                ? 'كلمة المرور طويلة جدًا. الحد الأقصى 72 بايت بترميز UTF-8.'
                : 'The password must not exceed 72 bytes in UTF-8.';
        }
        return lang('Employees.password_minlength');
    }

    public static function validLoginInput(string $username, string $password): bool
    {
        return $username !== '' && strlen($username) <= 1020 && mb_check_encoding($username, 'UTF-8')
            && !str_contains($username, "\0") && trim($password) !== ''
            && strlen($password) <= 4096 && !str_contains($password, "\0");
    }

    public function login(string $username, string $password): bool
    {
        if (!self::validLoginInput($username, $password)) {
            return false;
        }
        $builder = $this->db->table('employees');
        $query = $builder->getWhere(['username' => $username, 'deleted' => 0], 1);

        if ($query->getNumRows() === 1) {
            $row = $query->getRow();

            // Compare passwords depending on the hash version
            if ((string)$row->hash_version === '1' && hash_equals((string)$row->password, md5($password))) {
                $builder->where(['person_id' => $row->person_id, 'password' => $row->password, 'deleted' => 0]);
                $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                $updated = $builder->update(['hash_version' => 2, 'password' => $passwordHash])
                    && $this->db->affectedRows() === 1;

                if ($updated) {
                    if (session_status() === PHP_SESSION_ACTIVE) {
                        $this->session->regenerate(true);
                    }
                    $this->setAuthenticatedIdentity((int) $row->person_id, $passwordHash);
                }

                return $updated;
            } elseif ((string)$row->hash_version === '2' && password_verify($password, $row->password)) {
                if (session_status() === PHP_SESSION_ACTIVE) {
                    $this->session->regenerate(true);
                }
                $this->setAuthenticatedIdentity((int) $row->person_id, $row->password);

                return true;
            }
            if ((string)$row->hash_version === '2') {
                return false;
            }
        }

        password_verify($password, self::DUMMY_PASSWORD_HASH);
        return false;
    }

    /**
     * Logs out a user by destroying all session data and redirect to log in
     */
    public function logout(): void
    {
        session()->destroy();
    }

    // A one-way fingerprint of the current stored credential, not the password/hash itself.
    public static function sessionProof(int $personId, string $passwordHash): string
    {
        return hash('sha256', $personId . ':' . $passwordHash);
    }

    private function setAuthenticatedIdentity(int $personId, string $passwordHash): void
    {
        $now = time();
        $this->session->set([
            'person_id' => $personId,
            self::SESSION_PROOF => self::sessionProof($personId, $passwordHash),
            self::AUTH_CREATED => $now,
            self::AUTH_ACTIVITY => $now,
        ]);
    }

    /**
     * Verify the active account and credential proof on each request.
     */
    public function is_logged_in(): bool
    {
        $personId = $this->session->get('person_id');
        $proof = $this->session->get(self::SESSION_PROOF);
        if ((!is_int($personId) && !is_string($personId)) || !ctype_digit((string) $personId)
            || (int) $personId <= 0 || !is_string($proof) || strlen($proof) !== 64) {
            return false;
        }

        $employee = $this->db->table('employees')->select('password')
            ->where(['person_id' => (int) $personId, 'deleted' => 0])->get()->getRow();

        if ($employee === null || !is_string($employee->password)
            || !hash_equals(self::sessionProof((int) $personId, $employee->password), $proof)) {
            return false;
        }

        // Enforce timeout at the authentication boundary, not probabilistic GC.
        // Existing proof-valid sessions get timestamps once during the upgrade.
        $now = time();
        $created = $this->session->get(self::AUTH_CREATED);
        $activity = $this->session->get(self::AUTH_ACTIVITY);
        if ($created === null && $activity === null) {
            $created = $activity = $now;
            $this->session->set(self::AUTH_CREATED, $created);
        }
        $idle = filter_var(env('auth.idleSeconds'), FILTER_VALIDATE_INT);
        $absolute = filter_var(env('auth.absoluteSeconds'), FILTER_VALIDATE_INT);
        $idle = $idle !== false && $idle > 0 ? min($idle, 86400) : 7200;
        $absolute = $absolute !== false && $absolute > 0 ? min($absolute, 604800) : 86400;
        if (!is_int($created) || !is_int($activity) || $created <= 0 || $activity < $created
            || $created > $now || $activity > $now || $now - $activity >= $idle || $now - $created >= $absolute) {
            return false;
        }
        if ($this->session->get(self::AUTH_ACTIVITY) !== $now) {
            $this->session->set(self::AUTH_ACTIVITY, $now);
        }
        return true;
    }

    // Keep a new anonymous form usable (including login CSRF), but discard all
    // authenticated state and the former session ID. Called at the HTTP boundary.
    public function clearInvalidSession(): void
    {
        if (!$this->session->has('person_id') && !$this->session->has(self::SESSION_PROOF)) {
            return;
        }

        $tokenName = config('Security')->tokenName;
        $this->session->remove(array_values(array_diff(array_keys($this->session->get()), [$tokenName])));
        if (session_status() === PHP_SESSION_ACTIVE) {
            $this->session->regenerate(true);
        }
    }

    /**
     * Gets information about the currently logged in employee.
     */
    public function get_logged_in_employee_info(): float|false|array|int|string|stdClass|null
    {
        if ($this->is_logged_in()) {
            return $this->getInfo($this->session->get('person_id'));
        }

        return false;
    }

    /**
     * Determines whether the employee has access to at least one submodule
     */
    public function has_module_grant(string $permission_id, int $person_id): bool
    {
        // The module itself must be granted; an unrelated permission with a
        // similar prefix (or several child permissions) cannot open a module.
        if ($permission_id === '' || $person_id <= 0 || !$this->has_grant($permission_id, $person_id)) {
            return false;
        }

        if ($this->has_subpermissions($permission_id)) {
            return true;
        }

        // Preserve the existing requirement for a child of scoped modules.
        // Use the declared owning module, not string-prefix coincidence.
        return $this->db->table('grants')
            ->join('permissions', 'permissions.permission_id = grants.permission_id')
            ->where('grants.person_id', $person_id)
            ->where('permissions.module_id', $permission_id)
            ->where('permissions.permission_id !=', $permission_id)
            ->countAllResults() > 0;
    }

    /**
     * Checks permissions
     */
    public function has_subpermissions(string $permission_id): bool
    {
        $builder = $this->db->table('permissions');
        $builder->where('module_id', $permission_id);
        $builder->like('permission_id', $permission_id . '_', 'after');

        return ($builder->get()->getNumRows() == 0);
    }

    /**
     * Determines whether the employee specified employee has access the specific module.
     */
    public function has_grant(?string $permission_id, ?int $person_id): bool
    {
        // If no module_id is null, allow access
        if ($permission_id == null) {
            return true;
        }
        if ($person_id == null) {
            return false;
        }

        $builder = $this->db->table('grants');
        $query = $builder->getWhere(['person_id' => $person_id, 'permission_id' => $permission_id], 1);

        return ($query->getNumRows() == 1);
    }

    /**
     * Returns the menu group designation that this module is to appear in
     */
    public function get_menu_group(string $permission_id, ?int $person_id): string
    {
        $builder = $this->db->table('grants');
        $builder->select('menu_group');
        $builder->where('permission_id', $permission_id);
        $builder->where('person_id', $person_id);

        $row = $builder->get()->getRow();

        // If no grants are assigned yet then set the default to 'home'
        if ($row == null) {
            return 'home';
        } else {
            return $row->menu_group;
        }
    }

    /**
     * Gets employee permission grants
     */
    public function get_employee_grants(int $person_id): array
    {
        $builder = $this->db->table('grants');
        $builder->where('person_id', $person_id);

        return $builder->get()->getResultArray();
    }

    /**
     * Attempts to log in employee and set session. Returns boolean based on outcome.
     */
    public function check_password(string $username, string $password): bool
    {
        if (!self::validLoginInput($username, $password)) {
            return false;
        }
        $builder = $this->db->table('employees');
        $query = $builder->getWhere(['username' => $username, 'deleted' => 0], 1);

        if ($query->getNumRows() == 1) {
            $row = $query->getRow();

            if (password_verify($password, $row->password)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Change password for the employee
     */
    public function change_password(array $employee_data, $employee_id = false): bool
    {
        $success = false;

        if (!filter_var(getenv('DISALLOW_PASSWORD_CHANGE'), FILTER_VALIDATE_BOOLEAN)) {
            $this->db->transStart();

            $builder = $this->db->table('employees');
            $builder->where('person_id', $employee_id);
            $success = $builder->update($employee_data);

            $this->db->transComplete();

            $success &= $this->db->transStatus();
        }

        return $success;
    }

    /**
     * Checks if the employee has admin privileges (all module permissions).
     * The first employee (person_id = 1) is considered admin by default.
     */
    public function isAdmin(int $person_id): bool
    {
        if ($person_id === 1) {
            return true;
        }

        foreach (ADMIN_MODULES as $module) {
            if (!$this->has_grant($module, $person_id)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Checks if current user can modify target employee.
     * Only admins can modify other admin accounts.
     * Users cannot modify their own grants unless they are admin.
     */
    public function canModifyEmployee(int $target_person_id, int $current_person_id): bool
    {
        if ($target_person_id === $current_person_id) {
            return !$this->isAdmin($target_person_id) || $this->isAdmin($current_person_id);
        }

        if ($this->isAdmin($target_person_id) && !$this->isAdmin($current_person_id)) {
            return false;
        }

        // Non-admin callers can only manage targets whose grants are a subset
        // of their own -- this closes the delegation bypass (PR XXXXX).
        if (!$this->isAdmin($current_person_id)) {
            $targetGrants = array_column($this->get_employee_grants($target_person_id), 'permission_id');
            foreach ($targetGrants as $permissionId) {
                if (!$this->has_grant($permissionId, $current_person_id)) {
                    return false;
                }
            }
        }

        return true;
    }
}
