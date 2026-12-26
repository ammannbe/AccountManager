<?php

namespace App\Filament\Resources\Users;

use App\Accounts\PersonEmail;
use App\Accounts\PersonEmailConflict;
use App\Auth\Permissions;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;

/**
 * «Add email address» on the person page: the person confirms the address by mail, then gets the
 * identity and a login code (App\Accounts\PersonEmail, Registrar::confirm()).
 */
class PersonEmailAction
{
    public static function make(): Action
    {
        return Action::make('addEmail')
            ->label(fn (User $record): string => (string) ($record->hasEmail() ? __('Request confirmation') : __('Add email address')))
            ->icon('heroicon-o-envelope')
            ->color('gray')
            ->authorize(fn (User $record): bool => Permissions::canManage(Permissions::actor(), $record))
            ->visible(fn (User $record): bool => app(PersonEmail::class)->canRequest($record))
            ->modalHeading(fn (User $record): string => (string) ($record->hasEmail() ? __('Request confirmation') : __('Add email address')))
            ->modalDescription(fn (User $record): string => self::description($record))
            ->modalSubmitActionLabel(__('Send confirmation link'))
            ->fillForm(fn (User $record): array => ['email' => $record->pendingEmailRegistration()->email ?? $record->email])
            ->schema([
                TextInput::make('email')->label(__('Email'))->email()->required()->maxLength(255),
            ])
            ->action(function (User $record, array $data, Action $action): void {
                Permissions::authorize('update', $record);

                try {
                    $registration = app(PersonEmail::class)->request($record, (string) $data['email']);
                } catch (PersonEmailConflict $conflict) {
                    Notification::make()
                        ->title(__('The address belongs to another person'))
                        ->body($conflict->getMessage())
                        ->actions([
                            Action::make('openOwner')
                                ->label(__('Open :name', ['name' => $conflict->owner->name]))
                                ->url(UserResource::getUrl('edit', ['record' => $conflict->owner])),
                        ])
                        ->danger()
                        ->persistent()
                        ->send();
                    $action->halt();

                    return;
                }

                Notification::make()
                    ->title(__('Confirmation link sent to :email.', ['email' => $registration->email]))
                    ->body(__('The address counts only once the person confirms it; until then the state is «Email pending».'))
                    ->success()
                    ->send();
            });
    }

    private static function description(User $record): string
    {
        $lines = [(string) __('The person gets a link to confirm the address. After the confirmation the address is verified, the login is created (a login code follows by mail) and services that need an email address can be granted.')];

        if ($pending = $record->pendingEmailRegistration()) {
            $lines[] = (string) __('Pending: :email (until :date). A new link replaces it.', ['email' => $pending->email, 'date' => $pending->expires_at->isoFormat('L')]);
        }

        return implode(' ', $lines);
    }
}
