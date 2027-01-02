<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Http\Controllers;

use ESoul\LaravelAiConnector\AiConnector;
use ESoul\LaravelAiConnector\Oauth\RefreshTokenRepository;
use ESoul\LaravelAiConnector\Oauth\RefreshTokenReused;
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
 *
 * A refresh token that was already exchanged ends the connection: every active token of its user and client is revoked, after the
 * transaction of the refused request was rolled back. Of two requests that hold the same token at the same time one is refused and
 * the connection stays: the token was still live when the refused one arrived.
 */
final readonly class TokenController
{
    use RendersOAuthResponses;

    public function __construct(private Server $server, private ClientMetadataResolver $metadata, private RefreshTokenRepository $refreshTokens) {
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

        $liveOnArrival = $this->server->refresh->presentsLiveToken($psrRequest);

        try {
            $clientIds = $this->clientIds($psrRequest);
            $respond = fn (): ResponseInterface => $this->server->server->respondToAccessTokenRequest($psrRequest, $psrResponse);
            // Tokens are issued under the lock of the client, which the revocation of its connections takes as well.
            $response = $clientIds === [] ? $respond() : AiConnector::withClientLock($clientIds, $respond);
        } catch (RefreshTokenReused $reused) {
            if ( ! $liveOnArrival) {
                $this->refreshTokens->endConnection($reused->userId, $reused->clientId);
            }

            $response = $reused->generateHttpResponse($psrResponse);
        } catch (OAuthServerException $exception) {
            $response = $exception->generateHttpResponse($psrResponse);
        }

        return $this->toResponse($response->withHeader('Cache-Control', 'no-store')->withHeader('Pragma', 'no-cache'));
    }

    /**
     * The row of the client the request names, to lock: the client the grant will authenticate, found the way league finds it
     * (`client_id` of the parsed body, else the user of an `Authorization: Basic` header; both trimmed), so a request cannot
     * name one client to the lock and another to the grant. A metadata client is resolved first, outside the transaction,
     * because the resolver may fetch its document; the grant then finds it cached. An unknown client has no tokens: league
     * refuses it without writing anything, so there is nothing to lock.
     *
     * @return list<string>
     */
    private function clientIds(ServerRequestInterface $request): array {
        $identifier = $this->clientIdentifier($request);

        if ($identifier === '') {
            return [];
        }

        if ($this->metadata->isMetadataClientId($identifier)) {
            $client = $this->metadata->resolve($identifier);

            return $client === null ? [] : [$client->id];
        }

        return [$identifier];
    }

    private function clientIdentifier(ServerRequestInterface $request): string {
        $body = $request->getParsedBody();
        $value = is_array($body) ? ($body['client_id'] ?? '') : '';
        $identifier = is_scalar($value) ? trim((string) $value) : '';

        if ($identifier !== '') {
            return $identifier;
        }

        $header = $request->getHeaderLine('Authorization');

        if (stripos($header, 'Basic ') !== 0) {
            return '';
        }

        $decoded = base64_decode(substr($header, 6), true);

        if ($decoded === false || ! str_contains($decoded, ':')) {
            return '';
        }

        return trim(explode(':', $decoded, 2)[0]);
    }
}
