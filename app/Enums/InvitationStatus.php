<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Derived status of an invitation (App\Models\AccountInvitation::status()): redeemed and revoked win
 * over the expiry.
 */
enum InvitationStatus: string implements HasColor, HasLabel
{
    case Open = 'open';
    case Expired = 'expired';
    case Completed = 'completed';
    case Revoked = 'revoked';

    public function getLabel(): string
    {
        return match ($this) {
            self::Open => __('Open'),
            self::Expired => __('Expired'),
            self::Completed => __('Redeemed'),
            self::Revoked => __('Revoked'),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Open => 'info',
            self::Expired => 'warning',
            self::Completed => 'success',
            self::Revoked => 'gray',
        };
    }
}
