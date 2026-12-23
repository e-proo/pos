<?php

declare(strict_types=1);

namespace Tests\Filters;

use App\Filters\Throttle;
use App\Libraries\LoginAttemptLimiter;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\Test\CIUnitTestCase;

class ThrottleTest extends CIUnitTestCase
{
    private Throttle $filter;
    private string $directory;
    private array $previous = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/pos-throttle-test-' . bin2hex(random_bytes(8));
        $this->setEnv('throttle.capacity', '5');
        $this->setEnv('throttle.ipCapacity', '30');
        $this->setEnv('throttle.seconds', '60');
        $this->setEnv('throttle.key', bin2hex(random_bytes(32)));
        $this->filter = new Throttle(new LoginAttemptLimiter($this->directory));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
        foreach ($this->previous as $key => [$env, $server, $process]) {
            if ($env === null) unset($_ENV[$key]);
            if ($env !== null) $_ENV[$key] = $env;
            if ($server === null) unset($_SERVER[$key]); else $_SERVER[$key] = $server;
            putenv($process === false ? $key : $key . '=' . $process);
        }
        parent::tearDown();
    }

    private function setEnv(string $key, string $value): void
    {
        $this->previous[$key] ??= [$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key)];
        $_ENV[$key] = $_SERVER[$key] = $value;
        putenv($key . '=' . $value);
    }

    private function request(string $ip, mixed $username, string $method = 'POST'): IncomingRequest
    {
        $request = $this->createMock(IncomingRequest::class);
        $request->method('getMethod')->willReturn($method);
        $request->method('getIPAddress')->willReturn($ip);
        $request->method('getPost')->with('username')->willReturn($username);
        $request->method('isAJAX')->willReturn(true);
        return $request;
    }

    public function testGetIsNeverThrottled(): void
    {
        for ($i = 0; $i < 10; ++$i) {
            $this->assertNull($this->filter->before($this->request('203.0.113.1', 'user', 'GET')));
        }
    }

    public function testAccountLimitAppliesAcrossAddressesAndCaseVariants(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            $this->assertNull($this->filter->before($this->request('203.0.113.' . ($i + 1), 'User')));
        }
        $response = $this->filter->before($this->request('203.0.113.99', ' user '));
        $this->assertSame(429, $response->getStatusCode());
        $this->assertGreaterThan(0, (int)$response->getHeaderLine('Retry-After'));
        $payload = json_decode($response->getJSON(), true);
        $this->assertFalse($payload['success']);
        $this->assertSame(lang('Login.too_many_attempts'), $payload['message']);
        $this->assertGreaterThan(0, $payload['retry_after']);
    }

    public function testDifferentCashiersOnTheSameIpHaveSeparateBudgets(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            $this->assertNull($this->filter->before($this->request('::1', 'cashier1')));
        }
        $this->assertSame(429, $this->filter->before($this->request('::1', 'cashier1'))->getStatusCode());
        for ($i = 0; $i < 5; ++$i) {
            $this->assertNull($this->filter->before($this->request('::1', 'cashier2')));
        }
    }

    public function testNetworkLimitCountsDifferentAndMalformedUsernames(): void
    {
        $this->setEnv('throttle.ipCapacity', '4');
        foreach (['a', ['array'], null, 'b'] as $name) {
            $this->assertNull($this->filter->before($this->request('203.0.113.8', $name)));
        }
        $this->assertSame(429, $this->filter->before($this->request('203.0.113.8', 'c'))->getStatusCode());
    }

    public function testInvalidOrZeroCapacityCannotDisableAccountProtection(): void
    {
        foreach (['0', 'five', '-1'] as $index => $capacity) {
            $this->setEnv('throttle.capacity', $capacity);
            $ip = '203.0.113.' . (20 + $index);
            for ($i = 0; $i < 5; ++$i) {
                $this->assertNull($this->filter->before($this->request($ip, 'fixture' . $index)));
            }
            $this->assertSame(429, $this->filter->before($this->request($ip, 'fixture' . $index))->getStatusCode());
        }
    }

    public function testStoreFailureIsNotABypass(): void
    {
        mkdir($this->directory, 0700);
        file_put_contents($this->directory . '/attempts.json', 'corrupt');
        $response = $this->filter->before($this->request('203.0.113.11', 'account'));
        $this->assertSame(503, $response->getStatusCode());
    }

    public function testAtomicStorePersistsAcrossInstancesAndUnlocksWithoutExtension(): void
    {
        $key = hash('sha256', 'account');
        $ip = hash('sha256', 'network');
        $a = new LoginAttemptLimiter($this->directory);
        $b = new LoginAttemptLimiter($this->directory);
        $this->assertSame(0, $a->reserve([$key => 2, $ip => 10], 60, 1000));
        $this->assertSame(0, $b->reserve([$key => 2, $ip => 10], 60, 1001));
        $this->assertSame(59, $a->reserve([$key => 2, $ip => 10], 60, 1001));
        $this->assertTrue($a->newlyBlocked());
        $this->assertSame(1, $b->reserve([$key => 2, $ip => 10], 60, 1059));
        $this->assertFalse($b->newlyBlocked());
        $this->assertSame(0, $a->reserve([$key => 2, $ip => 10], 60, 1060));
        $b->clear($key, 1061);
        $this->assertSame(0, $a->reserve([$key => 2, $ip => 10], 60, 1061));
    }
}
