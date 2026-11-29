<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Auth;

use ESoul\LaravelAiConnector\AccessLevel;
use Laravel\Passport\Contracts\ScopeAuthorizable;

/**
 * The access token of a request that came in through the `ai-connector` guard: which connection it is, which scopes it
 * carries and the level they add up to. It is attached to the user (`$user->currentAccessToken()`, or
 * AiConnector::accessToken($user)), so a tool can ask what the connection may do without reading a table.
 */
final readonly class ConnectorAccessToken implements ScopeAuthorizable
{
    /** @param  list<string>  $scopes */
    public function __construct(
        public string $id,
        public string $clientId,
        public array $scopes,
        public string $resource,
    ) {
    }

    public function can(string $scope): bool {
        return in_array($scope, $this->scopes, true);
    }

    public function cant(string $scope): bool {
        return ! $this->can($scope);
    }

    /** The highest level the scopes grant; the guard only lets a token through that grants one. */
    public function level(): ?AccessLevel {
        return AccessLevel::fromScopes($this->scopes);
    }

    public function canPropose(): bool {
        return $this->level() === AccessLevel::Propose;
    }
}
