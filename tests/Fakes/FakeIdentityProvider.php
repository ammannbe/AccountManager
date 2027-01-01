<?php

namespace Tests\Fakes;

use App\Identity\IdentityProvider;
use App\Identity\IdentityProviderException;
use App\Identity\IdentityUser;

class FakeIdentityProvider implements IdentityProvider
{
    /** @var array<string, IdentityUser> */
    public array $users = [];

    /** @var array<string, list<string>> */
    public array $groups = [];

    /** @var list<string> */
    public array $loginCodes = [];

    /** @var array<string, bool> */
    public array $verified = [];

    public bool $failUpdates = false;

    public bool $failSync = false;

    public function __construct(public bool $manages = true) {}

    public function manages(): bool
    {
        return $this->manages;
    }

    public function findUserByEmail(string $email): ?IdentityUser
    {
        foreach ($this->users as $user) {
            if (mb_strtolower((string) $user->email) === mb_strtolower($email)) {
                return $user;
            }
        }

        return null;
    }

    public function users(): array
    {
        return array_values($this->users);
    }

    /** @var list<string|null> Usernames passed explicitly to createUser() (null = derived from the address). */
    public array $requestedUsernames = [];

    public function createUser(string $email, string $name, ?string $locale = null, ?string $username = null): IdentityUser
    {
        $this->requestedUsernames[] = $username;

        if ($username !== null && $this->usernameOwner($username) !== null) {
            throw IdentityProviderException::usernameTaken($username);
        }

        $id = 'idp-'.(count($this->users) + 1);

        $this->verified[$id] = true;

        // Like Pocket ID without a username: the local part of the address, a number when taken.
        $derived = strtolower(explode('@', $email)[0]);
        $base = $derived;

        for ($i = 2; $this->usernameOwner($derived) !== null; $i++) {
            $derived = $base.$i;
        }

        return $this->users[$id] = new IdentityUser($id, $email, $name, username: $username !== null ? mb_strtolower($username) : $derived);
    }

    public function updateUser(string $userId, string $name, ?string $email = null, ?string $username = null): void
    {
        if ($this->failUpdates) {
            throw new IdentityProviderException('Update failed.');
        }

        $user = $this->users[$userId];

        if ($username !== null && ($owner = $this->usernameOwner($username)) !== null && $owner !== $userId) {
            throw IdentityProviderException::usernameTaken($username);
        }

        $this->users[$userId] = new IdentityUser($userId, $email ?? $user->email, $name, $user->disabled, $user->groups, $username !== null ? mb_strtolower($username) : $user->username);

        if ($email !== null) {
            $this->verified[$userId] = true;
        }
    }

    public function usernameOwner(string $username): ?string
    {
        foreach ($this->users as $user) {
            if ($user->username !== null && mb_strtolower($user->username) === mb_strtolower($username)) {
                return $user->id;
            }
        }

        return null;
    }

    public function syncGroups(string $userId, array $groups, array $managed): void
    {
        if ($this->failSync) {
            throw new IdentityProviderException('Sync failed.');
        }

        $kept = array_values(array_diff($this->groups[$userId] ?? [], $managed));
        $this->groups[$userId] = array_values(array_unique([...$kept, ...$groups]));
        sort($this->groups[$userId]);
    }

    public function sendLoginCode(string $userId): void
    {
        $this->loginCodes[] = $userId;
    }

    /** @var array<string, string> Profile pictures (stored JPEG or PNG bytes) by user id. */
    public array $pictures = [];

    /** @var list<string> "set <id>" / "remove <id>" in order. */
    public array $pictureCalls = [];

    public bool $failPictures = false;

    public function setProfilePicture(string $userId, string $image): void
    {
        $this->pictureCalls[] = "set {$userId}";

        if ($this->failPictures) {
            throw new IdentityProviderException('Picture failed.');
        }

        $this->pictures[$userId] = $image;
    }

    public function removeProfilePicture(string $userId): void
    {
        $this->pictureCalls[] = "remove {$userId}";

        if ($this->failPictures) {
            throw new IdentityProviderException('Picture failed.');
        }

        unset($this->pictures[$userId]);
    }
}
