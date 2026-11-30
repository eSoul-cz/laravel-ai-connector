<?php

declare(strict_types=1);

namespace App\Application\Dto\Catalogue;

final readonly class PendingChangePage
{
    /** @param  list<PendingChangeView>  $items */
    public function __construct(
        public int $total,
        public int $offset,
        public array $items,
    ) {}

    public function hasMore(): bool
    {
        return $this->offset + count($this->items) < $this->total;
    }
}
