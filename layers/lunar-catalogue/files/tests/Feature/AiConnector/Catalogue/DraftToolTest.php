<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector\Catalogue;

use App\Domain\AiConnector\ConnectorLevel;
use App\Infrastructure\Models\CataloguePendingChange;
use Illuminate\Support\Facades\Event;
use Lunar\Admin\Events\ProductCollectionsUpdated;
use Lunar\Models\Channel;
use Lunar\Models\Currency;
use Lunar\Models\CustomerGroup;
use Lunar\Models\Product;
use Lunar\Models\ProductVariant;
use Lunar\Models\TaxClass;
use RuntimeException;

/** A new product is a draft nobody in the shop sees, of the product type and the tax class the assistant names. */
final class DraftToolTest extends CatalogueToolTestCase
{
    public function test_a_draft_is_created_invisible_with_the_named_type_tax_class_texts_and_collections(): void
    {
        $this->connect();
        $collection = $this->shopCollection();

        $content = $this->structured($this->callConnectorTool('create_product_draft', [
            'name' => 'Nové kolo',
            'product_type_id' => $this->productType->id,
            'tax_class_id' => $this->taxClass->id,
            'description' => 'Popis nového kola',
            'collection_ids' => [$collection->id],
        ]));

        $product = Product::query()->findOrFail($content['product_id']);
        self::assertSame('draft', $content['status']);
        self::assertSame('draft', $product->status, 'nobody in the shop sees a draft');
        self::assertSame($this->productType->id, $product->product_type_id);
        self::assertSame('Nové kolo', $this->text($product, 'name', 'cs'));
        self::assertSame('<p>Popis nového kola</p>', $this->text($product, 'description', 'cs'));
        self::assertNull($this->text($product, 'name', 'en'));
        self::assertSame([$collection->id], $product->collections()->pluck('lunar_collections.id')->all());
        self::assertSame(0, CataloguePendingChange::query()->count(), 'a new product needs no approval: it is invisible');
        $this->assertDatabaseHas('ai_connector_tool_calls', ['tool' => 'create_product_draft', 'effect' => 'propose', 'status' => 'succeeded']);
    }

    public function test_a_draft_has_one_variant_with_the_tax_class_and_no_sku_price_or_stock(): void
    {
        $this->connect();

        $content = $this->structured($this->callConnectorTool('create_product_draft', ['name' => 'Kolo', 'product_type_id' => $this->productType->id, 'tax_class_id' => $this->taxClass->id]));

        $variants = ProductVariant::query()->where('product_id', $content['product_id'])->get();
        self::assertCount(1, $variants);
        self::assertSame($content['variant_id'], $variants->sole()->id);
        self::assertSame($this->taxClass->id, $variants->sole()->tax_class_id);
        self::assertSame('', $variants->sole()->sku, 'the panel requires a SKU and a person sets it; it is no guess');
        self::assertSame(0, $variants->sole()->stock);
        self::assertSame(0, $variants->sole()->prices()->count());
    }

    public function test_a_listener_that_fails_after_the_draft_is_created_does_not_turn_it_into_a_failure(): void
    {
        $this->connect();
        Event::listen(ProductCollectionsUpdated::class, static function (): never {
            throw new RuntimeException('The search index is down.');
        });

        $content = $this->structured($this->callConnectorTool('create_product_draft', ['name' => 'Kolo', 'product_type_id' => $this->productType->id, 'tax_class_id' => $this->taxClass->id, 'collection_ids' => [$this->shopCollection()->id]]));

        self::assertSame('draft', Product::query()->findOrFail($content['product_id'])->status);
    }

    public function test_the_panel_opens_a_draft_that_has_no_sku_and_no_price(): void
    {
        Currency::factory()->create(['default' => true, 'code' => 'CZK', 'decimal_places' => 2]);
        Channel::factory()->create(['default' => true]);
        CustomerGroup::factory()->create(['default' => true]);
        $this->connect();
        $content = $this->structured($this->callConnectorTool('create_product_draft', ['name' => 'Kolo', 'product_type_id' => $this->productType->id, 'tax_class_id' => $this->taxClass->id]));
        $admin = $this->staff();

        foreach (['', '/edit', '/pricing', '/identifiers', '/inventory', '/collections'] as $page) {
            $this->actingAs($admin, 'staff')->get('/admin/products' . ($page === '' ? '' : "/{$content['product_id']}{$page}"))->assertOk();
        }
    }

    public function test_a_draft_can_be_written_in_another_language_of_the_shop(): void
    {
        $this->connect();

        $content = $this->structured($this->callConnectorTool('create_product_draft', ['name' => 'New bike', 'language' => 'en', 'product_type_id' => $this->productType->id, 'tax_class_id' => $this->taxClass->id]));

        $product = Product::query()->findOrFail($content['product_id']);
        self::assertSame('en', $content['language']);
        self::assertSame('New bike', $this->text($product, 'name', 'en'));
        self::assertNull($this->text($product, 'name', 'cs'));
    }

    public function test_unknown_ids_and_missing_names_are_refused_with_every_problem_and_nothing_is_created(): void
    {
        $this->connect();

        $message = $this->refusal($this->callConnectorTool('create_product_draft', ['name' => 'Kolo', 'product_type_id' => 999, 'tax_class_id' => 998, 'collection_ids' => [997]]));

        self::assertStringContainsString('no product type 999', $message);
        self::assertStringContainsString('no tax class 998', $message);
        self::assertStringContainsString('no collection with the id 997', $message);
        self::assertStringContainsString('name', $this->refusal($this->callConnectorTool('create_product_draft', ['product_type_id' => $this->productType->id, 'tax_class_id' => $this->taxClass->id])));
        self::assertStringContainsString('name cannot be empty', $this->refusal($this->callConnectorTool('create_product_draft', ['name' => '<b></b>', 'product_type_id' => $this->productType->id, 'tax_class_id' => $this->taxClass->id])));
        self::assertSame(0, Product::query()->count());
        self::assertSame(0, ProductVariant::query()->count());
    }

    public function test_the_tool_has_no_input_for_a_price_a_stock_level_an_image_or_the_status(): void
    {
        $this->connect();
        $tools = collect($this->connectorRequest('tools/list')->assertOk()->json('result.tools'))->keyBy('name');

        self::assertSame(['name', 'product_type_id', 'tax_class_id', 'language', 'description', 'collection_ids'], array_keys($tools['create_product_draft']['inputSchema']['properties']));
        self::assertEqualsCanonicalizing(['name', 'product_type_id', 'tax_class_id'], $tools['create_product_draft']['inputSchema']['required']);

        $message = $this->refusal($this->callConnectorTool('create_product_draft', ['name' => 'Kolo', 'product_type_id' => $this->productType->id, 'tax_class_id' => $this->taxClass->id, 'status' => 'published', 'price' => 100, 'stock' => 5]));
        self::assertStringContainsString('not accepted: status, price, stock', $message);
        self::assertSame(0, Product::query()->count());
    }

    public function test_a_connection_that_may_only_read_cannot_create_a_draft(): void
    {
        $this->connect(ConnectorLevel::Read);

        self::assertStringContainsString('read only', $this->refusal($this->callConnectorTool('create_product_draft', ['name' => 'Kolo', 'product_type_id' => $this->productType->id, 'tax_class_id' => $this->taxClass->id])));
        self::assertSame(0, Product::query()->count());
        self::assertSame(1, TaxClass::query()->count());
    }
}
