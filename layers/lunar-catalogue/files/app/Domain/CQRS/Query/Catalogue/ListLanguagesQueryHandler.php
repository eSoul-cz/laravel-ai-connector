<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Query\Catalogue;

use App\Application\Dto\Catalogue\LanguageSummary;
use App\Domain\CQRS\Catalogue\CatalogueAccess;
use App\Domain\CQRS\Catalogue\LunarModels;
use Esoul\Cqrs\Attributes\HandlesQuery;
use Esoul\Cqrs\Contracts\QueryHandlerInterface;
use Esoul\Cqrs\Contracts\QueryInterface;
use LogicException;

#[HandlesQuery(ListLanguagesQuery::class)]
final readonly class ListLanguagesQueryHandler implements QueryHandlerInterface
{
    /** @return list<LanguageSummary> */
    public function handle(QueryInterface $query): array
    {
        if ( ! $query instanceof ListLanguagesQuery) {
            throw new LogicException('Unsupported query: ' . $query::class);
        }

        CatalogueAccess::assertMayManage($query->actor);

        $languages = [];

        foreach (LunarModels::language()::query()->orderByDesc('default')->orderBy('id')->get() as $language) {
            $languages[] = new LanguageSummary($language->code, $language->name, (bool) $language->default);
        }

        return $languages;
    }
}
