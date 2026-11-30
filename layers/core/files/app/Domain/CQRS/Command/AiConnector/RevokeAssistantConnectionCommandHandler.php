<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\AiConnector;

use App\Application\Contract\AiConnector\ConnectorPrincipalPolicy;
use App\Domain\AiConnector\ConnectionNotFound;
use App\Domain\AiConnector\ConnectorPrincipal;
use App\Infrastructure\AiConnector\ConnectorAccess;
use Esoul\Cqrs\Attributes\HandlesCommand;
use Esoul\Cqrs\Contracts\CommandHandlerInterface;
use Esoul\Cqrs\Contracts\CommandInterface;
use ESoul\LaravelAiConnector\AiConnector;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Passport\AuthCode;
use Laravel\Passport\Client;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;
use LogicException;

#[HandlesCommand(RevokeAssistantConnectionCommand::class)]
final readonly class RevokeAssistantConnectionCommandHandler implements CommandHandlerInterface
{
    public function __construct(private ConnectorPrincipalPolicy $principals, private ConnectorAccess $access) {}

    /**
     * Revokes the connection of one user to one assistant: its tokens, their refresh tokens and the codes not yet exchanged. It
     * runs under the lock tokens are issued under (AiConnector::withClientLock) on Passport's connection, so a refresh in flight
     * cannot store a new token after this returns, and the changes of Passport's tables commit or roll back together.
     *
     * @return int the number of access tokens that were revoked
     */
    public function handle(CommandInterface $command): int
    {
        if ( ! $command instanceof RevokeAssistantConnectionCommand) {
            throw new LogicException('Unsupported command: ' . $command::class);
        }

        // Somebody else's connection is reported as missing: a person who may not touch it learns nothing about it.
        // One's own connection: the same id and the same provider (an actor of another provider with this id is somebody else).
        $own = ConnectorPrincipal::id($command->actingUser) === $command->userId && $this->access->isOfProvider($command->actingUser);

        if ( ! $own && ! $this->principals->isAdministrator($command->actingUser)) {
            throw new ConnectionNotFound($command->clientId, $command->userId);
        }

        // A client of the application's own Passport use is not a connection of the connector, whoever asks.
        $isConnectorClient = Client::query()
            ->where('provider', AiConnector::CLIENT_PROVIDER)
            ->whereKey($command->clientId)
            ->exists();

        if ( ! $isConnectorClient) {
            throw new ConnectionNotFound($command->clientId, $command->userId);
        }

        return AiConnector::withClientLock([$command->clientId], static function () use ($command): int {
            // This provider's principal only: a principal of another provider with the same id keeps their connection.
            $connection = static fn () => Token::query()
                ->where('user_id', $command->userId)
                ->where('client_id', $command->clientId)
                ->where(static fn (Builder $token) => $token->where('user_provider', ConnectorPrincipal::provider())->orWhereNull('user_provider'));

            $revoked = $connection()->where('revoked', false)->update(['revoked' => true]);

            if ($revoked === 0) {
                throw new ConnectionNotFound($command->clientId, $command->userId);
            }

            RefreshToken::query()->whereIn('access_token_id', $connection()->select('id'))->update(['revoked' => true]);
            AuthCode::query()->where('user_id', $command->userId)->where('client_id', $command->clientId)->update(['revoked' => true]);

            return $revoked;
        });
    }
}
