<?php

declare(strict_types=1);

namespace App\Infrastructure\Mcp\Tools\Catalogue;

use App\Application\Dto\Catalogue\ProductTypeSummary;
use App\Application\Dto\Catalogue\TaxClassSummary;
use App\Domain\AiConnector\ConnectorEffect;
use App\Domain\CQRS\Query\Catalogue\ListDraftOptionsQuery;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('list_product_types')]
#[Title('List product types and tax classes')]
#[Description('Lists the product types and the tax classes of the shop. A new product (create_product_draft) has to name one of each: nothing is guessed, ask the person when it is not clear which fits. For each product type it says which text fields (name, description, SEO texts) products of that type have.')]
final class ListProductTypesTool extends CatalogueTool
{
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function effect(): ConnectorEffect
    {
        return ConnectorEffect::Read;
    }

    protected function execute(Request $request, Authenticatable $user): Response|ResponseFactory
    {
        if (($refused = $this->refuseUnknownArguments($request, [])) instanceof Response) {
            return $refused;
        }

        $options = QueryBus::execute(new ListDraftOptionsQuery($user));

        return Response::structured([
            'product_types' => array_map(static fn (ProductTypeSummary $type): array => ['id' => $type->id, 'name' => $type->name, 'fields' => $type->fields], $options->productTypes),
            'tax_classes' => array_map(static fn (TaxClassSummary $taxClass): array => ['id' => $taxClass->id, 'name' => $taxClass->name, 'default' => $taxClass->isDefault], $options->taxClasses),
        ]);
    }
}
