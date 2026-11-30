<?php

declare(strict_types=1);

namespace App\Infrastructure\Console\Commands;

use App\Application\Contract\AiConnector\ConnectorPrincipalPolicy;
use App\Domain\AiConnector\ConnectorPrincipal;
use App\Domain\CQRS\Command\AiConnector\BlockConnectorUserCommand;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Illuminate\Console\Command;

final class BlockConnectorUser extends Command
{
    protected $signature = 'ai-connector:block-user {email : Email address of the user (the principal of the configured auth provider)} {--lift : Allow the user to use the connector again}';

    protected $description = 'Disable the AI connector for one user (their assistants are refused at once), or allow it again';

    public function handle(ConnectorPrincipalPolicy $principals): int
    {
        $email = $this->argument('email');
        $principal = $principals->findByEmail($email);
        $id = $principal === null ? null : ConnectorPrincipal::id($principal);

        if ($id === null) {
            $this->components->error('No user with this email address.');

            return self::FAILURE;
        }

        $blocked = ! $this->option('lift');
        CommandBus::dispatch(new BlockConnectorUserCommand(null, $id, $blocked));

        $this->components->info($blocked ? "{$email} can not use the AI connector now." : "{$email} can use the AI connector again.");

        return self::SUCCESS;
    }
}
