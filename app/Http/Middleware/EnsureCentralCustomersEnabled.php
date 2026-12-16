<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the customer list and history (personal data, spec 0021) off until a
 * deployment opts in. Runs after the token check, so callers without a token
 * still get 401, not a hint about the switch.
 */
class EnsureCentralCustomersEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('central.customers.enabled')) {
            return response('', 404);
        }

        return $next($request);
    }
}
