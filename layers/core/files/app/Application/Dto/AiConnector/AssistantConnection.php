<?php

declare(strict_types=1);

namespace App\Application\Dto\AiConnector;

use App\Domain\AiConnector\ConnectorLevel;
use DateTimeImmutable;

/** One assistant (an OAuth client) that a user has connected: a row of the "Connected assistants" page. */
final readonly class AssistantConnection
{
    public function __construct(
        public string $clientId,
        public string $clientName,
        public ?string $clientUrl,
        public int $userId,
        public string $userName,
        public ConnectorLevel $level,
        public DateTimeImmutable $connectedAt,
        public ?DateTimeImmutable $lastUsedAt,
        public bool $userBlocked,
    ) {}

    /** Key of the row on the page: one connection is one user and one client. */
    public function key(): string
    {
        return $this->userId . ':' . $this->clientId;
    }
}
