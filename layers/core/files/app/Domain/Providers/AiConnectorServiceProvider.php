<?php

declare(strict_types=1);

namespace App\Domain\Providers;

use App\Application\Contract\AiConnector\ConnectorSwitch;
use App\Application\Contract\AiConnector\ToolCallAuditLog;
use App\Infrastructure\AiConnector\ConnectorAccess;
use App\Infrastructure\AiConnector\DatabaseConnectorSwitch;
use App\Infrastructure\AiConnector\EloquentToolCallAuditLog;
use App\Infrastructure\Console\Commands\PruneConnectorAudit;
use App\Infrastructure\Models\User;
use ESoul\LaravelAiConnector\AiConnector;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the AI connector of this application around the package `esoul-cz/laravel-ai-connector`, which serves the OAuth and MCP
 * protocol layer: who may connect (the ability, the account state, the switches), the audit log, the rate limits and the MCP routes.
 */
final class AiConnectorServiceProvider extends ServiceProvider
{
    /**
     * Providers of the layers of this addon that need one of their own (the connections page of laravel-inertia). An addon inserts
     * one block per slot and file, and `providers` is this provider's, so a layer's provider is registered here when the layer is there.
     */
    private const array LAYER_PROVIDERS = [
        'App\\Domain\\Providers\\AiConnectorInertiaServiceProvider',
    ];

    public function register(): void
    {
        foreach (self::LAYER_PROVIDERS as $provider) {
            if (class_exists($provider)) {
                $this->app->register($provider);
            }
        }

        $this->app->singleton(ToolCallAuditLog::class, EloquentToolCallAuditLog::class);
        $this->app->singleton(ConnectorSwitch::class, DatabaseConnectorSwitch::class);
        $this->app->singleton(ConnectorAccess::class);
    }

    public function boot(): void
    {
        // Who may connect an assistant: administrators. A project that widens it changes this gate in its own ADR; the base tool asks it
        // again on every call, so removing a user's rights cuts their assistants off at once.
        Gate::define(config()->string('ai-connector.ability'), static fn (User $user): bool => $user->is_admin);

        // The package serves its routes only while this says so (config `ai-connector.enabled` and the runtime switch), and refuses to
        // let a person approve a connection who may not connect.
        AiConnector::enabledUsing(fn (): bool => $this->app->make(ConnectorSwitch::class)->isOn());
        AiConnector::authorizeUsing(fn (Authenticatable $user): bool => $this->app->make(ConnectorAccess::class)->mayConnect($user));

        // One bucket per access token, so one chatty assistant does not starve the others, and one per user over all their assistants.
        RateLimiter::for('ai-connector', static function (Request $request): array {
            $user = $request->user(AiConnector::GUARD);
            $token = AiConnector::accessToken($user);

            if ($token === null || ! $user instanceof User) {
                return [Limit::perMinute(config()->integer('ai-connector.rate_limits.per_token_per_minute'))->by('ip:' . $request->ip())];
            }

            return [
                Limit::perMinute(config()->integer('ai-connector.rate_limits.per_token_per_minute'))->by('token:' . $token->id),
                Limit::perMinute(config()->integer('ai-connector.rate_limits.per_user_per_minute'))->by('user:' . $user->id),
            ];
        });

        $this->loadRoutesFrom(base_path('routes/ai-connector.php'));

        // The audit log is kept for `ai-connector.audit.retention_days` days.
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command(PruneConnectorAudit::class)->dailyAt('03:40');
        });
    }
}
