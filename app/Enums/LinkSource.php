<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * How a reported user (service_users) was linked to a person; see App\Accounts\PersonRegister.
 */
enum LinkSource: string implements HasColor, HasLabel
{
    /** Stored by the import (same email or identity). */
    case Auto = 'auto';
    /** Assigned or detached by an admin (also by the CSV review); always wins. */
    case Manual = 'manual';

    public function getLabel(): string
    {
        return match ($this) {
            self::Auto => __('Automatic'),
            self::Manual => __('Manual'),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Auto => 'gray',
            self::Manual => 'info',
        };
    }
}
