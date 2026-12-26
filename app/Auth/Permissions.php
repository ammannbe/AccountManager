<?php

namespace App\Auth;

use App\Enums\ModeratorLevel;
use App\Models\AccountInvitation;
use App\Models\Service;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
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

    /** Create invitations and manage the own ones (level 1; services only with moderators_may_grant). */
    public const INVITE = 'invite';

    /** See the invitations of everybody (level 2; acting on them stays with the creator and the admins). */
    public const VIEW_ALL_INVITATIONS = 'view-all-invitations';

    /** New link, extend, revoke, resend the confirmation of one invitation (admins, or its creator). */
    public const MANAGE_INVITATION = 'manage-invitation';

    /** Offer a service in an invitation (admins all, moderators only moderators_may_grant). */
    public const OFFER_SERVICE = 'offer-service';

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

    /**
     * Upload, remove and redistribute the avatar of a person (level 2, only persons the actor manages;
     * everybody with a login manages the own one in the portal). Taking a picture over from a service
     * and confirming its consent stay with the admins (ADMINISTER).
     */
    public const MANAGE_AVATARS = 'manage-avatars';

    /** @var array<string, ModeratorLevel> minimum moderator level per ability */
    private const LEVELS = [
        self::INVITE => ModeratorLevel::Invite,
        self::VIEW_ALL_INVITATIONS => ModeratorLevel::Manage,
        self::VIEW_PERSONS => ModeratorLevel::Manage,
        self::MANAGE_PERSONS => ModeratorLevel::Manage,
        self::GRANT_ACCESS => ModeratorLevel::Manage,
        self::MANAGE_AVATARS => ModeratorLevel::Manage,
        self::DELETE_PERSONS => ModeratorLevel::Delete,
    ];

    public static function register(): void
    {
        Gate::define(self::ADMINISTER, fn (User $user): bool => (bool) $user->is_admin);
        Gate::define(self::SET_USERNAME, fn (User $user): bool => (bool) $user->is_admin);

        foreach ([self::INVITE, self::VIEW_ALL_INVITATIONS, self::VIEW_PERSONS, self::MANAGE_PERSONS, self::DELETE_PERSONS] as $ability) {
            Gate::define($ability, fn (User $user): bool => self::reaches($user, self::LEVELS[$ability]));
        }

        Gate::define(self::GRANT_ACCESS, fn (User $user, ?Service $service = null): bool => self::canGrant($user, $service));
        Gate::define(self::MANAGE_AVATARS, fn (User $user, ?User $target = null): bool => self::canManageAvatar($user, $target));
        Gate::define(self::MANAGE_INVITATION, fn (User $user, AccountInvitation $invitation): bool => self::canManageInvitation($user, $invitation));
        Gate::define(self::OFFER_SERVICE, fn (User $user, Service $service): bool => self::canOfferService($user, $service));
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
     * Without a person: whether the actor may manage avatars at all (admins, level 2). With one: the
     * same persons as canManage() (never admins, themselves or the same or a higher level for moderators).
     */
    public static function canManageAvatar(?User $actor, ?User $target = null): bool
    {
        if (! self::reaches($actor, ModeratorLevel::Manage)) {
            return false;
        }

        return $target === null || self::canManage($actor, $target);
    }

    /**
     * Admins every invitation, moderators (any level) only the ones they created.
     */
    public static function canManageInvitation(?User $actor, AccountInvitation $invitation): bool
    {
        if ($actor === null || ! self::reaches($actor, ModeratorLevel::Invite)) {
            return false;
        }

        return $actor->is_admin || ($invitation->created_by !== null && $invitation->created_by === $actor->getKey());
    }

    /**
     * Admins and moderators from level 2 see all invitations, level 1 only the own ones.
     */
    public static function canSeeInvitation(?User $actor, AccountInvitation $invitation): bool
    {
        return self::reaches($actor, ModeratorLevel::Manage) || self::canManageInvitation($actor, $invitation);
    }

    /**
     * Services an invitation of the actor may grant: admins all, moderators only the ones an admin
     * released for them (moderators_may_grant), also on level 1.
     */
    public static function canOfferService(?User $actor, Service $service): bool
    {
        if ($actor === null || ! self::reaches($actor, ModeratorLevel::Invite)) {
            return false;
        }

        return $actor->is_admin || $service->moderators_may_grant;
    }

    /**
     * Limits an invitation query to the ones the actor sees (canSeeInvitation()).
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function visibleInvitations(Builder $query, ?User $actor): Builder
    {
        if (self::reaches($actor, ModeratorLevel::Manage)) {
            return $query;
        }

        if ($actor === null || ! self::reaches($actor, ModeratorLevel::Invite)) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('created_by', $actor->getKey());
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
     * The logged in user (null in the console, the queue and inside withoutActor()).
     */
    public static function actor(): ?User
    {
        if (self::$systemDepth > 0) {
            return null;
        }

        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }

    private static int $systemDepth = 0;

    /**
     * Runs a change the system makes on behalf of a public link (e.g. redeeming an invitation) without
     * an actor, also when somebody happens to be logged in in that browser: no staff audit entries and
     * no staff rules for it (the checks happened when the invitation was created).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withoutActor(callable $callback): mixed
    {
        self::$systemDepth++;

        try {
            return $callback();
        } finally {
            self::$systemDepth--;
        }
    }

    /**
     * Server-side check inside actions and handlers (403 when denied); hiding a button is not enough.
     */
    public static function authorize(string $ability, mixed ...$arguments): void
    {
        Gate::authorize($ability, $arguments);
    }
}
