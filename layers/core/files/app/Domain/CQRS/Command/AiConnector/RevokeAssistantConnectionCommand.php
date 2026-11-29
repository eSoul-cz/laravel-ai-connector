<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\AiConnector;

use App\Infrastructure\Models\User;
use Esoul\Cqrs\Contracts\CommandInterface;

/**
 * Ends one connection (one user, one assistant): its access and refresh tokens and its pending authorization codes. A person may end
 * their own; an admin may end anybody's. Somebody else's connection is reported as missing to a person who may not touch it.
 *
 * @implements CommandInterface<int>
 */
final readonly class RevokeAssistantConnectionCommand implements CommandInterface
{
    public function __construct(
        public User $actingUser,
        public int $userId,
        public string $clientId,
    ) {}
}
