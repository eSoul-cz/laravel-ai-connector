<?php

declare(strict_types=1);

namespace App\Infrastructure\Mcp\Tools\Cms;

use App\Domain\AiConnector\ConnectorEffect;
use App\Domain\Cms\InvalidPageContent;
use App\Domain\Cms\PageLimits;
use App\Domain\CQRS\Command\Cms\CreateDraftPageCommand;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('create_draft_page')]
#[Title('Create a draft page')]
#[Description('Creates a new page as an unpublished draft: it is never published and never the home page; a person reviews and publishes it in the admin. Nothing of an existing page is touched. The address (slug) must be unused. Blocks follow list_block_types; the text limits are checked and every problem is reported, with nothing saved.')]
final class CreateDraftPageTool extends CmsTool
{
    private const array ARGUMENTS = ['title', 'slug', 'description', 'blocks'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'title' => $schema->string()->description('Page title, at most ' . PageLimits::TITLE . ' characters.')->required(),
            'slug' => $schema->string()->description('Address of the page: a-z, 0-9 and single hyphens, at most ' . PageLimits::SLUG . ' characters; must be unused, also by a deleted page.')->required(),
            'description' => $schema->string()->description('Description for search engines, at most ' . PageLimits::DESCRIPTION . ' characters.')->nullable(),
            'blocks' => $schema->array()->description('The content of the page, in order: a list of {type, data} blocks (see list_block_types).')->required(),
        ];
    }

    protected function effect(): ConnectorEffect
    {
        return ConnectorEffect::Propose;
    }

    protected function execute(Request $request, Authenticatable $user): Response|ResponseFactory
    {
        if (($refused = $this->refuseUnknownArguments($request, self::ARGUMENTS)) instanceof Response) {
            return $refused;
        }

        $request->validate([
            'title' => ['required', 'string'],
            'slug' => ['required', 'string'],
            'description' => ['nullable', 'string'],
            'blocks' => ['present', 'array'],
            'blocks.*' => ['array'],
        ]);

        try {
            $saved = CommandBus::dispatch(new CreateDraftPageCommand(
                $request->string('title')->toString(),
                $request->string('slug')->toString(),
                $request->get('description') === null ? null : $request->string('description')->toString(),
                $this->blocks($request->get('blocks')),
                $this->author($user),
                $this->assistantName($user),
            ));
        } catch (InvalidPageContent $invalid) {
            return $this->refusedContent($invalid);
        }

        $this->touched('page', $saved->pageId);

        return Response::structured([
            'page_id' => $saved->pageId,
            'revision_id' => $saved->revisionId,
            'is_published' => false,
            'note' => 'Saved as an unpublished draft. It is not on the site: a person reviews it in the admin and publishes it.',
        ]);
    }
}
