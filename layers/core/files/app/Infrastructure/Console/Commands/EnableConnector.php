<?php

declare(strict_types=1);

namespace App\Infrastructure\Console\Commands;

use App\Domain\CQRS\Command\AiConnector\SwitchConnectorCommand;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Illuminate\Console\Command;

final class EnableConnector extends Command
{
    protected $signature = 'ai-connector:enable';

    protected $description = 'Lift the runtime switch of the AI connector (it stays off while AI_CONNECTOR_ENABLED is false)';

    public function handle(): int
    {
        CommandBus::dispatch(new SwitchConnectorCommand(null, true));

        $this->components->info(config()->boolean('ai-connector.enabled')
            ? 'The runtime switch is lifted: the AI connector is on.'
            : 'The runtime switch is lifted, but AI_CONNECTOR_ENABLED is false, so the AI connector stays off.');

        return self::SUCCESS;
    }
}
