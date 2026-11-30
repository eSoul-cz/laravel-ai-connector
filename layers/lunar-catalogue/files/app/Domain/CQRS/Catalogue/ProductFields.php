<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Catalogue;

use App\Domain\Catalogue\ProductField;
use Illuminate\Database\Eloquent\Model;
use Lunar\FieldTypes\TranslatedText;
use Lunar\Models\Attribute;
use Traversable;

/**
 * Which Lunar attribute stands behind each text field of a product (`config/ai-connector-catalogue.php`), and whether a product type has it.
 */
final class ProductFields
{
    /** The handle of the attribute behind the field, null when the project offers none. */
    public static function handle(ProductField $field): ?string
    {
        $handle = config('ai-connector-catalogue.fields.' . $field->value);

        return is_string($handle) && trim($handle) !== '' ? trim($handle) : null;
    }

    /**
     * The fields the project offers, in the order of the enum.
     *
     * @return list<ProductField>
     */
    public static function offered(): array
    {
        return array_values(array_filter(ProductField::cases(), static fn (ProductField $field): bool => self::handle($field) !== null));
    }

    /**
     * The attributes of products that the product type maps (the ones the panel shows on a product of it), by handle.
     *
     * @return array<string, Attribute>
     */
    public static function mapped(Model $productType): array
    {
        $morph = LunarModels::productMorphName();
        $mapped = [];
        $attributes = $productType->getRelationValue('mappedAttributes');

        foreach ($attributes instanceof Traversable ? $attributes : [] as $attribute) {
            if ($attribute instanceof Attribute && $attribute->attribute_type === $morph) {
                $mapped[$attribute->handle] = $attribute;
            }
        }

        return $mapped;
    }

    /**
     * The attribute behind the field for products of the type, when the type has it and it holds a text per language.
     */
    public static function attributeFor(Model $productType, ProductField $field): ?Attribute
    {
        $handle = self::handle($field);
        $attribute = $handle === null ? null : (self::mapped($productType)[$handle] ?? null);

        return $attribute !== null && $attribute->type === TranslatedText::class ? $attribute : null;
    }

    /**
     * The fields the project offers that products of the type have an attribute for.
     *
     * @return list<ProductField>
     */
    public static function supportedBy(Model $productType): array
    {
        return array_values(array_filter(self::offered(), static fn (ProductField $field): bool => self::attributeFor($productType, $field) !== null));
    }

    /** Whether the attribute is a rich text one: Lunar's `description` is, the names and the SEO texts are not. */
    public static function isRichText(Attribute $attribute): bool
    {
        $configuration = $attribute->configuration;

        return (bool) data_get($configuration, 'richtext', false);
    }
}
