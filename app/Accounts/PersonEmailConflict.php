<?php

namespace App\Accounts;

use App\Models\User;
use DomainException;

/**
 * Another person has the address (or its identity): nothing is merged automatically, an admin
 * assigns the app accounts or merges the persons by hand.
 */
class PersonEmailConflict extends DomainException
{
    public function __construct(public readonly User $owner, public readonly string $email)
    {
        parent::__construct((string) __('The address :email belongs to :name already. Nothing is merged automatically: assign the accounts in the services to that person or merge the two persons by hand.', [
            'email' => $email,
            'name' => $owner->name,
        ]));
    }
}
