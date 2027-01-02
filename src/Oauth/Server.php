<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Oauth;

use DateInterval;
use Illuminate\Contracts\Encryption\Encrypter;
use Laravel\Passport\Bridge\AuthCodeRepository;
use Laravel\Passport\Passport;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\CryptKey;
use League\OAuth2\Server\Grant\AuthCodeGrant;

/**
 * The authorization server of the connector: the authorization code grant with PKCE and the refresh token grant, nothing else
 * (no implicit, password, client credentials or device grant). It is a server of its own, built on Passport's keys and
 * tables, so its lifetimes (1 hour access, refresh 30 days from the last use, a connection 90 days by default) do not touch Passport's global ones.
 */
final readonly class Server
{
    public AuthorizationServer $server;

    public RefreshTokenGrant $refresh;

    public function __construct(
        ClientRepository $clients,
        AccessTokenRepository $accessTokens,
        RefreshTokenRepository $refreshTokens,
        AuthCodeRepository $authCodes,
        ScopeRepository $scopes,
        Encrypter $encrypter,
        int $accessTtlMinutes,
        int $refreshTtlDays,
        int $authCodeTtlMinutes,
    ) {
        $server = new AuthorizationServer(
            $clients,
            $accessTokens,
            $scopes,
            $this->privateKey(),
            Passport::tokenEncryptionKey($encrypter),
        );
        // With no scope in the request the connection may ask for everything the screen then lets the person narrow down.
        $server->setDefaultScope('read propose');
        $server->revokeRefreshTokens(true);

        $refreshTtl = new DateInterval('P' . $refreshTtlDays . 'D');
        $accessTtl = new DateInterval('PT' . $accessTtlMinutes . 'M');

        $authCode = new AuthCodeGrant($authCodes, $refreshTokens, new DateInterval('PT' . $authCodeTtlMinutes . 'M'));
        $authCode->setRefreshTokenTTL($refreshTtl);
        $server->enableGrantType($authCode, $accessTtl);

        // The package's grant: it checks that the user may still connect before it renews anything.
        $this->refresh = new RefreshTokenGrant($refreshTokens);
        $this->refresh->setRefreshTokenTTL($refreshTtl);
        $server->enableGrantType($this->refresh, $accessTtl);

        $this->server = $server;
    }

    private function privateKey(): CryptKey {
        $configured = config('passport.private_key');
        $key = is_string($configured) ? str_replace('\n', "\n", $configured) : '';

        if ($key === '') {
            $key = 'file://' . Passport::keyPath('oauth-private.key');
        }

        return new CryptKey($key, null, Passport::$validateKeyPermissions);
    }
}
