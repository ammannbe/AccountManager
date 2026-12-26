<?php

namespace App\Filament\Resources\AccountInvitations;

use App\Auth\Permissions;
use App\Enums\InvitationStatus;
use App\Enums\ModeratorLevel;
use App\Filament\Resources\Users\UserResource;
use App\Models\AccountInvitation;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

final class AccountInvitationsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with(['creator', 'completedUser', 'services'])
                ->withExists(['registrations as has_pending_confirmation' => fn (Builder $registrations) => $registrations->whereNull('confirmed_at')->where('expires_at', '>', now())]))
            ->defaultSort('id', 'desc')
            ->description(fn (): string => __('Links to send yourself. Unused invitations are deleted :days days after they expire or were revoked; redeemed ones stay as a log.', ['days' => (int) config('invitations.prune_grace_days', 14)])
                .' '.__('«without email»: the account is set up right on the invitation page (only services without an email requirement, e.g. Emby).'))
            ->emptyStateHeading(__('No invitations yet'))
            ->emptyStateDescription(__('Create an invitation and send the link yourself, e.g. in a chat.'))
            ->columns([
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->state(fn (AccountInvitation $record): InvitationStatus => $record->status())
                    ->badge()
                    ->description(fn (AccountInvitation $record): ?string => $record->isOpen() && $record->getAttribute('has_pending_confirmation')
                        ? (string) __('Waiting for the email confirmation')
                        : null),
                TextColumn::make('requires_email')
                    ->label(__('Confirmation'))
                    ->state(fn (AccountInvitation $record): ?string => $record->requires_email ? null : (string) __('without email'))
                    ->badge()
                    ->color('warning')
                    ->placeholder(__('Email')),
                TextColumn::make('note')->label(__('Note'))->wrap()->limit(60)->placeholder('–')->searchable(),
                TextColumn::make('preset')
                    ->label(__('For'))
                    ->state(fn (AccountInvitation $record): ?string => $record->presetName())
                    ->description(fn (AccountInvitation $record): ?string => $record->email)
                    ->placeholder(__('Entered by the invited person')),
                TextColumn::make('services.name')->label(__('Services'))->badge()->placeholder('–'),
                TextColumn::make('creator.name')
                    ->label(__('Created by'))
                    ->placeholder(__('System'))
                    ->visible(fn (): bool => Permissions::reaches(Permissions::actor(), ModeratorLevel::Manage)),
                TextColumn::make('expires_at')->label(__('Valid until'))->dateTime()->sortable(),
                TextColumn::make('completedUser.name')
                    ->label(__('Redeemed by'))
                    ->placeholder('–')
                    ->url(fn (AccountInvitation $record): ?string => $record->completedUser !== null && Permissions::canManage(Permissions::actor(), $record->completedUser)
                        ? UserResource::getUrl('edit', ['record' => $record->completedUser])
                        : null)
                    ->description(fn (AccountInvitation $record): ?string => self::namesDiffer($record) ? (string) __('Name differs from the invitation') : null),
                TextColumn::make('created_at')->label(__('Created'))->dateTime()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options(InvitationStatus::class)
                    ->query(fn (Builder $query, array $data): Builder => self::filterStatus($query, $data['value'] ?? null)),
                SelectFilter::make('created_by')
                    ->label(__('Created by'))
                    ->relationship('creator', 'name')
                    ->searchable()
                    ->preload()
                    ->visible(fn (): bool => Permissions::reaches(Permissions::actor(), ModeratorLevel::Manage)),
            ])
            ->recordActions([
                AccountInvitationActions::newLink(),
                AccountInvitationActions::extend(),
                AccountInvitationActions::resendConfirmation(),
                AccountInvitationActions::revoke(),
            ]);
    }

    /**
     * @param  Builder<AccountInvitation>  $query
     * @return Builder<AccountInvitation>
     */
    private static function filterStatus(Builder $query, mixed $value): Builder
    {
        return $query->status(is_string($value) ? $value : null);
    }

    /**
     * An existing account redeemed an invitation with a preset name that is not its own.
     */
    public static function namesDiffer(AccountInvitation $record): bool
    {
        $preset = $record->presetName();
        $name = $record->completedUser?->name;

        return $preset !== null && $name !== null && mb_strtolower($preset) !== mb_strtolower($name);
    }
}
