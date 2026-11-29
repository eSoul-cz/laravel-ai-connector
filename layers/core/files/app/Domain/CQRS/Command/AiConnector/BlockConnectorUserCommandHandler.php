<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\AiConnector;

use App\Infrastructure\Models\ConnectorUserBlock;
use App\Infrastructure\Models\User;
use Esoul\Cqrs\Attributes\HandlesCommand;
use Esoul\Cqrs\Contracts\CommandHandlerInterface;
use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Auth\Access\AuthorizationException;
use LogicException;

#[HandlesCommand(BlockConnectorUserCommand::class)]
final readonly class BlockConnectorUserCommandHandler implements CommandHandlerInterface
{
    public function handle(CommandInterface $command): null
    {
        if ( ! $command instanceof BlockConnectorUserCommand) {
            throw new LogicException('Unsupported command: ' . $command::class);
        }

        if ($command->actingUser !== null && ! $command->actingUser->is_admin) {
            throw new AuthorizationException('Only an admin blocks a user.');
        }

        User::query()->findOrFail($command->userId);

        if ($command->blocked) {
            ConnectorUserBlock::query()->updateOrCreate(
                ['user_id' => $command->userId],
                ['blocked_at' => now(), 'blocked_by' => $command->actingUser?->id],
            );

            return null;
        }

        ConnectorUserBlock::query()->where('user_id', $command->userId)->delete();

        return null;
    }
}
