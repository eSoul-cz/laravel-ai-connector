<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Query\AiConnector;

use App\Application\Dto\AiConnector\AssistantConnection;
use App\Infrastructure\Models\User;
use Esoul\Cqrs\Contracts\QueryInterface;

/**
 * The live connections: the acting user's own, or (an admin, with `everybody`) everybody's. A connection is live while its access
 * token is valid or its refresh token can still mint a new one.
 *
 * @implements QueryInterface<list<AssistantConnection>>
 */
final readonly class ListAssistantConnectionsQuery implements QueryInterface
{
    public function __construct(
        public User $actingUser,
        public bool $everybody = false,
    ) {}
}
