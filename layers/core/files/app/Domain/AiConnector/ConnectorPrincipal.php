<?php

declare(strict_types=1);

namespace App\Domain\AiConnector;

use ESoul\LaravelAiConnector\AiConnector;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;

/**
 * What names a principal of the connector: the auth provider of the `ai-connector` guard and the numeric id (the same pair the
 * package binds a token to). Blocks, audit rows and the connections list are keyed by it.
 */
final class ConnectorPrincipal
{
    /** The auth provider the principals of this application's connector come from (`AI_CONNECTOR_USER_PROVIDER`; the provider of the web guard by default). */
    public static function provider(): string
    {
        return AiConnector::userProvider();
    }

    /** The id of a principal; null when it has none the connector can use (it only keys by an integer id). */
    public static function id(Authenticatable $principal): ?int
    {
        $identifier = $principal->getAuthIdentifier();

        // A string that is no integer of this platform (past PHP_INT_MAX, leading zeros) is no id: the token keeps the string as it is,
        // and a cast would key the blocks and the audit by another number.
        $id = is_int($identifier) || is_string($identifier) ? filter_var($identifier, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) : false;

        return is_int($id) ? $id : null;
    }

    /**
     * Whether this actor is a principal of the configured provider (the id alone does not say: the pages hand over the user of the default
     * guard, which can be a customer while the connector's principals are staff). Where the actor's id is compared with a connection's
     * owner, a match of ids across providers must not count.
     */
    public static function isOfProvider(Authenticatable $principal): bool
    {
        $id = self::id($principal);

        if ($id === null) {
            return false;
        }

        $found = Auth::createUserProvider(self::provider())?->retrieveById($id);

        return $found !== null && $found::class === $principal::class;
    }
}
