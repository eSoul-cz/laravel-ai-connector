<?php

declare(strict_types=1);

namespace App\Domain\AiConnector;

enum ToolCallStatus: string
{
    case Succeeded = 'succeeded';
    /** Refused before or while running: no connection, switch off, user blocked, no ability, level too low, a policy said no. */
    case Denied = 'denied';
    /** Ran and did not do its job: invalid input or an error. */
    case Failed = 'failed';
}
