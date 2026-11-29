<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Http\Controllers;

use ESoul\LaravelAiConnector\AiConnector;
use ESoul\LaravelAiConnector\Oauth\Server;
use ESoul\LaravelAiConnector\Registration\ClientMetadataResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The token endpoint: the authorization code grant (PKCE S256 verified by league) and the refresh token grant, public clients
 * only. A `resource` that is not the MCP URL is refused (`invalid_target`, RFC 8707); the token that is issued is bound to the
 * MCP URL by the access token repository.
 */
final readonly class TokenController
{
    use RendersOAuthResponses;

    public function __construct(private Server $server, private ClientMetadataResolver $metadata) {
    }

    public function __invoke(ServerRequestInterface $psrRequest, ResponseInterface $psrResponse, Request $request): Response {
        $resource = $request->input('resource');

        if ($resource !== null && $resource !== AiConnector::mcpUrl()) {
            return new JsonResponse(
                ['error' => 'invalid_target', 'error_description' => 'The resource must be ' . AiConnector::mcpUrl() . '.'],
                400,
                ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache'],
            );
        }

        if ($resource === null && config()->boolean('ai-connector.require_resource')) {
            return new JsonResponse(
                ['error' => 'invalid_target', 'error_description' => 'The resource parameter is required.'],
                400,
                ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache'],
            );
        }

        try {
            $clientIds = $this->clientIds($request);
            $respond = fn (): ResponseInterface => $this->server->server->respondToAccessTokenRequest($psrRequest, $psrResponse);
            // Tokens are issued under the lock of the client, which the revocation of its connections takes as well.
            $response = $clientIds === [] ? $respond() : AiConnector::withClientLock($clientIds, $respond);
        } catch (OAuthServerException $exception) {
            $response = $exception->generateHttpResponse($psrResponse);
        }

        return $this->toResponse($response->withHeader('Cache-Control', 'no-store')->withHeader('Pragma', 'no-cache'));
    }

    /**
     * The row of the client the request names, to lock. A metadata client is resolved first, outside the transaction, because
     * the resolver may fetch its document; the grant then finds it cached. An unknown client has no tokens: league refuses it
     * without writing anything, so there is nothing to lock.
     *
     * @return list<string>
     */
    private function clientIds(Request $request): array {
        $identifier = $request->input('client_id');

        if ( ! is_string($identifier) || $identifier === '') {
            return [];
        }

        if ($this->metadata->isMetadataClientId($identifier)) {
            $client = $this->metadata->resolve($identifier);

            return $client === null ? [] : [$client->id];
        }

        return [$identifier];
    }
}
