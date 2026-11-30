<?php

declare(strict_types=1);

namespace App\Application\Dto\Catalogue;

/** What a proposal did: the entries it put into the product's pending change, and those that already hold in the shop (nothing to propose). */
final readonly class ProposalResult
{
    /**
     * @param  list<string>  $proposed  keys of the entries recorded (`name:cs`, `collections`)
     * @param  list<string>  $unchanged  keys of the entries that equal the shop's value: nothing recorded, an earlier entry of the same key withdrawn
     */
    public function __construct(
        public int $productId,
        public ?int $changeId,
        public array $proposed,
        public array $unchanged,
    ) {}
}
