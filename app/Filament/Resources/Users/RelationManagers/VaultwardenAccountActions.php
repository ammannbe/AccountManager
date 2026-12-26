<?php

namespace App\Filament\Resources\Users\RelationManagers;

use App\Auth\Permissions;
use App\Connectors\ConnectorException;
use App\Connectors\VaultwardenConnector;
use App\Enums\AccountStatus;
use App\Models\ServiceAccount;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;

/**
 * Vaultwarden actions on the access of a person (admins only): resend the open invitation.
 */
class VaultwardenAccountActions
{
    /**
     * @return list<Action>
     */
    public static function all(): array
    {
        return [self::resendInvitation()];
    }

    public static function resendInvitation(): Action
    {
        return Action::make('vaultwardenResendInvitation')
            ->authorize(fn (): bool => Permissions::isAdmin())
            ->label(__('Resend invitation'))
            ->icon(Heroicon::OutlinedEnvelope)
            ->color('gray')
            ->requiresConfirmation()
            ->modalDescription(__('Vaultwarden mails the invitation to register again.'))
            ->visible(fn (ServiceAccount $record): bool => $record->service->connector === VaultwardenConnector::KEY
                && $record->status === AccountStatus::Active
                && $record->external_id !== null
                && ($record->connector_data['state'] ?? null) === VaultwardenConnector::INVITED)
            ->action(function (ServiceAccount $record): void {
                Permissions::authorize(Permissions::ADMINISTER);

                try {
                    $sent = app(VaultwardenConnector::class)->resendInvitation($record);
                } catch (ConnectorException $exception) {
                    Notification::make()->title(__('The invitation was not sent'))->body(Str::limit($exception->getMessage(), 300))->danger()->send();

                    return;
                }

                $sent
                    ? Notification::make()->title(__('Vaultwarden sent the invitation again.'))->success()->send()
                    : Notification::make()->title(__('Not sent: the person has registered by now.'))->warning()->send();
            });
    }
}
