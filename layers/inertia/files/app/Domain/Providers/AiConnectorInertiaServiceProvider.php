<?php

declare(strict_types=1);

namespace App\Domain\Providers;

use App\Infrastructure\Http\Middleware\EnsureConnectedAssistantsAccess;
use Illuminate\Support\ServiceProvider;
use Inertia\Inertia;

/**
 * The part of the AI connector that every page of the signed-in application needs: the shared prop `aiConnector`, which is the label and the
 * address of the "Connected assistants" entry of the account menu for a person who may open the page and `null` for everybody else. Registered by
 * AiConnectorServiceProvider (core), not through bootstrap/providers.php.
 */
final class AiConnectorInertiaServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Inertia::share('aiConnector', static fn (): ?array => EnsureConnectedAssistantsAccess::allowed()
            ? ['label' => __('ai-connector.page.navigation'), 'url' => route('ai-connector.assistants.index', absolute: false)]
            : null);
    }
}
