<?php

declare(strict_types=1);

namespace App\Application\Dto\Catalogue;

use App\Domain\Catalogue\PendingChangeStatus;
use DateTimeImmutable;

/** What an assistant proposed for one product, as a person sees it before deciding. */
final readonly class PendingChangeView
{
    /** @param  list<PendingChangeItem>  $items */
    public function __construct(
        public int $id,
        public int $productId,
        public int $revision,
        public string $productName,
        public PendingChangeStatus $status,
        public array $items,
        public string $authorName,
        public ?string $assistant,
        public DateTimeImmutable $createdAt,
        public ?string $decidedByName,
        public ?DateTimeImmutable $decidedAt,
    ) {}

    public function isStale(): bool
    {
        foreach ($this->items as $item) {
            if ($item->stale) {
                return true;
            }
        }

        return false;
    }
}
