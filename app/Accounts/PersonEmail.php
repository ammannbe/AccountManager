<?php

namespace App\Accounts;

use App\Audit\Audit;
use App\Enums\AuditAction;
use App\Models\Registration;
use App\Models\User;
use App\Notifications\ConfirmRegistration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * «Add email address» for a listed person (admins only): the address waits for the confirmation by
 * mail (double opt-in, the registration link of Registrar); confirming sets it on the person, marks
 * it verified and creates the identity like a self-registration (Registrar::confirm()).
 */
class PersonEmail
{
    /**
     * Persons without an identity whose address is missing or not confirmed yet.
     */
    public function canRequest(User $user): bool
    {
        return $user->oidc_sub === null && ! ($user->hasEmail() && $user->email_verified_at !== null);
    }

    /**
     * Sends the confirmation link to the address; an open link of the person is replaced. With
     * $byPerson the person entered it (redeeming an invitation without an email), so the mail does not
     * say an admin added it.
     *
     * @throws PersonEmailConflict when another person has the address
     */
    public function request(User $user, string $email, ?string $locale = null, bool $byPerson = false): Registration
    {
        $email = mb_strtolower(trim($email));

        if (! $this->canRequest($user)) {
            throw new \DomainException(__(':name has a confirmed email address or a login already.', ['name' => $user->name]));
        }

        $this->ensureAvailable($user, $email);

        $token = Registration::newToken();
        $locale ??= app()->getLocale();

        $registration = DB::transaction(function () use ($user, $email, $token, $locale): Registration {
            $user->registrations()->whereNull('confirmed_at')->delete();

            return Registration::query()->create([
                'service_id' => null,
                'user_id' => $user->getKey(),
                'email' => $email,
                'name' => $user->name,
                'locale' => $locale,
                'token_hash' => Registration::hash($token),
                'expires_at' => now()->addDays(Registration::LIFETIME_DAYS),
            ]);
        });

        Notification::route('mail', $email)->notify(new ConfirmRegistration(null, $token, $locale, addedByAdmin: ! $byPerson));
        // No address in the log: the registration keeps it until it is pruned.
        app(Audit::class)->record(AuditAction::EmailRequested, $user, ['registration_id' => $registration->getKey(), 'had_email' => $user->hasEmail(), ...($byPerson ? ['by_person' => true] : [])]);

        return $registration;
    }

    /**
     * @throws PersonEmailConflict when another person has the address (or its identity)
     */
    public function ensureAvailable(User $user, string $email, ?string $identityId = null): void
    {
        $owner = User::query()
            ->whereKeyNot($user->getKey())
            ->where(fn ($query) => $query
                ->whereRaw('LOWER(email) = ?', [mb_strtolower($email)])
                ->when($identityId !== null, fn ($query) => $query->orWhere('oidc_sub', $identityId)))
            ->orderBy('id')
            ->first();

        if ($owner !== null) {
            throw new PersonEmailConflict($owner, $email);
        }
    }
}
