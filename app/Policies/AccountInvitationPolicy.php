<?php

namespace App\Policies;

use App\Auth\Permissions;
use App\Models\AccountInvitation;
use App\Models\User;

/**
 * Invitations by link: every moderator level creates them and manages the own ones, level 2 and 3
 * also see the others, admins manage all. Nobody deletes them by hand (revoke; invitations:prune).
 */
class AccountInvitationPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can(Permissions::INVITE);
    }

    public function view(User $actor, AccountInvitation $invitation): bool
    {
        return Permissions::canSeeInvitation($actor, $invitation);
    }

    public function create(User $actor): bool
    {
        return $actor->can(Permissions::INVITE);
    }

    public function update(User $actor, AccountInvitation $invitation): bool
    {
        return Permissions::canManageInvitation($actor, $invitation);
    }

    public function delete(User $actor, AccountInvitation $invitation): bool
    {
        return false;
    }

    public function deleteAny(User $actor): bool
    {
        return false;
    }
}
