<?php

namespace App\Accounts;

use App\Models\AccountInvitation;
use App\Models\Registration;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * invitations:prune (daily, KONZEPT «Einladungen»): unredeemed invitations go after the grace period,
 * redeemed ones stay as a log.
 */
class PruneInvitations
{
    /**
     * Deletes invitations that were not redeemed once they are expired or revoked
     * for longer than the grace period (with their pending registrations), and clears the token hash
     * of redeemed ones after a year. Never touches persons, identities or service accounts.
     *
     * @return array{deleted: int, cleared: int}
     */
    public function __invoke(): array
    {
        $cutoff = now()->subDays(max(0, (int) config('invitations.prune_grace_days', 14)));
        $deleted = 0;

        AccountInvitation::query()
            ->whereNull('completed_at')
            ->where(fn ($query) => $query->where('expires_at', '<', $cutoff)->orWhere('revoked_at', '<', $cutoff))
            ->chunkById(200, function (Collection $invitations) use (&$deleted): void {
                DB::transaction(function () use ($invitations, &$deleted): void {
                    $ids = $invitations->modelKeys();
                    Registration::query()->whereIn('account_invitation_id', $ids)->whereNull('confirmed_at')->delete();
                    // Confirmed rows (should not exist without completed_at) only lose the reference.
                    Registration::query()->whereIn('account_invitation_id', $ids)->update(['account_invitation_id' => null]);
                    DB::table('account_invitation_service')->whereIn('account_invitation_id', $ids)->delete();
                    $deleted += AccountInvitation::query()->whereKey($ids)->whereNull('completed_at')->delete();
                });
            });

        $cleared = AccountInvitation::query()
            ->whereNotNull('completed_at')
            ->whereNotNull('token_hash')
            ->where('completed_at', '<', now()->subDays((int) config('invitations.completed_retention_days', 365)))
            ->update(['token_hash' => null]);

        return ['deleted' => $deleted, 'cleared' => $cleared];
    }
}
