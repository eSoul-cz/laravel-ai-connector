<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Query\Catalogue;

use App\Application\Dto\Catalogue\CollectionPage;
use Esoul\Cqrs\Contracts\QueryInterface;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The collections of the shop, filtered by a text found in their names.
 *
 * @implements QueryInterface<CollectionPage>
 */
final readonly class ListCollectionsQuery implements QueryInterface
{
    public function __construct(
        public Authenticatable $actor,
        public ?string $search,
        public int $limit,
        public int $offset,
    ) {}
}
