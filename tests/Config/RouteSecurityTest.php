<?php

declare(strict_types=1);

namespace Tests\Config;

use CodeIgniter\Test\CIUnitTestCase;
use Config\Services;

class RouteSecurityTest extends CIUnitTestCase
{
    public function testCoreDispatchUsesExplicitHttpMethodsAndStaticHandlers(): void
    {
        $routes = Services::routes();
        $routes->loadRoutes();
        $this->assertFalse($routes->shouldAutoRoute());
        foreach (['GET', 'POST'] as $verb) {
            $handlers = $routes->getRoutes($verb, false);
            $this->assertNotEmpty($handlers);
            foreach ($handlers as $uri => $handler) {
                if (!is_string($handler)) {
                    continue;
                }
                [$target] = explode('/', $handler, 2);
                $this->assertStringNotContainsString('$', $target, $uri . ' must not choose its controller/method dynamically');
                $this->assertStringNotContainsString('Secure_Controller::', $target);
                if ($verb === 'GET') {
                    $this->assertDoesNotMatchRegularExpression('/::post[A-Z_]/i', $target, $uri);
                }
            }
        }
        $this->assertSame([], $routes->getRoutes('*', false), 'No wildcard HTTP methods');
    }
}
