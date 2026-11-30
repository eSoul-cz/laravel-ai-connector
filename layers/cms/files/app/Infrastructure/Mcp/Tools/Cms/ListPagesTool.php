<?php

declare(strict_types=1);

namespace App\Infrastructure\Mcp\Tools\Cms;

use App\Application\Dto\Cms\PageSummary;
use App\Domain\AiConnector\ConnectorEffect;
use App\Domain\CQRS\Query\Cms\ListPagesQuery;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('list_pages')]
#[Title('List pages')]
#[Description('Lists the pages of the site that are not deleted, drafts included, in the order of the admin: id, title, address (slug), whether it is published, whether it is the home page, when it changed and whether a proposed change waits for a person to accept it. A page of a long list is read with limit and offset. Use get_page for the content of one page.')]
final class ListPagesTool extends CmsTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'limit' => $schema->integer()->description('How many pages to return, at most the limit of the connector (default: that limit).'),
            'offset' => $schema->integer()->description('How many pages to skip, to read the next page of a long list (default 0).'),
        ];
    }

    protected function effect(): ConnectorEffect
    {
        return ConnectorEffect::Read;
    }

    protected function execute(Request $request, Authenticatable $user): Response|ResponseFactory
    {
        if (($refused = $this->refuseUnknownArguments($request, ['limit', 'offset'])) instanceof Response) {
            return $refused;
        }

        $maximum = config()->integer('ai-connector.limits.max_records_per_call');
        $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:' . $maximum],
            'offset' => ['nullable', 'integer', 'min:0'],
        ]);
        // `integer()` turns an explicit null into 0, which is no limit: null, like a missing key, means the maximum.
        $limit = $request->integer('limit') ?: $maximum;
        $offset = $request->integer('offset');

        $pages = QueryBus::execute(new ListPagesQuery());
        $shown = array_slice($pages, $offset, $limit);

        $this->touched('page', ...array_map(static fn (PageSummary $page): int => $page->id, $shown));

        return Response::structured([
            'total' => count($pages),
            'offset' => $offset,
            'has_more' => $offset + count($shown) < count($pages),
            'pages' => array_map(fn (PageSummary $page): array => [
                'id' => $page->id,
                'title' => $page->title,
                'slug' => $page->slug,
                'is_published' => $page->isPublished,
                'is_home' => $page->isHome,
                'updated_at' => $this->isoDate($page->updatedAt),
                'has_pending_revision' => $page->hasPendingRevision,
            ], $shown),
        ]);
    }
}
