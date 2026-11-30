<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Catalogue;

use App\Application\Dto\Catalogue\ProposalResult;
use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Proposes the texts of an existing product in one language (the shop's default when none is named): the name, the description, the SEO
 * fields, whichever the project offers. The product is not changed: the texts go into the product's pending change, which a person with the
 * permission `catalog:manage-products` applies or discards.
 *
 * @implements CommandInterface<ProposalResult>
 *
 * `version` is what `get_product` returned (`ProductVersion`): the proposal is refused when the product changed since the assistant read it.
 */
final readonly class ProposeProductTextsCommand implements CommandInterface
{
    /** @param  array<string, string>  $texts  field (`name`, `description`, `seo_title`, `seo_description`) => text */
    public function __construct(
        public Authenticatable $author,
        public ?string $assistant,
        public int $productId,
        public string $version,
        public ?string $language,
        public array $texts,
    ) {}
}
