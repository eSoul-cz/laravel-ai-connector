<?php

declare(strict_types=1);

namespace App\Application\Dto\Catalogue;

use DateTimeImmutable;

/** A product as an assistant reads it: the texts of every language, its collections and variants (read only), and its open pending change. */
final readonly class ProductDetail
{
    /**
     * @param  string  $version  what a proposal sends back, so it is refused when the product changed after it was read
     * @param  list<string>  $fields  the text fields the product's type has an attribute for
     * @param  array<string, array<string, string>>  $texts  field => language code => text
     * @param  list<CollectionSummary>  $collections
     * @param  list<VariantSummary>  $variants
     */
    public function __construct(
        public int $id,
        public string $status,
        public string $version,
        public int $productTypeId,
        public string $productTypeName,
        public string $defaultLanguage,
        public array $fields,
        public array $texts,
        public array $collections,
        public array $variants,
        public ?PendingChangeView $pendingChange,
        public ?DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $updatedAt,
    ) {}
}
