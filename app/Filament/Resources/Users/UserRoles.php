<?php

namespace App\Filament\Resources\Users;

use App\Accounts\UsernameGenerator;
use App\Auth\Permissions;
use App\Enums\ModeratorLevel;
use App\Models\User;
use Illuminate\Support\Arr;

/**
 * Saves the user form: the roles (is_admin, moderator_level) and the username are not fillable and
 * only taken from an admin; for moderators only the person fields they may change are kept, whatever
 * the request sends. A person a moderator creates gets the generated username when it is free (none
 * otherwise: an admin sets one). Admins change the username of existing persons through
 * App\Accounts\Usernames (EditUser), so the identity provider follows.
 */
class UserRoles
{
    /** Fields a moderator may set (the address only on create; afterwards through «Add email address»). */
    private const MODERATOR_FIELDS = ['name', 'first_name', 'last_name', 'email'];

    private const MODERATOR_UPDATE_FIELDS = ['name', 'first_name', 'last_name'];

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fill(User $user, array $data): User
    {
        if (! Permissions::isAdmin()) {
            $user->fill(Arr::only($data, $user->exists ? self::MODERATOR_UPDATE_FIELDS : self::MODERATOR_FIELDS));

            if (! $user->exists) {
                $suggestion = app(UsernameGenerator::class)->suggest($user->first_name, $user->last_name);
                $user->username = $suggestion->available() ? $suggestion->username : null;
                $user->usernameSource = 'generated';
            }

            return $user;
        }

        $user->fill(Arr::except($data, ['is_admin', 'moderator_level', 'username']));

        if (! $user->exists && filled($data['username'] ?? null)) {
            $user->username = (string) $data['username'];
            $user->usernameSource = $user->username === app(UsernameGenerator::class)->generate($user->first_name, $user->last_name) ? 'generated' : 'admin';
        }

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
