<?php

declare(strict_types=1);

namespace App\Domain\Providers;

use App\Infrastructure\AiConnector\StaffPrincipalPolicy;
use App\Infrastructure\Filament\Pages\ConnectedAssistants;
use App\Infrastructure\Models\Staff;
use Illuminate\Support\ServiceProvider;
use Lunar\Admin\Support\Facades\LunarPanel;

/**
 * The Lunar side of the AI connector: the principals are the Lunar staff (guard and auth provider `staff`), not the customers, and the
 * page "Connected assistants" is in the Lunar panel. Registered by AiConnectorServiceProvider (core) after the project's panel provider,
 * because an addon inserts one block per slot and `providers` is core's.
 */
final class AiConnectorLunarServiceProvider extends ServiceProvider
{
    /**
     * What the variant sets in `.env.example` (AI_CONNECTOR_WEB_GUARD, AI_CONNECTOR_USER_PROVIDER, AI_CONNECTOR_PRINCIPAL_POLICY). They
     * are the default here too, so that a stack that forgot them never makes the customers the principals of an assistant.
     */
    public const array DEFAULTS = [
        'ai-connector.web_guard' => 'staff',
        'ai-connector.user_provider' => 'staff',
        'ai-connector.principal_policy' => StaffPrincipalPolicy::class,
    ];

    public function register(): void
    {
        foreach (self::DEFAULTS as $key => $value) {
            if ( ! filled(config($key))) {
                config()->set($key, $value);
            }
        }

        // The panel's callback belongs to the project's LunarPanelProvider, so the page is added to the registered panel. It has to be
        // there before Filament builds the panel's routes, which is why this is register() and not boot().
        LunarPanel::getPanel()->pages([ConnectedAssistants::class]);
    }

    public function boot(): void
    {
        // Lunar's package provider sets the auth provider `staff` on its own model in its boot(); the sign-in of the panel and the token
        // of the connector both find this class, which is Lunar's with Passport's tokens.
        config()->set('auth.providers.staff.model', Staff::class);
    }
}
