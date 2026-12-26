<?php

namespace App\Policies;

use App\Auth\Permissions;
use App\Enums\ModeratorLevel;
use App\Models\ServiceAccount;
use App\Models\User;

/**
 * Access of a person to a service: moderators from level 2 see it and grant or approve it for
 * services with moderators_may_grant; editing, suspending and removing stay with the admins.
 */
class ServiceAccountPolicy
{
    public function viewAny(User $actor): bool
    {
        return Permissions::reaches($actor, ModeratorLevel::Manage);
    }

    public function view(User $actor, ServiceAccount $account): bool
    {
        return Permissions::reaches($actor, ModeratorLevel::Manage);
    }

    public function create(User $actor): bool
    {
        return Permissions::canGrant($actor);
    }

    public function update(User $actor, ServiceAccount $account): bool
    {
        return (bool) $actor->is_admin;
    }

    public function delete(User $actor, ServiceAccount $account): bool
    {
        return (bool) $actor->is_admin;
    }

    public function deleteAny(User $actor): bool
    {
        return (bool) $actor->is_admin;
    }
}
