<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Http\Middleware;

use Closure;
use ESoul\LaravelAiConnector\AiConnector;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The switch: while the connector is off (config, or the application's own switch) the route does not exist. Alias `ai-connector.enabled`. */
final class EnsureEnabled
{
    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response {
        abort_unless(AiConnector::enabled(), 404);

        return $next($request);
    }
}
