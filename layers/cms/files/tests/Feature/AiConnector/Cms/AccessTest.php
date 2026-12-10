<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector\Cms;

use App\Application\Contract\Cms\PublicMediaStore;
use App\Domain\AiConnector\ConnectorLevel;
use App\Domain\CQRS\Query\Cms\ExportContentQuery;
use App\Domain\CQRS\Query\Cms\ListBlockTypesQuery;
use App\Infrastructure\Models\ConnectorToolCall;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\PageRevision;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PageFixtures;
use Tests\Support\Sites;

/** Who may call the content tools, which tools exist and what they promise the assistant. */
final class AccessTest extends CmsToolTestCase
{
    private const array READ = ['list_pages', 'get_page', 'list_block_types', 'list_revisions'];

    private const array PROPOSE = ['create_draft_page', 'propose_page_revision', 'restore_revision'];

    /** @return array<string, array{0: string, 1: array<string, mixed>}> */
    public static function proposeCalls(): array
    {
        return [
            'create_draft_page' => ['create_draft_page', ['title' => 'Draft', 'slug' => 'draft', 'blocks' => []]],
            'propose_page_revision' => ['propose_page_revision', ['page_id' => 1, 'title' => 'Proposed']],
            'restore_revision' => ['restore_revision', ['revision_id' => 1]],
        ];
    }

    /** @param  array<string, mixed>  $arguments */
    #[DataProvider('proposeCalls')]
    public function test_a_connection_that_may_only_read_is_refused_by_every_tool_that_proposes(string $tool, array $arguments): void
    {
        $this->connect(ConnectorLevel::Read);
        PageFixtures::page('about', 'About');

        $message = $this->refusal($this->callConnectorTool($tool, $arguments));

        self::assertStringContainsString('read only', $message);
        $this->assertDatabaseHas('ai_connector_tool_calls', ['tool' => $tool, 'status' => 'denied', 'detail' => 'read_only']);
        self::assertSame(1, Page::query()->count(), 'nothing was created');
        self::assertSame(0, PageRevision::query()->where('status', 'pending')->count(), 'nothing was proposed');
    }

    public function test_a_connection_that_may_only_read_can_call_every_read_tool(): void
    {
        $this->connect(ConnectorLevel::Read);
        $page = PageFixtures::page('about', 'About');
        $arguments = ['list_pages' => [], 'get_page' => ['page_id' => $page->id], 'list_block_types' => [], 'list_revisions' => ['page_id' => $page->id]];

        foreach (self::READ as $tool) {
            $this->structured($this->callConnectorTool($tool, $arguments[$tool]));
            $this->assertDatabaseHas('ai_connector_tool_calls', ['tool' => $tool, 'effect' => 'read', 'status' => 'succeeded']);
        }
    }

    public function test_a_user_who_is_no_longer_an_admin_is_refused_by_the_content_tools(): void
    {
        $admin = $this->connect(ConnectorLevel::Propose);
        $admin->forceFill(['is_admin' => false])->save();

        $message = $this->refusal($this->callConnectorTool('create_draft_page', ['title' => 'Draft', 'slug' => 'draft', 'blocks' => []]));

        self::assertNotSame('', $message);
        self::assertSame(0, Page::query()->count());
        $this->assertDatabaseHas('ai_connector_tool_calls', ['tool' => 'create_draft_page', 'status' => 'denied', 'detail' => 'not_permitted']);
    }

    public function test_the_server_offers_the_content_tools_and_no_tool_that_publishes_deletes_or_reads_forms(): void
    {
        $this->connect();

        $tools = collect($this->connectorRequest('tools/list')->assertOk()->json('result.tools'))->keyBy('name');

        self::assertEqualsCanonicalizing(['whoami', ...self::READ, ...self::PROPOSE], $tools->keys()->all());

        foreach ($tools->keys() as $name) {
            self::assertDoesNotMatchRegularExpression('/publish|delete|remove|approve|accept|reject|setting|submission|form|upload|image|build/i', (string) $name, "{$name} must not exist");
        }

        foreach (self::READ as $name) {
            self::assertTrue($tools[$name]['annotations']['readOnlyHint'], $name);
        }

        foreach (self::PROPOSE as $name) {
            self::assertFalse($tools[$name]['annotations']['readOnlyHint'], $name);
        }

        foreach ($tools as $name => $tool) {
            self::assertFalse($tool['annotations']['destructiveHint'], $name);
            self::assertFalse($tool['annotations']['openWorldHint'], $name);
            self::assertNotSame('', $tool['description']);
        }
    }

    public function test_the_input_schemas_take_the_blocks_from_the_catalogue_and_have_no_field_to_publish_with(): void
    {
        $this->connect();

        $tools = collect($this->connectorRequest('tools/list')->assertOk()->json('result.tools'))->keyBy('name');
        $schema = QueryBus::execute(new ListBlockTypesQuery())->blocksJsonSchema();

        foreach (['create_draft_page', 'propose_page_revision'] as $name) {
            $blocks = $tools[$name]['inputSchema']['properties']['blocks'];

            self::assertSame($schema['items'], $blocks['items'], $name);
            self::assertSame('array', $blocks['type']);
            self::assertNotEmpty($blocks['description']);
            self::assertSame([], array_values(array_intersect(['is_published', 'is_home', 'sort', 'noindex', 'og_image', 'id'], array_keys($tools[$name]['inputSchema']['properties']))), $name);
        }

        self::assertContains('title', $tools['create_draft_page']['inputSchema']['required']);
        self::assertContains('page_id', $tools['propose_page_revision']['inputSchema']['required']);
    }

    public function test_drafts_and_pending_revisions_never_reach_the_content_export(): void
    {
        Storage::fake(PublicMediaStore::MEDIA_DISK);
        $this->connect();
        $page = PageFixtures::page('about', 'About');
        $this->travelTo('2026-11-29 08:00:00');
        $before = json_encode(QueryBus::execute(new ExportContentQuery(Sites::main()->id))->payload, JSON_THROW_ON_ERROR);

        $this->structured($this->callConnectorTool('propose_page_revision', ['page_id' => $page->id, 'title' => 'Proposed title', 'blocks' => [['type' => 'text', 'data' => ['body' => 'Proposed body']]]]));
        $this->structured($this->callConnectorTool('create_draft_page', ['title' => 'Draft title', 'slug' => 'draft', 'blocks' => [['type' => 'text', 'data' => ['body' => 'Draft body']]]]));

        $after = json_encode(QueryBus::execute(new ExportContentQuery(Sites::main()->id))->payload, JSON_THROW_ON_ERROR);

        self::assertSame($before, $after);
        self::assertStringNotContainsString('Proposed', $after);
        self::assertStringNotContainsString('Draft title', $after);
    }

    public function test_the_audit_log_of_a_content_call_holds_no_page_text(): void
    {
        $this->connect();

        $this->structured($this->callConnectorTool('create_draft_page', ['title' => 'A very private title', 'slug' => 'private', 'blocks' => [['type' => 'text', 'data' => ['body' => 'A very private text']]]]));

        $call = ConnectorToolCall::query()->where('tool', 'create_draft_page')->firstOrFail();

        self::assertStringNotContainsString('private', json_encode($call->getAttributes(), JSON_THROW_ON_ERROR));
    }
}
