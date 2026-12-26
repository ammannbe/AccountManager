<?php

namespace Tests\Feature;

use App\Announcements\Announcements;
use App\Enums\AnnouncementTarget;
use App\Enums\AnnouncementType;
use App\Models\Announcement;
use App\Models\AnnouncementDelivery;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class AnnouncementApiTest extends TestCase
{
    use RefreshDatabase;

    private Service $shopping;

    private Service $recipes;

    private string $shoppingSecret;

    private string $recipesSecret;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Notification::fake();
        $this->travelTo(Carbon::parse('2026-11-14 10:00:00'));
        $this->shopping = Service::factory()->create(['key' => 'shoppinglist']);
        $this->recipes = Service::factory()->create(['key' => 'recipes']);
        $this->shoppingSecret = $this->shopping->rotateSecret();
        $this->recipesSecret = $this->recipes->rotateSecret();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return TestResponse<Response>
     */
    private function api(string $method, string $uri, array $data = [], string $key = 'shoppinglist', ?string $secret = null): TestResponse
    {
        $secret ??= $key === 'recipes' ? $this->recipesSecret : $this->shoppingSecret;

        return $this->json($method, $uri, $data, ['Authorization' => 'Basic '.base64_encode($key.':'.$secret)]);
    }

    /**
     * @return TestResponse<Response>
     */
    private function list(?string $since = null, string $key = 'shoppinglist'): TestResponse
    {
        return $this->api('GET', '/api/announcements'.($since !== null ? '?since='.urlencode($since) : ''), key: $key);
    }

    /**
     * Saved through the Announcements service (removals, webhooks), like the panel does.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<Service>|null  $services
     */
    private function announce(array $attributes = [], ?array $services = null): Announcement
    {
        $announcement = new Announcement([
            'title' => ['de' => 'Neu: Dunkler Modus', 'en' => 'New: dark mode'],
            'body' => ['de' => 'Die App folgt **dem Gerät**.', 'en' => 'The app follows **your device**.'],
            'type' => AnnouncementType::Feature,
            'channels' => ['in_app'],
            'publish_at' => now()->subMinute(),
            ...($services !== null ? ['target' => AnnouncementTarget::Selected] : []),
            ...$attributes,
        ]);

        return app(Announcements::class)->save($announcement, $services === null ? null : array_map(fn (Service $service): int => $service->id, $services));
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return list<string>
     */
    private function uuids(TestResponse $response): array
    {
        return array_column($response->json('data'), 'uuid');
    }

    public function test_requests_without_valid_credentials_are_rejected(): void
    {
        $this->getJson('/api/announcements')->assertUnauthorized()->assertHeader('WWW-Authenticate');
        $this->api('GET', '/api/announcements', secret: 'wrong')->assertUnauthorized();
        $this->api('GET', '/api/announcements', key: 'shoppinglist', secret: $this->recipesSecret)->assertUnauthorized();
        $this->postJson('/api/announcements/'.fake()->uuid().'/deliveries', ['channel' => 'email', 'sent' => 1])->assertUnauthorized();
    }

    public function test_each_service_gets_its_published_announcements(): void
    {
        $forAll = $this->announce();
        $forRecipes = $this->announce([], [$this->recipes]);
        $forBoth = $this->announce([], [$this->recipes, $this->shopping]);
        $this->announce(['publish_at' => null]);
        $this->announce(['publish_at' => now()->addHour()]);
        $this->announce(['publish_at' => now()->subDays(2), 'expires_at' => now()->subDay()]);

        $this->assertSame([$forAll->uuid, $forBoth->uuid], $this->uuids($this->list()->assertOk()->assertJsonPath('deleted', [])));
        $this->assertSame([$forAll->uuid, $forRecipes->uuid, $forBoth->uuid], $this->uuids($this->list(key: 'recipes')));
    }

    public function test_an_announcement_has_both_languages_html_and_plain_text(): void
    {
        Storage::fake('local');
        $path = UploadedFile::fake()->image('dark.png')->store('announcements', 'local');
        $announcement = $this->announce([
            'title' => ['de' => 'Wartung', 'en' => null],
            'body' => ['de' => "Am **Sonntag** ist die App offline. <script>alert(1)</script>\n\n[Hilfe](javascript:alert(1))", 'en' => null],
            'type' => AnnouncementType::Maintenance,
            'channels' => ['banner', 'email', 'push'],
            'publish_at' => Carbon::parse('2026-11-14 09:00:00'),
            'expires_at' => Carbon::parse('2026-11-16 12:00:00'),
            'link_url' => 'https://status.example.com',
            'image_path' => $path,
        ]);

        $item = $this->list()->assertOk()->assertJsonPath('server_time', '2026-11-14T10:00:00Z')->json('data.0');

        $this->assertSame($announcement->uuid, $item['uuid']);
        $this->assertSame('maintenance', $item['type']);
        $this->assertSame(['de' => 'Wartung', 'en' => null], $item['title']);
        $this->assertSame(['de' => "Am **Sonntag** ist die App offline. <script>alert(1)</script>\n\n[Hilfe](javascript:alert(1))", 'en' => null], $item['body']);
        $this->assertStringContainsString('<strong>Sonntag</strong>', $item['body_html']['de']);
        $this->assertStringNotContainsString('<script>', $item['body_html']['de']);
        $this->assertStringNotContainsString('href="javascript:', $item['body_html']['de']);
        $this->assertStringContainsString('Hilfe', $item['body_html']['de']);
        $this->assertNull($item['body_html']['en']);
        $this->assertStringStartsWith('Am Sonntag ist die App offline.', $item['excerpt']['de']);
        $this->assertSame(['banner', 'email', 'push'], $item['channels']);
        $this->assertSame('https://status.example.com', $item['link']);
        $this->assertStringStartsWith(url('/announcements/'.$announcement->uuid.'/image').'?v=', $item['image_url']);
        $this->assertSame('2026-11-14T09:00:00Z', $item['publish_at']);
        $this->assertSame('2026-11-16T12:00:00Z', $item['expires_at']);
        $this->assertSame('2026-11-14T10:00:00Z', $item['updated_at']);

        // The image is public once published.
        $this->get($item['image_url'])->assertOk()->assertHeader('Cache-Control', 'max-age=86400, public');
    }

    public function test_since_returns_changes_and_scheduled_announcements_that_went_live(): void
    {
        $old = $this->announce(['publish_at' => now()->subDay()]);
        $scheduled = $this->announce(['publish_at' => now()->addMinutes(10)]);
        $serverTime = $this->list()->json('server_time');

        $this->travel(5)->minutes();
        $old->forceFill(['title' => ['de' => 'Geändert', 'en' => 'Changed']]);
        app(Announcements::class)->save($old);
        $this->travel(1)->minutes();

        $response = $this->list($serverTime);
        $this->assertSame([$old->uuid], $this->uuids($response));
        $serverTime = $response->json('server_time');

        // Created before the last call, but it went live after it.
        $this->travel(9)->minutes();
        $response = $this->list($serverTime);
        $this->assertSame([$scheduled->uuid], $this->uuids($response));
        $this->assertSame('2026-11-14T10:10:00Z', $response->json('data.0.updated_at'));

        $this->assertSame([], $this->list($response->json('server_time'))->json('data'));
        // Without since: everything published.
        $this->assertSame([$old->uuid, $scheduled->uuid], $this->uuids($this->list()));
    }

    public function test_since_accepts_offsets_and_rejects_invalid_values(): void
    {
        $announcement = $this->announce();

        $this->assertSame([$announcement->uuid], $this->uuids($this->list('2026-11-14T10:59:00+01:00')));
        // An unencoded "+" arrives as a space.
        $this->api('GET', '/api/announcements?since=2026-11-14T10:59:00+01:00')->assertOk()->assertJsonPath('data.0.uuid', $announcement->uuid);
        $this->assertSame([], $this->list('2026-11-14T10:01:00Z')->json('data'));
        $this->list('yesterday-ish')->assertUnprocessable()->assertJsonValidationErrors('since');
    }

    public function test_deleted_lists_announcements_the_service_no_longer_sees(): void
    {
        $deleted = $this->announce();
        $unpublished = $this->announce();
        $retargeted = $this->announce();
        $ended = $this->announce();
        $neverSeen = $this->announce(['publish_at' => now()->addDay()]);
        $otherService = $this->announce([], [$this->recipes]);
        $serverTime = $this->list()->json('server_time');

        $this->travel(1)->minutes();
        $service = app(Announcements::class);
        $service->delete($deleted);
        $service->save($unpublished->fill(['publish_at' => null]));
        $service->save($retargeted->fill(['target' => AnnouncementTarget::Selected]), [$this->recipes->id]);
        $service->save($ended->fill(['expires_at' => now()]));
        $service->delete($neverSeen);
        $service->delete($otherService);

        $response = $this->list($serverTime)->assertOk();
        $this->assertSame([], $response->json('data'));
        $this->assertEqualsCanonicalizing([$deleted->uuid, $unpublished->uuid, $retargeted->uuid, $ended->uuid], $response->json('deleted'));

        $response = $this->list($serverTime, 'recipes');
        $this->assertSame([$retargeted->uuid], $this->uuids($response));
        $this->assertEqualsCanonicalizing([$deleted->uuid, $unpublished->uuid, $ended->uuid, $otherService->uuid], $response->json('deleted'));

        // Visible again: no longer listed as deleted.
        $this->travel(1)->minutes();
        $service->save($unpublished->fill(['publish_at' => now()->subMinute()]));
        $response = $this->list($serverTime);
        $this->assertSame([$unpublished->uuid], $this->uuids($response));
        $this->assertNotContains($unpublished->uuid, $response->json('deleted'));

        // Older removals are not listed again.
        $this->assertSame([], $this->list(now()->addSecond()->toIso8601String())->json('deleted'));
    }

    public function test_apps_report_delivery_counts(): void
    {
        $announcement = $this->announce(['channels' => ['in_app', 'email', 'push']]);
        $uri = "/api/announcements/{$announcement->uuid}/deliveries";

        $this->api('POST', $uri, ['channel' => 'email', 'sent' => 40, 'failed' => 2, 'batch' => '1'])
            ->assertOk()
            ->assertExactJson(['data' => ['channel' => 'email', 'sent' => 40, 'failed' => 2]]);
        // The same batch again replaces its counts.
        $this->api('POST', $uri, ['channel' => 'email', 'sent' => 41, 'failed' => 1, 'batch' => '1'])->assertJsonPath('data.sent', 41);
        // Without a batch the counts are added.
        $this->api('POST', $uri, ['channel' => 'email', 'sent' => 9])->assertJsonPath('data', ['channel' => 'email', 'sent' => 50, 'failed' => 1]);
        $this->api('POST', $uri, ['channel' => 'push', 'sent' => 7, 'failed' => 3], key: 'recipes')->assertJsonPath('data', ['channel' => 'push', 'sent' => 7, 'failed' => 3]);

        $this->assertSame(3, AnnouncementDelivery::query()->count());
        $this->assertSame(57, (int) $announcement->deliveries()->sum('sent'));

        $this->api('POST', $uri, ['channel' => 'in_app', 'sent' => 1])->assertUnprocessable()->assertJsonValidationErrors('channel');
        $this->api('POST', $uri, ['channel' => 'email', 'sent' => -1])->assertUnprocessable()->assertJsonValidationErrors('sent');
        $this->api('POST', $uri, ['channel' => 'email'])->assertUnprocessable()->assertJsonValidationErrors('sent');

        $inAppOnly = $this->announce();
        $this->api('POST', "/api/announcements/{$inAppOnly->uuid}/deliveries", ['channel' => 'email', 'sent' => 1])->assertUnprocessable()->assertJsonValidationErrors('channel');
    }

    public function test_deliveries_need_a_released_announcement_of_the_service(): void
    {
        $draft = $this->announce(['publish_at' => null, 'channels' => ['email']]);
        $scheduled = $this->announce(['publish_at' => now()->addDay(), 'channels' => ['email']]);
        $other = $this->announce(['channels' => ['email']], [$this->recipes]);
        $expired = $this->announce(['publish_at' => now()->subDays(2), 'expires_at' => now()->subDay(), 'channels' => ['email']]);

        foreach ([$draft, $scheduled, $other] as $announcement) {
            $this->api('POST', "/api/announcements/{$announcement->uuid}/deliveries", ['channel' => 'email', 'sent' => 1])->assertNotFound();
        }

        $this->api('POST', '/api/announcements/'.fake()->uuid().'/deliveries', ['channel' => 'email', 'sent' => 1])->assertNotFound();
        // Sending may finish after the end.
        $this->api('POST', "/api/announcements/{$expired->uuid}/deliveries", ['channel' => 'email', 'sent' => 1])->assertOk();
    }

    public function test_images_of_unpublished_announcements_are_only_shown_to_admins(): void
    {
        Storage::fake('local');
        $announcement = $this->announce(['publish_at' => null, 'image_path' => UploadedFile::fake()->image('a.png')->store('announcements', 'local')]);
        $url = (string) $announcement->imageUrl();

        $admin = User::factory()->admin()->create();

        $this->get($url)->assertNotFound();
        $this->actingAs(User::factory()->create())->get($url)->assertNotFound();
        $this->actingAs($admin)->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $this->get('/announcements/'.fake()->uuid().'/image')->assertNotFound();
    }
}
