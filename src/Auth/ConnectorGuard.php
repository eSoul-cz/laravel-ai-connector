<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Auth;

use ESoul\LaravelAiConnector\AiConnector;
use ESoul\LaravelAiConnector\Registration\ClientStore;
use Illuminate\Auth\GuardHelpers;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Http\Request;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\ResourceServer;
use LogicException;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Throwable;

/**
 * The `ai-connector` guard: a bearer token of the package's own grant, bound to the MCP resource, from a client of this
 * package, with at least the `read` scope, which is neither revoked nor expired right now.
 *
 * The signature, expiry and revocation of the token are checked by league's resource server on every request, which reads the
 * revocation flag from the database. A token of the application's own Passport API fails the resource check (it was never
 * bound to the MCP URL) and the client check (its client is not a client of this package); the opposite direction is closed
 * by the client's `provider` column, which Passport's own guard compares with its provider.
 */
final class ConnectorGuard implements Guard
{
    use GuardHelpers;

    private bool $resolved = false;

    private bool $rejected = false;

    public function __construct(
        private readonly ResourceServer $server,
        UserProvider $provider,
        private readonly ClientStore $clients,
        private Request $request,
        private readonly ?string $providerName = null,
    ) {
        $this->provider = $provider;
    }

    public function user(): ?Authenticatable {
        if ($this->resolved || $this->user instanceof Authenticatable) {
            return $this->user;
        }

        $this->resolved = true;

        $bearer = $this->request->bearerToken();

        if ($bearer === null || $bearer === '') {
            return null;
        }

        $this->user = $this->authenticate($bearer);
        $this->rejected = ! $this->user instanceof Authenticatable;

        return $this->user;
    }

    /** @param  array<mixed>  $credentials */
    public function validate(array $credentials = []): bool {
        return false;
    }

    /** True when the request carried a bearer token that did not authenticate (the 401 then says `invalid_token`). */
    public function rejectedToken(): bool {
        $this->user();

        return $this->rejected;
    }

    public function setRequest(Request $request): self {
        $this->request = $request;
        $this->user = null;
        $this->resolved = false;
        $this->rejected = false;

        return $this;
    }

    private function authenticate(string $bearer): ?Authenticatable {
        try {
            $psr = $this->server->validateAuthenticatedRequest(new PsrHttpFactory()->createRequest($this->request));
        } catch (OAuthServerException) {
            return null;
        }

        $tokenId = $psr->getAttribute('oauth_access_token_id');
        $userId = $psr->getAttribute('oauth_user_id');

        if ( ! is_string($tokenId) || ! is_scalar($userId) || (string) $userId === '') {
            return null;
        }

        $token = Passport::token()->newQuery()->find($tokenId);

        if ($token === null || $token->getAttribute('revoked') === true || $token->getAttribute('resource') !== AiConnector::mcpUrl()) {
            return null;
        }

        $clientId = $token->getAttribute('client_id');

        if ( ! is_string($clientId) || $this->clients->find($clientId) === null) {
            return null;
        }

        // A token holds only an id: it belongs to the provider it was issued for, and never finds a user of another one. A token from
        // before the column existed (null) is taken as it was: it was always looked up in the guard's provider.
        $issuedFor = $token->getAttribute('user_provider');

        if ($this->providerName !== null && is_string($issuedFor) && $issuedFor !== '' && $issuedFor !== $this->providerName) {
            return null;
        }

        $scopes = $token->getAttribute('scopes');
        $scopes = is_array($scopes) ? array_values(array_filter($scopes, is_string(...))) : [];
        $access = new ConnectorAccessToken($tokenId, $clientId, $scopes, AiConnector::mcpUrl());

        if ($access->level() === null) {
            return null;
        }

        try {
            $user = $this->provider->retrieveById((string) $userId);
        } catch (Throwable) {
            return null;
        }

        if ($user === null) {
            return null;
        }

        if ( ! $user instanceof OAuthenticatable) {
            throw new LogicException('The user model must use Laravel\Passport\HasApiTokens and implement Laravel\Passport\Contracts\OAuthenticatable to be an AI connector user.');
        }

        return $user->withAccessToken($access);
    }
}
