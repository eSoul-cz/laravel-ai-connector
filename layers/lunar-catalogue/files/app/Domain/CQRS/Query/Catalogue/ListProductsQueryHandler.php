<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Query\Catalogue;

use App\Application\Dto\Catalogue\ProductPage;
use App\Application\Dto\Catalogue\ProductSummary;
use App\Domain\Catalogue\ProductField;
use App\Domain\CQRS\Catalogue\AttributeTexts;
use App\Domain\CQRS\Catalogue\CatalogueAccess;
use App\Domain\CQRS\Catalogue\LunarModels;
use App\Domain\CQRS\Catalogue\ProductFields;
use App\Domain\CQRS\Catalogue\ProductLookup;
use App\Domain\CQRS\Catalogue\SearchTerm;
use App\Infrastructure\Models\CataloguePendingChange;
use DateTimeImmutable;
use Esoul\Cqrs\Attributes\HandlesQuery;
use Esoul\Cqrs\Contracts\QueryHandlerInterface;
use Esoul\Cqrs\Contracts\QueryInterface;
use Illuminate\Database\Eloquent\Builder;
use LogicException;
use Lunar\Models\ProductVariant;

#[HandlesQuery(ListProductsQuery::class)]
final readonly class ListProductsQueryHandler implements QueryHandlerInterface
{
    public function handle(QueryInterface $query): ProductPage
    {
        if ( ! $query instanceof ListProductsQuery) {
            throw new LogicException('Unsupported query: ' . $query::class);
        }

        CatalogueAccess::assertMayManage($query->actor);

        $products = LunarModels::product()::query();
        $term = SearchTerm::clean($query->search ?? '');

        if ($term !== '') {
            $products->where(static fn (Builder $inner): Builder => SearchTerm::inAttributeData($inner, $term)
                ->orWhereHas('variants', static fn (Builder $variants): Builder => $variants->where('sku', 'like', "%{$term}%")));
        }

        if ($query->status !== null && $query->status !== '') {
            $products->where('status', $query->status);
        }

        $total = (clone $products)->count();
        $page = $products->with('variants')->orderByDesc('updated_at')->orderByDesc('id')->offset($query->offset)->limit($query->limit)->get();
        $ids = [];

        foreach ($page as $product) {
            $ids[] = $product->id;
        }

        $withChange = CataloguePendingChange::query()->whereIn('open_product_id', $ids)->pluck('open_product_id')->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)->all();
        $default = ProductLookup::defaultLanguage();
        $nameHandle = ProductFields::handle(ProductField::Name);
        $items = [];

        foreach ($page as $product) {
            $skus = [];

            foreach ($product->variants as $variant) {
                if ($variant instanceof ProductVariant && is_string($variant->sku) && $variant->sku !== '') {
                    $skus[] = $variant->sku;
                }
            }

            $items[] = new ProductSummary(
                $product->id,
                $nameHandle === null ? '' : AttributeTexts::display($product, $nameHandle, $default),
                $product->status,
                $product->product_type_id,
                $skus,
                in_array($product->id, $withChange, true),
                $product->updated_at === null ? null : new DateTimeImmutable($product->updated_at->toDateTimeString()),
            );
        }

        return new ProductPage($total, $query->offset, $items);
    }
}
