<?php

namespace App\Controllers;

use App\Filters\Throttle;
use App\Libraries\MY_Migration;
use App\Libraries\SafeMedia;
use App\Models\Employee;
use CodeIgniter\Events\Events;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Model;
use Config\OSPOS;
use Config\Services;
use Exception;

/**
 * @property employee employee
 */
class Login extends BaseController
{
    public Model $employee;

    public function index(): string|RedirectResponse|ResponseInterface
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        $this->employee = model(Employee::class);
        if (!$this->employee->is_logged_in()) {
            $this->employee->clearInvalidSession();
            $migration = new MY_Migration(config('Migrations'));
            $config = config(OSPOS::class)->settings;

            $gcaptchaEnabled = array_key_exists('gcaptcha_enable', $config)
                ? $config['gcaptcha_enable']
                : false;

            $currentVersion = MY_Migration::getCurrentVersion();

            if ($currentVersion === null) {
                return $this->response->setJSON([
                    'success' => false,
                    'message' => lang('Login.migration_error_connection')
                ])->setStatusCode(503);
            }

            $latestVersion = $migration->getLatestMigration();

            $validation = Services::validation();

            $data = [
                'hasErrors'       => false,
                'isNewInstall'    => $currentVersion === 0,
                'isLatest'        => $latestVersion === $currentVersion && !service('pluginManager')->hasPendingMigrations(),
                'latestVersion'   => $latestVersion,
                'gcaptchaEnabled' => $gcaptchaEnabled,
                'config'          => $config,
                'validation'      => $validation
            ];

            if ($this->request->getMethod() !== 'POST') {
                return view('login', $data);
            }

            if (!$data['isNewInstall'] && !$this->credentialShapeIsValid()) {
                $validation->setError('username', lang('Login.invalid_username_and_password'));
                $data['hasErrors'] = true;
                return view('login', $data);
            }

            if (!$data['isLatest'] || $data['isNewInstall']) {
                // For non-new installs, validate credentials before running migration.
                // New installs have no existing credentials to validate against.
                if (!$data['isNewInstall']) {
                    $rules = [
                        'username' => 'required|login_check[data]',
                        'password' => 'required',
                    ];
                    $messages = [
                        'username' => [
                            'required'    => lang('Login.required_username'),
                            'login_check' => lang('Login.invalid_username_and_password'),
                        ],
                        'password' => [
                            'required' => lang('Login.required_password'),
                        ],
                    ];

                    if (!$this->validate($rules, $messages)) {
                        $data['hasErrors'] = !empty($validation->getErrors());
                        $this->employee->clearInvalidSession();
                        return view('login', $data);
                    }
                    if (!$this->authorizeMigration()) {
                        $validation->setError('username', lang('Login.invalid_username_and_password'));
                        $data['hasErrors'] = true;
                        return $this->response->setStatusCode(403)->setBody(view('login', $data));
                    }
                }

                ignore_user_abort(true);
                set_time_limit(3600);

                try {
                    $migration->setNamespace('App')->runLocked($data['isNewInstall']);
                } catch (Exception $e) {
                    if (str_contains($e->getMessage(), 'Migration already in progress')) {
                        $data['hasErrors'] = true;
                        $validation->addError('username', lang('Login.migration_running'));
                        return view('login', $data);
                    }
                    log_message('error', 'Migration failed: ' . $e->getMessage());
                    $validation->setError('username', lang('Login.migration_failed'));
                    $data['hasErrors'] = true;
                    return $this->response->setStatusCode(503)->setBody(view('login', $data));
                }

                return redirect()->to('login');
            }

            $rules = [
                'username' => 'required|login_check[data]',
                'password' => 'required',
            ];
            $messages = [
                'username' => [
                    'required'    => lang('Login.required_username'),
                    'login_check' => lang('Login.invalid_username_and_password'),
                ],
                'password' => [
                    'required' => lang('Login.required_password'),
                ],
            ];

            if (!$this->validate($rules, $messages)) {
                $data['hasErrors'] = !empty($validation->getErrors());
                $this->employee->clearInvalidSession();
                return view('login', $data);
            }

            Throttle::clearSuccessful((int)session('person_id'));
            Events::trigger('user_logged_in', (int)session('person_id'), []);
        }

        return redirect()->to('home');
    }

    public function getLogo(): ResponseInterface
    {
        // The public sign-in page needs only the configured store logo. Never
        // take a filename or filesystem path from the request.
        $name  = (string) (config(OSPOS::class)->settings['company_logo'] ?? '');
        $image = SafeMedia::readRaster(FCPATH . 'uploads', $name);
        $this->response->setHeader('Cache-Control', 'private, no-store')
            ->setHeader('X-Content-Type-Options', 'nosniff');

        return $image === null ? $this->response->setStatusCode(404)
            : $this->response->setContentType($image['mime'])->setBody($image['bytes']);
    }

    public function migrate(): ResponseInterface
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        $this->employee = model(Employee::class);
        $currentVersion = MY_Migration::getCurrentVersion();

        if ($currentVersion === null) {
            return $this->response->setJSON([
                'success' => false,
                'message' => lang('Login.migration_error_connection')
            ])->setStatusCode(503);
        }

        // Only a confirmed empty database counts as a new install with no credentials to check.
        $isNewInstall = $currentVersion === 0;

        if (!$isNewInstall) {
            if (!$this->credentialShapeIsValid()) {
                return $this->response->setJSON(['success' => false,
                    'message' => lang('Login.invalid_username_and_password')])->setStatusCode(401);
            }
            $rules = [
                'username' => 'required|login_check[data]',
                'password' => 'required',
            ];
            $messages = [
                'username' => [
                    'required'    => lang('Login.required_username'),
                    'login_check' => lang('Login.invalid_username_and_password'),
                ],
                'password' => [
                    'required' => lang('Login.required_password'),
                ],
            ];

            if (!$this->validate($rules, $messages)) {
                $this->employee->clearInvalidSession();
                return $this->response->setJSON([
                    'success' => false,
                    'message' => lang('Login.invalid_username_and_password')
                ])->setStatusCode(401);
            }
            if (!$this->authorizeMigration()) {
                return $this->response->setJSON([
                    'success' => false,
                    'message' => lang('Login.invalid_username_and_password')
                ])->setStatusCode(403);
            }
        }

        try {
            $migration = new MY_Migration(config('Migrations'));

            ignore_user_abort(true);
            set_time_limit(3600);
            $migration->setNamespace('App')->runLocked($isNewInstall);

            service('pluginManager')->runPendingMigrations();

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Migration completed successfully'
            ]);

        } catch (Exception $e) {
            if (str_contains($e->getMessage(), 'Migration already in progress')) {
                return $this->response->setJSON([
                    'success' => false,
                    'message' => lang('Login.migration_running')
                ])->setStatusCode(202);
            }

            log_message('error', 'Migration failed: ' . $e->getMessage());

            return $this->response->setJSON([
                'success' => false,
                'message' => lang('Login.migration_failed')
            ])->setStatusCode(500);
        }
    }

    /** Reject malformed fields before CI validation can pass them to a typed rule. */
    private function credentialShapeIsValid(): bool
    {
        $username = $this->request->getPost('username');
        $password = $this->request->getPost('password');
        return ($username === null || (is_string($username) && strlen($username) <= 1020
                && mb_check_encoding($username, 'UTF-8') && !str_contains($username, "\0")))
            && ($password === null || (is_string($password) && strlen($password) <= 4096
                && !str_contains($password, "\0")));
    }

    /**
     * Migration is an administrative reauthentication, not an ordinary login.
     * Never leave a freshly authenticated identity behind, even on denial or failure.
     */
    private function authorizeMigration(): bool
    {
        $person = (int)session('person_id');
        try {
            return $person > 0 && $this->employee->isAdmin($person);
        } finally {
            Throttle::clearSuccessful($person);
            $this->employee->clearInvalidSession();
        }
    }
}
