<?php

declare(strict_types=1);

namespace App\Domain\Catalogue;

use InvalidArgumentException;

/**
 * One entry of a pending change, as it is stored: the text of a field in one language (`name:cs`) or the collections of the product
 * (`collections`), the value the assistant saw (`from`) and the one it proposed (`to`), and who proposed it and when. A text is a
 * string (null when the shop has none), the collections a list of ids.
 */
final readonly class ChangeEntry
{
    public const string COLLECTIONS = 'collections';

    /**
     * @param  string|list<int>|null  $from
     * @param  string|list<int>|null  $to
     */
    public function __construct(
        public ChangeKind $kind,
        public ?ProductField $field,
        public ?string $attribute,
        public ?string $language,
        public string|array|null $from,
        public string|array|null $to,
        public string $authorProvider,
        public int $authorId,
        public string $authorName,
        public ?string $assistant,
        public string $proposedAt,
    ) {}

    public static function textKey(ProductField $field, string $language): string
    {
        return $field->value . ':' . $language;
    }

    /**
     * @param  string|list<int>|null  $value
     * @return string|list<int>
     */
    public static function normalized(string|array|null $value): string|array
    {
        if (is_array($value)) {
            $ids = array_values(array_unique($value));
            sort($ids);

            return $ids;
        }

        return trim($value ?? '');
    }

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        $kind = ChangeKind::tryFrom(self::string($data, 'kind') ?? '') ?? throw new InvalidArgumentException('A pending change entry has an unknown kind.');
        $field = ProductField::tryFrom(self::string($data, 'field') ?? '');

        return new self(
            $kind,
            $field,
            self::string($data, 'attribute'),
            self::string($data, 'language'),
            self::value($data['from'] ?? null),
            self::value($data['to'] ?? null),
            self::string($data, 'author_provider') ?? '',
            is_int($data['author_id'] ?? null) ? $data['author_id'] : 0,
            self::string($data, 'author_name') ?? '',
            self::string($data, 'assistant'),
            self::string($data, 'proposed_at') ?? '',
        );
    }

    public function key(): string
    {
        return $this->kind === ChangeKind::Collections ? self::COLLECTIONS : self::textKey($this->field ?? throw new InvalidArgumentException('A text entry has a field.'), (string) $this->language);
    }

    /**
     * Whether the shop still holds what the assistant saw. Texts are compared as the shop shows them (no value and an empty one are the
     * same), collections as sets.
     *
     * @param  string|list<int>|null  $live
     */
    public function isBasedOn(string|array|null $live): bool
    {
        return self::normalized($this->from) === self::normalized($live);
    }

    /** @param  string|list<int>|null  $live */
    public function alreadyHolds(string|array|null $live): bool
    {
        return self::normalized($this->to) === self::normalized($live);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind->value,
            'field' => $this->field?->value,
            'attribute' => $this->attribute,
            'language' => $this->language,
            'from' => $this->from,
            'to' => $this->to,
            'author_provider' => $this->authorProvider,
            'author_id' => $this->authorId,
            'author_name' => $this->authorName,
            'assistant' => $this->assistant,
            'proposed_at' => $this->proposedAt,
        ];
    }

    /** @param  array<string, mixed>  $data */
    private static function string(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /** @return string|list<int>|null */
    private static function value(mixed $value): string|array|null
    {
        if (is_array($value)) {
            return array_values(array_filter($value, is_int(...)));
        }

        return is_string($value) ? $value : null;
    }
}
