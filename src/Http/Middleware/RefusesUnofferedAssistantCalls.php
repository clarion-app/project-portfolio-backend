<?php

namespace ClarionApp\ProjectPortfolio\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Refuses the assistant's calls to portfolio routes it is not offered.
 *
 * Not decided yet: every request passes unchanged.
 */
class RefusesUnofferedAssistantCalls
{
    public function handle(Request $request, Closure $next)
    {
        return $next($request);
    }
}
