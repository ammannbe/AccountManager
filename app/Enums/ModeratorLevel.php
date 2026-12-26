<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * Cumulative moderator levels (users.moderator_level): each level includes the ones below. Admins
 * (users.is_admin) are never moderators; the abilities live in App\Auth\Permissions.
 */
enum ModeratorLevel: int implements HasColor, HasDescription, HasLabel
{
    /** Create invitations and manage the own ones (services only with moderators_may_grant). */
    case Invite = 1;
    /** Plus: see and complete persons, the person register and access to released services. */
    case Manage = 2;
    /** Plus: delete persons. */
    case Delete = 3;

    public function includes(self $level): bool
    {
        return $this->value >= $level->value;
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::Invite => __('Invite'),
            self::Manage => __('Manage'),
            self::Delete => __('Delete'),
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::Invite => __('Level 1: create invitations (only services released for moderators) and manage the own ones.'),
            self::Manage => __('Level 2: also see all invitations, see and complete persons (name, email confirmation), the person register (import, assign, detach, CSV) and grant access to services released for moderators.'),
            self::Delete => __('Level 3: also delete persons (not admins, not themselves, no moderators of the same or a higher level).'),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Invite => 'gray',
            self::Manage => 'info',
            self::Delete => 'warning',
        };
    }
}
