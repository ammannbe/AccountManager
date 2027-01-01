<?php

namespace App\Filament\Resources\Users\Tables;

use App\Avatars\Avatars;
use App\Enums\AccountStatus;
use App\Enums\LoginState;
use App\Enums\ModeratorLevel;
use App\Models\Registration;
use App\Models\User;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class UsersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            // One subquery instead of a query per row for the login state.
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withExists(['registrations as has_pending_email' => self::pending(...)]))
            ->defaultSort('name')
            ->columns([
                // The private avatar route (versioned URL) or the initials; never a public file.
                ImageColumn::make('avatar')
                    ->label('')
                    ->state(fn (User $record): ?string => app(Avatars::class)->url($record))
                    ->defaultImageUrl(fn (User $record): string => Avatars::placeholder($record))
                    ->circular()
                    ->imageSize(32)
                    // Neutral circle behind transparent avatars (same colour as the placeholder).
                    ->extraImgAttributes(['alt' => '', 'loading' => 'lazy', 'style' => 'background-color:#e7e5e4']),
                TextColumn::make('name')
                    ->label(__('Name'))
                    ->searchable(['name', 'first_name', 'last_name'])
                    ->sortable(),
                // Existing persons are not forced to get first and last name: only a hint.
                TextColumn::make('name_hint')
                    ->label(__('Names'))
                    ->state(fn (User $record): ?string => $record->hasCompleteName() ? null : (string) __('Name incomplete'))
                    ->badge()
                    ->color('warning')
                    ->toggleable(),
                TextColumn::make('username')
                    ->label(__('Username'))
                    ->searchable()
                    ->sortable()
                    ->toggleable()
                    ->fontFamily('mono')
                    ->placeholder('–'),
                TextColumn::make('email')->label(__('Email'))->searchable()->placeholder(__('no email address')),
                TextColumn::make('serviceAccounts.service.name')->label(__('Services'))->badge(),
                TextColumn::make('login_state')
                    ->label(__('Login'))
                    ->state(fn (User $record): LoginState => $record->loginState())
                    ->badge(),
                IconColumn::make('is_admin')->label(__('Admin'))->boolean(),
                TextColumn::make('moderator_level')
                    ->label(__('Moderator'))
                    ->badge()
                    ->tooltip(fn (User $record): ?string => $record->moderator_level?->getDescription())
                    ->placeholder('–'),
                TextColumn::make('created_at')->label(__('Created'))->date()->sortable(),
            ])
            ->filters([
                SelectFilter::make('login_state')
                    ->label(__('Login'))
                    ->options(LoginState::class)
                    ->query(fn (Builder $query, array $data): Builder => self::filterLoginState($query, $data['value'] ?? null)),
                SelectFilter::make('moderator_level')
                    ->label(__('Moderator level'))
                    ->options(ModeratorLevel::class),
                Filter::make('name_incomplete')
                    ->label(__('Name incomplete'))
                    ->query(fn (Builder $query): Builder => $query->where(fn (Builder $names) => $names->whereNull('first_name')->orWhereNull('last_name'))),
                Filter::make('without_username')
                    ->label(__('Without username'))
                    ->query(fn (Builder $query): Builder => $query->whereNull('username')),
                Filter::make('requested')
                    ->label(__('Open requests'))
                    ->query(fn (Builder $query): Builder => $query->whereHas('serviceAccounts', fn (Builder $accounts) => $accounts->where('status', AccountStatus::Requested))),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }

    /**
     * Open confirmations of an address an admin added.
     *
     * @param  Builder<Registration>  $registrations
     * @return Builder<Registration>
     */
    private static function pending(Builder $registrations): Builder
    {
        return $registrations->pending();
    }

    /**
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    private static function filterLoginState(Builder $query, mixed $value): Builder
    {
        $pending = self::pending(...);

        return match (LoginState::tryFrom((string) $value)) {
            LoginState::Account => $query->where(fn (Builder $login) => $login->whereNotNull('oidc_sub')->orWhereNotNull('password')),
            LoginState::Pending => $query->whereNull('oidc_sub')->whereNull('password')->whereHas('registrations', $pending),
            LoginState::Listed => $query->whereNull('oidc_sub')->whereNull('password')->whereDoesntHave('registrations', $pending),
            null => $query,
        };
    }
}
