<?php

namespace App\Models;

use App\Accounts\Access;
use App\Audit\Audit;
use App\Enums\AccountStatus;
use App\Enums\AuditAction;
use App\Observers\ServiceAccountObserver;
use Database\Factories\ServiceAccountFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property AccountStatus $status
 * @property bool $is_admin
 * @property string|null $external_id
 * @property string|null $external_username
 * @property array<string, mixed>|null $connector_data
 */
#[ObservedBy(ServiceAccountObserver::class)]
class ServiceAccount extends Model
{
    /** @use HasFactory<ServiceAccountFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_admin' => false,
    ];

    /**
     * Holds e.g. the invitation link of the user.
     *
     * @var list<string>
     */
    protected $hidden = ['connector_data'];

    protected static function booted(): void
    {
        // Every new account (panel, import, registration) goes through the email requirement.
        static::creating(function (ServiceAccount $account): void {
            app(Access::class)->ensureAllowed($account->user, $account->service);
        });

        // Access an admin or moderator adds for someone else (not the own claims in the portal).
        static::created(fn (ServiceAccount $account) => app(Audit::class)->recordByStaff(AuditAction::AccessGranted, $account, [
            'person_id' => $account->user_id,
            'service' => $account->service->key,
            'status' => $account->status->value,
        ], except: $account->user));
    }

    protected $fillable = [
        'user_id',
        'service_id',
        'status',
        'is_admin',
        'external_id',
        'external_username',
        'connector_data',
        'note',
        'approved_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => AccountStatus::class,
            'is_admin' => 'boolean',
            'connector_data' => 'encrypted:array',
            'approved_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Service, $this>
     */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    /**
     * @return HasMany<ConnectorRun, $this>
     */
    public function connectorRuns(): HasMany
    {
        return $this->hasMany(ConnectorRun::class);
    }

    /**
     * The user name in the service for the portal and the panel: the entered or connector-found
     * external_username first, otherwise the person's username for services that use it
     * (Service::usesAccountUsername()). Computed, never stored.
     */
    public function serviceUsername(): ?string
    {
        if (filled($this->external_username)) {
            return $this->external_username;
        }

        return $this->service->usesAccountUsername() && filled($this->user->username) ? $this->user->username : null;
    }

    /**
     * Merges values into the connector data (null removes a key) without saving.
     *
     * @param  array<string, mixed>  $values
     */
    public function mergeConnectorData(array $values): static
    {
        $data = array_merge($this->connector_data ?? [], $values);

        $this->connector_data = array_filter($data, fn (mixed $value): bool => $value !== null) ?: null;

        return $this;
    }

    /**
     * @return HasMany<Suspension, $this>
     */
    public function suspensions(): HasMany
    {
        return $this->hasMany(Suspension::class);
    }
}
