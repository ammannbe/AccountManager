<?php

namespace App\Identity;

use RuntimeException;

class IdentityProviderException extends RuntimeException
{
    /**
     * The username is used by another user of the provider (no suffix is ever added).
     */
    public static function usernameTaken(string $username): self
    {
        return new self((string) __('The username :username is taken at the identity provider; an admin sets another one.', ['username' => $username]));
    }
}
