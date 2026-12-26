<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum ConnectorAction: string implements HasLabel
{
    case Provision = 'provision';
    case Suspend = 'suspend';
    case Resume = 'resume';
    case Deprovision = 'deprovision';
    // Scheduled check of the external state, or a one-off change like the adoption of Wizarr accounts.
    case Check = 'check';

    public function getLabel(): string
    {
        return match ($this) {
            self::Provision => __('Provision'),
            self::Suspend => __('Suspend'),
            self::Resume => __('Resume'),
            self::Deprovision => __('Deprovision'),
            self::Check => __('Check'),
        };
    }
}
