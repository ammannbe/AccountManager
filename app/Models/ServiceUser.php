<?php

namespace App\Models;

use App\Accounts\PersonRegister;
use App\Connectors\ConnectorRegistry;
use App\Enums\LinkSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A user an app reported (docs/SERVICE-USERS-API.md), whether or not they have an account here.
 * Its person (local user): the stored link (`user_id` with `link_source`, set only through
 * App\Accounts\PersonRegister; manual wins, a manual link without user_id means detached),
 * otherwise computed by `oidc_sub` first, then by the email address (case-insensitive). A new
 * `oidc_sub` of a known person drops the stored link (PersonRegister::followIdentity()).
 *
 * @property int $id
 * @property int $service_id
 * @property int|null $user_id stored link, only dropped by the app syncs when they bring a new identity
 * @property LinkSource|null $link_source
 * @property Carbon|null $link_replaced_at when an identity replaced the stored link (hint only)
 * @property string $external_id
 * @property string|null $email Null only from connectors that report none (the apps always send one)
 * @property string|null $name
 * @property string|null $oidc_sub
 * @property Carbon|null $last_login_at
 * @property Carbon|null $external_created_at
 * @property Carbon $synced_at
 * @property int|null $matched_user_id only with the scope withMatchedUser()
 * @property int|null $identity_user_id only with the scope withIdentityUser()
 */
class ServiceUser extends Model
{
    protected $fillable = ['service_id', 'external_id', 'email', 'name', 'oidc_sub', 'last_login_at', 'external_created_at', 'synced_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_login_at' => 'datetime',
            'external_created_at' => 'datetime',
            'synced_at' => 'datetime',
            'link_replaced_at' => 'datetime',
            'matched_user_id' => 'integer',
            'identity_user_id' => 'integer',
            'link_source' => LinkSource::class,
        ];
    }

    /**
     * @return BelongsTo<Service, $this>
     */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    /**
     * The stored link only (see matchedUser() for the effective person).
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Short label for messages: the address, otherwise the name, otherwise the id in the app.
     */
    public function label(): string
    {
        return $this->email ?: ($this->name ?: $this->external_id);
    }

    /**
     * Listed by the connector of the service (e.g. Emby users) instead of reported by an app: such
     * rows are never deleted with app_user.deleted, only through the person's access.
     */
    public function listedByConnector(): bool
    {
        return app(ConnectorRegistry::class)->listsServiceUsers($this->service->connector);
    }

    /**
     * Whether the person is stored (auto or manual, also detached) instead of computed.
     */
    public function hasStoredLink(): bool
    {
        return $this->user_id !== null || $this->link_source === LinkSource::Manual;
    }

    /**
     * The matching local user; needs the scope withMatchedUser() (adds `matched_user_id`).
     *
     * @return BelongsTo<User, $this>
     */
    public function matchedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'matched_user_id');
    }

    /**
     * Adds `matched_user_id`: the stored link, otherwise the user with the same `oidc_sub`, otherwise
     * with the same email address.
     *
     * @param  Builder<ServiceUser>  $query
     * @return Builder<ServiceUser>
     */
    public function scopeWithMatchedUser(Builder $query): Builder
    {
        if ($query->getQuery()->columns === null) {
            $query->select('service_users.*');
        }

        return $query->selectSub(self::matchedUserIdSql(), 'matched_user_id');
    }

    /**
     * Adds `identity_user_id`: the person with the reported `oidc_sub` (for linkHint()).
     *
     * @param  Builder<ServiceUser>  $query
     * @return Builder<ServiceUser>
     */
    public function scopeWithIdentityUser(Builder $query): Builder
    {
        if ($query->getQuery()->columns === null) {
            $query->select('service_users.*');
        }

        return $query->selectSub('select identity.id from users identity where identity.oidc_sub = service_users.oidc_sub limit 1', 'identity_user_id');
    }

    /**
     * Hint for the panel: the identity replaced the stored link (for REPLACED_HINT_DAYS), or the app
     * reports an identity no person has while a stored link decides.
     */
    public function linkHint(): ?string
    {
        if ($this->link_replaced_at !== null && $this->link_replaced_at->greaterThan(now()->subDays(PersonRegister::REPLACED_HINT_DAYS))) {
            return (string) __('Assignment replaced by the identity');
        }

        if ($this->oidc_sub === null || ! $this->hasStoredLink()) {
            return null;
        }

        $known = array_key_exists('identity_user_id', $this->getAttributes())
            ? $this->identity_user_id !== null
            : User::query()->where('oidc_sub', $this->oidc_sub)->exists();

        return $known ? null : (string) __('Identity without person');
    }

    /**
     * Reported users with (true) or without (false) a matching local user.
     *
     * @param  Builder<ServiceUser>  $query
     * @return Builder<ServiceUser>
     */
    public function scopeMatched(Builder $query, bool $matched = true): Builder
    {
        return $query->whereRaw(self::matchedCondition($matched));
    }

    /**
     * Users reported by an app (through the API), not listed by a connector (Emby, Vaultwarden):
     * only these can be linked to the identity provider (oidc_sub).
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function onlyReportedByApp(Builder $query): Builder
    {
        return $query->whereHas('service', fn (Builder $query) => $query->whereNotIn('connector', app(ConnectorRegistry::class)->listingKeys()));
    }

    /**
     * Linked to the identity provider (oidc_sub); null for rows listed by a connector, whose service
     * has no such link.
     */
    public function identityLinked(): ?bool
    {
        return $this->listedByConnector() ? null : $this->oidc_sub !== null;
    }

    /**
     * Reported users whose effective person is the given user.
     *
     * @param  Builder<ServiceUser>  $query
     * @return Builder<ServiceUser>
     */
    public function scopeOfPerson(Builder $query, User|int $user): Builder
    {
        return $query->whereRaw('('.self::matchedUserIdSql().') = ?', [$user instanceof User ? $user->getKey() : $user]);
    }

    /**
     * SQL condition for rows with (true) or without (false) a matching local user.
     *
     * @return literal-string
     */
    public static function matchedCondition(bool $matched = true): string
    {
        return '('.self::matchedUserIdSql().') is '.($matched ? 'not null' : 'null');
    }

    /**
     * The matching local user (one query; for lists use withMatchedUser()).
     */
    public function linkedUser(): ?User
    {
        if (array_key_exists('matched_user_id', $this->getAttributes())) {
            return $this->matched_user_id === null ? null : $this->matchedUser;
        }

        if ($this->hasStoredLink()) {
            return $this->user_id === null ? null : User::query()->find($this->user_id);
        }

        if ($this->oidc_sub !== null && ($user = User::query()->where('oidc_sub', $this->oidc_sub)->first())) {
            return $user;
        }

        if ($this->email === null || trim($this->email) === '') {
            return null;
        }

        return User::query()->whereRaw('lower(email) = ?', [mb_strtolower($this->email)])->orderBy('id')->first();
    }

    /**
     * @return literal-string
     */
    private static function matchedUserIdSql(): string
    {
        // Keep 'manual' in sync with LinkSource::Manual (literal for the raw SQL).
        return 'case when service_users.user_id is not null or service_users.link_source = \'manual\' '
            .'then service_users.user_id else coalesce('
            .'(select matched.id from users matched where matched.oidc_sub = service_users.oidc_sub limit 1), '
            .'(select matched.id from users matched where lower(matched.email) = service_users.email order by matched.id limit 1)) end';
    }
}
