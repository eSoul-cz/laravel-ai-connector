<?php

declare(strict_types=1);

namespace App\Application\Dto\Catalogue;

final readonly class TaxClassSummary
{
    public function __construct(
        public int $id,
        public string $name,
        public bool $isDefault,
    ) {}
}
