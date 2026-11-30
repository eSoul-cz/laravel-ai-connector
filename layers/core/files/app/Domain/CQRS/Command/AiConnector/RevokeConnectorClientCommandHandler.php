<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\AiConnector;

use App\Application\Contract\AiConnector\ConnectorPrincipalPolicy;
use App\Domain\AiConnector\ConnectionNotFound;
use Esoul\Cqrs\Attributes\HandlesCommand;
use Esoul\Cqrs\Contracts\CommandHandlerInterface;
use Esoul\Cqrs\Contracts\CommandInterface;
use ESoul\LaravelAiConnector\AiConnector;
use Illuminate\Auth\Access\AuthorizationException;
use Laravel\Passport\AuthCode;
use Laravel\Passport\Client;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;
use LogicException;

#[HandlesCommand(RevokeConnectorClientCommand::class)]
final readonly class RevokeConnectorClientCommandHandler implements CommandHandlerInterface
{
    public function __construct(private ConnectorPrincipalPolicy $principals) {}

    /**
     * Revokes a client of the connector (an assistant) for everybody: the client itself, which is then refused from now on, and
     * all its tokens and codes. It runs under the lock tokens are issued under (AiConnector::withClientLock) on Passport's
     * connection, so every write of Passport's tables commits or rolls back together.
     *
     * @return int the number of access tokens that were revoked
     */
    public function handle(CommandInterface $command): int
    {
        if ( ! $command instanceof RevokeConnectorClientCommand) {
            throw new LogicException('Unsupported command: ' . $command::class);
        }

        if ($command->actingUser !== null && ! $this->principals->isAdministrator($command->actingUser)) {
            throw new AuthorizationException('Only an admin revokes an assistant for everybody.');
        }

        if ( ! Client::query()->where('provider', AiConnector::CLIENT_PROVIDER)->whereKey($command->clientId)->exists()) {
            throw new ConnectionNotFound($command->clientId, 0);
        }

        return AiConnector::withClientLock([$command->clientId], static function () use ($command): int {
            Client::query()->where('provider', AiConnector::CLIENT_PROVIDER)->whereKey($command->clientId)->update(['revoked' => true]);

            $tokens = Token::query()->where('client_id', $command->clientId);
            $revoked = (clone $tokens)->where('revoked', false)->update(['revoked' => true]);

            RefreshToken::query()->whereIn('access_token_id', $tokens->select('id'))->update(['revoked' => true]);
            AuthCode::query()->where('client_id', $command->clientId)->update(['revoked' => true]);

            return $revoked;
        });
    }
}
