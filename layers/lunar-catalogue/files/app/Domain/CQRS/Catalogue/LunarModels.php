<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Catalogue;

use Illuminate\Database\Eloquent\Model;
use LogicException;
use Lunar\Models\Attribute;
use Lunar\Models\Collection;
use Lunar\Models\Language;
use Lunar\Models\Product;
use Lunar\Models\ProductType;
use Lunar\Models\ProductVariant;
use Lunar\Models\TaxClass;

/**
 * The classes of Lunar's models as the project has them. A project may replace a model (`ModelManifest::replace()`: indcom_eshop's Product
 * and ProductVariant carry a settings row that a `created` hook makes), and Lunar's own classes forward to the replacement only for some calls,
 * so nothing here names a Lunar model for a query or a write but through these methods.
 */
final class LunarModels
{
    /** @return class-string<Product> */
    public static function product(): string
    {
        return self::registered(Product::modelClass(), Product::class);
    }

    /** @return class-string<ProductVariant> */
    public static function variant(): string
    {
        return self::registered(ProductVariant::modelClass(), ProductVariant::class);
    }

    /** @return class-string<Collection> */
    public static function collection(): string
    {
        return self::registered(Collection::modelClass(), Collection::class);
    }

    /** @return class-string<ProductType> */
    public static function productType(): string
    {
        return self::registered(ProductType::modelClass(), ProductType::class);
    }

    /** @return class-string<TaxClass> */
    public static function taxClass(): string
    {
        return self::registered(TaxClass::modelClass(), TaxClass::class);
    }

    /** @return class-string<Language> */
    public static function language(): string
    {
        return self::registered(Language::modelClass(), Language::class);
    }

    /** @return class-string<Attribute> */
    public static function attribute(): string
    {
        return self::registered(Attribute::modelClass(), Attribute::class);
    }

    /** The morph name of products (what the attributes of products have as `attribute_type`). */
    public static function productMorphName(): string
    {
        return Product::morphName();
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $base
     * @return class-string<T>
     */
    private static function registered(string $class, string $base): string
    {
        return is_a($class, $base, true) ? $class : throw new LogicException("{$class} in Lunar's ModelManifest does not extend {$base}.");
    }
}
