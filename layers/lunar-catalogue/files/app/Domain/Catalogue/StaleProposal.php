<?php

declare(strict_types=1);

namespace App\Domain\Catalogue;

use RuntimeException;

/** The shop changed what a proposal was based on since it was made: nothing was applied. */
final class StaleProposal extends RuntimeException
{
    /** @param  list<string>  $problems what changed, one line per entry */
    public function __construct(public readonly array $problems)
    {
        parent::__construct(implode(' ', $problems));
    }
}
