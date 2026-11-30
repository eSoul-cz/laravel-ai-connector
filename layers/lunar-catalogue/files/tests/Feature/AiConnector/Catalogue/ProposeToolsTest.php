<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector\Catalogue;

use App\Domain\AiConnector\ConnectorLevel;
use App\Domain\Catalogue\PendingChangeStatus;
use App\Infrastructure\Models\CataloguePendingChange;
use App\Infrastructure\Models\ConnectorToolCall;
use Lunar\FieldTypes\Text;
use Lunar\FieldTypes\TranslatedText;
use Lunar\Models\Attribute;
use Lunar\Models\Product;

/** The tools that propose: they record a pending change, merge later proposals into it and change nothing in the shop. */
final class ProposeToolsTest extends CatalogueToolTestCase
{
    public function test_proposing_texts_records_a_pending_change_and_changes_nothing_live(): void
    {
        $admin = $this->connect();
        $product = $this->product();
        $before = Product::query()->findOrFail($product->id)->getRawOriginal('attribute_data');

        $content = $this->structured($this->callConnectorTool('propose_product_texts', [
            'product_id' => $product->id,
            'name' => 'Nové kolo',
            'description' => "První odstavec.\n\nDruhý odstavec.",
        ]));

        self::assertSame(['name:cs', 'description:cs'], $content['proposed']);
        self::assertSame([], $content['unchanged']);
        self::assertSame($before, Product::query()->findOrFail($product->id)->getRawOriginal('attribute_data'), 'the product is not touched');
        self::assertSame('Kolo', $this->text($product, 'name', 'cs'));

        $change = CataloguePendingChange::query()->sole();
        self::assertSame($content['pending_change_id'], $change->id);
        self::assertSame(PendingChangeStatus::Pending, $change->status);
        self::assertSame($product->id, $change->product_id);
        self::assertSame($product->id, $change->open_product_id);
        self::assertSame('staff', $change->author_provider);
        self::assertSame($admin->id, $change->author_id);
        self::assertSame('Jana Nováková', $change->author_name);
        self::assertSame('Claude', $change->assistant);
        self::assertNull($change->decided_at);
        self::assertSame('Kolo', $change->changes['name:cs']['from'], 'the value the assistant saw');
        self::assertSame('Nové kolo', $change->changes['name:cs']['to']);
        self::assertSame('Silniční kolo', $change->changes['description:cs']['from']);
        self::assertSame('<p>První odstavec.</p><p>Druhý odstavec.</p>', $change->changes['description:cs']['to'], 'a rich text attribute gets paragraphs');
        $this->assertDatabaseHas('ai_connector_tool_calls', ['tool' => 'propose_product_texts', 'effect' => 'propose', 'status' => 'succeeded']);
    }

    public function test_a_proposal_needs_the_version_that_get_product_returned_and_is_refused_for_a_product_that_changed_after_it_was_read(): void
    {
        $this->connect();
        $product = $this->product();
        $read = $this->structured($this->callConnectorTool('get_product', ['product_id' => $product->id]))['version'];

        self::assertStringContainsString('version', $this->refusal($this->callConnectorToolWithoutVersion('propose_product_texts', ['product_id' => $product->id, 'name' => 'Nové kolo'])));
        self::assertStringContainsString('changed after you read it', $this->refusal($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'version' => 'nonsense', 'name' => 'Nové kolo'])));

        // A person edits the description after the assistant read the product: a proposal for the name is refused too, with nothing saved.
        $edited = Product::query()->findOrFail($product->id);
        $edited->attribute_data = $edited->attribute_data?->put('description', new TranslatedText(collect(['cs' => new Text('Upravený popis')])));
        $edited->save();

        self::assertStringContainsString('read it again', $this->refusal($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'version' => $read, 'name' => 'Nové kolo'])));
        self::assertStringContainsString('read it again', $this->refusal($this->callConnectorTool('propose_product_collections', ['product_id' => $product->id, 'version' => $read, 'collection_ids' => []])));
        self::assertSame(0, CataloguePendingChange::query()->count());

        // Reading it again gives the new version, and the proposal records what was read.
        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'Nové kolo']));
        self::assertSame('Kolo', CataloguePendingChange::query()->sole()->changes['name:cs']['from']);
    }

    public function test_the_version_changes_with_the_collections_and_not_with_a_proposal(): void
    {
        $this->connect();
        $product = $this->product();
        $version = fn (): string => $this->structured($this->callConnectorTool('get_product', ['product_id' => $product->id]))['version'];
        $first = $version();

        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'Nové kolo']));
        self::assertSame($first, $version(), 'a pending change is not the product');

        $product->collections()->attach($this->shopCollection()->id);
        self::assertNotSame($first, $version());
    }

    public function test_the_language_defaults_to_the_shops_default_and_any_language_of_the_shop_is_accepted(): void
    {
        $this->connect();
        $product = $this->product();

        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'Nové kolo']));
        $content = $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'language' => 'en', 'name' => 'New bike']));

        self::assertSame(['name:en'], $content['proposed']);
        $change = CataloguePendingChange::query()->sole();
        self::assertSame(['name:cs', 'name:en'], array_keys($change->changes));
        self::assertSame('Bike', $change->changes['name:en']['from']);
        self::assertStringContainsString('no language de', $this->refusal($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'language' => 'de', 'name' => 'Fahrrad'])));
    }

    public function test_later_proposals_are_merged_into_the_one_open_change_and_replace_the_same_field_and_language(): void
    {
        $this->connect();
        $product = $this->product();

        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'První']));
        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'description' => 'Nový popis']));
        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'Druhý']));
        $this->structured($this->callConnectorTool('propose_product_collections', ['product_id' => $product->id, 'collection_ids' => [$this->shopCollection()->id]]));

        $change = CataloguePendingChange::query()->sole();
        self::assertSame(['name:cs', 'description:cs', 'collections'], array_keys($change->changes));
        self::assertSame('Druhý', $change->changes['name:cs']['to']);
        self::assertSame('Kolo', $change->changes['name:cs']['from']);
    }

    public function test_a_proposal_that_equals_the_shop_records_nothing_and_withdraws_an_earlier_one(): void
    {
        $this->connect();
        $product = $this->product();

        $same = $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'Kolo']));

        self::assertSame([], $same['proposed']);
        self::assertSame(['name:cs'], $same['unchanged']);
        self::assertNull($same['pending_change_id']);
        self::assertSame(0, CataloguePendingChange::query()->count());

        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'Nové kolo']));
        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'Kolo']));

        $change = CataloguePendingChange::query()->sole();
        self::assertSame(PendingChangeStatus::Discarded, $change->status);
        self::assertNull($change->open_product_id, 'a withdrawn change is not open');
        self::assertNull($change->decided_by_id, 'nobody decided it: the proposal was withdrawn');

        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'Třetí']));
        self::assertSame(2, CataloguePendingChange::query()->count());
        self::assertSame(1, CataloguePendingChange::query()->where('status', 'pending')->count());
    }

    public function test_proposing_collections_records_the_complete_list_and_changes_nothing_live(): void
    {
        $this->connect();
        $product = $this->product();
        $kept = $this->shopCollection(['cs' => 'Kola']);
        $added = $this->shopCollection(['cs' => 'Akce']);
        $product->collections()->attach($kept->id);

        $content = $this->structured($this->callConnectorTool('propose_product_collections', ['product_id' => $product->id, 'collection_ids' => [$kept->id, $added->id]]));

        self::assertSame(['collections'], $content['proposed']);
        self::assertSame([$kept->id], $product->collections()->pluck('lunar_collections.id')->all(), 'the product stays in its collections');
        $change = CataloguePendingChange::query()->sole();
        self::assertSame([$kept->id], $change->changes['collections']['from']);
        self::assertSame([$kept->id, $added->id], $change->changes['collections']['to']);

        $same = $this->structured($this->callConnectorTool('propose_product_collections', ['product_id' => $product->id, 'collection_ids' => [$kept->id]]));
        self::assertSame(['collections'], $same['unchanged']);
        self::assertSame(PendingChangeStatus::Discarded, CataloguePendingChange::query()->sole()->status);
    }

    public function test_every_problem_is_reported_and_nothing_is_saved(): void
    {
        $this->connect();
        $product = $this->product();

        $message = $this->refusal($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => '   ', 'description' => str_repeat('x', 20001)]));

        self::assertStringContainsString('name cannot be empty', $message);
        self::assertStringContainsString('description is longer than 20000', $message);
        self::assertStringContainsString('no product', $this->refusal($this->callConnectorTool('propose_product_texts', ['product_id' => 999, 'version' => 'abc', 'name' => 'X'])));
        self::assertStringContainsString('no collection with the id 999', $this->refusal($this->callConnectorTool('propose_product_collections', ['product_id' => $product->id, 'collection_ids' => [999]])));
        self::assertStringContainsString('Nothing to propose', $this->refusal($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id])));
        self::assertSame(0, CataloguePendingChange::query()->count());
    }

    public function test_markup_the_assistant_sends_is_cleaned_before_it_is_proposed(): void
    {
        $this->connect();
        $product = $this->product();

        $this->structured($this->callConnectorTool('propose_product_texts', [
            'product_id' => $product->id,
            'name' => '<b>Kolo</b> <script>alert(1)</script>Pro',
            'description' => '<p onclick="x()">Text <a href="javascript:alert(1)">odkaz</a> <a href="https://example.com/a?b=1&c=2" target="_blank">web</a></p><script>alert(1)</script><img src=x onerror=alert(1)>',
        ]));

        $change = CataloguePendingChange::query()->sole();
        self::assertSame('Kolo Pro', $change->changes['name:cs']['to']);
        self::assertSame('<p>Text <a>odkaz</a> <a href="https://example.com/a?b=1&amp;c=2">web</a></p>', $change->changes['description:cs']['to']);
    }

    public function test_seo_texts_are_proposed_only_where_the_project_names_an_attribute_for_them(): void
    {
        $this->connect();
        $product = $this->product();

        $message = $this->refusal($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'seo_title' => 'SEO']));
        self::assertStringContainsString('not accepted: seo_title', $message);

        $this->seoTitleAttribute();
        $content = $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'language' => 'en', 'seo_title' => 'Road bike']));

        self::assertSame(['seo_title:en'], $content['proposed']);
        self::assertSame('meta_title', CataloguePendingChange::query()->sole()->changes['seo_title:en']['attribute']);
        self::assertNull(CataloguePendingChange::query()->sole()->changes['seo_title:en']['from']);
    }

    public function test_a_field_the_project_does_not_offer_is_not_in_the_input_schema(): void
    {
        $this->connect();
        config()->set('ai-connector-catalogue.fields.description', '');

        $tools = collect($this->connectorRequest('tools/list')->assertOk()->json('result.tools'))->keyBy('name');

        self::assertSame(['product_id', 'version', 'language', 'name'], array_keys($tools['propose_product_texts']['inputSchema']['properties']));
        self::assertNotContains('description', array_keys($tools['create_product_draft']['inputSchema']['properties']));
    }

    public function test_a_product_type_without_the_attribute_refuses_the_text(): void
    {
        $this->connect();
        $product = $this->product();
        $this->productType->mappedAttributes()->detach(Attribute::query()->where('handle', 'description')->firstOrFail()->id);

        self::assertStringContainsString('no translated text attribute description', $this->refusal($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'description' => 'X'])));
    }

    public function test_a_connection_that_may_only_read_cannot_propose(): void
    {
        $this->connect(ConnectorLevel::Read);
        $product = $this->product();

        self::assertStringContainsString('read only', $this->refusal($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'X'])));
        self::assertSame(0, CataloguePendingChange::query()->count());
    }

    public function test_the_audit_log_holds_no_text_of_the_proposal(): void
    {
        $this->connect();
        $product = $this->product();

        $this->structured($this->callConnectorTool('propose_product_texts', ['product_id' => $product->id, 'name' => 'A very private name']));

        $call = ConnectorToolCall::query()->where('tool', 'propose_product_texts')->sole();
        self::assertStringNotContainsString('private', json_encode($call->getAttributes(), JSON_THROW_ON_ERROR));
        self::assertSame(['product' => [$product->id], 'pending_change' => [CataloguePendingChange::query()->sole()->id]], $call->affected);
    }
}
