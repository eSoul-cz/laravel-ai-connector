<?php

declare(strict_types=1);

namespace App\Domain\Catalogue;

/** Lunar's permission for the catalogue: it opens the products in the panel, and here it lets staff use the catalogue tools and decide a change. */
final class CataloguePermission
{
    public const string MANAGE_PRODUCTS = 'catalog:manage-products';
}
