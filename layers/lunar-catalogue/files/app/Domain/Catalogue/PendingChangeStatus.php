<?php

declare(strict_types=1);

namespace App\Domain\Catalogue;

enum PendingChangeStatus: string
{
    case Pending = 'pending';
    case Applied = 'applied';
    case Discarded = 'discarded';
}
