<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector\Catalogue;

use App\Domain\AiConnector\ConnectorLevel;
use App\Domain\Catalogue\ChangeKind;
use App\Domain\Catalogue\PendingChangeStatus;
use App\Infrastructure\Models\CataloguePendingChange;
use Lunar\FieldTypes\Text;
use Lunar\FieldTypes\TranslatedText;
use Lunar\Models\Attribute;

/** The tools that read: products, one product, collections, product types and tax classes, languages, pending changes. */
final class ReadToolsTest extends CatalogueToolTestCase
{
    public function test_list_products_lists_the_products_in_the_default_language_with_their_skus_and_no_price_or_stock(): void
    {
        $this->connect(ConnectorLevel::Read);
        $bike = $this->product(['cs' => 'Kolo', 'en' => 'Bike'], sku: 'BIKE-1');
        $helmet = $this->product(['en' => 'Helmet only in English'], [], 'draft', 'HELM-1');

        $content = $this->structured($this->callConnectorTool('list_products'));

        self::assertSame(2, $content['total']);
        self::assertFalse($content['has_more']);
        $byId = collect($content['products'])->keyBy('id');
        self::assertSame('Kolo', $byId[$bike->id]['name']);
        self::assertSame('published', $byId[$bike->id]['status']);
        self::assertSame(['BIKE-1'], $byId[$bike->id]['skus']);
        self::assertSame('Helmet only in English', $byId[$helmet->id]['name'], 'a product with no text in the default language shows the first it has');
        self::assertSame('draft', $byId[$helmet->id]['status']);
        self::assertDoesNotMatchRegularExpression('/price|stock/i', (string) json_encode($content));
        $this->assertDatabaseHas('ai_connector_tool_calls', ['tool' => 'list_products', 'effect' => 'read', 'status' => 'succeeded']);
    }

    public function test_list_products_searches_texts_and_skus_filters_by_status_and_pages(): void
    {
        $this->connect(ConnectorLevel::Read);
        $this->product(['cs' => 'Čtyřkolka', 'en' => 'Quad'], ['cs' => 'Terénní čtyřkolka'], sku: 'QUAD-9');
        $this->product(['cs' => 'Kolo'], [], 'draft', 'BIKE-1');
        $this->product(['cs' => 'Helma'], [], 'published', 'HELM-1');

        self::assertSame(['Čtyřkolka'], array_column($this->structured($this->callConnectorTool('list_products', ['search' => 'Čtyř']))['products'], 'name'));
        self::assertSame(['Čtyřkolka'], array_column($this->structured($this->callConnectorTool('list_products', ['search' => 'QUAD-9']))['products'], 'name'));
        self::assertSame(['Kolo'], array_column($this->structured($this->callConnectorTool('list_products', ['status' => 'draft']))['products'], 'name'));
        self::assertSame(0, $this->structured($this->callConnectorTool('list_products', ['search' => '%']))['total'], 'a wildcard is literal text');
        self::assertSame(0, $this->structured($this->callConnectorTool('list_products', ['search' => 'QUAD_9']))['total'], 'an underscore is literal text, not any character');
        self::assertSame(0, $this->structured($this->callConnectorTool('list_products', ['search' => 'Čt!']))['total'], 'the escape character is literal text');

        $first = $this->structured($this->callConnectorTool('list_products', ['limit' => 2]));
        $second = $this->structured($this->callConnectorTool('list_products', ['limit' => 2, 'offset' => 2]));

        self::assertCount(2, $first['products']);
        self::assertTrue($first['has_more']);
        self::assertCount(1, $second['products']);
        self::assertFalse($second['has_more']);
        self::assertSame(3, $first['total']);
    }

    public function test_a_sku_with_an_underscore_and_a_text_with_a_percent_sign_are_found_as_written(): void
    {
        $this->connect(ConnectorLevel::Read);
        $this->product(['cs' => 'Sleva 50% na kolo'], [], 'published', 'ABC_123');
        $this->product(['cs' => 'Kolo'], [], 'published', 'ABCX123');

        self::assertSame(['Sleva 50% na kolo'], array_column($this->structured($this->callConnectorTool('list_products', ['search' => 'ABC_123']))['products'], 'name'));
        self::assertSame(['Sleva 50% na kolo'], array_column($this->structured($this->callConnectorTool('list_products', ['search' => '50%']))['products'], 'name'));
    }

    public function test_the_page_size_has_a_ceiling_and_unknown_arguments_are_refused(): void
    {
        $this->connect(ConnectorLevel::Read);

        $this->refusal($this->callConnectorTool('list_products', ['limit' => 51]));
        $message = $this->refusal($this->callConnectorTool('list_products', ['price' => 10]));

        self::assertStringContainsString('not accepted: price', $message);
    }

    public function test_deleted_products_are_not_listed_or_read(): void
    {
        $this->connect(ConnectorLevel::Read);
        $product = $this->product();
        $product->delete();

        self::assertSame(0, $this->structured($this->callConnectorTool('list_products'))['total']);
        self::assertStringContainsString('no product', $this->refusal($this->callConnectorTool('get_product', ['product_id' => $product->id])));
    }

    public function test_get_product_returns_the_texts_of_every_language_the_collections_and_the_variants(): void
    {
        $this->connect(ConnectorLevel::Read);
        $product = $this->product();
        $product->collections()->attach($this->shopCollection(['cs' => 'Kola', 'en' => 'Bikes'])->id);

        $content = $this->structured($this->callConnectorTool('get_product', ['product_id' => $product->id]));

        self::assertSame('published', $content['status']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $content['version']);
        self::assertSame(['id' => $this->productType->id, 'name' => 'Stock'], $content['product_type']);
        self::assertSame('cs', $content['default_language']);
        self::assertSame(['name', 'description'], $content['fields']);
        self::assertSame(['cs' => 'Kolo', 'en' => 'Bike'], $content['texts']['name']);
        self::assertSame(['cs' => 'Silniční kolo', 'en' => 'A road bike'], $content['texts']['description']);
        self::assertSame([['id' => $product->collections()->firstOrFail()->id, 'name' => 'Kola']], $content['collections']);
        self::assertSame([['id' => $product->variants()->firstOrFail()->id, 'sku' => 'BIKE-1']], $content['variants']);
        self::assertNull($content['pending_change']);
        self::assertDoesNotMatchRegularExpression('/\\\\?"(price|prices|stock|backorder)\\\\?"\s*:/i', (string) json_encode($content));
    }

    public function test_get_product_offers_the_seo_fields_only_where_the_project_has_attributes_for_them(): void
    {
        $this->connect(ConnectorLevel::Read);
        $product = $this->product();

        self::assertSame(['name', 'description'], $this->structured($this->callConnectorTool('get_product', ['product_id' => $product->id]))['fields']);

        $this->seoTitleAttribute();
        $product->attribute_data = $product->attribute_data?->put('meta_title', new TranslatedText(collect(['cs' => new Text('SEO kolo')])));
        $product->save();
        $content = $this->structured($this->callConnectorTool('get_product', ['product_id' => $product->id]));

        self::assertSame(['name', 'description', 'seo_title'], $content['fields']);
        self::assertSame(['cs' => 'SEO kolo'], $content['texts']['seo_title']);
    }

    public function test_get_product_shows_the_open_pending_change_with_what_the_assistant_saw(): void
    {
        $this->connect(ConnectorLevel::Propose);
        $product = $this->product();
        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'Nové kolo']));

        $change = $this->structured($this->callConnectorTool('get_product', ['product_id' => $product->id]))['pending_change'];

        self::assertSame('pending', $change['status']);
        self::assertSame('Jana Nováková via Claude', $change['proposed_by']);
        self::assertTrue($change['can_be_applied']);
        self::assertSame([['key' => 'name:cs', 'stale' => false, 'field' => 'name', 'language' => 'cs', 'from' => 'Kolo', 'to' => 'Nové kolo']], $change['entries']);
    }

    public function test_list_collections_searches_by_name(): void
    {
        $this->connect(ConnectorLevel::Read);
        $bikes = $this->shopCollection(['cs' => 'Kola', 'en' => 'Bikes']);
        $this->shopCollection(['cs' => 'Helmy', 'en' => 'Helmets']);

        $all = $this->structured($this->callConnectorTool('list_collections'));
        $found = $this->structured($this->callConnectorTool('list_collections', ['search' => 'Kola']));

        self::assertSame(2, $all['total']);
        self::assertSame([$bikes->id], array_column($found['collections'], 'id'));
        self::assertSame('Kola', $found['collections'][0]['name']);
    }

    public function test_list_product_types_names_the_types_with_their_fields_and_the_tax_classes(): void
    {
        $this->connect(ConnectorLevel::Read);

        $content = $this->structured($this->callConnectorTool('list_product_types'));

        self::assertSame([['id' => $this->productType->id, 'name' => 'Stock', 'fields' => ['name', 'description']]], $content['product_types']);
        self::assertSame([['id' => $this->taxClass->id, 'name' => 'Standard', 'default' => true]], $content['tax_classes']);
    }

    public function test_a_product_type_without_the_attribute_of_a_field_does_not_offer_it(): void
    {
        $this->connect(ConnectorLevel::Read);
        $attribute = Attribute::query()->where('handle', 'description')->firstOrFail();
        $this->productType->mappedAttributes()->detach($attribute->id);

        self::assertSame(['name'], $this->structured($this->callConnectorTool('list_product_types'))['product_types'][0]['fields']);
    }

    public function test_list_languages_marks_the_default(): void
    {
        $this->connect(ConnectorLevel::Read);

        self::assertSame(
            [['code' => 'cs', 'name' => 'Čeština', 'default' => true], ['code' => 'en', 'name' => 'English', 'default' => false]],
            $this->structured($this->callConnectorTool('list_languages'))['languages'],
        );
    }

    public function test_list_pending_changes_lists_the_waiting_ones_and_by_status_the_decided_ones(): void
    {
        $this->connect(ConnectorLevel::Propose);
        $first = $this->product(['cs' => 'Kolo']);
        $second = $this->product(['cs' => 'Helma'], sku: 'HELM-1');
        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $first->id, 'name' => 'Nové kolo']));
        $this->structured($this->callConnectorTool('propose_product_collections', ['product_id' => $second->id, 'collection_ids' => [$this->shopCollection()->id]]));
        CataloguePendingChange::query()->where('product_id', $second->id)->update(['status' => PendingChangeStatus::Discarded->value, 'open_product_id' => null]);

        $waiting = $this->structured($this->callConnectorTool('list_pending_changes'));
        $discarded = $this->structured($this->callConnectorTool('list_pending_changes', ['status' => 'discarded']));

        self::assertSame(1, $waiting['total']);
        self::assertSame($first->id, $waiting['pending_changes'][0]['product_id']);
        self::assertSame('Kolo', $waiting['pending_changes'][0]['product']);
        self::assertTrue($waiting['pending_changes'][0]['can_be_applied']);
        self::assertSame($second->id, $discarded['pending_changes'][0]['product_id']);
        self::assertFalse($discarded['pending_changes'][0]['can_be_applied'], 'a decided change cannot be applied');
        self::assertSame(ChangeKind::Collections->value, $discarded['pending_changes'][0]['entries'][0]['key']);
    }
}
