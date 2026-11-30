<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Command\AiConnector;

use App\Application\Contract\AiConnector\ConnectorPrincipalPolicy;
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

#[HandlesCommand(RevokeAllConnectionsCommand::class)]
final readonly class RevokeAllConnectionsCommandHandler implements CommandHandlerInterface
{
    public function __construct(private ConnectorPrincipalPolicy $principals) {}

    /**
     * Revokes every token and code of every client of the connector. It runs under the lock tokens are issued under
     * (AiConnector::withClientLock), on Passport's connection: a refresh that is in flight either finishes first, and its new
     * tokens are revoked here, or waits, and finds its refresh token revoked. Nothing is left valid after this returns.
     *
     * @return int the number of access tokens that were revoked
     */
    public function handle(CommandInterface $command): int
    {
        if ( ! $command instanceof RevokeAllConnectionsCommand) {
            throw new LogicException('Unsupported command: ' . $command::class);
        }

        if ($command->actingUser !== null && ! $this->principals->isAdministrator($command->actingUser)) {
            throw new AuthorizationException('Only an admin revokes every connection.');
        }

        return AiConnector::withClientLock(null, static function (): int {
            $clientIds = Client::query()->where('provider', AiConnector::CLIENT_PROVIDER)->select('id');
            $tokenIds = Token::query()->whereIn('client_id', $clientIds)->select('id');

            $revoked = Token::query()->whereIn('client_id', $clientIds)->where('revoked', false)->update(['revoked' => true]);
            RefreshToken::query()->whereIn('access_token_id', $tokenIds)->update(['revoked' => true]);
            AuthCode::query()->whereIn('client_id', $clientIds)->update(['revoked' => true]);

            return $revoked;
        });
    }
}
