<?php

namespace App\Models;

use App\Enums\ConnectorRunStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One distribution of a person's avatar to one target (log of App\Avatars\Avatars, carried out by
 * App\Jobs\SyncAvatar): target `identity` (the identity provider) or `emby` (one Emby account),
 * action `set` (with the avatar version) or `remove`. Never holds the picture itself.
 *
 * @property int $id
 * @property int $user_id
 * @property string $target
 * @property int|null $service_account_id
 * @property string $action
 * @property string|null $avatar_version
 * @property ConnectorRunStatus $status
 * @property int $attempts
 * @property string|null $message
 * @property Carbon|null $finished_at
 */
class AvatarSync extends Model
{
    protected $fillable = ['user_id', 'target', 'service_account_id', 'action', 'avatar_version', 'status', 'attempts', 'message', 'finished_at'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'pending',
        'attempts' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ConnectorRunStatus::class,
            'attempts' => 'integer',
            'finished_at' => 'datetime',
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
     * @return BelongsTo<ServiceAccount, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(ServiceAccount::class, 'service_account_id');
    }
}
