<?php

declare(strict_types=1);

namespace App\Domain\Catalogue;

use RuntimeException;

/** The pending change is not the one the person decided on: a proposal was merged into it after they were shown it. Nothing was done. */
final class PendingChangeModified extends RuntimeException
{
    public function __construct(public readonly int $changeId)
    {
        parent::__construct("The change {$changeId} was modified after you opened it. Review it again before you decide.");
    }
}
