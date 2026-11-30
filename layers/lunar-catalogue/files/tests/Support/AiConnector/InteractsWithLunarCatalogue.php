<?php

declare(strict_types=1);

namespace Tests\Support\AiConnector;

use App\Domain\Catalogue\CataloguePermission;
use App\Infrastructure\Models\Staff;
use Illuminate\Support\Collection;
use Lunar\FieldTypes\Text;
use Lunar\FieldTypes\TranslatedText;
use Lunar\Models\Attribute;
use Lunar\Models\AttributeGroup;
use Lunar\Models\Collection as ShopCollection;
use Lunar\Models\CollectionGroup;
use Lunar\Models\Language;
use Lunar\Models\Product;
use Lunar\Models\ProductType;
use Lunar\Models\TaxClass;
use Spatie\Permission\Models\Permission;

/**
 * What the tests of the Lunar catalogue need on top of InteractsWithLunarStaff: a shop with two languages (`cs` is the default), the
 * attributes Lunar's installer creates (`name`, `description`), a product type that maps them, a tax class, products with a variant and
 * collections, and staff who have (or have not) the permission to manage products.
 */
trait InteractsWithLunarCatalogue
{
    use InteractsWithLunarStaff;

    protected ProductType $productType;

    protected TaxClass $taxClass;

    /** The shop: languages `cs` (default) and `en`, the attributes `name` and `description` of products, a product type that has them, a tax class. */
    protected function shop(): void
    {
        Language::factory()->create(['code' => 'cs', 'name' => 'Čeština', 'default' => true]);
        Language::factory()->create(['code' => 'en', 'name' => 'English', 'default' => false]);

        $group = AttributeGroup::factory()->create(['attributable_type' => 'product', 'handle' => 'details']);
        $this->productType = ProductType::factory()->create(['name' => 'Stock']);

        foreach (['name' => false, 'description' => true] as $handle => $richText) {
            $attribute = Attribute::factory()->create([
                'attribute_type' => 'product',
                'attribute_group_id' => $group->id,
                'handle' => $handle,
                'type' => TranslatedText::class,
                'configuration' => ['richtext' => $richText],
            ]);
            $this->productType->mappedAttributes()->attach($attribute->id);
        }

        $this->taxClass = TaxClass::factory()->create(['name' => 'Standard', 'default' => true]);
    }

    /** An attribute `seo_title` of type translated text that the product type maps; the project's config names it. */
    protected function seoTitleAttribute(): void
    {
        $attribute = Attribute::factory()->create([
            'attribute_type' => 'product',
            'attribute_group_id' => AttributeGroup::query()->firstOrFail()->id,
            'handle' => 'meta_title',
            'type' => TranslatedText::class,
            'configuration' => ['richtext' => false],
        ]);
        $this->productType->mappedAttributes()->attach($attribute->id);
        config()->set('ai-connector-catalogue.fields.seo_title', 'meta_title');
    }

    /**
     * @param  array<string, string>  $texts  language => name
     * @param  array<string, string>  $descriptions  language => description
     */
    protected function product(array $texts = ['cs' => 'Kolo', 'en' => 'Bike'], array $descriptions = ['cs' => 'Silniční kolo', 'en' => 'A road bike'], string $status = 'published', string $sku = 'BIKE-1'): Product
    {
        $product = new Product(['product_type_id' => $this->productType->id, 'status' => $status]);
        $product->attribute_data = new Collection([
            'name' => new TranslatedText(new Collection(array_map(static fn (string $text): Text => new Text($text), $texts))),
            'description' => new TranslatedText(new Collection(array_map(static fn (string $text): Text => new Text($text), $descriptions))),
        ]);
        $product->save();
        $product->variants()->create(['tax_class_id' => $this->taxClass->id, 'sku' => $sku]);

        return $product->refresh();
    }

    /** @param  array<string, string>  $names  language => name */
    protected function shopCollection(array $names = ['cs' => 'Kola', 'en' => 'Bikes']): ShopCollection
    {
        $collection = new ShopCollection(['collection_group_id' => CollectionGroup::factory()->create()->id]);
        $collection->attribute_data = new Collection(['name' => new TranslatedText(new Collection(array_map(static fn (string $text): Text => new Text($text), $names)))]);
        $collection->save();

        return $collection;
    }

    /** What a language of an attribute of a product says in the database now. */
    protected function text(Product $product, string $handle, string $language): ?string
    {
        $field = $product->refresh()->attribute_data?->get($handle);

        return $field instanceof TranslatedText ? $field->getValue()->get($language)?->getValue() : null;
    }

    /** A staff member who is no administrator and may manage products only if given the permission. */
    protected function catalogueStaff(bool $permission = true, string $firstName = 'Petr', string $lastName = 'Novák'): Staff
    {
        $staff = $this->staff(admin: false, firstName: $firstName, lastName: $lastName);

        if ($permission) {
            Permission::findOrCreate(CataloguePermission::MANAGE_PRODUCTS, 'staff');
            $staff->givePermissionTo(CataloguePermission::MANAGE_PRODUCTS);
        }

        return $staff;
    }
}
