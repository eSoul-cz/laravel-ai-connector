<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\AiConnector;

use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Ends every connection of every user at once (`ai-connector:revoke-all`, the admin's emergency button). Clients stay known, so
 * people can connect again. Only an admin, or the console (no acting user).
 *
 * @implements CommandInterface<int>
 */
final readonly class RevokeAllConnectionsCommand implements CommandInterface
{
    public function __construct(public ?Authenticatable $actingUser) {}
}
