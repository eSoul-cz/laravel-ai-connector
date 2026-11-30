<?php

declare(strict_types=1);

namespace App\Infrastructure\Mcp\Tools\Cms;

use App\Application\Dto\Cms\PendingRevision;
use App\Domain\AiConnector\ConnectorEffect;
use App\Domain\CQRS\Query\Cms\GetPageQuery;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('get_page')]
#[Title('Get a page')]
#[Description('Reads one page: title, address (slug), description, whether it is published, its blocks (type and data) and, when an earlier proposal of an assistant waits for a person to accept it, that pending revision with what it changes. The page shown is the live content; a pending revision is not live. Take the page id from list_pages.')]
final class GetPageTool extends CmsTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'page_id' => $schema->integer()->description('Id of the page, from list_pages.')->required(),
        ];
    }

    protected function effect(): ConnectorEffect
    {
        return ConnectorEffect::Read;
    }

    protected function execute(Request $request, Authenticatable $user): Response|ResponseFactory
    {
        if (($refused = $this->refuseUnknownArguments($request, ['page_id'])) instanceof Response) {
            return $refused;
        }

        $request->validate(['page_id' => ['required', 'integer', 'min:1']]);
        $page = QueryBus::execute(new GetPageQuery($request->integer('page_id')));

        if ($page === null) {
            return Response::error('There is no page with this id (or it is deleted). Use list_pages for the ids.');
        }

        $this->touched('page', $page->id);

        return Response::structured([
            'id' => $page->id,
            'title' => $page->title,
            'slug' => $page->slug,
            'description' => $page->description,
            'is_published' => $page->isPublished,
            'is_home' => $page->isHome,
            'updated_at' => $this->isoDate($page->updatedAt),
            'blocks' => $page->blocks,
            'pending_revision' => $page->pendingRevision instanceof PendingRevision ? [
                'revision_id' => $page->pendingRevision->revisionId,
                'title' => $page->pendingRevision->title,
                'slug' => $page->pendingRevision->slug,
                'description' => $page->pendingRevision->description,
                'blocks' => $page->pendingRevision->blocks,
                'changes' => $page->pendingRevision->changes,
                'proposed_by' => $page->pendingRevision->author,
                'proposed_at' => $this->isoDate($page->pendingRevision->proposedAt),
            ] : null,
        ]);
    }
}
