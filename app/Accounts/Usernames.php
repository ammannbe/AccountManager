<?php

namespace App\Accounts;

use App\Auth\Permissions;
use App\Identity\IdentityProvider;
use App\Identity\IdentityProviderException;
use App\Models\User;
use App\Rules\UsernameRules;

/**
 * Sets the username of a person by hand (admins and the console only). A person with an identity gets
 * it at the provider first; when the provider refuses (taken, unreachable) the local value stays.
 * Clearing a username only clears the local value (the provider keeps its own).
 */
class Usernames
{
    public function __construct(
        private readonly IdentityProvider $provider,
        private readonly UsernameGenerator $generator,
    ) {}

    /**
     * @throws \DomainException for a username that is not allowed or taken
     * @throws IdentityProviderException when the provider refuses it (nothing is changed then)
     */
    public function change(User $user, ?string $username, string $source = 'admin'): void
    {
        if (Permissions::actor() !== null) {
            Permissions::authorize(Permissions::SET_USERNAME);
        }

        $username = $username === null || trim($username) === '' ? null : UsernameRules::normalize($username);

        if ($username === $user->username) {
            if ($user->isDirty()) {
                $user->save();
            }

            return;
        }

        if ($username !== null) {
            $problem = UsernameRules::problem($username) ?? $this->generator->taken($username, $user);

            if ($problem !== null) {
                throw new \DomainException($problem);
            }

            if ($user->oidc_sub !== null && $this->provider->manages()) {
                $name = $user->hasCompleteName() ? $user->first_name.' '.$user->last_name : (string) $user->name;
                $this->provider->updateUser($user->oidc_sub, $name, null, $username);
            }
        }

        $user->username = $username;
        $user->usernameSource = $source;
        $user->save();
    }
}
