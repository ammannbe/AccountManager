<?php

namespace App\Models;

use App\Enums\AnnouncementChannel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Delivery counts an app reported for one announcement and channel (email, push), optionally per
 * batch of the app.
 *
 * @property int $announcement_id
 * @property int $service_id
 * @property AnnouncementChannel $channel
 * @property string|null $batch
 * @property int $sent
 * @property int $failed
 */
class AnnouncementDelivery extends Model
{
    protected $fillable = ['announcement_id', 'service_id', 'channel', 'batch', 'sent', 'failed'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => AnnouncementChannel::class,
            'sent' => 'integer',
            'failed' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Announcement, $this>
     */
    public function announcement(): BelongsTo
    {
        return $this->belongsTo(Announcement::class);
    }

    /**
     * @return BelongsTo<Service, $this>
     */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }
}
