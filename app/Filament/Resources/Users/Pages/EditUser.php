<?php

namespace App\Filament\Resources\Users\Pages;

use App\Billing\BillingAddress;
use App\Filament\Resources\QuittoInvoices\QuittoActions;
use App\Filament\Resources\Users\DeleteUserAction;
use App\Filament\Resources\Users\PersonEmailAction;
use App\Filament\Resources\Users\UserResource;
use Filament\Resources\Pages\EditRecord;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            PersonEmailAction::make(),
            ...QuittoActions::user(),
            DeleteUserAction::make(),
        ];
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
