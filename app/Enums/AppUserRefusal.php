<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Why an app refused app_user.deleted (409 `reason`).
 */
enum AppUserRefusal: string implements HasLabel
{
    /** The app user is linked to the identity provider: delete it through the person (user.deleted). */
    case Linked = 'linked';

    /** Emergency admin or last admin of the app. */
    case Protected = 'protected';

    /** The address in the app differs from the reported one. */
    case Mismatch = 'mismatch';

    public function getLabel(): string
    {
        return match ($this) {
            self::Linked => __('Linked with the identity provider – delete it through the person.'),
            self::Protected => __('Protected (emergency admin or last admin of the app).'),
            self::Mismatch => __('The email address does not match the one in the app.'),
        };
    }
}
