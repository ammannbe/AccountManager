<?php

namespace App\Filament\Resources\Users\Pages;

use App\Accounts\Usernames;
use App\Auth\Permissions;
use App\Avatars\Avatars;
use App\Billing\BillingAddress;
use App\Filament\Resources\QuittoInvoices\QuittoActions;
use App\Filament\Resources\Users\AvatarActions;
use App\Filament\Resources\Users\DeleteUserAction;
use App\Filament\Resources\Users\PersonEmailAction;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\Users\UserRoles;
use App\Identity\IdentityProviderException;
use App\Models\User;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            PersonEmailAction::make(),
            AvatarActions::group(),
            ...QuittoActions::user(),
            DeleteUserAction::make()
                ->modalHeading(fn (User $record): string => (string) __('Delete :name?', ['name' => $record->name]))
                ->before(fn (User $record) => Permissions::authorize('delete', $record)),
        ];
    }

    /**
     * The avatar (or the initials) before the usual heading.
     */
    public function getHeading(): string|Htmlable|null
    {
        /** @var User $record */
        $record = $this->getRecord();
        $parent = parent::getHeading();
        $heading = $parent instanceof Htmlable ? $parent->toHtml() : e((string) $parent);
        $src = app(Avatars::class)->url($record) ?? Avatars::placeholder($record);

        // Inline styles: the panel theme does not ship the portal's utility classes.
        return new HtmlString('<span style="display:inline-flex;align-items:center;gap:0.75rem"><img src="'.e($src).'" alt="" data-avatar style="display:inline-block;width:2.75rem;height:2.75rem;border-radius:9999px;object-fit:cover;flex-shrink:0;background-color:#e7e5e4">'.$heading.'</span>');
    }

    /**
     * Where the avatar came from and whether it reached the targets (latest sync per target).
     */
    public function getSubheading(): string|Htmlable|null
    {
        /** @var User $record */
        $record = $this->getRecord();

        return app(Avatars::class)->summary($record);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        Permissions::authorize('update', $record);

        /** @var User $record */
        UserRoles::fill($record, $data);

        // Only admins send the username (the field is not dehydrated for moderators, UserRoles and
        // User::guardUsername() refuse it anyway); the provider gets it first, a refusal changes nothing.
        if (Permissions::isAdmin() && array_key_exists('username', $data) && ($data['username'] ?? null) !== $record->username) {
            try {
                app(Usernames::class)->change($record, $data['username'] === null ? null : (string) $data['username']);
            } catch (IdentityProviderException|\DomainException $exception) {
                Notification::make()->danger()->title(__('The username was not changed'))->body($exception->getMessage())->persistent()->send();
                $this->halt();
            }

            return $record;
        }

        $record->save();

        return $record;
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
