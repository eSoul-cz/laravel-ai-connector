<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Tests\Feature;

use ESoul\LaravelAiConnector\Tests\TestCase;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\Passport;
use Orchestra\Testbench\Attributes\WithEnv;

/**
 * Passport 13 turns its device authorization grant on by default, but the package creates no `oauth_device_codes` table:
 * the scheduled `passport:purge` failed, and Passport's own routes offered a grant nobody reviewed.
 */
final class PassportDeviceGrantTest extends TestCase
{
    protected function setUp(): void {
        // Passport's defaults, as in a fresh process: the applications of earlier tests changed them.
        Passport::$deviceCodeGrantEnabled = true;
        Passport::$registersRoutes = true;

        parent::setUp();
    }

    /** @param  Application  $app */
    protected function defineEnvironment($app): void {
        parent::defineEnvironment($app);

        if (str_ends_with($this->name(), 'switched_off')) {
            $app->make(Repository::class)->set('ai-connector.enabled', false);
        }
    }

    public function test_the_token_purge_passes_on_the_packages_own_tables_even_with_the_connector_switched_off(): void {
        self::assertFalse(config('ai-connector.enabled'));
        self::assertFalse(Schema::hasTable('oauth_device_codes'));

        self::assertSame(0, Artisan::call('passport:purge'));
    }

    #[WithEnv('AI_CONNECTOR_KEEP_PASSPORT_ROUTES', 'true')]
    #[WithEnv('AI_CONNECTOR_OAUTH_PATH', 'ai/oauth')]
    public function test_passports_own_routes_offer_no_device_grant(): void {
        self::assertTrue(Route::has('passport.token'));
        self::assertFalse(Route::has('passport.device'));
        self::assertFalse(Route::has('passport.device.code'));
        self::assertFalse(Route::has('passport.device.authorizations.authorize'));
    }
}
