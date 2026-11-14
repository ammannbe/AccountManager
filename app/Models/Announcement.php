<?php

namespace App\Models;

use App\Enums\AnnouncementChannel;
use App\Enums\AnnouncementStatus;
use App\Enums\AnnouncementTarget;
use App\Enums\AnnouncementType;
use Carbon\CarbonInterface;
use Database\Factories\AnnouncementFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * News for the users of the apps (docs/ANNOUNCEMENTS-API.md): title and Markdown body in de/en,
 * for all services or a selection, shown in the channels chosen per announcement. The status is
 * derived: draft (no publish_at), scheduled, published, expired.
 *
 * @property string $uuid
 * @property array<string, string|null> $title
 * @property array<string, string|null> $body
 * @property AnnouncementType $type
 * @property AnnouncementTarget $target
 * @property list<string> $channels
 * @property Carbon|null $publish_at
 * @property Carbon|null $expires_at
 * @property string|null $link_url
 * @property string|null $image_path
 * @property Carbon|null $announced_at
 * @property Carbon|null $updated_at
 */
class Announcement extends Model
{
    /** @use HasFactory<AnnouncementFactory> */
    use HasFactory, HasUuids;

    public const LOCALES = ['de', 'en'];

    /**
     * Images live on this (private) disk and are served by the announcements.image route.
     */
    public const IMAGE_DISK = 'local';

    protected $fillable = ['title', 'body', 'type', 'target', 'channels', 'publish_at', 'expires_at', 'link_url', 'image_path', 'created_by'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'target' => 'all',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'title' => 'json:unicode',
            'body' => 'json:unicode',
            'type' => AnnouncementType::class,
            'target' => AnnouncementTarget::class,
            'channels' => 'array',
            'publish_at' => 'datetime',
            'expires_at' => 'datetime',
            'announced_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Translations in a fixed order, empty ones as null.
        static::saving(function (Announcement $announcement): void {
            foreach (['title', 'body'] as $field) {
                /** @var array<string, mixed> $values */
                $values = $announcement->getAttribute($field) ?? [];
                $announcement->setAttribute($field, array_combine(self::LOCALES, array_map(
                    fn (string $locale): ?string => filled($values[$locale] ?? null) ? trim((string) $values[$locale]) : null,
                    self::LOCALES,
                )));
            }
        });

        // Replaced and deleted images are removed from the disk.
        static::updated(function (Announcement $announcement): void {
            $old = $announcement->getOriginal('image_path');

            if ($announcement->wasChanged('image_path') && is_string($old) && $old !== '') {
                Storage::disk(self::IMAGE_DISK)->delete($old);
            }
        });

        static::deleted(function (Announcement $announcement): void {
            if ($announcement->image_path !== null && $announcement->image_path !== '') {
                Storage::disk(self::IMAGE_DISK)->delete($announcement->image_path);
            }
        });
    }

    /**
     * Only the uuid column is generated; the primary key stays an auto-increment id.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * The language that must be filled in: the base language of APP_LOCALE if supported, else de.
     */
    public static function primaryLocale(): string
    {
        $base = strtok(str_replace('-', '_', (string) config('app.locale')), '_');

        return in_array($base, self::LOCALES, true) ? $base : 'de';
    }

    /**
     * @return BelongsToMany<Service, $this>
     */
    public function services(): BelongsToMany
    {
        return $this->belongsToMany(Service::class);
    }

    /**
     * @return HasMany<AnnouncementDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(AnnouncementDelivery::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function status(?CarbonInterface $at = null): AnnouncementStatus
    {
        $at ??= now();

        return match (true) {
            $this->publish_at === null => AnnouncementStatus::Draft,
            $this->publish_at->greaterThan($at) => AnnouncementStatus::Scheduled,
            $this->expires_at !== null && $this->expires_at->lessThanOrEqualTo($at) => AnnouncementStatus::Expired,
            default => AnnouncementStatus::Published,
        };
    }

    public function isPublished(?CarbonInterface $at = null): bool
    {
        return $this->status($at) === AnnouncementStatus::Published;
    }

    /**
     * @return list<AnnouncementChannel>
     */
    public function channelEnums(): array
    {
        return array_values(array_filter(array_map(
            fn (string $channel): ?AnnouncementChannel => AnnouncementChannel::tryFrom($channel),
            $this->channels ?? [],
        )));
    }

    public function hasChannel(AnnouncementChannel $channel): bool
    {
        return in_array($channel->value, $this->channels ?? [], true);
    }

    /**
     * Text of a translated field (title, body) in the language, falling back to the other one.
     */
    public function localized(string $field, ?string $locale = null): string
    {
        /** @var array<string, string|null> $values */
        $values = $this->getAttribute($field) ?? [];
        $locale ??= strtok(str_replace('-', '_', app()->getLocale()), '_') ?: self::primaryLocale();

        foreach ([$locale, self::primaryLocale(), ...self::LOCALES] as $candidate) {
            if (filled($values[$candidate] ?? null)) {
                return (string) $values[$candidate];
            }
        }

        return '';
    }

    /**
     * The value of one language only (null if empty), for the API.
     */
    public function translation(string $field, string $locale): ?string
    {
        /** @var array<string, string|null> $values */
        $values = $this->getAttribute($field) ?? [];

        return filled($values[$locale] ?? null) ? trim((string) $values[$locale]) : null;
    }

    /**
     * Markdown to safe HTML: raw HTML in the source is escaped, unsafe links are dropped.
     */
    public static function markdownToHtml(?string $markdown): ?string
    {
        if ($markdown === null || trim($markdown) === '') {
            return null;
        }

        return trim(Str::markdown($markdown, ['html_input' => 'escape', 'allow_unsafe_links' => false]));
    }

    /**
     * Short plain text of the Markdown body (push, banner).
     */
    public static function excerptOf(?string $markdown, int $limit = 160): ?string
    {
        $html = self::markdownToHtml($markdown);

        if ($html === null) {
            return null;
        }

        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        return $text === '' ? null : Str::limit($text, $limit);
    }

    /**
     * Absolute URL of the image (with a version so changed images are not cached), or null.
     */
    public function imageUrl(): ?string
    {
        if ($this->image_path === null || $this->image_path === '') {
            return null;
        }

        return route('announcements.image', ['uuid' => $this->uuid, 'v' => substr(sha1($this->image_path), 0, 10)]);
    }

    /**
     * When the announcement last changed for the apps: the later of updated_at and publish_at, so a
     * scheduled announcement counts as changed when it goes live.
     */
    public function changedAt(): ?Carbon
    {
        $times = array_filter([$this->updated_at, $this->publish_at?->lessThanOrEqualTo(now()) ? $this->publish_at : null]);

        return $times === [] ? null : Carbon::instance(max($times));
    }

    /**
     * @param  Builder<Announcement>  $query
     * @return Builder<Announcement>
     */
    public function scopeStatus(Builder $query, AnnouncementStatus $status, ?CarbonInterface $at = null): Builder
    {
        $at ??= now();

        return match ($status) {
            AnnouncementStatus::Draft => $query->whereNull('announcements.publish_at'),
            AnnouncementStatus::Scheduled => $query->where('announcements.publish_at', '>', $at),
            AnnouncementStatus::Published => $query
                ->where('announcements.publish_at', '<=', $at)
                ->where(fn (Builder $query) => $query->whereNull('announcements.expires_at')->orWhere('announcements.expires_at', '>', $at)),
            AnnouncementStatus::Expired => $query
                ->where('announcements.publish_at', '<=', $at)
                ->where('announcements.expires_at', '<=', $at),
        };
    }

    /**
     * Announcements for the service: target all, or the service is selected.
     *
     * @param  Builder<Announcement>  $query
     * @return Builder<Announcement>
     */
    public function scopeForService(Builder $query, Service $service): Builder
    {
        return $query->where(fn (Builder $query) => $query
            ->where('announcements.target', AnnouncementTarget::All)
            ->orWhereHas('services', fn (Builder $query) => $query->whereKey($service->getKey())));
    }

    public function targets(Service $service): bool
    {
        return $this->target === AnnouncementTarget::All || $this->services()->whereKey($service->getKey())->exists();
    }
}
