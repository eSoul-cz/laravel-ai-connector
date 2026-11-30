<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\AiConnector;

use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Disables the connector for one user, or enables it again: every call of their connections is refused and they cannot approve a
 * new one, while their tokens stay (unblocking brings the connections back). Only an admin, or the console (no acting user).
 *
 * @implements CommandInterface<null>
 */
final readonly class BlockConnectorUserCommand implements CommandInterface
{
    public function __construct(
        public ?Authenticatable $actingUser,
        public int $userId,
        public bool $blocked,
    ) {}
}
