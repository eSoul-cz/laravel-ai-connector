<?php

declare(strict_types=1);

namespace App\Application\Dto\Catalogue;

use App\Domain\Catalogue\ChangeKind;
use DateTimeImmutable;

/**
 * One entry of a pending change: the text of a field in one language (`from`, `to` and `current` are texts, null for none), or the
 * collections of the product (they are lists of collection ids, named in `collectionNames`). `current` is what the shop holds now;
 * `stale` says it is no longer what the assistant saw, so the entry cannot be applied.
 */
final readonly class PendingChangeItem
{
    /**
     * @param  string|list<int>|null  $from
     * @param  string|list<int>|null  $to
     * @param  string|list<int>|null  $current
     * @param  array<int, string>  $collectionNames
     */
    public function __construct(
        public string $key,
        public ChangeKind $kind,
        public ?string $field,
        public ?string $language,
        public string|array|null $from,
        public string|array|null $to,
        public string|array|null $current,
        public bool $stale,
        public array $collectionNames,
        public string $authorName,
        public ?string $assistant,
        public ?DateTimeImmutable $proposedAt,
    ) {}
}
