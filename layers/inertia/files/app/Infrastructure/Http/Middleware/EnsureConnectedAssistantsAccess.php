<?php

declare(strict_types=1);

namespace App\Infrastructure\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who reaches the "Connected assistants" page: the same rule as the Filament page of the addon. The connector is on at deploy time
 * (`ai-connector.enabled`; the runtime switch does not count, so an admin can switch it back on) and the ability `ai-connector.use`
 * passes, which is for admins unless the project widens it. A guest never gets here: the `auth` middleware sends them to the login first.
 */
final class EnsureConnectedAssistantsAccess
{
    public static function allowed(): bool
    {
        return config()->boolean('ai-connector.enabled') && Gate::allows(config()->string('ai-connector.ability'));
    }

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(self::allowed(), 403);

        return $next($request);
    }
}
