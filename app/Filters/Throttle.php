<?php

namespace App\Filters;

use App\Libraries\LoginAttemptLimiter;
use App\Models\Employee;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Services;
use Throwable;

/**
 * Shared fixed-window limits for account and source. Account identities are
 * resolved with the same database collation as authentication, so aliases
 * of a real account consume the same budget. Works offline and across workers.
 */
class Throttle implements FilterInterface
{
    public function __construct(private ?LoginAttemptLimiter $limiter = null)
    {
    }

    private static function store(): LoginAttemptLimiter
    {
        return new LoginAttemptLimiter(WRITEPATH . 'login-security'
            . (ENVIRONMENT === 'testing' ? '-test-' . getmypid() : ''));
    }

    private static function positiveSetting(string $name, int $fallback, int $max): int
    {
        $value = filter_var(env($name), FILTER_VALIDATE_INT);
        return $value !== false && $value > 0 ? min($max, $value) : $fallback;
    }

    private static function key(string $scope, string $value, string $secret): string
    {
        return hash_hmac('sha256', $scope . ':' . $value, $secret);
    }

    private static function identity(mixed $username): ?string
    {
        if (!is_string($username) || trim($username) === '' || strlen($username) > 1020
            || !mb_check_encoding($username, 'UTF-8') || str_contains($username, "\0")) {
            return null;
        }
        // Existing account aliases (case, accents and trailing spaces under the
        // database collation) must not receive independent attempt counters.
        try {
            $id = model(Employee::class)->getLoginPersonId($username);
            if ($id !== null) {
                return 'person:' . $id;
            }
        } catch (Throwable) {
            // Before initial installation there may be no employees table.
            // The IP limit still applies; login/migrate owns database errors.
        }
        return 'name:' . mb_strtolower(trim($username), 'UTF-8');
    }

    public function before(RequestInterface $request, $arguments = null)
    {
        if ($request->getMethod() !== 'POST') {
            return null;
        }

        $passwordChange = in_array('password-change', (array) $arguments, true);
        $scope = $passwordChange ? 'password-change' : 'login';
        $capacity = self::positiveSetting('throttle.capacity', 5, 10000);
        // Larger shared-network budget, separate from each account's limit.
        $ipCapacity = self::positiveSetting('throttle.ipCapacity', max(30, $capacity * 6), 100000);
        $seconds = self::positiveSetting('throttle.seconds', 60, 3600);
        $identity = $passwordChange
            ? 'person:' . (int) session()->get('person_id')
            : self::identity($request->getPost('username'));

        try {
            helper('security');
            $secret = checkThrottleEncryption();
            $ip = $request->getIPAddress();
            $limits = [self::key($scope . '-ip', $ip, $secret) => $ipCapacity];
            if ($identity !== null) {
                $limits[self::key($scope . '-account', $identity, $secret)] = $capacity;
            }
            $limiter = $this->limiter ?? self::store();
            $retryAfter = $limiter->reserve($limits, $seconds);
        } catch (Throwable $error) {
            // A broken limiter must not silently permit unlimited guesses.
            log_message('critical', 'Authentication rate limiter unavailable ({type}).', ['type' => $error::class]);
            return $this->reject($request, $passwordChange, 503, 0);
        }

        if ($retryAfter > 0) {
            if ($limiter->newlyBlocked()) {
                log_message('warning', 'Authentication temporarily rate limited ({scope}).', ['scope' => $scope]);
            }
            return $this->reject($request, $passwordChange, 429, $retryAfter);
        }
        return null;
    }

    /** Successful credentials clear only this account, never the shared IP budget. */
    public static function clearSuccessful(int $personId, bool $passwordChange = false): void
    {
        if ($personId <= 0) {
            return;
        }
        try {
            helper('security');
            $scope = $passwordChange ? 'password-change' : 'login';
            self::store()->clear(self::key($scope . '-account', 'person:' . $personId, checkThrottleEncryption()));
        } catch (Throwable $error) {
            log_message('warning', 'Could not clear authentication account counter ({type}).', ['type' => $error::class]);
        }
    }

    private function reject(RequestInterface $request, bool $passwordChange, int $status, int $retry): ResponseInterface
    {
        $message = lang($status === 429 ? 'Login.too_many_attempts' : 'Login.migration_error_connection');
        $response = Services::response()->setStatusCode($status)->setHeader('Cache-Control', 'no-store');
        if ($retry > 0) {
            $response->setHeader('Retry-After', (string) $retry);
        }
        // Keep AJAX migration/password forms machine-readable. Normal login
        // posts render a real, local HTML page rather than a raw JSON error.
        if ($passwordChange || $request->isAJAX() || basename($request->getUri()->getPath()) === 'migrate'
            || str_contains($request->getHeaderLine('Accept'), 'application/json') || ENVIRONMENT === 'testing') {
            return $response->setJSON(['success' => false, 'message' => $message, 'retry_after' => $retry]);
        }
        return $response->setBody(view('login_throttled', ['message' => $message, 'retry' => $retry]));
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
