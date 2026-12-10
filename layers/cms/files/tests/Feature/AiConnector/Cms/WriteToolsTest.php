<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector\Cms;

use App\Domain\AiConnector\ConnectorLevel;
use App\Domain\Cms\RevisionSource;
use App\Domain\Cms\RevisionStatus;
use App\Domain\CQRS\Command\Cms\ApprovePageRevisionCommand;
use App\Domain\CQRS\Command\Cms\ProposePageRevisionCommand;
use App\Domain\CQRS\Command\Cms\SavePageCommand;
use App\Infrastructure\Models\ConnectorToolCall;
use App\Infrastructure\Models\Page;
use App\Infrastructure\Models\PageRevision;
use App\Infrastructure\Models\User;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Tests\Support\PageFixtures;
use Tests\Support\Sites;

/** create_draft_page, propose_page_revision and restore_revision: what they write, what they never write, and what an assistant is told when the content is refused. */
final class WriteToolsTest extends CmsToolTestCase
{
    private const array BLOCKS = [
        ['type' => 'heading', 'data' => ['level' => '2', 'text' => 'Our services']],
        ['type' => 'text', 'data' => ['body' => "First paragraph.\n\nSecond paragraph."]],
    ];

    public function test_create_draft_page_makes_an_unpublished_page_written_by_the_assistant(): void
    {
        $admin = $this->connect(ConnectorLevel::Propose, 'Claude Desktop');
        Sites::main();

        $result = $this->structured($this->callConnectorTool('create_draft_page', [
            'title' => 'Services',
            'slug' => 'services',
            'description' => 'What we do',
            'blocks' => self::BLOCKS,
        ]));

        $page = Page::query()->findOrFail($result['page_id']);
        self::assertFalse($page->is_published);
        self::assertFalse($page->isHomeOfASite());
        self::assertFalse($page->noindex);
        self::assertSame(0, $page->sites->sole()->pivot->sort);
        self::assertSame('Services', $page->title);
        self::assertSame('What we do', $page->description);
        self::assertSame(self::BLOCKS, $page->blocks);
        self::assertFalse($result['is_published']);
        $revision = PageRevision::query()->findOrFail($result['revision_id']);
        self::assertSame(RevisionSource::Assistant, $revision->source);
        self::assertSame('Claude Desktop', $revision->assistant);
        self::assertSame("{$admin->name} via Claude Desktop", $revision->authorLabel());
        $call = ConnectorToolCall::query()->where('tool', 'create_draft_page')->firstOrFail();
        self::assertSame('propose', $call->effect->value);
        self::assertSame(['page' => [$page->id]], $call->affected);
    }

    public function test_create_draft_page_refuses_what_an_assistant_may_not_set_and_creates_nothing(): void
    {
        $this->connect();

        foreach (['is_published' => true, 'is_home' => true, 'noindex' => true, 'sort' => 1, 'og_image' => 'images/x.png'] as $argument => $value) {
            $message = $this->refusal($this->callConnectorTool('create_draft_page', ['title' => 'T', 'slug' => 't', 'blocks' => [], $argument => $value]));

            self::assertStringContainsString($argument, $message);
        }

        self::assertSame(0, Page::query()->count());
    }

    public function test_create_draft_page_tells_the_assistant_every_problem_and_saves_nothing(): void
    {
        $this->connect();
        PageFixtures::page('taken', 'Taken');

        $message = $this->refusal($this->callConnectorTool('create_draft_page', [
            'title' => str_repeat('a', 256),
            'slug' => 'taken',
            'blocks' => [['type' => 'video', 'data' => []], ['type' => 'text', 'data' => ['body' => str_repeat('a', 20001)]]],
        ]));

        self::assertStringContainsString('The title must be at most 255 characters.', $message);
        self::assertStringContainsString('"taken" is used by another page', $message);
        self::assertStringContainsString('unknown block type "video"', $message);
        self::assertStringContainsString('at most 20000 characters', $message);
        self::assertSame(1, Page::query()->count());
        $this->assertDatabaseHas('ai_connector_tool_calls', ['tool' => 'create_draft_page', 'status' => 'failed']);
    }

    public function test_create_draft_page_needs_a_title_a_slug_and_blocks(): void
    {
        $this->connect();

        self::assertStringContainsString('title', $this->refusal($this->callConnectorTool('create_draft_page', ['slug' => 't', 'blocks' => []])));
        self::assertStringContainsString('blocks', $this->refusal($this->callConnectorTool('create_draft_page', ['title' => 'T', 'slug' => 't'])));
        self::assertSame(0, Page::query()->count());
    }

    public function test_create_draft_page_accepts_an_empty_list_of_blocks(): void
    {
        $this->connect();

        $result = $this->structured($this->callConnectorTool('create_draft_page', ['title' => 'Empty', 'slug' => 'empty', 'blocks' => []]));

        self::assertSame([], Page::query()->findOrFail($result['page_id'])->blocks);
        self::assertStringContainsString('blocks', $this->refusal($this->callConnectorTool('create_draft_page', ['title' => 'T', 'slug' => 't', 'blocks' => null])));
        self::assertStringContainsString('blocks', $this->refusal($this->callConnectorTool('create_draft_page', ['title' => 'T', 'slug' => 't', 'blocks' => ['not a block']])));
    }

    public function test_propose_page_revision_is_a_pending_revision_and_the_page_is_not_written(): void
    {
        $admin = $this->connect();
        $page = PageFixtures::page('about', 'About');

        $result = $this->structured($this->callConnectorTool('propose_page_revision', [
            'page_id' => $page->id,
            'title' => 'About our company',
            'blocks' => self::BLOCKS,
        ]));

        self::assertTrue($result['pending']);
        $page->refresh();
        self::assertSame('About', $page->title, 'the page keeps its content until a person accepts');
        self::assertSame(PageFixtures::BLOCKS, $page->blocks);
        $revision = PageRevision::query()->findOrFail($result['revision_id']);
        self::assertSame(RevisionStatus::Pending, $revision->status);
        self::assertSame('About our company', $revision->title);
        self::assertSame(self::BLOCKS, $revision->blocks);
        self::assertSame("{$admin->name} via Claude", $revision->authorLabel());
        self::assertSame('about', $revision->slug, 'what is not proposed follows the live page');
        $call = ConnectorToolCall::query()->where('tool', 'propose_page_revision')->firstOrFail();
        self::assertSame(['page' => [$page->id], 'revision' => [$revision->id]], $call->affected);
    }

    public function test_a_later_proposal_continues_from_the_pending_one_and_a_person_accepts_it(): void
    {
        $this->connect();
        $page = PageFixtures::page('about', 'About');

        $first = $this->structured($this->callConnectorTool('propose_page_revision', ['page_id' => $page->id, 'title' => 'First']));
        $second = $this->structured($this->callConnectorTool('propose_page_revision', ['page_id' => $page->id, 'description' => 'Second']));

        self::assertSame($first['revision_id'], $second['revision_id'], 'a page has at most one pending revision');
        $pending = PageRevision::query()->findOrFail($second['revision_id']);
        self::assertSame('First', $pending->title);
        self::assertSame('Second', $pending->description);

        CommandBus::dispatch(new ApprovePageRevisionCommand($pending->id, User::factory()->create(), PageFixtures::hash($pending->id)));
        self::assertSame('First', $page->refresh()->title);
    }

    public function test_a_description_of_null_proposes_to_clear_it(): void
    {
        $this->connect();
        $page = PageFixtures::page('about', 'About');

        $result = $this->structured($this->callConnectorTool('propose_page_revision', ['page_id' => $page->id, 'description' => null]));

        self::assertNull(PageRevision::query()->findOrFail($result['revision_id'])->description);
        self::assertSame('About About', $page->refresh()->description);
    }

    public function test_a_proposal_equal_to_the_live_page_records_nothing(): void
    {
        $this->connect();
        $page = PageFixtures::page('about', 'About');

        $result = $this->structured($this->callConnectorTool('propose_page_revision', ['page_id' => $page->id, 'title' => 'About']));

        self::assertFalse($result['pending']);
        self::assertNull($result['revision_id']);
        self::assertSame(0, PageRevision::query()->where('status', 'pending')->count());
    }

    public function test_propose_page_revision_refuses_what_an_assistant_may_not_change(): void
    {
        $this->connect();
        $page = PageFixtures::page('about', 'About');

        foreach (['is_published' => false, 'is_home' => true, 'noindex' => true, 'sort' => 3, 'og_image' => 'images/x.png'] as $argument => $value) {
            self::assertStringContainsString($argument, $this->refusal($this->callConnectorTool('propose_page_revision', ['page_id' => $page->id, 'title' => 'X', $argument => $value])));
        }

        $moved = $this->refusal($this->callConnectorTool('propose_page_revision', ['page_id' => $page->id, 'slug' => 'about-us']));

        self::assertStringContainsString('slug of a published page', $moved);
        self::assertSame(0, PageRevision::query()->where('status', 'pending')->count());
        self::assertSame('about', $page->refresh()->slug);
    }

    public function test_propose_page_revision_may_change_the_slug_of_a_page_that_is_not_published(): void
    {
        $this->connect();
        $page = PageFixtures::page('draft', 'Draft', published: false);

        $result = $this->structured($this->callConnectorTool('propose_page_revision', ['page_id' => $page->id, 'slug' => 'new-draft']));

        self::assertSame('new-draft', PageRevision::query()->findOrFail($result['revision_id'])->slug);
        self::assertSame('draft', $page->refresh()->slug);
    }

    public function test_propose_page_revision_tells_the_assistant_the_problems_of_the_content(): void
    {
        $this->connect();
        $page = PageFixtures::page('about', 'About');
        PageFixtures::page('contact', 'Contact');

        $message = $this->refusal($this->callConnectorTool('propose_page_revision', [
            'page_id' => $page->id,
            'title' => str_repeat('a', 256),
            'blocks' => [['type' => 'image', 'data' => ['image' => '../.env', 'alt' => 'x']]],
        ]));

        self::assertStringContainsString('The title must be at most 255 characters.', $message);
        self::assertStringContainsString('path of an uploaded image', $message);
        self::assertSame(0, PageRevision::query()->where('status', 'pending')->count());
    }

    public function test_propose_page_revision_needs_an_existing_page_and_something_to_change(): void
    {
        $this->connect();
        $page = PageFixtures::page('about', 'About');
        $page->delete();

        self::assertStringContainsString('no page', $this->refusal($this->callConnectorTool('propose_page_revision', ['page_id' => 9999, 'title' => 'X'])));
        self::assertStringContainsString('no page', $this->refusal($this->callConnectorTool('propose_page_revision', ['page_id' => $page->id, 'title' => 'X'])));
        self::assertStringContainsString('Nothing to propose', $this->refusal($this->callConnectorTool('propose_page_revision', ['page_id' => PageFixtures::page('other', 'Other')->id])));
        self::assertSame(0, PageRevision::query()->where('status', 'pending')->count());
    }

    public function test_restore_revision_is_a_pending_revision_and_the_page_is_not_written(): void
    {
        $admin = $this->connect();
        $page = PageFixtures::page('about', 'Old title');
        $first = PageRevision::query()->where('page_id', $page->id)->firstOrFail();
        CommandBus::dispatch(new SavePageCommand($page->id, ['title' => 'New title', 'blocks' => []], RevisionSource::Admin, null));

        $result = $this->structured($this->callConnectorTool('restore_revision', ['revision_id' => $first->id]));

        self::assertTrue($result['pending']);
        $page->refresh();
        self::assertSame('New title', $page->title);
        self::assertSame([], $page->blocks);
        $pending = PageRevision::query()->findOrFail($result['revision_id']);
        self::assertSame(RevisionStatus::Pending, $pending->status);
        self::assertSame('Old title', $pending->title);
        self::assertSame(PageFixtures::BLOCKS, $pending->blocks);
        self::assertSame("{$admin->name} via Claude", $pending->authorLabel());
        $call = ConnectorToolCall::query()->where('tool', 'restore_revision')->firstOrFail();
        self::assertSame('propose', $call->effect->value);
    }

    public function test_restore_revision_refuses_a_revision_that_waits_a_deleted_page_and_one_that_does_not_exist(): void
    {
        $admin = $this->connect();
        $page = PageFixtures::page('about', 'About');
        $first = PageRevision::query()->where('page_id', $page->id)->firstOrFail();
        $proposed = CommandBus::dispatch(new ProposePageRevisionCommand($page->id, ['title' => 'Proposed'], $admin, 'Claude'));

        self::assertStringContainsString('accept or reject it', $this->refusal($this->callConnectorTool('restore_revision', ['revision_id' => $proposed->revisionId])));
        self::assertStringContainsString('no revision', $this->refusal($this->callConnectorTool('restore_revision', ['revision_id' => 99999])));

        $page->delete();

        self::assertStringContainsString('deleted', $this->refusal($this->callConnectorTool('restore_revision', ['revision_id' => $first->id])));
        self::assertTrue($page->refresh()->trashed());
    }

    public function test_restore_revision_does_not_move_the_slug_of_a_published_page(): void
    {
        $this->connect();
        $page = PageFixtures::page('about', 'About');
        $first = PageRevision::query()->where('page_id', $page->id)->firstOrFail();
        PageRevision::query()->whereKey($first->id)->update(['slug' => 'old-address']);

        $message = $this->refusal($this->callConnectorTool('restore_revision', ['revision_id' => $first->id]));

        self::assertStringContainsString('slug of a published page', $message);
        self::assertSame(0, PageRevision::query()->where('status', 'pending')->count());
    }

    public function test_a_refusal_is_in_english_whatever_the_language_of_the_application(): void
    {
        $this->connect();
        $page = PageFixtures::page('about', 'About');
        $first = PageRevision::query()->where('page_id', $page->id)->firstOrFail();
        PageRevision::query()->whereKey($first->id)->update(['slug' => 'old-address']);

        $this->beforeApplicationDestroyed(static fn () => app()->setLocale(config('app.locale')));
        app()->setLocale('cs');

        self::assertStringContainsString('slug of a published page', $this->refusal($this->callConnectorTool('restore_revision', ['revision_id' => $first->id])));
        self::assertStringContainsString('slug of a published page', $this->refusal($this->callConnectorTool('propose_page_revision', ['page_id' => $page->id, 'slug' => 'about-us'])));
        self::assertSame('cs', app()->getLocale(), 'the language of the application is restored after the tool rendered its answer');
    }
}
