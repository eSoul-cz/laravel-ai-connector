<?php

declare(strict_types=1);

namespace App\Infrastructure\Console\Commands;

use App\Domain\CQRS\Command\AiConnector\SwitchConnectorCommand;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Illuminate\Console\Command;

final class DisableConnector extends Command
{
    protected $signature = 'ai-connector:disable';

    protected $description = 'Switch the AI connector off at runtime: every route answers 404, every tool call is refused, no deploy needed';

    public function handle(): int
    {
        CommandBus::dispatch(new SwitchConnectorCommand(null, false));

        $this->components->info('The AI connector is off. Switch it on again with `ai-connector:enable` (it also needs AI_CONNECTOR_ENABLED=true).');

        return self::SUCCESS;
    }
}
