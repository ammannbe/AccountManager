<?php

namespace App\Avatars;

use App\Connectors\EmbyConnector;
use App\Enums\AccountStatus;
use App\Models\Service;
use App\Models\ServiceAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Takes over the picture an Emby user already has as the avatar of its person (admins only:
 * «Take over avatar from Emby», avatars:import-emby). Only persons without an avatar; the picture
 * goes through the same checks and re-encoding as an upload and is stored WITHOUT consent, so it
 * is not distributed until an admin confirms the consent. Emby is only read.
 */
class EmbyAvatarImport
{
    public const IMPORTED = 'imported';

    public const NONE = 'none';

    public const INVALID = 'invalid';

    public const HAS_AVATAR = 'has_avatar';

    public function __construct(private readonly Avatars $avatars) {}

    /**
     * Accounts of the Emby service whose person has no avatar yet.
     *
     * @return Collection<int, ServiceAccount>
     */
    public function candidates(Service $service): Collection
    {
        return $service->accounts()
            ->with(['service', 'user'])
            ->whereNotNull('external_id')
            ->where('status', '!=', AccountStatus::Requested)
            ->whereHas('user', fn (Builder $user) => $user->whereNull('avatar_path'))
            ->orderBy('id')
            ->get();
    }

    /**
     * @return array{outcome: string, message: string}
     */
    public function import(ServiceAccount $account, bool $dryRun = false): array
    {
        $person = $account->user;

        if ($person->hasAvatar()) {
            return ['outcome' => self::HAS_AVATAR, 'message' => (string) __('The person already has an avatar.')];
        }

        if ($account->service->connector !== EmbyConnector::KEY || $account->external_id === null) {
            return ['outcome' => self::NONE, 'message' => (string) __('No Emby user linked.')];
        }

        $maxBytes = (int) config('avatars.max_upload_kb', 5120) * 1024;
        $bytes = EmbyConnector::client($account->service)->primaryImage($account->external_id, $maxBytes);

        if ($bytes === null) {
            return ['outcome' => self::NONE, 'message' => (string) __('The Emby user has no picture.')];
        }

        try {
            if ($dryRun) {
                AvatarImage::normalize($bytes);

                return ['outcome' => self::IMPORTED, 'message' => (string) __('Would be taken over (consent open).')];
            }

            $this->avatars->storeImported($person, $bytes, $account);
        } catch (InvalidAvatar $invalid) {
            return ['outcome' => self::INVALID, 'message' => $invalid->getMessage()];
        }

        return ['outcome' => self::IMPORTED, 'message' => (string) __('Taken over; it is distributed once an admin confirms the consent.')];
    }
}
