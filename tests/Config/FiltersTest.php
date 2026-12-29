<?php

declare(strict_types=1);

namespace Tests\Config;

use Tests\Support\EmployeeSessionFixture;
use CodeIgniter\Config\Factories;
use CodeIgniter\Config\Services;
use CodeIgniter\Filters\Filters as FilterService;
use CodeIgniter\Security\Exceptions\SecurityException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Filters;
use ReflectionClass;
use Tests\Support\DatabaseBootstrapTrait;

class FiltersTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use FeatureTestTrait;

    protected $migrate = true;
    protected $migrateOnce = true;
    protected $seedOnce = true;
    protected $refresh = false;
    protected $namespace = 'App';

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();
    }

    protected function tearDown(): void
    {
        Factories::reset('config');
        Services::resetSingle('filters');
        Services::resetSingle('security');
        Services::resetSingle('throttler');

        parent::tearDown();
    }

    private function enableCsrfFilter(): void
    {
        $defaultProperties = (new ReflectionClass(Filters::class))->getDefaultProperties();
        $filtersConfig = config(Filters::class);
        $filtersConfig->globals['before']['csrf'] = $defaultProperties['globals']['before']['csrf'];
        Services::resetSingle('filters');
        Services::resetSingle('security');
    }

    public function testGlobalsBefore_ConfiguresLoginAndMigrateExclusionsAsArrays(): void
    {
        $defaultProperties = (new ReflectionClass(Filters::class))->getDefaultProperties();
        $before = $defaultProperties['globals']['before'];

        $this->assertSame(['login', 'login/logo', 'migrate', 'plugins/whatsapp/webhook'], $before['isLoggedIn']['except']);
        $this->assertSame(['plugins/whatsapp/webhook'], $before['csrf']['except']);
    }

    public function testBeforeFilters_RequiresCsrfForAnonymousLoginPost(): void
    {
        $this->enableCsrfFilter();
        Services::session()->destroy();

        $this->get('/login')->assertStatus(200);
        $this->expectException(SecurityException::class);
        $this->post('/login', ['username' => '', 'password' => '']);
    }

    public function testBeforeFilters_RequiresCsrfForAnonymousMigrationPost(): void
    {
        $this->enableCsrfFilter();
        Services::session()->destroy();

        $this->expectException(SecurityException::class);
        $this->post('/migrate', ['username' => '', 'password' => '']);
    }

    public function testBeforeFilters_RejectsLegacyIdentityWithoutProof(): void
    {
        $this->withSession(['person_id' => 1]);
        $this->get('/home')->assertRedirectTo('login');
    }

    public function testBeforeFilters_RequiresAuthenticationOnProtectedRoute(): void
    {
        $this->enableCsrfFilter();
        Services::session()->destroy();

        $response = $this->get('/home');

        $response->assertRedirectTo('login');
    }

    public function testBeforeFilters_RejectsTokenlessPostOnProtectedRouteWhenCsrfEnabled(): void
    {
        $this->enableCsrfFilter();
        $this->withSession(EmployeeSessionFixture::data(['person_id' => 1, 'menu_group' => 'home']));

        $this->expectException(SecurityException::class);
        $this->post('/home/save', [
            'current_password' => 'pointofsale',
            'password'         => 'newpassword123',
        ]);
    }

    private function beforeFiltersFor(string $uri): array
    {
        $defaultProperties = (new ReflectionClass(Filters::class))->getDefaultProperties();
        $filtersConfig = new Filters();
        $filtersConfig->globals = $defaultProperties['globals'];

        $service = new FilterService($filtersConfig, Services::incomingrequest(null, false), Services::response(null, false));
        $service->initialize($uri);

        return $service->getFilters()['before'];
    }

    public function testBeforeFilters_SkipsLoginAndCsrfForPluginWebhookOnly(): void
    {
        $webhookFilters = $this->beforeFiltersFor('plugins/whatsapp/webhook');
        $this->assertNotContains('isLoggedIn', $webhookFilters);
        $this->assertNotContains('csrf', $webhookFilters);

        $unregistered = $this->beforeFiltersFor('plugins/unregistered/webhook');
        $this->assertContains('isLoggedIn', $unregistered);
        $this->assertContains('csrf', $unregistered);

        $salesFilters = $this->beforeFiltersFor('sales');
        $this->assertContains('isLoggedIn', $salesFilters);
        $this->assertContains('csrf', $salesFilters);
    }
}
