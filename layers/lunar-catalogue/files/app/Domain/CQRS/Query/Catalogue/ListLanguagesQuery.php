<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Query\Catalogue;

use App\Application\Dto\Catalogue\LanguageSummary;
use Esoul\Cqrs\Contracts\QueryInterface;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The languages of the shop: their codes name the language of a text.
 *
 * @implements QueryInterface<list<LanguageSummary>>
 */
final readonly class ListLanguagesQuery implements QueryInterface
{
    public function __construct(public Authenticatable $actor) {}
}
