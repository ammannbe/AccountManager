<?php

namespace App\Accounts;

use App\Models\AccountInvitation;
use App\Models\ServiceAccount;
use App\Models\User;

/**
 * The result of redeeming an invitation without an email address (InvitationsWithoutEmail).
 */
final class InvitationRedemption
{
    /**
     * @param  list<ServiceAccount>  $accounts
     */
    public function __construct(
        public readonly User $user,
        public readonly array $accounts,
        public readonly AccountInvitation $invitation,
        public readonly bool $emailConfirmationSent,
    ) {}
}
