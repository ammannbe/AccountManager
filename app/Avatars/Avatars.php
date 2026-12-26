<?php

namespace App\Avatars;

use App\Audit\Audit;
use App\Connectors\ConnectorResult;
use App\Connectors\EmbyConnector;
use App\Enums\AccountStatus;
use App\Enums\AuditAction;
use App\Enums\AvatarSource;
use App\Enums\ConnectorRunStatus;
use App\Identity\IdentityProvider;
use App\Jobs\SyncAvatar;
use App\Models\AvatarSync;
use App\Models\ServiceAccount;
use App\Models\User;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The avatar of a person: one re-encoded square JPEG on the private disk (users.avatar_path with a
 * random name), set by the person (portal, consent checkbox), by staff (panel, with the person's
 * consent) or taken over from Emby (consent open). Pictures with consent are distributed to the
 * identity provider (Pocket ID profile picture → `picture` claim for the OIDC apps) and to the
 * person's Emby users through queued SyncAvatar jobs logged in avatar_syncs; removing the avatar
 * removes it there too. Audit entries name the source and the targets, never the picture or a file name.
 */
class Avatars
{
    public const TARGET_IDENTITY = 'identity';

    public const TARGET_EMBY = 'emby';

    public const SET = 'set';

    public const REMOVE = 'remove';

    public function __construct(private readonly Audit $audit) {}

    /**
     * Validates and re-encodes the picture and stores it as the avatar; with consent it is distributed.
     *
     * @throws InvalidAvatar
     */
    public function store(User $person, string $bytes, AvatarSource $source, bool $consent): void
    {
        $jpeg = AvatarImage::normalize($bytes);

        $this->put($person, $jpeg, $source, $consent ? now() : null);

        $this->audit->record(AuditAction::AvatarSet, $person, ['source' => $source->value, 'consent' => $consent]);

        if ($consent) {
            $this->distribute($person);
        }
    }

    /**
     * A picture taken over from a service: stored without consent and not distributed until an
     * admin confirms the consent (confirmConsent()).
     *
     * @throws InvalidAvatar
     */
    public function storeImported(User $person, string $bytes, ServiceAccount $from): void
    {
        $jpeg = AvatarImage::normalize($bytes);

        $this->put($person, $jpeg, AvatarSource::Emby, null);

        $this->audit->record(AuditAction::AvatarImported, $person, ['service_id' => $from->service_id, 'service_account_id' => $from->id]);
    }

    public function confirmConsent(User $person): void
    {
        if (! $person->hasAvatar() || $person->avatar_consent_at !== null) {
            return;
        }

        $person->forceFill(['avatar_consent_at' => now()])->save();
        $this->audit->record(AuditAction::AvatarConsentConfirmed, $person, ['source' => $person->avatar_source?->value]);

        $this->distribute($person);
    }

    /**
     * Deletes the avatar; where it was distributed it is removed as well.
     */
    public function remove(User $person): void
    {
        if (! $person->hasAvatar()) {
            return;
        }

        $path = (string) $person->avatar_path;
        $distributed = $person->avatar_consent_at !== null;
        $source = $person->avatar_source?->value;

        $person->forceFill(['avatar_path' => null, 'avatar_updated_at' => null, 'avatar_consent_at' => null, 'avatar_source' => null])->save();
        $this->disk()->delete($path);

        $this->audit->record(AuditAction::AvatarRemoved, $person, ['source' => $source]);

        if ($distributed) {
            foreach ($this->targets($person) as $target) {
                $this->dispatch($person, $target['target'], $target['account'], self::REMOVE);
            }
        }
    }

    /**
     * Only the file (when the person is deleted; the targets remove their users themselves).
     */
    public function forget(User $person): void
    {
        if ($person->avatar_path !== null) {
            $this->disk()->delete($person->avatar_path);
        }
    }

    /**
     * Sends the current avatar to every target (upload, consent, «Redistribute avatars»).
     *
     * @return int Number of queued syncs
     */
    public function distribute(User $person): int
    {
        if (! $this->distributable($person)) {
            return 0;
        }

        $count = 0;

        foreach ($this->targets($person) as $target) {
            $this->dispatch($person, $target['target'], $target['account'], self::SET);
            $count++;
        }

        return $count;
    }

    /**
     * What a catch-up (avatars:sync) would send: per target the action that is still due. A target
     * that already got the current version (or has it queued) is not due unless forced; after a
     * removal only targets whose removal did not go through are due.
     *
     * @return list<array{target: string, account: ServiceAccount|null, label: string, action: string}>
     */
    public function due(User $person, bool $force = false): array
    {
        $version = $this->version($person);
        $wanted = $this->distributable($person) ? self::SET : self::REMOVE;
        $due = [];

        foreach ($this->targets($person) as $target) {
            $last = AvatarSync::query()
                ->where('user_id', $person->id)
                ->where('target', $target['target'])
                ->where('service_account_id', $target['account']?->id)
                ->latest('id')
                ->first();

            $settled = [ConnectorRunStatus::Succeeded, ConnectorRunStatus::Pending];

            $isDue = $wanted === self::SET
                ? $force || $last === null || $last->action !== self::SET || $last->avatar_version !== $version || ! in_array($last->status, $settled, true)
                : $last !== null && ! ($last->action === self::REMOVE && in_array($last->status, [...$settled, ConnectorRunStatus::Skipped], true));

            if ($isDue) {
                $due[] = $target + ['action' => $wanted];
            }
        }

        return $due;
    }

    /**
     * Queues the due syncs of due().
     *
     * @param  list<array{target: string, account: ServiceAccount|null, label: string, action: string}>  $due
     */
    public function dispatchDue(User $person, array $due): void
    {
        foreach ($due as $target) {
            $this->dispatch($person, $target['target'], $target['account'], $target['action']);
        }
    }

    /**
     * From the ServiceAccountObserver: an Emby account got its Emby user (created by provisioning, or
     * linked by an admin or an adoption). The avatar is just a picture: it does not make the user owned.
     * Never throws (provisioning must not fail because of the picture).
     */
    public function accountLinked(ServiceAccount $account): void
    {
        try {
            $person = $account->user;

            if ($person === null || ! $this->distributable($person) || ! $this->isEmbyTarget($account)) {
                return;
            }

            $this->dispatch($person, self::TARGET_EMBY, $account, self::SET);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * From User::saved: the person got an identity at the provider. Never throws.
     */
    public function identityLinked(User $person): void
    {
        try {
            if ($this->distributable($person) && $this->identityTarget($person)) {
                $this->dispatch($person, self::TARGET_IDENTITY, null, self::SET);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Carries out one sync (from SyncAvatar). Exceptions bubble up for the retries.
     */
    public function execute(AvatarSync $sync): ConnectorResult
    {
        if (in_array($sync->status, [ConnectorRunStatus::Succeeded, ConnectorRunStatus::Skipped], true)) {
            return new ConnectorResult($sync->status, (string) $sync->message);
        }

        $sync->increment('attempts');
        $person = $sync->user;

        $result = $person === null ? ConnectorResult::skipped('The person does not exist anymore.') : $this->carryOut($sync, $person);

        $sync->update(['status' => $result->status, 'message' => Str::limit($result->message, 1000), 'finished_at' => now()]);

        if ($person !== null && $result->status === ConnectorRunStatus::Succeeded) {
            $this->audit->recordBySystem(AuditAction::AvatarSynced, $person, [
                'target' => $sync->target,
                'service_account_id' => $sync->service_account_id,
                'action' => $sync->action,
            ]);
        }

        return $result;
    }

    public function failed(AvatarSync $sync, ?Throwable $exception): void
    {
        $sync->update([
            'status' => ConnectorRunStatus::Failed,
            'message' => $exception ? Str::limit($exception->getMessage(), 1000) : $sync->message,
            'finished_at' => now(),
        ]);
    }

    /**
     * The targets of a person: the identity provider (managed, with an identity) and every Emby
     * account with an Emby user (created, linked or adopted; not requested, not removed).
     *
     * @return list<array{target: string, account: ServiceAccount|null, label: string}>
     */
    public function targets(User $person): array
    {
        $targets = [];

        if ($this->identityTarget($person)) {
            $targets[] = ['target' => self::TARGET_IDENTITY, 'account' => null, 'label' => (string) __('Login provider')];
        }

        $accounts = $person->serviceAccounts()->with('service')->whereNotNull('external_id')->orderBy('id')->get();

        foreach ($accounts as $account) {
            if ($this->isEmbyTarget($account)) {
                $targets[] = ['target' => self::TARGET_EMBY, 'account' => $account, 'label' => $account->service->name];
            }
        }

        return $targets;
    }

    /**
     * One line for the person page: source, open consent and the latest result per target.
     */
    public function summary(User $person): ?string
    {
        $parts = [];

        if ($person->hasAvatar()) {
            $parts[] = (string) __('Avatar: :source', ['source' => $person->avatar_source?->getLabel() ?? '–']);

            if ($person->avatar_consent_at === null) {
                $parts[] = (string) __('consent open (not distributed)');
            }
        }

        foreach ($this->targets($person) as $target) {
            $last = AvatarSync::query()
                ->where('user_id', $person->id)
                ->where('target', $target['target'])
                ->where('service_account_id', $target['account']?->id)
                ->latest('id')
                ->first();

            if ($last !== null) {
                $parts[] = $target['label'].': '.$last->status->getLabel();
            }
        }

        return $parts === [] ? null : implode(' · ', $parts);
    }

    public function distributable(User $person): bool
    {
        return $person->hasAvatar() && $person->avatar_consent_at !== null;
    }

    /**
     * The stored JPEG, null without an avatar (or when the file is gone).
     */
    public function contents(User $person): ?string
    {
        if ($person->avatar_path === null) {
            return null;
        }

        return $this->disk()->get($person->avatar_path);
    }

    /**
     * Changes with every new picture (the random file name), so URLs with it can be cached for good.
     */
    public function version(User $person): ?string
    {
        return $person->avatar_path === null ? null : pathinfo($person->avatar_path, PATHINFO_FILENAME);
    }

    public function url(User $person): ?string
    {
        return $person->hasAvatar() ? route('avatars.show', ['user' => $person->id, 'v' => $this->version($person)]) : null;
    }

    /**
     * A neutral placeholder with the initials (data URI, nothing to fetch), e.g. for the panel.
     */
    public static function placeholder(User $person): string
    {
        $initials = e(self::initials((string) $person->name));
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><rect width="64" height="64" fill="#e7e5e4"/>'
            .'<text x="32" y="32" dy=".35em" text-anchor="middle" font-family="system-ui,sans-serif" font-size="26" font-weight="600" fill="#57534e">'.$initials.'</text></svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    public static function initials(string $name): string
    {
        $words = preg_split('/[\s.\-_]+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $letters = array_map(fn (string $word): string => mb_strtoupper(mb_substr($word, 0, 1)), array_slice($words, 0, 2));

        return $letters === [] ? '?' : implode('', $letters);
    }

    public function disk(): Filesystem
    {
        return Storage::disk((string) config('avatars.disk', 'local'));
    }

    private function put(User $person, string $jpeg, AvatarSource $source, ?Carbon $consentAt): void
    {
        $old = $person->avatar_path;
        $path = trim((string) config('avatars.directory', 'avatars'), '/').'/'.Str::lower((string) Str::ulid()).'.jpg';

        if (! $this->disk()->put($path, $jpeg)) {
            throw new RuntimeException('The avatar could not be stored.');
        }

        $person->forceFill([
            'avatar_path' => $path,
            'avatar_updated_at' => now(),
            'avatar_consent_at' => $consentAt,
            'avatar_source' => $source,
        ])->save();

        if ($old !== null && $old !== $path) {
            $this->disk()->delete($old);
        }
    }

    private function dispatch(User $person, string $target, ?ServiceAccount $account, string $action): AvatarSync
    {
        $sync = AvatarSync::query()->create([
            'user_id' => $person->id,
            'target' => $target,
            'service_account_id' => $account?->id,
            'action' => $action,
            'avatar_version' => $action === self::SET ? $this->version($person) : null,
        ]);

        try {
            SyncAvatar::dispatch($sync);
        } catch (Throwable $exception) {
            // With the sync queue a failure surfaces here; the row is failed and the caller goes on.
            report($exception);
        }

        return $sync;
    }

    private function identityTarget(User $person): bool
    {
        return $person->oidc_sub !== null && app(IdentityProvider::class)->manages();
    }

    private function isEmbyTarget(ServiceAccount $account): bool
    {
        return $account->external_id !== null
            && $account->status !== AccountStatus::Requested
            && $account->service->connector === EmbyConnector::KEY
            && ($account->connector_data['state'] ?? null) !== EmbyConnector::REMOVED;
    }

    private function carryOut(AvatarSync $sync, User $person): ConnectorResult
    {
        if ($sync->action === self::SET) {
            if (! $this->distributable($person)) {
                return ConnectorResult::skipped('The person has no avatar with consent anymore.');
            }

            if ($sync->avatar_version !== $this->version($person)) {
                return ConnectorResult::skipped('Replaced by a newer picture.');
            }
        } elseif ($this->distributable($person)) {
            return ConnectorResult::skipped('A new picture was set in the meantime.');
        }

        return $sync->target === self::TARGET_IDENTITY ? $this->toIdentity($sync, $person) : $this->toEmby($sync);
    }

    private function toIdentity(AvatarSync $sync, User $person): ConnectorResult
    {
        $provider = app(IdentityProvider::class);

        if ($person->oidc_sub === null || ! $provider->manages()) {
            return ConnectorResult::skipped('No identity at a managed provider.');
        }

        if ($sync->action === self::REMOVE) {
            $provider->removeProfilePicture($person->oidc_sub);

            return ConnectorResult::done('Removed the profile picture at the login provider.');
        }

        $jpeg = $this->contents($person) ?? throw new RuntimeException('The avatar file is missing.');
        $provider->setProfilePicture($person->oidc_sub, $jpeg);

        return ConnectorResult::done('Set the profile picture at the login provider.');
    }

    private function toEmby(AvatarSync $sync): ConnectorResult
    {
        $account = $sync->account()->with(['service', 'user'])->first();

        if ($account === null || ! $this->isEmbyTarget($account)) {
            return ConnectorResult::skipped('The Emby account has no Emby user (anymore).');
        }

        $client = EmbyConnector::client($account->service);
        $id = (string) $account->external_id;

        if ($sync->action === self::REMOVE) {
            return $client->deletePrimaryImage($id)
                ? ConnectorResult::done("Removed the picture of Emby user {$id}.")
                : ConnectorResult::done("Emby user {$id} had no picture.");
        }

        $person = $account->user;
        $jpeg = $this->contents($person) ?? throw new RuntimeException('The avatar file is missing.');
        $client->setPrimaryImage($id, $jpeg);

        return ConnectorResult::done("Set the picture of Emby user {$id}.");
    }
}
