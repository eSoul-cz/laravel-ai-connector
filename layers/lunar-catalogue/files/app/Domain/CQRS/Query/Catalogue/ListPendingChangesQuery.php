<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Query\Catalogue;

use App\Application\Dto\Catalogue\PendingChangePage;
use App\Domain\Catalogue\PendingChangeStatus;
use Esoul\Cqrs\Contracts\QueryInterface;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The pending changes of the catalogue, newest first, filtered by status (all when null) and by a text found in the name of the product or its
 * id; each with what the shop holds now, so a person sees which entries can no longer be applied.
 *
 * @implements QueryInterface<PendingChangePage>
 */
final readonly class ListPendingChangesQuery implements QueryInterface
{
    public function __construct(
        public Authenticatable $actor,
        public ?PendingChangeStatus $status = PendingChangeStatus::Pending,
        public ?string $search = null,
        public int $limit = 25,
        public int $offset = 0,
    ) {}
}
