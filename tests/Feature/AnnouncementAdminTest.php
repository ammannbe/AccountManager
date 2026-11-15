<?php

namespace Tests\Feature;

use App\Enums\AnnouncementStatus;
use App\Enums\AnnouncementTarget;
use App\Enums\AnnouncementType;
use App\Filament\Resources\Announcements\AnnouncementResource;
use App\Filament\Resources\Announcements\Pages\CreateAnnouncement;
use App\Filament\Resources\Announcements\Pages\EditAnnouncement;
use App\Filament\Resources\Announcements\Pages\ListAnnouncements;
use App\Filament\Resources\Announcements\RelationManagers\DeliveriesRelationManager;
use App\Models\Announcement;
use App\Models\AnnouncementDelivery;
use App\Models\Service;
use App\Models\User;
use App\Models\WebhookDelivery;
use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class AnnouncementAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Service $shopping;

    private Service $recipes;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Notification::fake();
        $this->travelTo(Carbon::parse('2026-11-14 10:00'));
        Filament::setCurrentPanel('admin');
        $this->admin = User::factory()->admin()->create();
        $this->actingAs($this->admin);

        $this->shopping = Service::factory()->create(['key' => 'shoppinglist', 'name' => 'Shoppinglist', 'webhook_url' => 'https://shopping.example.com/webhook']);
        $this->recipes = Service::factory()->create(['key' => 'recipes', 'name' => 'RecipeManager', 'webhook_url' => 'https://recipes.example.com/webhook']);
        $this->shopping->rotateSecret();
        $this->recipes->rotateSecret();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function form(array $overrides = []): array
    {
        return [
            'title' => ['de' => 'Neu: Wochenplan', 'en' => 'New: weekly plan'],
            'body' => ['de' => 'Plane die **Woche**.', 'en' => 'Plan your **week**.'],
            'type' => AnnouncementType::Feature->value,
            'target' => AnnouncementTarget::All->value,
            'channels' => ['in_app', 'banner'],
            'publish_at' => '2026-11-14 09:00:00',
            'expires_at' => null,
            ...$overrides,
        ];
    }

    public function test_only_admins_see_the_announcements(): void
    {
        $this->get(AnnouncementResource::getUrl('index'))->assertOk();
        $this->get(AnnouncementResource::getUrl('create'))->assertOk();

        $this->actingAs(User::factory()->create())->get('/admin/announcements')->assertForbidden();
    }

    public function test_admins_create_an_announcement_for_selected_services(): void
    {
        Livewire::test(CreateAnnouncement::class)
            ->fillForm($this->form(['target' => 'selected', 'services' => [$this->recipes->id], 'channels' => ['in_app', 'email']]))
            ->call('create')
            ->assertHasNoFormErrors();

        $announcement = Announcement::query()->sole();
        $this->assertSame(['de' => 'Neu: Wochenplan', 'en' => 'New: weekly plan'], $announcement->title);
        $this->assertSame(AnnouncementTarget::Selected, $announcement->target);
        $this->assertSame(['in_app', 'email'], $announcement->channels);
        $this->assertSame([$this->recipes->id], $announcement->services()->pluck('services.id')->all());
        $this->assertSame($this->admin->id, $announcement->created_by);
        $this->assertNotNull($announcement->announced_at);

        // Published right away: only the selected service is told.
        $this->assertSame([$this->recipes->id], WebhookDelivery::query()->where('event', 'announcements.changed')->pluck('service_id')->all());
    }

    public function test_dates_are_entered_in_the_display_timezone_and_stored_in_utc(): void
    {
        // AppServiceProvider sets the panel timezone (APP_DISPLAY_TIMEZONE, default Europe/Zurich).
        $this->assertSame('Europe/Zurich', FilamentTimezone::get());

        Livewire::test(CreateAnnouncement::class)
            ->fillForm($this->form(['publish_at' => '2030-01-15 10:00:00', 'expires_at' => '2030-07-15 10:00:00']))
            ->call('create')
            ->assertHasNoFormErrors();

        $announcement = Announcement::query()->sole();
        $this->assertSame('2030-01-15 09:00:00', $announcement->publish_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2030-07-15 08:00:00', $announcement->expires_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertNull($announcement->announced_at);
    }

    public function test_the_form_is_validated(): void
    {
        // In the tests APP_LOCALE is en, so English is required.
        Livewire::test(CreateAnnouncement::class)
            ->fillForm($this->form([
                'title' => ['de' => 'Nur Deutsch', 'en' => ''],
                'body' => ['de' => '', 'en' => ''],
                'channels' => [],
                'target' => 'selected',
                'services' => [],
                'publish_at' => '2026-11-20 10:00:00',
                'expires_at' => '2026-11-19 10:00:00',
            ]))
            ->set('data.link_url', 'not a url')
            ->call('create')
            ->assertHasFormErrors([
                'title.en' => 'required',
                'body.en' => 'required',
                'body.de' => 'required_with',
                'channels' => 'required',
                'services' => 'required',
                'expires_at' => 'after',
                'link_url' => 'url',
            ]);

        $this->assertSame(0, Announcement::query()->count());

        // A draft for all services needs no services and no publish time.
        Livewire::test(CreateAnnouncement::class)
            ->fillForm($this->form(['title' => ['de' => '', 'en' => 'Draft'], 'body' => ['de' => '', 'en' => 'Text'], 'publish_at' => null]))
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertNull(Announcement::query()->sole()->publish_at);
        $this->assertSame(0, WebhookDelivery::query()->count());
    }

    public function test_admins_edit_and_delete_announcements(): void
    {
        $announcement = Announcement::factory()->forServices($this->recipes)->create();

        Livewire::test(EditAnnouncement::class, ['record' => $announcement->getRouteKey()])
            ->assertSchemaStateSet(['target' => AnnouncementTarget::Selected, 'services' => [$this->recipes->id]])
            ->fillForm(['target' => 'all'])
            ->call('save')
            ->assertHasNoFormErrors();

        $announcement->refresh();
        $this->assertSame(AnnouncementTarget::All, $announcement->target);
        $this->assertSame(0, $announcement->services()->count());
        $this->assertEqualsCanonicalizing([$this->shopping->id, $this->recipes->id], WebhookDelivery::query()->pluck('service_id')->all());

        WebhookDelivery::query()->delete();
        Livewire::test(EditAnnouncement::class, ['record' => $announcement->getRouteKey()])->callAction('delete');

        $this->assertModelMissing($announcement);
        $this->assertEqualsCanonicalizing([$this->shopping->id, $this->recipes->id], WebhookDelivery::query()->pluck('service_id')->all());
        $this->assertSame(2, DB::table('announcement_removals')->where('announcement_uuid', $announcement->uuid)->count());
    }

    public function test_the_list_shows_the_status_and_filters_by_it(): void
    {
        $draft = Announcement::factory()->draft()->create(['title' => ['de' => 'Entwurf', 'en' => 'Draft']]);
        $scheduled = Announcement::factory()->scheduled()->create();
        $published = Announcement::factory()->forServices($this->shopping)->create();
        $expired = Announcement::factory()->expired()->create();

        Livewire::test(ListAnnouncements::class)
            ->assertCanSeeTableRecords([$draft, $scheduled, $published, $expired])
            ->assertTableColumnStateSet('status', AnnouncementStatus::Draft, $draft)
            ->assertTableColumnStateSet('status', AnnouncementStatus::Scheduled, $scheduled)
            ->assertTableColumnStateSet('status', AnnouncementStatus::Published, $published)
            ->assertTableColumnStateSet('status', AnnouncementStatus::Expired, $expired)
            ->assertTableColumnStateSet('target', 'Shoppinglist', $published)
            ->filterTable('status', 'published')
            ->assertCanSeeTableRecords([$published])
            ->assertCanNotSeeTableRecords([$draft, $scheduled, $expired])
            ->resetTableFilters()
            ->filterTable('status', 'draft')
            ->assertCanSeeTableRecords([$draft])
            ->assertCanNotSeeTableRecords([$published])
            ->resetTableFilters()
            ->filterTable('service', $this->recipes->id)
            ->assertCanSeeTableRecords([$draft, $scheduled, $expired])
            ->assertCanNotSeeTableRecords([$published]);
    }

    public function test_the_preview_shows_every_channel_with_unsaved_changes(): void
    {
        $announcement = Announcement::factory()->create(['channels' => ['in_app', 'push', 'email'], 'link_url' => 'https://help.example.com']);

        Livewire::test(EditAnnouncement::class, ['record' => $announcement->getRouteKey()])
            ->fillForm(['title' => ['de' => 'Ungespeichert', 'en' => 'Unsaved title']])
            ->mountAction('preview')
            ->assertMountedActionModalSee(['Unsaved title', 'Ungespeichert', 'In the app (news)', 'Banner', 'not selected', 'Push notification', 'The app now follows your device.'])
            ->assertMountedActionModalSeeHtml(['<strong>your device</strong>', 'srcdoc=']);

        Livewire::test(CreateAnnouncement::class)
            ->fillForm($this->form())
            ->mountAction('preview')
            ->assertMountedActionModalSee('New: weekly plan');
    }

    public function test_the_delivery_log_shows_the_reported_counts(): void
    {
        $announcement = Announcement::factory()->create(['channels' => ['email', 'push']]);
        AnnouncementDelivery::query()->create(['announcement_id' => $announcement->id, 'service_id' => $this->shopping->id, 'channel' => 'email', 'sent' => 120, 'failed' => 3]);
        AnnouncementDelivery::query()->create(['announcement_id' => $announcement->id, 'service_id' => $this->recipes->id, 'channel' => 'push', 'sent' => 45, 'failed' => 0]);

        Livewire::test(DeliveriesRelationManager::class, ['ownerRecord' => $announcement, 'pageClass' => EditAnnouncement::class])
            ->assertOk()
            ->assertCanSeeTableRecords($announcement->deliveries()->get())
            ->assertSee(['Shoppinglist', 'RecipeManager', '120', '45']);

        Livewire::test(ListAnnouncements::class)->assertTableColumnStateSet('deliveries_sum_sent', 165, $announcement);
    }
}
