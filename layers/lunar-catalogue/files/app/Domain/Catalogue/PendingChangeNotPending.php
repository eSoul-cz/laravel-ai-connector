<?php

declare(strict_types=1);

namespace App\Domain\Catalogue;

use RuntimeException;

/** The pending change is already decided (or there is none): somebody applied or discarded it first. */
final class PendingChangeNotPending extends RuntimeException
{
    public function __construct(public readonly int $changeId)
    {
        parent::__construct("The change {$changeId} is not waiting for a decision.");
    }
}
