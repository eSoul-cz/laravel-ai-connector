<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Catalogue;

use App\Domain\Catalogue\InvalidCatalogueChange;
use Lunar\Models\Product;

/**
 * A short fingerprint of what the assistant can read of a product and propose to change: the texts of the fields the project offers in every
 * language, and the collections. `get_product` returns it and a proposal has to send it back, so a proposal is refused when the product
 * changed after the assistant read it (a person edited it, an import wrote it): what the pending change records as the value the assistant saw
 * is then the value it really read, not the one at the moment it proposed.
 */
final class ProductVersion
{
    public static function of(Product $product): string
    {
        $texts = [];

        foreach (ProductFields::supportedBy(ProductLookup::typeOf($product)) as $field) {
            $values = AttributeTexts::all($product, (string) ProductFields::handle($field));
            ksort($values);
            $texts[$field->value] = $values;
        }

        ksort($texts);
        $collections = LiveValues::collectionIds($product);
        sort($collections);

        return substr(hash('sha256', json_encode([$texts, $collections], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)), 0, 16);
    }

    /** @throws InvalidCatalogueChange when the version is not the product's now */
    public static function assertCurrent(Product $product, string $version): void
    {
        if ( ! hash_equals(self::of($product), trim($version))) {
            throw new InvalidCatalogueChange(["The product changed after you read it with get_product (its version is no longer {$version}). Nothing was saved: read it again and propose again."]);
        }
    }
}
