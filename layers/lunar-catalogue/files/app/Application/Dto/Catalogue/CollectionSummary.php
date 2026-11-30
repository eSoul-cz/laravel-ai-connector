<?php

declare(strict_types=1);

namespace App\Application\Dto\Catalogue;

final readonly class CollectionSummary
{
    public function __construct(
        public int $id,
        public string $name,
        public ?int $parentId,
        public string $group,
    ) {}
}
