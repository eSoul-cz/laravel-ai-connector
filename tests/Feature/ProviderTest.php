<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Tests\Feature;

use ESoul\LaravelAiConnector\AiConnectorServiceProvider;
use ESoul\LaravelAiConnector\Tests\TestCase;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use LogicException;
use ReflectionMethod;

final class ProviderTest extends TestCase
{
    public function test_the_guard_is_configured_on_the_users_provider(): void {
        self::assertSame(['driver' => 'ai-connector', 'provider' => 'users'], config('auth.guards.ai-connector'));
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

    private function migrate(string $file): void {
        $migration = require $file;
        self::assertInstanceOf(Migration::class, $migration);
        new ReflectionMethod($migration, 'up')->invoke($migration);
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
