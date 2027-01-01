<?php

namespace App\Models;

use App\Accounts\UsernameGenerator;
use App\Audit\Audit;
use App\Auth\Permissions;
use App\Avatars\Avatars;
use App\Connectors\Connectors;
use App\Entitlements\Entitlements;
use App\Enums\AuditAction;
use App\Enums\AvatarSource;
use App\Enums\LoginState;
use App\Enums\ModeratorLevel;
use App\Enums\SharedContentOnDeletion;
use App\Households\Households;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;

/**
 * @property int|null $quitto_customer_id Customer in Quitto (set only through App\Quitto\QuittoCustomers, not fillable)
 * @property string|null $email Null for listed persons: no login, no identity, no mail (never assume an address)
 * @property ModeratorLevel|null $moderator_level Cumulative moderator level (not fillable; admins have none, App\Auth\Permissions)
 * @property string|null $first_name Optional for existing persons, required in the form for new ones
 * @property string|null $last_name All tokens of the last name ("van der Berg")
 * @property string|null $username "vorname.nachname", lower case, unique; not fillable, only admins override it (UsernameGenerator)
 * @property string|null $avatar_path Re-encoded square JPEG (or PNG when transparent) on the private disk (random name; not fillable, only App\Avatars\Avatars)
 * @property Carbon|null $avatar_updated_at
 * @property Carbon|null $avatar_consent_at When the picture was released for distribution (set on every store; null only on old rows, still distributed)
 * @property AvatarSource|null $avatar_source
 */
#[Fillable(['name', 'first_name', 'last_name', 'email', 'password', 'billing_name', 'billing_street', 'billing_postal_code', 'billing_city', 'billing_country'])]
#[Hidden(['password', 'remember_token', 'avatar_path'])]
class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_admin' => false,
    ];

    /**
     * Where a new username came from, for the audit log (generated, admin, import, csv, backfill);
     * not stored. Set it before save() when the username changes.
     */
    public ?string $usernameSource = null;

    /**
     * Choice of the admin for this deletion (not stored): sent to the apps with user.deleted; null
     * leaves it to each app's setting. Set through deleteWithSharedContent().
     */
    public ?SharedContentOnDeletion $sharedContentOnDeletion = null;

    protected static function booted(): void
    {
        // Admins log in with the address in an emergency (password at /admin/login).
        static::saving(function (User $user): void {
            if ($user->is_admin && ! $user->hasEmail()) {
                throw new \DomainException(__('Admins need an email address.'));
            }

            self::guardRoles($user);
            self::normalizeNames($user);
            self::guardUsername($user);
        });

        static::deleting(function (User $user): void {
            if (Permissions::isLastAdmin($user)) {
                throw new \DomainException(__('The last admin cannot be removed.'));
            }
        });

        // Memberships go before the user, so the apps learn about it and every household keeps an
        // admin; then every app the user had an account in gets user.deleted and the connectors
        // remove the external accounts (the service accounts go by a cascade without events).
        static::deleting(function (User $user): void {
            // Links of reported users fall back to the computed match (the foreign key only nulls user_id).
            ServiceUser::query()->where('user_id', $user->getKey())->update(['user_id' => null, 'link_source' => null]);
            app(Households::class)->forget($user);
            app(Entitlements::class)->userDeleted($user);
            app(Connectors::class)->userDeleting($user);
        });

        // The picture goes with the person (the identity provider and Emby remove their users themselves).
        static::deleted(fn (User $user) => app(Avatars::class)->forget($user));

        // A new identity link makes the user visible to the apps (entitlements carry the sub).
        static::saved(function (User $user): void {
            if ($user->wasChanged('oidc_sub') || ($user->wasRecentlyCreated && $user->oidc_sub !== null)) {
                app(Entitlements::class)->refresh($user);
            }

            // A new identity gets the avatar (a person is never created with one).
            if ($user->wasChanged('oidc_sub') && $user->oidc_sub !== null) {
                app(Avatars::class)->identityLinked($user);
            }

            self::auditRoles($user);
            self::auditNames($user);
        });

        // Persons an admin or moderator creates or deletes (not self-registrations).
        static::created(fn (User $user) => app(Audit::class)->recordByStaff(AuditAction::PersonCreated, $user, ['with_email' => $user->hasEmail()]));
        static::deleted(fn (User $user) => app(Audit::class)->recordByStaff(AuditAction::PersonDeleted, $user, ['name' => $user->name]));
    }

    /**
     * Every role change is logged, also from the console (accounts:make-admin).
     */
    private static function auditRoles(User $user): void
    {
        $created = $user->wasRecentlyCreated;

        if ($user->wasChanged('is_admin') || ($created && $user->is_admin)) {
            app(Audit::class)->record(AuditAction::AdminChanged, $user, ['from' => ! $created && (bool) $user->getOriginal('is_admin'), 'to' => (bool) $user->is_admin]);
        }

        if ($user->wasChanged('moderator_level') || ($created && $user->moderator_level !== null)) {
            $from = $created ? null : $user->getOriginal('moderator_level');
            app(Audit::class)->record(AuditAction::ModeratorLevelChanged, $user, [
                'from' => $from instanceof ModeratorLevel ? $from->value : null,
                'to' => $user->moderator_level?->value,
            ]);
        }
    }

    /**
     * Keeps the display name consistent in one place: with first and last name, `name` is always
     * "first last". A direct change of only `name` (profile, legacy code) wins: the parts follow it
     * when it has exactly two tokens, otherwise they are cleared (the person shows «Name incomplete»).
     */
    private static function normalizeNames(User $user): void
    {
        foreach (['first_name', 'last_name'] as $field) {
            $value = $user->getAttribute($field);
            $value = is_string($value) ? (string) preg_replace('/\s+/u', ' ', trim($value)) : null;
            $user->setAttribute($field, $value === '' ? null : $value);
        }

        $partsChanged = ! $user->exists || $user->isDirty(['first_name', 'last_name']);

        if (! $partsChanged && $user->isDirty('name') && $user->hasCompleteName()) {
            [$first, $last] = UsernameGenerator::split($user->name) ?? [null, null];
            $user->first_name = $first;
            $user->last_name = $last;
        }

        if ($user->hasCompleteName()) {
            $user->name = $user->first_name.' '.$user->last_name;
        }
    }

    /**
     * Only admins (or the console) set or change a username, also with a crafted request; a person a
     * moderator creates gets exactly the generated one.
     */
    private static function guardUsername(User $user): void
    {
        if (! $user->isDirty('username') || ($user->username === null && ! $user->exists)) {
            return;
        }

        $actor = Permissions::actor();

        if ($actor === null || Permissions::isAdmin($actor)) {
            return;
        }

        $generated = app(UsernameGenerator::class)->generate($user->first_name, $user->last_name);

        if ($user->exists || $user->username !== $generated) {
            throw new AuthorizationException(__('Only admins set or change usernames.'));
        }
    }

    /**
     * Username changes are always logged (also the console and the backfill); name changes only by
     * staff (not the person in the profile). No values but the usernames.
     */
    private static function auditNames(User $user): void
    {
        $created = $user->wasRecentlyCreated;

        if ($user->wasChanged('username') || ($created && $user->username !== null)) {
            app(Audit::class)->record(AuditAction::UsernameChanged, $user, [
                'from' => $created ? null : $user->getOriginal('username'),
                'to' => $user->username,
                'source' => $user->usernameSource ?? (Permissions::isAdmin() ? 'admin' : 'generated'),
            ]);
            $user->usernameSource = null;
        }

        $fields = array_values(array_filter(['name', 'first_name', 'last_name'], fn (string $field): bool => $user->wasChanged($field)));

        if (! $created && $fields !== []) {
            app(Audit::class)->recordByStaff(AuditAction::NameChanged, $user, ['fields' => implode(',', $fields)], except: $user);
        }
    }

    /**
     * Stored in lower case, so the unique index is case-insensitive on every database.
     *
     * @return Attribute<string|null, string|null>
     */
    protected function username(): Attribute
    {
        return Attribute::make(set: fn (?string $value): ?string => $value === null || trim($value) === '' ? null : mb_strtolower(trim($value)));
    }

    /**
     * Both first and last name are set (otherwise the panel shows «Name incomplete»).
     */
    public function hasCompleteName(): bool
    {
        return filled($this->first_name) && filled($this->last_name);
    }

    /**
     * Deletes the user and tells the apps what to do with the shared contents (null = app setting).
     */
    public function deleteWithSharedContent(?SharedContentOnDeletion $sharedContent): ?bool
    {
        $this->sharedContentOnDeletion = $sharedContent;

        return $this->delete();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean',
            'moderator_level' => ModeratorLevel::class,
            'quitto_customer_id' => 'integer',
            'avatar_updated_at' => 'datetime',
            'avatar_consent_at' => 'datetime',
            'avatar_source' => AvatarSource::class,
        ];
    }

    public function hasAvatar(): bool
    {
        return $this->avatar_path !== null;
    }

    /**
     * @return HasMany<AvatarSync, $this>
     */
    public function avatarSyncs(): HasMany
    {
        return $this->hasMany(AvatarSync::class);
    }

    /**
     * Roles (is_admin, moderator_level) only change through an admin or the console, never through a
     * moderator, also not with a crafted request; a user is either admin or moderator, moderators
     * need a confirmed address or a login, and the last admin stays.
     */
    private static function guardRoles(User $user): void
    {
        $changed = $user->exists
            ? $user->isDirty(['is_admin', 'moderator_level'])
            : $user->is_admin || $user->moderator_level !== null;

        if (! $changed) {
            return;
        }

        $actor = Permissions::actor();

        if ($actor !== null && ! $actor->is_admin) {
            throw new AuthorizationException(__('Only admins change roles.'));
        }

        if ($user->is_admin && $user->moderator_level !== null) {
            throw new \DomainException(__('A user is either an admin or a moderator.'));
        }

        if ($user->isDirty('moderator_level') && $user->moderator_level !== null && ! $user->canUseEmailServices()) {
            throw new \DomainException(__('Moderators need a confirmed email address or a login.'));
        }

        if ($user->exists && $user->isDirty('is_admin') && ! $user->is_admin && (bool) $user->getOriginal('is_admin')
            && ! self::query()->where('is_admin', true)->whereKeyNot($user->getKey())->exists()) {
            throw new \DomainException(__('The last admin cannot be removed.'));
        }
    }

    public function isModerator(): bool
    {
        return Permissions::level($this) !== null;
    }

    public function hasEmail(): bool
    {
        return $this->email !== null && trim($this->email) !== '';
    }

    /**
     * Name with the address for selections in the panel (persons without one are marked).
     */
    public function adminLabel(): string
    {
        return $this->name.' ('.($this->hasEmail() ? $this->email : (string) __('no email address')).')';
    }

    /**
     * Whether the person may get an account at a service that needs an address: a confirmed address
     * or an identity at the provider (only listed persons and unconfirmed imports may not).
     */
    public function canUseEmailServices(): bool
    {
        return $this->hasEmail() && ($this->email_verified_at !== null || $this->oidc_sub !== null);
    }

    /**
     * Login state for the panel: with an identity (or the local emergency password of an admin),
     * waiting for the confirmation of an address an admin added, or only listed. Lists load
     * `has_pending_email` (UsersTable) instead of one query per row.
     */
    public function loginState(): LoginState
    {
        if ($this->oidc_sub !== null || $this->password !== null) {
            return LoginState::Account;
        }

        $pending = array_key_exists('has_pending_email', $this->getAttributes())
            ? (bool) $this->getAttribute('has_pending_email')
            : $this->pendingEmailRegistration() !== null;

        return $pending ? LoginState::Pending : LoginState::Listed;
    }

    /**
     * The open confirmation of an address an admin added (App\Accounts\PersonEmail).
     */
    public function pendingEmailRegistration(): ?Registration
    {
        return $this->registrations()->pending()->latest('id')->first();
    }

    /**
     * Confirmations of addresses an admin added to this person.
     *
     * @return HasMany<Registration, $this>
     */
    public function registrations(): HasMany
    {
        return $this->hasMany(Registration::class);
    }

    /**
     * Persons without an address get no mail (the channel is also skipped in AppServiceProvider).
     */
    public function routeNotificationForMail(): ?string
    {
        return $this->hasEmail() ? $this->email : null;
    }

    /**
     * @return HasMany<ServiceAccount, $this>
     */
    public function serviceAccounts(): HasMany
    {
        return $this->hasMany(ServiceAccount::class);
    }

    /**
     * Reported users stored as linked to this person (the effective list: ServiceUser::ofPerson()).
     *
     * @return HasMany<ServiceUser, $this>
     */
    public function serviceUsers(): HasMany
    {
        return $this->hasMany(ServiceUser::class);
    }

    /**
     * @return HasMany<Subscription, $this>
     */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /**
     * @return HasMany<FeatureGrant, $this>
     */
    public function featureGrants(): HasMany
    {
        return $this->hasMany(FeatureGrant::class);
    }

    /**
     * @return HasMany<Suspension, $this>
     */
    public function suspensions(): HasMany
    {
        return $this->hasMany(Suspension::class);
    }

    /**
     * @return HasMany<Invoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /**
     * Local copies of the user's invoices in Quitto (docs/QUITTO.md).
     *
     * @return HasMany<QuittoInvoice, $this>
     */
    public function quittoInvoices(): HasMany
    {
        return $this->hasMany(QuittoInvoice::class);
    }

    /**
     * Recipient of an invoice: billing name (or the name), the structured address and the email.
     *
     * @return array{name: string, street: ?string, postal_code: ?string, city: ?string, country: ?string, email: ?string}
     */
    public function billingRecipient(): array
    {
        return [
            'name' => $this->billing_name ?: $this->name,
            'street' => $this->billing_street ?: null,
            'postal_code' => $this->billing_postal_code ?: null,
            'city' => $this->billing_city ?: null,
            'country' => $this->billing_country ?: null,
            'email' => $this->email,
        ];
    }

    /**
     * @return BelongsToMany<Household, $this, HouseholdMember, 'membership'>
     */
    public function households(): BelongsToMany
    {
        return $this->belongsToMany(Household::class, 'household_members')
            ->using(HouseholdMember::class)
            ->as('membership')
            ->withPivot(['id', 'role', 'joined_at']);
    }

    /**
     * @return HasMany<HouseholdMember, $this>
     */
    public function householdMemberships(): HasMany
    {
        return $this->hasMany(HouseholdMember::class);
    }

    /**
     * Groups of the identity provider the user should be in: per active service account its access
     * group, the admin group for admins and the groups of the effective features.
     *
     * @return list<string>
     */
    public function desiredGroups(): array
    {
        return app(Entitlements::class)->groups($this);
    }

    /**
     * Accounts without password (created or linked by the OIDC login) return an empty string: Laravel's
     * SessionGuard refuses remember-me cookies of users whose password is not a string, so they were
     * signed out whenever the session expired. Their cookies carry the hash of an empty password
     * already, and Hash::check() never accepts an empty hash, so this does not allow a login without password.
     */
    public function getAuthPassword(): string
    {
        return $this->password ?? '';
    }

    /**
     * Admins and moderators of any level; moderators log in through the identity provider like the
     * admins and need a confirmed address or a login (the panel shows only what their level may use).
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return (bool) $this->is_admin || ($this->moderator_level !== null && $this->canUseEmailServices());
    }
}
