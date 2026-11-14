<?php

namespace Tests\Feature;

use App\Announcements\Announcements;
use App\Enums\AnnouncementTarget;
use App\Enums\AnnouncementType;
use App\Enums\WebhookStatus;
use App\Models\Announcement;
use App\Models\Service;
use App\Models\WebhookDelivery;
use App\Webhooks\WebhookSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

class AnnouncementWebhookTest extends TestCase
{
    use RefreshDatabase;

    private Service $shopping;

    private Service $recipes;

    private Service $silent;

    private string $shoppingSecret;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Notification::fake();
        $this->travelTo(Carbon::parse('2026-11-14 10:00:00'));
        $this->shopping = Service::factory()->create(['key' => 'shoppinglist', 'webhook_url' => 'https://shopping.example.com/api/account-manager/webhook']);
        $this->recipes = Service::factory()->create(['key' => 'recipes', 'webhook_url' => 'https://recipes.example.com/api/account-manager/webhook']);
        // No webhook URL: polls only.
        $this->silent = Service::factory()->create(['key' => 'chores']);
        $this->shoppingSecret = $this->shopping->rotateSecret();
        $this->recipes->rotateSecret();
        $this->silent->rotateSecret();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<Service>|null  $services
     */
    private function announce(array $attributes = [], ?array $services = null): Announcement
    {
        return app(Announcements::class)->save(new Announcement([
            'title' => ['de' => 'Neu', 'en' => 'New'],
            'body' => ['de' => 'Text', 'en' => 'Text'],
            'type' => AnnouncementType::Info,
            'channels' => ['in_app'],
            'publish_at' => now(),
            ...($services !== null ? ['target' => AnnouncementTarget::Selected] : []),
            ...$attributes,
        ]), $services === null ? null : array_map(fn (Service $service): int => $service->id, $services));
    }

    /**
     * @return array<string, string> service key => change of the announcements.changed events
     */
    private function events(): array
    {
        return WebhookDelivery::query()->with('service')->where('event', 'announcements.changed')->orderBy('id')->get()
            ->mapWithKeys(fn (WebhookDelivery $delivery): array => [$delivery->service->key => json_decode($delivery->payload, true)['data']['announcement']['change']])
            ->all();
    }

    private function publish(): PendingCommand
    {
        $command = $this->artisan('announcements:publish');
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }

    public function test_a_published_announcement_is_sent_signed_to_the_services_with_a_webhook(): void
    {
        $announcement = $this->announce();

        $this->assertSame(['shoppinglist' => 'created', 'recipes' => 'created'], $this->events());
        $this->assertSame(2, WebhookDelivery::query()->where('status', WebhookStatus::Delivered)->count());

        Http::assertSent(function (Request $request) use ($announcement): bool {
            if ($request->url() !== 'https://shopping.example.com/api/account-manager/webhook') {
                return false;
            }

            $body = json_decode($request->body(), true);

            return $request->header(WebhookSignature::EVENT_HEADER)[0] === 'announcements.changed'
                && $body['data'] === ['announcement' => ['uuid' => $announcement->uuid, 'change' => 'created']]
                && WebhookSignature::verify($this->shoppingSecret, $request->header(WebhookSignature::TIMESTAMP_HEADER)[0], $request->body(), $request->header(WebhookSignature::SIGNATURE_HEADER)[0]);
        });
    }

    public function test_only_affected_services_get_the_event(): void
    {
        $announcement = $this->announce([], [$this->recipes]);
        $this->assertSame(['recipes' => 'created'], $this->events());

        // Moved to the other service: both lists changed.
        WebhookDelivery::query()->delete();
        app(Announcements::class)->save($announcement, [$this->shopping->id]);
        $this->assertEqualsCanonicalizing(['recipes' => 'updated', 'shoppinglist' => 'updated'], $this->events());

        // Drafts and scheduled announcements change nothing the apps see.
        WebhookDelivery::query()->delete();
        $draft = $this->announce(['publish_at' => null]);
        app(Announcements::class)->save($draft->fill(['title' => ['de' => 'Entwurf', 'en' => 'Draft']]));
        $this->announce(['publish_at' => now()->addHour()]);
        $this->assertSame([], $this->events());

        app(Announcements::class)->delete($announcement);
        $this->assertSame(['shoppinglist' => 'deleted'], $this->events());
        app(Announcements::class)->delete($draft);
        $this->assertSame(1, WebhookDelivery::query()->count());
    }

    public function test_scheduled_announcements_are_announced_once_when_they_go_live(): void
    {
        $announcement = $this->announce(['publish_at' => now()->addMinutes(10)]);

        $this->publish()->expectsOutputToContain('Announced 0')->assertSuccessful();
        $this->assertSame([], $this->events());

        $this->travel(10)->minutes();
        $this->publish()->expectsOutputToContain('Announced 1')->assertSuccessful();
        $this->assertSame(['shoppinglist' => 'published', 'recipes' => 'published'], $this->events());
        $this->assertTrue($announcement->refresh()->announced_at?->equalTo(now()));
        // updated_at stays, the API counts publish_at as the change.
        $this->assertTrue($announcement->updated_at?->equalTo(now()->subMinutes(10)));

        $this->publish()->expectsOutputToContain('Announced 0');
        $this->assertCount(2, WebhookDelivery::query()->get());
    }

    public function test_a_published_announcement_moved_into_the_future_is_announced_again(): void
    {
        $announcement = $this->announce();
        WebhookDelivery::query()->delete();

        $this->travel(1)->minutes();
        app(Announcements::class)->save($announcement->fill(['publish_at' => now()->addHour()]));
        $this->assertSame(['shoppinglist' => 'updated', 'recipes' => 'updated'], $this->events());
        $this->assertNull($announcement->refresh()->announced_at);

        WebhookDelivery::query()->delete();
        $this->travel(1)->hours();
        $this->publish()->assertSuccessful();
        $this->assertSame(['shoppinglist' => 'published', 'recipes' => 'published'], $this->events());
    }

    public function test_announcements_created_as_published_are_not_announced_twice(): void
    {
        $this->announce();
        WebhookDelivery::query()->delete();

        $this->publish()->expectsOutputToContain('Announced 0');
        $this->assertSame([], $this->events());
    }

    public function test_the_command_is_scheduled_every_minute(): void
    {
        $event = collect(Schedule::events())->first(fn ($event): bool => str_contains((string) $event->command, 'announcements:publish'));

        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
    }
}
