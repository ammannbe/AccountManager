<?php

namespace App\Accounts;

use App\Models\Service;
use App\Models\User;
use DomainException;

/**
 * The person may not get an account at the service (App\Accounts\Access::allows()).
 */
class AccessRefused extends DomainException
{
    public static function needsEmail(User $user, Service $service): self
    {
        return new self((string) __(':service needs a confirmed email address; :name has none yet (add one and let the person confirm it).', [
            'service' => $service->name,
            'name' => $user->name,
        ]));
    }
}
