<?php

declare(strict_types=1);

namespace Tests\Support\AiConnector;

use Lunar\Models\Product;

/** A project's replacement of Lunar's Product (`ModelManifest::replace()`), which records the events its hooks would react to. */
final class ReplacedProduct extends Product
{
    /** @var list<string> */
    public static array $events = [];

    protected static function booted(): void
    {
        self::created(static function (self $product): void {
            self::$events[] = 'created:' . $product->id;
        });
        self::saved(static function (self $product): void {
            self::$events[] = 'saved:' . $product->id;
        });
    }
}
