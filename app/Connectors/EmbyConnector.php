<?php

namespace App\Connectors;

use App\Audit\Audit;
use App\Connectors\Emby\EmbyClient;
use App\Connectors\Emby\EmbyTemplate;
use App\Connectors\Emby\EmbyUserSync;
use App\Enums\AccountStatus;
use App\Enums\AuditAction;
use App\Enums\ConnectorAction;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\User;
use App\Notifications\ManualSetupNeeded;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use SensitiveParameter;
use Throwable;

/**
 * An Emby server managed directly through its REST API (docs/emby.md, KONZEPT 5.5).
 *
 * Provisioning creates the Emby user with the person's username (users.username, the enforced
 * vorname.nachname; without one it fails for good), sets a random password that is never stored
 * or shown (the person sets their own in the portal) and copies the template user (live, or the
 * stored snapshot). An Emby user with that name that the connector did not create is never taken
 * over: an admin links it by hand («ID in the service»). Suspending disables the user
 * (Policy.IsDisabled) and stops its playback, resuming enables it again, deprovisioning deletes it,
 * but only users the connector created (connector_data.origin 'created'): linked users (entered by
 * an admin or adopted from Wizarr, origin 'linked') are never deleted and only disabled with the
 * service setting suspend_linked_users (otherwise the admins are mailed to do it by hand).
 *
 * Config (services.connector_config, encrypted): base_url, api_key, optional public_url (for
 * «Open»), template_user (name or id), template_snapshot, use_snapshot, suspend_linked_users,
 * hidden_users (names not listed in «Users per service»). connectors:check lists the Emby users in
 * «Users per service» (Emby\EmbyUserSync).
 * Connector data of an account: source 'emby', origin created|linked, state active|suspended|removed,
 * matched_id (the external_id the connector resolved itself), pending_id / creating (a user being
 * created, for retries), manual_suspend.
 */
class EmbyConnector implements ChecksExternalState, ListsServiceUsers, ServiceConnector, SetsExternalPassword
{
    public const KEY = 'emby';

    public const ACTIVE = 'active';

    public const SUSPENDED = 'suspended';

    public const REMOVED = 'removed';

    public const CREATED = 'created';

    public const LINKED = 'linked';

    /**
     * Connector data of the former Wizarr connector, dropped when an account is linked or adopted.
     */
    public const WIZARR_KEYS = [
        'invitation_id', 'invitation_code', 'invitation_url', 'invitation_expires_at', 'invited_at',
        'unmatched', 'redeemed_at', 'matched_at', 'wizarr_username', 'link_failed_for',
    ];

    public function __construct(private readonly Audit $audit, private readonly EmbyUserSync $users) {}

    public function provision(ServiceAccount $account): ConnectorResult
    {
        $client = self::client($account->service);

        if ($account->external_id !== null) {
            return $this->resume($account);
        }

        $username = trim((string) $account->user->username);

        if ($username === '') {
            throw ConnectorException::permanent(self::missingUsernameMessage($account->user));
        }

        $data = $account->connector_data ?? [];
        $existing = $client->findByName($username);
        $id = null;

        if ($existing !== null) {
            if (! $this->createdBefore($account, $existing, $username)) {
                throw ConnectorException::permanent("Emby-User \"{$existing['Name']}\" existiert bereits (ID {$existing['Id']}) und wurde nicht vom AccountManager erstellt. Nicht übernommen: beim Zugang unter «ID im Dienst» die Emby-User-ID oder den Namen eintragen, um ihn zu verknüpfen (verknüpfte User werden nie gelöscht).");
            }

            $id = (string) $existing['Id'];
        }

        // The template first: no user is created if it cannot be set up.
        $template = $this->template($account->service, $client);

        if ($id === null) {
            // Marks the attempt, so a retry after a lost answer continues with that user.
            $account->mergeConnectorData(['source' => self::KEY, 'creating' => $username, 'origin' => self::CREATED])->save();
            $id = (string) $client->createUser($username)['Id'];
            $account->mergeConnectorData(['pending_id' => $id])->save();
        }

        try {
            // No Emby user stays without a password, not even for the next steps.
            $client->setPassword($id, Str::password(40));
            $client->updatePolicy($id, $template['policy']);

            if ($template['configuration'] !== []) {
                $client->updateConfiguration($id, $template['configuration']);
            }
        } catch (Throwable $exception) {
            $this->removeHalfCreated($account, $client, $id);

            throw $exception;
        }

        $account->external_id = $id;
        $account->external_username = $username;
        $account->mergeConnectorData([
            'source' => self::KEY,
            'origin' => self::CREATED,
            'state' => self::ACTIVE,
            'matched_id' => $id,
            'created_at' => now()->toIso8601String(),
            'pending_id' => null,
            'creating' => null,
            'manual_suspend' => null,
        ])->save();

        $this->audit->recordBySystem(AuditAction::ConnectorUserCreated, $account, $this->auditContext($account, ['template' => $template['from']]));

        return ConnectorResult::done("Created Emby user {$username} (ID {$id}) with the template ({$template['from']}) and a random password; the person sets their own in the portal.");
    }

    public function suspend(ServiceAccount $account): ConnectorResult
    {
        if ($account->external_id === null) {
            return ConnectorResult::skipped('There is no Emby user yet.');
        }

        $client = self::client($account->service);
        $note = $this->linkEnteredUser($account, $client);

        if (! $this->createdByConnector($account) && ! (bool) $account->service->connectorSetting('suspend_linked_users', false)) {
            $account->mergeConnectorData(['manual_suspend' => true])->save();

            return $this->askAdmins($account, ConnectorAction::Suspend, $note."Linked Emby user {$this->userLabel($account)} is not disabled (not created by the connector); disable it by hand in Emby.");
        }

        $user = $client->user($account->external_id);

        if ($user === null) {
            $label = $this->userLabel($account);
            $this->forgetUser($account);

            return ConnectorResult::done($note."The Emby user {$label} does not exist anymore.");
        }

        $policy = is_array($user['Policy'] ?? null) ? $user['Policy'] : [];

        // An Emby admin is never disabled automatically (the server could be left without one).
        if ((bool) ($policy['IsAdministrator'] ?? false)) {
            $account->mergeConnectorData(['manual_suspend' => true])->save();

            return $this->askAdmins($account, ConnectorAction::Suspend, $note."Emby user {$this->userLabel($account)} is an Emby administrator and is not disabled automatically; disable it by hand.");
        }

        $policy['IsDisabled'] = true;
        $client->updatePolicy($account->external_id, $policy);
        $account->mergeConnectorData(['state' => self::SUSPENDED, 'manual_suspend' => null])->save();
        $this->audit->recordBySystem(AuditAction::ConnectorUserSuspended, $account, $this->auditContext($account));

        return ConnectorResult::done($note."Disabled Emby user {$this->userLabel($account)}. ".$this->stopSessions($client, $account->external_id));
    }

    public function resume(ServiceAccount $account): ConnectorResult
    {
        if ($account->external_id === null) {
            return $this->provision($account);
        }

        $client = self::client($account->service);
        $note = $this->linkEnteredUser($account, $client);

        // Only a user the connector disabled itself is enabled again.
        if (($account->connector_data['state'] ?? null) !== self::SUSPENDED) {
            if ($account->connector_data['manual_suspend'] ?? false) {
                $account->mergeConnectorData(['manual_suspend' => null, 'state' => self::ACTIVE])->save();

                return $this->askAdmins($account, ConnectorAction::Resume, $note."Emby user {$this->userLabel($account)} was not disabled by the connector; enable it by hand in Emby if it was disabled there.");
            }

            if (($account->connector_data['state'] ?? null) !== self::ACTIVE) {
                $account->mergeConnectorData(['state' => self::ACTIVE])->save();
            }

            return ConnectorResult::done($note."Emby user {$this->userLabel($account)} is set up; nothing to enable.");
        }

        $user = $client->user($account->external_id);

        if ($user === null) {
            $this->forgetUser($account);

            return $this->provision($account);
        }

        $policy = is_array($user['Policy'] ?? null) ? $user['Policy'] : [];
        $policy['IsDisabled'] = false;
        $client->updatePolicy($account->external_id, $policy);
        $account->mergeConnectorData(['state' => self::ACTIVE])->save();
        $this->audit->recordBySystem(AuditAction::ConnectorUserResumed, $account, $this->auditContext($account));

        return ConnectorResult::done($note."Enabled Emby user {$this->userLabel($account)} again.");
    }

    public function deprovision(ServiceAccount $account): ConnectorResult
    {
        $data = $account->connector_data ?? [];
        $id = $account->external_id ?? ($data['pending_id'] ?? null);

        if ($id === null) {
            return ConnectorResult::skipped('There is no Emby user.');
        }

        if (! $this->createdByConnector($account)) {
            return ConnectorResult::done("Unlinked Emby user {$this->userLabel($account)}, not deleted (not created by the connector); manage it in Emby.");
        }

        $deleted = self::client($account->service)->deleteUser((string) $id);
        $this->audit->recordBySystem(AuditAction::ConnectorUserDeleted, null, $this->auditContext($account, ['external_id' => (string) $id, 'deleted' => $deleted]));

        return ConnectorResult::done($deleted ? "Deleted Emby user {$this->userLabel($account)}." : "Emby user {$id} was already gone.");
    }

    public function status(ServiceAccount $account): ?ConnectorStatus
    {
        $data = $account->connector_data ?? [];
        $url = self::publicUrl($account->service);
        $open = $url !== null ? (string) __('Open :service', ['service' => $account->service->name]) : null;

        if ($account->external_id === null) {
            if (($data['state'] ?? null) === self::REMOVED) {
                return new ConnectorStatus(__('Account deleted in the service'), 'gray');
            }

            if (trim((string) $account->user?->username) === '') {
                return new ConnectorStatus(__('Account is being set up'), 'warning', adminLabel: __('Username missing: set the username of the person, then «Retry»'));
            }

            return new ConnectorStatus(__('Account is being set up'), 'gray');
        }

        if (($data['source'] ?? null) !== self::KEY) {
            return new ConnectorStatus(__('Account created'), 'warning', adminLabel: __('From Wizarr, not adopted yet: run connectors:adopt-wizarr'));
        }

        if ($data['manual_suspend'] ?? false) {
            return new ConnectorStatus(__('Account created'), 'warning', adminLabel: __('Not disabled in Emby: disable :name by hand', ['name' => $this->name($account)]));
        }

        if (($data['state'] ?? null) === self::SUSPENDED) {
            return new ConnectorStatus(__('Account disabled'), 'danger');
        }

        return new ConnectorStatus(
            __('Account created'),
            'success',
            url: $url,
            urlLabel: $open,
            adminLabel: $this->createdByConnector($account)
                ? __('Emby user :name (ID :id)', ['name' => $this->name($account), 'id' => $account->external_id])
                : __('Linked with Emby user :name (ID :id)', ['name' => $this->name($account), 'id' => $account->external_id]),
        );
    }

    /**
     * The person sets the password of an Emby user the connector set up (created or linked) while
     * the access is active and the user is not disabled.
     */
    public function canSetPassword(ServiceAccount $account): bool
    {
        $data = $account->connector_data ?? [];

        return $account->status === AccountStatus::Active
            && $account->external_id !== null
            && ($data['source'] ?? null) === self::KEY
            && (string) ($data['matched_id'] ?? '') === $account->external_id
            && ($data['state'] ?? null) === self::ACTIVE
            && ! ($data['manual_suspend'] ?? false);
    }

    /**
     * Sets the password in Emby right away (from the portal; never stored, queued or logged).
     */
    public function setPassword(ServiceAccount $account, #[SensitiveParameter] string $password): void
    {
        if (! $this->canSetPassword($account)) {
            throw ConnectorException::permanent('The Emby user of this access cannot get a password now.');
        }

        self::client($account->service)->setPassword((string) $account->external_id, $password);
    }

    /**
     * connectors:check (every 15 minutes): lists the Emby users in «Users per service».
     */
    public function check(Service $service): void
    {
        // Not set up yet: nothing to list (and no error every 15 minutes).
        if (blank($service->connectorSetting('base_url')) || blank($service->connectorSetting('api_key'))) {
            return;
        }

        $this->users->sync($service, self::client($service));
    }

    /**
     * Reads the template user once and stores the sanitised snapshot in the connector config
     * («Capture template»). Returns the snapshot.
     *
     * @return array{source_id: string, source_name: string, captured_at: string, policy: array<string, mixed>, configuration: array<string, mixed>}
     */
    public function captureTemplate(Service $service): array
    {
        $user = $this->templateUser($service, self::client($service));

        if ($user === null) {
            throw ConnectorException::permanent('Emby-Vorlage "'.$service->connectorSetting('template_user', '').'" nicht gefunden.');
        }

        $snapshot = EmbyTemplate::snapshot($user);
        $service->forceFill(['connector_config' => array_merge($service->connector_config ?? [], ['template_snapshot' => $snapshot])])->save();

        $this->audit->record(AuditAction::ConnectorTemplateCaptured, $service, [
            'service' => $service->key,
            'template' => $snapshot['source_name'],
        ]);

        return $snapshot;
    }

    /**
     * «Test connection»: server name, version and the number of users (no secrets).
     *
     * @return array{server: string, version: string, users: int}
     */
    public function testConnection(Service $service): array
    {
        $client = self::client($service);
        $info = $client->systemInfo();

        return [
            'server' => (string) ($info['ServerName'] ?? '?'),
            'version' => (string) ($info['Version'] ?? '?'),
            'users' => count($client->users()),
        ];
    }

    /**
     * The Emby client of a service; fails for good without URL or key.
     */
    public static function client(Service $service): EmbyClient
    {
        $baseUrl = trim((string) $service->connectorSetting('base_url', ''));
        $apiKey = trim((string) $service->connectorSetting('api_key', ''));

        if ($baseUrl === '' || $apiKey === '') {
            throw ConnectorException::permanent("The Emby connector of {$service->key} needs the Emby URL and the API key.");
        }

        return new EmbyClient($baseUrl, $apiKey);
    }

    /**
     * Where «Open» leads: the public Emby URL, otherwise the URL of the service.
     */
    public static function publicUrl(Service $service): ?string
    {
        $url = trim((string) ($service->connectorSetting('public_url') ?: $service->url));

        return $url !== '' && preg_match('#^https?://#i', $url) === 1 ? $url : null;
    }

    public static function missingUsernameMessage(?User $user): string
    {
        return 'Benutzername fehlt: Die Person '.($user?->name ? "«{$user->name}» " : '').'hat keinen Benutzernamen (vorname.nachname). Ohne ihn wird kein Emby-Konto erstellt; einen Admin den Benutzernamen setzen lassen, dann «Erneut versuchen».';
    }

    /**
     * The connector created this Emby user (an earlier attempt, also with a lost answer: the name was
     * marked as being created and the user never logged in).
     *
     * @param  array<string, mixed>  $existing
     */
    private function createdBefore(ServiceAccount $account, array $existing, string $username): bool
    {
        $data = $account->connector_data ?? [];

        if (isset($data['pending_id']) && (string) $data['pending_id'] === (string) $existing['Id']) {
            return true;
        }

        return ($data['creating'] ?? null) === $username && blank($existing['LastLoginDate'] ?? null);
    }

    /**
     * Deletes a user the connector just created when setting it up failed, so no Emby user without
     * password or template is left; if that fails too, the retry continues with it.
     */
    private function removeHalfCreated(ServiceAccount $account, EmbyClient $client, string $id): void
    {
        try {
            $client->deleteUser($id);
            $account->mergeConnectorData(['pending_id' => null, 'creating' => null])->save();
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * The policy and configuration for a new user: live from the template user, or the snapshot if
     * use_snapshot is on or the template user does not exist (anymore).
     *
     * @return array{policy: array<string, mixed>, configuration: array<string, mixed>, from: string}
     */
    private function template(Service $service, EmbyClient $client): array
    {
        $snapshot = EmbyTemplate::stored($service);

        if (! (bool) $service->connectorSetting('use_snapshot', false) && ($user = $this->templateUser($service, $client)) !== null) {
            $live = EmbyTemplate::snapshot($user);

            return ['policy' => $live['policy'], 'configuration' => $live['configuration'], 'from' => 'live'];
        }

        if ($snapshot !== null) {
            return ['policy' => $snapshot['policy'], 'configuration' => $snapshot['configuration'], 'from' => 'snapshot'];
        }

        throw ConnectorException::permanent('Emby-Vorlage fehlt: Beim Dienst einen «Vorlage-User» eintragen (bzw. «Vorlage übernehmen»), damit neue User dessen Einstellungen erhalten.');
    }

    /**
     * The template user by id or name (full user object with policy and configuration).
     *
     * @return array<string, mixed>|null
     */
    private function templateUser(Service $service, EmbyClient $client): ?array
    {
        $reference = trim((string) $service->connectorSetting('template_user', ''));

        if ($reference === '') {
            return null;
        }

        if (EmbyClient::isUserId($reference) && ($user = $client->user($reference)) !== null) {
            return $user;
        }

        $user = $client->findByName($reference);

        return $user === null ? null : ($client->user((string) $user['Id']) ?? $user);
    }

    /**
     * Resolves an external_id an admin entered (Emby user id or name) to the Emby user and keeps
     * it as linked. Returns a note for the log; an unknown value fails for good and keeps the fields.
     */
    private function linkEnteredUser(ServiceAccount $account, EmbyClient $client): string
    {
        $data = $account->connector_data ?? [];

        // Ids from the Wizarr connector (no source) are Wizarr ids: resolved like an entered value.
        if ($account->external_id === null || (($data['source'] ?? null) === self::KEY && (string) ($data['matched_id'] ?? '') === $account->external_id)) {
            return '';
        }

        $entered = trim($account->external_id);
        $user = (EmbyClient::isUserId($entered) ? $client->user($entered) : null)
            ?? $client->findByName($entered)
            ?? (filled($account->external_username) ? $client->findByName((string) $account->external_username) : null);

        if ($user === null) {
            throw ConnectorException::permanent("Emby-User \"{$entered}\" nicht gefunden. Erwartet wird die Emby-User-ID (Emby → Benutzer, in der Adresse userId=…) oder der Emby-Benutzername.");
        }

        $id = (string) $user['Id'];
        $taken = ServiceAccount::query()
            ->where('service_id', $account->service_id)
            ->where('external_id', $id)
            ->when($account->exists, fn ($query) => $query->whereKeyNot($account->getKey()))
            ->exists();

        if ($taken) {
            throw ConnectorException::permanent("Emby-User \"{$user['Name']}\" (ID {$id}) ist schon mit einem anderen Zugang verknüpft.");
        }

        $account->external_id = $id;
        $account->external_username = $account->external_username ?: (string) ($user['Name'] ?? '');
        $account->mergeConnectorData([
            'source' => self::KEY,
            'origin' => self::LINKED,
            'matched_id' => $id,
            'state' => ($data['state'] ?? null) === self::SUSPENDED ? self::SUSPENDED : self::ACTIVE,
            'pending_id' => null,
            'creating' => null,
            ...array_fill_keys(self::WIZARR_KEYS, null),
        ]);

        if ($account->exists) {
            $account->save();
        }

        return "Linked the entered Emby user \"{$entered}\" (ID {$id}). ";
    }

    /**
     * Only users the connector created are deleted, and disabled without suspend_linked_users.
     */
    private function createdByConnector(ServiceAccount $account): bool
    {
        $data = $account->connector_data ?? [];

        if (($data['origin'] ?? null) !== self::CREATED || ($data['source'] ?? null) !== self::KEY) {
            return false;
        }

        $id = $account->external_id ?? ($data['pending_id'] ?? null);

        return $id !== null && ((string) ($data['matched_id'] ?? '') === (string) $id || (string) ($data['pending_id'] ?? '') === (string) $id);
    }

    /**
     * Ends the playback of the user's sessions; a disabled user cannot start new requests.
     */
    private function stopSessions(EmbyClient $client, string $userId): string
    {
        try {
            $sessions = $client->sessionsOf($userId);

            foreach ($sessions as $session) {
                $client->stopPlayback((string) $session['Id']);
            }

            return 'Stopped '.count($sessions).' session(s).';
        } catch (Throwable $exception) {
            report($exception);

            return 'Could not stop the sessions: '.Str::limit($exception->getMessage(), 200);
        }
    }

    private function askAdmins(ServiceAccount $account, ConnectorAction $action, string $message): ConnectorResult
    {
        $admins = User::query()->where('is_admin', true)->get();

        Notification::send($admins, new ManualSetupNeeded($account, $action));

        return ConnectorResult::manual("{$message} Mailed {$admins->count()} admin(s).");
    }

    /**
     * The Emby user of the access is gone: drops its id, keeps the access (state removed).
     */
    public function forgetUser(ServiceAccount $account): void
    {
        $account->external_id = null;
        $account->mergeConnectorData([
            'state' => self::REMOVED,
            'matched_id' => null,
            'origin' => null,
            'manual_suspend' => null,
            'pending_id' => null,
            'creating' => null,
        ]);

        if ($account->exists) {
            $account->save();
        }
    }

    private function userLabel(ServiceAccount $account): string
    {
        return "{$this->name($account)} (ID ".($account->external_id ?? ($account->connector_data['pending_id'] ?? '?')).')';
    }

    private function name(ServiceAccount $account): string
    {
        return (string) ($account->external_username ?: '?');
    }

    /**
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
