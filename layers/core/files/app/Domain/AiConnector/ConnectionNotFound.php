<?php

declare(strict_types=1);

namespace App\Domain\AiConnector;

use RuntimeException;

/** The connection does not exist, or the person asking may not know that it does (somebody else's connection). */
final class ConnectionNotFound extends RuntimeException
{
    public function __construct(public readonly string $clientId, public readonly int $userId)
    {
        parent::__construct("No connection of user {$userId} with client {$clientId}.");
    }
}
