<?php

namespace App\Filters;

use CodeIgniter\Filters\CSRF;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;

class StrictCsrf extends CSRF
{
    public function before(RequestInterface $request, $arguments = null)
    {
        // CI 4.7.6 compares the request verb case-sensitively during CSRF verification.
        // Fail closed for noncanonical HTTP methods rather than letting them reach routing.
        if ($request instanceof IncomingRequest
            && !in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return service('response')->setStatusCode(405);
        }

        return parent::before($request, $arguments);
    }
}
