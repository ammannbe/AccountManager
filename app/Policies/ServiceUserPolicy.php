<?php

namespace App\Policies;

use App\Auth\Permissions;
use App\Enums\ModeratorLevel;
use App\Models\ServiceUser;
use App\Models\User;

/**
 * Reported users are read-only (the apps own them); the person register actions ask
 * Permissions::MANAGE_PERSONS themselves.
 */
class ServiceUserPolicy
{
    public function viewAny(User $actor): bool
    {
        return Permissions::reaches($actor, ModeratorLevel::Manage);
    }

    public function view(User $actor, ServiceUser $serviceUser): bool
    {
        return Permissions::reaches($actor, ModeratorLevel::Manage);
    }

    public function create(User $actor): bool
    {
        return false;
    }

    public function update(User $actor, ServiceUser $serviceUser): bool
    {
        return false;
    }

    public function delete(User $actor, ServiceUser $serviceUser): bool
    {
        return false;
    }

    public function deleteAny(User $actor): bool
    {
        return false;
    }
}
