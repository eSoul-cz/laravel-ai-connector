<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Query\Catalogue;

use App\Application\Dto\Catalogue\CollectionPage;
use App\Application\Dto\Catalogue\CollectionSummary;
use App\Domain\CQRS\Catalogue\AttributeTexts;
use App\Domain\CQRS\Catalogue\CatalogueAccess;
use App\Domain\CQRS\Catalogue\LunarModels;
use App\Domain\CQRS\Catalogue\ProductLookup;
use App\Domain\CQRS\Catalogue\SearchTerm;
use Esoul\Cqrs\Attributes\HandlesQuery;
use Esoul\Cqrs\Contracts\QueryHandlerInterface;
use Esoul\Cqrs\Contracts\QueryInterface;
use LogicException;
use Lunar\Models\Collection;
use Lunar\Models\CollectionGroup;

#[HandlesQuery(ListCollectionsQuery::class)]
final readonly class ListCollectionsQueryHandler implements QueryHandlerInterface
{
    public function handle(QueryInterface $query): CollectionPage
    {
        if ( ! $query instanceof ListCollectionsQuery) {
            throw new LogicException('Unsupported query: ' . $query::class);
        }

        CatalogueAccess::assertMayManage($query->actor);

        $collections = SearchTerm::inAttributeData(LunarModels::collection()::query(), $query->search ?? '');
        $total = (clone $collections)->count();
        $page = $collections->with('group')->orderBy('id')->offset($query->offset)->limit($query->limit)->get();
        $default = ProductLookup::defaultLanguage();
        $items = [];

        foreach ($page as $collection) {
            if ( ! $collection instanceof Collection) {
                continue;
            }

            $name = AttributeTexts::display($collection, 'name', $default);
            $group = $collection->group;
            $items[] = new CollectionSummary($collection->id, $name === '' ? "#{$collection->id}" : $name, $collection->parent_id, $group instanceof CollectionGroup ? $group->name : '');
        }

        return new CollectionPage($total, $query->offset, $items);
    }
}
