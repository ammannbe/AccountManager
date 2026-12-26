<?php

namespace Tests\Feature;

use App\Filament\Resources\Services\Pages\EditService;
use App\Filament\Resources\ServiceUsers\Pages\ListServiceUsers;
use App\Filament\Resources\ServiceUsers\ServiceUserResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\Service;
use App\Models\ServiceUser;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class ServiceUserAdminTest extends TestCase
{
    use RefreshDatabase;

    private Service $shopping;

    private Service $recipes;

    private User $anna;

    private ServiceUser $linked;

    private ServiceUser $local;

    private ServiceUser $stale;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Notification::fake();
        $this->travelTo(Carbon::parse('2026-11-14 10:00'));
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->admin()->create());

        $this->shopping = Service::factory()->create(['key' => 'shoppinglist', 'name' => 'Shoppinglist']);
        $this->recipes = Service::factory()->create(['key' => 'recipes', 'name' => 'RecipeManager']);
        $this->anna = User::factory()->create(['name' => 'Anna Konto', 'email' => 'anna@example.test', 'oidc_sub' => 'sub-anna']);

        $this->linked = $this->report($this->shopping, '1', 'anna@example.test', 'Anna', 'sub-anna', now()->subDay());
        $this->local = $this->report($this->shopping, '2', 'ben@example.test', 'Ben', null, now()->subDays(40));
        $this->stale = $this->report($this->recipes, '9', 'carla@example.test', 'Carla', null, null);
    }

    private function report(Service $service, string $id, string $email, string $name, ?string $sub, ?Carbon $lastLogin): ServiceUser
    {
        return ServiceUser::query()->create([
            'service_id' => $service->id,
            'external_id' => $id,
            'email' => $email,
            'name' => $name,
            'oidc_sub' => $sub,
            'last_login_at' => $lastLogin,
            'external_created_at' => now()->subYear(),
            'synced_at' => now(),
        ]);
    }

    public function test_only_admins_see_the_list(): void
    {
        $this->get(ServiceUserResource::getUrl('index'))->assertOk()->assertSee('Anna')->assertSee('carla@example.test');

        $this->actingAs(User::factory()->create())->get('/admin/service-users')->assertForbidden();
    }

    public function test_the_list_links_matched_users_and_filters(): void
    {
        Livewire::test(ListServiceUsers::class)
            ->assertCanSeeTableRecords([$this->linked, $this->local, $this->stale])
            ->assertTableColumnStateSet('matchedUser.name', 'Anna Konto', $this->linked)
            ->assertTableColumnStateSet('linked', 'linked', $this->linked)
            ->assertTableColumnStateSet('linked', 'local', $this->local)
            ->assertSee(UserResource::getUrl('edit', ['record' => $this->anna]));

        Livewire::test(ListServiceUsers::class)
            ->filterTable('service', $this->shopping->id)
            ->assertCanSeeTableRecords([$this->linked, $this->local])
            ->assertCanNotSeeTableRecords([$this->stale]);

        Livewire::test(ListServiceUsers::class)
            ->filterTable('linked', true)
            ->assertCanSeeTableRecords([$this->linked])
            ->assertCanNotSeeTableRecords([$this->local, $this->stale]);

        Livewire::test(ListServiceUsers::class)
            ->filterTable('linked', false)
            ->assertCanSeeTableRecords([$this->local, $this->stale])
            ->assertCanNotSeeTableRecords([$this->linked]);

        Livewire::test(ListServiceUsers::class)
            ->filterTable('matched', false)
            ->assertCanSeeTableRecords([$this->local, $this->stale])
            ->assertCanNotSeeTableRecords([$this->linked]);

        // No login for 30 days (or never).
        Livewire::test(ListServiceUsers::class)
            ->filterTable('inactive', ['days' => 30])
            ->assertCanSeeTableRecords([$this->local, $this->stale])
            ->assertCanNotSeeTableRecords([$this->linked]);
    }

    public function test_the_service_page_shows_the_reported_users(): void
    {
        Livewire::test(EditService::class, ['record' => $this->shopping->getRouteKey()])
            ->assertSee('2 reported, 1 linked (50 %)');

        Livewire::test(EditService::class, ['record' => Service::factory()->create()->getRouteKey()])
            ->assertSee('None yet');
    }
}
