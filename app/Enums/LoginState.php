<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Whether a person can log in (User::loginState()); persons without an identity are only listed.
 */
enum LoginState: string implements HasColor, HasLabel
{
    /** No identity at the provider: no login, only services without an email requirement. */
    case Listed = 'listed';
    /** An admin added an address; the confirmation by mail is open. */
    case Pending = 'pending';
    /** Identity at the provider (oidc_sub) or the local emergency password of an admin. */
    case Account = 'account';

    public function getLabel(): string
    {
        return match ($this) {
            self::Listed => __('Listed only'),
            self::Pending => __('Email pending'),
            self::Account => __('With account'),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Listed => 'gray',
            self::Pending => 'warning',
            self::Account => 'success',
        };
    }
}
