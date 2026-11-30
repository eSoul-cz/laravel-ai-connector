<?php

declare(strict_types=1);

namespace App\Domain\Providers;

use App\Application\Contract\AiConnector\ConnectorPrincipalPolicy;
use App\Application\Contract\AiConnector\ConnectorSwitch;
use App\Application\Contract\AiConnector\ToolCallAuditLog;
use App\Domain\AiConnector\ConnectorPrincipal;
use App\Infrastructure\AiConnector\ConnectorAccess;
use App\Infrastructure\AiConnector\DatabaseConnectorSwitch;
use App\Infrastructure\AiConnector\EloquentToolCallAuditLog;
use App\Infrastructure\Console\Commands\PruneConnectorAudit;
use ESoul\LaravelAiConnector\AiConnector;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use LogicException;

/**
 * Wires the AI connector of this application around the package `esoul-cz/laravel-ai-connector`, which serves the OAuth and MCP
 * protocol layer: who may connect (the ability, the account state, the switches), the audit log, the rate limits and the MCP routes.
 */
final class AiConnectorServiceProvider extends ServiceProvider
{
    /**
     * The principal policy of a variant that names none: the administrators of `users` (layer `users` of the addon).
     * A variant whose principals are not the customers names its own in `AI_CONNECTOR_PRINCIPAL_POLICY`.
     */
    private const string DEFAULT_POLICY = 'App\\Infrastructure\\AiConnector\\UserPrincipalPolicy';

    /**
     * Providers of the layers of this addon that need one of their own (the connections page of laravel-inertia, the staff wiring of
     * laravel-lunar). An addon inserts one block per slot and file, and `providers` is this provider's, so the provider of a layer is
     * registered here, in this order, when its file is there (the class of this namespace of that name). A layer with a provider of its
     * own adds its name to this list.
     */
    private const array LAYER_PROVIDERS = [
        'AiConnectorInertiaServiceProvider',
        'AiConnectorLunarServiceProvider',
        'AiConnectorLunarCatalogueServiceProvider',
    ];

    public function register(): void
    {
        foreach (self::LAYER_PROVIDERS as $provider) {
            if (is_file(app_path("Domain/Providers/{$provider}.php"))) {
                $this->app->register("App\\Domain\\Providers\\{$provider}");
            }
        }

        $this->app->singleton(ToolCallAuditLog::class, EloquentToolCallAuditLog::class);
        $this->app->singleton(ConnectorSwitch::class, DatabaseConnectorSwitch::class);
        $this->app->singleton(ConnectorPrincipalPolicy::class, static function (Container $app): ConnectorPrincipalPolicy {
            $class = config('ai-connector.principal_policy');
            $class = is_string($class) && $class !== '' ? $class : self::DEFAULT_POLICY;

            if ( ! class_exists($class)) {
                throw new LogicException("The principal policy {$class} does not exist: set AI_CONNECTOR_PRINCIPAL_POLICY (ai-connector.principal_policy) to a class that implements " . ConnectorPrincipalPolicy::class . '.');
            }

            $policy = $app->make($class);

            return $policy instanceof ConnectorPrincipalPolicy
                ? $policy
                : throw new LogicException('ai-connector.principal_policy (AI_CONNECTOR_PRINCIPAL_POLICY) must name a class that implements ' . ConnectorPrincipalPolicy::class . '.');
        });
        $this->app->singleton(ConnectorAccess::class);
    }

    public function boot(): void
    {
        // Who may connect an assistant: what the ConnectorPrincipalPolicy says (administrators of `users` by default). A project that
        // widens it changes the policy in its own ADR; the base tool asks the gate again on every call, so removing a principal's rights
        // cuts their assistants off at once.
        Gate::define(config()->string('ai-connector.ability'), fn (Authenticatable $principal): bool => $this->app->make(ConnectorPrincipalPolicy::class)->mayConnect($principal));

        // The package serves its routes only while this says so (config `ai-connector.enabled` and the runtime switch), and refuses to
        // let a person approve a connection who may not connect.
        AiConnector::enabledUsing(fn (): bool => $this->app->make(ConnectorSwitch::class)->isOn());
        AiConnector::authorizeUsing(fn (Authenticatable $user): bool => $this->app->make(ConnectorAccess::class)->mayConnect($user));

        // One bucket per access token, so one chatty assistant does not starve the others, and one per principal over all their assistants.
        RateLimiter::for('ai-connector', static function (Request $request): array {
            $user = $request->user(AiConnector::GUARD);
            $user = $user instanceof Authenticatable ? $user : null;
            $token = AiConnector::accessToken($user);

            $id = $user === null ? null : ConnectorPrincipal::id($user);

            if ($token === null || $id === null) {
                return [Limit::perMinute(config()->integer('ai-connector.rate_limits.per_token_per_minute'))->by('ip:' . $request->ip())];
            }

            return [
                Limit::perMinute(config()->integer('ai-connector.rate_limits.per_token_per_minute'))->by('token:' . $token->id),
                Limit::perMinute(config()->integer('ai-connector.rate_limits.per_user_per_minute'))->by('user:' . ConnectorPrincipal::provider() . ':' . $id),
            ];
        });

        $this->loadRoutesFrom(base_path('routes/ai-connector.php'));

        // The audit log is kept for `ai-connector.audit.retention_days` days.
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command(PruneConnectorAudit::class)->dailyAt('03:40');
        });
    }
}
