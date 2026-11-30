<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Tests\Feature;

use Closure;
use ESoul\LaravelAiConnector\AiConnector;
use ESoul\LaravelAiConnector\AiConnectorServiceProvider;
use ESoul\LaravelAiConnector\Tests\Fixtures\User;
use ESoul\LaravelAiConnector\Tests\TestCase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use LogicException;
use ReflectionMethod;

final class ProviderTest extends TestCase
{
    public function test_the_guard_is_configured_on_the_users_provider(): void {
        self::assertSame(['driver' => 'ai-connector'], config('auth.guards.ai-connector'));
        self::assertSame('users', AiConnector::userProvider());
    }

    /** @param  array<string, mixed>  $configuration */
    private function guardProvider(array $configuration): mixed {
        config(['auth.guards.ai-connector' => null, ...$configuration]);

        $provider = new AiConnectorServiceProvider($this->laravel());
        new ReflectionMethod($provider, 'registerGuardConfiguration')->invoke($provider);

        return AiConnector::userProvider();
    }

    public function test_the_guard_finds_users_in_the_provider_of_the_guard_that_approves_connections(): void {
        $staff = ['auth.guards.staff' => ['driver' => 'session', 'provider' => 'staff_users'], 'auth.providers.staff_users' => ['driver' => 'eloquent', 'model' => User::class]];

        // The token holds only an id: another provider could give it to another person.
        self::assertSame('staff_users', $this->guardProvider([...$staff, 'ai-connector.web_guard' => 'staff']));
        self::assertSame('staff_users', $this->guardProvider([...$staff, 'ai-connector.web_guard' => null, 'auth.defaults.guard' => 'staff']));
        self::assertSame('users', $this->guardProvider([...$staff, 'ai-connector.web_guard' => null, 'auth.defaults.guard' => 'web']));
        self::assertSame('other', $this->guardProvider([...$staff, 'ai-connector.web_guard' => 'staff', 'ai-connector.user_provider' => 'other']));
    }

    public function test_rolling_back_drops_only_the_tables_the_migration_created(): void {
        $tables = ['oauth_auth_codes', 'oauth_access_tokens', 'oauth_refresh_tokens', 'oauth_clients'];
        $file = __DIR__ . '/../../database/migrations/2026_11_29_000001_create_oauth_tables.php';

        // The database of this test had no OAuth tables: the migration created them and owns all four.
        self::assertEqualsCanonicalizing($tables, DB::table('ai_connector_owned_tables')->pluck('table_name')->all());

        // An application that used Passport first owns none of them, and keeps them (and their rows) when the migration is rolled back.
        DB::table('ai_connector_owned_tables')->delete();
        $this->migrate($file, 'down');
        foreach ($tables as $table) {
            self::assertTrue(Schema::hasTable($table), $table);
        }
        self::assertFalse(Schema::hasTable('ai_connector_owned_tables'));

        // Running it over those tables records no ownership, so the next rollback still leaves them.
        $this->migrate($file);
        self::assertSame(0, DB::table('ai_connector_owned_tables')->count());
        $this->migrate($file, 'down');
        self::assertTrue(Schema::hasTable('oauth_clients'));

        // Where the migration creates the tables itself, the rollback removes them.
        foreach ($tables as $table) {
            Schema::dropIfExists($table);
        }
        $this->migrate($file);
        $this->migrate($file, 'down');
        foreach ($tables as $table) {
            self::assertFalse(Schema::hasTable($table), $table);
        }
        self::assertFalse(Schema::hasTable('ai_connector_owned_tables'));
    }

    public function test_ownership_is_written_down_before_a_table_is_created_and_a_retry_keeps_it(): void {
        $tables = ['oauth_auth_codes', 'oauth_access_tokens', 'oauth_refresh_tokens', 'oauth_clients'];
        $file = __DIR__ . '/../../database/migrations/2026_11_29_000001_create_oauth_tables.php';

        $this->migrate($file, 'down');

        // The application had its own authorization codes table; an earlier run of the migration died right after it recorded
        // the clients table, before the table existed.
        Schema::create('oauth_auth_codes', static function (Blueprint $table): void {
            $table->char('id', 80)->primary();
        });
        Schema::create('ai_connector_owned_tables', static function (Blueprint $table): void {
            $table->string('table_name')->primary();
        });
        DB::table('ai_connector_owned_tables')->insert(['table_name' => 'oauth_clients']);

        $statements = [];
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            $statements[] = strtolower($query->sql . ' ' . implode(' ', array_map(static fn (mixed $binding): string => is_scalar($binding) ? (string) $binding : '', $query->bindings)));
        });

        $this->migrate($file);

        foreach (['oauth_access_tokens', 'oauth_refresh_tokens', 'oauth_clients'] as $table) {
            $record = $this->firstStatement($statements, fn (string $sql): bool => str_contains($sql, 'ai_connector_owned_tables') && str_starts_with($sql, 'insert') && str_ends_with($sql, ' ' . $table), $table);
            $create = $this->firstStatement($statements, static fn (string $sql): bool => str_starts_with($sql, 'create table') && str_contains($sql, '"' . $table . '"'), $table);

            self::assertLessThan($create, $record, "{$table} is recorded before it is created");
        }

        self::assertEqualsCanonicalizing(['oauth_access_tokens', 'oauth_refresh_tokens', 'oauth_clients'], DB::table('ai_connector_owned_tables')->pluck('table_name')->all());

        $this->migrate($file, 'down');

        self::assertTrue(Schema::hasTable('oauth_auth_codes'), 'the table of the application stays');
        foreach (array_diff($tables, ['oauth_auth_codes']) as $table) {
            self::assertFalse(Schema::hasTable($table), $table);
        }
    }

    /**
     * @param  list<string>  $statements
     * @param  Closure(string): bool  $matches
     */
    private function firstStatement(array $statements, Closure $matches, string $table): int {
        foreach ($statements as $index => $sql) {
            if ($matches($sql)) {
                return $index;
            }
        }

        self::fail("No statement for {$table}.");
    }

    public function test_the_provider_is_discoverable_by_composer(): void {
        $composer = (string) file_get_contents(__DIR__ . '/../../composer.json');

        self::assertStringContainsString('"providers": [' . "\n" . '                "ESoul\\\\LaravelAiConnector\\\\AiConnectorServiceProvider"', $composer);
    }

    public function test_the_routes_exist_under_the_configured_prefix(): void {
        foreach (['ai-connector.protected-resource', 'ai-connector.authorization-server', 'ai-connector.register', 'ai-connector.token', 'ai-connector.authorize', 'ai-connector.approve', 'ai-connector.deny'] as $name) {
            self::assertTrue(Route::has($name), $name);
        }

        self::assertSame('oauth/token', Route::getRoutes()->getByName('ai-connector.token')?->uri());
    }

    public function test_the_oauth_tables_and_the_connector_columns_are_migrated(): void {
        foreach (['oauth_auth_codes', 'oauth_access_tokens', 'oauth_refresh_tokens', 'oauth_clients'] as $table) {
            self::assertTrue(Schema::hasTable($table), $table);
        }

        self::assertTrue(Schema::hasColumns('oauth_access_tokens', ['resource', 'scopes', 'revoked']));
        self::assertTrue(Schema::hasColumns('oauth_clients', ['registration', 'metadata_url', 'last_used_at', 'provider', 'redirect_uris']));
    }

    public function test_the_migrations_run_on_tables_that_passports_own_migrations_created(): void {
        foreach (['oauth_auth_codes', 'oauth_access_tokens', 'oauth_refresh_tokens', 'oauth_clients'] as $table) {
            Schema::dropIfExists($table);
        }

        foreach ((array) glob(__DIR__ . '/../../vendor/laravel/passport/database/migrations/2016_*.php') as $file) {
            $this->migrate((string) $file);
        }

        foreach ((array) glob(__DIR__ . '/../../database/migrations/*.php') as $file) {
            // Twice: a project may run the migration again after a failed deploy.
            $this->migrate((string) $file);
            $this->migrate((string) $file);
        }

        self::assertTrue(Schema::hasColumn('oauth_access_tokens', 'resource'));
        self::assertTrue(Schema::hasColumn('oauth_clients', 'metadata_url'));
    }

    private function migrate(string $file, string $method = 'up'): void {
        $migration = require $file;
        self::assertInstanceOf(Migration::class, $migration);
        new ReflectionMethod($migration, $method)->invoke($migration);
    }

    public function test_the_config_and_the_migrations_can_be_published(): void {
        self::assertNotSame([], ServiceProvider::pathsToPublish(AiConnectorServiceProvider::class, 'ai-connector-config'));
        self::assertNotSame([], ServiceProvider::pathsToPublish(AiConnectorServiceProvider::class, 'ai-connector-migrations'));
    }

    public function test_the_prune_command_is_registered(): void {
        self::assertArrayHasKey('ai-connector:prune-clients', Artisan::all());
    }

    public function test_the_scheduler_can_be_left_to_the_project(): void {
        $source = (string) file_get_contents(__DIR__ . '/../../src/AiConnectorServiceProvider.php');

        self::assertStringContainsString("'ai-connector.schedule'", $source);
        self::assertTrue(config('ai-connector.schedule'));
    }

    public function test_the_package_does_not_share_a_prefix_with_passports_own_routes(): void {
        config(['ai-connector.keep_passport_routes' => true, 'passport.path' => 'oauth', 'ai-connector.oauth_path' => 'oauth']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('/both use the prefix \[oauth\]/');

        new AiConnectorServiceProvider($this->laravel())->boot();
    }

    public function test_another_prefix_is_fine_next_to_passports_routes(): void {
        config(['ai-connector.keep_passport_routes' => true, 'passport.path' => 'oauth', 'ai-connector.oauth_path' => 'ai/oauth']);

        $provider = new AiConnectorServiceProvider($this->laravel());
        $method = new ReflectionMethod($provider, 'assertNoRouteClash');
        $method->invoke($provider);

        $this->expectNotToPerformAssertions();
    }
}
