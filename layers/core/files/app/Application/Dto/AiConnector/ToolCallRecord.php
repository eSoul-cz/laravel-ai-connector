<?php

declare(strict_types=1);

namespace App\Application\Dto\AiConnector;

use App\Domain\AiConnector\ConnectorEffect;
use App\Domain\AiConnector\ToolCallStatus;
use DateTimeImmutable;

/**
 * What the audit log keeps of one tool call: who, through which connection, which tool, with what effect and result, which
 * records it touched, and the size and hash of the arguments. The arguments themselves are never part of it.
 */
final readonly class ToolCallRecord
{
    /**
     * @param  array<string, list<int|string>>  $affected  ids of the records the call touched, by kind (`page` => [3, 4])
     */
    public function __construct(
        public ?int $userId,
        public ?string $clientId,
        public ?string $tokenId,
        public string $tool,
        public ConnectorEffect $effect,
        public ToolCallStatus $status,
        public ?string $detail,
        public array $affected,
        public int $argumentBytes,
        public string $argumentHash,
        public ?string $ip,
        public int $durationMs,
        public DateTimeImmutable $calledAt,
    ) {}
}
