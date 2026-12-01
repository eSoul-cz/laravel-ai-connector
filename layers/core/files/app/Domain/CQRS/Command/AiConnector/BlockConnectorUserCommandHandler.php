<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\AiConnector;

use App\Application\Contract\AiConnector\ConnectorPrincipalPolicy;
use App\Domain\AiConnector\ConnectorPrincipal;
use App\Infrastructure\Models\ConnectorUserBlock;
use Esoul\Cqrs\Attributes\HandlesCommand;
use Esoul\Cqrs\Contracts\CommandHandlerInterface;
use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use LogicException;

#[HandlesCommand(BlockConnectorUserCommand::class)]
final readonly class BlockConnectorUserCommandHandler implements CommandHandlerInterface
{
    public function __construct(private ConnectorPrincipalPolicy $principals) {}

    public function handle(CommandInterface $command): null
    {
        if ( ! $command instanceof BlockConnectorUserCommand) {
            throw new LogicException('Unsupported command: ' . $command::class);
        }

        if ($command->actingUser !== null && ! $this->principals->isAdministrator($command->actingUser)) {
            throw new AuthorizationException('Only an admin blocks a user.');
        }

        // A block is only put on a principal that exists in the configured provider: an id of another provider is no one here. Lifting
        // one needs no principal: the block of an account that was deleted since is still a row to remove.
        if ($command->blocked && $this->principals->find($command->userId) === null) {
            throw new ModelNotFoundException("No principal {$command->userId} of the provider " . ConnectorPrincipal::provider() . '.');
        }

        $provider = ConnectorPrincipal::provider();

        if ($command->blocked) {
            // At the level of the query: a block has no primary key for Eloquent to update an instance by, and an instance would be
            // saved without a `where`, over every block.
            ConnectorUserBlock::query()->toBase()->updateOrInsert(
                ['user_provider' => $provider, 'user_id' => $command->userId],
                ['blocked_at' => now(), 'blocked_by' => $command->actingUser === null ? null : ConnectorPrincipal::id($command->actingUser)],
            );

            return null;
        }

        ConnectorUserBlock::query()->where('user_provider', $provider)->where('user_id', $command->userId)->delete();

        return null;
    }
}
