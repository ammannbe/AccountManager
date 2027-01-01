<?php

namespace App\Connectors\Emby;

use App\Audit\Audit;
use App\Connectors\ConnectorException;
use App\Connectors\ConnectorResult;
use App\Connectors\Connectors;
use App\Connectors\EmbyConnector;
use App\Enums\AuditAction;
use App\Enums\ConnectorAction;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\ServiceUser;
use Illuminate\Support\Facades\DB;

/**
 * «Delete Emby user» (docs/emby.md section 5): the explicit, irrevocable deletion of one Emby user by an
 * admin (DELETE /Users/{id}), also of linked (adopted) users and of listed Emby users nobody owns.
 * Never automatic: deprovisioning keeps its rules (linked users are never deleted there). The
 * template user and Emby administrators are never deleted. The typed name must match the Emby user
 * (checked again against Emby right before the call). Afterwards the row in «Users per service»
 * goes; an access pointing to the user either goes as well ($removeAccess, without a second call to
 * Emby) or stays with state removed. A 404 counts as already deleted. The caller checks the
 * permission (admins only); refusals and Emby failures throw ConnectorException and change nothing.
 */
class EmbyUserDeletion
{
    public function __construct(private readonly Audit $audit, private readonly Connectors $connectors) {}

    /**
     * @return array{deleted: bool, access_removed: bool}
     */
    public function delete(Service $service, string $embyId, mixed $typedName, bool $removeAccess = false): array
    {
        if ($service->connector !== EmbyConnector::KEY) {
            throw ConnectorException::permanent('This service does not use the Emby connector.');
        }

        if (! EmbyClient::isUserId($embyId)) {
            throw ConnectorException::permanent('Invalid Emby user id.');
        }

        $account = self::accountFor($service, $embyId);
        $name = self::expectedName($service, $embyId);

        if (! self::confirmed($name, $typedName)) {
            throw ConnectorException::permanent((string) __('The name does not match.'));
        }

        if (self::isTemplate($service, $embyId, $name)) {
            throw ConnectorException::permanent((string) __('This is the template user of the service; it is never deleted here.'));
        }

        $client = EmbyConnector::client($service);
        $user = $client->user($embyId);

        if ($user !== null) {
            $liveName = trim((string) ($user['Name'] ?? ''));

            if (self::isTemplate($service, $embyId, $liveName)) {
                throw ConnectorException::permanent((string) __('This is the template user of the service; it is never deleted here.'));
            }

            if ((bool) ($user['Policy']['IsAdministrator'] ?? false)) {
                throw ConnectorException::permanent((string) __('This Emby user is an Emby administrator and is never deleted here. Remove the administrator right in Emby first.'));
            }

            if (! self::confirmed($liveName, $typedName)) {
                throw ConnectorException::permanent((string) __('The Emby user is called «:name» by now. Check it and try again.', ['name' => $liveName]));
            }
        }

        // Gone in Emby already (404): nothing to call, only the copies are cleaned up.
        $deleted = $user !== null && $client->deleteUser($embyId);
        $origin = $account?->connector_data['origin'] ?? null;
        $accessRemoved = $account !== null && $removeAccess;

        DB::transaction(function () use ($service, $embyId, $account, $accessRemoved, $deleted, $origin): void {
            ServiceUser::query()->where('service_id', $service->id)->where('external_id', $embyId)->delete();

            $context = [
                'service' => $service->key,
                'external_id' => $embyId,
                'person_id' => $account?->user_id,
                'origin' => is_string($origin) ? $origin : null,
                'deleted' => $deleted,
                'access_removed' => $accessRemoved,
            ];

            if ($account === null) {
                $this->audit->record(AuditAction::ConnectorUserDeleted, $service, $context);

                return;
            }

            // Forgotten first, so removing the access finds no Emby user to deprovision (no second call).
            app(EmbyConnector::class)->forgetUser($account);

            if ($accessRemoved) {
                $this->audit->record(AuditAction::ConnectorUserDeleted, $account->user, $context);
                $account->delete();

                return;
            }

            $this->audit->record(AuditAction::ConnectorUserDeleted, $account, $context);
            $this->connectors->log($account, ConnectorAction::Deprovision, ConnectorResult::done($deleted
                ? "Deleted Emby user {$embyId} (by an admin in the panel); the access stays."
                : "Emby user {$embyId} was already gone; the access stays."));
        });

        return ['deleted' => $deleted, 'access_removed' => $accessRemoved];
    }

    /**
     * The access of the service that points to this Emby user, if any.
     */
    public static function accountFor(Service $service, string $embyId): ?ServiceAccount
    {
        return ServiceAccount::query()
            ->where('service_id', $service->id)
            ->where('external_id', $embyId)
            ->with(['user', 'service'])
            ->first();
    }

    /**
     * The name the admin types to confirm: the Emby name known to the access or the listed row,
     * otherwise the id.
     */
    public static function expectedName(Service $service, string $embyId): string
    {
        $account = self::accountFor($service, $embyId);
        $row = ServiceUser::query()->where('service_id', $service->id)->where('external_id', $embyId)->first();
        $name = trim((string) ($account?->external_username ?: $row?->name));

        return $name !== '' ? $name : $embyId;
    }

    /**
     * The configured template user (by id or name, also the captured snapshot).
     */
    public static function isTemplate(Service $service, string $embyId, ?string $name): bool
    {
        $snapshot = EmbyTemplate::stored($service);
        $template = trim((string) $service->connectorSetting('template_user', ''));
        $ids = array_filter([$template, (string) ($snapshot['source_id'] ?? '')], fn (string $id): bool => $id !== '');
        $names = array_map('mb_strtolower', array_filter([$template, (string) ($snapshot['source_name'] ?? '')], fn (string $value): bool => $value !== ''));

        return in_array($embyId, $ids, true) || ($name !== null && trim($name) !== '' && in_array(mb_strtolower(trim($name)), $names, true));
    }

    /**
     * Offered on the access of a person: the Emby user the connector resolved (created or linked).
     */
    public static function mayOfferForAccount(ServiceAccount $account): bool
    {
        $data = $account->connector_data ?? [];

        return $account->service->connector === EmbyConnector::KEY
            && $account->external_id !== null
            && ($data['source'] ?? null) === EmbyConnector::KEY
            && (string) ($data['matched_id'] ?? '') === $account->external_id
            && ! self::isTemplate($account->service, $account->external_id, $account->external_username);
    }

    /**
     * Offered in «Users per service»: Emby rows without a person and without an access (an Emby
     * user with an access is deleted on the person page).
     */
    public static function mayOfferForRow(ServiceUser $row): bool
    {
        return $row->service->connector === EmbyConnector::KEY
            && EmbyClient::isUserId($row->external_id)
            && $row->matchedUser === null
            && self::accountFor($row->service, $row->external_id) === null
            && ! self::isTemplate($row->service, $row->external_id, $row->name);
    }

    private static function confirmed(string $name, mixed $typed): bool
    {
        return is_string($typed) && trim($typed) !== '' && mb_strtolower(trim($typed)) === mb_strtolower(trim($name));
    }
}
