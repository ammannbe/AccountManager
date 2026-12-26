<?php

namespace App\Filament\Resources\ServiceUsers;

use App\Filament\Resources\ServiceUsers\Pages\ListServiceUsers;
use App\Filament\Resources\Users\UserResource;
use App\Models\ServiceUser;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * List of the users the apps report (docs/SERVICE-USERS-API.md), to see who still uses a local account
 * and who is linked to the identity provider. The rows themselves are read-only; the person register
 * actions (ServiceUserActions) import them as persons, assign or detach them, and local app users
 * (not linked) can be deleted in their app (app_user.deleted).
 */
class ServiceUserResource extends Resource
{
    protected static ?string $model = ServiceUser::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?int $navigationSort = 5;

    public static function getModelLabel(): string
    {
        return __('Service user');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Users per service');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    /**
     * @return Builder<ServiceUser>
     */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<ServiceUser> $query */
        $query = parent::getEloquentQuery();

        return $query->withMatchedUser()->withIdentityUser()->with(['service', 'matchedUser']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('service.name')->label(__('Service'))->sortable(),
                TextColumn::make('name')->label(__('Name'))->searchable()->sortable()->placeholder('–'),
                TextColumn::make('email')->label(__('Email'))->searchable()->sortable()->placeholder('–'),
                IconColumn::make('linked')
                    ->label(__('Identity provider'))
                    ->state(fn (ServiceUser $record): string => self::identityState($record))
                    ->icon(fn (string $state): Heroicon => self::identityIcon($state))
                    ->color(fn (string $state): string => self::identityColor($state))
                    ->tooltip(fn (ServiceUser $record): string => self::identityTooltip($record)),
                TextColumn::make('matchedUser.name')
                    ->label(__('Account'))
                    ->placeholder(__('None'))
                    ->url(fn (ServiceUser $record): ?string => $record->matchedUser !== null && UserResource::canEdit($record->matchedUser) ? UserResource::getUrl('edit', ['record' => $record->matched_user_id]) : null),
                TextColumn::make('link')
                    ->label(__('Assignment'))
                    ->state(fn (ServiceUser $record): ?string => ServiceUserActions::linkLabel($record))
                    ->badge()
                    ->color(fn (ServiceUser $record): string => $record->linkHint() !== null ? 'warning' : ($record->link_source?->getColor() ?? 'gray'))
                    ->description(fn (ServiceUser $record): ?string => $record->linkHint())
                    ->placeholder('–'),
                TextColumn::make('suggestion')
                    ->label(__('Suggestion'))
                    ->state(fn (ServiceUser $record): ?string => ServiceUserActions::suggestionLabel($record))
                    ->color('warning')
                    ->placeholder('–')
                    ->tooltip(__('Possible person, never assigned automatically.'))
                    ->toggleable(),
                TextColumn::make('last_login_at')->label(__('Last login'))->dateTime('d.m.Y H:i')->sortable()->placeholder(__('Never')),
                TextColumn::make('external_created_at')->label(__('Created'))->date('d.m.Y')->sortable()->placeholder('–'),
                TextColumn::make('synced_at')->label(__('Reported'))->since()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('service')->label(__('Service'))->relationship('service', 'name'),
                // Apps only: rows a connector lists (Emby, Vaultwarden) are neither linked nor not linked.
                TernaryFilter::make('linked')
                    ->label(__('Identity provider'))
                    ->trueLabel(__('Linked to the identity provider'))
                    ->falseLabel(__('Not linked to the identity provider'))
                    ->queries(
                        true: fn (Builder $query) => ServiceUser::onlyReportedByApp($query)->whereNotNull('service_users.oidc_sub'),
                        false: fn (Builder $query) => ServiceUser::onlyReportedByApp($query)->whereNull('service_users.oidc_sub'),
                    ),
                TernaryFilter::make('matched')
                    ->label(__('Account'))
                    ->trueLabel(__('With account'))
                    ->falseLabel(__('Without account'))
                    ->queries(
                        true: fn (Builder $query) => $query->whereRaw(ServiceUser::matchedCondition(true)),
                        false: fn (Builder $query) => $query->whereRaw(ServiceUser::matchedCondition(false)),
                    ),
                Filter::make('without_person')
                    ->label(__('Without person'))
                    ->toggle()
                    ->query(fn (Builder $query) => $query->whereRaw(ServiceUser::matchedCondition(false))),
                Filter::make('inactive')
                    ->label(__('Inactive'))
                    ->schema([
                        TextInput::make('days')->label(__('No login for days'))->numeric()->integer()->minValue(1),
                    ])
                    ->query(fn (Builder $query, array $data) => $query->when(
                        filled($data['days'] ?? null),
                        fn (Builder $query) => $query->where(fn (Builder $query) => $query
                            ->whereNull('service_users.last_login_at')
                            ->orWhere('service_users.last_login_at', '<', now()->subDays((int) $data['days']))),
                    ))
                    ->indicateUsing(fn (array $data): ?string => filled($data['days'] ?? null) ? (string) __('No login for :days days', ['days' => (int) $data['days']]) : null),
            ])
            ->recordActions([
                ActionGroup::make([
                    ServiceUserActions::import(),
                    ServiceUserActions::assign(),
                    ServiceUserActions::unlink(),
                    ServiceUserActions::deleteInApp(),
                    ServiceUserActions::deleteInEmby(),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    ServiceUserActions::bulkImport(),
                    ServiceUserActions::bulkAssign(),
                    ServiceUserActions::bulkUnlink(),
                    ServiceUserActions::bulkDeleteInApp(),
                ]),
            ]);
    }

    /**
     * State of the «Identity provider» column: linked, local, or none (a service without that link,
     * shown as a neutral dash instead of a red cross).
     */
    public static function identityState(ServiceUser $record): string
    {
        return match ($record->identityLinked()) {
            true => 'linked',
            false => 'local',
            null => 'none',
        };
    }

    public static function identityIcon(string $state): Heroicon
    {
        return match ($state) {
            'linked' => Heroicon::OutlinedCheckCircle,
            'local' => Heroicon::OutlinedXCircle,
            default => Heroicon::Minus,
        };
    }

    public static function identityColor(string $state): string
    {
        return match ($state) {
            'linked' => 'success',
            'local' => 'danger',
            default => 'gray',
        };
    }

    /**
     * Tooltip of the «Identity provider» column: linked, local, or a service without that link.
     */
    public static function identityTooltip(ServiceUser $record): string
    {
        return match ($record->identityLinked()) {
            true => __('Linked to the identity provider: the account in the app is linked to the identity provider.'),
            false => __('Not linked to the identity provider: local account in the app.'),
            null => __(':service is not linked to the identity provider; the connector lists its users.', ['service' => $record->service->name]),
        };
    }

    public static function getPages(): array
    {
        return [
            'index' => ListServiceUsers::route('/'),
        ];
    }
}
