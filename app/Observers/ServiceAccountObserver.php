<?php

namespace App\Observers;

use App\Avatars\Avatars;
use App\Connectors\Connectors;
use App\Entitlements\Entitlements;
use App\Jobs\SyncUserGroups;
use App\Models\ServiceAccount;

class ServiceAccountObserver
{
    public function saved(ServiceAccount $account): void
    {
        if ($account->wasChanged('status') || $account->wasRecentlyCreated) {
            SyncUserGroups::dispatch($account->user);
        }

        if ($account->wasChanged(['status', 'is_admin']) || $account->wasRecentlyCreated) {
            app(Entitlements::class)->refresh($account->user, [$account->service]);
        }

        // A new or changed Emby user (provisioned, linked, adopted) gets the person's avatar; queued,
        // never failing the save (Avatars::accountLinked() swallows and reports errors). Only on the
        // change itself: wasRecentlyCreated stays true on the instance for later saves.
        if ($account->external_id !== null && $account->wasChanged('external_id')) {
            app(Avatars::class)->accountLinked($account);
        }
    }

    public function created(ServiceAccount $account): void
    {
        if ($account->external_id !== null) {
            app(Avatars::class)->accountLinked($account);
        }

        app(Connectors::class)->accountCreated($account);
    }

    public function updated(ServiceAccount $account): void
    {
        app(Connectors::class)->accountUpdated($account);
    }

    public function deleted(ServiceAccount $account): void
    {
        SyncUserGroups::dispatch($account->user);
        app(Entitlements::class)->refresh($account->user, [$account->service]);
        app(Connectors::class)->accountDeleted($account);
    }
}
