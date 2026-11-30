<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Catalogue;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use LogicException;
use Lunar\Base\FieldType;
use Lunar\FieldTypes\Text;
use Lunar\FieldTypes\TranslatedText;

/**
 * Reads and writes the text of one attribute of a Lunar model (`attribute_data`) in one language. A write puts the one language into the
 * translated text and keeps every other language and every other attribute as it is.
 */
final class AttributeTexts
{
    /** The key under which a text that does not depend on the language is read. */
    public const string UNTRANSLATED = '*';

    /**
     * Every language's text of the attribute (language code => text); a text that does not depend on the language is under `*`.
     *
     * @return array<string, string>
     */
    public static function all(Model $model, string $handle): array
    {
        $field = self::items($model)[$handle] ?? null;

        if ($field instanceof TranslatedText) {
            $texts = [];

            foreach ($field->getValue() as $code => $text) {
                $value = $text instanceof FieldType ? $text->getValue() : null;

                if (is_scalar($value)) {
                    $texts[(string) $code] = (string) $value;
                }
            }

            return $texts;
        }

        $value = $field instanceof FieldType ? $field->getValue() : null;

        return is_scalar($value) ? [self::UNTRANSLATED => (string) $value] : [];
    }

    /** The text a person reads: the default language's, else the first language that has one. */
    public static function display(Model $model, string $handle, ?string $defaultLanguage): string
    {
        $texts = self::all($model, $handle);

        if ($defaultLanguage !== null && ($texts[$defaultLanguage] ?? '') !== '') {
            return $texts[$defaultLanguage];
        }

        foreach ($texts as $text) {
            if ($text !== '') {
                return $text;
            }
        }

        return '';
    }

    public static function get(Model $model, string $handle, string $language): ?string
    {
        return self::all($model, $handle)[$language] ?? null;
    }

    /** Whether the attribute can hold a text per language here: it has no value yet, or its value is a translated text. */
    public static function isTranslatable(Model $model, string $handle): bool
    {
        $field = self::items($model)[$handle] ?? null;

        return $field === null || $field instanceof TranslatedText;
    }

    /** An empty text removes the language (the shop falls back to another one, as it does for a language never written). */
    public static function put(Model $model, string $handle, string $language, string $text): void
    {
        $items = self::items($model);
        $field = $items[$handle] ?? null;

        if ($field !== null && ! $field instanceof TranslatedText) {
            throw new LogicException("The attribute {$handle} is not a translated text.");
        }

        $texts = $field instanceof TranslatedText ? $field->getValue()->all() : [];

        if ($text === '') {
            unset($texts[$language]);
        } else {
            $texts[$language] = new Text($text);
        }

        $items[$handle] = new TranslatedText(new Collection($texts));
        $model->setAttribute('attribute_data', new Collection($items));
    }

    /** @return array<string, FieldType> */
    private static function items(Model $model): array
    {
        $data = $model->getAttribute('attribute_data');
        $items = [];

        if ($data instanceof Collection) {
            foreach ($data as $handle => $field) {
                if ($field instanceof FieldType) {
                    $items[(string) $handle] = $field;
                }
            }
        }

        return $items;
    }
}
