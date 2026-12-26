<?php

namespace App\Filament\Resources\ServiceUsers\Pages;

use App\Filament\Resources\ServiceUsers\ServiceUserActions;
use App\Filament\Resources\ServiceUsers\ServiceUserResource;
use Filament\Resources\Pages\ListRecords;

class ListServiceUsers extends ListRecords
{
    protected static string $resource = ServiceUserResource::class;

    public function getSubheading(): ?string
    {
        return (string) __('Users the apps report, also local ones without an account here. A manual assignment wins; otherwise matched by the identity provider ID, then by the email address.');
    }

    protected function getHeaderActions(): array
    {
        return [
            ServiceUserActions::exportCsv(),
            ServiceUserActions::importCsv(),
        ];
    }
}
