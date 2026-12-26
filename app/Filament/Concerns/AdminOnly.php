<?php

namespace App\Filament\Concerns;

use App\Auth\Permissions;

/**
 * Resources outside the person area (catalog, billing, Quitto, connectors, announcements, webhooks,
 * households, audit log): only admins see them in the navigation and open their pages; Filament
 * checks canAccess() on every Livewire request of a resource page, so moderators get a 403.
 */
trait AdminOnly
{
    public static function canAccess(): bool
    {
        return Permissions::isAdmin() && static::canViewAny();
    }
}
