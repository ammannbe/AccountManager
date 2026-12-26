<?php

namespace App\Filament\Resources\Users\RelationManagers;

use App\Auth\Permissions;
use App\Connectors\ConnectorException;
use App\Connectors\VaultwardenConnector;
use App\Enums\AccountStatus;
use App\Models\ServiceAccount;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

/**
 * Vaultwarden actions on the access of a person (admins only): resend the open invitation, and the
 * explicit, irrevocable «Delete vault in Vaultwarden» (only with the service setting allow_delete;
 * the connector itself never deletes a vault).
 */
class VaultwardenAccountActions
{
    /**
     * @return list<Action>
     */
    public static function all(): array
    {
        return [self::resendInvitation(), self::deleteVault()];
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

    /**
     * «Delete vault in Vaultwarden»: names the person and the address, needs the address typed in
     * and, for users the connector did not invite, the extra tick. Checked again on the server.
     */
    public static function deleteVault(): Action
    {
        return Action::make('vaultwardenDeleteVault')
            ->authorize(fn (): bool => Permissions::isAdmin())
            ->label(__('Delete vault in Vaultwarden'))
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->visible(fn (ServiceAccount $record): bool => Permissions::isAdmin() && VaultwardenConnector::mayDeleteVault($record) && $record->user->hasEmail())
            ->modalIcon(Heroicon::OutlinedExclamationTriangle)
            ->modalIconColor('danger')
            ->modalHeading(fn (ServiceAccount $record): string => __('Delete the vault of :name?', ['name' => $record->user->name]))
            ->modalDescription(fn (ServiceAccount $record): string => __('This deletes the Vaultwarden user of :name (:email) with the whole vault, including all passwords, notes and attachments, irrevocably. Vaultwarden has no undo; only a backup of the server brings it back. The access in the AccountManager stays.', [
                'name' => $record->user->name,
                'email' => (string) $record->user->email,
            ]))
            ->schema(fn (ServiceAccount $record): array => array_values(array_filter([
                VaultwardenConnector::isLinked($record)
                    ? Checkbox::make('include_linked')
                        ->label(__('Also for linked users'))
                        ->helperText(__('This Vaultwarden user was not invited by the connector (it existed before or was linked by hand). Tick it only if its vault must go as well.'))
                        ->accepted()
                    : null,
                TextInput::make('confirm_email')
                    ->label(__('Type the email address of the person to confirm'))
                    ->placeholder((string) $record->user->email)
                    ->required()
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                        if (! self::confirmed($record, $value)) {
                            $fail(__('The address does not match.'));
                        }
                    }),
            ])))
            ->modalSubmitActionLabel(__('Delete vault irrevocably'))
            ->action(function (ServiceAccount $record, array $data): void {
                Permissions::authorize(Permissions::ADMINISTER);

                // Again on the server: a crafted request gets nothing the dialog does not allow.
                if (! VaultwardenConnector::mayDeleteVault($record) || ! self::confirmed($record, $data['confirm_email'] ?? null)) {
                    throw new AuthorizationException(__('You may not delete this vault.'));
                }

                $includeLinked = (bool) ($data['include_linked'] ?? false);

                if (VaultwardenConnector::isLinked($record) && ! $includeLinked) {
                    throw new AuthorizationException(__('You may not delete this vault.'));
                }

                try {
                    $deleted = app(VaultwardenConnector::class)->deleteVault($record, $includeLinked);
                } catch (ConnectorException $exception) {
                    Notification::make()->title(__('The vault was not deleted'))->body(Str::limit($exception->getMessage(), 300))->danger()->persistent()->send();

                    return;
                }

                Notification::make()
                    ->title($deleted ? __('The vault was deleted in Vaultwarden.') : __('The Vaultwarden user was already gone.'))
                    ->success()
                    ->send();
            });
    }

    private static function confirmed(ServiceAccount $account, mixed $value): bool
    {
        $email = $account->user->email;

        return is_string($value) && $email !== null && $email !== '' && mb_strtolower(trim($value)) === mb_strtolower($email);
    }
}
