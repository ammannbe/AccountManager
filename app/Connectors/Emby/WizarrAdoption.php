<?php

namespace App\Connectors\Emby;

use App\Audit\Audit;
use App\Connectors\ConnectorException;
use App\Connectors\ConnectorResult;
use App\Connectors\Connectors;
use App\Connectors\EmbyConnector;
use App\Enums\AccountStatus;
use App\Enums\AuditAction;
use App\Enums\ConnectorAction;
use App\Models\Service;
use App\Models\ServiceAccount;

/**
 * connectors:adopt-wizarr: the accounts the former Wizarr connector set up (Wizarr user id in
 * external_id, Wizarr data in connector_data) are linked with their Emby user, found by the Wizarr
 * username or the username in the service (exact, without case, unique). Adopted users count as
 * linked: the AccountManager never deletes them. Wizarr itself is not called.
 *
 * Accounts without a Wizarr user (open or expired invitation) lose the invitation data; «Retry» on
 * the access then creates the Emby user. Accounts whose Emby user is not found stay unchanged.
 */
class WizarrAdoption
{
    public function __construct(private readonly Connectors $connectors, private readonly Audit $audit) {}

    /**
     * @return array{adopted: list<string>, reset: list<string>, unmatched: list<string>}
     */
    public function run(Service $service, bool $dryRun = true): array
    {
        if ($service->connector !== EmbyConnector::KEY) {
            throw ConnectorException::permanent("The service {$service->key} does not use the Emby connector (it uses \"{$service->connector}\"); switch it first (migration or service form).");
        }

        $accounts = $service->accounts()->with(['service', 'user'])->get()->filter(fn (ServiceAccount $account): bool => self::fromWizarr($account));
        $result = ['adopted' => [], 'reset' => [], 'unmatched' => []];

        if ($accounts->isEmpty()) {
            return $result;
        }

        $users = EmbyConnector::client($service)->users();
        $taken = $service->accounts()->whereNotNull('external_id')->pluck('external_id')->all();

        foreach ($accounts as $account) {
            $label = "#{$account->id} {$account->user->name}";
            $user = $this->match($account, $users);

            if ($user === null && $account->external_id === null) {
                $result['reset'][] = "{$label}: no Wizarr user (".($account->connector_data['state'] ?? 'no state').'); the invitation data goes, «Retry» creates the Emby user';

                if (! $dryRun) {
                    $account->mergeConnectorData([...array_fill_keys(EmbyConnector::WIZARR_KEYS, null), 'state' => null, 'origin' => null, 'matched_id' => null])->save();
                    $this->connectors->log($account, ConnectorAction::Check, ConnectorResult::done('Adopted from Wizarr: no Wizarr user, dropped the invitation data.'));
                }

                continue;
            }

            if ($user === null) {
                $names = array_map(fn (string $name): string => "\"{$name}\"", $this->names($account));
                $result['unmatched'][] = "{$label}: no Emby user named ".($names === [] ? '?' : implode(' or ', $names))." (Wizarr id {$account->external_id}); enter the Emby user in «ID in the service»";

                continue;
            }

            $id = (string) $user['Id'];

            if (in_array($id, $taken, true) && $account->external_id !== $id) {
                $result['unmatched'][] = "{$label}: Emby user {$user['Name']} (ID {$id}) is linked with another access already";

                continue;
            }

            $disabled = (bool) ($user['Policy']['IsDisabled'] ?? false);
            $result['adopted'][] = "{$label}: Emby user {$user['Name']} (ID {$id})".($disabled ? ', disabled in Emby' : '');

            if ($dryRun) {
                continue;
            }

            $manual = (bool) ($account->connector_data['manual_suspend'] ?? false);
            $account->external_id = $id;
            $account->external_username = $account->external_username ?: (string) $user['Name'];
            $account->connector_data = array_filter([
                'source' => EmbyConnector::KEY,
                'origin' => EmbyConnector::LINKED,
                'matched_id' => $id,
                // Disabled while the access is suspended: resuming enables it again.
                'state' => $disabled && $account->status === AccountStatus::Suspended ? EmbyConnector::SUSPENDED : EmbyConnector::ACTIVE,
                'manual_suspend' => $manual ?: null,
                'adopted_from' => 'wizarr',
                'adopted_at' => now()->toIso8601String(),
            ], fn (mixed $value): bool => $value !== null);
            $account->save();
            $taken[] = $id;

            $this->connectors->log($account, ConnectorAction::Check, ConnectorResult::done("Adopted from Wizarr: linked Emby user {$user['Name']} (ID {$id}); never deleted by the AccountManager."));
        }

        if (! $dryRun) {
            $this->audit->record(AuditAction::ConnectorAccountsAdopted, $service, [
                'service' => $service->key,
                'adopted' => count($result['adopted']),
                'reset' => count($result['reset']),
                'unmatched' => count($result['unmatched']),
            ]);
        }

        return $result;
    }

    /**
     * Set up by the Wizarr connector (no Emby connector data yet).
     */
    public static function fromWizarr(ServiceAccount $account): bool
    {
        $data = $account->connector_data ?? [];

        return ($data['source'] ?? null) !== EmbyConnector::KEY && ($account->external_id !== null || $data !== []);
    }

    /**
     * @param  list<array<string, mixed>>  $users
     * @return array<string, mixed>|null
     */
    private function match(ServiceAccount $account, array $users): ?array
    {
        foreach ($this->names($account) as $name) {
            $matches = array_values(array_filter($users, fn (array $user): bool => mb_strtolower(trim((string) ($user['Name'] ?? ''))) === mb_strtolower($name)));

            if (count($matches) === 1) {
                return $matches[0];
            }
        }

        return null;
    }

    /**
     * The Wizarr username first (the name Wizarr gave the media server), then the username in the service.
     *
     * @return list<string>
     */
    private function names(ServiceAccount $account): array
    {
        $names = array_map(fn (mixed $name): string => trim((string) $name), [$account->connector_data['wizarr_username'] ?? null, $account->external_username]);

        return array_values(array_unique(array_filter($names, fn (string $name): bool => $name !== '')));
    }
}
