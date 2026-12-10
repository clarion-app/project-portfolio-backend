<?php

namespace ClarionApp\ProjectPortfolio\Http\Middleware;

use ClarionApp\ProjectPortfolio\Assistant\AssistantCaller;
use ClarionApp\ProjectPortfolio\Assistant\AssistantOffering;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * Refuses the assistant's calls to portfolio routes it is not offered.
 *
 * Runs in the package's route group after `auth:api`, so an unauthenticated
 * request is still answered 401. It judges the route the router actually
 * matched, not the operation the assistant named:
 * - a route whose name, method and path are one of AssistantOffering::ALLOWED
 *   passes without looking at the token;
 * - any other route, named or not (including one added later inside the
 *   group), answers the assistant's token 403 with a fixed body before the
 *   controller, its form request or any query of the controller runs;
 * - every other caller (the screens, people, any other token, a cookie
 *   token, no token) passes unchanged.
 *
 * Judging the matched route also refuses a call that reaches a route not
 * offered through an offered one, by an unencoded `?`, `#` or dot segment in
 * a path parameter. It cannot refuse a call carried out of the portfolio's
 * routes into another package's.
 */
class RefusesUnofferedAssistantCalls
{
    public const REASON = 'not_offered_to_assistant';

    public const MESSAGE = 'The assistant cannot do this. The owner can do it on the Portfolio screens.';

    public function __construct(
        private readonly AssistantCaller $caller,
    ) {
    }

    public function handle(Request $request, Closure $next)
    {
        if ($this->isOffered($request->route())) {
            return $next($request);
        }

        if ($this->caller->isAssistant($request)) {
            return new JsonResponse(['reason' => self::REASON, 'message' => self::MESSAGE], 403);
        }

        return $next($request);
    }

    /** True when the matched route is one of the offered operations: same name, method and path. */
    private function isOffered(mixed $route): bool
    {
        if (! $route instanceof Route) {
            return false;
        }

        $name = $route->getName();
        $path = '/'.ltrim($route->uri(), '/');
        $path = str_starts_with($path, '/api/') ? substr($path, 4) : $path;

        foreach (AssistantOffering::ALLOWED as [$id, $method, $allowedPath]) {
            if ($name === $id
                && in_array(strtoupper($method), $route->methods(), true)
                && $path === $allowedPath) {
                return true;
            }
        }

        return false;
    }
}
