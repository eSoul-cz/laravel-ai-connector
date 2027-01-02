<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Oauth;

use DateInterval;
use ESoul\LaravelAiConnector\AiConnector;
use Exception;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\RefreshTokenGrant as LeagueRefreshTokenGrant;
use LogicException;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The refresh token grant with the check of the consent screen: a connection is renewed only while its user still exists in the
 * provider of the guard and may still connect (AiConnector::authorizeUsing(): the application's switch, block, role or domain). A
 * user who was deleted, blocked or is no longer eligible gets no new tokens; the refresh token is left as it is, so the same rule
 * decides again on the next attempt. A failure of the user provider (the database is down) is not a refusal: it ends as a server
 * error, which the assistant retries, and not as `invalid_grant`, which would end the connection for good.
 *
 * A token that was already exchanged is told apart from the other refusals (RefreshTokenReused), and a renewal carries on the
 * connection of the token it replaces, until the longest lifetime of a connection.
 */
final class RefreshTokenGrant extends LeagueRefreshTokenGrant
{
    /** The repository of the connection that is being renewed; every renewal sets its own. */
    private RefreshTokenRepository $connection;

    public function __construct(private readonly RefreshTokenRepository $tokens) {
        parent::__construct($tokens);

        $this->connection = $tokens;
    }

    /** Whether the request presents a refresh token of this server that is neither exchanged nor revoked at this moment. */
    public function presentsLiveToken(ServerRequestInterface $request): bool {
        $tokenId = $this->claims($request)['refresh_token_id'] ?? null;

        return is_string($tokenId) && ! $this->tokens->isSpent($tokenId);
    }

    /** @return array<string, mixed> */
    protected function validateOldRefreshToken(ServerRequestInterface $request, string $clientId): array {
        $this->assertNotReused($this->claims($request), $clientId);

        $refreshTokenData = parent::validateOldRefreshToken($request, $clientId);
        $user = $this->user($refreshTokenData['user_id'] ?? null);

        if ($user === null || ! AiConnector::mayConnect($user)) {
            throw OAuthServerException::invalidRefreshToken('The user may not connect an assistant any more');
        }

        $tokenId = $refreshTokenData['refresh_token_id'] ?? null;
        $this->connection = $this->tokens->continuing(is_string($tokenId) ? $tokenId : '');
        $this->setRefreshTokenRepository($this->connection);

        return $refreshTokenData;
    }

    /** @param  ScopeEntityInterface[]  $scopes */
    protected function issueAccessToken(DateInterval $accessTokenTTL, ClientEntityInterface $client, ?string $userIdentifier, array $scopes = []): AccessTokenEntityInterface {
        return parent::issueAccessToken($this->connection->withinConnection($accessTokenTTL), $client, $userIdentifier, $scopes);
    }

    /**
     * Only a token that this client could still use counts: one of another client or an expired one is refused by league below.
     *
     * @param  array<mixed>  $claims
     *
     * @throws RefreshTokenReused
     */
    private function assertNotReused(array $claims, string $clientId): void {
        $tokenId = $claims['refresh_token_id'] ?? null;
        $userId = $claims['user_id'] ?? null;

        if ( ! is_string($tokenId) || ! is_scalar($userId) || ($claims['client_id'] ?? null) !== $clientId || ($claims['expire_time'] ?? 0) < time()) {
            return;
        }

        if ($this->tokens->isSpent($tokenId)) {
            throw RefreshTokenReused::by((string) $userId, $clientId);
        }
    }

    /** @return array<mixed> what the server wrote into the refresh token of the request; empty when it is not a token of this server */
    private function claims(ServerRequestInterface $request): array {
        try {
            $token = $this->getRequestParameter('refresh_token', $request);
            $claims = $token === null ? null : json_decode($this->decrypt($token), true);
        } catch (Exception) {
            return [];
        }

        return is_array($claims) ? $claims : [];
    }

    private function user(mixed $id): ?Authenticatable {
        if ( ! is_scalar($id) || (string) $id === '') {
            return null;
        }

        $provider = AiConnector::userProvider();
        $users = Auth::createUserProvider($provider)
            ?? throw new LogicException("The user provider [{$provider}] of the AI connector is not defined in config/auth.php.");

        return $users->retrieveById((string) $id);
    }
}
