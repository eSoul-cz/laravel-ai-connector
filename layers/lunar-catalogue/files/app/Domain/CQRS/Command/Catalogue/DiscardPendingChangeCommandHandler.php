<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\Catalogue;

use App\Application\Contract\AiConnector\ConnectorPrincipalPolicy;
use App\Domain\Catalogue\PendingChangeModified;
use App\Domain\Catalogue\PendingChangeNotPending;
use App\Domain\Catalogue\PendingChangeStatus;
use App\Domain\CQRS\Catalogue\CatalogueAccess;
use App\Domain\CQRS\Catalogue\ChangeAuthor;
use App\Infrastructure\Models\CataloguePendingChange;
use Esoul\Cqrs\Attributes\HandlesCommand;
use Esoul\Cqrs\Contracts\CommandHandlerInterface;
use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\ConnectionInterface;
use LogicException;

#[HandlesCommand(DiscardPendingChangeCommand::class)]
final readonly class DiscardPendingChangeCommandHandler implements CommandHandlerInterface
{
    public function __construct(
        private ConnectionInterface $db,
        private ConnectorPrincipalPolicy $principals,
    ) {}

    /**
     * @return int the id of the discarded change
     *
     * @throws AuthorizationException
     * @throws PendingChangeNotPending
     * @throws PendingChangeModified
     */
    public function handle(CommandInterface $command): int
    {
        if ( ! $command instanceof DiscardPendingChangeCommand) {
            throw new LogicException('Unsupported command: ' . $command::class);
        }

        CatalogueAccess::assertMayManage($command->actor);

        $decider = ChangeAuthor::of($command->actor, $this->principals);

        $this->db->transaction(function () use ($command, $decider): void {
            $change = CataloguePendingChange::query()->lockForUpdate()->find($command->changeId);

            if ( ! $change instanceof CataloguePendingChange || $change->status !== PendingChangeStatus::Pending) {
                throw new PendingChangeNotPending($command->changeId);
            }

            if ($change->revision !== $command->revision) {
                throw new PendingChangeModified($command->changeId);
            }

            $change->forceFill([
                'status' => PendingChangeStatus::Discarded,
                'open_product_id' => null,
                'decided_by_provider' => $decider->provider,
                'decided_by_id' => $decider->id,
                'decided_by_name' => $decider->name,
                'decided_at' => now(),
            ])->save();
        });

        return $command->changeId;
    }
}
