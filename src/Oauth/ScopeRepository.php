<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Oauth;

use ESoul\LaravelAiConnector\AccessLevel;
use Laravel\Passport\Bridge\Scope;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;

/**
 * The scopes of the connector: `read`, `propose` and `offline_access`. The last one is only advertised so that assistants ask for
 * a refresh token; it is dropped here and never stored. `propose` always comes with `read`. Passport's own scope registry is not
 * used, so the application's other scopes are neither exposed here nor changed.
 */
final class ScopeRepository implements ScopeRepositoryInterface
{
    public function getScopeEntityByIdentifier(string $identifier): ?ScopeEntityInterface {
        $level = AccessLevel::tryFrom($identifier);

        if ($level instanceof AccessLevel) {
            return new Scope($level->value);
        }

        return $identifier === AccessLevel::OFFLINE_ACCESS ? new Scope(AccessLevel::OFFLINE_ACCESS) : null;
    }

    /**
     * @param  ScopeEntityInterface[]  $scopes
     * @return ScopeEntityInterface[]
     */
    public function finalizeScopes(array $scopes, string $grantType, ClientEntityInterface $clientEntity, ?string $userIdentifier = null, ?string $authCodeId = null): array {
        $identifiers = array_map(static fn (ScopeEntityInterface $scope): string => $scope->getIdentifier(), $scopes);
        $level = AccessLevel::fromScopes($identifiers) ?? AccessLevel::Read;

        return array_map(static fn (string $scope): ScopeEntityInterface => new Scope($scope), $level->scopes());
    }
}
