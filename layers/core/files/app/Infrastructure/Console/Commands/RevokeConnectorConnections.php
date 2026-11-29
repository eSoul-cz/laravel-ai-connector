<?php

declare(strict_types=1);

namespace App\Infrastructure\Console\Commands;

use App\Domain\AiConnector\ConnectionNotFound;
use App\Domain\CQRS\Command\AiConnector\RevokeAllConnectionsCommand;
use App\Domain\CQRS\Command\AiConnector\RevokeConnectorClientCommand;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Illuminate\Console\Command;

final class RevokeConnectorConnections extends Command
{
    protected $signature = 'ai-connector:revoke {client? : The id of one assistant (OAuth client) to revoke for every user; without it every connection is revoked} {--force : Do not ask}';

    protected $description = 'Revoke the tokens of one assistant for every user, or of every assistant: they have to connect again';

    public function handle(): int
    {
        $client = $this->argument('client');

        if ( ! is_string($client) || $client === '') {
            if ( ! $this->option('force') && ! $this->confirm('Revoke every connection of every user?')) {
                return self::FAILURE;
            }

            $count = CommandBus::dispatch(new RevokeAllConnectionsCommand(null));
            $this->components->info("Revoked {$count} access token(s) of all assistants.");

            return self::SUCCESS;
        }

        try {
            $count = CommandBus::dispatch(new RevokeConnectorClientCommand(null, $client));
        } catch (ConnectionNotFound) {
            $this->components->error("No AI connector client {$client}.");

            return self::FAILURE;
        }

        $this->components->info("Revoked the client and {$count} access token(s).");

        return self::SUCCESS;
    }
}
