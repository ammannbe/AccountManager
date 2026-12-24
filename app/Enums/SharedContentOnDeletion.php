<?php

namespace App\Enums;

use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * What the apps do with the shared contents of a deleted user, chosen per deletion and sent as
 * the optional `shared_content` of `user.deleted`. No choice (null) = the app's own setting.
 * Private contents are always deleted.
 */
enum SharedContentOnDeletion: string implements HasDescription, HasLabel
{
    case Transfer = 'transfer';
    case Delete = 'delete';

    public function getLabel(): string
    {
        return match ($this) {
            self::Transfer => __('Hand over (to another member)'),
            self::Delete => __('Delete'),
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::Transfer => __('Shared contents go to another member who has access to them (e.g. a household admin); without one they are deleted.'),
            self::Delete => __('Shared contents are deleted as well; the other members lose them.'),
        };
    }
}
