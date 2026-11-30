<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Query\Catalogue;

use App\Application\Dto\Catalogue\PendingChangePage;
use App\Domain\CQRS\Catalogue\CatalogueAccess;
use App\Domain\CQRS\Catalogue\LunarModels;
use App\Domain\CQRS\Catalogue\PendingChangeViews;
use App\Domain\CQRS\Catalogue\SearchTerm;
use App\Infrastructure\Models\CataloguePendingChange;
use Esoul\Cqrs\Attributes\HandlesQuery;
use Esoul\Cqrs\Contracts\QueryHandlerInterface;
use Esoul\Cqrs\Contracts\QueryInterface;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

#[HandlesQuery(ListPendingChangesQuery::class)]
final readonly class ListPendingChangesQueryHandler implements QueryHandlerInterface
{
    public function handle(QueryInterface $query): PendingChangePage
    {
        if ( ! $query instanceof ListPendingChangesQuery) {
            throw new LogicException('Unsupported query: ' . $query::class);
        }

        CatalogueAccess::assertMayManage($query->actor);

        $changes = CataloguePendingChange::query();

        if ($query->status !== null) {
            $changes->where('status', $query->status->value);
        }

        $term = SearchTerm::clean($query->search ?? '');

        if ($term !== '') {
            $changes->where(static function (Builder $inner) use ($term): void {
                $inner->whereIn('product_id', SearchTerm::inAttributeData(LunarModels::product()::withTrashed(), $term)->select('id'));

                if (ctype_digit($term)) {
                    $inner->orWhere('product_id', (int) $term);
                }
            });
        }

        $total = (clone $changes)->count();
        $rows = $changes->orderByDesc('created_at')->orderByDesc('id')->offset(max(0, $query->offset))->limit(max(1, $query->limit))->get();

        return new PendingChangePage($total, max(0, $query->offset), PendingChangeViews::of($rows));
    }
}
