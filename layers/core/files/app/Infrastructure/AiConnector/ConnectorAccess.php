<?php

declare(strict_types=1);

namespace App\Infrastructure\AiConnector;

use App\Application\Contract\AiConnector\ConnectorPrincipalPolicy;
use App\Application\Contract\AiConnector\ConnectorSwitch;
use App\Domain\AiConnector\ConnectorEffect;
use App\Domain\AiConnector\ConnectorLevel;
use App\Domain\AiConnector\ConnectorPrincipal;
use App\Domain\AiConnector\Denial;
use App\Infrastructure\Models\ConnectorUserBlock;
use ESoul\LaravelAiConnector\Auth\ConnectorAccessToken;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Who may use the connector, asked on every tool call and not only when the connection was approved (ADR-0004, Decision 4): the
 * switch is on, the principal is not blocked (by auth provider and id), still has the ability (`ai-connector.ability`, defined from
 * the ConnectorPrincipalPolicy: administrators of `users` by default), and the connection's level covers the tool's effect. Removing
 * a principal's rights therefore cuts their assistants off at once. A principal is any authenticatable, not only `User`.
 */
final readonly class ConnectorAccess
{
    public function __construct(private ConnectorSwitch $switch, private Gate $gate, private ConnectorPrincipalPolicy $principals) {}

    /** Whether this person may approve a new connection or keep using one: everything except the level of a connection. */
    public function mayConnect(Authenticatable $user): bool
    {
        return $this->denial($user) === null;
    }

    /** Why a call of a tool with this effect, on this connection, must be refused; null when it may run. */
    public function denialFor(Authenticatable $user, ConnectorAccessToken $token, ConnectorEffect $effect): ?Denial
    {
        $denial = $this->denial($user);

        if ($denial !== null) {
            return $denial;
        }

        $granted = $token->level();
        $level = $granted === null ? null : ConnectorLevel::tryFrom($granted->value);

        return $level?->allows($effect) === true ? null : Denial::ReadOnly;
    }

    /**
     * Whether this actor is a principal of the configured provider: the policy's principal with the actor's id is of the actor's kind.
     * The id alone does not say (the pages hand over the user of the default guard, which can be a customer while the connector's
     * principals are staff), so where the actor's id is compared with a connection's owner a match across providers must not count.
     */
    public function isOfProvider(Authenticatable $actor): bool
    {
        $id = ConnectorPrincipal::id($actor);
        $found = $id === null ? null : $this->principals->find($id);

        return $found !== null && $found::class === $actor::class;
    }

    /**
     * The blocked principals of the configured provider, by id, in the order of their names: the people the connections page lists apart,
     * because a block outlives the connections it cut off.
     *
     * @return array<int, string>
     */
    public function blockedPrincipals(): array
    {
        $names = $this->principals->displayNames(ConnectorUserBlock::blockedOf(ConnectorPrincipal::provider()));
        asort($names);

        return $names;
    }

    /**
     * The principals of the configured provider that are not blocked, by id, in the order of their names: who an administrator may block.
     *
     * @return array<int, string>
     */
    public function blockablePrincipals(): array
    {
        return $this->principals->displayNamesExcept(ConnectorUserBlock::blockedOf(ConnectorPrincipal::provider()));
    }

    private function denial(Authenticatable $user): ?Denial
    {
        if ( ! $this->switch->isOn()) {
            return Denial::ConnectorOff;
        }

        $id = ConnectorPrincipal::id($user);

        if ($id === null) {
            return Denial::NotPermitted;
        }

        if (ConnectorUserBlock::blocks(ConnectorPrincipal::provider(), $id)) {
            return Denial::UserBlocked;
        }

        return $this->gate->forUser($user)->allows(config()->string('ai-connector.ability')) ? null : Denial::NotPermitted;
    }
}
