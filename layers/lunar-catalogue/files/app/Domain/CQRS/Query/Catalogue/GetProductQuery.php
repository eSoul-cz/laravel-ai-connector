<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Query\Catalogue;

use App\Application\Dto\Catalogue\ProductDetail;
use Esoul\Cqrs\Contracts\QueryInterface;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * One product as an assistant reads it: texts of every language, product type, collections, variants (SKU only) and its open pending
 * change; null when there is none (or it is deleted).
 *
 * @implements QueryInterface<ProductDetail|null>
 */
final readonly class GetProductQuery implements QueryInterface
{
    public function __construct(
        public Authenticatable $actor,
        public int $productId,
    ) {}
}
