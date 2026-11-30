<?php

declare(strict_types=1);

namespace App\Infrastructure\Mcp\Tools\Cms;

use App\Domain\AiConnector\ConnectorEffect;
use App\Domain\Cms\InvalidPageContent;
use App\Domain\Cms\PageLimits;
use App\Domain\CQRS\Command\Cms\ProposePageRevisionCommand;
use App\Domain\CQRS\Query\Cms\GetPageQuery;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('propose_page_revision')]
#[Title('Propose a change of a page')]
#[Description('Proposes a change of an existing page: title, address (slug), description and blocks, any of them. The change is stored as one pending revision that a person accepts or rejects in the admin; the live page and the site stay as they are, whether the page is published or not. A later proposal continues from the pending one; send only what changes, and send all the blocks of the page when you change them. The slug of a published page or of the home page cannot be changed. Everything else about a page (published, home page, noindex, order) is not accepted. Every problem is reported, with nothing saved.')]
final class ProposePageRevisionTool extends CmsTool
{
    private const array CHANGES = ['title', 'slug', 'description', 'blocks'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'page_id' => $schema->integer()->description('Id of the page, from list_pages.')->required(),
            'title' => $schema->string()->description('New title, at most ' . PageLimits::TITLE . ' characters.'),
            'slug' => $schema->string()->description('New address: a-z, 0-9 and single hyphens, at most ' . PageLimits::SLUG . ' characters; only for a page that is not published.'),
            'description' => $schema->string()->description('New description for search engines, at most ' . PageLimits::DESCRIPTION . ' characters; null clears it.')->nullable(),
            'blocks' => $schema->array()->description('The new content of the page, all of it: a list of {type, data} blocks (see list_block_types; get_page shows the current ones).'),
        ];
    }

    protected function effect(): ConnectorEffect
    {
        return ConnectorEffect::Propose;
    }

    protected function execute(Request $request, Authenticatable $user): Response|ResponseFactory
    {
        if (($refused = $this->refuseUnknownArguments($request, ['page_id', ...self::CHANGES])) instanceof Response) {
            return $refused;
        }

        $request->validate([
            'page_id' => ['required', 'integer', 'min:1'],
            'title' => ['sometimes', 'string'],
            'slug' => ['sometimes', 'string'],
            'description' => ['sometimes', 'nullable', 'string'],
            'blocks' => ['sometimes', 'array'],
            'blocks.*' => ['array'],
        ]);
        $changes = [];

        foreach (self::CHANGES as $key) {
            if ( ! array_key_exists($key, $request->all())) {
                continue;
            }

            $changes[$key] = match ($key) {
                'blocks' => $this->blocks($request->get('blocks')),
                'description' => $request->get('description') === null ? null : $request->string('description')->toString(),
                default => $request->string($key)->toString(),
            };
        }

        if ($changes === []) {
            return Response::error('Nothing to propose: send at least one of ' . implode(', ', self::CHANGES) . '.');
        }

        $pageId = $request->integer('page_id');

        if (QueryBus::execute(new GetPageQuery($pageId)) === null) {
            return Response::error('There is no page with this id (or it is deleted). Use list_pages for the ids.');
        }

        try {
            $saved = CommandBus::dispatch(new ProposePageRevisionCommand($pageId, $changes, $this->author($user), $this->assistantName($user)));
        } catch (InvalidPageContent $invalid) {
            return $this->refusedContent($invalid);
        }

        $this->touched('page', $saved->pageId);

        if ($saved->revisionId !== null) {
            $this->touched('revision', $saved->revisionId);
        }

        return Response::structured([
            'page_id' => $saved->pageId,
            'revision_id' => $saved->revisionId,
            'pending' => $saved->pending,
            'note' => $saved->pending
                ? 'Proposed. The live page is unchanged: a person accepts or rejects the change in the admin.'
                : 'No change: the page already has this content, so nothing was recorded (an earlier pending proposal that this makes pointless was withdrawn).',
        ]);
    }
}
