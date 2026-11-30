<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\AiConnector;

use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Revokes one OAuth client for every user: the client is refused from now on and all its tokens end. For an assistant that
 * misbehaves or whose registration should not exist. Only an admin, or the console (no acting user).
 *
 * @implements CommandInterface<int>
 */
final readonly class RevokeConnectorClientCommand implements CommandInterface
{
    public function __construct(
        public ?Authenticatable $actingUser,
        public string $clientId,
    ) {}
}
