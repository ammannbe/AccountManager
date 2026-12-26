<?php

namespace App\Filament\Resources\AccountInvitations\Pages;

use App\Filament\Resources\AccountInvitations\AccountInvitationActions;
use App\Filament\Resources\AccountInvitations\AccountInvitationResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

class ListAccountInvitations extends ListRecords
{
    protected static string $resource = AccountInvitationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            AccountInvitationActions::create(),
        ];
    }

    /**
     * The link right after creating it or «New link»: shown once, only its hash is stored.
     */
    public function showLinkAction(): Action
    {
        return AccountInvitationActions::showLink();
    }
}
