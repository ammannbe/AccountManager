<?php

namespace Database\Factories;

use App\Enums\AnnouncementTarget;
use App\Enums\AnnouncementType;
use App\Models\Announcement;
use App\Models\Service;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Created without the Announcements service (no webhooks, no removals), like existing data.
 *
 * @extends Factory<Announcement>
 */
class AnnouncementFactory extends Factory
{
    public function definition(): array
    {
        return [
            'title' => ['de' => 'Neu: Dunkler Modus', 'en' => 'New: dark mode'],
            'body' => ['de' => 'Die App folgt jetzt **dem Gerät**.', 'en' => 'The app now follows **your device**.'],
            'type' => AnnouncementType::Feature,
            'target' => AnnouncementTarget::All,
            'channels' => ['in_app'],
            'publish_at' => now()->subHour(),
            'expires_at' => null,
        ];
    }

    public function draft(): static
    {
        return $this->state(fn (): array => ['publish_at' => null]);
    }

    public function scheduled(?DateTimeInterface $at = null): static
    {
        return $this->state(fn (): array => ['publish_at' => $at ?? now()->addDay()]);
    }

    public function expired(): static
    {
        return $this->state(fn (): array => ['publish_at' => now()->subDays(2), 'expires_at' => now()->subDay()]);
    }

    /**
     * Only for the given services.
     */
    public function forServices(Service ...$services): static
    {
        return $this->state(fn (): array => ['target' => AnnouncementTarget::Selected])
            ->afterCreating(fn (Announcement $announcement) => $announcement->services()->sync(array_map(fn (Service $service) => $service->getKey(), $services)));
    }
}
