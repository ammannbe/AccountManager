<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A user an app reported (docs/SERVICE-USERS-API.md), whether or not they have an account here.
 * Matched to a local user by `oidc_sub` first, otherwise by the email address (case-insensitive).
 *
 * @property int $service_id
 * @property string $external_id
 * @property string $email
 * @property string|null $name
 * @property string|null $oidc_sub
 * @property Carbon|null $last_login_at
 * @property Carbon|null $external_created_at
 * @property Carbon $synced_at
 * @property int|null $matched_user_id only with the scope withMatchedUser()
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
            'matched_user_id' => 'integer',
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
     * The matching local user; needs the scope withMatchedUser() (adds `matched_user_id`).
     *
     * @return BelongsTo<User, $this>
     */
    public function matchedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'matched_user_id');
    }

    /**
     * Adds `matched_user_id`: the user with the same `oidc_sub`, otherwise with the same email address.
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

        if ($this->oidc_sub !== null && ($user = User::query()->where('oidc_sub', $this->oidc_sub)->first())) {
            return $user;
        }

        return User::query()->whereRaw('lower(email) = ?', [mb_strtolower($this->email)])->orderBy('id')->first();
    }

    /**
     * @return literal-string
     */
    private static function matchedUserIdSql(): string
    {
        return 'coalesce('
            .'(select matched.id from users matched where matched.oidc_sub = service_users.oidc_sub limit 1), '
            .'(select matched.id from users matched where lower(matched.email) = service_users.email order by matched.id limit 1))';
    }
}
