<?php

declare(strict_types=1);

namespace App\Infrastructure\Mcp\Tools\Catalogue;

use App\Application\Dto\Catalogue\CollectionSummary;
use App\Application\Dto\Catalogue\VariantSummary;
use App\Domain\AiConnector\ConnectorEffect;
use App\Domain\CQRS\Query\Catalogue\GetProductQuery;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('get_product')]
#[Title('Get a product')]
#[Description('Returns one product: status (draft or published), product type, the texts it has in every language (name, description and the SEO texts of the fields the product type has; `texts.<field>.<language code>`), its collections, its variants (id and SKU only: prices and stock are not available here) and the pending change that waits for a person, if there is one. `version` is what propose_product_texts and propose_product_collections need: send it back, and a proposal is refused if the product changed after you read it. Texts under `*` do not depend on the language and cannot be proposed here.')]
final class GetProductTool extends CatalogueTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'product_id' => $schema->integer()->description('Id of the product, from list_products.')->required(),
        ];
    }

    protected function effect(): ConnectorEffect
    {
        return ConnectorEffect::Read;
    }

    protected function execute(Request $request, Authenticatable $user): Response|ResponseFactory
    {
        if (($refused = $this->refuseUnknownArguments($request, ['product_id'])) instanceof Response) {
            return $refused;
        }

        $request->validate(['product_id' => ['required', 'integer', 'min:1']]);

        $product = QueryBus::execute(new GetProductQuery($user, $request->integer('product_id')));

        if ($product === null) {
            return Response::error('There is no product with this id (or it is deleted). Use list_products for the ids.');
        }

        $this->touched('product', $product->id);

        return Response::structured([
            'id' => $product->id,
            'status' => $product->status,
            'version' => $product->version,
            'product_type' => ['id' => $product->productTypeId, 'name' => $product->productTypeName],
            'default_language' => $product->defaultLanguage,
            'fields' => $product->fields,
            'texts' => (object) array_map(static fn (array $languages): object => (object) $languages, $product->texts),
            'collections' => array_map(static fn (CollectionSummary $collection): array => ['id' => $collection->id, 'name' => $collection->name], $product->collections),
            'variants' => array_map(static fn (VariantSummary $variant): array => ['id' => $variant->id, 'sku' => $variant->sku], $product->variants),
            'created_at' => $this->isoDate($product->createdAt),
            'updated_at' => $this->isoDate($product->updatedAt),
            'pending_change' => $product->pendingChange === null ? null : $this->pendingChange($product->pendingChange),
        ]);
    }
}
