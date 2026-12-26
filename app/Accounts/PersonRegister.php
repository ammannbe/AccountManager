<?php

namespace App\Accounts;

use App\Audit\Audit;
use App\Enums\AuditAction;
use App\Enums\LinkSource;
use App\Models\ServiceUser;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Person register: links the users the apps report (service_users) to persons (users).
 *
 * Precedence for the person of a reported user (ServiceUser::scopeWithMatchedUser()):
 * 1. a stored link (`user_id`, `link_source` auto or manual; manual without user_id = detached by an admin),
 * 2. otherwise computed: the user with the same `oidc_sub`, then the one with the same email address.
 * The app syncs keep the stored link, except when they bring a new `oidc_sub` of a known person: the
 * identity wins and the stored link is dropped (followIdentity()). Nothing here verifies an address,
 * creates an identity at the provider, creates service accounts or sends mail.
 */
class PersonRegister
{
    /** followIdentity(): nothing to do (no identity or no stored link). */
    public const IDENTITY_NONE = 'none';

    /** followIdentity(): the identity belongs to the linked person; the link became computed. */
    public const IDENTITY_SAME = 'same';

    /** followIdentity(): the identity belongs to another person (or the row was detached); it replaced the link. */
    public const IDENTITY_REPLACED = 'replaced';

    /** followIdentity(): no person has the identity; the stored link stays. */
    public const IDENTITY_UNKNOWN = 'unknown';

    /** How long the panel shows that the identity replaced a stored link. */
    public const REPLACED_HINT_DAYS = 30;

    /**
     * Users by normalized name, loaded once for the suggestions.
     *
     * @var array<string, list<User>>|null
     */
    private ?array $usersByName = null;

    public function __construct(private readonly UsernameGenerator $usernames) {}

    /**
     * The effective person of a reported user.
     */
    public function person(ServiceUser $serviceUser): ?User
    {
        return $serviceUser->linkedUser();
    }

    /**
     * Imports reported users as persons: assigns them to the person with the same identity or email
     * address, otherwise creates one (one person per email address, also across services). Users that
     * already have a stored link, were detached by an admin or contradict the found person are skipped.
     *
     * @param  ServiceUser|iterable<ServiceUser>  $serviceUsers
     */
    public function import(ServiceUser|iterable $serviceUsers, bool $dryRun = false): PersonImportResult
    {
        $result = new PersonImportResult($dryRun);
        $items = $serviceUsers instanceof ServiceUser ? [$serviceUsers] : $serviceUsers;

        $run = function () use ($items, $result, $dryRun): void {
            /** @var array<string, User|null> $planned new persons by email (null in a dry run) */
            $planned = [];
            /** @var array<string, true> $plannedUsernames usernames of new persons in this run (the dry run saves none) */
            $plannedUsernames = [];

            foreach ($items as $serviceUser) {
                if ($serviceUser->user_id !== null) {
                    $result->skip($serviceUser, __('Already assigned to a person.'));

                    continue;
                }

                if ($serviceUser->link_source === LinkSource::Manual) {
                    $result->skip($serviceUser, __('Detached by an admin; assign it by hand.'));

                    continue;
                }

                // Without an address (e.g. Emby) every reported user becomes a person of its own.
                $email = self::email($serviceUser);
                $existing = $this->computedMatch($serviceUser);

                if ($existing === null && $email !== null && array_key_exists($email, $planned)) {
                    $result->assign($serviceUser, $planned[$email], $email);

                    if (! $dryRun && $planned[$email] !== null) {
                        $this->store($serviceUser, $planned[$email], LinkSource::Auto);
                    }

                    continue;
                }

                if ($existing === null) {
                    if (($conflicts = $this->conflicts($serviceUser, null)) !== []) {
                        $result->skip($serviceUser, implode(' ', $conflicts));

                        continue;
                    }

                    // A reported name of exactly two tokens gives first and last name and the username;
                    // a taken or unusable one leaves the person without (reported, an admin sets it).
                    $names = UsernameGenerator::split($serviceUser->name);
                    $username = $this->proposeUsername($names, $plannedUsernames);

                    if (! $username->available()) {
                        $result->withoutUsername($serviceUser, $username->message);
                    } else {
                        $plannedUsernames[(string) $username->username] = true;
                    }

                    $person = $dryRun ? null : $this->createPerson(
                        $serviceUser->name ?? ($email === null ? $serviceUser->external_id : null),
                        $email,
                        $names[0] ?? null,
                        $names[1] ?? null,
                        $username->available() ? $username->username : null,
                        'import',
                    );

                    if ($email !== null) {
                        $planned[$email] = $person;
                    }

                    $result->create($serviceUser, $person, $email);

                    if ($person !== null) {
                        $this->store($serviceUser, $person, LinkSource::Auto);
                    }

                    continue;
                }

                if (($conflicts = $this->conflicts($serviceUser, $existing)) !== []) {
                    $result->skip($serviceUser, implode(' ', $conflicts));

                    continue;
                }

                $result->assign($serviceUser, $existing, $email);

                if (! $dryRun) {
                    $this->store($serviceUser, $existing, LinkSource::Auto);
                }
            }
        };

        $dryRun ? $run() : DB::transaction($run);

        if (! $dryRun) {
            app(Audit::class)->record(AuditAction::PersonsImported, null, $result->counts());
        }

        return $result;
    }

    /**
     * Assigns a reported user to a person by hand (manual link, wins over every computed match).
     *
     * @throws PersonLinkConflict when the reported user contradicts the person and $force is false
     */
    public function assign(ServiceUser $serviceUser, User $user, bool $force = false): void
    {
        $conflicts = $this->conflicts($serviceUser, $user);

        if ($conflicts !== [] && ! $force) {
            throw new PersonLinkConflict($conflicts);
        }

        $previous = $serviceUser->user_id;
        $this->store($serviceUser, $user, LinkSource::Manual);
        app(Audit::class)->record(AuditAction::ServiceUserAssigned, $serviceUser, [
            'service_id' => $serviceUser->service_id,
            'person_id' => $user->getKey(),
            'previous_person_id' => $previous,
            'forced' => $force && $conflicts !== [],
        ]);
    }

    /**
     * Detaches a reported user from its person; it stays without person (no computed match) until an
     * admin assigns it again.
     */
    public function unlink(ServiceUser $serviceUser): void
    {
        $previous = $serviceUser->user_id ?? $this->person($serviceUser)?->getKey();
        $serviceUser->forceFill(['user_id' => null, 'link_source' => LinkSource::Manual, 'link_replaced_at' => null])->save();
        app(Audit::class)->record(AuditAction::ServiceUserDetached, $serviceUser, ['service_id' => $serviceUser->service_id, 'previous_person_id' => $previous]);
    }

    /**
     * Reasons why the reported user clearly does not belong to the person (null = a new person with
     * the reported email address): another identity, or the identity or the email address belongs to
     * someone else.
     *
     * @return list<string>
     */
    public function conflicts(ServiceUser $serviceUser, ?User $user): array
    {
        $conflicts = [];
        $userId = $user?->getKey();

        if ($serviceUser->oidc_sub !== null && $user?->oidc_sub !== null && $user->oidc_sub !== $serviceUser->oidc_sub) {
            $conflicts[] = __('The app account is linked to another identity than this person.');
        } elseif ($serviceUser->oidc_sub !== null && $user?->oidc_sub === null) {
            $owner = User::query()->where('oidc_sub', $serviceUser->oidc_sub)->when($userId, fn ($query) => $query->whereKeyNot($userId))->first();

            if ($owner !== null) {
                $conflicts[] = __('The identity of the app account belongs to :name.', ['name' => $owner->name]);
            }
        }

        if ($user !== null && ($email = self::email($serviceUser)) !== null) {
            $owner = User::query()->whereRaw('lower(email) = ?', [$email])->whereKeyNot($user->getKey())->first();

            if ($owner !== null) {
                $conflicts[] = __('The email address :email belongs to :name.', ['email' => $serviceUser->email, 'name' => $owner->name]);
            }
        }

        return $conflicts;
    }

    /**
     * A possible person for a reported user without one (same email address or the same normalized
     * name); only a hint, never applied.
     *
     * @return array{user: User, reason: string}|null
     */
    public function suggestion(ServiceUser $serviceUser): ?array
    {
        $person = array_key_exists('matched_user_id', $serviceUser->getAttributes())
            ? $serviceUser->matched_user_id
            : $this->person($serviceUser)?->getKey();

        if ($person !== null) {
            return null;
        }

        $email = self::email($serviceUser);
        $byEmail = $email === null ? null : User::query()->whereRaw('lower(email) = ?', [$email])->orderBy('id')->first();

        if ($byEmail !== null) {
            return ['user' => $byEmail, 'reason' => __('same email address')];
        }

        $name = self::normalizeName($serviceUser->name);
        $matches = $name === '' ? [] : ($this->usersByName()[$name] ?? []);

        return $matches === [] ? null : ['user' => $matches[0], 'reason' => __('same name')];
    }

    /**
     * Users whose normalized name is the given one.
     *
     * @return list<User>
     */
    public function usersNamed(?string $name): array
    {
        $name = self::normalizeName($name);

        return $name === '' ? [] : ($this->usersByName()[$name] ?? []);
    }

    /**
     * Lower case ASCII with single spaces, for comparing names.
     */
    public static function normalizeName(?string $name): string
    {
        return Str::of(Str::ascii((string) $name))->lower()->squish()->toString();
    }

    /**
     * The generated username for split names, also checked against the usernames planned in the same
     * run (taken → no username, never a suffix).
     *
     * @param  array{0: string, 1: string}|null  $names
     * @param  array<string, true>  $planned
     */
    public function proposeUsername(?array $names, array $planned = []): UsernameSuggestion
    {
        if ($names === null) {
            return new UsernameSuggestion(null, UsernameSuggestion::INCOMPLETE, (string) __('No first and last name known; an admin adds them and the username.'));
        }

        $suggestion = $this->usernames->suggest($names[0], $names[1]);

        if ($suggestion->available() && isset($planned[(string) $suggestion->username])) {
            return new UsernameSuggestion($suggestion->username, UsernameSuggestion::TAKEN, (string) __('The username :username is used by another new person of this import; an admin sets one by hand.', ['username' => $suggestion->username]));
        }

        return $suggestion;
    }

    /**
     * Creates a person from reported data: not verified, without identity, password or mail. Without an
     * address the person is only listed (no login; only services without an email requirement). The
     * username must be checked by the caller (proposeUsername(), UsernameRules).
     */
    public function createPerson(?string $name, ?string $email, ?string $firstName = null, ?string $lastName = null, ?string $username = null, string $source = 'import'): User
    {
        $email = $email === null || trim($email) === '' ? null : mb_strtolower(trim($email));
        $name = trim((string) $name);

        $user = new User;
        $user->forceFill([
            'name' => Str::limit($name !== '' ? $name : ($email !== null ? Str::before($email, '@') : __('Unnamed person')), 255, ''),
            'first_name' => filled($firstName) ? Str::limit(trim((string) $firstName), 100, '') : null,
            'last_name' => filled($lastName) ? Str::limit(trim((string) $lastName), 100, '') : null,
            'email' => $email,
        ]);
        $user->username = $username;
        $user->usernameSource = $username !== null ? $source : null;
        $user->save();

        $this->usersByName = null;

        return $user;
    }

    /**
     * Stores the link (internal; admins go through assign(), the import and the CSV review).
     */
    public function store(ServiceUser $serviceUser, User $user, LinkSource $source): void
    {
        $serviceUser->forceFill(['user_id' => $user->getKey(), 'link_source' => $source, 'link_replaced_at' => null])->save();
    }

    /**
     * Applies the identity rule to a reported user with a stored link (auto, manual or detached): the
     * apps call it when they report a new `oidc_sub`, service-users:reconcile-links for all rows.
     * The identity is proof that the app account belongs to its person, so it beats every stored
     * link, also an admin's «detach»:
     * - same person as the link: the link is dropped, the computed match (same person) applies;
     * - another person, or the row was detached: the link is dropped as well, the computed match
     *   points to the identity's person; audit entry (system actor) and `link_replaced_at` for the hint;
     * - no person has the identity: the stored link stays (the panel shows a hint).
     * Runs as the system (app syncs, console), never as a moderator action, so it needs no ability.
     */
    public function followIdentity(ServiceUser $serviceUser, bool $dryRun = false): string
    {
        if ($serviceUser->oidc_sub === null || ! $serviceUser->hasStoredLink()) {
            return self::IDENTITY_NONE;
        }

        $owner = User::query()->where('oidc_sub', $serviceUser->oidc_sub)->first(['id']);

        if ($owner === null) {
            return self::IDENTITY_UNKNOWN;
        }

        $previous = $serviceUser->user_id;
        $outcome = $previous === $owner->getKey() ? self::IDENTITY_SAME : self::IDENTITY_REPLACED;

        if ($dryRun) {
            return $outcome;
        }

        $serviceUser->forceFill([
            'user_id' => null,
            'link_source' => null,
            'link_replaced_at' => $outcome === self::IDENTITY_REPLACED ? now() : null,
        ])->save();

        if ($outcome === self::IDENTITY_REPLACED) {
            app(Audit::class)->recordBySystem(AuditAction::ServiceUserIdentityReplaced, $serviceUser, [
                'service_id' => $serviceUser->service_id,
                'external_id' => $serviceUser->external_id,
                'previous_person_id' => $previous,
                'person_id' => $owner->getKey(),
            ]);
        }

        return $outcome;
    }

    /**
     * The computed person: same identity first, then the same email address.
     */
    private function computedMatch(ServiceUser $serviceUser): ?User
    {
        if ($serviceUser->oidc_sub !== null && ($user = User::query()->where('oidc_sub', $serviceUser->oidc_sub)->first())) {
            return $user;
        }

        $email = self::email($serviceUser);

        return $email === null ? null : User::query()->whereRaw('lower(email) = ?', [$email])->orderBy('id')->first();
    }

    /**
     * The reported address in lower case, null when the app reported none.
     */
    private static function email(ServiceUser $serviceUser): ?string
    {
        $email = mb_strtolower(trim((string) $serviceUser->email));

        return $email === '' ? null : $email;
    }

    /**
     * @return array<string, list<User>>
     */
    private function usersByName(): array
    {
        if ($this->usersByName === null) {
            $this->usersByName = [];

            foreach (User::query()->orderBy('id')->get(['id', 'name', 'email', 'oidc_sub']) as $user) {
                $key = self::normalizeName($user->name);

                if ($key !== '') {
                    $this->usersByName[$key][] = $user;
                }
            }
        }

        return $this->usersByName;
    }
}
