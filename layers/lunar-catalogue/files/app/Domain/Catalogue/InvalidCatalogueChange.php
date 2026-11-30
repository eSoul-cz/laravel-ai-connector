<?php

declare(strict_types=1);

namespace App\Domain\Catalogue;

use RuntimeException;

/** A proposal or a draft that the catalogue's rules refuse: every problem at once, so the assistant fixes them in one go. Nothing was saved. */
final class InvalidCatalogueChange extends RuntimeException
{
    /** @param  list<string>  $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct(implode(' ', $problems));
    }
}
