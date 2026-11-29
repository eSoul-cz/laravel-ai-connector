<?php

declare(strict_types=1);

namespace App\Domain\AiConnector;

/**
 * What a tool does, declared by the tool: it only reads, or it proposes a change that a person accepts before it has any effect on
 * the live application. There is no third kind (ADR-0004, Decision 8): a tool that would write, delete, send or publish does not exist.
 */
enum ConnectorEffect: string
{
    case Read = 'read';
    case Propose = 'propose';

    /** The level a connection needs to call a tool with this effect. */
    public function requiredLevel(): ConnectorLevel
    {
        return match ($this) {
            self::Read => ConnectorLevel::Read,
            self::Propose => ConnectorLevel::Propose,
        };
    }
}
