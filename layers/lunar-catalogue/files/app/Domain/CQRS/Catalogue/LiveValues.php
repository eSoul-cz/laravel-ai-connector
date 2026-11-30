<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Catalogue;

use App\Domain\Catalogue\ChangeEntry;
use App\Domain\Catalogue\ChangeKind;
use Lunar\Models\Product;

/** What the shop holds now for an entry of a pending change. */
final class LiveValues
{
    /** @return string|list<int>|null */
    public static function of(Product $product, ChangeEntry $entry): string|array|null
    {
        if ($entry->kind === ChangeKind::Collections) {
            return self::collectionIds($product);
        }

        return AttributeTexts::get($product, (string) $entry->attribute, (string) $entry->language);
    }

    /** @return list<int> */
    public static function collectionIds(Product $product): array
    {
        $product->unsetRelation('collections');

        return array_values($product->collections()->pluck($product->collections()->getRelated()->getQualifiedKeyName())->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)->all());
    }
}
