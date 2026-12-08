<?php

namespace ClarionApp\ProjectPortfolio\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Marks a request as wanting JSON before authentication runs, so an
 * unauthenticated request answers a plain 401 JSON body (not a redirect to a
 * login route).
 */
class AnswersJson
{
    public function handle(Request $request, Closure $next)
    {
        $request->headers->set('Accept', 'application/json');

        return $next($request);
    }
}
