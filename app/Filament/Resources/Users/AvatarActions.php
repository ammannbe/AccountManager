<?php

namespace App\Filament\Resources\Users;

use App\Auth\Permissions;
use App\Avatars\Avatars;
use App\Avatars\EmbyAvatarImport;
use App\Avatars\InvalidAvatar;
use App\Connectors\ConnectorException;
use App\Connectors\EmbyConnector;
use App\Enums\AccountStatus;
use App\Enums\AvatarSource;
use App\Models\ServiceAccount;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Avatar actions on the person page (App\Avatars\Avatars): upload, remove (moderation),
 * redistribute; admins also take over a picture from Emby. A stored picture is distributed right
 * away. Each action checks the ability again on the server and is audited.
 */
class AvatarActions
{
    public static function group(): ActionGroup
    {
        return ActionGroup::make([
            self::upload(),
            self::redistribute(),
            self::importFromEmby(),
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
            ->modalDescription(__('The picture is cropped to a square, re-encoded (without metadata) and sent to the login provider and the person\'s Emby users.'))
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
                    app(Avatars::class)->store($record, (string) $file->get(), AvatarSource::Staff);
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

    public static function importFromEmby(): Action
    {
        return Action::make('importEmbyAvatar')
            ->label(__('Take over avatar from Emby'))
            ->icon('heroicon-o-arrow-down-tray')
            ->authorize(fn (): bool => Permissions::isAdmin())
            ->visible(fn (User $record): bool => ! $record->hasAvatar() && self::embyAccounts($record) !== [])
            ->requiresConfirmation()
            ->modalHeading(__('Take over avatar from Emby?'))
            ->modalDescription(__('The picture of the person\'s Emby user becomes the avatar and is sent to the login provider and the person\'s other Emby users.'))
            ->action(function (User $record): void {
                Permissions::authorize(Permissions::ADMINISTER);

                $result = ['outcome' => EmbyAvatarImport::NONE, 'message' => (string) __('No Emby user linked.')];

                foreach (self::embyAccounts($record) as $account) {
                    try {
                        $result = app(EmbyAvatarImport::class)->import($account);
                    } catch (ConnectorException $exception) {
                        $result = ['outcome' => EmbyAvatarImport::INVALID, 'message' => $exception->getMessage()];
                    }

                    if ($result['outcome'] === EmbyAvatarImport::IMPORTED) {
                        break;
                    }
                }

                Notification::make()
                    ->title($result['outcome'] === EmbyAvatarImport::IMPORTED ? __('Avatar taken over') : __('No avatar taken over'))
                    ->body($result['message'])
                    ->color($result['outcome'] === EmbyAvatarImport::IMPORTED ? 'success' : 'warning')
                    ->send();
            });
    }

    /**
     * @return list<ServiceAccount>
     */
    private static function embyAccounts(User $record): array
    {
        return array_values($record->serviceAccounts()->with('service')
            ->whereNotNull('external_id')
            ->where('status', '!=', AccountStatus::Requested)
            ->get()
            ->filter(fn (ServiceAccount $account): bool => $account->service->connector === EmbyConnector::KEY)
            ->all());
    }

    private static function distributionNote(User $record): string
    {
        $targets = array_column(app(Avatars::class)->targets($record), 'label');

        return $targets === []
            ? (string) __('No login provider identity or Emby user yet; it follows when they are linked.')
            : (string) __('Sent to: :targets.', ['targets' => implode(', ', $targets)]);
    }
}
