<?php

declare(strict_types=1);

namespace App\Infrastructure\Mcp\Tools\Catalogue;

use App\Application\Dto\Catalogue\CollectionSummary;
use App\Domain\AiConnector\ConnectorEffect;
use App\Domain\CQRS\Query\Catalogue\ListCollectionsQuery;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('list_collections')]
#[Title('List collections')]
#[Description('Lists the collections (the categories) of the shop: id, name (in the default language), the id of the parent collection and the group. Search matches a text in the names. A long list is read with limit and offset. The ids are what propose_product_collections and create_product_draft take.')]
final class ListCollectionsTool extends CatalogueTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'search' => $schema->string()->description('A text to look for in the names of the collections.'),
            'limit' => $schema->integer()->description('How many collections to return, 1 to 50 and at most the limit of the connector (default: that limit).'),
            'offset' => $schema->integer()->description('How many collections to skip, to read the next page of a long list (default 0).'),
        ];
    }

    protected function effect(): ConnectorEffect
    {
        return ConnectorEffect::Read;
    }

    protected function execute(Request $request, Authenticatable $user): Response|ResponseFactory
    {
        if (($refused = $this->refuseUnknownArguments($request, ['search', 'limit', 'offset'])) instanceof Response) {
            return $refused;
        }

        $maximum = $this->maximumRecords();
        $request->validate([
            'search' => ['nullable', 'string', 'max:200'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:' . $maximum],
            'offset' => ['nullable', 'integer', 'min:0'],
        ]);
        $search = $request->get('search');

        $page = QueryBus::execute(new ListCollectionsQuery($user, is_string($search) ? $search : null, $request->integer('limit') ?: $maximum, $request->integer('offset')));

        $this->touched('collection', ...array_map(static fn (CollectionSummary $collection): int => $collection->id, $page->items));

        return Response::structured([
            'total' => $page->total,
            'offset' => $page->offset,
            'has_more' => $page->hasMore(),
            'collections' => array_map(static fn (CollectionSummary $collection): array => [
                'id' => $collection->id,
                'name' => $collection->name,
                'parent_id' => $collection->parentId,
                'group' => $collection->group,
            ], $page->items),
        ]);
    }
}
