<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Catalogue;

use App\Domain\Catalogue\InvalidCatalogueChange;
use LogicException;
use Lunar\Models\Product;
use Lunar\Models\ProductType;

/** What the commands and queries need to find in the shop: a product, a language, collections, with the problems the catalogue reports. */
final class ProductLookup
{
    /** A product that is not deleted, with its type and the attributes the type maps. */
    public static function product(int $id, bool $lock = false): Product
    {
        $query = LunarModels::product()::query()->with('productType.mappedAttributes');

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->find($id) ?? throw new InvalidCatalogueChange(["There is no product with the id {$id} (or it is deleted). Use list_products for the ids."]);
    }

    /** The type of a product: every product has one (the column is not null). */
    public static function typeOf(Product $product): ProductType
    {
        $type = $product->productType;

        return $type instanceof ProductType ? $type : throw new LogicException("The product {$product->id} has no product type.");
    }

    /** The code of the shop's default language, null when the shop has none. */
    public static function defaultLanguage(): ?string
    {
        $default = LunarModels::language()::query()->where('default', true)->value('code');

        return is_string($default) && $default !== '' ? $default : null;
    }

    /** The code of the language: the shop's default one when none is named. */
    public static function language(?string $code): string
    {
        $languages = LunarModels::language();

        if ($code === null || $code === '') {
            return self::defaultLanguage() ?? throw new InvalidCatalogueChange(['The shop has no default language; name the language. Use list_languages for the codes.']);
        }

        return $languages::query()->where('code', $code)->exists() ? $code : throw new InvalidCatalogueChange(["The shop has no language {$code}. Use list_languages for the codes."]);
    }

    /**
     * The ids of collections that exist, sorted; every id that does not is a problem.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public static function collectionIds(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids);
        $found = LunarModels::collection()::query()->whereKey($ids)->pluck('id')->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)->all();
        $missing = array_values(array_diff($ids, $found));

        if ($missing !== []) {
            throw new InvalidCatalogueChange(['There is no collection with the id ' . implode(', ', $missing) . '. Use list_collections for the ids.']);
        }

        return $ids;
    }
}
