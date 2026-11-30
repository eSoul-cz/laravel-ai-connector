<?php

declare(strict_types=1);

namespace App\Application\Dto\Catalogue;

final readonly class DraftCreated
{
    public function __construct(
        public int $productId,
        public int $variantId,
        public string $language,
    ) {}
}
