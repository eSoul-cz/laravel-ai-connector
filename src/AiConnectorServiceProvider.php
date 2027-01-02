<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector;

use ESoul\LaravelAiConnector\Auth\ConnectorGuard;
use ESoul\LaravelAiConnector\Console\PruneClientsCommand;
use ESoul\LaravelAiConnector\Http\Middleware\AuthenticateConnector;
use ESoul\LaravelAiConnector\Http\Middleware\EnsureEnabled;
use ESoul\LaravelAiConnector\Oauth\AccessTokenRepository;
use ESoul\LaravelAiConnector\Oauth\ClientRepository;
use ESoul\LaravelAiConnector\Oauth\PendingAuthorizations;
use ESoul\LaravelAiConnector\Oauth\RefreshTokenRepository;
use ESoul\LaravelAiConnector\Oauth\ScopeRepository;
use ESoul\LaravelAiConnector\Oauth\Server;
use ESoul\LaravelAiConnector\Registration\ClientMetadataResolver;
use ESoul\LaravelAiConnector\Registration\ClientStore;
use ESoul\LaravelAiConnector\Registration\RedirectUriPolicy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Bridge\AuthCodeRepository;
use Laravel\Passport\Passport;
use League\OAuth2\Server\ResourceServer;
use LogicException;

/**
 * Registers the guard, the routes (discovery, authorize, token, register), the OAuth migrations, the commands and the
 * limiters of the connector. It has no consent screen, no tools and no audit log: those belong to the application.
 */
final class AiConnectorServiceProvider extends ServiceProvider
{
    public function register(): void {
        $this->mergeConfigFrom(__DIR__ . '/../config/ai-connector.php', 'ai-connector');

        // Passport's own routes would be a second OAuth surface nobody reviewed; a project that needs them opts back in.
        if ( ! config()->boolean('ai-connector.keep_passport_routes')) {
            Passport::ignoreRoutes();
        }

        // The package offers no device grant and creates no oauth_device_codes table, yet Passport 13 turns the grant on
        // by default: its routes, and the scheduled passport:purge would fail on the missing table. Set before Passport
        // boots, whether the connector is enabled or not; an application that wants the grant turns it on again later.
        Passport::$deviceCodeGrantEnabled = false;

        $this->registerGuardConfiguration();
        $this->registerServices();
    }

    public function boot(): void {
        $this->assertNoRouteClash();

        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
        $this->loadRoutesFrom(__DIR__ . '/../routes/oauth.php');

        $this->registerMiddleware();
        $this->registerGuard();
        $this->registerRateLimiters();
        $this->registerSchedule();

        if ($this->app->runningInConsole()) {
            $this->commands([PruneClientsCommand::class]);

            $this->publishes([__DIR__ . '/../config/ai-connector.php' => config_path('ai-connector.php')], 'ai-connector-config');
            $this->publishesMigrations([__DIR__ . '/../database/migrations' => database_path('migrations')], 'ai-connector-migrations');
        }
    }

    private function registerGuardConfiguration(): void {
        if (config('auth.guards.' . AiConnector::GUARD) !== null) {
            return;
        }

        // No provider is written here: a guard the application defines names its own, and the package's one asks
        // AiConnector::userProvider() when it is created, so `user_provider` and `web_guard` set later still count.
        config()->set('auth.guards.' . AiConnector::GUARD, ['driver' => AiConnector::GUARD]);
    }

    private function registerServices(): void {
        $this->app->singleton(ClientStore::class);
        $this->app->singleton(RedirectUriPolicy::class, static fn (): RedirectUriPolicy => RedirectUriPolicy::fromConfig());
        $this->app->singleton(ClientMetadataResolver::class, static function (Container $app): ClientMetadataResolver {
            $store = config('ai-connector.client_metadata.cache_store');
            $hosts = array_values(array_filter(
                config()->array('ai-connector.client_metadata.allowed_hosts', []),
                static fn (mixed $host): bool => is_string($host) && $host !== '',
            ));

            return new ClientMetadataResolver(
                cache: Cache::store(is_string($store) ? $store : null),
                clients: $app->make(ClientStore::class),
                redirects: $app->make(RedirectUriPolicy::class),
                allowedHosts: array_map(strtolower(...), $hosts),
                maxBytes: config()->integer('ai-connector.client_metadata.max_bytes', 10_240),
                timeoutSeconds: config()->integer('ai-connector.client_metadata.timeout_seconds', 5),
                cacheTtlSeconds: config()->integer('ai-connector.client_metadata.cache_ttl_seconds', 3600),
            );
        });

        $this->app->singleton(PendingAuthorizations::class, static function (): PendingAuthorizations {
            $store = config('ai-connector.consent.cache_store');

            return new PendingAuthorizations(
                Cache::store(is_string($store) && $store !== '' ? $store : null),
                max(config()->integer('ai-connector.consent_ttl_minutes', 10), 1),
            );
        });

        $this->app->singleton(ClientRepository::class);
        $this->app->singleton(ScopeRepository::class);
        $this->app->singleton(AccessTokenRepository::class);
        $this->app->singleton(RefreshTokenRepository::class, static fn (Container $app): RefreshTokenRepository => new RefreshTokenRepository(
            $app->make(Dispatcher::class),
            max(config()->integer('ai-connector.tokens.connection_ttl_days', 90), 1),
        ));
        $this->app->singleton(Server::class, static fn (Container $app): Server => new Server(
            clients: $app->make(ClientRepository::class),
            accessTokens: $app->make(AccessTokenRepository::class),
            refreshTokens: $app->make(RefreshTokenRepository::class),
            authCodes: $app->make(AuthCodeRepository::class),
            scopes: $app->make(ScopeRepository::class),
            encrypter: $app->make(Encrypter::class),
            accessTtlMinutes: config()->integer('ai-connector.tokens.access_ttl_minutes', 60),
            refreshTtlDays: config()->integer('ai-connector.tokens.refresh_ttl_days', 30),
            authCodeTtlMinutes: config()->integer('ai-connector.tokens.auth_code_ttl_minutes', 5),
        ));
    }

    private function registerMiddleware(): void {
        $router = $this->app->make(Router::class);
        $router->aliasMiddleware('ai-connector.enabled', EnsureEnabled::class);
        $router->aliasMiddleware('ai-connector.auth', AuthenticateConnector::class);
    }

    private function registerGuard(): void {
        Auth::extend(AiConnector::GUARD, function (Application $app, string $name): ConnectorGuard {
            $provider = AiConnector::userProvider();
            $users = Auth::createUserProvider($provider)
                ?? throw new LogicException("The user provider [{$provider}] of the [{$name}] guard is not defined in config/auth.php.");

            $guard = new ConnectorGuard(
                $app->make(ResourceServer::class),
                $users,
                $app->make(ClientStore::class),
                $app->make(Request::class),
                $provider,
            );

            $app->rebinding('request', static function (Application $app, Request $request) use ($guard): void {
                $guard->setRequest($request);
            });

            return $guard;
        });
    }

    private function registerRateLimiters(): void {
        // Registrations are limited per IP address (a minute and an hour) and, against many addresses at once, in total. The hourly
        // limit of one address is below the total, so one address alone cannot use the total up.
        RateLimiter::for('ai-connector-register', static fn (Request $request): array => [
            Limit::perMinute(config()->integer('ai-connector.registration.throttle_per_minute', 10))->by((string) $request->ip()),
            Limit::perHour(config()->integer('ai-connector.registration.max_per_hour_per_ip', 20))->by('hour|' . $request->ip()),
            Limit::perHour(config()->integer('ai-connector.registration.max_per_hour', 100))->by('all'),
        ]);
        RateLimiter::for('ai-connector-token', static fn (Request $request): Limit => Limit::perMinute(config()->integer('ai-connector.throttle.token_per_minute', 60))->by((string) $request->ip()));
        RateLimiter::for('ai-connector-authorize', static fn (Request $request): Limit => Limit::perMinute(config()->integer('ai-connector.throttle.authorize_per_minute', 30))->by((string) $request->ip()));
    }

    private function registerSchedule(): void {
        if ( ! config()->boolean('ai-connector.schedule', true)) {
            return;
        }

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('passport:purge')->daily();
            // Hourly, so a client that never got a token lives about `prune_unused_after_hours`, not a day longer.
            $schedule->command('ai-connector:prune-clients')->hourly();
        });
    }

    /** Passport's routes and ours cannot share a prefix: the first one registered would silently win. */
    private function assertNoRouteClash(): void {
        if ( ! config()->boolean('ai-connector.keep_passport_routes')) {
            return;
        }

        $ours = trim(config()->string('ai-connector.oauth_path'), '/');
        $passport = trim(config()->string('passport.path', 'oauth'), '/');

        if ($ours === $passport) {
            throw new LogicException("The AI connector and Passport's own routes both use the prefix [{$ours}]. Set ai-connector.oauth_path (AI_CONNECTOR_OAUTH_PATH) to another prefix.");
        }
    }
}
