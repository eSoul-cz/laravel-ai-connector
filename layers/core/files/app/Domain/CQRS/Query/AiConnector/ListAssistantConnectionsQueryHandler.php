<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Query\AiConnector;

use App\Application\Contract\AiConnector\ConnectorPrincipalPolicy;
use App\Application\Dto\AiConnector\AssistantConnection;
use App\Domain\AiConnector\ConnectorLevel;
use App\Domain\AiConnector\ConnectorPrincipal;
use App\Infrastructure\AiConnector\ConnectorAccess;
use App\Infrastructure\Models\ConnectorToolCall;
use App\Infrastructure\Models\ConnectorUserBlock;
use DateTimeImmutable;
use DateTimeInterface;
use Esoul\Cqrs\Attributes\HandlesQuery;
use Esoul\Cqrs\Contracts\QueryHandlerInterface;
use Esoul\Cqrs\Contracts\QueryInterface;
use ESoul\LaravelAiConnector\AiConnector;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Passport\Client;
use Laravel\Passport\Token;
use LogicException;

#[HandlesQuery(ListAssistantConnectionsQuery::class)]
final readonly class ListAssistantConnectionsQueryHandler implements QueryHandlerInterface
{
    public function __construct(private ConnectorPrincipalPolicy $principals, private ConnectorAccess $access) {}

    /** @return list<AssistantConnection> */
    public function handle(QueryInterface $query): array
    {
        if ( ! $query instanceof ListAssistantConnectionsQuery) {
            throw new LogicException('Unsupported query: ' . $query::class);
        }

        $actor = $query->actingUser;

        if ($query->everybody && ! $this->principals->isAdministrator($actor)) {
            throw new AuthorizationException('Only an admin lists the connections of other users.');
        }

        $actorId = ConnectorPrincipal::id($actor);

        // An actor of another provider than the connector's has no connections here, even with an id that is somebody's.
        if ($actorId === null || ! $this->access->isOfProvider($actor)) {
            return [];
        }

        $provider = ConnectorPrincipal::provider();

        $tokens = Token::query()
            ->with('client')
            ->where('revoked', false)
            ->whereNotNull('user_id')
            ->whereHas('client', static fn (Builder $client) => $client->where('provider', 'ai-connector')->where('revoked', false))
            // The tokens of this provider's principals: the id alone does not name one (a customer and a staff member can both be 5).
            ->where(static fn (Builder $builder) => $builder->where('user_provider', $provider)->orWhereNull('user_provider'))
            ->when( ! $query->everybody, static fn (Builder $builder) => $builder->where('user_id', $actorId))
            // Live while the access token is valid for the MCP URL as it is now (the guard refuses a token bound to another URL),
            // or while its refresh token can still mint a new one, which is bound to the current URL when it is issued.
            ->where(static fn (Builder $builder) => $builder
                ->where(static fn (Builder $access) => $access->where('expires_at', '>', now())->where('resource', AiConnector::mcpUrl()))
                ->orWhereHas('refreshToken', static fn (Builder $refresh) => $refresh->where('revoked', false)->where('expires_at', '>', now())))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $userIds = $tokens->pluck('user_id')->unique()->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)->all();
        $names = $this->principals->displayNames(array_values($userIds));
        $blocked = ConnectorUserBlock::blockedAmong($provider, array_values($userIds));
        $lastUsed = [];

        foreach (ConnectorToolCall::query()->selectRaw('user_id, client_id, max(called_at) as last_used_at')->where('user_provider', $provider)->whereIn('user_id', $userIds)->groupBy('user_id', 'client_id')->get() as $call) {
            $last = $call->getAttribute('last_used_at');

            if (is_string($last)) {
                $lastUsed[$call->user_id . ':' . $call->client_id] = new DateTimeImmutable($last);
            }
        }

        /** @var array<string, AssistantConnection> $connections */
        $connections = [];

        foreach ($tokens as $token) {
            $client = $token->client;
            $userId = $token->getAttribute('user_id');
            $clientId = $client?->getKey();

            if ( ! $client instanceof Client || ! is_numeric($userId) || ! is_string($clientId)) {
                continue;
            }

            $userId = (int) $userId;
            $key = $userId . ':' . $clientId;
            $tokenScopes = $token->getAttribute('scopes');
            $scopes = is_array($tokenScopes) ? array_values(array_filter($tokenScopes, is_string(...))) : [];
            $level = in_array('propose', $scopes, true) ? ConnectorLevel::Propose : ConnectorLevel::Read;
            $existing = $connections[$key] ?? null;
            $metadataUrl = $client->getAttribute('metadata_url');
            $clientName = $client->getAttribute('name');
            $created = $token->getAttribute('created_at');

            // One row per user and assistant: the highest level of its live tokens, the first time it connected.
            $connections[$key] = new AssistantConnection(
                clientId: $clientId,
                clientName: is_string($clientName) ? $clientName : '',
                clientUrl: is_string($metadataUrl) ? $metadataUrl : null,
                userId: $userId,
                userName: $names[$userId] ?? '',
                level: $existing?->level === ConnectorLevel::Propose ? ConnectorLevel::Propose : $level,
                connectedAt: $existing->connectedAt ?? new DateTimeImmutable($created instanceof DateTimeInterface ? $created->format('Y-m-d H:i:s') : 'now'),
                lastUsedAt: $lastUsed[$key] ?? null,
                userBlocked: in_array($userId, $blocked, true),
            );
        }

        $connections = array_values($connections);
        usort($connections, static fn (AssistantConnection $a, AssistantConnection $b): int => [$a->clientName, $a->userId, $a->clientId] <=> [$b->clientName, $b->userId, $b->clientId]);

        return $connections;
    }
}
