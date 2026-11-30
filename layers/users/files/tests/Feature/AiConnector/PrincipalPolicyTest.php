<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector;

use App\Application\Contract\AiConnector\ConnectorPrincipalPolicy;
use App\Application\Dto\AiConnector\AssistantConnection;
use App\Domain\AiConnector\ConnectionNotFound;
use App\Domain\AiConnector\ConnectorLevel;
use App\Domain\AiConnector\ConnectorPrincipal;
use App\Domain\CQRS\Command\AiConnector\BlockConnectorUserCommand;
use App\Domain\CQRS\Command\AiConnector\RevokeAllConnectionsCommand;
use App\Domain\CQRS\Command\AiConnector\RevokeAssistantConnectionCommand;
use App\Domain\CQRS\Query\AiConnector\ListAssistantConnectionsQuery;
use App\Infrastructure\AiConnector\ConnectorAccess;
use App\Infrastructure\AiConnector\UserPrincipalPolicy;
use App\Infrastructure\Models\ConnectorToolCall;
use App\Infrastructure\Models\ConnectorUserBlock;
use App\Infrastructure\Models\User;
use ESoul\LaravelAiConnector\AiConnector;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\Support\AiConnector\FakePrincipal;
use Tests\Support\AiConnector\FakePrincipalPolicy;
use Tests\Support\AiConnector\InteractsWithConnector;
use Tests\TestCase;

/**
 * The principal contract: the default policy keeps what the connector always did (administrators of `users`, `is_admin`, `name`), and a
 * second kind of principal in another table (FakePrincipal, auth provider `fake_principals`) can connect, is blocked, listed and
 * audited by its provider and id, while a customer with the same id is not affected.
 */
final class PrincipalPolicyTest extends TestCase
{
    use InteractsWithConnector;

    private const string FAKE = 'fake_principals';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('ai_connector_fake_principals', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('role');
        });
    }

    public function test_the_default_policy_is_the_administrators_of_users(): void
    {
        $this->prepareConnector();
        $policy = app(ConnectorPrincipalPolicy::class);
        $admin = User::factory()->create(['is_admin' => true, 'name' => 'Ada Admin']);
        $person = User::factory()->create(['is_admin' => false]);

        self::assertInstanceOf(UserPrincipalPolicy::class, $policy);
        self::assertTrue($policy->mayConnect($admin));
        self::assertTrue($policy->isAdministrator($admin));
        self::assertSame('Ada Admin', $policy->displayName($admin));
        self::assertFalse($policy->mayConnect($person));
        self::assertFalse($policy->isAdministrator($person));
        self::assertTrue(Gate::forUser($admin)->allows(config()->string('ai-connector.ability')));
        self::assertFalse(Gate::forUser($person)->allows(config()->string('ai-connector.ability')));
        self::assertTrue(AiConnector::mayConnect($admin));
        self::assertFalse(AiConnector::mayConnect($person));
        self::assertSame($admin->id, $policy->find($admin->id)?->getAuthIdentifier());
        self::assertNull($policy->find(0));
        self::assertSame($admin->id, $policy->findByEmail($admin->email)?->getAuthIdentifier());
        self::assertSame([$admin->id => 'Ada Admin'], $policy->displayNames([$admin->id, 0]));
        self::assertSame('users', ConnectorPrincipal::provider());
    }

    public function test_a_principal_of_another_kind_is_nobody_for_the_default_policy(): void
    {
        $policy = app(ConnectorPrincipalPolicy::class);
        $owner = $this->principal('owner');

        self::assertFalse($policy->mayConnect($owner));
        self::assertFalse($policy->isAdministrator($owner));
        self::assertSame('', $policy->displayName($owner));
    }

    public function test_the_policy_is_the_class_the_configuration_names(): void
    {
        config()->set('ai-connector.principal_policy', FakePrincipalPolicy::class);
        app()->forgetInstance(ConnectorPrincipalPolicy::class);

        self::assertInstanceOf(FakePrincipalPolicy::class, app(ConnectorPrincipalPolicy::class));

        config()->set('ai-connector.principal_policy', User::class);
        app()->forgetInstance(ConnectorPrincipalPolicy::class);

        $this->expectException(LogicException::class);

        app(ConnectorPrincipalPolicy::class);
    }

    public function test_a_principal_of_another_provider_connects_calls_and_is_audited_by_provider_and_id(): void
    {
        $owner = $this->principal('owner', 'Olga Owner');
        $this->useProvider(self::FAKE);

        $this->actingAsConnector($owner, ConnectorLevel::Propose)
            ->callConnectorTool('whoami')
            ->assertOk()
            ->assertJsonPath('result.structuredContent.name', 'Olga Owner')
            ->assertJsonPath('result.structuredContent.level', 'propose');

        $call = ConnectorToolCall::query()->firstOrFail();
        self::assertSame(self::FAKE, $call->user_provider);
        self::assertSame($owner->id, $call->user_id);
        self::assertSame('succeeded', $call->status->value);
        self::assertSame(self::FAKE, DB::table('oauth_access_tokens')->value('user_provider'));
    }

    public function test_the_policy_is_asked_on_every_call_and_at_the_consent_step(): void
    {
        $clerk = $this->principal('clerk');
        $this->useProvider(self::FAKE);
        $this->actingAsConnector($clerk);

        self::assertFalse($this->connectorCallFailed($this->callConnectorTool('whoami')->assertOk()));
        self::assertTrue(AiConnector::mayConnect($clerk));

        // The rights are taken away: the assistants of the principal stop at once, and the consent step refuses them too.
        $clerk->forceFill(['role' => 'visitor'])->save();

        self::assertTrue($this->connectorCallFailed($this->callConnectorTool('whoami')->assertOk()));
        $this->assertDatabaseHas('ai_connector_tool_calls', ['user_provider' => self::FAKE, 'status' => 'denied', 'detail' => 'not_permitted']);
        self::assertFalse(AiConnector::mayConnect($clerk->refresh()));
    }

    public function test_a_principal_is_blocked_by_provider_and_id_and_a_customer_with_the_same_id_is_not(): void
    {
        [$customer, $owner] = $this->collidingPair();

        $this->useProvider(self::FAKE);
        $ownerToken = $this->tokenOf($owner);
        CommandBus::dispatch(new BlockConnectorUserCommand($owner, $owner->id, true));

        self::assertTrue(ConnectorUserBlock::blocks(self::FAKE, $owner->id));
        self::assertFalse(ConnectorUserBlock::blocks('users', $customer->id));
        self::assertTrue($this->connectorCallFailed($this->callConnectorTool('whoami', token: $ownerToken)->assertOk()));
        $this->assertDatabaseHas('ai_connector_tool_calls', ['user_provider' => self::FAKE, 'detail' => 'user_blocked']);

        $this->useProvider('users');
        $customerToken = $this->tokenOf($customer);

        self::assertFalse($this->connectorCallFailed($this->callConnectorTool('whoami', token: $customerToken)->assertOk()));
        self::assertSame('users', ConnectorToolCall::query()->latest('id')->firstOrFail()->user_provider);

        // The block is lifted for the principal of its provider only.
        $this->useProvider(self::FAKE);
        CommandBus::dispatch(new BlockConnectorUserCommand(null, $owner->id, false));

        self::assertFalse(ConnectorUserBlock::blocks(self::FAKE, $owner->id));
        self::assertFalse($this->connectorCallFailed($this->callConnectorTool('whoami', token: $ownerToken)->assertOk()));
    }

    public function test_a_block_of_a_customer_does_not_touch_the_principal_with_the_same_id(): void
    {
        [$customer, $owner] = $this->collidingPair();
        $this->useProvider('users');
        CommandBus::dispatch(new BlockConnectorUserCommand(null, $customer->id, true));

        $this->useProvider(self::FAKE);
        $token = $this->tokenOf($owner);

        self::assertFalse(ConnectorUserBlock::blocks(self::FAKE, $owner->id));
        self::assertFalse($this->connectorCallFailed($this->callConnectorTool('whoami', token: $token)->assertOk()));
        self::assertSame([], app(ConnectorAccess::class)->blockedPrincipals());

        $this->useProvider('users');

        self::assertSame([$customer->id => $customer->name], app(ConnectorAccess::class)->blockedPrincipals());
    }

    public function test_the_principals_that_can_still_be_blocked_are_those_of_the_provider_who_are_not_blocked(): void
    {
        [$customer, $owner] = $this->collidingPair();
        $clerk = $this->principal('clerk', 'Carl Clerk');
        $this->useProvider(self::FAKE);
        CommandBus::dispatch(new BlockConnectorUserCommand(null, $owner->id, true));

        self::assertSame([$clerk->id => 'Carl Clerk'], app(ConnectorAccess::class)->blockablePrincipals());

        $this->useProvider('users');

        self::assertArrayHasKey($customer->id, app(ConnectorAccess::class)->blockablePrincipals());
    }

    public function test_only_a_principal_of_the_configured_provider_can_be_blocked(): void
    {
        $customer = User::factory()->create(['is_admin' => true]);
        $this->useProvider(self::FAKE);

        $this->expectException(ModelNotFoundException::class);

        CommandBus::dispatch(new BlockConnectorUserCommand(null, $customer->id + 1000, true));
    }

    public function test_the_connections_are_listed_by_provider_with_the_names_of_that_provider(): void
    {
        [$customer, $owner] = $this->collidingPair();
        $this->useProvider('users');
        $this->actingAsConnector($customer, assistant: 'Claude of the customer');
        $this->useProvider(self::FAKE);
        $this->actingAsConnector($owner, assistant: 'Claude of the staff');

        $connections = $this->connections($owner, everybody: true);

        self::assertSame(['Claude of the staff'], array_map(static fn (AssistantConnection $connection): string => $connection->clientName, $connections));
        self::assertSame($owner->name, $connections[0]->userName);
        self::assertFalse($connections[0]->userBlocked);

        $this->useProvider('users');

        $connections = $this->connections($customer, everybody: true);

        self::assertSame(['Claude of the customer'], array_map(static fn (AssistantConnection $connection): string => $connection->clientName, $connections));
        self::assertSame($customer->name, $connections[0]->userName);
    }

    public function test_the_blocked_flag_and_the_last_use_of_a_connection_are_those_of_its_provider(): void
    {
        [$customer, $owner] = $this->collidingPair();
        $this->useProvider('users');
        $this->actingAsConnector($customer);
        $this->callConnectorTool('whoami')->assertOk();
        $this->useProvider(self::FAKE);
        $this->actingAsConnector($owner);
        CommandBus::dispatch(new BlockConnectorUserCommand(null, $owner->id, true));

        $connections = $this->connections($owner, everybody: true);

        self::assertCount(1, $connections);
        self::assertTrue($connections[0]->userBlocked);
        self::assertNull($connections[0]->lastUsedAt, 'the call of the customer with the same id is not the principal\'s');
    }

    public function test_a_connection_is_revoked_for_the_principal_of_its_provider_only(): void
    {
        [$customer, $owner] = $this->collidingPair();
        $this->useProvider('users');
        $this->actingAsConnector($customer);
        $clientId = (string) $this->connectorClientId;
        // The same assistant, connected by the staff member with the same id.
        DB::table('oauth_access_tokens')->insert([
            'id' => 'staff-token', 'user_id' => $owner->id, 'user_provider' => self::FAKE, 'client_id' => $clientId,
            'scopes' => '["read"]', 'revoked' => 0, 'resource' => url('/mcp'), 'expires_at' => now()->addHour(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->useProvider(self::FAKE);
        CommandBus::dispatch(new RevokeAssistantConnectionCommand($owner, $owner->id, $clientId));

        self::assertSame(1, DB::table('oauth_access_tokens')->where('revoked', 1)->count());
        self::assertTrue((bool) DB::table('oauth_access_tokens')->where('id', 'staff-token')->value('revoked'));
        self::assertFalse((bool) DB::table('oauth_access_tokens')->where('user_provider', 'users')->value('revoked'));
    }

    public function test_a_block_is_written_for_its_provider_and_id_only(): void
    {
        [$customer, $owner] = $this->collidingPair();
        $clerk = $this->principal('clerk');
        $this->useProvider(self::FAKE);
        CommandBus::dispatch(new BlockConnectorUserCommand(null, $owner->id, true));
        CommandBus::dispatch(new BlockConnectorUserCommand(null, $clerk->id, true));
        $this->useProvider('users');
        CommandBus::dispatch(new BlockConnectorUserCommand(null, $customer->id, true));
        DB::table('ai_connector_user_blocks')->update(['blocked_at' => '2020-01-01 00:00:00', 'blocked_by' => 99]);

        // Blocking one again changes its own row and no other.
        CommandBus::dispatch(new BlockConnectorUserCommand(null, $customer->id, true));

        self::assertSame(3, DB::table('ai_connector_user_blocks')->count());
        self::assertNotSame('2020-01-01 00:00:00', DB::table('ai_connector_user_blocks')->where('user_provider', 'users')->value('blocked_at'));
        self::assertSame(2, DB::table('ai_connector_user_blocks')->where('user_provider', self::FAKE)->where('blocked_at', '2020-01-01 00:00:00')->where('blocked_by', 99)->count());
    }

    public function test_an_actor_of_another_provider_with_the_id_of_the_owner_is_not_the_owner(): void
    {
        [$customer, $owner] = $this->collidingPair();
        $this->useProvider(self::FAKE);
        $this->actingAsConnector($owner);
        $clientId = (string) $this->connectorClientId;
        // The page hands over the user of the default guard (a customer who is no administrator of the staff policy), not the staff member.
        $stranger = $customer;

        self::assertSame([], $this->connections($stranger));

        try {
            CommandBus::dispatch(new RevokeAssistantConnectionCommand($stranger, $owner->id, $clientId));
            self::fail('A customer with the staff member\'s id revoked the connection.');
        } catch (ConnectionNotFound) {
            // Expected.
        }

        self::assertFalse((bool) DB::table('oauth_access_tokens')->value('revoked'));
        self::assertSame(1, CommandBus::dispatch(new RevokeAssistantConnectionCommand($owner, $owner->id, $clientId)));
    }

    public function test_the_policy_decides_who_administers(): void
    {
        $owner = $this->principal('owner');
        $clerk = $this->principal('clerk');
        $this->useProvider(self::FAKE);
        $this->actingAsConnector($clerk);

        self::assertCount(1, $this->connections($owner, everybody: true));

        try {
            $this->connections($clerk, everybody: true);
            self::fail('A clerk does not list everybody\'s connections.');
        } catch (AuthorizationException) {
            // Expected.
        }

        $this->expectException(AuthorizationException::class);

        CommandBus::dispatch(new RevokeAllConnectionsCommand($clerk));
    }

    public function test_an_administrator_of_the_policy_revokes_everything(): void
    {
        $owner = $this->principal('owner');
        $clerk = $this->principal('clerk');
        $this->useProvider(self::FAKE);
        $this->actingAsConnector($clerk);

        self::assertSame(1, CommandBus::dispatch(new RevokeAllConnectionsCommand($owner)));
        $this->callConnectorTool('whoami')->assertUnauthorized();
    }

    public function test_the_console_command_blocks_a_principal_of_the_configured_provider_by_email(): void
    {
        $owner = $this->principal('owner');
        $this->useProvider(self::FAKE);

        self::assertSame(0, Artisan::call('ai-connector:block-user', ['email' => $owner->email]));
        self::assertTrue(ConnectorUserBlock::blocks(self::FAKE, $owner->id));
        self::assertSame(0, Artisan::call('ai-connector:block-user', ['email' => $owner->email, '--lift' => true]));
        self::assertFalse(ConnectorUserBlock::blocks(self::FAKE, $owner->id));
        self::assertSame(1, Artisan::call('ai-connector:block-user', ['email' => 'nobody@example.com']));
    }

    public function test_the_principal_id_is_an_integer_or_nothing(): void
    {
        $user = User::factory()->create();
        $other = $this->withIdentifier('0b5a8c5e-3f0a-4a8e-9a53-2f6c2b7b9d11');

        self::assertSame($user->id, ConnectorPrincipal::id($user));
        self::assertNull(ConnectorPrincipal::id($other));
        self::assertSame(7, ConnectorPrincipal::id($this->withIdentifier(7)));
        self::assertSame(7, ConnectorPrincipal::id($this->withIdentifier('7')));
        self::assertSame(PHP_INT_MAX, ConnectorPrincipal::id($this->withIdentifier((string) PHP_INT_MAX)));
        // Past the integer range, with leading zeros, negative: no id, never another number.
        self::assertNull(ConnectorPrincipal::id($this->withIdentifier('9223372036854775808')));
        self::assertNull(ConnectorPrincipal::id($this->withIdentifier('007')));
        self::assertNull(ConnectorPrincipal::id($this->withIdentifier(-3)));
        self::assertFalse(app(ConnectorAccess::class)->mayConnect($other));
    }

    private function withIdentifier(int|string $identifier): Authenticatable
    {
        return new class($identifier) implements Authenticatable
        {
            public function __construct(private readonly int|string $identifier) {}

            public function getAuthIdentifierName(): string
            {
                return 'id';
            }

            public function getAuthIdentifier(): int|string
            {
                return $this->identifier;
            }

            public function getAuthPasswordName(): string
            {
                return 'password';
            }

            public function getAuthPassword(): string
            {
                return '';
            }

            public function getRememberToken(): string
            {
                return '';
            }

            public function setRememberToken($value): void {}

            public function getRememberTokenName(): string
            {
                return '';
            }
        };
    }

    /** Points the connector at the principals of a provider: the guard's provider, the approving guard and the policy that goes with it. */
    private function useProvider(string $provider): void
    {
        config([
            'auth.providers.' . self::FAKE => ['driver' => 'eloquent', 'model' => FakePrincipal::class],
            'auth.guards.fake' => ['driver' => 'session', 'provider' => self::FAKE],
            'ai-connector.user_provider' => $provider,
            'ai-connector.web_guard' => $provider === self::FAKE ? 'fake' : null,
        ]);
        app('auth')->forgetGuards();
        $this->useConnectorPrincipalPolicy($provider === self::FAKE ? new FakePrincipalPolicy() : new UserPrincipalPolicy());
    }

    private function principal(string $role, string $name = 'Principal', ?int $id = null): FakePrincipal
    {
        $attributes = ['name' => $name, 'email' => uniqid('principal-', true) . '@example.com', 'role' => $role];

        return FakePrincipal::query()->forceCreate($id === null ? $attributes : ['id' => $id, ...$attributes]);
    }

    /** @return array{0: User, 1: FakePrincipal} a customer who is an admin and a staff owner with the same id */
    private function collidingPair(): array
    {
        $customer = User::factory()->create(['is_admin' => true]);
        $owner = $this->principal('owner', 'Olga Owner', $customer->id);
        self::assertSame($customer->id, $owner->id);

        return [$customer, $owner];
    }

    private function tokenOf(Authenticatable $principal): string
    {
        $this->actingAsConnector($principal, ConnectorLevel::Propose);

        return (string) $this->connectorToken;
    }

    /** @return list<AssistantConnection> */
    private function connections(Authenticatable $actor, bool $everybody = false): array
    {
        /** @var list<AssistantConnection> $connections */
        $connections = QueryBus::execute(new ListAssistantConnectionsQuery($actor, $everybody));

        return $connections;
    }
}
