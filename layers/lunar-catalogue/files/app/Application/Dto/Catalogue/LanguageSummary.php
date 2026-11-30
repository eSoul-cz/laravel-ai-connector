<?php

declare(strict_types=1);

namespace App\Application\Dto\Catalogue;

/** A language of the shop (`code` is the key of a translated text). */
final readonly class LanguageSummary
{
    public function __construct(
        public string $code,
        public string $name,
        public bool $isDefault,
    ) {}
}
