<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\PosProductionExceptionHandler;
use CodeIgniter\Debug\ExceptionHandlerInterface;
use CodeIgniter\HTTP\CLIRequest;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use ReflectionMethod;
use RuntimeException;

final class PosProductionExceptionHandlerTest extends CIUnitTestCase
{
    private function request(string $accept): IncomingRequest
    {
        $request = new IncomingRequest(config(App::class), new URI('http://localhost/'), '', new UserAgent());
        $request->setHeader('Accept', $accept);

        return $request;
    }

    private function response(): Response
    {
        return new Response(config(App::class));
    }

    public function testProductionHtmlUsesActualSafeErrorTemplatesAndStatusWithoutUpstreamAttribution(): void
    {
        $handler = new PosProductionExceptionHandler($this->createMock(ExceptionHandlerInterface::class), APPPATH . 'Views/errors');
        $prepare = new ReflectionMethod(PosProductionExceptionHandler::class, 'prepareResponse');
        foreach ([400, 404, 500] as $status) {
            $response = $prepare->invoke($handler, $this->request('text/html'), $this->response(), $status);
            $this->assertSame($status, $response->getStatusCode());
            $this->assertStringContainsString('text/html', $response->getHeaderLine('Content-Type'));
            $this->assertStringContainsString('no-store', $response->getHeaderLine('Cache-Control'));
            $this->assertStringNotContainsString('Open Source Point of Sale', $response->getBody());
            $this->assertStringNotContainsString('href="https://opensourcepos.org"', $response->getBody());
            $this->assertStringNotContainsString('Stack trace', $response->getBody());
            if ($status === 404) {
                $this->assertStringContainsString('<p class="code" dir="ltr">404</p>', $response->getBody());
            }
        }
    }

    public function testProductionApiReturnsEmptyDataAndClearsStaleRedirect(): void
    {
        $handler = new PosProductionExceptionHandler($this->createMock(ExceptionHandlerInterface::class), APPPATH . 'Views/errors');
        $prepare = new ReflectionMethod(PosProductionExceptionHandler::class, 'prepareResponse');
        $response = $this->response();
        $response->setHeader('Location', 'http://localhost/wrong');
        $response->setHeader('Content-Disposition', 'attachment; filename=wrong.txt');
        $response->setHeader('Content-Encoding', 'gzip');
        $response->setHeader('ETag', '"stale"');
        $result = $prepare->invoke($handler, $this->request('application/json'), $response, 500);
        $this->assertSame(500, $result->getStatusCode());
        $this->assertStringContainsString('application/json', $result->getHeaderLine('Content-Type'));
        $this->assertContains($result->getBody(), ['', '""']);
        $this->assertSame('', $result->getHeaderLine('Location'));
        $this->assertSame('', $result->getHeaderLine('Content-Disposition'));
        $this->assertSame('', $result->getHeaderLine('Content-Encoding'));
        $this->assertSame('', $result->getHeaderLine('ETag'));
        $this->assertStringContainsString('no-store', $result->getHeaderLine('Cache-Control'));
    }

    public function testMissingTemplateUsesStaticGenericFallback(): void
    {
        $handler = new PosProductionExceptionHandler($this->createMock(ExceptionHandlerInterface::class), APPPATH . 'Views/nonexistent-error-fixture');
        $prepare = new ReflectionMethod(PosProductionExceptionHandler::class, 'prepareResponse');
        $response = $prepare->invoke($handler, $this->request('text/html'), $this->response(), 404);
        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringContainsString('<h1>404</h1>', $response->getBody());
        $this->assertStringNotContainsString('Open Source Point of Sale', $response->getBody());
        $this->assertStringNotContainsString('nonexistent-error-fixture', $response->getBody());
    }

    public function testCliStillUsesFrameworkHandler(): void
    {
        $exception = new RuntimeException('synthetic fixture');
        $request = new CLIRequest(config(App::class));
        $response = $this->response();
        $framework = $this->createMock(ExceptionHandlerInterface::class);
        $framework->expects($this->once())->method('handle')->with($exception, $request, $response, 500, 1);
        $handler = new PosProductionExceptionHandler($framework, APPPATH . 'Views/errors');
        $handler->handle($exception, $request, $response, 500, 1);
    }
}
