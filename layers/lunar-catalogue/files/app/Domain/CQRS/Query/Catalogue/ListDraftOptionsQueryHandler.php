<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Query\Catalogue;

use App\Application\Dto\Catalogue\DraftOptions;
use App\Application\Dto\Catalogue\ProductTypeSummary;
use App\Application\Dto\Catalogue\TaxClassSummary;
use App\Domain\Catalogue\ProductField;
use App\Domain\CQRS\Catalogue\CatalogueAccess;
use App\Domain\CQRS\Catalogue\LunarModels;
use App\Domain\CQRS\Catalogue\ProductFields;
use Esoul\Cqrs\Attributes\HandlesQuery;
use Esoul\Cqrs\Contracts\QueryHandlerInterface;
use Esoul\Cqrs\Contracts\QueryInterface;
use LogicException;

#[HandlesQuery(ListDraftOptionsQuery::class)]
final readonly class ListDraftOptionsQueryHandler implements QueryHandlerInterface
{
    public function handle(QueryInterface $query): DraftOptions
    {
        if ( ! $query instanceof ListDraftOptionsQuery) {
            throw new LogicException('Unsupported query: ' . $query::class);
        }

        CatalogueAccess::assertMayManage($query->actor);

        $types = [];

        foreach (LunarModels::productType()::query()->with('mappedAttributes')->orderBy('id')->get() as $type) {
            $types[] = new ProductTypeSummary($type->id, $type->name, array_map(static fn (ProductField $field): string => $field->value, ProductFields::supportedBy($type)));
        }

        $taxClasses = [];

        foreach (LunarModels::taxClass()::query()->orderBy('id')->get() as $taxClass) {
            $taxClasses[] = new TaxClassSummary($taxClass->id, $taxClass->name, (bool) $taxClass->default);
        }

        return new DraftOptions($types, $taxClasses);
    }
}
