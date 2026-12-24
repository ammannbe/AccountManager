<?php

namespace App\Connectors;

use App\Connectors\Wizarr\WizarrClient;
use App\Enums\AccountStatus;
use App\Enums\ConnectorAction;
use App\Enums\ConnectorRunStatus;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\User;
use App\Notifications\ConnectorFailed;
use App\Notifications\ExternalInvitation;
use App\Notifications\ManualSetupNeeded;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Media servers (Emby, Jellyfin, Plex …) through Wizarr: provisioning creates a single-use
 * invitation and mails the link (the portal shows it until it is used); connectors:check finds the
 * redeemed invitation and keeps the Wizarr user id; suspending disables the user (or revokes the
 * open invitation), resuming enables them again if the connector disabled them (or invites again
 * if Wizarr deleted them); an active or linked user is never enabled (nothing to undo);
 * deprovisioning deletes the user and revokes an open invitation.
 *
 * Config (services.connector_config): base_url, api_key, server_id, optional public_url (base of
 * the invitation links if base_url is internal), library_ids, expires_in_days (1|7|30), duration
 * (days of access, empty = unlimited), allow_downloads, allow_live_tv.
 * Connector data of an account: state (invited|active|suspended|expired|revoked|removed),
 * invitation_id, invitation_code, invitation_url, invitation_expires_at, unmatched, matched_id (the
 * external_id the connector found in Wizarr itself), wizarr_username, link_failed_for.
 *
 * An external_id entered by an admin (link an existing Wizarr user instead of inviting) is resolved
 * first: a Wizarr user id, a username or the user's address. Only users the connector matched
 * itself are invited again when Wizarr no longer knows them; an unknown entered value fails for good.
 *
 * Users the connector did not create (linked, connector_data.origin 'linked') are never deleted, and
 * only disabled with the service setting suspend_linked_users: Wizarr deletes a user whose disable
 * fails (up to v2026.12.2) or whose server type cannot disable. Without it the admins are mailed to
 * disable the user by hand (connector_data.manual_suspend) and to enable it again on resume.
 */
class WizarrConnector implements ChecksExternalState, ServiceConnector
{
    public const INVITED = 'invited';

    public const ACTIVE = 'active';

    public const SUSPENDED = 'suspended';

    public const EXPIRED = 'expired';

    public const REVOKED = 'revoked';

    public const REMOVED = 'removed';

    public function __construct(private readonly Connectors $connectors) {}

    public function provision(ServiceAccount $account): ConnectorResult
    {
        if ($account->external_id !== null) {
            return $this->resume($account);
        }

        // Retrying an open invitation just mails it again.
        if ($this->hasOpenInvitation($account)) {
            $account->user->notify(new ExternalInvitation($account));

            return ConnectorResult::done("Invitation {$account->connector_data['invitation_code']} is still open, mailed it again.");
        }

        $invitation = $this->client($account->service)->createInvitation($this->invitationOptions($account->service));

        $account->mergeConnectorData([
            'state' => self::INVITED,
            'invitation_id' => $invitation['id'],
            'invitation_code' => $invitation['code'],
            'invitation_url' => $this->invitationUrl($account->service, $invitation),
            // Wizarr sends UTC without an offset.
            'invitation_expires_at' => isset($invitation['expires']) ? Carbon::parse((string) $invitation['expires'], 'UTC')->toIso8601String() : null,
            'invited_at' => now()->toIso8601String(),
            'unmatched' => null,
        ])->save();

        $account->user->notify(new ExternalInvitation($account));

        return ConnectorResult::done("Created invitation {$invitation['code']} and mailed it.");
    }

    public function suspend(ServiceAccount $account): ConnectorResult
    {
        $client = $this->client($account->service);

        if ($account->external_id !== null) {
            $linked = $this->linkEnteredUser($account);

            if (! $this->createdByConnector($account) && ! (bool) $account->service->connectorSetting('suspend_linked_users', false)) {
                $account->mergeConnectorData(['manual_suspend' => true])->save();

                return $this->askAdmins($account, ConnectorAction::Suspend, $linked."Linked user {$this->userLabel($account)} is not touched in Wizarr; disable manually in Emby/Wizarr.");
            }

            $message = $client->disableUser($account->external_id);

            if ($message === null) {
                $this->forgetUser($account);

                return ConnectorResult::done('The user does not exist in Wizarr anymore.');
            }

            // A failed disable (or a server type that cannot disable): Wizarr deleted the user instead.
            if (Str::contains(Str::lower($message), 'deleted')) {
                $label = $this->userLabel($account);
                $this->forgetUser($account);

                return ConnectorResult::done("Wizarr deleted the user {$label} instead of disabling it: {$message}. The account in the media server is gone; resuming sends a new invitation.");
            }

            $account->mergeConnectorData(['state' => self::SUSPENDED, 'manual_suspend' => null])->save();

            return ConnectorResult::done($linked."Wizarr: {$message}");
        }

        if ($this->hasPendingInvitation($account)) {
            $client->deleteInvitation($account->connector_data['invitation_id']);
            $this->forgetInvitation($account, self::REVOKED);

            return ConnectorResult::done('Revoked the open invitation.');
        }

        return ConnectorResult::skipped('There is no Wizarr user or open invitation.');
    }

    public function resume(ServiceAccount $account): ConnectorResult
    {
        if ($account->external_id === null) {
            return $this->provision($account);
        }

        $linked = $this->linkEnteredUser($account);

        // Only a user the connector disabled itself is enabled again: a linked user nobody disabled
        // needs nothing, and Wizarr's enable can fail on the media server for such users anyway.
        if (! $this->disabledByConnector($account)) {
            if ($account->connector_data['manual_suspend'] ?? false) {
                $account->mergeConnectorData(['manual_suspend' => null, 'state' => self::ACTIVE])->save();

                return $this->askAdmins($account, ConnectorAction::Resume, $linked."Linked user {$this->userLabel($account)} was not disabled by the connector; enable it manually in Emby/Wizarr if it was disabled there.");
            }

            return ConnectorResult::done($linked.$this->activeNote($account));
        }

        $message = $this->client($account->service)->enableUser($account->external_id);

        if ($message === null) {
            // Only a user the connector found itself is gone for sure; anything else needs an admin.
            if ($linked !== '' || ! $this->matched($account)) {
                throw ConnectorException::permanent($this->notFoundMessage($account->external_id));
            }

            $this->forgetUser($account);

            return $this->provision($account);
        }

        if (Str::contains(Str::lower($message), ['failed', 'not supported'])) {
            throw ConnectorException::permanent("Wizarr could not enable the user: {$message}");
        }

        $account->mergeConnectorData(['state' => self::ACTIVE])->save();

        return ConnectorResult::done($linked."Wizarr: {$message}");
    }

    public function deprovision(ServiceAccount $account): ConnectorResult
    {
        $client = $this->client($account->service);
        $done = [];

        if ($account->external_id !== null && $this->createdByConnector($account)) {
            $id = $account->external_id;
            $done[] = $client->deleteUser($id) ? "deleted user {$id}" : "user {$id} was already gone";
        } elseif ($account->external_id !== null) {
            // Linked (or entered and never resolved): only the link goes with the account.
            $done[] = "unlinked Wizarr user {$this->userLabel($account)}, not deleted (not created by the connector), manage in Wizarr";
        }

        if ($this->hasPendingInvitation($account)) {
            $id = $account->connector_data['invitation_id'];
            $done[] = $client->deleteInvitation($id) ? "revoked invitation {$id}" : "invitation {$id} was already gone";
        }

        return $done === [] ? ConnectorResult::skipped('There is no Wizarr user or open invitation.') : ConnectorResult::done(ucfirst(implode(', ', $done)).'.');
    }

    public function status(ServiceAccount $account): ?ConnectorStatus
    {
        $data = $account->connector_data ?? [];

        return match ($data['state'] ?? null) {
            self::INVITED => $this->invitationExpired($account)
                ? new ConnectorStatus(__('Invitation expired'), 'danger', __('Ask an admin for a new invitation.'))
                : new ConnectorStatus(
                    __('Invitation open'),
                    'warning',
                    isset($data['invitation_expires_at'])
                        ? __('Create your account with the invitation until :date.', ['date' => Carbon::parse($data['invitation_expires_at'])->isoFormat('LL')])
                        : __('Create your account with the invitation.'),
                    $data['invitation_url'] ?? null,
                    __('Accept invitation'),
                ),
            self::EXPIRED, self::REVOKED => $account->status === AccountStatus::Active
                ? new ConnectorStatus(__('Invitation expired'), 'danger', __('Ask an admin for a new invitation.'))
                : null,
            self::ACTIVE => match (true) {
                (bool) ($data['manual_suspend'] ?? false) => new ConnectorStatus(__('Account created'), 'warning', adminLabel: __('Not disabled in Wizarr: disable :name by hand', ['name' => $this->wizarrName($account)])),
                $this->isLinked($account) => new ConnectorStatus(__('Account created'), 'success', adminLabel: __('Linked with Wizarr user :name (ID :id)', ['name' => $this->wizarrName($account), 'id' => $account->external_id])),
                default => new ConnectorStatus(__('Account created'), 'success'),
            },
            self::SUSPENDED => new ConnectorStatus(__('Account disabled'), 'danger'),
            self::REMOVED => new ConnectorStatus(__('Account deleted in the service'), 'gray'),
            default => null,
        };
    }

    /**
     * Finds redeemed and expired invitations (one call for all open invitations of the service).
     */
    public function check(Service $service): void
    {
        $pending = $service->accounts()->with(['service', 'user'])->get()
            ->filter(fn (ServiceAccount $account): bool => $this->hasPendingInvitation($account));

        // An admin entered the Wizarr user while the invitation is open: link it (and revoke the
        // invitation) in a regular run; an unknown value is reported once, not every 15 minutes.
        $pending->filter(fn (ServiceAccount $account): bool => $account->external_id !== null
            && ! $this->matched($account)
            && ($account->connector_data['link_failed_for'] ?? null) !== $account->external_id)
            ->each(fn (ServiceAccount $account) => $this->connectors->resync($account));

        $accounts = $pending->filter(fn (ServiceAccount $account): bool => $account->external_id === null);

        if ($accounts->isEmpty()) {
            return;
        }

        $client = $this->client($service);
        $invitations = collect($client->invitations())->keyBy(fn (array $invitation): string => (string) $invitation['id']);
        $users = null;

        foreach ($accounts as $account) {
            $invitation = $invitations->get((string) $account->connector_data['invitation_id']);

            if ($invitation === null) {
                $this->forgetInvitation($account, self::EXPIRED);
                $this->connectors->log($account, ConnectorAction::Check, ConnectorResult::done('The invitation does not exist in Wizarr anymore.'));

                continue;
            }

            if (($invitation['status'] ?? null) === 'expired' || ($invitation['status'] !== 'used' && $this->invitationExpired($account))) {
                $this->forgetInvitation($account, self::EXPIRED);
                $this->connectors->log($account, ConnectorAction::Check, ConnectorResult::done('The invitation expired unused.'));

                continue;
            }

            if (($invitation['status'] ?? null) !== 'used') {
                continue;
            }

            $users ??= collect($client->users());
            $user = $this->redeemedBy($invitation, $account, $users);

            if ($user === null) {
                $this->reportUnmatched($account, $invitation);

                continue;
            }

            $this->redeemed($account, $user);
        }
    }

    /**
     * The invitation was used: keep the Wizarr user; disable them right away if the access was
     * suspended in the meantime.
     *
     * @param  array<string, mixed>  $user
     */
    private function redeemed(ServiceAccount $account, array $user): void
    {
        $account->external_id = (string) $user['id'];
        $account->external_username = $account->external_username ?: ($user['username'] ?? null);
        $this->forgetInvitation($account, self::ACTIVE, save: false);
        $account->mergeConnectorData([
            'redeemed_at' => now()->toIso8601String(),
            'matched_id' => $account->external_id,
            'wizarr_username' => $user['username'] ?? null,
            'origin' => 'invitation',
        ])->save();

        $this->connectors->log($account, ConnectorAction::Check, ConnectorResult::done("Invitation redeemed by Wizarr user {$user['id']} (".($user['username'] ?? '?').').'));

        if ($account->status === AccountStatus::Suspended) {
            $this->connectors->dispatch($account, ConnectorAction::Suspend);
        }
    }

    /**
     * Wizarr only gives the user of an invitation as a string: the default representation of its
     * user row ("<User 12>") or a username; otherwise the address of the account is tried.
     *
     * @param  array<string, mixed>  $invitation
     * @param  Collection<int, array<string, mixed>>  $users
     * @return array<string, mixed>|null
     */
    private function redeemedBy(array $invitation, ServiceAccount $account, Collection $users): ?array
    {
        $usedBy = trim((string) ($invitation['used_by'] ?? ''));

        if (preg_match('/^<User (\d+)>$/', $usedBy, $matches) === 1) {
            $user = $users->first(fn (array $user): bool => (string) ($user['id'] ?? '') === $matches[1]);

            if ($user) {
                return $user;
            }
        }

        if ($usedBy !== '' && ! str_starts_with($usedBy, '<')) {
            $user = $users->first(fn (array $user): bool => ($user['username'] ?? null) === $usedBy);

            if ($user) {
                return $user;
            }
        }

        $email = mb_strtolower((string) $account->user->email);

        return $users->first(fn (array $user): bool => $email !== '' && mb_strtolower((string) ($user['email'] ?? '')) === $email);
    }

    /**
     * Used, but no user found: the admins set the Wizarr user id by hand (told once).
     *
     * @param  array<string, mixed>  $invitation
     */
    private function reportUnmatched(ServiceAccount $account, array $invitation): void
    {
        if ($account->connector_data['unmatched'] ?? false) {
            return;
        }

        $account->mergeConnectorData(['unmatched' => true])->save();

        $run = $this->connectors->log($account, ConnectorAction::Check, new ConnectorResult(
            ConnectorRunStatus::Failed,
            'The invitation was used (by '.((string) ($invitation['used_by'] ?? '') ?: '?').'), but the Wizarr user was not found: enter the Wizarr user id on the account by hand.',
        ));

        Notification::send(User::query()->where('is_admin', true)->get(), new ConnectorFailed($run));
    }

    /**
     * Resolves an external_id the connector has not matched itself (entered by an admin) to the
     * Wizarr user, keeps its numeric id and username and revokes an open invitation. Returns a note
     * for the log ('' if nothing was to do); an unknown value fails for good and keeps the fields.
     */
    private function linkEnteredUser(ServiceAccount $account): string
    {
        if ($account->external_id === null || $this->matched($account)) {
            return '';
        }

        $entered = $account->external_id;
        $user = $this->findEnteredUser($account);

        if ($user === null) {
            if ($account->exists) {
                $account->mergeConnectorData(['link_failed_for' => $entered])->save();
            }

            throw ConnectorException::permanent($this->notFoundMessage($entered));
        }

        $account->external_id = (string) $user['id'];
        $account->external_username = $account->external_username ?: ($user['username'] ?? null);
        $note = "Resolved the entered Wizarr user \"{$entered}\" to id {$user['id']} (".($user['username'] ?? '?').'). ';

        if ($this->hasPendingInvitation($account)) {
            $id = $account->connector_data['invitation_id'];
            $this->client($account->service)->deleteInvitation($id);
            $note .= "Revoked invitation {$id}. ";
        }

        $this->forgetInvitation($account, self::ACTIVE, save: false);
        $account->mergeConnectorData([
            'matched_id' => $account->external_id,
            'matched_at' => now()->toIso8601String(),
            'wizarr_username' => $user['username'] ?? null,
            'origin' => 'linked',
            'link_failed_for' => null,
        ])->save();

        return $note;
    }

    /**
     * The Wizarr user came from an own invitation (redeemed, connector_data.origin 'invitation'):
     * only such users are disabled without suspend_linked_users and deleted on deprovision.
     * Accounts from before origin: redeemed and never linked by hand.
     */
    private function createdByConnector(ServiceAccount $account): bool
    {
        $data = $account->connector_data ?? [];

        if (! $this->matched($account)) {
            return false;
        }

        if (array_key_exists('origin', $data) && $data['origin'] !== null) {
            return $data['origin'] === 'invitation';
        }

        return isset($data['redeemed_at']) && ! isset($data['matched_at']);
    }

    /**
     * Mails the admins the manual step (same mail as the manual connector).
     */
    private function askAdmins(ServiceAccount $account, ConnectorAction $action, string $message): ConnectorResult
    {
        $admins = User::query()->where('is_admin', true)->get();

        Notification::send($admins, new ManualSetupNeeded($account, $action));

        return ConnectorResult::manual("{$message} Mailed {$admins->count()} admin(s).");
    }

    /**
     * The connector disabled the Wizarr user itself (suspend), so resuming has to enable it.
     */
    private function disabledByConnector(ServiceAccount $account): bool
    {
        return ($account->connector_data['state'] ?? null) === self::SUSPENDED;
    }

    /**
     * Log note for an active Wizarr user that is not enabled again (nobody disabled it).
     */
    private function activeNote(ServiceAccount $account): string
    {
        if (($account->connector_data['state'] ?? null) !== self::ACTIVE) {
            $account->mergeConnectorData(['state' => self::ACTIVE])->save();
        }

        return "Linked existing Wizarr user {$this->userLabel($account)}; not enabled, the connector did not disable it.";
    }

    /**
     * "juna (id 10)" for the log.
     */
    private function userLabel(ServiceAccount $account): string
    {
        return "{$this->wizarrName($account)} (id {$account->external_id})";
    }

    private function wizarrName(ServiceAccount $account): string
    {
        return (string) (($account->connector_data['wizarr_username'] ?? null) ?: $account->external_username ?: '?');
    }

    /**
     * An existing Wizarr user linked by an admin (resolved, not from an own invitation).
     */
    private function isLinked(ServiceAccount $account): bool
    {
        return $account->external_id !== null && $this->matched($account) && ! $this->createdByConnector($account);
    }

    /**
     * The Wizarr user of an entered value: a number is the Wizarr user id, anything else a
     * username; then the username of the account and the user's address. Only unique matches.
     *
     * @return array<string, mixed>|null
     */
    private function findEnteredUser(ServiceAccount $account): ?array
    {
        $client = $this->client($account->service);
        $entered = trim((string) $account->external_id);
        $username = trim((string) $account->external_username);
        $email = trim((string) $account->user->email);

        $lookups = [
            fn (): array => ctype_digit($entered)
                ? array_filter($client->users(), fn (array $user): bool => (string) ($user['id'] ?? '') === $entered)
                : $this->exactly($client->users(username: $entered), 'username', $entered),
            fn (): array => $username !== '' && $username !== $entered ? $this->exactly($client->users(username: $username), 'username', $username) : [],
            fn (): array => $email !== '' ? $this->exactly($client->users(email: $email), 'email', $email) : [],
        ];

        foreach ($lookups as $lookup) {
            $users = array_values($lookup());

            if (count($users) === 1) {
                return $users[0];
            }
        }

        return null;
    }

    /**
     * Wizarr filters in the database (case rules of the database); only exact matches count.
     *
     * @param  list<array<string, mixed>>  $users
     * @return array<int, array<string, mixed>>
     */
    private function exactly(array $users, string $field, string $value): array
    {
        $value = $field === 'email' ? mb_strtolower($value) : $value;

        return array_filter($users, fn (array $user): bool => ($field === 'email' ? mb_strtolower((string) ($user[$field] ?? '')) : (string) ($user[$field] ?? '')) === $value);
    }

    /**
     * The connector found this external_id in Wizarr itself (redeemed invitation or resolved entry).
     * Accounts from before matched_id: active or suspended means a redeemed invitation.
     */
    private function matched(ServiceAccount $account): bool
    {
        $data = $account->connector_data ?? [];

        if (array_key_exists('matched_id', $data)) {
            return (string) $data['matched_id'] === $account->external_id;
        }

        return in_array($data['state'] ?? null, [self::ACTIVE, self::SUSPENDED], true) && isset($data['redeemed_at']);
    }

    private function notFoundMessage(?string $value): string
    {
        return "Wizarr-User \"{$value}\" nicht gefunden. Erwartet wird die Wizarr-User-ID (Zahl, siehe Wizarr → Users bzw. GET /api/users), der Wizarr-Benutzername oder die E-Mail.";
    }

    /**
     * Options of a new invitation: single use (unlimited = false; true would let it be used
     * again and again), for the configured server and libraries.
     *
     * @return array<string, mixed>
     */
    private function invitationOptions(Service $service): array
    {
        $libraries = array_values(array_filter(array_map('intval', (array) $service->connectorSetting('library_ids', [])), fn (int $id): bool => $id > 0));
        $expires = (int) $service->connectorSetting('expires_in_days', 0);
        $duration = (int) $service->connectorSetting('duration', 0);

        return array_filter([
            'server_ids' => [(int) $service->connectorSetting('server_id')],
            'expires_in_days' => in_array($expires, [1, 7, 30], true) ? $expires : null,
            'duration' => $duration > 0 ? (string) $duration : 'unlimited',
            'unlimited' => false,
            'library_ids' => $libraries ?: null,
            'allow_downloads' => (bool) $service->connectorSetting('allow_downloads', false),
            'allow_live_tv' => (bool) $service->connectorSetting('allow_live_tv', false),
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * Wizarr returns a path (/j/<code>); it is made absolute with the public URL.
     *
     * @param  array<string, mixed>  $invitation
     */
    private function invitationUrl(Service $service, array $invitation): string
    {
        $url = (string) ($invitation['url'] ?? '') ?: "/j/{$invitation['code']}";

        if (Str::startsWith($url, ['http://', 'https://'])) {
            return $url;
        }

        $base = (string) ($service->connectorSetting('public_url') ?: $service->connectorSetting('base_url'));

        return rtrim($base, '/').'/'.ltrim($url, '/');
    }

    private function client(Service $service): WizarrClient
    {
        $baseUrl = trim((string) $service->connectorSetting('base_url', ''));
        $apiKey = trim((string) $service->connectorSetting('api_key', ''));

        if ($baseUrl === '' || $apiKey === '' || (int) $service->connectorSetting('server_id', 0) <= 0) {
            throw ConnectorException::permanent("The Wizarr connector of {$service->key} needs the base URL, the API key and the server id.");
        }

        return new WizarrClient($baseUrl, $apiKey);
    }

    private function hasPendingInvitation(ServiceAccount $account): bool
    {
        return ($account->connector_data['state'] ?? null) === self::INVITED && isset($account->connector_data['invitation_id']);
    }

    private function hasOpenInvitation(ServiceAccount $account): bool
    {
        return $this->hasPendingInvitation($account) && ! $this->invitationExpired($account);
    }

    private function invitationExpired(ServiceAccount $account): bool
    {
        $expires = $account->connector_data['invitation_expires_at'] ?? null;

        return $expires !== null && Carbon::parse($expires)->isPast();
    }

    private function forgetInvitation(ServiceAccount $account, string $state, bool $save = true): void
    {
        $account->mergeConnectorData([
            'state' => $state,
            'invitation_id' => null,
            'invitation_code' => null,
            'invitation_url' => null,
            'invitation_expires_at' => null,
            'unmatched' => null,
        ]);

        if ($save) {
            $account->save();
        }
    }

    private function forgetUser(ServiceAccount $account): void
    {
        $account->external_id = null;
        $account->mergeConnectorData([
            'state' => self::REMOVED,
            'matched_id' => null,
            'matched_at' => null,
            'redeemed_at' => null,
            'origin' => null,
            'wizarr_username' => null,
            'manual_suspend' => null,
        ])->save();
    }
}
