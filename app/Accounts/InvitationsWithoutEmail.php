<?php

namespace App\Accounts;

use App\Audit\Audit;
use App\Auth\Permissions;
use App\Connectors\ConnectorRegistry;
use App\Connectors\Connectors;
use App\Connectors\SetsExternalPassword;
use App\Enums\AccountStatus;
use App\Enums\AuditAction;
use App\Enums\ConnectorAction;
use App\Models\AccountInvitation;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;
use Throwable;

/**
 * Redeeming an invitation without an email address (KONZEPT «Einladungen ohne E-Mail»): all its
 * services need no address (e.g. Emby). The link is the only proof: the join page creates the person
 * right away in one step (listed only: no address unless entered, no identity, no portal login), with
 * the username of the invitation (preset or first.last), the services active through
 * Access::grantByInvitation(), and sets the password the person chose directly in the services that
 * have one (SetsExternalPassword), synchronously in the same request.
 *
 * Order: the invitation row is locked first (single use, a second submit waits and then finds it
 * redeemed), then the person and the accounts are written, the external users are provisioned and get
 * the password, and only then the invitation is completed and everything committed. Any failure rolls
 * the local records back and deletes the external users created in this attempt again (synchronously,
 * otherwise through a queued deprovision run). The password is never stored, queued, logged, mailed
 * or written to the audit log or a connector run.
 */
class InvitationsWithoutEmail
{
    public function __construct(
        private readonly Invitations $invitations,
        private readonly PersonEmail $personEmail,
        private readonly ConnectorRegistry $registry,
        private readonly Connectors $connectors,
        private readonly Audit $audit,
    ) {}

    /**
     * The services of the invitation whose connector sets a password (the join page asks for it).
     *
     * @return Collection<int, Service>
     */
    public function passwordServices(AccountInvitation $invitation): Collection
    {
        return $invitation->services->filter(fn (Service $service): bool => $this->setsPassword($service))->values();
    }

    /**
     * @throws InvitationUnavailable for an invalid/used link, a taken username or a taken address
     * @throws Throwable when a service cannot be set up (nothing is kept, the link stays usable)
     */
    public function redeem(AccountInvitation $invitation, ?string $firstName, ?string $lastName, ?string $email, #[SensitiveParameter] ?string $password, ?string $locale): InvitationRedemption
    {
        $email = filled($email) ? mb_strtolower(trim((string) $email)) : null;

        /** @var list<ServiceAccount> $created external users created in this attempt (for the cleanup) */
        $created = [];

        try {
            /** @var array{0: User, 1: list<ServiceAccount>, 2: AccountInvitation} $result */
            // Plain closures: the list of created users must reach the cleanup by reference.
            $result = Permissions::withoutActor(function () use ($invitation, $firstName, $lastName, $email, $password, &$created): array {
                return DB::transaction(function () use ($invitation, $firstName, $lastName, $email, $password, &$created): array {
                    $invitation = AccountInvitation::query()->with('services')->whereKey($invitation->getKey())->lockForUpdate()->first();

                    if ($invitation === null || ! $invitation->isOpen() || ! $this->invitations->available() || $invitation->needsEmail()) {
                        throw InvitationUnavailable::invalid();
                    }

                    $firstName = $invitation->hasPresetName() ? (string) $invitation->first_name : trim((string) $firstName);
                    $lastName = $invitation->hasPresetName() ? (string) $invitation->last_name : trim((string) $lastName);

                    // An address of another person is never merged; it stays unconfirmed on this person only.
                    if ($email !== null && User::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
                        throw InvitationUnavailable::emailTaken();
                    }

                    $suggestion = $this->invitations->usernameFor($invitation, $firstName, $lastName);

                    if (! $suggestion->available()) {
                        throw InvitationUnavailable::username();
                    }

                    $user = new User(['first_name' => $firstName, 'last_name' => $lastName, 'name' => trim($firstName.' '.$lastName), 'email' => $email]);
                    $user->email_verified_at = null;
                    $user->username = $suggestion->username;
                    $user->usernameSource = 'invitation';
                    $user->save();

                    $accounts = $this->invitations->grantServices($invitation, $user);

                    foreach ($accounts as $account) {
                        $connector = $this->passwordConnector($account->service);

                        if ($connector === null || $account->status !== AccountStatus::Active) {
                            continue;
                        }

                        // Creates the external user now (throws on failure; nothing is retried or mailed).
                        $this->connectors->provisionNow($account);
                        $account->refresh();
                        $created[] = self::copyForCleanup($account);

                        if ($password === null || ! $connector->canSetPassword($account)) {
                            throw new \RuntimeException("The service {$account->service->key} has no user to set the password of.");
                        }

                        $connector->setPassword($account, $password);
                        $this->audit->recordBySystem(AuditAction::ConnectorPasswordSet, $account, ['service' => $account->service->key, 'person_id' => $user->getKey(), 'invitation' => true]);
                    }

                    $this->invitations->markCompleted($invitation, $user);

                    return [$user, $accounts, $invitation];
                });
            });
        } catch (Throwable $exception) {
            $this->cleanUp($created);

            throw $exception;
        }

        [$user, $accounts, $invitation] = $result;

        $this->invitations->redeemed($invitation, $user, existingAccount: false, withoutEmail: true);

        // The optional address: unconfirmed on the person, the normal confirmation mail (PersonEmail).
        $emailSent = false;

        if ($email !== null) {
            try {
                Permissions::withoutActor(fn () => $this->personEmail->request($user, $email, $locale ?? $invitation->locale, byPerson: true));
                $emailSent = true;
            } catch (PersonEmailConflict|\DomainException $exception) {
                report($exception);
            }
        }

        return new InvitationRedemption($user, $accounts, $invitation, $emailSent);
    }

    /**
     * Deletes the external users this attempt created (origin created, from an unsaved copy: the
     * local records are rolled back). Failing that, a queued deprovision run retries and mails the
     * admins after the last attempt.
     *
     * @param  list<ServiceAccount>  $created
     */
    private function cleanUp(array $created): void
    {
        foreach ($created as $account) {
            try {
                $this->registry->connector($account->service->connector)->deprovision($account);
            } catch (Throwable $exception) {
                report($exception);
                $this->connectors->dispatch($account, ConnectorAction::Deprovision);
            }
        }
    }

    /**
     * An unsaved copy without local ids (they are rolled back) that deprovisions the external user.
     */
    private static function copyForCleanup(ServiceAccount $account): ServiceAccount
    {
        $copy = new ServiceAccount;
        $copy->forceFill([
            'service_id' => $account->service_id,
            'user_id' => null,
            'status' => AccountStatus::Active->value,
            'external_id' => $account->external_id,
            'external_username' => $account->external_username,
        ]);
        $copy->connector_data = $account->connector_data;
        $copy->setRelation('service', $account->service);
        $copy->setRelation('user', (new User)->forceFill(['name' => (string) $account->user->name, 'username' => $account->user->username]));

        return $copy;
    }

    private function setsPassword(Service $service): bool
    {
        return $this->passwordConnector($service) !== null;
    }

    private function passwordConnector(Service $service): ?SetsExternalPassword
    {
        if (! $this->registry->has($service->connector)) {
            return null;
        }

        $connector = $this->registry->for($service);

        return $connector instanceof SetsExternalPassword ? $connector : null;
    }
}
