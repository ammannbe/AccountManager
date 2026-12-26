<?php

namespace App\Models;

use App\Enums\InvitationStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * An invitation by link (App\Accounts\Invitations): created by an admin or moderator, usually without
 * an address. Only the SHA-256 of the 48 character token is stored; the link is shown once. The
 * status is derived (open, expired, redeemed, revoked). Changes go through App\Accounts\Invitations.
 *
 * @property int $id
 * @property string|null $token_hash
 * @property int|null $created_by
 * @property string|null $note
 * @property string|null $first_name
 * @property string|null $last_name
 * @property string|null $email Preset address (lower case): the invitation is bound to it
 * @property string|null $username Preset by an admin
 * @property bool $requires_email Off: redeemed on the join page without an address (all services need none)
 * @property string|null $locale
 * @property Carbon $expires_at
 * @property Carbon|null $completed_at
 * @property int|null $completed_user_id
 * @property Carbon|null $revoked_at
 * @property int|null $revoked_by
 * @property int $confirmation_sent_count
 */
class AccountInvitation extends Model
{
    public const TOKEN_LENGTH = 48;

    /**
     * Nothing is fillable: App\Accounts\Invitations sets every field on purpose.
     *
     * @var list<string>
     */
    protected $guarded = ['*'];

    protected $hidden = ['token_hash'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'confirmation_sent_count' => 0,
        'requires_email' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'completed_at' => 'datetime',
            'revoked_at' => 'datetime',
            'confirmation_sent_count' => 'integer',
            'requires_email' => 'boolean',
        ];
    }

    public static function newToken(): string
    {
        return Str::random(self::TOKEN_LENGTH);
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * An open invitation by its token; null for unknown, expired, revoked and redeemed ones alike.
     */
    public static function findOpenByToken(string $token): ?self
    {
        if (strlen($token) !== self::TOKEN_LENGTH) {
            return null;
        }

        return self::query()->open()->where('token_hash', self::hash($token))->first();
    }

    public function status(): InvitationStatus
    {
        return match (true) {
            $this->completed_at !== null => InvitationStatus::Completed,
            $this->revoked_at !== null => InvitationStatus::Revoked,
            $this->expires_at->isPast() => InvitationStatus::Expired,
            default => InvitationStatus::Open,
        };
    }

    public function isOpen(): bool
    {
        return $this->status() === InvitationStatus::Open;
    }

    /**
     * The invited person confirms an address (double opt-in) unless the invitation was created without
     * and none of its services needs one now (a service switched to requires_email since, or no service
     * left, falls back to the confirmation).
     */
    public function needsEmail(): bool
    {
        return $this->requires_email || $this->services->isEmpty() || $this->services->contains(fn (Service $service): bool => (bool) $service->requires_email);
    }

    public function hasPresetName(): bool
    {
        return filled($this->first_name) && filled($this->last_name);
    }

    public function presetName(): ?string
    {
        $name = trim(($this->first_name ?? '').' '.($this->last_name ?? ''));

        return $name === '' ? null : $name;
    }

    public function url(string $token): string
    {
        return route('invitations.join', ['token' => $token]);
    }

    /**
     * @param  Builder<AccountInvitation>  $query
     * @return Builder<AccountInvitation>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('completed_at')->whereNull('revoked_at')->where('expires_at', '>', now());
    }

    /**
     * @param  Builder<AccountInvitation>  $query
     * @return Builder<AccountInvitation>
     */
    public function scopeStatus(Builder $query, InvitationStatus|string|null $status): Builder
    {
        $status = is_string($status) ? InvitationStatus::tryFrom($status) : $status;

        return match ($status) {
            InvitationStatus::Open => $query->open(),
            InvitationStatus::Expired => $query->whereNull('completed_at')->whereNull('revoked_at')->where('expires_at', '<=', now()),
            InvitationStatus::Completed => $query->whereNotNull('completed_at'),
            InvitationStatus::Revoked => $query->whereNull('completed_at')->whereNotNull('revoked_at'),
            null => $query,
        };
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The person that redeemed it (new or an existing account).
     *
     * @return BelongsTo<User, $this>
     */
    public function completedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function revoker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    /**
     * Services that get an active account automatically.
     *
     * @return BelongsToMany<Service, $this>
     */
    public function services(): BelongsToMany
    {
        return $this->belongsToMany(Service::class, 'account_invitation_service');
    }

    /**
     * Confirmations of the entered address (double opt-in through Registrar::confirm()).
     *
     * @return HasMany<Registration, $this>
     */
    public function registrations(): HasMany
    {
        return $this->hasMany(Registration::class);
    }

    public function pendingRegistration(): ?Registration
    {
        return $this->registrations()->pending()->latest('id')->first();
    }
}
