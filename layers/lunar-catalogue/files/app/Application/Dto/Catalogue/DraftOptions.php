<?php

declare(strict_types=1);

namespace App\Application\Dto\Catalogue;

/** What a new product has to name: its product type and its tax class. */
final readonly class DraftOptions
{
    /**
     * @param  list<ProductTypeSummary>  $productTypes
     * @param  list<TaxClassSummary>  $taxClasses
     */
    public function __construct(
        public array $productTypes,
        public array $taxClasses,
    ) {}
}
