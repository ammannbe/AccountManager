<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum AnnouncementTarget: string implements HasLabel
{
    case All = 'all';
    case Selected = 'selected';

    public function getLabel(): string
    {
        return match ($this) {
            self::All => __('All services'),
            self::Selected => __('Selected services'),
        };
    }
}
