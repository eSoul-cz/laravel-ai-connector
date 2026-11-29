<?php

declare(strict_types=1);

namespace App\Infrastructure\Console\Commands;

use App\Domain\CQRS\Command\AiConnector\BlockConnectorUserCommand;
use App\Infrastructure\Models\User;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Illuminate\Console\Command;

final class BlockConnectorUser extends Command
{
    protected $signature = 'ai-connector:block-user {email : Email address of the user} {--lift : Allow the user to use the connector again}';

    protected $description = 'Disable the AI connector for one user (their assistants are refused at once), or allow it again';

    public function handle(): int
    {
        $user = User::query()->where('email', $this->argument('email'))->first();

        if ( ! $user instanceof User) {
            $this->components->error('No user with this email address.');

            return self::FAILURE;
        }

        $blocked = ! $this->option('lift');
        CommandBus::dispatch(new BlockConnectorUserCommand(null, $user->id, $blocked));

        $this->components->info($blocked ? "{$user->email} can not use the AI connector now." : "{$user->email} can use the AI connector again.");

        return self::SUCCESS;
    }
}
