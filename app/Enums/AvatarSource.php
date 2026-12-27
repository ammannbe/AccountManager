<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Who set the avatar of a person (users.avatar_source).
 */
enum AvatarSource: string implements HasLabel
{
    // The person in the portal.
    case Person = 'self';
    // An admin or moderator in the panel.
    case Staff = 'staff';
    // Taken over from the person's Emby user by an admin.
    case Emby = 'emby';

    public function getLabel(): string
    {
        return match ($this) {
            self::Person => __('Uploaded by the person'),
            self::Staff => __('Uploaded by the team'),
            self::Emby => __('Taken over from Emby'),
        };
    }
}
