<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Query\AiConnector;

use App\Application\Dto\AiConnector\AssistantConnection;
use Esoul\Cqrs\Contracts\QueryInterface;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The live connections of the configured auth provider: the acting principal's own, or (an administrator, with `everybody`) everybody's. A connection is live while its access
 * token is valid or its refresh token can still mint a new one.
 *
 * @implements QueryInterface<list<AssistantConnection>>
 */
final readonly class ListAssistantConnectionsQuery implements QueryInterface
{
    public function __construct(
        public Authenticatable $actingUser,
        public bool $everybody = false,
    ) {}
}
