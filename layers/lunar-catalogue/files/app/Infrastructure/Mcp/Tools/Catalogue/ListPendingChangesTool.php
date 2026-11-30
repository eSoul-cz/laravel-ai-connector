<?php

declare(strict_types=1);

namespace App\Infrastructure\Mcp\Tools\Catalogue;

use App\Application\Dto\Catalogue\PendingChangeView;
use App\Domain\AiConnector\ConnectorEffect;
use App\Domain\Catalogue\PendingChangeStatus;
use App\Domain\CQRS\Query\Catalogue\ListPendingChangesQuery;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('list_pending_changes')]
#[Title('List pending changes')]
#[Description('Lists the changes that assistants proposed for existing products, newest first, by default those that wait for a person (status pending); applied or discarded ones are listed with their status. Each says what changes per field and language, the value the assistant saw and the proposed one, who proposed it and who decided. A person applies or discards them in the admin panel: no tool does.')]
final class ListPendingChangesTool extends CatalogueTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->enum(['pending', 'applied', 'discarded'])->description('Only changes with this status (default pending).'),
            'limit' => $schema->integer()->description('How many changes to return, 1 to 50 and at most the limit of the connector (default: that limit).'),
            'offset' => $schema->integer()->description('How many changes to skip, to read the next page of a long list (default 0).'),
        ];
    }

    protected function effect(): ConnectorEffect
    {
        return ConnectorEffect::Read;
    }

    protected function execute(Request $request, Authenticatable $user): Response|ResponseFactory
    {
        if (($refused = $this->refuseUnknownArguments($request, ['status', 'limit', 'offset'])) instanceof Response) {
            return $refused;
        }

        $maximum = $this->maximumRecords();
        $request->validate([
            'status' => ['nullable', 'in:pending,applied,discarded'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:' . $maximum],
            'offset' => ['nullable', 'integer', 'min:0'],
        ]);
        $status = $request->get('status');

        $page = QueryBus::execute(new ListPendingChangesQuery(
            $user,
            PendingChangeStatus::tryFrom(is_string($status) ? $status : 'pending') ?? PendingChangeStatus::Pending,
            null,
            $request->integer('limit') ?: $maximum,
            $request->integer('offset'),
        ));

        $this->touched('pending_change', ...array_map(static fn (PendingChangeView $change): int => $change->id, $page->items));

        return Response::structured([
            'total' => $page->total,
            'offset' => $page->offset,
            'has_more' => $page->hasMore(),
            'pending_changes' => array_map(fn (PendingChangeView $change): array => $this->pendingChange($change), $page->items),
        ]);
    }
}
