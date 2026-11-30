<?php

declare(strict_types=1);

namespace App\Infrastructure\AiConnector;

use App\Application\Contract\AiConnector\ConnectorPrincipalPolicy;
use App\Infrastructure\Models\Staff;
use Illuminate\Contracts\Auth\Authenticatable;
use Lunar\Admin\Support\Facades\LunarPanel;

/**
 * The principals are the Lunar staff, and only the administrators (`lunar_staff.admin`) may connect an assistant and administer the
 * connections (ADR-0004, Decision 4). A customer (`users`) is never a principal. A project that widens it (a staff role or a Lunar
 * permission) brings its own policy class and names it in `AI_CONNECTOR_PRINCIPAL_POLICY`; see docs/ai-connector-lunar.md.
 *
 * Where the panel requires a second factor (`LunarPanel::forceTwoFactorAuth()`), an administrator who has not set it up yet may not
 * connect either: the consent step is outside the panel, which is where Filament sends such a person to set it up.
 */
final readonly class StaffPrincipalPolicy implements ConnectorPrincipalPolicy
{
    public function mayConnect(Authenticatable $principal): bool
    {
        return $principal instanceof Staff && $this->isAdministrator($principal) && $this->hasRequiredSecondFactor($principal);
    }

    public function isAdministrator(Authenticatable $principal): bool
    {
        return $principal instanceof Staff && $principal->admin;
    }

    public function displayName(Authenticatable $principal): string
    {
        return $principal instanceof Staff ? $this->nameOf($principal) : '';
    }

    public function find(int $id): ?Authenticatable
    {
        return Staff::query()->find($id);
    }

    public function findByEmail(string $email): ?Authenticatable
    {
        return Staff::query()->where('email', $email)->first();
    }

    public function displayNames(array $ids): array
    {
        $names = [];

        foreach (Staff::query()->whereIn('id', $ids)->get() as $staff) {
            $names[$staff->id] = $this->nameOf($staff);
        }

        return $names;
    }

    public function displayNamesExcept(array $ids): array
    {
        $names = [];

        foreach (Staff::query()->whereNotIn('id', $ids)->orderBy('first_name')->orderBy('last_name')->get() as $staff) {
            $names[$staff->id] = $this->nameOf($staff);
        }

        return $names;
    }

    private function nameOf(Staff $staff): string
    {
        $name = mb_trim($staff->first_name . ' ' . $staff->last_name);

        return $name === '' ? $staff->email : $name;
    }

    private function hasRequiredSecondFactor(Staff $staff): bool
    {
        return ! LunarPanel::getPanel()->isMultiFactorAuthenticationRequired() || filled($staff->getAppAuthenticationSecret());
    }
}
