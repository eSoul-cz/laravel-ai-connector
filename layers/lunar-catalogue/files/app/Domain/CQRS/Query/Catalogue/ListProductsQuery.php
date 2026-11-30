<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Query\Catalogue;

use App\Application\Dto\Catalogue\ProductPage;
use Esoul\Cqrs\Contracts\QueryInterface;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The products of the shop that are not deleted, newest change first, filtered by a text found in their texts or a SKU and by status
 * (`draft` or `published`).
 *
 * @implements QueryInterface<ProductPage>
 */
final readonly class ListProductsQuery implements QueryInterface
{
    public function __construct(
        public Authenticatable $actor,
        public ?string $search,
        public ?string $status,
        public int $limit,
        public int $offset,
    ) {}
}
