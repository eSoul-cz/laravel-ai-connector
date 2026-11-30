<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Oauth;

use ESoul\LaravelAiConnector\AiConnector;
use Laravel\Passport\Bridge\RefreshTokenRepository as PassportRefreshTokenRepository;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Exception\OAuthServerException;

/**
 * Refresh tokens are rotated by the grant (the old one is revoked on use). On top of that a refresh token dies with its access
 * token: revoking a connection's access token ends the grant even if the refresh token row was not revoked with it.
 *
 * The rotation is atomic. league checks a refresh token and revokes it in two steps, so two requests with the same token can both
 * pass the check; the revocation is therefore a conditional write that succeeds for one of them only. The other one fails as an
 * invalid refresh token, before it is given a new access token. One refresh token has at most one successor.
 */
final class RefreshTokenRepository extends PassportRefreshTokenRepository
{
    /** @throws OAuthServerException when the token was revoked, or consumed by a concurrent request, since it was checked */
    public function revokeRefreshToken(string $tokenId): void {
        $consumed = Passport::refreshToken()->newQuery()->whereKey($tokenId)->where('revoked', false)->update(['revoked' => true]);

        if ($consumed !== 1) {
            throw OAuthServerException::invalidRefreshToken('Token has been revoked');
        }
    }

    public function isRefreshTokenRevoked(string $tokenId): bool {
        if (parent::isRefreshTokenRevoked($tokenId)) {
            return true;
        }

        $accessTokenId = Passport::refreshToken()->newQuery()->whereKey($tokenId)->value('access_token_id');

        if ( ! is_string($accessTokenId)) {
            return true;
        }

        $accessToken = Passport::token()->newQuery()->toBase()->where('id', $accessTokenId)->where('revoked', false)->first(['id', 'user_provider']);

        if ($accessToken === null) {
            return true;
        }

        // The new access token would be issued for the guard's provider as it is now: a grant of another provider ends here.
        $issuedFor = $accessToken->user_provider ?? null;

        return is_string($issuedFor) && $issuedFor !== '' && $issuedFor !== AiConnector::userProvider();
    }
}
