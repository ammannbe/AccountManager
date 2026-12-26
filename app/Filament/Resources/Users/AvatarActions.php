<?php

namespace App\Filament\Resources\Users;

use App\Auth\Permissions;
use App\Avatars\Avatars;
use App\Avatars\InvalidAvatar;
use App\Enums\AvatarSource;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Avatar actions on the person page (App\Avatars\Avatars): upload (with the person's consent),
 * remove (moderation), redistribute. Each action checks the ability again on the server and is audited.
 */
class AvatarActions
{
    public static function group(): ActionGroup
    {
        return ActionGroup::make([
            self::upload(),
            self::redistribute(),
            self::remove(),
        ])
            ->label(__('Avatar'))
            ->icon('heroicon-o-user-circle')
            ->color('gray')
            ->button();
    }

    public static function upload(): Action
    {
        return Action::make('uploadAvatar')
            ->label(fn (User $record): string => (string) ($record->hasAvatar() ? __('Replace avatar') : __('Upload avatar')))
            ->icon('heroicon-o-arrow-up-tray')
            ->authorize(fn (User $record): bool => Permissions::canManageAvatar(Permissions::actor(), $record))
            ->modalHeading(__('Upload avatar'))
            ->modalDescription(__('Only with the consent of the person. The picture is cropped to a square, re-encoded (without metadata) and sent to the login provider and the person\'s Emby users.'))
            ->modalSubmitActionLabel(__('Save avatar'))
            ->schema([
                FileUpload::make('avatar')
                    ->label(__('Picture'))
                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                    ->maxSize((int) config('avatars.max_upload_kb', 5120))
                    ->image()
                    ->imageEditor()
                    ->imageEditorAspectRatioOptions(['1:1'])
                    ->storeFiles(false)
                    ->required(),
                Checkbox::make('consent')
                    ->label(__('The person agrees that this picture is shown in their services.'))
                    ->helperText(__('Only with the consent of the person.'))
                    ->accepted()
                    ->required(),
            ])
            ->action(function (User $record, array $data, Action $action): void {
                Permissions::authorize(Permissions::MANAGE_AVATARS, $record);

                $file = $data['avatar'] ?? null;

                if (is_array($file)) {
                    $file = reset($file);
                }

                if (! $file instanceof TemporaryUploadedFile) {
                    $action->halt();

                    return;
                }

                try {
                    app(Avatars::class)->store($record, (string) $file->get(), AvatarSource::Staff, consent: (bool) ($data['consent'] ?? false));
                } catch (InvalidAvatar $invalid) {
                    Notification::make()->danger()->title(__('The picture was not saved'))->body($invalid->getMessage())->send();
                    $action->halt();

                    return;
                } finally {
                    $file->delete();
                }

                Notification::make()->success()->title(__('Avatar saved'))->body(self::distributionNote($record))->send();
            });
    }

    public static function remove(): Action
    {
        return Action::make('removeAvatar')
            ->label(__('Remove avatar'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->authorize(fn (User $record): bool => Permissions::canManageAvatar(Permissions::actor(), $record))
            ->visible(fn (User $record): bool => $record->hasAvatar())
            ->requiresConfirmation()
            ->modalHeading(__('Remove avatar?'))
            ->modalDescription(__('The picture is deleted here and removed at the login provider and in Emby.'))
            ->action(function (User $record): void {
                Permissions::authorize(Permissions::MANAGE_AVATARS, $record);

                app(Avatars::class)->remove($record);

                Notification::make()->success()->title(__('Avatar removed'))->send();
            });
    }

    public static function redistribute(): Action
    {
        return Action::make('redistributeAvatar')
            ->label(__('Redistribute avatars'))
            ->icon('heroicon-o-arrow-path')
            ->authorize(fn (User $record): bool => Permissions::canManageAvatar(Permissions::actor(), $record))
            ->visible(fn (User $record): bool => app(Avatars::class)->distributable($record))
            ->action(function (User $record): void {
                Permissions::authorize(Permissions::MANAGE_AVATARS, $record);

                $count = app(Avatars::class)->distribute($record);

                Notification::make()
                    ->success()
                    ->title($count === 0 ? __('No service to send the avatar to') : __('Avatar queued for :count target(s)', ['count' => $count]))
                    ->send();
            });
    }

    private static function distributionNote(User $record): string
    {
        $targets = array_column(app(Avatars::class)->targets($record), 'label');

        return $targets === []
            ? (string) __('No login provider identity or Emby user yet; it follows when they are linked.')
            : (string) __('Sent to: :targets.', ['targets' => implode(', ', $targets)]);
    }
}
