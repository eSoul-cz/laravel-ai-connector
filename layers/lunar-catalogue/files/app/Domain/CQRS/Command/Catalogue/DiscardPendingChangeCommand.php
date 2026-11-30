<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Catalogue;

use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Discards a pending change: the product stays as it is, and the change records who decided and when. Refused when it is not pending any
 * more and for staff without the permission `catalog:manage-products`.
 *
 * @implements CommandInterface<int>
 */
final readonly class DiscardPendingChangeCommand implements CommandInterface
{
    public function __construct(
        public Authenticatable $actor,
        public int $changeId,
    ) {}
}
