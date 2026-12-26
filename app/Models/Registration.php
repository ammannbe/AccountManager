<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A self-registration for an account, optionally with a service, waiting for the e-mail
 * confirmation (double opt-in). With `user_id` an admin added the address to that person
 * (App\Accounts\PersonEmail); confirming sets it there. With `account_invitation_id` it confirms
 * the address the invited person entered (App\Accounts\Invitations); confirming creates the person
 * with the names and the services of the invitation.
 *
 * @property int|null $user_id
 * @property int|null $account_invitation_id
 * @property string|null $first_name
 * @property string|null $last_name
 * @property string $email
 * @property Carbon $expires_at
 * @property Carbon|null $confirmed_at
 */
class Registration extends Model
{
    public const LIFETIME_DAYS = 7;

    protected $fillable = ['service_id', 'user_id', 'account_invitation_id', 'email', 'name', 'first_name', 'last_name', 'locale', 'token_hash', 'expires_at', 'confirmed_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'confirmed_at' => 'datetime',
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
     * The person an admin added the address to (null for self-registrations).
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The invitation whose address this confirms (null for other registrations).
     *
     * @return BelongsTo<AccountInvitation, $this>
     */
    public function invitation(): BelongsTo
    {
        return $this->belongsTo(AccountInvitation::class, 'account_invitation_id');
    }

    public static function newToken(): string
    {
        return Str::random(48);
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * @param  Builder<Registration>  $query
     * @return Builder<Registration>
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->whereNull('confirmed_at')->where('expires_at', '>', now());
    }
}
