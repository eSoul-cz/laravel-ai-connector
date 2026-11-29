<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Oauth;

use Laravel\Passport\Bridge\RefreshTokenRepository as PassportRefreshTokenRepository;
use Laravel\Passport\Passport;

/**
 * Refresh tokens are rotated by the grant (the old one is revoked on use). On top of that a refresh token dies with its access
 * token: revoking a connection's access token ends the grant even if the refresh token row was not revoked with it.
 */
final class RefreshTokenRepository extends PassportRefreshTokenRepository
{
    public function isRefreshTokenRevoked(string $tokenId): bool {
        if (parent::isRefreshTokenRevoked($tokenId)) {
            return true;
        }

        $accessTokenId = Passport::refreshToken()->newQuery()->whereKey($tokenId)->value('access_token_id');

        if ( ! is_string($accessTokenId)) {
            return true;
        }

        return Passport::token()->newQuery()->toBase()->where('id', $accessTokenId)->where('revoked', false)->doesntExist();
    }
}
