<?php

namespace App\Filament\Resources\Users\Pages;

use App\Accounts\Usernames;
use App\Auth\Permissions;
use App\Billing\BillingAddress;
use App\Filament\Resources\QuittoInvoices\QuittoActions;
use App\Filament\Resources\Users\PersonEmailAction;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\Users\UserRoles;
use App\Identity\IdentityProviderException;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            PersonEmailAction::make(),
            ...QuittoActions::user(),
            DeleteAction::make()
                ->modalHeading(fn (User $record): string => (string) __('Delete :name?', ['name' => $record->name]))
                ->modalDescription(fn (User $record): string => (string) __(':name is removed with the access to all services: the apps get user.deleted, the connectors remove the external accounts, households get a new admin if needed. This cannot be undone.', ['name' => $record->name]))
                ->before(fn (User $record) => Permissions::authorize('delete', $record)),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        Permissions::authorize('update', $record);

        /** @var User $record */
        UserRoles::fill($record, $data);

        // Only admins send the username (the field is not dehydrated for moderators, UserRoles and
        // User::guardUsername() refuse it anyway); the provider gets it first, a refusal changes nothing.
        if (Permissions::isAdmin() && array_key_exists('username', $data) && ($data['username'] ?? null) !== $record->username) {
            try {
                app(Usernames::class)->change($record, $data['username'] === null ? null : (string) $data['username']);
            } catch (IdentityProviderException|\DomainException $exception) {
                Notification::make()->danger()->title(__('The username was not changed'))->body($exception->getMessage())->persistent()->send();
                $this->halt();
            }

            return $record;
        }

        $record->save();

        return $record;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        // Without the (hidden) address fields, e.g. with billing switched off, the address stays.
        if (! array_key_exists('billing_city', $data)) {
            return $data;
        }

        return [...$data, ...BillingAddress::normalize($data)];
    }
}
