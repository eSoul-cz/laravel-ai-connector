<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Tests\Feature;

use ESoul\LaravelAiConnector\AiConnector;
use ESoul\LaravelAiConnector\Auth\ConnectorGuard;
use ESoul\LaravelAiConnector\Tests\Fixtures\Staff;
use ESoul\LaravelAiConnector\Tests\Fixtures\User;
use ESoul\LaravelAiConnector\Tests\TestCase;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;

/**
 * Two kinds of principal with colliding ids (customers in `users`, staff in `staff`): a token is bound to the provider it was issued
 * for, and the guard finds its user in the provider that is configured when the guard is created, not when the package registered.
 */
final class UserProviderTest extends TestCase
{
    protected function setUp(): void {
        parent::setUp();

        Schema::create('staff', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->timestamps();
        });
    }

    /** The staff sign in with the session guard `staff`, which an application provider or the environment sets after the package registered. */
    private function useStaffProvider(bool $asWebGuard = true): void {
        config([
            'auth.providers.staff_users' => ['driver' => 'eloquent', 'model' => Staff::class],
            'auth.guards.staff' => ['driver' => 'session', 'provider' => 'staff_users'],
        ]);

        if ($asWebGuard) {
            config(['ai-connector.web_guard' => 'staff', 'auth.defaults.guard' => 'staff']);
        }

        $this->forgetGuards();
    }

    private function staff(string $name = 'Bob'): Staff {
        return Staff::query()->firstOrCreate(['email' => strtolower($name) . '@example.com'], ['name' => $name, 'password' => 'secret']);
    }

    /** @return array<array-key, mixed> */
    private function whoami(string $token): array {
        $text = $this->mcp($token, 'tools/call', ['name' => 'whoami', 'arguments' => (object) []])->assertOk()->json('result.content.0.text');
        $decoded = json_decode(is_string($text) ? $text : '', true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    public function test_the_guard_uses_the_provider_that_is_configured_after_the_package_registered(): void {
        $guard = Auth::guard(AiConnector::GUARD);
        self::assertInstanceOf(ConnectorGuard::class, $guard);
        self::assertSame('users', AiConnector::userProvider());

        $this->useStaffProvider(asWebGuard: false);
        config(['ai-connector.user_provider' => 'staff_users']);
        $this->forgetGuards();

        self::assertSame('staff_users', AiConnector::userProvider());
        $guard = Auth::guard(AiConnector::GUARD);
        self::assertInstanceOf(ConnectorGuard::class, $guard);
        $provider = $guard->getProvider();
        self::assertInstanceOf(EloquentUserProvider::class, $provider);
        self::assertSame(Staff::class, $provider->getModel());
    }

    public function test_the_web_guard_set_after_the_package_registered_decides_the_provider(): void {
        $this->useStaffProvider();

        self::assertSame('staff_users', AiConnector::userProvider());
        $guard = Auth::guard(AiConnector::GUARD);
        self::assertInstanceOf(ConnectorGuard::class, $guard);
        $provider = $guard->getProvider();
        self::assertInstanceOf(EloquentUserProvider::class, $provider);
        self::assertSame(Staff::class, $provider->getModel());
    }

    public function test_a_guard_the_application_defined_keeps_its_provider(): void {
        $this->useStaffProvider(asWebGuard: false);
        config(['auth.guards.ai-connector' => ['driver' => 'ai-connector', 'provider' => 'staff_users'], 'ai-connector.user_provider' => 'users']);

        self::assertSame('staff_users', AiConnector::userProvider());
    }

    public function test_an_explicit_guard_provider_wins_even_when_it_is_the_default_one(): void {
        $this->useStaffProvider(asWebGuard: false);
        config(['auth.guards.ai-connector' => ['driver' => 'ai-connector', 'provider' => 'users'], 'ai-connector.user_provider' => 'staff_users']);

        self::assertSame('users', AiConnector::userProvider());
        $guard = Auth::guard(AiConnector::GUARD);
        self::assertInstanceOf(ConnectorGuard::class, $guard);
        $provider = $guard->getProvider();
        self::assertInstanceOf(EloquentUserProvider::class, $provider);
        self::assertSame(User::class, $provider->getModel());
    }

    public function test_a_staff_member_connects_and_the_token_finds_the_staff_member(): void {
        $customer = $this->user();
        $staff = $this->staff();
        self::assertSame($customer->id, $staff->id, 'the ids collide on purpose');

        $this->useStaffProvider();
        $token = $this->connect($staff);

        self::assertSame('staff_users', DB::table('oauth_access_tokens')->value('user_provider'));
        self::assertSame($staff->id, $this->whoami($token)['user']);

        $this->forgetGuards();
        $this->laravel()->instance('request', Request::create('/mcp', 'POST', server: ['HTTP_AUTHORIZATION' => "Bearer {$token}"]));
        self::assertInstanceOf(Staff::class, Auth::guard(AiConnector::GUARD)->user());
    }

    public function test_a_token_of_one_provider_never_finds_the_user_of_another_provider_with_the_same_id(): void {
        $customer = $this->user();
        $staff = $this->staff();
        $customerToken = $this->connect($customer);
        self::assertSame('users', DB::table('oauth_access_tokens')->value('user_provider'));

        // The configuration changes to the staff provider, where id 1 is somebody else: the customer's token must not become that person.
        $this->useStaffProvider();
        $this->mcp($customerToken, 'tools/list')->assertUnauthorized()->assertJsonPath('error', 'invalid_token');

        // And the other way round.
        $staffToken = $this->connect($staff);
        self::assertSame($staff->id, $this->whoami($staffToken)['user']);

        config(['ai-connector.web_guard' => null, 'auth.defaults.guard' => 'web', 'ai-connector.user_provider' => null]);
        $this->forgetGuards();
        self::assertSame('users', AiConnector::userProvider());
        $this->mcp($staffToken, 'tools/list')->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
        self::assertSame($customer->id, $this->whoami($customerToken)['user']);
    }

    public function test_a_refresh_token_of_another_provider_gives_no_new_token(): void {
        $this->connect($this->user());
        $this->useStaffProvider();
        $this->staff();

        $this->postJson('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $this->clientId, 'refresh_token' => $this->refreshToken])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');

        self::assertSame(1, DB::table('oauth_access_tokens')->count());
    }

    public function test_a_token_that_names_no_provider_is_refused_and_so_is_its_refresh(): void {
        $user = $this->user();
        $token = $this->connect($user);
        DB::table('oauth_access_tokens')->update(['user_provider' => null]);

        $this->mcp($token, 'tools/call', ['name' => 'whoami', 'arguments' => (object) []])->assertUnauthorized();
        $this->postJson('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $this->clientId, 'refresh_token' => $this->refreshToken])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');
    }

    public function test_the_migration_gives_the_tokens_of_before_the_column_the_configured_provider(): void {
        $this->connect($this->user());
        DB::table('oauth_access_tokens')->update(['user_provider' => null]);
        config(['ai-connector.user_provider' => 'users']);

        $migration = require dirname(__DIR__, 2) . '/database/migrations/2026_11_30_000001_add_user_provider_to_oauth_access_tokens.php';
        self::assertInstanceOf(Migration::class, $migration);
        new ReflectionMethod($migration, 'up')->invoke($migration);

        self::assertSame(['users'], DB::table('oauth_access_tokens')->pluck('user_provider')->unique()->all());
    }
}
