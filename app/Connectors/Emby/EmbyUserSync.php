<?php

namespace App\Connectors\Emby;

use App\Accounts\PersonRegister;
use App\Enums\LinkSource;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\ServiceUser;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Lists the users of an Emby server in «Users per service» (service_users), like the apps report
 * theirs: external_id = Emby id, name = Emby name, no email and no oidc_sub, last login and creation
 * from Emby. Rows of users deleted in Emby go. Not listed: the template user and the names in the
 * service setting hidden_users. A row of an Emby user an access points to (external_id) is linked
 * to that person (auto) unless it has a stored link already; everything else is assigned or
 * imported with the person register like any reported user.
 */
class EmbyUserSync
{
    public function __construct(private readonly PersonRegister $register) {}

    /**
     * @return array{listed: int, removed: int, linked: int}
     */
    public function sync(Service $service, EmbyClient $client): array
    {
        $hidden = $this->hidden($service);
        $seen = [];

        foreach ($client->users() as $user) {
            $id = (string) $user['Id'];
            $name = trim((string) ($user['Name'] ?? ''));

            if (in_array($id, $hidden['ids'], true) || in_array(mb_strtolower($name), $hidden['names'], true)) {
                continue;
            }

            // Only the fields Emby owns: the person register's link stays.
            ServiceUser::query()->updateOrCreate(
                ['service_id' => $service->id, 'external_id' => $id],
                [
                    'name' => $name !== '' ? $name : null,
                    'email' => null,
                    'oidc_sub' => null,
                    'last_login_at' => $this->date($user['LastLoginDate'] ?? null),
                    'external_created_at' => $this->date($user['DateCreated'] ?? null),
                    'synced_at' => now(),
                ],
            );
            $seen[] = $id;
        }

        // Deleted in Emby (or hidden by now): the row goes, the person stays.
        $removed = $service->serviceUsers()->whereNotIn('external_id', $seen)->delete();

        return ['listed' => count($seen), 'removed' => (int) $removed, 'linked' => $this->linkAccounts($service)];
    }

    /**
     * Rows of Emby users that belong to an access of the service get its person (auto).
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

    /**
     * The template user (configured id or name, and the id of the snapshot) and hidden_users.
     *
     * @return array{ids: list<string>, names: list<string>}
     */
    private function hidden(Service $service): array
    {
        $template = trim((string) $service->connectorSetting('template_user', ''));
        $snapshot = EmbyTemplate::stored($service);
        $names = array_map(fn (mixed $name): string => mb_strtolower(trim((string) $name)), (array) $service->connectorSetting('hidden_users', []));

        return [
            'ids' => array_values(array_filter([$template, $snapshot['source_id'] ?? ''], fn (string $id): bool => $id !== '')),
            'names' => array_values(array_filter([...$names, mb_strtolower($template), mb_strtolower($snapshot['source_name'] ?? '')], fn (string $name): bool => $name !== '')),
        ];
    }

    private function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            $date = Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }

        // Emby reports "never" as 0001-01-01.
        return $date->year < 1971 ? null : $date;
    }
}
