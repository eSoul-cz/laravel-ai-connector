<?php

declare(strict_types=1);

namespace App\Domain\Providers;

use App\Infrastructure\Filament\Pages\CataloguePendingChanges;
use Illuminate\Support\ServiceProvider;
use Lunar\Admin\Support\Facades\LunarPanel;

/**
 * The Lunar catalogue side of the AI connector: the page "Pending changes" is added to Lunar's panel, where staff with the permission
 * `catalog:manage-products` apply or discard what an assistant proposed. Registered by AiConnectorServiceProvider (core) after the provider of
 * the layer `lunar` and the project's panel provider, because an addon inserts one block per slot and `providers` is core's. The tools need no
 * wiring: ConnectorServer offers every tool in app/Infrastructure/Mcp/Tools.
 */
final class AiConnectorLunarCatalogueServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The panel's callback belongs to the project's LunarPanelProvider, so the page is added to the registered panel, before Filament builds
        // the panel's routes: this is register() and not boot(), like the page of the layer `lunar`.
        LunarPanel::getPanel()->pages([CataloguePendingChanges::class]);
    }
}
