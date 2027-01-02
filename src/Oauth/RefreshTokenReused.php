<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Oauth;

use League\OAuth2\Server\Exception\OAuthServerException;

/**
 * A refresh token that was already exchanged was used again. The client gets the same `invalid_grant` as for any other refresh
 * token that is not valid; the token endpoint ends the connection of this user and client.
 */
final class RefreshTokenReused extends OAuthServerException
{
    public string $userId = '';

    public string $clientId = '';

    public static function by(string $userId, string $clientId): self {
        $exception = self::invalidRefreshToken('Token has been revoked');
        $exception->userId = $userId;
        $exception->clientId = $clientId;

        return $exception;
    }
}
