<?php

declare(strict_types=1);

namespace App\Infrastructure\AiConnector;

use App\Application\Contract\AiConnector\ConnectorSwitch;
use App\Domain\AiConnector\ConnectorEffect;
use App\Domain\AiConnector\ConnectorLevel;
use App\Domain\AiConnector\Denial;
use App\Infrastructure\Models\ConnectorUserBlock;
use App\Infrastructure\Models\User;
use ESoul\LaravelAiConnector\Auth\ConnectorAccessToken;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Who may use the connector, asked on every tool call and not only when the connection was approved (ADR-0004, Decision 4): the
 * switch is on, the account is not blocked, the user still has the ability (`ai-connector.ability`, by default admins), and the
 * connection's level covers the tool's effect. Removing a user's admin rights therefore cuts their assistants off at once.
 */
final readonly class ConnectorAccess
{
    public function __construct(private ConnectorSwitch $switch, private Gate $gate) {}

    /** Whether this person may approve a new connection or keep using one: everything except the level of a connection. */
    public function mayConnect(Authenticatable $user): bool
    {
        return $user instanceof User && $this->denial($user) === null;
    }

    /** Why a call of a tool with this effect, on this connection, must be refused; null when it may run. */
    public function denialFor(User $user, ConnectorAccessToken $token, ConnectorEffect $effect): ?Denial
    {
        $denial = $this->denial($user);

        if ($denial !== null) {
            return $denial;
        }

        $granted = $token->level();
        $level = $granted === null ? null : ConnectorLevel::tryFrom($granted->value);

        return $level?->allows($effect) === true ? null : Denial::ReadOnly;
    }

    private function denial(User $user): ?Denial
    {
        if ( ! $this->switch->isOn()) {
            return Denial::ConnectorOff;
        }

        if (ConnectorUserBlock::query()->whereKey($user->id)->exists()) {
            return Denial::UserBlocked;
        }

        return $this->gate->forUser($user)->allows(config()->string('ai-connector.ability')) ? null : Denial::NotPermitted;
    }
}
