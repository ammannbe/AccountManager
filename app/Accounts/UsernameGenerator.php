<?php

namespace App\Accounts;

use App\Identity\IdentityProvider;
use App\Identity\IdentityProviderException;
use App\Models\User;
use App\Rules\UsernameRules;
use Illuminate\Support\Str;

/**
 * Usernames of the form "vorname.nachname" (KONZEPT «Benutzernamen»): lower case ASCII, the first
 * token of the first name, all tokens of the last name joined with "-". A taken name never gets a
 * numeric suffix: the generator reports it and an admin sets one by hand. The username goes to the
 * identity provider (Pocket ID `username`); the apps never key on it.
 */
class UsernameGenerator
{
    public const PATTERN = '/^[a-z0-9]+([._-][a-z0-9]+)*$/';

    /** Characters a plain ASCII fallback gets wrong for German and French names. */
    private const MAP = [
        'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'ẞ' => 'ss',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'à' => 'a', 'â' => 'a', 'á' => 'a', 'å' => 'a', 'æ' => 'ae',
        'ç' => 'c', 'î' => 'i', 'ï' => 'i', 'í' => 'i', 'ì' => 'i',
        'ô' => 'o', 'ó' => 'o', 'ò' => 'o', 'ø' => 'o', 'œ' => 'oe',
        'û' => 'u', 'ù' => 'u', 'ú' => 'u', 'ñ' => 'n', 'ÿ' => 'y',
    ];

    /** Apostrophes and dots are dropped inside a part (O'Brien → obrien, St. → st). */
    private const DROPPED = ["'", '’', '‘', '`', '´', 'ʼ', '.'];

    /** @var array<string, string>|null lower-case usernames of the provider => identity id (per instance) */
    private ?array $providerUsernames = null;

    public function __construct(private readonly IdentityProvider $provider) {}

    /**
     * The username for the names, without checking availability; null when a part gives nothing.
     */
    public function generate(?string $firstName, ?string $lastName): ?string
    {
        $first = preg_split('/\s+/u', trim((string) $firstName), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $last = preg_split('/\s+/u', trim((string) $lastName), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $firstPart = $first === [] ? '' : self::part($first[0]);
        $lastPart = implode('-', array_filter(array_map(self::part(...), $last), fn (string $part): bool => $part !== ''));

        return $firstPart === '' || $lastPart === '' ? null : $firstPart.'.'.$lastPart;
    }

    /**
     * Generates and checks a username for a person (the person itself and its identity do not count as taken).
     */
    public function suggest(?string $firstName, ?string $lastName, ?User $except = null): UsernameSuggestion
    {
        if (blank($firstName) || blank($lastName)) {
            return new UsernameSuggestion(null, UsernameSuggestion::INCOMPLETE, (string) __('First and last name are needed for the username.'));
        }

        $username = $this->generate($firstName, $lastName);

        if ($username === null) {
            return new UsernameSuggestion(null, UsernameSuggestion::INVALID, (string) __('No username can be formed from these names; an admin sets one by hand.'));
        }

        if (($problem = UsernameRules::problem($username)) !== null) {
            return new UsernameSuggestion($username, UsernameSuggestion::INVALID, $problem.' '.__('An admin sets one by hand.'));
        }

        if (($taken = $this->taken($username, $except)) !== null) {
            return new UsernameSuggestion($username, UsernameSuggestion::TAKEN, $taken.' '.__('An admin sets another one by hand.'));
        }

        return new UsernameSuggestion($username, UsernameSuggestion::AVAILABLE, (string) __('The username :username is free.', ['username' => $username]));
    }

    /**
     * Why the username is taken (null = free): another person, or an identity at the provider that
     * is not the person's own (only when the provider is managed; an unreachable provider is not
     * checked here, creating the identity fails clearly then).
     */
    public function taken(string $username, ?User $except = null): ?string
    {
        $username = mb_strtolower(trim($username));

        $owner = User::query()
            ->whereRaw('LOWER(username) = ?', [$username])
            ->when($except?->exists, fn ($query) => $query->whereKeyNot($except?->getKey()))
            ->exists();

        if ($owner) {
            return (string) __('The username :username belongs to another person.', ['username' => $username]);
        }

        $identity = $this->providerUsernames()[$username] ?? null;

        if ($identity !== null && $identity !== $except?->oidc_sub) {
            return (string) __('The username :username is taken at the identity provider.', ['username' => $username]);
        }

        return null;
    }

    /**
     * First and last name from a display name with exactly two tokens ("Anna Muster"), otherwise null.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function split(?string $name): ?array
    {
        $tokens = preg_split('/\s+/u', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return count($tokens) === 2 ? [$tokens[0], $tokens[1]] : null;
    }

    /**
     * Forgets the cached provider usernames (after creating identities in a loop).
     */
    public function refresh(): void
    {
        $this->providerUsernames = null;
    }

    /**
     * One name token in lower case ASCII; hyphens inside the token stay, everything else goes.
     */
    private static function part(string $token): string
    {
        $value = mb_strtolower(trim($token));
        $value = strtr($value, self::MAP);
        $value = str_replace(self::DROPPED, '', $value);
        $value = Str::ascii($value);
        $value = (string) preg_replace('/[^a-z0-9-]+/', '', strtolower($value));
        $value = (string) preg_replace('/-+/', '-', $value);

        return trim($value, '-');
    }

    /**
     * @return array<string, string>
     */
    private function providerUsernames(): array
    {
        if ($this->providerUsernames !== null) {
            return $this->providerUsernames;
        }

        if (! $this->provider->manages()) {
            return $this->providerUsernames = [];
        }

        try {
            $usernames = [];

            foreach ($this->provider->users() as $identity) {
                if ($identity->username !== null && $identity->username !== '') {
                    $usernames[mb_strtolower($identity->username)] = $identity->id;
                }
            }

            return $this->providerUsernames = $usernames;
        } catch (IdentityProviderException $exception) {
            report($exception);

            return $this->providerUsernames = [];
        }
    }
}
