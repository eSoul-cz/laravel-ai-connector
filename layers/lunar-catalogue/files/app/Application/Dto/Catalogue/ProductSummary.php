<?php

declare(strict_types=1);

namespace App\Application\Dto\Catalogue;

use DateTimeImmutable;

final readonly class ProductSummary
{
    /** @param  list<string>  $skus */
    public function __construct(
        public int $id,
        public string $name,
        public string $status,
        public int $productTypeId,
        public array $skus,
        public bool $hasPendingChange,
        public ?DateTimeImmutable $updatedAt,
    ) {}
}
