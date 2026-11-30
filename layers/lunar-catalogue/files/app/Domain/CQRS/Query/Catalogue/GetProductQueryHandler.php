<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Query\Catalogue;

use App\Application\Dto\Catalogue\CollectionSummary;
use App\Application\Dto\Catalogue\ProductDetail;
use App\Application\Dto\Catalogue\VariantSummary;
use App\Domain\Catalogue\ProductField;
use App\Domain\CQRS\Catalogue\AttributeTexts;
use App\Domain\CQRS\Catalogue\CatalogueAccess;
use App\Domain\CQRS\Catalogue\LunarModels;
use App\Domain\CQRS\Catalogue\PendingChangeViews;
use App\Domain\CQRS\Catalogue\ProductFields;
use App\Domain\CQRS\Catalogue\ProductLookup;
use App\Domain\CQRS\Catalogue\ProductVersion;
use App\Infrastructure\Models\CataloguePendingChange;
use DateTimeImmutable;
use Esoul\Cqrs\Attributes\HandlesQuery;
use Esoul\Cqrs\Contracts\QueryHandlerInterface;
use Esoul\Cqrs\Contracts\QueryInterface;
use LogicException;
use Lunar\Models\Collection;
use Lunar\Models\ProductVariant;

#[HandlesQuery(GetProductQuery::class)]
final readonly class GetProductQueryHandler implements QueryHandlerInterface
{
    public function handle(QueryInterface $query): ?ProductDetail
    {
        if ( ! $query instanceof GetProductQuery) {
            throw new LogicException('Unsupported query: ' . $query::class);
        }

        CatalogueAccess::assertMayManage($query->actor);

        $product = LunarModels::product()::query()->with(['productType.mappedAttributes', 'variants', 'collections'])->find($query->productId);

        if ($product === null) {
            return null;
        }

        $default = ProductLookup::defaultLanguage();
        $type = ProductLookup::typeOf($product);
        $fields = ProductFields::supportedBy($type);
        $texts = [];

        foreach ($fields as $field) {
            $texts[$field->value] = AttributeTexts::all($product, (string) ProductFields::handle($field));
        }

        $collections = [];

        foreach ($product->collections as $collection) {
            if ($collection instanceof Collection) {
                $name = AttributeTexts::display($collection, 'name', $default);
                $collections[] = new CollectionSummary($collection->id, $name === '' ? "#{$collection->id}" : $name, $collection->parent_id, '');
            }
        }

        $variants = [];

        foreach ($product->variants as $variant) {
            if ($variant instanceof ProductVariant) {
                $variants[] = new VariantSummary($variant->id, is_string($variant->sku) ? $variant->sku : '');
            }
        }

        $open = CataloguePendingChange::query()->where('open_product_id', $product->id)->first();
        $views = $open instanceof CataloguePendingChange ? PendingChangeViews::of([$open]) : [];

        return new ProductDetail(
            $product->id,
            $product->status,
            ProductVersion::of($product),
            $product->product_type_id,
            $type->name,
            $default ?? '',
            array_map(static fn (ProductField $field): string => $field->value, $fields),
            $texts,
            $collections,
            $variants,
            $views[0] ?? null,
            $product->created_at === null ? null : new DateTimeImmutable($product->created_at->toDateTimeString()),
            $product->updated_at === null ? null : new DateTimeImmutable($product->updated_at->toDateTimeString()),
        );
    }
}
