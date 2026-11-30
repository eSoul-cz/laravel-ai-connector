<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Catalogue;

use App\Domain\Catalogue\CataloguePermission;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Lunar\Admin\Models\Staff;

/**
 * Who may use the catalogue: Lunar staff with the permission `catalog:manage-products` (Lunar's own gate: an administrator has every permission).
 * Every command and query of the catalogue asks it, so the tools and the page need not, and a refusal is the same in the panel and for an assistant.
 */
final class CatalogueAccess
{
    public static function mayManage(Authenticatable $actor): bool
    {
        // Lunar's gate callback calls hasPermissionTo() on whoever it is given: a customer is no staff and is refused before it.
        return $actor instanceof Staff && Gate::forUser($actor)->allows(CataloguePermission::MANAGE_PRODUCTS);
    }

    /** @throws AuthorizationException */
    public static function assertMayManage(Authenticatable $actor): void
    {
        if ( ! self::mayManage($actor)) {
            throw new AuthorizationException('Only staff who manage the catalogue (the permission ' . CataloguePermission::MANAGE_PRODUCTS . ') may do this.');
        }
    }
}
