<?php

namespace App\Accounts;

use App\Auth\Permissions;
use App\Identity\IdentityProvider;
use App\Identity\IdentityProviderException;
use App\Jobs\SyncUserGroups;
use App\Models\AccountInvitation;
use App\Models\Registration;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\User;
use App\Notifications\ConfirmRegistration;
use App\Notifications\ManualSetupNeeded;
use App\Rules\UsernameRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Self-registration for an account, optionally with a service: double opt-in by e-mail, then the
 * user is created in the identity provider (Pocket ID), gets the service's group and a login code.
 */
class Registrar
{
    public function __construct(
        private readonly IdentityProvider $provider,
        private readonly Access $access,
        private readonly PersonEmail $personEmail,
        private readonly Invitations $invitations,
    ) {}

    /**
     * Starts a registration. Known and unknown addresses are treated the same (no account enumeration).
     */
    public function start(?Service $service, string $name, string $email, ?string $locale): void
    {
        $email = mb_strtolower(trim($email));

        // Do not mail the same address over and over.
        $recent = Registration::query()
            ->where('service_id', $service?->id)
            ->where('email', $email)
            ->whereNull('confirmed_at')
            ->where('created_at', '>', now()->subMinutes(5))
            ->exists();

        if ($recent) {
            return;
        }

        $token = Registration::newToken();

        Registration::query()->create([
            'service_id' => $service?->id,
            'email' => $email,
            'name' => trim($name),
            'locale' => $locale,
            'token_hash' => Registration::hash($token),
            'expires_at' => now()->addDays(Registration::LIFETIME_DAYS),
        ]);

        Notification::route('mail', $email)->notify(new ConfirmRegistration($service, $token, $locale));
    }

    /**
     * Confirms the e-mail address: user, identity and (with a service) the service account are created.
     * For an address an admin added to a person (PersonEmail) the address is set on that person.
     *
     * @throws PersonEmailConflict when another person got the address (or its identity) meanwhile
     * @throws InvitationUnavailable when the invitation of the registration cannot be redeemed (any more)
     * @throws IdentityProviderException when the provider fails (everything is rolled back)
     */
    public function confirm(Registration $registration): RegistrationResult
    {
        if ($registration->account_invitation_id !== null) {
            return $this->confirmInvitation($registration);
        }

        [$user, $account, $identityCreated] = DB::transaction(function () use ($registration): array {
            $person = $registration->user_id !== null ? User::query()->lockForUpdate()->find($registration->user_id) : null;

            if ($person !== null) {
                // An admin added the address to this person (PersonEmail): it is the person's now.
                $this->personEmail->ensureAvailable($person, $registration->email);
                $person->email = $registration->email;
                $person->email_verified_at = now();
            }

            $user = $person
                ?? User::query()->whereRaw('LOWER(email) = ?', [$registration->email])->first()
                ?? new User(['email' => $registration->email, 'name' => $registration->name]);

            $user->email_verified_at ??= now();

            $identityCreated = false;

            if ($user->oidc_sub === null && $this->provider->manages()) {
                $identity = $this->provider->findUserByEmail($registration->email);

                if ($identity && $person !== null) {
                    // The identity must not belong to another person already.
                    $this->personEmail->ensureAvailable($person, $registration->email, $identity->id);
                }

                if (! $identity) {
                    // A person with a username gets exactly that one at the provider (taken → the
                    // provider fails and everything rolls back); others keep the derived one.
                    $identity = $this->provider->createUser($registration->email, $person->name ?? $registration->name, $registration->locale, $user->username);
                    $identityCreated = true;
                } else {
                    // The address is verified now; the apps only link accounts by verified addresses.
                    $this->provider->updateUser($identity->id, $identity->name, $registration->email);
                }

                $user->oidc_sub = $identity->id;
            }

            $user->save();

            $account = $registration->service ? $this->access->claim($user, $registration->service) : null;

            $registration->update(['confirmed_at' => now()]);

            return [$user, $account, $identityCreated];
        });

        /** @var User $user */
        /** @var ServiceAccount|null $account */
        // Set the groups right away (the queued sync follows anyway), so the first login works.
        if ($account) {
            SyncUserGroups::dispatchSync($user);
        }

        if ($identityCreated && $user->oidc_sub) {
            $this->provider->sendLoginCode($user->oidc_sub);
        }

        // Registrations without a service only exist when the provider is managed (see RegistrationController).
        if ($account && ! $this->provider->manages()) {
            Notification::send(User::query()->where('is_admin', true)->get(), new ManualSetupNeeded($account));
        }

        return new RegistrationResult($user, $account, $identityCreated, $this->provider->manages());
    }

    /**
     * The address an invited person entered is confirmed: a new person with the names of the
     * invitation (or the entered ones), its identity with exactly the username (admin preset or
     * first.last), the services of the invitation active right away, then the login code. Never
     * merges with an existing person; runs without an actor (a public link, also when somebody is
     * logged in in this browser).
     *
     * @throws InvitationUnavailable
     * @throws IdentityProviderException when the provider fails (everything is rolled back)
     */
    private function confirmInvitation(Registration $registration): RegistrationResult
    {
        /** @var array{0: User, 1: list<ServiceAccount>, 2: bool, 3: AccountInvitation} $result */
        $result = Permissions::withoutActor(fn (): array => DB::transaction(function () use ($registration): array {
            $invitation = AccountInvitation::query()->lockForUpdate()->find($registration->account_invitation_id);

            if ($invitation === null || ! $invitation->isOpen() || ! $this->provider->manages()) {
                throw InvitationUnavailable::invalid();
            }

            $email = $registration->email;

            // Somebody has the address already (also since the mail went out): never merged.
            if (User::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
                throw InvitationUnavailable::accountExists();
            }

            $firstName = $invitation->hasPresetName() ? $invitation->first_name : $registration->first_name;
            $lastName = $invitation->hasPresetName() ? $invitation->last_name : $registration->last_name;

            $user = new User(['email' => $email, 'first_name' => $firstName, 'last_name' => $lastName, 'name' => trim($firstName.' '.$lastName)]);
            $user->email_verified_at = now();

            $identity = $this->provider->findUserByEmail($email);
            $identityCreated = false;

            if ($identity !== null) {
                // An identity without a person (e.g. created by hand at the provider): linked, it keeps its username.
                if (User::query()->where('oidc_sub', $identity->id)->exists()) {
                    throw InvitationUnavailable::accountExists();
                }

                $this->provider->updateUser($identity->id, $identity->name !== '' ? $identity->name : (string) $user->name, $email);
                $username = $identity->username !== null && UsernameRules::problem(mb_strtolower($identity->username)) === null
                    && User::query()->whereRaw('LOWER(username) = ?', [mb_strtolower($identity->username)])->doesntExist()
                    ? $identity->username : null;
            } else {
                $suggestion = $this->invitations->usernameFor($invitation, $firstName, $lastName);

                if (! $suggestion->available()) {
                    throw InvitationUnavailable::username();
                }

                $username = $suggestion->username;
                // Exactly this username (taken meanwhile → the provider fails and everything rolls back).
                $identity = $this->provider->createUser($email, (string) $user->name, $registration->locale ?? $invitation->locale, $username);
                $identityCreated = true;
            }

            $user->username = $username;
            $user->usernameSource = 'invitation';
            $user->oidc_sub = $identity->id;
            $user->save();

            $accounts = $this->invitations->grantServices($invitation, $user);
            $registration->update(['confirmed_at' => now()]);
            $this->invitations->markCompleted($invitation, $user);

            return [$user, $accounts, $identityCreated, $invitation];
        }));

        [$user, $accounts, $identityCreated, $invitation] = $result;

        $this->invitations->syncGroups($user, $accounts);

        if ($identityCreated && $user->oidc_sub) {
            $this->provider->sendLoginCode($user->oidc_sub);
        }

        $this->invitations->redeemed($invitation, $user, existingAccount: false);

        return new RegistrationResult($user, $accounts[0] ?? null, $identityCreated, true, $invitation, $accounts);
    }

    public function findPending(string $token): ?Registration
    {
        return Registration::query()->pending()->where('token_hash', Registration::hash($token))->first();
    }
}
