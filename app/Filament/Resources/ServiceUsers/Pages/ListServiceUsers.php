<?php

namespace App\Filament\Resources\ServiceUsers\Pages;

use App\Filament\Resources\ServiceUsers\ServiceUserResource;
use Filament\Resources\Pages\ListRecords;

class ListServiceUsers extends ListRecords
{
    protected static string $resource = ServiceUserResource::class;

    public function getSubheading(): ?string
    {
        return (string) __('Users the apps report, also local ones without an account here. Matched by the identity provider ID, otherwise by the email address.');
    }
}
