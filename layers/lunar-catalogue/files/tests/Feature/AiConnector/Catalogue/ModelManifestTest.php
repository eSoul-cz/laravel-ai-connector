<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector\Catalogue;

use App\Domain\CQRS\Catalogue\LunarModels;
use App\Domain\CQRS\Command\Catalogue\ApplyPendingChangeCommand;
use App\Infrastructure\Models\CataloguePendingChange;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Lunar\Facades\ModelManifest;
use Lunar\Models\Contracts\Product as ProductContract;
use Lunar\Models\Product;
use Tests\Support\AiConnector\ReplacedProduct;

/**
 * A project may replace Lunar's Product (indcom_eshop's carries a settings row that a `created` hook makes): the catalogue reads and writes
 * the class Lunar's ModelManifest names, never `Lunar\Models\Product` by itself.
 */
final class ModelManifestTest extends CatalogueToolTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        ReplacedProduct::$events = [];
        ModelManifest::replace(ProductContract::class, ReplacedProduct::class);
    }

    protected function tearDown(): void
    {
        ModelManifest::replace(ProductContract::class, Product::class);

        parent::tearDown();
    }

    public function test_the_catalogue_resolves_the_product_class_through_the_manifest(): void
    {
        self::assertSame(ReplacedProduct::class, LunarModels::product());
    }

    public function test_a_draft_is_created_as_the_replacement_class_so_its_hooks_run(): void
    {
        $this->connect();

        $content = $this->structured($this->callConnectorTool('create_product_draft', ['name' => 'Kolo', 'product_type_id' => $this->productType->id, 'tax_class_id' => $this->taxClass->id]));

        self::assertContains('created:' . $content['product_id'], ReplacedProduct::$events, 'the `created` hook of the replacement ran: its settings row would exist');
    }

    public function test_reading_proposing_and_applying_work_on_the_replacement_class(): void
    {
        $this->connect();
        $product = $this->product();
        ReplacedProduct::$events = [];

        $this->structured($this->callConnectorTool('list_products'));
        $this->structured($this->callConnectorTool('get_product', ['product_id' => $product->id]));
        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'Nové kolo']));
        self::assertSame([], ReplacedProduct::$events, 'a proposal writes nothing to the product');

        CommandBus::dispatch(new ApplyPendingChangeCommand($this->staff(), CataloguePendingChange::query()->sole()->id, $this->revision(CataloguePendingChange::query()->sole()->id)));

        self::assertContains('saved:' . $product->id, ReplacedProduct::$events, 'the product is saved as the replacement class');
        self::assertSame('Nové kolo', $this->text($product, 'name', 'cs'));
        self::assertInstanceOf(ReplacedProduct::class, LunarModels::product()::query()->findOrFail($product->id));
    }
}
