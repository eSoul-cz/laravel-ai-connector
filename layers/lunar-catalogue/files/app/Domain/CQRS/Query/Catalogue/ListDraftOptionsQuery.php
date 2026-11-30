<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Query\Catalogue;

use App\Application\Dto\Catalogue\DraftOptions;
use Esoul\Cqrs\Contracts\QueryInterface;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * What a new product has to name: the product types (with the text fields each has an attribute for) and the tax classes.
 *
 * @implements QueryInterface<DraftOptions>
 */
final readonly class ListDraftOptionsQuery implements QueryInterface
{
    public function __construct(public Authenticatable $actor) {}
}
