<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Oauth;

use Carbon\CarbonImmutable;
use DateInterval;
use ESoul\LaravelAiConnector\AiConnector;
use Illuminate\Contracts\Events\Dispatcher;
use Laravel\Passport\Bridge\RefreshTokenRepository as PassportRefreshTokenRepository;
use Laravel\Passport\Events\RefreshTokenCreated;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;

/**
 * Refresh tokens are rotated by the grant (the old one is revoked on use). On top of that a refresh token dies with its access
 * token: revoking a connection's access token ends the grant even if the refresh token row was not revoked with it.
 *
 * The rotation is atomic. league checks a refresh token and revokes it in two steps, so two requests with the same token can both
 * pass the check; the revocation is therefore a conditional write that succeeds for one of them only. The other one fails as an
 * invalid refresh token, before it is given a new access token. One refresh token has at most one successor.
 *
 * A token also records when its connection was approved (`connected_at`) and never expires later than `$connectionTtlDays` after
 * it, however often it is renewed.
 */
final class RefreshTokenRepository extends PassportRefreshTokenRepository
{
    /** The start of the connection whose tokens are being renewed; null: a new connection starts with the next token. */
    private ?CarbonImmutable $connectedAt = null;

    public function __construct(Dispatcher $events, private readonly int $connectionTtlDays) {
        parent::__construct($events);
    }

    /**
     * This repository for the renewal of the given token: what it stores continues the connection of that token.
     *
     * @throws OAuthServerException when the connection has reached its longest lifetime
     */
    public function continuing(string $tokenId): self {
        $connectedAt = Passport::refreshToken()->newQuery()->toBase()->where('id', $tokenId)->value('connected_at');

        $continuing = clone $this;
        $continuing->connectedAt = is_string($connectedAt) ? CarbonImmutable::parse($connectedAt) : CarbonImmutable::now();

        if ($this->endOf($continuing->connectedAt)->isPast()) {
            throw OAuthServerException::invalidRefreshToken('The connection has reached its longest lifetime');
        }

        return $continuing;
    }

    /** The given lifetime of a token, cut to what remains of the connection. */
    public function withinConnection(DateInterval $ttl): DateInterval {
        $now = CarbonImmutable::now();
        $end = $this->endOf($this->connectedAt ?? $now);

        return $now->add($ttl) > $end ? $now->toDateTimeImmutable()->diff($end) : $ttl;
    }

    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void {
        $connectedAt = $this->connectedAt ?? CarbonImmutable::now();
        $end = $this->endOf($connectedAt);

        if ($refreshTokenEntity->getExpiryDateTime() > $end) {
            $refreshTokenEntity->setExpiryDateTime($end);
        }

        $id = $refreshTokenEntity->getIdentifier();
        $accessTokenId = $refreshTokenEntity->getAccessToken()->getIdentifier();

        Passport::refreshToken()->forceFill([
            'id' => $id,
            'access_token_id' => $accessTokenId,
            'revoked' => false,
            'expires_at' => $refreshTokenEntity->getExpiryDateTime(),
            'connected_at' => $connectedAt,
        ])->save();

        $this->events->dispatch(new RefreshTokenCreated($id, $accessTokenId));
    }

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

        // The new access token would be issued for the guard's provider as it is now: a grant of another provider, or of none (null),
        // ends here.
        return ($accessToken->user_provider ?? null) !== AiConnector::userProvider();
    }

    /**
     * Whether a token this server issued was exchanged or revoked. `passport:purge` deletes the rows of such tokens, so for a token
     * that has not expired a missing row means the same as a revoked one.
     */
    public function isSpent(string $tokenId): bool {
        return Passport::refreshToken()->newQuery()->toBase()->where('id', $tokenId)->where('revoked', false)->doesntExist();
    }

    /** Revokes every active token of the user and the client, in a transaction of its own under the lock tokens are issued under. */
    public function endConnection(string $userId, string $clientId): void {
        AiConnector::withClientLock([$clientId], static function () use ($userId, $clientId): void {
            $ids = Passport::token()->newQuery()->where('client_id', $clientId)->where('user_id', $userId)->where('revoked', false)->pluck('id')->all();

            Passport::refreshToken()->newQuery()->toBase()->whereIn('access_token_id', $ids)->update(['revoked' => true]);
            Passport::token()->newQuery()->whereKey($ids)->update(['revoked' => true]);
        });
    }

    private function endOf(CarbonImmutable $connectedAt): CarbonImmutable {
        return $connectedAt->addDays($this->connectionTtlDays);
    }
}
