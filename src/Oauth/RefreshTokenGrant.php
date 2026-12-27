<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Oauth;

use ESoul\LaravelAiConnector\AiConnector;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;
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
 */
final class RefreshTokenGrant extends LeagueRefreshTokenGrant
{
    /** @return array<string, mixed> */
    protected function validateOldRefreshToken(ServerRequestInterface $request, string $clientId): array {
        $refreshTokenData = parent::validateOldRefreshToken($request, $clientId);
        $user = $this->user($refreshTokenData['user_id'] ?? null);

        if ($user === null || ! AiConnector::mayConnect($user)) {
            throw OAuthServerException::invalidRefreshToken('The user may not connect an assistant any more');
        }

        return $refreshTokenData;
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
