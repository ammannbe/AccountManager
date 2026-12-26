<?php

namespace App\Audit;

use App\Auth\Permissions;
use App\Enums\AuditAction;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Writes the audit log of the person area (audit_logs): who (the logged in admin or moderator, null
 * in the console) did what to which person, reported user or access. The context holds ids, counts
 * and old/new values only: never secrets, addresses or mail bodies. audit:prune keeps 24 months.
 */
class Audit
{
    public const RETENTION_MONTHS = 24;

    /**
     * @param  array<string, scalar|null>  $context
     */
    public function record(AuditAction $action, ?Model $subject = null, array $context = []): AuditLog
    {
        return AuditLog::query()->create([
            'actor_id' => Permissions::actor()?->getKey(),
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'context' => $context === [] ? null : $context,
        ]);
    }

    /**
     * For changes the system makes on its own (app syncs, console), with no actor even when someone
     * is logged in.
     *
     * @param  array<string, scalar|null>  $context
     */
    public function recordBySystem(AuditAction $action, ?Model $subject = null, array $context = []): AuditLog
    {
        return AuditLog::query()->create([
            'actor_id' => null,
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'context' => $context === [] ? null : $context,
        ]);
    }

    /**
     * Only for changes an admin or moderator makes in the panel (not self-registrations or logins).
     *
     * @param  array<string, scalar|null>  $context
     */
    public function recordByStaff(AuditAction $action, ?Model $subject = null, array $context = [], ?User $except = null): ?AuditLog
    {
        $actor = Permissions::actor();

        if (! Permissions::isStaff($actor) || ($except !== null && $actor?->is($except))) {
            return null;
        }

        return $this->record($action, $subject, $context);
    }

    public function prune(int $months = self::RETENTION_MONTHS): int
    {
        return AuditLog::query()->where('created_at', '<', now()->subMonths($months))->delete();
    }
}
