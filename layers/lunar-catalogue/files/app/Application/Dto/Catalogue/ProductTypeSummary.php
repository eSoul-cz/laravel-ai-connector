<?php

declare(strict_types=1);

namespace App\Application\Dto\Catalogue;

/** A product type, with the text fields an assistant may propose for products of it (those the type maps an attribute for). */
final readonly class ProductTypeSummary
{
    /** @param  list<string>  $fields */
    public function __construct(
        public int $id,
        public string $name,
        public array $fields,
    ) {}
}
