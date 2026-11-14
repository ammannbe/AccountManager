<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum AnnouncementType: string implements HasColor, HasLabel
{
    case Feature = 'feature';
    case Info = 'info';
    case Maintenance = 'maintenance';

    public function getLabel(): string
    {
        return match ($this) {
            self::Feature => __('New feature'),
            self::Info => __('Information'),
            self::Maintenance => __('Maintenance'),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Feature => 'success',
            self::Info => 'info',
            self::Maintenance => 'warning',
        };
    }
}
