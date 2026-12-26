<?php

namespace App\Filament\Resources\Users\Pages;

use App\Auth\Permissions;
use App\Billing\BillingAddress;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\Users\UserRoles;
use App\Models\User;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return [...$data, ...BillingAddress::normalize($data)];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        Permissions::authorize('create', User::class);

        $user = UserRoles::fill(new User, $data);
        $user->save();

        // Moderators get the generated username only when it is free; otherwise an admin sets one.
        if ($user->username === null) {
            Notification::make()
                ->warning()
                ->title(__('Saved without a username'))
                ->body(__('The username from the names is taken or not allowed; an admin sets one by hand.'))
                ->persistent()
                ->send();
        }

        return $user;
    }
}
