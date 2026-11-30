<?php

declare(strict_types=1);

namespace App\Infrastructure\Mcp\Tools\Catalogue;

use App\Application\Dto\Catalogue\ProductSummary;
use App\Domain\AiConnector\ConnectorEffect;
use App\Domain\CQRS\Query\Catalogue\ListProductsQuery;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('list_products')]
#[Title('List products')]
#[Description('Lists the products of the shop that are not deleted, most recently changed first: id, name (in the default language), status (draft or published), product type, SKUs and whether a proposed change waits for a person. Search matches a text in the names and descriptions or a SKU; status filters. A long list is read with limit and offset. Use get_product for the texts of every language, the collections and the variants of one product.')]
final class ListProductsTool extends CatalogueTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'search' => $schema->string()->description('A text to look for in the names and descriptions of the products or in a SKU.'),
            'status' => $schema->string()->enum(['draft', 'published'])->description('Only products with this status.'),
            'limit' => $schema->integer()->description('How many products to return, 1 to 50 and at most the limit of the connector (default: that limit).'),
            'offset' => $schema->integer()->description('How many products to skip, to read the next page of a long list (default 0).'),
        ];
    }

    protected function effect(): ConnectorEffect
    {
        return ConnectorEffect::Read;
    }

    protected function execute(Request $request, Authenticatable $user): Response|ResponseFactory
    {
        if (($refused = $this->refuseUnknownArguments($request, ['search', 'status', 'limit', 'offset'])) instanceof Response) {
            return $refused;
        }

        $maximum = $this->maximumRecords();
        $request->validate([
            'search' => ['nullable', 'string', 'max:200'],
            'status' => ['nullable', 'in:draft,published'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:' . $maximum],
            'offset' => ['nullable', 'integer', 'min:0'],
        ]);
        $offset = $request->integer('offset');
        $search = $request->get('search');
        $status = $request->get('status');

        $page = QueryBus::execute(new ListProductsQuery(
            $user,
            is_string($search) ? $search : null,
            is_string($status) ? $status : null,
            // `integer()` turns an explicit null into 0, which is no limit: null, like a missing key, means the maximum.
            $request->integer('limit') ?: $maximum,
            $offset,
        ));

        $this->touched('product', ...array_map(static fn (ProductSummary $product): int => $product->id, $page->items));

        return Response::structured([
            'total' => $page->total,
            'offset' => $page->offset,
            'has_more' => $page->hasMore(),
            'products' => array_map(fn (ProductSummary $product): array => [
                'id' => $product->id,
                'name' => $product->name,
                'status' => $product->status,
                'product_type_id' => $product->productTypeId,
                'skus' => $product->skus,
                'updated_at' => $this->isoDate($product->updatedAt),
                'has_pending_change' => $product->hasPendingChange,
            ], $page->items),
        ]);
    }
}
