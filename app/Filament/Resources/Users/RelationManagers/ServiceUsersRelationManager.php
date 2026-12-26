<?php

namespace App\Filament\Resources\Users\RelationManagers;

use App\Filament\Resources\ServiceUsers\ServiceUserActions;
use App\Filament\Resources\ServiceUsers\ServiceUserResource;
use App\Models\ServiceUser;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The users the apps report for this person (stored link or computed match, App\Accounts\PersonRegister).
 */
class ServiceUsersRelationManager extends RelationManager
{
    protected static string $relationship = 'serviceUsers';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Accounts in services');
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            // The effective person, not only the stored links of the relationship.
            ->query(fn () => ServiceUser::query()->withMatchedUser()->ofPerson((int) $this->getOwnerRecord()->getKey())->with('service'))
            ->defaultSort('external_id')
            ->emptyStateHeading(__('No app reports this person.'))
            ->columns([
                TextColumn::make('service.name')->label(__('Service')),
                TextColumn::make('external_id')->label(__('ID in the app'))->fontFamily('mono'),
                TextColumn::make('name')->label(__('Name'))->placeholder('–'),
                TextColumn::make('email')->label(__('Email'))->placeholder('–'),
                IconColumn::make('linked')
                    ->label(__('Identity provider'))
                    ->state(fn (ServiceUser $record): string => ServiceUserResource::identityState($record))
                    ->icon(fn (string $state): Heroicon => ServiceUserResource::identityIcon($state))
                    ->color(fn (string $state): string => ServiceUserResource::identityColor($state))
                    ->tooltip(fn (ServiceUser $record): string => ServiceUserResource::identityTooltip($record)),
                TextColumn::make('link')
                    ->label(__('Assignment'))
                    ->state(fn (ServiceUser $record): ?string => ServiceUserActions::linkLabel($record))
                    ->badge()
                    ->color(fn (ServiceUser $record): string => $record->link_source?->getColor() ?? 'gray'),
                TextColumn::make('last_login_at')->label(__('Last login'))->dateTime('d.m.Y H:i')->placeholder(__('Never')),
            ])
            ->recordActions([
                ServiceUserActions::unlink(),
            ]);
    }
}
