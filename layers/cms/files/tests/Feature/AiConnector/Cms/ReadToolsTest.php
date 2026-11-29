<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector\Cms;

use App\Domain\AiConnector\ConnectorLevel;
use App\Domain\CQRS\Command\Cms\CreateDraftPageCommand;
use App\Domain\CQRS\Command\Cms\ProposePageRevisionCommand;
use App\Domain\CQRS\Query\Cms\ListBlockTypesQuery;
use App\Infrastructure\Models\ConnectorToolCall;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\PageRevision;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Tests\Support\PageFixtures;

/** list_pages, get_page, list_block_types and list_revisions: a connection that may only read can call them, and they change nothing. */
final class ReadToolsTest extends CmsToolTestCase
{
    public function test_list_pages_shows_the_pages_that_are_not_deleted_with_their_state_and_no_content(): void
    {
        $admin = $this->connect(ConnectorLevel::Read);
        $about = PageFixtures::page('about', 'About us');
        PageFixtures::page('gone', 'Gone')->delete();
        CommandBus::dispatch(new CreateDraftPageCommand('Draft', 'draft', null, [], $admin));
        CommandBus::dispatch(new ProposePageRevisionCommand($about->id, ['title' => 'Proposed title'], $admin, 'Claude'));

        $result = $this->structured($this->callConnectorTool('list_pages'));

        self::assertSame(2, $result['total']);
        self::assertFalse($result['has_more']);
        $pages = collect($result['pages'])->keyBy('slug');
        self::assertSame(['about', 'draft'], $pages->keys()->all());
        self::assertSame('About us', $pages['about']['title'], 'the live title, not the proposed one');
        self::assertTrue($pages['about']['is_published']);
        self::assertTrue($pages['about']['has_pending_revision']);
        self::assertFalse($pages['draft']['is_published']);
        self::assertFalse($pages['draft']['has_pending_revision']);
        self::assertArrayNotHasKey('blocks', $pages['about']);
        $this->assertDatabaseHas('ai_connector_tool_calls', ['tool' => 'list_pages', 'effect' => 'read', 'status' => 'succeeded']);
    }

    public function test_list_pages_stops_at_the_limit_of_records_per_call_and_pages_through_the_rest(): void
    {
        config()->set('ai-connector.limits.max_records_per_call', 2);
        $this->connect(ConnectorLevel::Read);

        foreach (['a', 'b', 'c'] as $slug) {
            PageFixtures::page($slug, strtoupper($slug));
        }

        $first = $this->structured($this->callConnectorTool('list_pages'));
        $second = $this->structured($this->callConnectorTool('list_pages', ['offset' => 2]));

        self::assertSame(['a', 'b'], array_column($first['pages'], 'slug'));
        self::assertTrue($first['has_more']);
        self::assertSame(3, $first['total']);
        self::assertSame(['c'], array_column($second['pages'], 'slug'));
        self::assertFalse($second['has_more']);
        self::assertStringContainsString('2', $this->refusal($this->callConnectorTool('list_pages', ['limit' => 3])));
    }

    public function test_get_page_returns_the_live_content_and_the_pending_revision_apart(): void
    {
        $admin = $this->connect(ConnectorLevel::Read);
        $page = PageFixtures::page('about', 'About');
        $newBlocks = [['type' => 'text', 'data' => ['body' => 'Proposed body']]];
        CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'New about', 'blocks' => $newBlocks], $admin, 'Claude'));

        $result = $this->structured($this->callConnectorTool('get_page', ['page_id' => $page->id]));

        self::assertSame('About', $result['title']);
        self::assertSame('about', $result['slug']);
        self::assertSame(PageFixtures::BLOCKS, $result['blocks']);
        self::assertTrue($result['is_published']);
        self::assertIsArray($result['pending_revision']);
        self::assertSame('New about', $result['pending_revision']['title']);
        self::assertSame($newBlocks, $result['pending_revision']['blocks']);
        self::assertSame('Jana Nováková via Claude', $result['pending_revision']['proposed_by']);
        self::assertArrayNotHasKey('content_hash', $result['pending_revision']);
        $call = ConnectorToolCall::query()->where('tool', 'get_page')->firstOrFail();
        self::assertSame(['page' => [$page->id]], $call->affected);
    }

    public function test_get_page_of_a_page_that_does_not_exist_or_is_deleted_is_an_error(): void
    {
        $this->connect(ConnectorLevel::Read);
        $gone = PageFixtures::page('gone', 'Gone');
        $gone->delete();

        self::assertStringContainsString('no page', $this->refusal($this->callConnectorTool('get_page', ['page_id' => 9999])));
        self::assertStringContainsString('no page', $this->refusal($this->callConnectorTool('get_page', ['page_id' => $gone->id])));
        self::assertStringContainsString('page id', $this->refusal($this->callConnectorTool('get_page')));
    }

    public function test_list_block_types_is_the_block_catalogue(): void
    {
        $this->connect(ConnectorLevel::Read);

        $result = $this->structured($this->callConnectorTool('list_block_types'));

        self::assertSame(QueryBus::execute(new ListBlockTypesQuery())->describe(), $result['block_types']);
        self::assertContains('text', array_column($result['block_types'], 'type'));
    }

    public function test_list_revisions_lists_the_newest_first_with_their_source_and_status(): void
    {
        $admin = $this->connect(ConnectorLevel::Read);
        $page = PageFixtures::page('about', 'About');
        CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'Proposed'], $admin, 'Claude'));
        $pending = PageRevision::query()->where('page_id', $page->id)->where('status', 'pending')->firstOrFail();

        $result = $this->structured($this->callConnectorTool('list_revisions', ['page_id' => $page->id]));

        self::assertSame($page->id, $result['page_id']);
        self::assertCount(2, $result['revisions']);
        [$newest, $oldest] = $result['revisions'];
        self::assertSame($pending->id, $newest['revision_id']);
        self::assertSame('pending', $newest['status']);
        self::assertSame('assistant', $newest['source']);
        self::assertSame('Jana Nováková via Claude', $newest['author']);
        self::assertSame('Proposed', $newest['title']);
        self::assertSame('applied', $oldest['status']);
        self::assertSame('admin', $oldest['source']);
        self::assertCount(1, $this->structured($this->callConnectorTool('list_revisions', ['page_id' => $page->id, 'limit' => 1]))['revisions']);
    }

    public function test_a_limit_of_null_is_the_default_limit(): void
    {
        config()->set('ai-connector.limits.max_records_per_call', 2);
        $admin = $this->connect(ConnectorLevel::Read);
        $page = PageFixtures::page('about', 'About');
        PageFixtures::page('contact', 'Contact');
        CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'Proposed'], $admin, 'Claude'));

        $pages = $this->structured($this->callConnectorTool('list_pages', ['limit' => null]));
        $revisions = $this->structured($this->callConnectorTool('list_revisions', ['page_id' => $page->id, 'limit' => null]));

        self::assertSame(['about', 'contact'], array_column($pages['pages'], 'slug'));
        self::assertFalse($pages['has_more']);
        self::assertCount(2, $revisions['revisions']);
    }

    public function test_list_revisions_of_a_page_that_does_not_exist_is_an_error(): void
    {
        $this->connect(ConnectorLevel::Read);

        self::assertStringContainsString('no page', $this->refusal($this->callConnectorTool('list_revisions', ['page_id' => 9999])));
    }

    public function test_the_read_tools_change_nothing(): void
    {
        $this->connect(ConnectorLevel::Read);
        $page = PageFixtures::page('about', 'About');
        $revisions = PageRevision::query()->count();

        foreach (['list_pages' => [], 'get_page' => ['page_id' => $page->id], 'list_block_types' => [], 'list_revisions' => ['page_id' => $page->id]] as $tool => $arguments) {
            $this->structured($this->callConnectorTool($tool, $arguments));
        }

        self::assertSame($revisions, PageRevision::query()->count());
        self::assertSame(1, Page::query()->count());
    }
}
