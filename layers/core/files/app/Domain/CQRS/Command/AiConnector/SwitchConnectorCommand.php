<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\AiConnector;

use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Turns the connector off or on at runtime, without a deploy (the admin's toggle on the connections page and the commands
 * `ai-connector:disable` and `ai-connector:enable`). Only an admin, or the console (no acting user).
 *
 * @implements CommandInterface<null>
 */
final readonly class SwitchConnectorCommand implements CommandInterface
{
    public function __construct(
        public ?Authenticatable $actingUser,
        public bool $on,
    ) {}
}
