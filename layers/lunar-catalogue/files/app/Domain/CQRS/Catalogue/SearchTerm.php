<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Catalogue;

use Illuminate\Database\Eloquent\Builder;

/**
 * A plain text search over the `attribute_data` of a Lunar model. The column is JSON text that Lunar writes with the non-ASCII characters
 * escaped (`\u011b`) and some databases store unescaped, so a term is looked for in both forms. The wildcards of LIKE are not the
 * assistant's to use: they are dropped.
 */
final class SearchTerm
{
    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function inAttributeData(Builder $query, string $term, string $column = 'attribute_data'): Builder
    {
        $term = self::clean($term);

        if ($term === '') {
            return $query;
        }

        $escaped = self::clean(trim((string) json_encode($term), '"'));

        return $query->where(static fn (Builder $inner): Builder => $inner->where($column, 'like', "%{$term}%")->orWhere($column, 'like', "%{$escaped}%"));
    }

    public static function clean(string $term): string
    {
        return trim(str_replace(['%', '_'], '', $term));
    }
}
