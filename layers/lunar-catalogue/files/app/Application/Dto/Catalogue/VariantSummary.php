<?php

declare(strict_types=1);

namespace App\Application\Dto\Catalogue;

/** A variant as the assistant may read it: no price and no stock (an ERP often owns both; a project adds them). */
final readonly class VariantSummary
{
    public function __construct(
        public int $id,
        public string $sku,
    ) {}
}
