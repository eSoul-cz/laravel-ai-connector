<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Catalogue;

use App\Application\Dto\Catalogue\PendingChangeItem;
use App\Application\Dto\Catalogue\PendingChangeView;
use App\Domain\Catalogue\ChangeEntry;
use App\Domain\Catalogue\ChangeKind;
use App\Domain\Catalogue\PendingChangeStatus;
use App\Domain\Catalogue\ProductField;
use App\Infrastructure\Models\CataloguePendingChange;
use DateTimeImmutable;
use Lunar\Models\Collection;
use Lunar\Models\Product;

/** What a person sees of pending changes: the entries with what the shop holds now, and whether the entry is still based on it. */
final class PendingChangeViews
{
    /**
     * @param  iterable<CataloguePendingChange>  $changes
     * @return list<PendingChangeView>
     */
    public static function of(iterable $changes): array
    {
        $changes = is_array($changes) ? $changes : iterator_to_array($changes, false);
        $products = LunarModels::product()::withTrashed()->whereKey(array_map(static fn (CataloguePendingChange $change): int => $change->product_id, $changes))->get()->keyBy('id');
        $entries = [];
        $collectionIds = [];

        foreach ($changes as $change) {
            $entries[$change->id] = array_map(ChangeEntry::fromArray(...), array_values($change->changes));

            foreach ($entries[$change->id] as $entry) {
                if ($entry->kind === ChangeKind::Collections) {
                    $collectionIds = [...$collectionIds, ...(is_array($entry->from) ? $entry->from : []), ...(is_array($entry->to) ? $entry->to : [])];
                }
            }
        }

        $products->each(static function (Product $product) use (&$collectionIds): void {
            $collectionIds = [...$collectionIds, ...LiveValues::collectionIds($product)];
        });
        $names = self::collectionNames(array_values(array_unique($collectionIds)));
        $default = ProductLookup::defaultLanguage();
        $nameHandle = ProductFields::handle(ProductField::Name);
        $views = [];

        foreach ($changes as $change) {
            $product = $products->get($change->product_id);
            $pending = $change->status === PendingChangeStatus::Pending;
            $items = [];

            foreach ($entries[$change->id] as $entry) {
                $current = $pending && $product instanceof Product ? LiveValues::of($product, $entry) : null;
                $items[] = new PendingChangeItem(
                    $entry->key(),
                    $entry->kind,
                    $entry->field?->value,
                    $entry->language,
                    $entry->from,
                    $entry->to,
                    $current,
                    $pending && $product instanceof Product && ! $entry->isBasedOn($current),
                    $names,
                    $entry->authorName,
                    $entry->assistant,
                    $entry->proposedAt === '' ? null : new DateTimeImmutable($entry->proposedAt),
                );
            }

            $name = $product instanceof Product && $nameHandle !== null ? AttributeTexts::display($product, $nameHandle, $default) : '';
            $views[] = new PendingChangeView(
                $change->id,
                $change->product_id,
                $change->revision,
                $name === '' ? "#{$change->product_id}" : $name,
                $change->status,
                $items,
                $change->author_name,
                $change->assistant,
                new DateTimeImmutable($change->created_at->toDateTimeString()),
                $change->decided_by_name,
                $change->decided_at === null ? null : new DateTimeImmutable($change->decided_at->toDateTimeString()),
            );
        }

        return $views;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    public static function collectionNames(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $default = ProductLookup::defaultLanguage();
        $names = [];

        foreach (LunarModels::collection()::query()->whereKey($ids)->get() as $collection) {
            if ( ! $collection instanceof Collection) {
                continue;
            }

            $name = AttributeTexts::display($collection, 'name', $default);
            $names[$collection->id] = $name === '' ? "#{$collection->id}" : $name;
        }

        return $names;
    }
}
