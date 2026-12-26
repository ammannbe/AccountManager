<?php

namespace App\Policies;

use App\Auth\Permissions;
use App\Enums\ModeratorLevel;
use App\Models\User;

/**
 * Persons in the panel (App\Auth\Permissions): admins everything but deleting the last admin,
 * moderators from level 2 see and complete persons below their level, level 3 deletes them.
 */
class UserPolicy
{
    public function viewAny(User $actor): bool
    {
        return Permissions::reaches($actor, ModeratorLevel::Manage);
    }

    public function view(User $actor, User $user): bool
    {
        return Permissions::reaches($actor, ModeratorLevel::Manage);
    }

    public function create(User $actor): bool
    {
        return Permissions::reaches($actor, ModeratorLevel::Manage);
    }

    public function update(User $actor, User $user): bool
    {
        return Permissions::canManage($actor, $user);
    }

    public function delete(User $actor, User $user): bool
    {
        return Permissions::canDelete($actor, $user);
    }

    public function deleteAny(User $actor): bool
    {
        return (bool) $actor->is_admin;
    }
}
