<?php

namespace App\Auth;

use App\Enums\ModeratorLevel;
use App\Models\Service;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * The one place that says what admins and moderators may do. Gate abilities for the panel and the
 * policies (UserPolicy, ServiceUserPolicy, ServiceAccountPolicy); every moderator action asks one of
 * these abilities in the UI and again on the server, and writes an audit entry (App\Audit\Audit).
 *
 * Admins (users.is_admin) may everything; moderators (users.moderator_level) only what their level
 * includes, never roles, the catalog, billing, connectors, announcements, webhooks or settings.
 */
final class Permissions
{
    /** Everything outside the person area: services, plans, invoices, Quitto, connectors, roles, audit log. */
    public const ADMINISTER = 'administer';

    /** Create invitations and manage the own ones (level 1; the invitations follow in a later step). */
    public const INVITE = 'invite';

    /** See persons and the person register (level 2). */
    public const VIEW_PERSONS = 'view-persons';

    /** Create and complete persons, email confirmations, import/assign/detach reported users, CSV (level 2). */
    public const MANAGE_PERSONS = 'manage-persons';

    /** Grant or approve access; moderators only to services with moderators_may_grant (level 2). */
    public const GRANT_ACCESS = 'grant-access';

    /** Delete persons (level 3). */
    public const DELETE_PERSONS = 'delete-persons';

    /** Set or change a username by hand (admins only; moderators only get the generated one). */
    public const SET_USERNAME = 'set-username';

    /** @var array<string, ModeratorLevel> minimum moderator level per ability */
    private const LEVELS = [
        self::INVITE => ModeratorLevel::Invite,
        self::VIEW_PERSONS => ModeratorLevel::Manage,
        self::MANAGE_PERSONS => ModeratorLevel::Manage,
        self::GRANT_ACCESS => ModeratorLevel::Manage,
        self::DELETE_PERSONS => ModeratorLevel::Delete,
    ];

    public static function register(): void
    {
        Gate::define(self::ADMINISTER, fn (User $user): bool => (bool) $user->is_admin);
        Gate::define(self::SET_USERNAME, fn (User $user): bool => (bool) $user->is_admin);

        foreach ([self::INVITE, self::VIEW_PERSONS, self::MANAGE_PERSONS, self::DELETE_PERSONS] as $ability) {
            Gate::define($ability, fn (User $user): bool => self::reaches($user, self::LEVELS[$ability]));
        }

        Gate::define(self::GRANT_ACCESS, fn (User $user, ?Service $service = null): bool => self::canGrant($user, $service));
    }

    /**
     * Abilities with the minimum moderator level (for the docs and the help texts).
     *
     * @return array<string, ModeratorLevel>
     */
    public static function levels(): array
    {
        return self::LEVELS;
    }

    /**
     * The effective moderator level: admins win and have none.
     */
    public static function level(?User $user): ?ModeratorLevel
    {
        return $user === null || $user->is_admin ? null : $user->moderator_level;
    }

    public static function reaches(?User $user, ModeratorLevel $level): bool
    {
        if ($user === null) {
            return false;
        }

        return $user->is_admin || (self::level($user)?->includes($level) ?? false);
    }

    /**
     * Admins and moderators (they may open the panel).
     */
    public static function isStaff(?User $user): bool
    {
        return $user !== null && ($user->is_admin || $user->moderator_level !== null);
    }

    public static function isAdmin(?User $user = null): bool
    {
        $user ??= self::actor();

        return $user !== null && $user->is_admin;
    }

    /**
     * Without a service: whether the user may grant access to any service at all.
     */
    public static function canGrant(?User $user, ?Service $service = null): bool
    {
        if ($user === null) {
            return false;
        }

        if ($user->is_admin) {
            return true;
        }

        if (! self::reaches($user, ModeratorLevel::Manage)) {
            return false;
        }

        return $service === null
            ? Service::query()->where('moderators_may_grant', true)->exists()
            : $service->moderators_may_grant;
    }

    /**
     * Whether the actor may change the person (data, email confirmation, links of its app users,
     * access): admins always, moderators from level 2 only persons below their own level, never
     * admins and never themselves.
     */
    public static function canManage(?User $actor, ?User $target): bool
    {
        if ($actor === null || $target === null) {
            return false;
        }

        if ($actor->is_admin) {
            return true;
        }

        $level = self::level($actor);

        if ($level === null || ! $level->includes(ModeratorLevel::Manage) || $target->is_admin || $actor->is($target)) {
            return false;
        }

        return ($target->moderator_level->value ?? 0) < $level->value;
    }

    /**
     * Admins may delete everybody but the last admin; moderators of level 3 the persons they manage.
     */
    public static function canDelete(?User $actor, ?User $target): bool
    {
        if ($actor === null || $target === null) {
            return false;
        }

        if ($actor->is_admin) {
            return ! self::isLastAdmin($target);
        }

        return self::reaches($actor, ModeratorLevel::Delete) && self::canManage($actor, $target);
    }

    /**
     * Limits a person query to the persons the actor manages (the same rule as canManage()).
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public static function manageable(Builder $query, ?User $actor): Builder
    {
        if ($actor !== null && $actor->is_admin) {
            return $query;
        }

        $level = self::level($actor);

        if ($actor === null || $level === null || ! $level->includes(ModeratorLevel::Manage)) {
            return $query->whereRaw('1 = 0');
        }

        return $query
            ->where('is_admin', false)
            ->whereKeyNot($actor->getKey())
            ->where(fn (Builder $query) => $query->whereNull('moderator_level')->orWhere('moderator_level', '<', $level->value));
    }

    public static function isLastAdmin(User $user): bool
    {
        return $user->is_admin && ! User::query()->where('is_admin', true)->whereKeyNot($user->getKey())->exists();
    }

    /**
     * The logged in user (null in the console and the queue).
     */
    public static function actor(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }

    /**
     * Server-side check inside actions and handlers (403 when denied); hiding a button is not enough.
     */
    public static function authorize(string $ability, mixed ...$arguments): void
    {
        Gate::authorize($ability, $arguments);
    }
}
