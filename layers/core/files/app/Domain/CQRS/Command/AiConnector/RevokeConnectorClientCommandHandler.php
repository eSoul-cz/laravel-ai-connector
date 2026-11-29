<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\AiConnector;

use App\Domain\AiConnector\ConnectionNotFound;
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

#[HandlesCommand(RevokeConnectorClientCommand::class)]
final readonly class RevokeConnectorClientCommandHandler implements CommandHandlerInterface
{
    public function __construct(private ConnectionInterface $db) {}

    /** @return int the number of access tokens that were revoked */
    public function handle(CommandInterface $command): int
    {
        if ( ! $command instanceof RevokeConnectorClientCommand) {
            throw new LogicException('Unsupported command: ' . $command::class);
        }

        if ($command->actingUser !== null && ! $command->actingUser->is_admin) {
            throw new AuthorizationException('Only an admin revokes an assistant for everybody.');
        }

        return $this->db->transaction(function () use ($command): int {
            $client = Client::query()->where('provider', 'ai-connector')->whereKey($command->clientId)->first();

            if ( ! $client instanceof Client) {
                throw new ConnectionNotFound($command->clientId, 0);
            }

            $client->forceFill(['revoked' => true])->save();

            $tokenIds = Token::query()->where('client_id', $client->getKey())->where('revoked', false)->pluck('id')->all();

            Token::query()->whereIn('id', $tokenIds)->update(['revoked' => true]);
            RefreshToken::query()->whereIn('access_token_id', $tokenIds)->update(['revoked' => true]);
            AuthCode::query()->where('client_id', $client->getKey())->update(['revoked' => true]);

            return count($tokenIds);
        });
    }
}
