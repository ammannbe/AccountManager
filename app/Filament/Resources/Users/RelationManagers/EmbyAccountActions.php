<?php

namespace App\Filament\Resources\Users\RelationManagers;

use App\Auth\Permissions;
use App\Connectors\ConnectorException;
use App\Connectors\Emby\EmbyUserDeletion;
use App\Connectors\EmbyConnector;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\User;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Throwable;

/**
 * «Delete Emby user» on the access of a person (admins only, docs/emby.md section 5): deletes the Emby
 * user in Emby, also a linked or adopted one; the tick «Also remove the access in the account»
 * removes the access afterwards without a second call. The same dialog is used for listed Emby
 * users without a person (ServiceUserActions::deleteInEmby()). Checked again on the server.
 */
class EmbyAccountActions
{
    /**
     * @return list<Action>
     */
    public static function all(): array
    {
        return [self::deleteUser()];
    }

    public static function deleteUser(): Action
    {
        return self::dialog(Action::make('embyDeleteUser'))
            ->visible(fn (ServiceAccount $record): bool => Permissions::isAdmin() && EmbyUserDeletion::mayOfferForAccount($record))
            ->modalHeading(fn (ServiceAccount $record): string => __('Delete Emby user :name?', ['name' => self::name($record->service, (string) $record->external_id)]))
            ->modalDescription(fn (ServiceAccount $record): string => self::description($record->service, (string) $record->external_id, $record->user, ($record->connector_data['origin'] ?? null) !== EmbyConnector::CREATED))
            ->mountUsing(fn (ServiceAccount $record, Action $action, ?Schema $schema) => self::check($record->service, (string) $record->external_id, $action, $schema))
            ->schema(fn (ServiceAccount $record): array => [
                Checkbox::make('remove_access')
                    ->label(__('Also remove the access in the account'))
                    ->helperText(__('Removes the access of :person to :service in the AccountManager afterwards, without a second call to Emby. Off: the access stays and shows «Account deleted in the service».', ['person' => $record->user->name, 'service' => $record->service->name]))
                    ->default(true),
                self::confirmField($record->service, (string) $record->external_id),
            ])
            ->action(function (ServiceAccount $record, array $data): void {
                Permissions::authorize(Permissions::ADMINISTER);

                // Again on the server: a crafted request gets nothing the dialog does not allow.
                if (! EmbyUserDeletion::mayOfferForAccount($record)) {
                    throw new AuthorizationException(__('You may not delete this Emby user.'));
                }

                self::run($record->service, (string) $record->external_id, $data['confirm_name'] ?? null, (bool) ($data['remove_access'] ?? false));
            });
    }

    /**
     * The common part of both actions: admins only, danger, the confirmation.
     */
    public static function dialog(Action $action): Action
    {
        return $action
            ->authorize(fn (): bool => Permissions::isAdmin())
            ->label(__('Delete Emby user'))
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->modalIcon(Heroicon::OutlinedExclamationTriangle)
            ->modalIconColor('danger')
            ->modalSubmitActionLabel(__('Delete Emby user irrevocably'));
    }

    public static function description(Service $service, string $embyId, ?User $person, bool $linked): string
    {
        $name = self::name($service, $embyId);
        $text = $person !== null
            ? __('This deletes the Emby user «:name» (ID :id) of :person in Emby irrevocably, with its watch history, favourites and settings. Emby has no undo; only a backup of the server brings it back.', ['name' => $name, 'id' => $embyId, 'person' => $person->name])
            : __('This deletes the Emby user «:name» (ID :id) in Emby irrevocably, with its watch history, favourites and settings. It belongs to no person in the AccountManager. Emby has no undo; only a backup of the server brings it back.', ['name' => $name, 'id' => $embyId]);

        return $linked ? $text.' '.__('The AccountManager did not create this Emby user (linked or adopted).') : $text;
    }

    public static function confirmField(Service $service, string $embyId): TextInput
    {
        $name = self::name($service, $embyId);

        return TextInput::make('confirm_name')
            ->label(__('Type the name of the Emby user to confirm'))
            ->placeholder($name)
            ->required()
            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($name): void {
                if (! is_string($value) || mb_strtolower(trim($value)) !== mb_strtolower($name)) {
                    $fail(__('The name does not match.'));
                }
            });
    }

    /**
     * When the dialog opens: Emby administrators and the template user are refused right away.
     */
    public static function check(Service $service, string $embyId, Action $action, ?Schema $schema): void
    {
        $refusal = null;

        if (EmbyUserDeletion::isTemplate($service, $embyId, self::name($service, $embyId))) {
            $refusal = (string) __('This is the template user of the service; it is never deleted here.');
        } else {
            try {
                $user = EmbyConnector::client($service)->user($embyId);

                if ($user !== null && (bool) ($user['Policy']['IsAdministrator'] ?? false)) {
                    $refusal = (string) __('This Emby user is an Emby administrator and is never deleted here. Remove the administrator right in Emby first.');
                } elseif ($user !== null && EmbyUserDeletion::isTemplate($service, $embyId, (string) ($user['Name'] ?? ''))) {
                    $refusal = (string) __('This is the template user of the service; it is never deleted here.');
                }
            } catch (Throwable $exception) {
                $refusal = (string) __('Emby could not be reached: :message', ['message' => Str::limit($exception->getMessage(), 200)]);
            }
        }

        if ($refusal !== null) {
            Notification::make()->title(__('The Emby user was not deleted'))->body($refusal)->danger()->persistent()->send();
            $action->cancel();
        }

        $schema?->fill();
    }

    public static function run(Service $service, string $embyId, mixed $typedName, bool $removeAccess): void
    {
        try {
            $result = app(EmbyUserDeletion::class)->delete($service, $embyId, $typedName, $removeAccess);
        } catch (ConnectorException $exception) {
            Notification::make()->title(__('The Emby user was not deleted'))->body(Str::limit($exception->getMessage(), 300))->danger()->persistent()->send();

            return;
        }

        Notification::make()
            ->title($result['deleted'] ? __('The Emby user was deleted.') : __('The Emby user was already gone in Emby.'))
            ->body($result['access_removed'] ? (string) __('The access in the account was removed as well.') : null)
            ->success()
            ->send();
    }

    private static function name(Service $service, string $embyId): string
    {
        return EmbyUserDeletion::expectedName($service, $embyId);
    }
}
