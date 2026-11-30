<?php

declare(strict_types=1);

namespace App\Application\Contract\AiConnector;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Who an assistant can act as, and who administers the connections: the one place the AI connector knows what a principal is.
 *
 * A principal is any authenticatable the `ai-connector` guard resolves (the customer `User` by default, the staff of a shop in a
 * variant whose admins are not in `users`). The connector keys everything it stores about one (blocks, audit rows, the connections
 * list) by the auth provider the guard uses (`AiConnector::userProvider()`) and the id, never by the id alone, so two kinds of
 * principal with the same id never meet.
 *
 * The default is `App\Infrastructure\AiConnector\UserPrincipalPolicy` (administrators of `users`). A layer that needs another
 * rule brings its own class and names it in `AI_CONNECTOR_PRINCIPAL_POLICY` (config `ai-connector.principal_policy`, appended
 * to `.env.example` by the layer). Every method must answer for a principal of another kind (the wrong model) with "no".
 */
interface ConnectorPrincipalPolicy
{
    /**
     * Whether this principal may approve a connection and keep using the ones it has. Asked at the consent step and on every tool
     * call (the gate `ai-connector.use` is defined from it), so removing a right cuts the assistants off at once.
     */
    public function mayConnect(Authenticatable $principal): bool;

    /** Whether this principal sees everybody's connections, ends any of them, blocks principals and switches the connector. */
    public function isAdministrator(Authenticatable $principal): bool;

    /** The name shown on the connections page and returned by `whoami`. */
    public function displayName(Authenticatable $principal): string;

    /** The principal of the configured provider with this id; null when there is none. */
    public function find(int $id): ?Authenticatable;

    /** The principal of the configured provider with this email address (the console commands name people by it); null when there is none. */
    public function findByEmail(string $email): ?Authenticatable;

    /**
     * The display names of these principals of the configured provider, for the connections list and the list of the blocked.
     *
     * @param  list<int>  $ids
     * @return array<int, string> by id; an id with no principal is left out
     */
    public function displayNames(array $ids): array;

    /**
     * The display names of every principal of the configured provider that is not among these ids, in the order of their names: the
     * principals an administrator may still block, whether or not they ever connected an assistant.
     *
     * @param  list<int>  $ids
     * @return array<int, string> by id
     */
    public function displayNamesExcept(array $ids): array;
}
