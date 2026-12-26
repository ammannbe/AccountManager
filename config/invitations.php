<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Invitations by link (App\Accounts\Invitations)
    |--------------------------------------------------------------------------
    |
    | Admins and moderators create an invitation link without an address; the
    | invited person enters and confirms it (double opt-in) and gets the chosen
    | services right away. Independent of AUTH_SIGNUP_ENABLED, but needs a
    | managed identity provider (IDENTITY_DRIVER=pocket-id).
    |
    */

    // Default validity of a new invitation (the inviter chooses per invitation).
    'lifetime_days' => (int) env('INVITATION_LIFETIME_DAYS', 14),

    // Default validity of an invitation without an email address (the link is the only proof).
    'lifetime_days_no_email' => (int) env('INVITATION_LIFETIME_DAYS_NO_EMAIL', 7),

    // Expired or revoked invitations stay this long (extend or new link possible), then invitations:prune deletes them.
    'prune_grace_days' => (int) env('INVITATION_PRUNE_GRACE_DAYS', 14),

    // Open invitations per moderator at the same time (admins: unlimited).
    'max_open_per_moderator' => (int) env('INVITATION_MAX_OPEN_PER_MODERATOR', 10),

    // Confirmation mails per invitation (entering the address and «Resend confirmation»).
    'max_confirmation_mails' => 3,

    // Redeemed invitations stay as a log; afterwards only the token hash is cleared.
    'completed_retention_days' => 365,

];
