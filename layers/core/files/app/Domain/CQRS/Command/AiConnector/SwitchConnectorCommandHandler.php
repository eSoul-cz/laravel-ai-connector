<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\AiConnector;

use App\Application\Contract\AiConnector\ConnectorPrincipalPolicy;
use App\Application\Contract\AiConnector\ConnectorSwitch;
use App\Domain\AiConnector\ConnectorPrincipal;
use Esoul\Cqrs\Attributes\HandlesCommand;
use Esoul\Cqrs\Contracts\CommandHandlerInterface;
use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Auth\Access\AuthorizationException;
use LogicException;

#[HandlesCommand(SwitchConnectorCommand::class)]
final readonly class SwitchConnectorCommandHandler implements CommandHandlerInterface
{
    public function __construct(private ConnectorSwitch $switch, private ConnectorPrincipalPolicy $principals) {}

    public function handle(CommandInterface $command): null
    {
        if ( ! $command instanceof SwitchConnectorCommand) {
            throw new LogicException('Unsupported command: ' . $command::class);
        }

        if ($command->actingUser !== null && ! $this->principals->isAdministrator($command->actingUser)) {
            throw new AuthorizationException('Only an admin switches the connector.');
        }

        $this->switch->set($command->on, $command->actingUser === null ? null : ConnectorPrincipal::id($command->actingUser));

        return null;
    }
}
