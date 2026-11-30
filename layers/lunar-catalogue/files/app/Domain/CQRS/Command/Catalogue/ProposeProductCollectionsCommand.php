<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Catalogue;

use App\Application\Dto\Catalogue\ProposalResult;
use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Proposes the collections an existing product belongs to, as the complete list. The product is not changed: the list goes into the
 * product's pending change.
 *
 * @implements CommandInterface<ProposalResult>
 *
 * `version` is what `get_product` returned (`ProductVersion`): the proposal is refused when the product changed since the assistant read it.
 */
final readonly class ProposeProductCollectionsCommand implements CommandInterface
{
    /** @param  list<int>  $collectionIds */
    public function __construct(
        public Authenticatable $author,
        public ?string $assistant,
        public int $productId,
        public string $version,
        public array $collectionIds,
    ) {}
}
