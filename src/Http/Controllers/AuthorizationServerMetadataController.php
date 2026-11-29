<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Http\Controllers;

use ESoul\LaravelAiConnector\AccessLevel;
use ESoul\LaravelAiConnector\AiConnector;
use Illuminate\Http\JsonResponse;

/**
 * The authorization server metadata (RFC 8414) with what the MCP assistants look for: `client_id_metadata_document_supported`
 * (CIMD), `none` as the only token authentication method (public clients), S256 as the only PKCE method, the scopes `read`
 * and `propose` plus `offline_access` (so ChatGPT asks for a refresh token), and `iss` in the authorization response (RFC 9207).
 * The same document answers every well-known path, so a client that inserts the resource's path still finds it.
 */
final class AuthorizationServerMetadataController
{
    public function __invoke(?string $path = null): JsonResponse {
        $document = [
            'issuer' => AiConnector::issuer(),
            'authorization_endpoint' => route('ai-connector.authorize'),
            'token_endpoint' => route('ai-connector.token'),
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => [...AccessLevel::values(), AccessLevel::OFFLINE_ACCESS],
            'client_id_metadata_document_supported' => true,
            'authorization_response_iss_parameter_supported' => true,
        ];

        if (config()->boolean('ai-connector.registration.enabled', true)) {
            $document['registration_endpoint'] = route('ai-connector.register');
        }

        return new JsonResponse($document);
    }
}
