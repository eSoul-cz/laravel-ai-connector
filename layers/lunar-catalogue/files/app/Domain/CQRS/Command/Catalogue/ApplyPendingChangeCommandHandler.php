<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Catalogue;

use App\Application\Contract\AiConnector\ConnectorPrincipalPolicy;
use App\Application\Dto\Catalogue\AppliedChange;
use App\Domain\Catalogue\ChangeEntry;
use App\Domain\Catalogue\ChangeKind;
use App\Domain\Catalogue\InvalidCatalogueChange;
use App\Domain\Catalogue\PendingChangeModified;
use App\Domain\Catalogue\PendingChangeNotPending;
use App\Domain\Catalogue\PendingChangeStatus;
use App\Domain\Catalogue\StaleProposal;
use App\Domain\CQRS\Catalogue\AttributeTexts;
use App\Domain\CQRS\Catalogue\CatalogueAccess;
use App\Domain\CQRS\Catalogue\ChangeAuthor;
use App\Domain\CQRS\Catalogue\LiveValues;
use App\Domain\CQRS\Catalogue\LunarModels;
use App\Infrastructure\Models\CataloguePendingChange;
use Esoul\Cqrs\Attributes\HandlesCommand;
use Esoul\Cqrs\Contracts\CommandHandlerInterface;
use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\ConnectionInterface;
use LogicException;
use Lunar\Admin\Events\ProductCollectionsUpdated;
use Lunar\Models\Product;
use Throwable;

#[HandlesCommand(ApplyPendingChangeCommand::class)]
final readonly class ApplyPendingChangeCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private ConnectionInterface $db,
        private ConnectorPrincipalPolicy $principals,
    ) {}

    /**
     * @throws AuthorizationException
     * @throws PendingChangeNotPending
     * @throws PendingChangeModified
     * @throws StaleProposal
     * @throws InvalidCatalogueChange
     */
    public function handle(CommandInterface $command): AppliedChange
    {
        if ( ! $command instanceof ApplyPendingChangeCommand) {
            throw new LogicException('Unsupported command: ' . $command::class);
        }

        CatalogueAccess::assertMayManage($command->actor);

        $decider = ChangeAuthor::of($command->actor, $this->principals);
        $touchedCollections = false;

        $applied = $this->db->transaction(function () use ($command, $decider, &$touchedCollections): AppliedChange {
            $change = CataloguePendingChange::query()->lockForUpdate()->find($command->changeId);

            if ( ! $change instanceof CataloguePendingChange || $change->status !== PendingChangeStatus::Pending) {
                throw new PendingChangeNotPending($command->changeId);
            }

            if ($change->revision !== $command->revision) {
                throw new PendingChangeModified($command->changeId);
            }

            $product = LunarModels::product()::query()->with('productType.mappedAttributes')->lockForUpdate()->find($change->product_id)
                ?? throw new InvalidCatalogueChange(['The product of this change no longer exists. Discard the change.']);

            $entries = array_map(ChangeEntry::fromArray(...), array_values($change->changes));
            $this->assertShopUnchanged($product, $entries);

            foreach ($entries as $entry) {
                if ($entry->kind === ChangeKind::Text) {
                    AttributeTexts::put($product, (string) $entry->attribute, (string) $entry->language, is_string($entry->to) ? trim($entry->to) : '');

                    continue;
                }

                $touchedCollections = true;
            }

            if ($product->isDirty()) {
                $product->save();
            }

            foreach ($entries as $entry) {
                if ($entry->kind === ChangeKind::Collections && is_array($entry->to)) {
                    $product->collections()->sync($entry->to);
                }
            }

            $change->forceFill([
                'status' => PendingChangeStatus::Applied,
                'open_product_id' => null,
                'decided_by_provider' => $decider->provider,
                'decided_by_id' => $decider->id,
                'decided_by_name' => $decider->name,
                'decided_at' => now(),
            ])->save();

            return new AppliedChange($change->id, $product->id, array_map(static fn (ChangeEntry $entry): string => $entry->key(), $entries));
        });

        if ($touchedCollections) {
            // The change is applied: a listener that fails (a search index that is down) is reported and does not hide the decision.
            try {
                ProductCollectionsUpdated::dispatch(LunarModels::product()::query()->findOrFail($applied->productId));
            } catch (Throwable $failure) {
                report($failure);
            }
        }

        return $applied;
    }

    /**
     * The assistant proposed against what it saw: a value that changed since (a person edited it, an import wrote it) is not overwritten
     * by a proposal made on the old one.
     *
     * @param  list<ChangeEntry>  $entries
     *
     * @throws StaleProposal
     */
    private function assertShopUnchanged(Product $product, array $entries): void
    {
        $problems = [];

        foreach ($entries as $entry) {
            if ($entry->isBasedOn(LiveValues::of($product, $entry))) {
                continue;
            }

            $problems[] = $entry->kind === ChangeKind::Collections
                ? 'The collections of the product changed since the proposal.'
                : "The {$entry->field?->value} in {$entry->language} changed since the proposal.";
        }

        if ($problems !== []) {
            throw new StaleProposal([...$problems, 'Nothing was applied. Discard this change and ask the assistant to propose it again.']);
        }
    }
}
