<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\API\ResponseTrait;
use CodeIgniter\Boot;
use CodeIgniter\Debug\ExceptionHandlerInterface;
use CodeIgniter\HTTP\Exceptions\HTTPException;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Throwable;

/**
 * Production HTTP errors must be generic; do not even collect an exception
 * trace. CI4 4.7.7's stock HTML renderer masks arguments before rendering a
 * generic page, which can fail recursively on frames without an args key.
 * Keep the stock handler for CLI and all non-production environments.
 */
final class PosProductionExceptionHandler implements ExceptionHandlerInterface
{
    use ResponseTrait;

    /**
     * ResponseTrait needs this request.
     */
    private ?RequestInterface $request = null;

    /**
     * ResponseTrait needs this response.
     */
    private ?ResponseInterface $response = null;

    public function __construct(
        private readonly ExceptionHandlerInterface $framework,
        private readonly string $errorViewPath,
    ) {
    }

    public function handle(
        Throwable $exception,
        RequestInterface $request,
        ResponseInterface $response,
        int $statusCode,
        int $exitCode,
    ): void {
        if (!$request instanceof IncomingRequest) {
            $this->framework->handle($exception, $request, $response, $statusCode, $exitCode);

            return;
        }

        // Discard partial output in the current cleanable web buffer, but
        // preserve the framework worker/test's surrounding output capture.
        if (ENVIRONMENT !== 'testing' && !Boot::isWorkerMode() && !headers_sent() && ob_get_level() > 0) {
            $buffer = ob_get_status();
            if (($buffer['flags'] & PHP_OUTPUT_HANDLER_CLEANABLE) !== 0) {
                ob_clean();
            }
        }

        // No exception data is supplied to the production response path.
        $this->prepareResponse($request, $response, $statusCode)->send();
        if (ENVIRONMENT !== 'testing' && !Boot::isWorkerMode()) {
            exit($exitCode);
        }
    }

    private function prepareResponse(IncomingRequest $request, ResponseInterface $response, int $statusCode): ResponseInterface
    {
        $this->request  = $request;
        $this->response = $response;

        try {
            $response->setStatusCode($statusCode);
        } catch (HTTPException) {
            $statusCode = 500;
            $response->setStatusCode($statusCode);
        }

        $response->noCache();

        // Remove stale redirect/download metadata from an interrupted action.
        foreach (['Location', 'Content-Length', 'Content-Disposition', 'Content-Encoding', 'Content-Range', 'ETag', 'Last-Modified'] as $header) {
            $response->removeHeader($header);
        }

        if (!str_contains($request->getHeaderLine('Accept'), 'text/html')) {
            // Preserve the framework's production empty-data API negotiation.
            // Never interpolate exception messages or argument values.
            try {
                return $this->respond('', $statusCode);
            } catch (Throwable) {
                return $response->setStatusCode($statusCode)->setContentType('application/json')->setBody('');
            }
        }

        return $response->setContentType('text/html')->setBody($this->renderHtml($statusCode));
    }

    private function renderHtml(int $statusCode): string
    {
        $name = match ($statusCode) {
            400     => 'error_400.php',
            404     => 'error_404.php',
            default => 'production.php',
        };
        $file = rtrim($this->errorViewPath, '/\\') . DIRECTORY_SEPARATOR . 'html' . DIRECTORY_SEPARATOR . $name;
        if (is_file($file)) {
            $level = ob_get_level();
            ob_start();

            try {
                // The fixed 400 template expects message in development; never
                // supply any exception details, including in accidental tests.
                $message = '';
                include $file;

                return (string) ob_get_clean();
            } catch (Throwable) {
                while (ob_get_level() > $level) {
                    ob_end_clean();
                }
            }
        }

        // An early boot/template failure must not recurse into exception
        // rendering. Static fallback keeps status and required attribution.
        return '<!doctype html><html lang="ar" dir="rtl"><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>تعذر إكمال الطلب</title><main><h1>' . $statusCode . '</h1><p>تعذر إكمال الطلب.</p></main>'
            . '<footer dir="ltr"><a href="https://opensourcepos.org" target="_blank" rel="noopener noreferrer">'
            . 'Open Source Point of Sale</a></footer></html>';
    }
}
