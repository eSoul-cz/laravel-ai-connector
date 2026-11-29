<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Http\Middleware;

use Closure;
use ESoul\LaravelAiConnector\AccessLevel;
use ESoul\LaravelAiConnector\AiConnector;
use ESoul\LaravelAiConnector\Auth\ConnectorGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates an MCP request through the `ai-connector` guard. An unauthenticated request gets 401 JSON with the
 * `WWW-Authenticate` challenge that points at the protected-resource metadata (RFC 9728, MCP authorization), whatever its
 * `Accept` header says. It never redirects, so a project without a `login` route cannot turn it into a 500. Alias
 * `ai-connector.auth`; AiConnector::route() puts it first on the MCP route and takes laravel/mcp's own challenge off it.
 */
final class AuthenticateConnector
{
    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response {
        $guard = Auth::guard(AiConnector::GUARD);

        if ( ! $guard instanceof ConnectorGuard) {
            throw new LogicException('The `ai-connector` guard is not the package guard; check config/auth.php.');
        }

        if ($guard->check()) {
            return $next($request);
        }

        $challenge = [
            'realm="mcp"',
            'resource_metadata="' . AiConnector::resourceMetadataUrl() . '"',
            'scope="' . implode(' ', AccessLevel::values()) . '"',
        ];

        if ($guard->rejectedToken()) {
            $challenge[] = 'error="invalid_token"';
        }

        return new JsonResponse(
            [
                'error' => $guard->rejectedToken() ? 'invalid_token' : 'unauthorized',
                'error_description' => $guard->rejectedToken()
                    ? 'The access token is invalid, expired, revoked or not meant for this resource.'
                    : 'Authentication is required. Connect through the OAuth flow described in the resource metadata.',
            ],
            401,
            ['WWW-Authenticate' => 'Bearer ' . implode(', ', $challenge)],
        );
    }
}
