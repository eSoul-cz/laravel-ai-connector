<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Oauth;

use ESoul\LaravelAiConnector\AiConnector;
use ESoul\LaravelAiConnector\Registration\ClientStore;
use Illuminate\Contracts\Events\Dispatcher;
use Laravel\Passport\Bridge\AccessTokenRepository as PassportAccessTokenRepository;
use Laravel\Passport\Events\AccessTokenCreated;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;

/**
 * Stores the access tokens of the package's grant in Passport's table, with the resource they are bound to and the auth provider of their user: this repository
 * serves only the MCP endpoint, so every token it stores is bound to the MCP URL. Passport's own repository (which the resource
 * server uses to check revocation on every request) is left as it is.
 */
final class AccessTokenRepository extends PassportAccessTokenRepository
{
    public function __construct(Dispatcher $events, private readonly ClientStore $clients) {
        parent::__construct($events);
    }

    public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void {
        $id = $accessTokenEntity->getIdentifier();
        $userId = $accessTokenEntity->getUserIdentifier();
        $clientId = $accessTokenEntity->getClient()->getIdentifier();

        Passport::token()->forceFill([
            'id' => $id,
            'user_id' => $userId,
            'client_id' => $clientId,
            'scopes' => $accessTokenEntity->getScopes(),
            'revoked' => false,
            'expires_at' => $accessTokenEntity->getExpiryDateTime(),
            'resource' => AiConnector::mcpUrl(),
            'user_provider' => AiConnector::userProvider(),
        ])->save();

        $this->clients->touch($clientId);
        $this->events->dispatch(new AccessTokenCreated($id, $userId, $clientId));
    }
}
