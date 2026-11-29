<?php

declare(strict_types=1);

namespace App\Domain\AiConnector;

/** What a connection may do, as the person chose it on the consent screen: read only, or read and propose changes. */
enum ConnectorLevel: string
{
    case Read = 'read';
    case Propose = 'propose';

    public function allows(ConnectorEffect $effect): bool
    {
        return $this === self::Propose || $effect === ConnectorEffect::Read;
    }
}
