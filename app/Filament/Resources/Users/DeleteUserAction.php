<?php

namespace App\Filament\Resources\Users;

use App\Entitlements\Entitlements;
use App\Enums\SharedContentOnDeletion;
use App\Models\Service;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Radio;

/**
 * Deleting a user in the panel: the admin chooses per deletion whether the apps hand the shared
 * contents over or delete them, or leave it to each app's setting (sent as `shared_content` of
 * user.deleted, omitted for the app default). Private contents are always deleted.
 */
class DeleteUserAction
{
    /** Form value for «app default»; never sent to the apps. */
    public const APP_DEFAULT = 'default';

    public static function make(): DeleteAction
    {
        return DeleteAction::make()
            ->modalDescription(fn (User $record): string => self::description($record))
            ->schema([self::sharedContentRadio()])
            ->using(fn (User $record, array $data): ?bool => $record->deleteWithSharedContent(self::choice($data)));
    }

    /**
     * The radio «Shared contents in the apps» (hand over, delete, app default), also used to delete
     * local app users (ServiceUserActions).
     */
    public static function sharedContentRadio(): Radio
    {
        return Radio::make('shared_content')
            ->label(__('Shared contents in the apps'))
            ->options([
                SharedContentOnDeletion::Transfer->value => SharedContentOnDeletion::Transfer->getLabel(),
                SharedContentOnDeletion::Delete->value => SharedContentOnDeletion::Delete->getLabel(),
                self::APP_DEFAULT => __('App default'),
            ])
            ->descriptions([
                SharedContentOnDeletion::Transfer->value => SharedContentOnDeletion::Transfer->getDescription(),
                SharedContentOnDeletion::Delete->value => SharedContentOnDeletion::Delete->getDescription(),
                self::APP_DEFAULT => __('Each app follows its own setting.'),
            ])
            ->default(self::APP_DEFAULT)
            ->required()
            ->helperText(__('Private contents (only the user\'s, shared with nobody) are always deleted. Shared contents are e.g. cookbooks or lists shared with a household or other users.'));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function choice(array $data): ?SharedContentOnDeletion
    {
        $value = $data['shared_content'] ?? null;

        return is_string($value) ? SharedContentOnDeletion::tryFrom($value) : null;
    }

    private static function description(User $user): string
    {
        $apps = app(Entitlements::class)->deletionRecipients($user)->map(fn (Service $service): string => $service->name)->all();

        $text = __('The user leaves all households and the connected apps delete them with their private contents. This cannot be undone.');

        return $apps === []
            ? $text.' '.__('No app is notified.')
            : $text.' '.__('Notified apps: :apps.', ['apps' => implode(', ', $apps)]);
    }
}
