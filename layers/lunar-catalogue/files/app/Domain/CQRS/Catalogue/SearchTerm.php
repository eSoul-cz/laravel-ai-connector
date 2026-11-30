<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Catalogue;

use Illuminate\Database\Eloquent\Builder;

/**
 * A plain text search with LIKE. The wildcards of the term (`%`, `_`) and the escape character itself are literal text, escaped with an
 * explicit `ESCAPE` character that every database takes (the default escape of LIKE differs: MySQL and MariaDB use a backslash, SQLite none).
 *
 * The `attribute_data` of a Lunar model is JSON text that Lunar writes with the non-ASCII characters escaped (`\u011b`) and some databases
 * store unescaped, so a term is looked for in both forms.
 */
final class SearchTerm
{
    private const string ESCAPE = '!';

    public static function clean(string $term): string
    {
        return trim($term);
    }

    /**
     * Matches the rows whose JSON column holds the term, in its plain or its JSON escaped form.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  literal-string  $column
     * @return Builder<TModel>
     */
    public static function inAttributeData(Builder $query, string $term, string $column = 'attribute_data'): Builder
    {
        $term = self::clean($term);

        if ($term === '') {
            return $query;
        }

        $escaped = trim((string) json_encode($term), '"');

        return $query->where(static function (Builder $inner) use ($term, $escaped, $column): void {
            self::like($inner, $column, $term);
            self::like($inner, $column, $escaped, or: true);
        });
    }

    /**
     * Adds `column LIKE %term%` (a literal term) to the query.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  literal-string  $column
     * @return Builder<TModel>
     */
    public static function like(Builder $query, string $column, string $term, bool $or = false): Builder
    {
        // PostgreSQL has no LIKE on a json column. Only the column (a plain name of the code) and the escape character are in the SQL, the
        // term is a binding.
        $subject = $query->getModel()->getConnection()->getDriverName() === 'pgsql' ? "cast({$column} as text)" : $column;
        $pattern = '%' . str_replace([self::ESCAPE, '%', '_'], [self::ESCAPE . self::ESCAPE, self::ESCAPE . '%', self::ESCAPE . '_'], $term) . '%';

        return $or
            ? $query->orWhereRaw("{$subject} like ? escape '" . self::ESCAPE . "'", [$pattern])
            : $query->whereRaw("{$subject} like ? escape '" . self::ESCAPE . "'", [$pattern]);
    }
}
