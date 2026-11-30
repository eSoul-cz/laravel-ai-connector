<?php

declare(strict_types=1);

namespace App\Infrastructure\Filament\Pages;

use App\Application\Contract\AiConnector\ConnectorPrincipalPolicy;
use App\Application\Contract\AiConnector\ConnectorSwitch;
use App\Application\Dto\AiConnector\AssistantConnection;
use App\Domain\AiConnector\ConnectionNotFound;
use App\Domain\AiConnector\ConnectorLevel;
use App\Domain\CQRS\Command\AiConnector\BlockConnectorUserCommand;
use App\Domain\CQRS\Command\AiConnector\RevokeAssistantConnectionCommand;
use App\Domain\CQRS\Command\AiConnector\RevokeConnectorClientCommand;
use App\Domain\CQRS\Command\AiConnector\SwitchConnectorCommand;
use App\Domain\CQRS\Query\AiConnector\ListAssistantConnectionsQuery;
use App\Infrastructure\AiConnector\ConnectorAccess;
use BackedEnum;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;

/**
 * "Connected assistants": the Claude or ChatGPT connections of the signed-in person, which they can end at once. An admin also sees
 * everybody's, ends an assistant for every user, blocks a user, and switches the whole connector off and on. Every rule (own versus
 * all, who may revoke or switch) is enforced by the query and the commands, not by this page.
 *
 * The signed-in person is the one of the guard of the panel the page is in (`Filament::auth()`: `web` in the `admin` panel, `staff` in
 * Lunar's), never of the application's default guard, so the page serves every panel the layer of the variant puts it in.
 */
final class ConnectedAssistants extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLink;

    protected static ?int $navigationSort = 90;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return config()->boolean('ai-connector.enabled') && $user instanceof Authenticatable && Gate::forUser($user)->allows(config()->string('ai-connector.ability'));
    }

    public static function shouldRegisterNavigation(): bool
    {
        return self::canAccess();
    }

    public static function getNavigationLabel(): string
    {
        return __('ai-connector.page.navigation');
    }

    public static function getSlug(?Panel $panel = null): string
    {
        return 'connected-assistants';
    }

    public function getTitle(): string
    {
        return __('ai-connector.page.title');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Text::make(fn (): string => __($this->connectorIsOn() ? 'ai-connector.page.state_on' : 'ai-connector.page.state_off'))
                ->color(fn (): string => $this->connectorIsOn() ? 'success' : 'danger'),
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->description(__('ai-connector.page.description'))
            ->records(fn (array $filters): array => $this->rows($filters))
            ->columns([
                TextColumn::make('clientName')->label(__('ai-connector.page.client'))->weight('bold')->description(fn (array $record): ?string => is_string($record['clientUrl'] ?? null) ? $record['clientUrl'] : null),
                TextColumn::make('userName')->label(__('ai-connector.page.user'))->visible(fn (): bool => $this->isAdmin()),
                TextColumn::make('level')->label(__('ai-connector.page.level'))->badge()->formatStateUsing(fn (string $state): string => $this->label('ai-connector.levels.' . $state)),
                TextColumn::make('blocked')->label(__('ai-connector.page.blocked'))->badge()->color('danger')->visible(fn (): bool => $this->isAdmin())->formatStateUsing(fn (mixed $state): ?string => $state === true ? $this->label('ai-connector.page.blocked') : null),
                TextColumn::make('connectedAt')->label(__('ai-connector.page.connected_at')),
                TextColumn::make('lastUsedAt')->label(__('ai-connector.page.last_used_at'))->placeholder(__('ai-connector.page.never')),
            ])
            ->filters([
                Filter::make('everybody')
                    ->label(__('ai-connector.page.everybody'))
                    ->toggle()
                    ->visible(fn (): bool => $this->isAdmin()),
            ])
            ->recordActions([
                Action::make('revoke')
                    ->label(__('ai-connector.page.revoke'))
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(__('ai-connector.page.revoke_heading'))
                    ->modalDescription(__('ai-connector.page.revoke_description'))
                    ->action(function (array $record): void {
                        $userId = $record['userId'] ?? null;
                        $clientId = $record['clientId'] ?? null;

                        if ( ! is_int($userId) || ! is_string($clientId)) {
                            return;
                        }

                        try {
                            CommandBus::dispatch(new RevokeAssistantConnectionCommand($this->user(), $userId, $clientId));
                        } catch (ConnectionNotFound) {
                            Notification::make()->warning()->title(__('ai-connector.page.not_found'))->send();

                            return;
                        }

                        $this->flushCachedTableRecords();
                        Notification::make()->success()->title(__('ai-connector.page.revoked'))->send();
                    }),
                Action::make('revokeClient')
                    ->label(__('ai-connector.page.revoke_client'))
                    ->icon(Heroicon::OutlinedNoSymbol)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(__('ai-connector.page.revoke_client_heading'))
                    ->modalDescription(__('ai-connector.page.revoke_client_description'))
                    ->visible(fn (): bool => $this->isAdmin())
                    ->action(function (array $record): void {
                        $clientId = $record['clientId'] ?? null;

                        if ( ! is_string($clientId)) {
                            return;
                        }

                        try {
                            CommandBus::dispatch(new RevokeConnectorClientCommand($this->user(), $clientId));
                        } catch (ConnectionNotFound) {
                            Notification::make()->warning()->title(__('ai-connector.page.not_found'))->send();

                            return;
                        }

                        $this->flushCachedTableRecords();
                        Notification::make()->success()->title(__('ai-connector.page.client_revoked'))->send();
                    }),
                Action::make('toggleBlock')
                    ->label(fn (array $record): string => __(($record['blocked'] ?? false) === true ? 'ai-connector.page.unblock_user' : 'ai-connector.page.block_user'))
                    ->icon(Heroicon::OutlinedLockClosed)
                    ->visible(fn (): bool => $this->isAdmin())
                    ->action(function (array $record): void {
                        $userId = $record['userId'] ?? null;

                        if ( ! is_int($userId)) {
                            return;
                        }

                        $block = ($record['blocked'] ?? false) !== true;
                        CommandBus::dispatch(new BlockConnectorUserCommand($this->user(), $userId, $block));
                        $this->flushCachedTableRecords();
                        Notification::make()->success()->title(__($block ? 'ai-connector.page.user_blocked' : 'ai-connector.page.user_unblocked'))->send();
                    }),
            ])
            ->emptyStateHeading(__('ai-connector.page.empty_heading'))
            ->emptyStateDescription(__('ai-connector.page.empty_description', ['url' => url(config()->string('ai-connector.path'))]))
            ->paginated(false);
    }

    /** @return array<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('switchOff')
                ->label(__('ai-connector.page.switch_off'))
                ->icon(Heroicon::OutlinedPower)
                ->color('danger')
                ->requiresConfirmation()
                ->modalHeading(__('ai-connector.page.switch_off_heading'))
                ->modalDescription(__('ai-connector.page.switch_off_description'))
                ->visible(fn (): bool => $this->isAdmin() && $this->connectorIsOn())
                ->action(function (): void {
                    CommandBus::dispatch(new SwitchConnectorCommand($this->user(), false));
                    $this->flushCachedTableRecords();
                    Notification::make()->success()->title(__('ai-connector.page.switched_off'))->send();
                }),
            Action::make('switchOn')
                ->label(__('ai-connector.page.switch_on'))
                ->icon(Heroicon::OutlinedPower)
                ->visible(fn (): bool => $this->isAdmin() && ! $this->connectorIsOn())
                ->action(function (): void {
                    CommandBus::dispatch(new SwitchConnectorCommand($this->user(), true));
                    $this->flushCachedTableRecords();
                    Notification::make()->success()->title(__('ai-connector.page.switched_on'))->send();
                }),
            // A block outlives the connections it cut off: once the last one is gone no row carries `toggleBlock`, so the people who
            // are blocked are listed here as well.
            Action::make('unblockUser')
                ->label(__('ai-connector.page.unblock_user'))
                ->icon(Heroicon::OutlinedLockOpen)
                ->schema([
                    Select::make('user_id')
                        ->label(__('ai-connector.page.user'))
                        ->options(fn (): array => $this->blockedUsers())
                        ->required(),
                ])
                ->visible(fn (): bool => $this->isAdmin() && $this->blockedUsers() !== [])
                ->action(function (array $data): void {
                    $userId = $data['user_id'] ?? null;

                    if ( ! is_numeric($userId)) {
                        return;
                    }

                    CommandBus::dispatch(new BlockConnectorUserCommand($this->user(), (int) $userId, false));
                    $this->flushCachedTableRecords();
                    Notification::make()->success()->title(__('ai-connector.page.user_unblocked'))->send();
                }),
        ];
    }

    /** @return array<int, string> the names of the blocked users, by id */
    private function blockedUsers(): array
    {
        return app(ConnectorAccess::class)->blockedPrincipals();
    }

    /**
     * @param  array<mixed>  $filters
     * @return array<string, array<string, mixed>>
     */
    private function rows(array $filters): array
    {
        $user = $this->user();
        $everybody = $this->isAdmin() && data_get($filters, 'everybody.isActive') === true;
        $rows = [];

        /** @var list<AssistantConnection> $connections */
        $connections = QueryBus::execute(new ListAssistantConnectionsQuery($user, $everybody));

        foreach ($connections as $connection) {
            $rows[$connection->key()] = [
                'clientId' => $connection->clientId,
                'clientName' => $connection->clientName,
                'clientUrl' => $connection->clientUrl,
                'userId' => $connection->userId,
                'userName' => $connection->userName,
                'level' => $connection->level === ConnectorLevel::Propose ? 'propose' : 'read',
                'blocked' => $connection->userBlocked,
                'connectedAt' => $connection->connectedAt->format('Y-m-d H:i'),
                'lastUsedAt' => $connection->lastUsedAt?->format('Y-m-d H:i'),
            ];
        }

        return $rows;
    }

    private function label(string $key): string
    {
        $label = __($key);

        return is_string($label) ? $label : $key;
    }

    private function connectorIsOn(): bool
    {
        return app(ConnectorSwitch::class)->isOn();
    }

    private function user(): Authenticatable
    {
        $user = Filament::auth()->user();

        abort_unless($user instanceof Authenticatable, 403);

        return $user;
    }

    private function isAdmin(): bool
    {
        return app(ConnectorPrincipalPolicy::class)->isAdministrator($this->user());
    }
}
