<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Catalogue;

use App\Application\Dto\Catalogue\DraftCreated;
use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Creates a new product as a draft (status `draft`: nobody in the shop sees it) of the named product type, with one variant of the named tax
 * class that has no SKU, price or stock, and the texts in one language (the shop's default when none is named) and the collections. A
 * person completes and publishes it in the panel.
 *
 * @implements CommandInterface<DraftCreated>
 */
final readonly class CreateProductDraftCommand implements CommandInterface
{
    /**
     * @param  array<string, string>  $texts  field => text; the name is required
     * @param  list<int>  $collectionIds
     */
    public function __construct(
        public Authenticatable $author,
        public ?string $assistant,
        public int $productTypeId,
        public int $taxClassId,
        public ?string $language,
        public array $texts,
        public array $collectionIds = [],
    ) {}
}
