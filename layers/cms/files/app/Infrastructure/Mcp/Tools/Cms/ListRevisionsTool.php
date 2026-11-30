<?php

declare(strict_types=1);

namespace App\Infrastructure\Mcp\Tools\Cms;

use App\Application\Dto\Cms\RevisionSummary;
use App\Domain\AiConnector\ConnectorEffect;
use App\Domain\CQRS\Query\Cms\ListPageRevisionsQuery;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('list_revisions')]
#[Title('List the revisions of a page')]
#[Description('Lists the newest revisions of a page, newest first: id, source (admin, assistant, system), status (applied, pending, rejected), who wrote it ("<user> via <assistant>" for an assistant), when, title, address and how many blocks it has. A pending revision waits for a person to accept it. Use restore_revision to propose going back to an applied or rejected one.')]
final class ListRevisionsTool extends CmsTool
{
    private const int DEFAULT_LIMIT = 10;

    public function schema(JsonSchema $schema): array
    {
        return [
            'page_id' => $schema->integer()->description('Id of the page, from list_pages.')->required(),
            'limit' => $schema->integer()->description('How many revisions to return, newest first (default ' . self::DEFAULT_LIMIT . ', at most the limit of the connector).'),
        ];
    }

    protected function effect(): ConnectorEffect
    {
        return ConnectorEffect::Read;
    }

    protected function execute(Request $request, Authenticatable $user): Response|ResponseFactory
    {
        if (($refused = $this->refuseUnknownArguments($request, ['page_id', 'limit'])) instanceof Response) {
            return $refused;
        }

        $maximum = config()->integer('ai-connector.limits.max_records_per_call');
        $request->validate([
            'page_id' => ['required', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:' . $maximum],
        ]);
        $pageId = $request->integer('page_id');
        // `integer()` turns an explicit null into 0 (below the minimum): null, like a missing key, means the default.
        $limit = $request->integer('limit') ?: min(self::DEFAULT_LIMIT, $maximum);

        $revisions = QueryBus::execute(new ListPageRevisionsQuery($pageId, $limit));

        if ($revisions === null) {
            return Response::error('There is no page with this id (or it is deleted). Use list_pages for the ids.');
        }

        $this->touched('page', $pageId);
        $this->touched('revision', ...array_map(static fn (RevisionSummary $revision): int => $revision->id, $revisions));

        return Response::structured([
            'page_id' => $pageId,
            'revisions' => array_map(fn (RevisionSummary $revision): array => [
                'revision_id' => $revision->id,
                'source' => $revision->source->value,
                'status' => $revision->status->value,
                'author' => $revision->author,
                'created_at' => $this->isoDate($revision->createdAt),
                'title' => $revision->title,
                'slug' => $revision->slug,
                'is_published' => $revision->isPublished,
                'block_count' => $revision->blockCount,
            ], $revisions),
        ]);
    }
}
