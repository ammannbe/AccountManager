<?php

namespace App\Filament\Resources\Users;

use App\Auth\Permissions;
use App\Enums\ModeratorLevel;
use App\Models\User;
use Illuminate\Support\Arr;

/**
 * Saves the user form: the roles (is_admin, moderator_level) are not fillable and only taken from an
 * admin; for moderators only the person fields they may change are kept, whatever the request sends.
 */
class UserRoles
{
    /** Fields a moderator may set (the address only on create; afterwards through «Add email address»). */
    private const MODERATOR_FIELDS = ['name', 'email'];

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fill(User $user, array $data): User
    {
        if (! Permissions::isAdmin()) {
            return $user->fill(Arr::only($data, $user->exists ? ['name'] : self::MODERATOR_FIELDS));
        }

        $user->fill(Arr::except($data, ['is_admin', 'moderator_level']));

        if (array_key_exists('is_admin', $data)) {
            $user->is_admin = (bool) $data['is_admin'];
        }

        if ($user->is_admin) {
            // Admins win: the (disabled) level goes.
            $user->moderator_level = null;
        } elseif (array_key_exists('moderator_level', $data)) {
            $level = $data['moderator_level'];
            $user->moderator_level = $level instanceof ModeratorLevel ? $level : ModeratorLevel::tryFrom((int) $level);
        }

        return $user;
    }
}
