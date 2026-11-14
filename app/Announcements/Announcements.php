<?php

namespace App\Announcements;

use App\Enums\AnnouncementTarget;
use App\Models\Announcement;
use App\Models\Service;
use App\Webhooks\Webhooks;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Changes of announcements as the apps see them (docs/ANNOUNCEMENTS-API.md): which services can
 * see an announcement right now, removals for the services that no longer see it (listed as
 * deleted by the API), and the `announcements.changed` webhook to every service whose list changed.
 *
 * Callers capture visibleServiceIds() before a change and pass it to saved() afterwards (the
 * Filament pages do so in beforeSave/afterSave), or use save() and delete().
 */
class Announcements
{
    public const EVENT = 'announcements.changed';

    public function __construct(private Webhooks $webhooks) {}

    /**
     * Services that see the announcement now: published (not draft, scheduled or expired) and
     * targeted (all services or selected). Read from the database, not from unsaved attributes.
     *
     * @return list<int>
     */
    public function visibleServiceIds(Announcement $announcement, ?CarbonInterface $at = null): array
    {
        $stored = $announcement->exists ? Announcement::query()->whereKey($announcement->getKey())->first() : null;

        if ($stored === null || ! $stored->isPublished($at)) {
            return [];
        }

        $ids = $stored->target === AnnouncementTarget::All
            ? Service::query()->pluck('id')
            : $stored->services()->pluck('services.id');

        return array_values(array_map('intval', $ids->all()));
    }

    /**
     * Saves the attributes and (with target selected) the services, then announces the change.
     *
     * @param  list<int>|null  $serviceIds  null keeps the selected services
     */
    public function save(Announcement $announcement, ?array $serviceIds = null): Announcement
    {
        $created = ! $announcement->exists;
        $before = $this->visibleServiceIds($announcement);

        DB::transaction(function () use ($announcement, $serviceIds): void {
            $announcement->save();

            if ($serviceIds !== null) {
                $announcement->services()->sync($serviceIds);
            }
        });

        $this->saved($announcement, $before, $created ? 'created' : 'updated');

        return $announcement;
    }

    /**
     * After the announcement and its services were saved: marks it as announced if it is published
     * (so announcements:publish does not announce it again), counts the change for the API, stores
     * removals for services that no longer see it and sends the webhook to the affected services.
     *
     * @param  list<int>  $before  visibleServiceIds() before the change
     */
    public function saved(Announcement $announcement, array $before, string $change): void
    {
        $now = now();
        $published = $announcement->publish_at !== null && $announcement->publish_at->lessThanOrEqualTo($now);

        // Also when only the services changed (the pivot does not touch updated_at): the API
        // finds changes by their time.
        $announcement->forceFill([
            'announced_at' => $published ? $now : null,
            'updated_at' => $now,
        ])->saveQuietly();

        $after = $this->visibleServiceIds($announcement);

        $this->recordRemovals($announcement->uuid, array_values(array_diff($before, $after)));
        $this->clearRemovals($announcement->uuid, $after);

        $this->notify($announcement->uuid, $change, [...$before, ...$after]);
    }

    /**
     * Deletes the announcement (and its image); services that saw it get it listed as deleted.
     */
    public function delete(Announcement $announcement): void
    {
        $before = $this->visibleServiceIds($announcement);
        $uuid = $announcement->uuid;

        DB::transaction(function () use ($announcement, $uuid, $before): void {
            $announcement->delete();
            $this->recordRemovals($uuid, $before);
        });

        $this->notify($uuid, 'deleted', $before);
    }

    /**
     * Announces scheduled announcements whose publish_at has passed (announcements:publish).
     *
     * @return int number of announcements announced
     */
    public function publishDue(): int
    {
        $now = now();
        $count = 0;

        $due = Announcement::query()
            ->whereNotNull('publish_at')
            ->where('publish_at', '<=', $now)
            ->where(fn ($query) => $query->whereNull('announced_at')->orWhereColumn('announced_at', '<', 'publish_at'))
            ->orderBy('publish_at')
            ->get();

        foreach ($due as $announcement) {
            // Only the announcement time; updated_at stays (the API counts publish_at as the change).
            Announcement::query()->whereKey($announcement->getKey())->toBase()->update(['announced_at' => $now]);

            $visible = $this->visibleServiceIds($announcement, $now);
            $this->clearRemovals($announcement->uuid, $visible);
            $this->notify($announcement->uuid, 'published', $visible);
            $count++;
        }

        return $count;
    }

    /**
     * @param  list<int>  $serviceIds
     */
    private function recordRemovals(string $uuid, array $serviceIds): void
    {
        if ($serviceIds === []) {
            return;
        }

        $now = now();

        DB::table('announcement_removals')->upsert(
            array_map(fn (int $serviceId): array => ['announcement_uuid' => $uuid, 'service_id' => $serviceId, 'removed_at' => $now], $serviceIds),
            ['announcement_uuid', 'service_id'],
            ['removed_at'],
        );
    }

    /**
     * @param  list<int>  $serviceIds
     */
    private function clearRemovals(string $uuid, array $serviceIds): void
    {
        if ($serviceIds !== []) {
            DB::table('announcement_removals')->where('announcement_uuid', $uuid)->whereIn('service_id', $serviceIds)->delete();
        }
    }

    /**
     * Webhook to the services whose list changed (only those with URL and secret receive it).
     *
     * @param  list<int>  $serviceIds
     */
    private function notify(string $uuid, string $change, array $serviceIds): void
    {
        $serviceIds = array_values(array_unique($serviceIds));

        if ($serviceIds === []) {
            return;
        }

        $this->webhooks->send(self::EVENT, ['announcement' => ['uuid' => $uuid, 'change' => $change]], Service::query()->whereKey($serviceIds)->get());
    }
}
