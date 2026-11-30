<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament\Pages;

use App\Application\Dto\Catalogue\PendingChangeItem;
use App\Application\Dto\Catalogue\PendingChangeView;
use App\Domain\Catalogue\ChangeKind;
use App\Domain\Catalogue\InvalidCatalogueChange;
use App\Domain\Catalogue\PendingChangeModified;
use App\Domain\Catalogue\PendingChangeNotPending;
use App\Domain\Catalogue\PendingChangeStatus;
use App\Domain\Catalogue\StaleProposal;
use App\Domain\CQRS\Catalogue\CatalogueAccess;
use App\Domain\CQRS\Command\Catalogue\ApplyPendingChangeCommand;
use App\Domain\CQRS\Command\Catalogue\DiscardPendingChangeCommand;
use App\Domain\CQRS\Query\Catalogue\ListPendingChangesQuery;
use BackedEnum;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * "Pending changes": what assistants proposed for the products of the shop, which staff with Lunar's permission `catalog:manage-products`
 * apply or discard (the approval pattern of indcom_eshop's parameter proposals: one decision, recorded with who and when). The page shows the old and
 * the new value per field and language and says when the shop has changed since the proposal. Every rule (the permission, the stale
 * check, the record of the decision) is enforced by the query and the commands, not by this page.
 *
 * The signed-in person is the one of the guard of Lunar's panel (`Filament::auth()`, `staff`).
 */
final class CataloguePendingChanges extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static ?int $navigationSort = 80;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof Authenticatable && CatalogueAccess::mayManage($user);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return self::canAccess();
    }

    public static function getNavigationLabel(): string
    {
        return __('ai-connector-catalogue.page.navigation');
    }

    public static function getNavigationGroup(): string
    {
        return __('lunarpanel::global.sections.catalog');
    }

    public static function getSlug(?Panel $panel = null): string
    {
        return 'catalogue-pending-changes';
    }

    public function getTitle(): string
    {
        return __('ai-connector-catalogue.page.title');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->description(__('ai-connector-catalogue.page.description'))
            ->records(fn (array $filters, ?string $search, int|string $page, int|string $recordsPerPage): LengthAwarePaginator => $this->rows($filters, $search, (int) $page, (int) $recordsPerPage))
            ->columns([
                TextColumn::make('product')->label(__('ai-connector-catalogue.page.product'))->weight('bold')->description(fn (array $record): string => '#' . self::text($record, 'productId'))->searchable()->wrap(),
                TextColumn::make('summary')->label(__('ai-connector-catalogue.page.changes'))->wrap(),
                TextColumn::make('proposedBy')->label(__('ai-connector-catalogue.page.proposed_by'))->description(fn (array $record): string => self::text($record, 'createdAt')),
                TextColumn::make('status')->label(__('ai-connector-catalogue.page.status'))->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'applied' => 'success',
                        'discarded' => 'gray',
                        default => 'warning',
                    })
                    ->formatStateUsing(fn (string $state): string => self::trans('ai-connector-catalogue.statuses.' . $state)),
                TextColumn::make('stale')->label(__('ai-connector-catalogue.page.stale'))->badge()->color('danger')->formatStateUsing(fn (mixed $state): ?string => $state === true ? self::trans('ai-connector-catalogue.page.stale') : null),
                TextColumn::make('decidedBy')->label(__('ai-connector-catalogue.page.decided'))->description(fn (array $record): ?string => self::nullableText($record, 'decidedAt'))->placeholder('-'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('ai-connector-catalogue.page.filter_status'))
                    ->options(array_combine(
                        array_map(static fn (PendingChangeStatus $status): string => $status->value, PendingChangeStatus::cases()),
                        array_map(static fn (PendingChangeStatus $status): string => __('ai-connector-catalogue.statuses.' . $status->value), PendingChangeStatus::cases()),
                    ))
                    ->default(PendingChangeStatus::Pending->value),
            ])
            ->recordActions([
                Action::make('view')
                    ->label(__('ai-connector-catalogue.page.view'))
                    ->icon(Heroicon::OutlinedEye)
                    ->modalHeading(fn (array $record): string => __('ai-connector-catalogue.page.view_heading', ['product' => self::text($record, 'product')]))
                    ->modalContent(fn (array $record) => view('ai-connector.catalogue-changes', ['record' => $record]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('ai-connector-catalogue.page.close')),
                Action::make('apply')
                    ->label(__('ai-connector-catalogue.page.apply'))
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading(__('ai-connector-catalogue.page.apply_heading'))
                    ->modalDescription(__('ai-connector-catalogue.page.apply_description'))
                    // The revision shown when the modal opens is what is decided on, and the modal shows what is applied: a proposal that merges in
                    // after that is not applied unseen.
                    ->fillForm(fn (array $record): array => ['revision' => $record['revision'] ?? null])
                    ->schema([Hidden::make('revision')])
                    ->modalContent(fn (array $record) => view('ai-connector.catalogue-changes', ['record' => $record]))
                    ->visible(fn (array $record): bool => self::text($record, 'status') === PendingChangeStatus::Pending->value)
                    ->disabled(fn (array $record): bool => ($record['stale'] ?? false) === true)
                    ->tooltip(fn (array $record): ?string => ($record['stale'] ?? false) === true ? self::trans('ai-connector-catalogue.page.apply_blocked') : null)
                    ->action(fn (array $record, array $data) => $this->decide($record, $data, true)),
                Action::make('discard')
                    ->label(__('ai-connector-catalogue.page.discard'))
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(__('ai-connector-catalogue.page.discard_heading'))
                    ->modalDescription(__('ai-connector-catalogue.page.discard_description'))
                    ->fillForm(fn (array $record): array => ['revision' => $record['revision'] ?? null])
                    ->schema([Hidden::make('revision')])
                    ->modalContent(fn (array $record) => view('ai-connector.catalogue-changes', ['record' => $record]))
                    ->visible(fn (array $record): bool => self::text($record, 'status') === PendingChangeStatus::Pending->value)
                    ->action(fn (array $record, array $data) => $this->decide($record, $data, false)),
            ])
            ->defaultPaginationPageOption(25)
            ->paginated([10, 25, 50])
            ->emptyStateHeading(__('ai-connector-catalogue.page.empty_heading'))
            ->emptyStateDescription(__('ai-connector-catalogue.page.empty_description'));
    }

    private static function trans(string $key): string
    {
        $text = __($key);

        return is_string($text) ? $text : $key;
    }

    /** @param  array<mixed>  $record */
    private static function text(array $record, string $key): string
    {
        $value = $record[$key] ?? null;

        return is_scalar($value) ? (string) $value : '';
    }

    /** @param  array<mixed>  $record */
    private static function nullableText(array $record, string $key): ?string
    {
        $value = $record[$key] ?? null;

        return is_scalar($value) ? (string) $value : null;
    }

    /**
     * @param  array<mixed>  $record
     * @param  array<mixed>  $data  the form of the modal: the revision of the change that was shown
     */
    private function decide(array $record, array $data, bool $apply): void
    {
        $id = $record['id'] ?? null;
        $revision = $data['revision'] ?? null;

        if ( ! is_int($id) || ! is_numeric($revision)) {
            return;
        }

        $revision = (int) $revision;

        try {
            if ($apply) {
                CommandBus::dispatch(new ApplyPendingChangeCommand($this->user(), $id, $revision));
            } else {
                CommandBus::dispatch(new DiscardPendingChangeCommand($this->user(), $id, $revision));
            }
        } catch (PendingChangeNotPending) {
            Notification::make()->warning()->title(__('ai-connector-catalogue.page.not_pending'))->send();
            $this->flushCachedTableRecords();

            return;
        } catch (PendingChangeModified) {
            Notification::make()->warning()->title(__('ai-connector-catalogue.page.modified'))->send();
            $this->flushCachedTableRecords();

            return;
        } catch (StaleProposal $stale) {
            Notification::make()->danger()->title(__('ai-connector-catalogue.page.refused'))->body(implode("\n", $stale->problems))->send();
            $this->flushCachedTableRecords();

            return;
        } catch (InvalidCatalogueChange $invalid) {
            Notification::make()->danger()->title(__('ai-connector-catalogue.page.refused'))->body(implode("\n", $invalid->problems))->send();

            return;
        } catch (AuthorizationException) {
            Notification::make()->danger()->title(__('ai-connector-catalogue.page.forbidden'))->send();

            return;
        }

        $this->flushCachedTableRecords();
        Notification::make()->success()->title(__($apply ? 'ai-connector-catalogue.page.applied' : 'ai-connector-catalogue.page.discarded'))->send();
    }

    /**
     * @param  array<mixed>  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    private function rows(array $filters, ?string $search, int $page, int $perPage): LengthAwarePaginator
    {
        $perPage = max(1, $perPage);
        $page = max(1, $page);
        $status = data_get($filters, 'status.value');

        $result = QueryBus::execute(new ListPendingChangesQuery(
            $this->user(),
            is_string($status) ? PendingChangeStatus::tryFrom($status) : null,
            $search,
            $perPage,
            ($page - 1) * $perPage,
        ));
        $rows = [];

        foreach ($result->items as $change) {
            $rows[$change->id] = $this->row($change);
        }

        return new LengthAwarePaginator($rows, $result->total, $perPage, $page);
    }

    /** @return array<string, mixed> */
    private function row(PendingChangeView $change): array
    {
        $pending = $change->status === PendingChangeStatus::Pending;

        return [
            'id' => $change->id,
            'revision' => $change->revision,
            'productId' => $change->productId,
            'product' => $change->productName,
            'status' => $change->status->value,
            'stale' => $change->isStale(),
            'summary' => implode(', ', array_map(fn (PendingChangeItem $item): string => $this->label($item), $change->items)),
            'proposedBy' => $change->assistant === null ? $change->authorName : __('ai-connector-catalogue.page.via', ['author' => $change->authorName, 'assistant' => $change->assistant]),
            'createdAt' => $change->createdAt->format('Y-m-d H:i'),
            'decidedBy' => $change->decidedByName,
            'decidedAt' => $change->decidedAt?->format('Y-m-d H:i'),
            'entries' => array_map(fn (PendingChangeItem $item): array => [
                'label' => $this->label($item),
                'now_label' => __($pending ? 'ai-connector-catalogue.page.shop_now' : 'ai-connector-catalogue.page.shop_before'),
                'now' => $this->show($item, $pending ? $item->current : $item->from),
                'from' => $this->show($item, $item->from),
                'to' => $this->show($item, $item->to),
                'stale' => $item->stale,
                'by' => $item->assistant === null ? $item->authorName : __('ai-connector-catalogue.page.via', ['author' => $item->authorName, 'assistant' => $item->assistant]),
            ], $change->items),
        ];
    }

    private function label(PendingChangeItem $item): string
    {
        $field = __('ai-connector-catalogue.fields.' . ($item->kind === ChangeKind::Collections ? 'collections' : (string) $item->field));

        return $item->language === null ? $field : "{$field} ({$item->language})";
    }

    /** @param  string|list<int>|null  $value */
    private function show(PendingChangeItem $item, string|array|null $value): string
    {
        if (is_array($value)) {
            return $value === [] ? __('ai-connector-catalogue.page.empty_value') : implode(', ', array_map(static fn (int $id): string => $item->collectionNames[$id] ?? "#{$id}", $value));
        }

        return $value === null || trim($value) === '' ? __('ai-connector-catalogue.page.empty_value') : $value;
    }

    private function user(): Authenticatable
    {
        $user = Filament::auth()->user();

        abort_unless($user instanceof Authenticatable, 403);

        return $user;
    }
}
