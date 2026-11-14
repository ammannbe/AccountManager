<?php

namespace App\Http\Controllers\Api;

use App\Enums\AnnouncementChannel;
use App\Enums\AnnouncementStatus;
use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\AnnouncementDelivery;
use App\Models\Service;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Announcements for the calling service (docs/ANNOUNCEMENTS-API.md) and the delivery counts the
 * apps report for the channels they send themselves.
 */
class AnnouncementApiController extends Controller
{
    /**
     * Published announcements of the service; with `since` only those changed since then (change =
     * the later of updated_at and publish_at) plus the uuids the service no longer sees.
     */
    public function index(Request $request): JsonResponse
    {
        $service = $this->service($request);
        $now = CarbonImmutable::now();
        $since = $this->since($request);

        $announcements = Announcement::query()
            ->status(AnnouncementStatus::Published, $now)
            ->forService($service)
            ->when($since, fn ($query, CarbonImmutable $since) => $query->where(fn ($query) => $query
                ->where('announcements.updated_at', '>=', $since)
                ->orWhere('announcements.publish_at', '>=', $since)))
            ->orderBy('publish_at')
            ->orderBy('id')
            ->get();

        $deleted = $since === null ? [] : DB::table('announcement_removals')
            ->where('service_id', $service->id)
            ->where('removed_at', '>=', $since)
            ->whereNotIn('announcement_uuid', $announcements->pluck('uuid'))
            ->orderBy('removed_at')
            ->pluck('announcement_uuid')
            ->all();

        return response()->json([
            'data' => $announcements->map(fn (Announcement $announcement): array => $this->present($announcement))->all(),
            'deleted' => array_values($deleted),
            'server_time' => $this->time($now),
        ]);
    }

    /**
     * Delivery counts of one channel; the same batch again replaces its counts, without batch the
     * counts are added.
     */
    public function deliveries(Request $request, string $uuid): JsonResponse
    {
        $service = $this->service($request);
        $announcement = Announcement::query()->where('uuid', $uuid)->first();

        // Drafts, scheduled announcements and those for other services look like unknown ones.
        if ($announcement === null || ! in_array($announcement->status(), [AnnouncementStatus::Published, AnnouncementStatus::Expired], true) || ! $announcement->targets($service)) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $data = $request->validate([
            'channel' => ['required', 'string', Rule::in([AnnouncementChannel::Email->value, AnnouncementChannel::Push->value])],
            'sent' => ['required', 'integer', 'min:0', 'max:1000000'],
            'failed' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            'batch' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        $channel = AnnouncementChannel::from($data['channel']);

        if (! $announcement->hasChannel($channel)) {
            throw ValidationException::withMessages(['channel' => 'The announcement does not use this channel.']);
        }

        $attributes = ['announcement_id' => $announcement->id, 'service_id' => $service->id, 'channel' => $channel->value];
        $counts = ['sent' => (int) $data['sent'], 'failed' => (int) ($data['failed'] ?? 0)];
        $batch = filled($data['batch'] ?? null) ? trim((string) $data['batch']) : null;

        if ($batch !== null) {
            AnnouncementDelivery::query()->updateOrCreate([...$attributes, 'batch' => $batch], $counts);
        } else {
            AnnouncementDelivery::query()->create([...$attributes, ...$counts]);
        }

        $totals = AnnouncementDelivery::query()->where($attributes)->selectRaw('coalesce(sum(sent), 0) as sent, coalesce(sum(failed), 0) as failed')->first();

        return response()->json(['data' => [
            'channel' => $channel->value,
            'sent' => (int) $totals?->getAttribute('sent'),
            'failed' => (int) $totals?->getAttribute('failed'),
        ]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Announcement $announcement): array
    {
        $locales = Announcement::LOCALES;
        $per = fn (callable $value): array => array_combine($locales, array_map($value, $locales));

        return [
            'uuid' => $announcement->uuid,
            'type' => $announcement->type->value,
            'title' => $per(fn (string $locale): ?string => $announcement->translation('title', $locale)),
            'body' => $per(fn (string $locale): ?string => $announcement->translation('body', $locale)),
            'body_html' => $per(fn (string $locale): ?string => Announcement::markdownToHtml($announcement->translation('body', $locale))),
            'excerpt' => $per(fn (string $locale): ?string => Announcement::excerptOf($announcement->translation('body', $locale))),
            'channels' => array_map(fn (AnnouncementChannel $channel): string => $channel->value, $announcement->channelEnums()),
            'link' => $announcement->link_url,
            'image_url' => $announcement->imageUrl(),
            'publish_at' => $this->time($announcement->publish_at),
            'expires_at' => $this->time($announcement->expires_at),
            'updated_at' => $this->time($announcement->changedAt()),
        ];
    }

    private function time(?DateTimeInterface $time): ?string
    {
        return $time === null ? null : CarbonImmutable::instance($time)->utc()->format('Y-m-d\TH:i:s\Z');
    }

    private function since(Request $request): ?CarbonImmutable
    {
        $since = $request->query('since');

        if (! filled($since)) {
            return null;
        }

        // An unencoded "+01:00" arrives as " 01:00".
        $since = is_string($since) ? (string) preg_replace('/ (\d{2}:?\d{2})$/', '+$1', trim($since)) : '';

        try {
            return CarbonImmutable::parse($since)->setTimezone(config('app.timezone'));
        } catch (Throwable) {
            throw ValidationException::withMessages(['since' => 'The since parameter must be an ISO 8601 date.']);
        }
    }

    private function service(Request $request): Service
    {
        /** @var Service $service */
        $service = $request->attributes->get('service');

        return $service;
    }
}
