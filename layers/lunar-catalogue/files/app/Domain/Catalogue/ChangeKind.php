<?php

declare(strict_types=1);

namespace App\Domain\Catalogue;

/** What one entry of a pending change changes: the text of a field in one language, or the collections of the product. */
enum ChangeKind: string
{
    case Text = 'text';
    case Collections = 'collections';
}
