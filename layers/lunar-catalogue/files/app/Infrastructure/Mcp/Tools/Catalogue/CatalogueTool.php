<?php

declare(strict_types=1);

namespace App\Infrastructure\Mcp\Tools\Catalogue;

use App\Application\Dto\Catalogue\PendingChangeItem;
use App\Application\Dto\Catalogue\PendingChangeView;
use App\Domain\Catalogue\ChangeKind;
use App\Domain\Catalogue\InvalidCatalogueChange;
use App\Domain\Catalogue\PendingChangeStatus;
use App\Infrastructure\Mcp\Tools\ConnectorTool;
use DateTimeInterface;
use ESoul\LaravelAiConnector\AiConnector;
use ESoul\LaravelAiConnector\Registration\ClientStore;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

/**
 * The base of the catalogue tools of `laravel-lunar` (ADR-0004, Decisions 3 and 9). A catalogue tool reads the shop through the
 * Application's queries or proposes through its commands, as the staff member the assistant acts as; the commands and queries ask for the
 * permission `catalog:manage-products`. A change to an existing product is always a pending change that a person decides on the page of the
 * panel; a new product is a draft that nobody in the shop sees. No tool sets a price, a stock level, an image, a status or deletes anything, and none reads
 * an order or a customer.
 */
abstract class CatalogueTool extends ConnectorTool
{
    /** The most records one call lists, whatever a project raises the limit of the connector to. */
    private const int MOST_RECORDS = 50;

    /** The name of the assistant the staff member connected ("Claude", "ChatGPT"), which a change shows as "<staff> via <assistant>". */
    protected function assistantName(Authenticatable $user): ?string
    {
        $token = AiConnector::accessToken($user);
        $name = $token === null ? null : app(ClientStore::class)->find($token->clientId)?->name;

        return $name === null || $name === '' ? null : $name;
    }

    /**
     * An argument the tool does not have is refused instead of ignored, so an assistant never believes it set a price or a stock level.
     *
     * @param  list<string>  $allowed
     */
    protected function refuseUnknownArguments(Request $request, array $allowed): ?Response
    {
        $unknown = array_diff(array_map(strval(...), array_keys($request->all())), $allowed);

        if ($unknown === []) {
            return null;
        }

        $accepts = $allowed === [] ? 'takes no arguments' : 'accepts only ' . implode(', ', $allowed);

        return Response::error("Nothing was changed. This tool {$accepts}; not accepted: " . implode(', ', $unknown) . '. An assistant sets no price, stock, image or status and deletes nothing: a person does that in the panel.');
    }

    protected function refusedProposal(InvalidCatalogueChange $invalid): Response
    {
        return Response::error("Nothing was saved. The proposal is not valid:\n- " . implode("\n- ", $invalid->problems));
    }

    /** The largest `limit` of a list: the connector's limit, at most fifty. */
    protected function maximumRecords(): int
    {
        return min(self::MOST_RECORDS, config()->integer('ai-connector.limits.max_records_per_call'));
    }

    /**
     * What the entries of a pending change say: the value the assistant saw, the proposed one and whether the shop has moved on since.
     *
     * @return array<string, mixed>
     */
    protected function pendingChange(PendingChangeView $view): array
    {
        return [
            'id' => $view->id,
            'product_id' => $view->productId,
            'product' => $view->productName,
            'status' => $view->status->value,
            'proposed_by' => $view->assistant === null ? $view->authorName : "{$view->authorName} via {$view->assistant}",
            'proposed_at' => $this->isoDate($view->createdAt),
            'decided_by' => $view->decidedByName,
            'decided_at' => $this->isoDate($view->decidedAt),
            'can_be_applied' => $view->status === PendingChangeStatus::Pending && ! $view->isStale(),
            'entries' => array_map(fn (PendingChangeItem $item): array => $this->entry($item), $view->items),
            'note' => 'A person with the permission to manage products applies or discards it in the admin panel; the shop is unchanged until then.',
        ];
    }

    protected function isoDate(?DateTimeInterface $date): ?string
    {
        return $date?->format(DATE_ATOM);
    }

    /** @return array<string, mixed> */
    private function entry(PendingChangeItem $item): array
    {
        $entry = ['key' => $item->key, 'stale' => $item->stale];

        if ($item->kind === ChangeKind::Text) {
            return [...$entry, 'field' => $item->field, 'language' => $item->language, 'from' => $item->from, 'to' => $item->to];
        }

        $collections = fn (string|array|null $ids): array => array_map(static fn (int $id): array => ['id' => $id, 'name' => $item->collectionNames[$id] ?? "#{$id}"], is_array($ids) ? $ids : []);

        return [...$entry, 'field' => 'collections', 'from' => $collections($item->from), 'to' => $collections($item->to)];
    }
}
