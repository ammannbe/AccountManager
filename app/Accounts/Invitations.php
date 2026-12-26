<?php

namespace App\Accounts;

use App\Audit\Audit;
use App\Auth\Permissions;
use App\Enums\AuditAction;
use App\Enums\InvitationStatus;
use App\Identity\IdentityProvider;
use App\Jobs\SyncUserGroups;
use App\Models\AccountInvitation;
use App\Models\Registration;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\User;
use App\Notifications\ConfirmInvitation;
use App\Notifications\InvitationAccountExists;
use App\Notifications\InvitationCreated;
use App\Notifications\InvitationRedeemed;
use App\Rules\UsernameRules;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Invitations by link (KONZEPT «Einladungen»): an admin or moderator creates one, usually without an
 * address, and sends the link (shown once) himself. The invited person enters the names (unless
 * preset) and an address, confirms it (double opt-in through the registration link and
 * Registrar::confirm()) and gets the person, the identity with the exact username and the chosen
 * services active right away. A logged in person adds the services to the own account instead.
 * Every staff action checks its ability on the server and writes an audit entry (no tokens, no
 * addresses).
 */
class Invitations
{
    /** Validity options of the panel in days (months as 30 days). */
    public const VALIDITY_DAYS = [1, 3, 7, 14, 30, 90, 180];

    public function __construct(
        private readonly IdentityProvider $provider,
        private readonly UsernameGenerator $generator,
        private readonly Access $access,
        private readonly Audit $audit,
    ) {}

    /**
     * Invitations need a provider the AccountManager manages (the identity is created on redemption);
     * they do not depend on AUTH_SIGNUP_ENABLED.
     */
    public function available(): bool
    {
        return $this->provider->manages();
    }

    /**
     * @return array<int, string> days => label
     */
    public static function validityOptions(): array
    {
        $options = [];

        foreach (array_unique([...self::VALIDITY_DAYS, self::defaultValidityDays(), self::defaultValidityDays(requiresEmail: false)]) as $days) {
            $options[$days] = match (true) {
                $days === 1 => (string) __('1 day'),
                $days >= 60 && $days % 30 === 0 => (string) __(':count months', ['count' => intdiv($days, 30)]),
                default => (string) __(':count days', ['count' => $days]),
            };
        }

        ksort($options);

        return $options;
    }

    /**
     * Invitations without an email address have a shorter default (the link is the only proof).
     */
    public static function defaultValidityDays(bool $requiresEmail = true): int
    {
        return $requiresEmail
            ? max(1, min(365, (int) config('invitations.lifetime_days', 14)))
            : max(1, min(365, (int) config('invitations.lifetime_days_no_email', 7)));
    }

    /**
     * An invitation needs the email confirmation unless it has services and none of them needs an
     * address (services.requires_email); this is also the default of the switch in the panel.
     *
     * @param  iterable<Service>  $services
     */
    public static function servicesRequireEmail(iterable $services): bool
    {
        $any = false;

        foreach ($services as $service) {
            if ($service->requires_email) {
                return true;
            }

            $any = true;
        }

        return ! $any;
    }

    public static function maxOpenPerModerator(): int
    {
        return max(0, (int) config('invitations.max_open_per_moderator', 10));
    }

    public static function maxConfirmationMails(): int
    {
        return max(1, (int) config('invitations.max_confirmation_mails', 3));
    }

    /**
     * Services the actor may offer: admins all, moderators the ones released for them.
     *
     * @return Collection<int, Service>
     */
    public function offerableServices(?User $actor): Collection
    {
        return Service::query()
            ->when(! Permissions::isAdmin($actor), fn ($query) => $query->where('moderators_may_grant', true))
            ->orderBy('position')
            ->orderBy('name')
            ->get();
    }

    /**
     * The preselection of a new invitation: the offerable services with invitation_default.
     *
     * @return list<int>
     */
    public function defaultServiceIds(?User $actor): array
    {
        return array_values($this->offerableServices($actor)->where('invitation_default', true)->modelKeys());
    }

    public function openCount(User $actor): int
    {
        return AccountInvitation::query()->open()->where('created_by', $actor->getKey())->count();
    }

    /**
     * Moderators have at most INVITATION_MAX_OPEN_PER_MODERATOR open invitations; admins no limit.
     */
    public function quotaReached(?User $actor): bool
    {
        return $actor !== null && ! $actor->is_admin && $this->openCount($actor) >= self::maxOpenPerModerator();
    }

    /**
     * Creates an invitation and returns it with the token (shown once, only the hash is stored).
     *
     * Without `requires_email` the invitation needs the confirmation exactly when a chosen service
     * needs an address (or none is chosen); switching it off for such services is refused.
     *
     * @param  array{note?: string|null, first_name?: string|null, last_name?: string|null, email?: string|null, username?: string|null, service_ids?: list<int|string>, validity_days?: int|string|null, requires_email?: bool|string|int|null}  $data
     * @return array{0: AccountInvitation, 1: string}
     *
     * @throws AuthorizationException for abilities the actor does not have (also crafted requests)
     * @throws \DomainException for invalid data, a missing provider or a full quota
     */
    public function create(array $data): array
    {
        $actor = Permissions::actor();

        if ($actor !== null) {
            Permissions::authorize(Permissions::INVITE);
        }

        if (! $this->available()) {
            throw new \DomainException(__('Invitations need an identity provider the AccountManager manages (IDENTITY_DRIVER=pocket-id).'));
        }

        if ($this->quotaReached($actor)) {
            throw new \DomainException(__('You have :count open invitations already; revoke one or wait until one is redeemed.', ['count' => self::maxOpenPerModerator()]));
        }

        $services = $this->servicesFor($actor, $data['service_ids'] ?? []);
        $requiresEmail = self::servicesRequireEmail($services);

        if (isset($data['requires_email']) && ! filter_var($data['requires_email'], FILTER_VALIDATE_BOOLEAN)) {
            // Off only when every chosen service works without an address (checked here, not only in the form).
            if ($requiresEmail) {
                throw new \DomainException(__('Without the email confirmation the invitation needs at least one service and only services that need no email address.'));
            }
        } elseif (isset($data['requires_email'])) {
            $requiresEmail = true;
        }

        $days = $this->validity($data['validity_days'] ?? null, $requiresEmail);
        $firstName = self::clean($data['first_name'] ?? null, 100);
        $lastName = self::clean($data['last_name'] ?? null, 100);
        $email = self::clean($data['email'] ?? null, 255);
        $email = $email === null ? null : mb_strtolower($email);
        $username = self::clean($data['username'] ?? null, 50);

        if (($firstName === null) !== ($lastName === null)) {
            throw new \DomainException(__('Enter both first and last name or leave both empty.'));
        }

        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \DomainException(__('The email address is not valid.'));
        }

        if ($email !== null && ! $requiresEmail) {
            throw new \DomainException(__('A preset email address needs the email confirmation.'));
        }

        if ($username !== null) {
            // Only admins preset a username (moderators: also not with a crafted request).
            if ($actor !== null) {
                Permissions::authorize(Permissions::SET_USERNAME);
            }

            $username = UsernameRules::normalize($username);

            if (($problem = UsernameRules::problem($username) ?? $this->generator->taken($username)) !== null) {
                throw new \DomainException($problem);
            }
        }

        $token = AccountInvitation::newToken();

        $invitation = DB::transaction(function () use ($actor, $token, $data, $firstName, $lastName, $email, $username, $requiresEmail, $days, $services): AccountInvitation {
            $invitation = new AccountInvitation;
            $invitation->token_hash = AccountInvitation::hash($token);
            $invitation->created_by = $actor?->getKey();
            $invitation->note = self::clean($data['note'] ?? null, 255);
            $invitation->first_name = $firstName;
            $invitation->last_name = $lastName;
            $invitation->email = $email;
            $invitation->username = $username;
            $invitation->requires_email = $requiresEmail;
            $invitation->locale = app()->getLocale();
            $invitation->expires_at = now()->addDays($days);
            $invitation->save();
            $invitation->services()->sync($services->modelKeys());

            return $invitation;
        });

        $invitation->load('services', 'creator');

        $this->audit->record(AuditAction::InvitationCreated, $invitation, [
            'services' => $services->pluck('key')->implode(',') ?: null,
            'validity_days' => $days,
            'with_name' => $firstName !== null,
            'with_email' => $email !== null,
            'with_username' => $username !== null,
            'requires_email' => $requiresEmail,
        ]);

        Notification::send($this->adminsExcept($actor), new InvitationCreated($invitation));

        return [$invitation, $token];
    }

    /**
     * A new link for the invitation; the old one stops working at once (and a pending confirmation
     * of an address with it). Returns the new token (shown once).
     */
    public function renewLink(AccountInvitation $invitation): string
    {
        $this->authorizeManage($invitation);
        $this->ensureNotFinished($invitation);

        $token = AccountInvitation::newToken();

        DB::transaction(function () use ($invitation, $token): void {
            $invitation->token_hash = AccountInvitation::hash($token);
            $invitation->save();
            $invitation->registrations()->whereNull('confirmed_at')->delete();
        });

        $this->audit->record(AuditAction::InvitationLinkRenewed, $invitation, ['status' => $invitation->status()->value]);

        return $token;
    }

    /**
     * Valid for $days from now (also an expired invitation that is not pruned yet).
     */
    public function extend(AccountInvitation $invitation, int|string|null $days): void
    {
        $this->authorizeManage($invitation);
        $this->ensureNotFinished($invitation);

        $days = $this->validity($days);

        // An expired invitation becomes open again: it counts towards the quota of its creator.
        if (! $invitation->isOpen() && $this->quotaReached(Permissions::actor())) {
            throw new \DomainException(__('You have :count open invitations already; revoke one or wait until one is redeemed.', ['count' => self::maxOpenPerModerator()]));
        }

        $from = $invitation->expires_at->toDateString();
        $invitation->expires_at = now()->addDays($days);
        $invitation->save();

        $this->audit->record(AuditAction::InvitationExtended, $invitation, ['from' => $from, 'to' => $invitation->expires_at->toDateString(), 'validity_days' => $days]);
    }

    public function revoke(AccountInvitation $invitation): void
    {
        $this->authorizeManage($invitation);

        if ($invitation->completed_at !== null) {
            throw new \DomainException(__('The invitation was redeemed already.'));
        }

        if ($invitation->revoked_at !== null) {
            return;
        }

        DB::transaction(function () use ($invitation): void {
            $invitation->revoked_at = now();
            $invitation->revoked_by = Permissions::actor()?->getKey();
            $invitation->save();
            $invitation->registrations()->whereNull('confirmed_at')->delete();
        });

        $this->audit->record(AuditAction::InvitationRevoked, $invitation);
    }

    /**
     * Mails the confirmation link again to the address the invited person entered (a new link, the
     * old one stops working); at most max_confirmation_mails per invitation.
     */
    public function resendConfirmation(AccountInvitation $invitation): void
    {
        $this->authorizeManage($invitation);

        $sent = DB::transaction(function () use ($invitation): int {
            $locked = AccountInvitation::query()->whereKey($invitation->id)->lockForUpdate()->first();

            if ($locked === null || ! $locked->isOpen()) {
                throw new \DomainException(__('Only open invitations can be sent again.'));
            }

            $pending = $locked->pendingRegistration();

            if ($pending === null) {
                throw new \DomainException(__('Nobody entered an email address for this invitation yet.'));
            }

            if (! $this->canSendConfirmation($locked)) {
                throw new \DomainException(__('The confirmation was sent :count times already. Make a new link instead.', ['count' => self::maxConfirmationMails()]));
            }

            $this->mailConfirmation($locked, $pending->email, (string) $pending->first_name, (string) $pending->last_name, $pending->locale);

            return $locked->confirmation_sent_count;
        });

        $invitation->confirmation_sent_count = $sent;
        $invitation->syncOriginalAttribute('confirmation_sent_count');

        $this->audit->record(AuditAction::InvitationConfirmationResent, $invitation, ['sent' => $sent]);
    }

    public function canSendConfirmation(AccountInvitation $invitation): bool
    {
        return $invitation->confirmation_sent_count < self::maxConfirmationMails();
    }

    /**
     * The username the invitation gives a new person: the admin's preset, otherwise first.last.
     */
    public function usernameFor(AccountInvitation $invitation, ?string $firstName, ?string $lastName): UsernameSuggestion
    {
        if ($invitation->username === null) {
            return $this->generator->suggest($firstName, $lastName);
        }

        $problem = UsernameRules::problem($invitation->username) ?? $this->generator->taken($invitation->username);

        return $problem === null
            ? new UsernameSuggestion($invitation->username, UsernameSuggestion::AVAILABLE, (string) __('The username :username is free.', ['username' => $invitation->username]))
            : new UsernameSuggestion($invitation->username, UsernameSuggestion::TAKEN, $problem);
    }

    /**
     * The invited person entered the names and an address (public join page): mails the confirmation
     * link. An address that belongs to a person already gets «you already have an account» with the
     * invitation link instead (never merged); both count towards the mail limit and the page answers
     * the same.
     *
     * @throws InvitationUnavailable
     */
    public function start(AccountInvitation $invitation, string $token, ?string $firstName, ?string $lastName, ?string $email, ?string $locale): void
    {
        DB::transaction(function () use ($invitation, $token, $firstName, $lastName, $email, $locale): void {
            $invitation = AccountInvitation::query()->whereKey($invitation->id)->lockForUpdate()->first();

            if ($invitation === null || ! $invitation->isOpen() || ! $this->available()) {
                throw InvitationUnavailable::invalid();
            }

            if (! $this->canSendConfirmation($invitation)) {
                throw InvitationUnavailable::mailLimit();
            }

            // Preset values win over what the form sent.
            $email = $invitation->email ?? mb_strtolower(trim((string) $email));
            $firstName = $invitation->hasPresetName() ? (string) $invitation->first_name : trim((string) $firstName);
            $lastName = $invitation->hasPresetName() ? (string) $invitation->last_name : trim((string) $lastName);

            if (User::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
                $invitation->increment('confirmation_sent_count');
                Notification::route('mail', $email)->notify(new InvitationAccountExists($invitation->url($token), $locale ?? $invitation->locale));

                return;
            }

            if (! $this->usernameFor($invitation, $firstName, $lastName)->available()) {
                throw InvitationUnavailable::username();
            }

            $this->mailConfirmation($invitation, $email, $firstName, $lastName, $locale ?? $invitation->locale);
        });
    }

    /**
     * A logged in person adds the services of the invitation to the own account (consent button);
     * the username and the names stay as they are.
     *
     * @return list<ServiceAccount>
     *
     * @throws InvitationUnavailable
     */
    public function acceptForUser(AccountInvitation $invitation, User $user): array
    {
        [$invitation, $accounts] = DB::transaction(function () use ($invitation, $user): array {
            $invitation = AccountInvitation::query()->whereKey($invitation->id)->lockForUpdate()->first();

            if ($invitation === null || ! $invitation->isOpen()) {
                throw InvitationUnavailable::invalid();
            }

            if (! self::matchesPresetEmail($invitation, $user)) {
                throw InvitationUnavailable::emailMismatch();
            }

            $accounts = $this->grantServices($invitation, $user);
            $this->markCompleted($invitation, $user);

            return [$invitation, $accounts];
        });

        $this->syncGroups($user, $accounts);
        $this->redeemed($invitation, $user, existingAccount: true);

        return $accounts;
    }

    /**
     * A preset address binds the invitation: only the person with it may redeem it.
     */
    public static function matchesPresetEmail(AccountInvitation $invitation, User $user): bool
    {
        return $invitation->email === null || ($user->hasEmail() && mb_strtolower((string) $user->email) === $invitation->email);
    }

    /**
     * Active accounts for the services of the invitation (inside the redeeming transaction).
     * Services the person cannot use (an address is required) are skipped.
     *
     * @return list<ServiceAccount>
     */
    public function grantServices(AccountInvitation $invitation, User $user): array
    {
        $accounts = [];

        foreach ($invitation->services()->orderBy('position')->get() as $service) {
            try {
                $accounts[] = $this->access->grantByInvitation($user, $service);
            } catch (AccessRefused $exception) {
                report($exception);
            }
        }

        return $accounts;
    }

    public function markCompleted(AccountInvitation $invitation, User $user): void
    {
        $invitation->completed_at = now();
        $invitation->completed_user_id = $user->getKey();
        $invitation->save();
        $invitation->registrations()->whereNull('confirmed_at')->delete();
    }

    /**
     * After the redeeming transaction: audit entry and the mail to the admins (not the creator).
     */
    public function redeemed(AccountInvitation $invitation, User $user, bool $existingAccount, bool $withoutEmail = false): void
    {
        $invitation->load('services', 'creator');

        $this->audit->recordBySystem(AuditAction::InvitationRedeemed, $invitation, [
            'person_id' => $user->getKey(),
            'existing_account' => $existingAccount,
            'services' => $invitation->services->pluck('key')->implode(',') ?: null,
            'names_differ' => $existingAccount && $invitation->presetName() !== null && mb_strtolower($invitation->presetName()) !== mb_strtolower((string) $user->name),
            ...($withoutEmail ? ['without_email' => true, 'email_entered' => $user->hasEmail()] : []),
        ]);

        Notification::send($this->adminsExcept($invitation->creator), new InvitationRedeemed($invitation, $user, $existingAccount, $withoutEmail));
    }

    /**
     * @param  list<ServiceAccount>  $accounts
     */
    public function syncGroups(User $user, array $accounts): void
    {
        // Set the groups right away (the queued sync follows anyway), so the first login works.
        if ($accounts !== [] && $user->oidc_sub !== null) {
            SyncUserGroups::dispatchSync($user);
        }
    }

    private function mailConfirmation(AccountInvitation $invitation, string $email, string $firstName, string $lastName, ?string $locale): void
    {
        $token = Registration::newToken();
        $expiresAt = Carbon::instance(min($invitation->expires_at, now()->addDays(Registration::LIFETIME_DAYS)));

        $invitation->registrations()->whereNull('confirmed_at')->delete();

        Registration::query()->create([
            'account_invitation_id' => $invitation->getKey(),
            'email' => $email,
            'name' => trim($firstName.' '.$lastName),
            'first_name' => $firstName,
            'last_name' => $lastName,
            'locale' => $locale,
            'token_hash' => Registration::hash($token),
            'expires_at' => $expiresAt,
        ]);

        $invitation->increment('confirmation_sent_count');

        Notification::route('mail', $email)->notify(new ConfirmInvitation($token, $expiresAt, $locale));
    }

    /**
     * @param  list<int|string>  $ids
     * @return Collection<int, Service>
     */
    private function servicesFor(?User $actor, array $ids): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $services = Service::query()->whereKey($ids)->get();

        if ($services->count() !== count($ids)) {
            throw new \DomainException(__('Unknown service.'));
        }

        foreach ($services as $service) {
            if ($actor !== null && ! Permissions::canOfferService($actor, $service)) {
                throw new AuthorizationException(__('Moderators may only offer services released for them.'));
            }
        }

        return $services;
    }

    private function validity(int|string|null $days, bool $requiresEmail = true): int
    {
        $days = $days === null || $days === '' ? self::defaultValidityDays($requiresEmail) : (int) $days;

        if (! array_key_exists($days, self::validityOptions())) {
            throw new \DomainException(__('Choose a validity from the list.'));
        }

        return $days;
    }

    private function authorizeManage(AccountInvitation $invitation): void
    {
        if (Permissions::actor() !== null) {
            Permissions::authorize(Permissions::MANAGE_INVITATION, $invitation);
        }
    }

    private function ensureNotFinished(AccountInvitation $invitation): void
    {
        if (in_array($invitation->status(), [InvitationStatus::Completed, InvitationStatus::Revoked], true)) {
            throw new \DomainException(__('The invitation was redeemed or revoked already.'));
        }
    }

    /**
     * @return Collection<int, User>
     */
    private function adminsExcept(?User $user): Collection
    {
        return User::query()->where('is_admin', true)->when($user !== null, fn ($query) => $query->whereKeyNot($user?->getKey()))->get();
    }

    private static function clean(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = (string) preg_replace('/\s+/u', ' ', trim($value));

        if ($value === '') {
            return null;
        }

        if (mb_strlen($value) > $max) {
            throw new \DomainException(__('A value is too long (at most :max characters).', ['max' => $max]));
        }

        return $value;
    }
}
