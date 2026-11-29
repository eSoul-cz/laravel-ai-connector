<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector;

use App\Domain\AiConnector\ConnectionNotFound;
use App\Domain\CQRS\Command\AiConnector\BlockConnectorUserCommand;
use App\Domain\CQRS\Command\AiConnector\RevokeAllConnectionsCommand;
use App\Domain\CQRS\Command\AiConnector\RevokeAssistantConnectionCommand;
use App\Domain\CQRS\Command\AiConnector\RevokeConnectorClientCommand;
use App\Infrastructure\Models\User;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\AiConnector\InteractsWithConnector;
use Tests\TestCase;

final class RevocationTest extends TestCase
{
    use InteractsWithConnector;

    public function test_a_person_revokes_their_own_connection_and_it_stops_at_once(): void
    {
        $admin = $this->admin();
        $this->actingAsConnector($admin);
        $this->callConnectorTool('whoami')->assertOk();

        $revoked = CommandBus::dispatch(new RevokeAssistantConnectionCommand($admin, $admin->id, (string) $this->connectorClientId));

        self::assertSame(1, $revoked);
        $this->callConnectorTool('whoami')->assertUnauthorized();
    }

    public function test_somebody_elses_connection_is_not_found_for_a_person_who_may_not_touch_it(): void
    {
        $owner = $this->admin();
        $other = User::factory()->create();
        $this->actingAsConnector($owner);

        $this->expectException(ConnectionNotFound::class);

        CommandBus::dispatch(new RevokeAssistantConnectionCommand($other, $owner->id, (string) $this->connectorClientId));
    }

    public function test_an_admin_revokes_the_connection_of_somebody_else(): void
    {
        $owner = $this->admin();
        $this->actingAsConnector($owner);

        CommandBus::dispatch(new RevokeAssistantConnectionCommand($this->admin(), $owner->id, (string) $this->connectorClientId));

        $this->callConnectorTool('whoami')->assertUnauthorized();
    }

    public function test_revoking_a_connection_that_does_not_exist_is_reported(): void
    {
        $admin = $this->admin();

        $this->expectException(ConnectionNotFound::class);

        CommandBus::dispatch(new RevokeAssistantConnectionCommand($admin, $admin->id, 'no-such-client'));
    }

    public function test_revoking_a_client_cuts_it_off_for_every_user_and_refuses_it_from_then_on(): void
    {
        $first = $this->admin();
        $second = $this->admin();
        $this->actingAsConnector($first, assistant: 'Misbehaving');
        $firstToken = $this->connectorToken;
        $clientId = (string) $this->connectorClientId;
        // The same assistant connected by a second person: one client, two connections.
        DB::table('oauth_access_tokens')->insert(['id' => 'second-token', 'user_id' => $second->id, 'client_id' => $clientId, 'scopes' => '["read"]', 'revoked' => 0, 'created_at' => now(), 'updated_at' => now(), 'expires_at' => now()->addHour(), 'resource' => url('/mcp')]);

        $revoked = CommandBus::dispatch(new RevokeConnectorClientCommand($this->admin(), $clientId));

        self::assertSame(2, $revoked);
        self::assertSame(1, (int) DB::table('oauth_clients')->where('id', $clientId)->value('revoked'));
        $this->callConnectorTool('whoami')->assertUnauthorized();
        $this->connectorRequest('tools/list', token: $firstToken)->assertUnauthorized();
        $this->postJson('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => 'x'])->assertUnauthorized();
    }

    public function test_only_an_admin_revokes_a_client_for_everybody(): void
    {
        $this->actingAsConnector($this->admin());

        $this->expectException(AuthorizationException::class);

        CommandBus::dispatch(new RevokeConnectorClientCommand(User::factory()->create(), (string) $this->connectorClientId));
    }

    public function test_the_revoke_all_command_ends_every_connection(): void
    {
        $this->actingAsConnector($this->admin(), assistant: 'Claude');
        $claude = $this->connectorToken;
        $this->actingAsConnector($this->admin(), assistant: 'ChatGPT');
        $chatgpt = $this->connectorToken;

        self::assertSame(0, Artisan::call('ai-connector:revoke', ['--force' => true]));

        $this->connectorRequest('tools/list', token: $claude)->assertUnauthorized();
        $this->connectorRequest('tools/list', token: $chatgpt)->assertUnauthorized();
        // The clients stay known: people connect again.
        self::assertSame(0, (int) DB::table('oauth_clients')->where('revoked', 1)->count());
    }

    public function test_the_revoke_command_with_a_client_revokes_that_client(): void
    {
        $this->actingAsConnector($this->admin());

        self::assertSame(0, Artisan::call('ai-connector:revoke', ['client' => $this->connectorClientId]));

        $this->callConnectorTool('whoami')->assertUnauthorized();
        self::assertSame(1, Artisan::call('ai-connector:revoke', ['client' => 'no-such-client']));
    }

    public function test_only_an_admin_revokes_everything(): void
    {
        $this->expectException(AuthorizationException::class);

        CommandBus::dispatch(new RevokeAllConnectionsCommand(User::factory()->create()));
    }

    public function test_blocking_a_user_refuses_their_connections_and_unblocking_brings_them_back(): void
    {
        $user = $this->admin();
        $this->actingAsConnector($user);

        self::assertSame(0, Artisan::call('ai-connector:block-user', ['email' => $user->email]));
        self::assertTrue($this->connectorCallFailed($this->callConnectorTool('whoami')->assertOk()));

        self::assertSame(0, Artisan::call('ai-connector:block-user', ['email' => $user->email, '--lift' => true]));
        self::assertFalse($this->connectorCallFailed($this->callConnectorTool('whoami')->assertOk()));
    }

    public function test_a_blocked_user_cannot_approve_a_new_connection(): void
    {
        $this->prepareConnector();
        $user = $this->admin();
        CommandBus::dispatch(new BlockConnectorUserCommand(null, $user->id, true));
        $clientId = (string) $this->postJson('/oauth/register', ['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']])->json('client_id');

        $this->actingAs($user)->get('/oauth/authorize?' . http_build_query([
            'response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback',
            'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256', 'state' => 's',
        ]))->assertForbidden();
    }

    public function test_blocking_an_unknown_user_by_email_fails_the_command(): void
    {
        self::assertSame(1, Artisan::call('ai-connector:block-user', ['email' => 'nobody@example.com']));
    }

    public function test_only_an_admin_blocks_a_user(): void
    {
        $this->expectException(AuthorizationException::class);

        CommandBus::dispatch(new BlockConnectorUserCommand(User::factory()->create(), $this->admin()->id, true));
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }
}
