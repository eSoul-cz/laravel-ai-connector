<?php

declare(strict_types=1);

namespace App\Infrastructure\Mcp\Tools\Catalogue;

use App\Domain\AiConnector\ConnectorEffect;
use App\Domain\Catalogue\InvalidCatalogueChange;
use App\Domain\CQRS\Command\Catalogue\ProposeProductCollectionsCommand;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('propose_product_collections')]
#[Title('Propose the collections of a product')]
#[Description('Proposes the collections an existing product belongs to, as the complete list (get_product shows the current ones; an empty list takes the product out of every collection). The change is stored in the pending change of the product; the shop is unchanged until a person applies it in the admin panel. A later proposal replaces the earlier list.')]
final class ProposeProductCollectionsTool extends CatalogueTool
{
    private const int MOST_COLLECTIONS = 100;

    public function schema(JsonSchema $schema): array
    {
        return [
            'product_id' => $schema->integer()->description('Id of the product, from list_products.')->required(),
            'collection_ids' => $schema->array()->items($schema->integer())->description('Ids of all the collections the product should belong to, from list_collections: at most ' . self::MOST_COLLECTIONS . '.')->required(),
        ];
    }

    protected function effect(): ConnectorEffect
    {
        return ConnectorEffect::Propose;
    }

    protected function execute(Request $request, Authenticatable $user): Response|ResponseFactory
    {
        if (($refused = $this->refuseUnknownArguments($request, ['product_id', 'collection_ids'])) instanceof Response) {
            return $refused;
        }

        $request->validate([
            'product_id' => ['required', 'integer', 'min:1'],
            'collection_ids' => ['present', 'array', 'max:' . self::MOST_COLLECTIONS],
            'collection_ids.*' => ['integer', 'min:1'],
        ]);
        $ids = array_values(array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, (array) $request->get('collection_ids')));

        try {
            $result = CommandBus::dispatch(new ProposeProductCollectionsCommand($user, $this->assistantName($user), $request->integer('product_id'), $ids));
        } catch (InvalidCatalogueChange $invalid) {
            return $this->refusedProposal($invalid);
        }

        $this->touched('product', $result->productId);

        if ($result->changeId !== null) {
            $this->touched('pending_change', $result->changeId);
        }

        return Response::structured([
            'product_id' => $result->productId,
            'pending_change_id' => $result->changeId,
            'proposed' => $result->proposed,
            'unchanged' => $result->unchanged,
            'note' => $result->proposed === []
                ? 'No change: the product already belongs to exactly these collections, so nothing was recorded (an earlier proposal of the collections that this makes pointless was withdrawn).'
                : 'Proposed. The shop is unchanged: a person applies the change in the admin panel.',
        ]);
    }
}
