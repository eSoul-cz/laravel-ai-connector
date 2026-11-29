<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector;

use App\Application\Dto\AiConnector\AssistantConnection;
use App\Domain\AiConnector\ConnectorLevel;
use App\Domain\CQRS\Command\AiConnector\BlockConnectorUserCommand;
use App\Domain\CQRS\Command\AiConnector\RevokeAssistantConnectionCommand;
use App\Domain\CQRS\Query\AiConnector\ListAssistantConnectionsQuery;
use App\Infrastructure\Models\User;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Tests\Support\AiConnector\InteractsWithConnector;
use Tests\TestCase;

final class ConnectionsListTest extends TestCase
{
    use InteractsWithConnector;

    public function test_a_person_sees_their_own_connections_with_the_level_and_the_assistant(): void
    {
        $admin = $this->admin();
        $this->actingAsConnector($admin, ConnectorLevel::Propose, 'Claude');
        $this->actingAsConnector($admin, ConnectorLevel::Read, 'ChatGPT');
        $this->actingAsConnector($this->admin(), ConnectorLevel::Read, 'Somebody else');

        $connections = $this->connections($admin);

        self::assertSame(['ChatGPT', 'Claude'], array_map(static fn (AssistantConnection $connection): string => $connection->clientName, $connections));
        self::assertSame([ConnectorLevel::Read, ConnectorLevel::Propose], array_map(static fn (AssistantConnection $connection): ConnectorLevel => $connection->level, $connections));
        self::assertSame($admin->name, $connections[0]->userName);
    }

    public function test_an_admin_sees_everybodys_a_person_who_is_not_one_cannot_ask_for_it(): void
    {
        $this->actingAsConnector($this->admin(), assistant: 'One');
        $this->actingAsConnector($this->admin(), assistant: 'Two');

        self::assertCount(2, $this->connections($this->admin(), everybody: true));

        $this->expectException(AuthorizationException::class);

        $this->connections(User::factory()->create(), everybody: true);
    }

    public function test_a_revoked_connection_is_not_listed(): void
    {
        $admin = $this->admin();
        $this->actingAsConnector($admin);
        CommandBus::dispatch(new RevokeAssistantConnectionCommand($admin, $admin->id, (string) $this->connectorClientId));

        self::assertSame([], $this->connections($admin));
    }

    public function test_a_connection_of_a_revoked_client_is_not_listed(): void
    {
        $admin = $this->admin();
        $this->actingAsConnector($admin);
        DB::table('oauth_clients')->update(['revoked' => 1]);

        self::assertSame([], $this->connections($admin));
    }

    public function test_the_last_use_and_a_blocked_user_show(): void
    {
        $admin = $this->admin();
        $this->actingAsConnector($admin);
        $this->callConnectorTool('whoami')->assertOk();
        CommandBus::dispatch(new BlockConnectorUserCommand(null, $admin->id, true));

        $connection = $this->connections($admin)[0];

        self::assertNotNull($connection->lastUsedAt);
        self::assertTrue($connection->userBlocked);
    }

    public function test_an_assistant_that_is_not_one_of_the_connectors_is_not_listed(): void
    {
        $admin = $this->admin();
        $this->actingAsConnector($admin);
        // A token of the application's own Passport API (a client of another provider) is none of the connector's business.
        DB::table('oauth_clients')->update(['provider' => null]);

        self::assertSame([], $this->connections($admin));
    }

    public function test_a_token_bound_to_another_mcp_url_does_not_keep_a_connection_live(): void
    {
        $admin = $this->admin();
        $this->actingAsConnector($admin);
        // The MCP URL changed since the token was issued: the guard refuses it.
        DB::table('oauth_access_tokens')->update(['resource' => 'https://old.example/mcp']);

        self::assertSame([], $this->connections($admin));

        // A valid refresh token still mints a token for the current URL, so the connection is live through it.
        DB::table('oauth_refresh_tokens')->insert(['id' => 'refresh', 'access_token_id' => DB::table('oauth_access_tokens')->value('id'), 'revoked' => 0, 'expires_at' => now()->addDay()]);

        self::assertCount(1, $this->connections($admin));
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    /** @return list<AssistantConnection> */
    private function connections(User $actor, bool $everybody = false): array
    {
        /** @var list<AssistantConnection> $connections */
        $connections = QueryBus::execute(new ListAssistantConnectionsQuery($actor, $everybody));

        return $connections;
    }
}
