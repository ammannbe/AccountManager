<?php

namespace App\Enums;

use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * Where the apps show an announcement (docs/ANNOUNCEMENTS-API.md, section 4).
 */
enum AnnouncementChannel: string implements HasDescription, HasLabel
{
    case InApp = 'in_app';
    case Banner = 'banner';
    case Push = 'push';
    case Email = 'email';

    public function getLabel(): string
    {
        return match ($this) {
            self::InApp => __('In the app (news)'),
            self::Banner => __('Banner'),
            self::Push => __('Push notification'),
            self::Email => __('Email'),
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::InApp => __('Bell with a counter and the news list.'),
            self::Banner => __('Shown once at the top of the app.'),
            self::Push => __('Only to users who allowed push notifications.'),
            self::Email => __('Sent by the app; only to users who opted in (maintenance: unless they opted out).'),
        };
    }

    /**
     * Channels the apps send themselves and report delivery counts for.
     */
    public function isSent(): bool
    {
        return $this === self::Push || $this === self::Email;
    }
}
