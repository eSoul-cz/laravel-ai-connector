<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Http\Controllers;

use ESoul\LaravelAiConnector\AccessLevel;
use ESoul\LaravelAiConnector\AiConnector;
use Illuminate\Http\JsonResponse;

/**
 * The protected-resource metadata of the MCP endpoint (RFC 9728). It is served at the origin with the resource's path inserted
 * (`/.well-known/oauth-protected-resource/mcp`) and, for clients that look there first, at the bare well-known URL. A path that
 * is not the resource's own is not a document of this server.
 */
final class ProtectedResourceMetadataController
{
    public function __invoke(?string $path = null): JsonResponse {
        $path = $path === null || $path === '' ? '' : '/' . ltrim($path, '/');

        abort_unless($path === '' || $path === AiConnector::resourcePath(), 404);

        return new JsonResponse([
            'resource' => AiConnector::mcpUrl(),
            'authorization_servers' => [AiConnector::issuer()],
            'scopes_supported' => AccessLevel::values(),
            'bearer_methods_supported' => ['header'],
            'resource_name' => config()->string('app.name', 'Application'),
        ]);
    }
}
