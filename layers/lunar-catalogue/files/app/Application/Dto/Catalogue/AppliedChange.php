<?php

declare(strict_types=1);

namespace App\Application\Dto\Catalogue;

final readonly class AppliedChange
{
    /** @param  list<string>  $keys the entries written to the product */
    public function __construct(
        public int $changeId,
        public int $productId,
        public array $keys,
    ) {}
}
