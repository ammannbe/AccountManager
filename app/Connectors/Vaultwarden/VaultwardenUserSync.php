<?php

namespace App\Connectors\Vaultwarden;

use App\Accounts\PersonRegister;
use App\Enums\LinkSource;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\ServiceUser;

/**
 * Lists the users of a Vaultwarden server in «Users per service» (service_users), like the apps
 * report theirs: external_id = Vaultwarden user id, name, email (lower case, so the person register
 * matches by address), no oidc_sub, last activity and creation from Vaultwarden. Rows of users
 * deleted in Vaultwarden go. A row of a Vaultwarden user an access points to (external_id) is
 * linked to that person (auto) unless it has a stored link already. Never copied: the vault keys
 * (VaultwardenUser drops them).
 */
class VaultwardenUserSync
{
    public function __construct(private readonly PersonRegister $register) {}

    /**
     * @param  list<VaultwardenUser>  $users
     * @return array{listed: int, removed: int, linked: int}
     */
    public function sync(Service $service, array $users): array
    {
        $seen = [];

        foreach ($users as $user) {
            // Only the fields Vaultwarden owns: the person register's link stays.
            ServiceUser::query()->updateOrCreate(
                ['service_id' => $service->id, 'external_id' => $user->id],
                [
                    'name' => $user->name,
                    'email' => $user->email !== '' ? $user->email : null,
                    'oidc_sub' => null,
                    'last_login_at' => $user->lastActiveAt,
                    'external_created_at' => $user->createdAt,
                    'synced_at' => now(),
                ],
            );
            $seen[] = $user->id;
        }

        // Deleted in Vaultwarden: the row goes, the person stays.
        $removed = $service->serviceUsers()->whereNotIn('external_id', $seen)->delete();

        return ['listed' => count($seen), 'removed' => (int) $removed, 'linked' => $this->linkAccounts($service)];
    }

    /**
     * Rows of Vaultwarden users that belong to an access of the service get its person (auto).
     */
    private function linkAccounts(Service $service): int
    {
        $people = ServiceAccount::query()
            ->where('service_id', $service->id)
            ->whereNotNull('external_id')
            ->with('user')
            ->get()
            ->keyBy('external_id');
        $linked = 0;

        $service->serviceUsers()
            ->whereIn('external_id', $people->keys()->all())
            ->whereNull('user_id')
            ->where(fn ($query) => $query->whereNull('link_source')->orWhere('link_source', '!=', LinkSource::Manual->value))
            ->get()
            ->each(function (ServiceUser $row) use ($people, &$linked): void {
                $person = $people->get($row->external_id)?->user;

                if ($person !== null) {
                    $this->register->store($row, $person, LinkSource::Auto);
                    $linked++;
                }
            });

        return $linked;
    }
}
