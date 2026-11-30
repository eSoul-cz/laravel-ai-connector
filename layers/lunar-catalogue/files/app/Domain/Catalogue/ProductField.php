<?php

declare(strict_types=1);

namespace App\Domain\Catalogue;

/**
 * The texts of a product an assistant may propose, per language. Which Lunar attribute stands behind each one is the project's choice
 * (`config/ai-connector-catalogue.php`); a field with no attribute is not offered.
 */
enum ProductField: string
{
    case Name = 'name';
    case Description = 'description';
    case SeoTitle = 'seo_title';
    case SeoDescription = 'seo_description';

    /** The longest text of the field, in characters: the limits of the columns and of search engines' snippets, with room. */
    public function maxLength(): int
    {
        return match ($this) {
            self::Name, self::SeoTitle => 255,
            self::SeoDescription => 500,
            self::Description => 20000,
        };
    }

    /** A product has a name; the other texts may be empty. */
    public function isRequired(): bool
    {
        return $this === self::Name;
    }
}
