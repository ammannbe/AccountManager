<?php

namespace App\Connectors;

use App\Audit\Audit;
use App\Connectors\Vaultwarden\VaultwardenClient;
use App\Connectors\Vaultwarden\VaultwardenUser;
use App\Connectors\Vaultwarden\VaultwardenUserSync;
use App\Enums\AuditAction;
use App\Enums\ConnectorAction;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\User;
use App\Notifications\ManualSetupNeeded;
use Illuminate\Support\Facades\Notification;

/**
 * A Vaultwarden server managed through its admin API (docs/vaultwarden.md, KONZEPT 5.5). The login
 * itself goes through the identity provider (SSO, OIDC client restricted to the access group), but
 * Vaultwarden still needs an account with a master password, and it cannot check groups.
 *
 * Provisioning links an existing Vaultwarden user with the person's verified address (origin
 * 'linked', never disabled without suspend_linked_users) or invites the address (origin 'created',
 * state 'invited': Vaultwarden mails the invitation, the person registers, an SSO login then
 * associates by address with SSO_SIGNUPS_MATCH_EMAIL). Retries never invite twice. Suspending
 * disables the user and ends its sessions (deauth), resuming enables it again, deprovisioning
 * disables it too: the connector never deletes a Vaultwarden user. Deleting the vault is only the
 * explicit panel action «Delete vault in Vaultwarden» (deleteVault(), service setting allow_delete).
 *
 * Config (services.connector_config, encrypted): base_url, admin_token (the plain ADMIN_TOKEN),
 * optional public_url (for «Open»), allow_delete, suspend_linked_users. connectors:check lists the
 * Vaultwarden users in «Users per service» (Vaultwarden\VaultwardenUserSync) and notices
 * registrations and deleted users.
 * Connector data of an account: source 'vaultwarden', origin created|linked, state
 * invited|active|suspended|disabled|removed (disabled: disabled in Vaultwarden, not by the
 * connector), matched_id, inviting (an invitation being sent, for retries), invited_at,
 * registered_at, manual_suspend.
 */
class VaultwardenConnector implements ChecksExternalState, ListsServiceUsers, ServiceConnector
{
    public const KEY = 'vaultwarden';

    public const INVITED = 'invited';

    public const ACTIVE = 'active';

    public const SUSPENDED = 'suspended';

    public const DISABLED = 'disabled';

    public const REMOVED = 'removed';

    public const CREATED = 'created';

    public const LINKED = 'linked';

    public function __construct(private readonly Audit $audit, private readonly Connectors $connectors, private readonly VaultwardenUserSync $users) {}

    public function provision(ServiceAccount $account): ConnectorResult
    {
        $client = self::client($account->service);

        if ($account->external_id !== null) {
            $note = $this->linkEnteredUser($account, $client);

            if (($account->connector_data['state'] ?? null) === self::SUSPENDED) {
                return $this->resume($account);
            }

            $user = $client->user($account->external_id);

            if ($user !== null) {
                $this->remember($account, $user);

                return ConnectorResult::done($note.'Vaultwarden user '.$this->label($account).' is set up ('.($user->invited ? 'invitation open' : 'registered').'); nothing to do.');
            }

            $this->forgetUser($account);
        }

        $email = self::email($account);
        $data = $account->connector_data ?? [];
        $existing = $client->userByMail($email);

        if ($existing !== null) {
            // An earlier attempt sent the invitation but lost the answer: that user is ours.
            $ours = ($data['inviting'] ?? null) === $email && $existing->invited;

            return $this->adopt($account, $existing, $ours ? self::CREATED : self::LINKED);
        }

        // Marks the attempt, so a retry after a lost answer does not take the user for a foreign one.
        $account->mergeConnectorData(['source' => self::KEY, 'inviting' => $email])->save();
        $user = $client->invite($email) ?? $client->userByMail($email);

        if ($user === null) {
            throw new ConnectorException('Vaultwarden did not confirm the invitation.');
        }

        return $this->adopt($account, $user, self::CREATED);
    }

    public function suspend(ServiceAccount $account): ConnectorResult
    {
        if ($account->external_id === null) {
            return ConnectorResult::skipped('There is no Vaultwarden user yet.');
        }

        $client = self::client($account->service);
        $note = $this->linkEnteredUser($account, $client);

        if (! $this->createdByConnector($account) && ! (bool) $account->service->connectorSetting('suspend_linked_users', false)) {
            $account->mergeConnectorData(['manual_suspend' => true])->save();

            return $this->askAdmins($account, ConnectorAction::Suspend, $note.'Linked Vaultwarden user '.$this->label($account).' is not disabled (not invited by the connector); disable it by hand in the Vaultwarden admin panel.');
        }

        if ($client->user($account->external_id) === null) {
            $label = $this->label($account);
            $this->forgetUser($account);

            return ConnectorResult::done($note."The Vaultwarden user {$label} does not exist anymore.");
        }

        $this->disable($client, $account->external_id);
        $account->mergeConnectorData(['state' => self::SUSPENDED, 'manual_suspend' => null])->save();
        $this->audit->recordBySystem(AuditAction::ConnectorUserSuspended, $account, $this->auditContext($account));

        return ConnectorResult::done($note.'Disabled Vaultwarden user '.$this->label($account).' and ended its sessions.');
    }

    public function resume(ServiceAccount $account): ConnectorResult
    {
        if ($account->external_id === null) {
            return $this->provision($account);
        }

        $client = self::client($account->service);
        $note = $this->linkEnteredUser($account, $client);
        $data = $account->connector_data ?? [];

        // Only a user the connector disabled itself is enabled again.
        if (($data['state'] ?? null) !== self::SUSPENDED) {
            if ($data['manual_suspend'] ?? false) {
                $account->mergeConnectorData(['manual_suspend' => null])->save();

                return $this->askAdmins($account, ConnectorAction::Resume, $note.'Vaultwarden user '.$this->label($account).' was not disabled by the connector; enable it by hand in Vaultwarden if it was disabled there.');
            }

            return ConnectorResult::done($note.'Vaultwarden user '.$this->label($account).' was not disabled by the connector; nothing to enable.');
        }

        $user = $client->user($account->external_id);

        if ($user === null) {
            $this->forgetUser($account);

            return $this->provision($account);
        }

        $client->enable($account->external_id);
        $account->mergeConnectorData(['state' => $user->invited ? self::INVITED : self::ACTIVE])->save();
        $this->audit->recordBySystem(AuditAction::ConnectorUserResumed, $account, $this->auditContext($account));

        return ConnectorResult::done($note.'Enabled Vaultwarden user '.$this->label($account).' again.');
    }

    /**
     * Never deletes: the vault stays (deleting it is the explicit panel action). The user is
     * disabled and signed out; linked users only with suspend_linked_users, otherwise the admins
     * are mailed. $account is an unsaved copy here.
     */
    public function deprovision(ServiceAccount $account): ConnectorResult
    {
        $id = $account->external_id;

        if ($id === null || ! VaultwardenClient::validId($id)) {
            return ConnectorResult::skipped('There is no Vaultwarden user.');
        }

        if (! $this->createdByConnector($account) && ! (bool) $account->service->connectorSetting('suspend_linked_users', false)) {
            // The disable mail, not the delete one: the vault is never deleted on the way.
            return $this->askAdmins($account, ConnectorAction::Suspend, 'Linked Vaultwarden user '.$this->label($account).' is neither disabled nor deleted (not invited by the connector); disable it by hand in Vaultwarden if the person must lose the vault access.');
        }

        $client = self::client($account->service);

        if ($client->user($id) === null) {
            return ConnectorResult::done("Vaultwarden user {$id} was already gone.");
        }

        if (($account->connector_data['state'] ?? null) !== self::SUSPENDED) {
            $this->disable($client, $id);
        }

        $this->audit->recordBySystem(AuditAction::ConnectorUserSuspended, null, $this->auditContext($account, ['deprovision' => true]));

        return ConnectorResult::done('Disabled Vaultwarden user '.$this->label($account).' and ended its sessions; not deleted (the vault stays, delete it in Vaultwarden if needed).');
    }

    public function status(ServiceAccount $account): ?ConnectorStatus
    {
        $data = $account->connector_data ?? [];
        $url = self::publicUrl($account->service);
        $open = $url !== null ? (string) __('Open :service', ['service' => $account->service->name]) : null;

        if ($account->external_id === null) {
            if (($data['state'] ?? null) === self::REMOVED) {
                return new ConnectorStatus(__('Vault removed in Vaultwarden'), 'gray', adminLabel: __('No Vaultwarden user (deleted): «Retry» sends a new invitation'));
            }

            return new ConnectorStatus(__('Invitation is being sent'), 'gray');
        }

        $user = (string) ($data['vaultwarden_email'] ?? $account->external_id);

        if ($data['manual_suspend'] ?? false) {
            return new ConnectorStatus(__('Account active'), 'warning', adminLabel: __('Not disabled in Vaultwarden: disable :user by hand', ['user' => $user]));
        }

        $state = $data['state'] ?? null;

        return match ($state) {
            self::INVITED => new ConnectorStatus(
                __('Invitation open – please register through the mail'),
                'warning',
                detail: __('Vaultwarden sent you an invitation by mail. Register there (the master password protects your vault and is not your login), then log in with single sign-on.'),
                url: $url,
                urlLabel: $open,
                adminLabel: __('Invited in Vaultwarden, not registered yet (:user)', ['user' => $user]),
            ),
            self::SUSPENDED, self::DISABLED => new ConnectorStatus(
                __('Disabled'),
                'danger',
                adminLabel: $state === self::DISABLED
                    ? __('Disabled in Vaultwarden (not by the connector): :user', ['user' => $user])
                    : __('Disabled in Vaultwarden: :user', ['user' => $user]),
            ),
            default => new ConnectorStatus(
                __('Account active'),
                'success',
                url: $url,
                urlLabel: $open,
                adminLabel: $this->createdByConnector($account)
                    ? __('Vaultwarden user :user (invited by the connector)', ['user' => $user])
                    : __('Linked with Vaultwarden user :user', ['user' => $user]),
            ),
        };
    }

    /**
     * connectors:check (every 15 minutes): notices registrations, users disabled or deleted in
     * Vaultwarden, and lists the users in «Users per service».
     */
    public function check(Service $service): void
    {
        // Not set up yet: nothing to look at (and no error every 15 minutes).
        if (blank($service->connectorSetting('base_url')) || blank($service->connectorSetting('admin_token'))) {
            return;
        }

        $list = self::client($service)->users();
        $users = collect($list)->keyBy('id');

        ServiceAccount::query()
            ->where('service_id', $service->id)
            ->whereNotNull('external_id')
            ->with(['service', 'user'])
            ->get()
            ->filter(fn (ServiceAccount $account): bool => ($account->connector_data['source'] ?? null) === self::KEY)
            ->each(function (ServiceAccount $account) use ($users): void {
                $before = $account->connector_data['state'] ?? null;
                $user = $users->get((string) $account->external_id);

                if ($user === null) {
                    $label = $this->label($account);
                    $this->forgetUser($account);
                    $this->connectors->log($account, ConnectorAction::Check, ConnectorResult::done("Vaultwarden user {$label} does not exist anymore."));

                    return;
                }

                $this->remember($account, $user);
                $after = $account->connector_data['state'] ?? null;

                if ($after !== $before) {
                    $this->connectors->log($account, ConnectorAction::Check, ConnectorResult::done('Vaultwarden user '.$this->label($account).": {$before} → {$after}."));
                }
            });

        $this->users->sync($service, $list);
    }

    /**
     * «Resend invitation»: Vaultwarden mails the invitation again (false: registered by now).
     */
    public function resendInvitation(ServiceAccount $account): bool
    {
        if ($account->external_id === null || ($account->connector_data['state'] ?? null) !== self::INVITED) {
            throw ConnectorException::permanent('There is no open Vaultwarden invitation.');
        }

        $sent = self::client($account->service)->resendInvitation($account->external_id);

        if ($sent) {
            $this->audit->record(AuditAction::ConnectorUserInvited, $account, $this->auditContext($account, ['resent' => true]));
            $this->connectors->log($account, ConnectorAction::Provision, ConnectorResult::done('Vaultwarden sent the invitation of '.$this->label($account).' again.'));
        }

        return $sent;
    }

    /**
     * Whether «Delete vault in Vaultwarden» may be offered (the setting allow_delete and a user).
     */
    public static function mayDeleteVault(ServiceAccount $account): bool
    {
        return $account->service->connector === self::KEY
            && (bool) $account->service->connectorSetting('allow_delete', false)
            && $account->external_id !== null
            && VaultwardenClient::validId($account->external_id);
    }

    public static function isLinked(ServiceAccount $account): bool
    {
        return ($account->connector_data['origin'] ?? null) !== self::CREATED;
    }

    /**
     * «Delete vault in Vaultwarden» (admins only, checked by the caller): deletes the Vaultwarden
     * user with the whole vault, irrevocably. Linked users only with $includeLinked.
     */
    public function deleteVault(ServiceAccount $account, bool $includeLinked = false): bool
    {
        if (! self::mayDeleteVault($account)) {
            throw ConnectorException::permanent('Deleting vaults is not allowed for this service.');
        }

        if (self::isLinked($account) && ! $includeLinked) {
            throw ConnectorException::permanent('The Vaultwarden user was not invited by the connector (linked).');
        }

        $id = (string) $account->external_id;
        $deleted = self::client($account->service)->deleteUser($id);
        $context = $this->auditContext($account, ['linked' => self::isLinked($account), 'deleted' => $deleted]);
        $this->forgetUser($account);
        $this->audit->record(AuditAction::ConnectorUserDeleted, $account, $context);
        $this->connectors->log($account, ConnectorAction::Deprovision, ConnectorResult::done($deleted
            ? "Deleted Vaultwarden user {$id} with the vault (by an admin in the panel)."
            : "Vaultwarden user {$id} was already gone."));

        return $deleted;
    }

    /**
     * «Test connection»: logs in and counts the users (no secrets).
     *
     * @return array{users: int, invited: int}
     */
    public function testConnection(Service $service): array
    {
        $users = self::client($service)->users();

        return ['users' => count($users), 'invited' => count(array_filter($users, fn (VaultwardenUser $user): bool => $user->invited))];
    }

    /**
     * The Vaultwarden client of a service; fails for good without URL or token.
     */
    public static function client(Service $service): VaultwardenClient
    {
        $baseUrl = trim((string) $service->connectorSetting('base_url', ''));
        $token = trim((string) $service->connectorSetting('admin_token', ''));

        if ($baseUrl === '' || $token === '') {
            throw ConnectorException::permanent("The Vaultwarden connector of {$service->key} needs the Vaultwarden URL and the admin token.");
        }

        return new VaultwardenClient($baseUrl, $token);
    }

    /**
     * Where «Open» leads: the public Vaultwarden URL, otherwise the URL of the service.
     */
    public static function publicUrl(Service $service): ?string
    {
        $url = trim((string) ($service->connectorSetting('public_url') ?: $service->url));

        return $url !== '' && preg_match('#^https?://#i', $url) === 1 ? $url : null;
    }

    /**
     * The verified address of the person (the service needs one, requires_email).
     */
    private static function email(ServiceAccount $account): string
    {
        $user = $account->user;

        if (! $user->hasEmail() || ! $user->canUseEmailServices()) {
            throw ConnectorException::permanent('Vaultwarden invites by email: the person has no confirmed email address.');
        }

        return mb_strtolower(trim((string) $user->email));
    }

    /**
     * Links (or, after a lost answer, takes over) a found Vaultwarden user.
     */
    private function adopt(ServiceAccount $account, VaultwardenUser $user, string $origin): ConnectorResult
    {
        $this->ensureFree($account, $user);

        $account->external_id = $user->id;
        $account->mergeConnectorData([
            'source' => self::KEY,
            'origin' => $origin,
            'matched_id' => $user->id,
            'inviting' => null,
            'manual_suspend' => null,
            'invited_at' => $origin === self::CREATED ? ($account->connector_data['invited_at'] ?? now()->toIso8601String()) : null,
        ]);
        $this->remember($account, $user);

        if ($origin === self::CREATED) {
            $this->audit->recordBySystem(AuditAction::ConnectorUserInvited, $account, $this->auditContext($account));

            return ConnectorResult::done('Invited '.$this->label($account).' in Vaultwarden; Vaultwarden mails the invitation.');
        }

        $this->audit->recordBySystem(AuditAction::ConnectorUserLinked, $account, $this->auditContext($account));

        return ConnectorResult::done('Linked the existing Vaultwarden user '.$this->label($account).' (same address; never disabled or deleted without the settings).');
    }

    /**
     * Keeps the state of the Vaultwarden user: invited, registered (active) or disabled there.
     */
    private function remember(ServiceAccount $account, VaultwardenUser $user): void
    {
        $data = $account->connector_data ?? [];
        $state = $data['state'] ?? null;

        $state = match (true) {
            // Disabled by the connector: stays suspended until resume() enables it.
            $state === self::SUSPENDED => self::SUSPENDED,
            ! $user->enabled => self::DISABLED,
            $user->invited => self::INVITED,
            default => self::ACTIVE,
        };

        $account->mergeConnectorData([
            'state' => $state,
            'vaultwarden_email' => $user->email !== '' ? $user->email : null,
            'registered_at' => $user->invited ? null : ($data['registered_at'] ?? now()->toIso8601String()),
        ]);

        if ($account->exists && $account->isDirty()) {
            $account->save();
        }
    }

    /**
     * Resolves an external_id an admin entered (Vaultwarden user id or address) and keeps it as
     * linked. Returns a note for the log; an unknown value fails for good and keeps the fields.
     */
    private function linkEnteredUser(ServiceAccount $account, VaultwardenClient $client): string
    {
        $data = $account->connector_data ?? [];

        if ($account->external_id === null || (($data['source'] ?? null) === self::KEY && (string) ($data['matched_id'] ?? '') === $account->external_id)) {
            return '';
        }

        $entered = trim($account->external_id);
        $user = VaultwardenClient::validId($entered) ? $client->user($entered) : $client->userByMail($entered);

        if ($user === null) {
            throw ConnectorException::permanent('Vaultwarden-User nicht gefunden. Erwartet wird die Vaultwarden-User-ID (Admin-Panel → Users) oder die E-Mail-Adresse des Users.');
        }

        $this->ensureFree($account, $user);

        $account->external_id = $user->id;
        $account->mergeConnectorData([
            'source' => self::KEY,
            'origin' => self::LINKED,
            'matched_id' => $user->id,
            'inviting' => null,
        ]);
        $this->remember($account, $user);
        $this->audit->recordBySystem(AuditAction::ConnectorUserLinked, $account->exists ? $account : null, $this->auditContext($account, ['entered' => true]));

        return "Linked the entered Vaultwarden user (ID {$user->id}). ";
    }

    private function ensureFree(ServiceAccount $account, VaultwardenUser $user): void
    {
        $taken = ServiceAccount::query()
            ->where('service_id', $account->service_id)
            ->where('external_id', $user->id)
            ->when($account->exists, fn ($query) => $query->whereKeyNot($account->getKey()))
            ->exists();

        if ($taken) {
            throw ConnectorException::permanent("Vaultwarden-User (ID {$user->id}) ist schon mit einem anderen Zugang verknüpft.");
        }
    }

    /**
     * Disable (Vaultwarden then removes the devices) and deauth (ends the sessions).
     */
    private function disable(VaultwardenClient $client, string $id): void
    {
        $client->disable($id);
        $client->deauthorize($id);
    }

    /**
     * Only users the connector invited are disabled without suspend_linked_users.
     */
    private function createdByConnector(ServiceAccount $account): bool
    {
        $data = $account->connector_data ?? [];

        return ($data['origin'] ?? null) === self::CREATED
            && ($data['source'] ?? null) === self::KEY
            && $account->external_id !== null
            && (string) ($data['matched_id'] ?? '') === $account->external_id;
    }

    private function askAdmins(ServiceAccount $account, ConnectorAction $action, string $message): ConnectorResult
    {
        $admins = User::query()->where('is_admin', true)->get();

        Notification::send($admins, new ManualSetupNeeded($account, $action));

        return ConnectorResult::manual("{$message} Mailed {$admins->count()} admin(s).");
    }

    private function forgetUser(ServiceAccount $account): void
    {
        $account->external_id = null;
        $account->mergeConnectorData([
            'state' => self::REMOVED,
            'matched_id' => null,
            'origin' => null,
            'manual_suspend' => null,
            'inviting' => null,
            'invited_at' => null,
            'registered_at' => null,
            'vaultwarden_email' => null,
        ]);

        if ($account->exists) {
            $account->save();
        }
    }

    private function label(ServiceAccount $account): string
    {
        return 'ID '.($account->external_id ?? '?');
    }

    /**
     * Ids only: no addresses, tokens or vault material.
     *
     * @param  array<string, scalar|null>  $extra
     * @return array<string, scalar|null>
     */
    private function auditContext(ServiceAccount $account, array $extra = []): array
    {
        return array_merge([
            'service' => $account->service->key,
            'person_id' => $account->user_id,
            'external_id' => $account->external_id,
        ], $extra);
    }
}
