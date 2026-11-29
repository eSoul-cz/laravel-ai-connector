<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\AiConnector;

use Esoul\Cqrs\Attributes\HandlesCommand;
use Esoul\Cqrs\Contracts\CommandHandlerInterface;
use Esoul\Cqrs\Contracts\CommandInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\ConnectionInterface;
use Laravel\Passport\AuthCode;
use Laravel\Passport\Client;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;
use LogicException;

#[HandlesCommand(RevokeAllConnectionsCommand::class)]
final readonly class RevokeAllConnectionsCommandHandler implements CommandHandlerInterface
{
    public function __construct(private ConnectionInterface $db) {}

    /** @return int the number of access tokens that were revoked */
    public function handle(CommandInterface $command): int
    {
        if ( ! $command instanceof RevokeAllConnectionsCommand) {
            throw new LogicException('Unsupported command: ' . $command::class);
        }

        if ($command->actingUser !== null && ! $command->actingUser->is_admin) {
            throw new AuthorizationException('Only an admin revokes every connection.');
        }

        return $this->db->transaction(function (): int {
            $clientIds = Client::query()->where('provider', 'ai-connector')->pluck('id')->all();
            $tokenIds = Token::query()->whereIn('client_id', $clientIds)->where('revoked', false)->pluck('id')->all();

            Token::query()->whereIn('id', $tokenIds)->update(['revoked' => true]);
            RefreshToken::query()->whereIn('access_token_id', $tokenIds)->update(['revoked' => true]);
            AuthCode::query()->whereIn('client_id', $clientIds)->update(['revoked' => true]);

            return count($tokenIds);
        });
    }
}
