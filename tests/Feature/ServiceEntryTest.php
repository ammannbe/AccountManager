<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\ServiceType;
use App\Filament\Resources\Services\Pages\EditService;
use App\Jobs\SyncUserGroups;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\User;
use App\Notifications\AccessRequested;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class ServiceEntryTest extends TestCase
{
    use RefreshDatabase;

    private const LOGIN_URL = 'https://lists.example.com/auth/oidc/redirect';

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        // The observer's queued sync must not run: the entry has to sync the groups itself.
        Queue::fake();
    }

    public function test_guests_log_in_and_come_back_to_the_entry(): void
    {
        config(['login.oidc.enabled' => true]);
        $idp = $this->fakeIdentityProvider();
        $user = User::factory()->create(['email' => 'anna@example.com', 'oidc_sub' => 'u1']);
        $service = Service::factory()->create(['key' => 'lists', 'login_url' => self::LOGIN_URL, 'access_group' => 'svc-lists']);
        ServiceAccount::factory()->for($user)->for($service)->create();

        $identity = (new SocialiteUser)->setRaw(['sub' => 'u1', 'email' => 'anna@example.com', 'email_verified' => true])
            ->map(['id' => 'u1', 'email' => 'anna@example.com', 'name' => 'Anna']);
        $provider = Mockery::mock(AbstractProvider::class);
        $provider->shouldReceive('redirectUrl')->andReturnSelf();
        $provider->shouldReceive('redirect')->andReturn(redirect()->away('https://login.example.com/authorize'));
        $provider->shouldReceive('user')->andReturn($identity);
        Socialite::shouldReceive('driver')->with('oidc')->andReturn($provider);

        $this->get('/services/lists/open')->assertRedirect(route('login'));
        $this->get(route('login'))->assertOk();
        $this->get(route('oidc.redirect'))->assertRedirect('https://login.example.com/authorize');
        $this->get(route('oidc.callback'))->assertRedirect(route('services.open', $service));
        $this->assertAuthenticatedAs($user);

        $this->get(route('services.open', $service))->assertRedirect(self::LOGIN_URL);
        $this->assertSame(['svc-lists'], $idp->groups['u1']);
    }

    public function test_an_active_account_syncs_the_groups_and_starts_the_login_of_the_app(): void
    {
        $idp = $this->fakeIdentityProvider();
        $idp->groups['u1'] = ['family'];
        $user = User::factory()->create(['oidc_sub' => 'u1']);
        $service = Service::factory()->create(['login_url' => self::LOGIN_URL, 'access_group' => 'svc-lists']);
        ServiceAccount::factory()->for($user)->for($service)->create();

        $this->actingAs($user)->get(route('services.open', $service))->assertRedirect(self::LOGIN_URL);

        $this->assertSame(['family', 'svc-lists'], $idp->groups['u1']);
    }

    public function test_without_a_login_url_the_url_of_the_service_is_opened(): void
    {
        $this->fakeIdentityProvider();
        $user = User::factory()->create(['oidc_sub' => 'u1']);
        $service = Service::factory()->create(['url' => 'https://lists.example.com', 'login_url' => null]);
        ServiceAccount::factory()->for($user)->for($service)->create();

        $this->actingAs($user)->get(route('services.open', $service))->assertRedirect('https://lists.example.com');
    }

    public function test_self_registration_claims_the_account_and_syncs_before_the_redirect(): void
    {
        $idp = $this->fakeIdentityProvider();
        $user = User::factory()->create(['oidc_sub' => 'u1']);
        $service = Service::factory()->selfSignup()->create(['login_url' => self::LOGIN_URL, 'access_group' => 'svc-lists']);

        $this->actingAs($user)->get(route('services.open', $service))->assertRedirect(self::LOGIN_URL);

        $account = $user->serviceAccounts()->firstOrFail();
        $this->assertSame(AccountStatus::Active, $account->status);
        $this->assertNotNull($account->approved_at);
        // Set synchronously, the observer's sync only went to the (faked) queue.
        $this->assertSame(['svc-lists'], $idp->groups['u1']);
        Queue::assertPushed(SyncUserGroups::class);
    }

    public function test_a_failing_sync_still_opens_the_app(): void
    {
        $idp = $this->fakeIdentityProvider();
        $idp->failSync = true;
        $user = User::factory()->create(['oidc_sub' => 'u1']);
        $service = Service::factory()->selfSignup()->create(['login_url' => self::LOGIN_URL]);

        $this->actingAs($user)->get(route('services.open', $service))->assertRedirect(self::LOGIN_URL);

        $this->assertSame(AccountStatus::Active, $user->serviceAccounts()->firstOrFail()->status);
    }

    public function test_without_a_managed_provider_a_new_account_shows_the_portal(): void
    {
        $this->fakeIdentityProvider(manages: false);
        $user = User::factory()->create(['oidc_sub' => 'u1']);
        $service = Service::factory()->selfSignup()->create(['login_url' => self::LOGIN_URL]);

        $this->actingAs($user)->get(route('services.open', $service))->assertRedirect(route('portal'));

        $this->assertSame(AccountStatus::Active, $user->serviceAccounts()->firstOrFail()->status);
    }

    public function test_external_services_show_the_portal_instead(): void
    {
        $idp = $this->fakeIdentityProvider();
        $user = User::factory()->create(['oidc_sub' => 'u1']);
        $service = Service::factory()->selfSignup()->create(['type' => ServiceType::External, 'login_url' => self::LOGIN_URL]);

        $this->actingAs($user)->get(route('services.open', $service))->assertRedirect(route('portal'));

        $this->assertSame(AccountStatus::Active, $user->serviceAccounts()->firstOrFail()->status);
        $this->assertArrayNotHasKey('u1', $idp->groups);
    }

    public function test_an_approval_is_requested_and_shown(): void
    {
        $idp = $this->fakeIdentityProvider();
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create(['oidc_sub' => 'u1']);
        $service = Service::factory()->selfSignup(requiresApproval: true)->create(['name' => 'Lists', 'url' => 'https://lists.example.com', 'login_url' => self::LOGIN_URL]);

        $this->actingAs($user)->get(route('services.open', $service))
            ->assertOk()
            ->assertSee('Access requested')
            ->assertSee('https://lists.example.com', false)
            ->assertSee(route('portal'), false)
            ->assertDontSee(self::LOGIN_URL, false);

        $this->assertSame(AccountStatus::Requested, $user->serviceAccounts()->firstOrFail()->status);
        $this->assertArrayNotHasKey('u1', $idp->groups);
        Notification::assertSentTo($admin, AccessRequested::class);

        // Again: still requested, no second mail to the admins.
        $this->actingAs($user)->get(route('services.open', $service))->assertOk()->assertSee('Access requested');
        $this->assertSame(1, $user->serviceAccounts()->count());
        Notification::assertSentToTimes($admin, AccessRequested::class, 1);
    }

    public function test_a_requested_account_of_a_closed_service_shows_the_request(): void
    {
        $this->fakeIdentityProvider();
        $user = User::factory()->create();
        $service = Service::factory()->create();
        ServiceAccount::factory()->for($user)->for($service)->create(['status' => AccountStatus::Requested]);

        $this->actingAs($user)->get(route('services.open', $service))->assertOk()->assertSee('Access requested');
    }

    public function test_a_suspended_account_shows_a_hint(): void
    {
        $idp = $this->fakeIdentityProvider();
        $user = User::factory()->create(['oidc_sub' => 'u1']);
        $service = Service::factory()->selfSignup()->create(['login_url' => self::LOGIN_URL]);
        ServiceAccount::factory()->for($user)->for($service)->create(['status' => AccountStatus::Suspended]);

        $this->actingAs($user)->get(route('services.open', $service))
            ->assertOk()
            ->assertSee('Access suspended')
            ->assertDontSee(self::LOGIN_URL, false);

        $this->assertSame(AccountStatus::Suspended, $user->serviceAccounts()->firstOrFail()->status);
        $this->assertArrayNotHasKey('u1', $idp->groups);
    }

    public function test_services_without_self_registration_are_not_freely_accessible(): void
    {
        $this->fakeIdentityProvider();
        $user = User::factory()->create();
        $closed = Service::factory()->create();
        $hidden = Service::factory()->selfSignup()->create(['visible' => false]);

        foreach ([$closed, $hidden] as $service) {
            $this->actingAs($user)->get(route('services.open', $service))
                ->assertOk()
                ->assertSee('This service is not freely accessible')
                ->assertSee(route('portal'), false);
        }

        $this->assertSame(0, $user->serviceAccounts()->count());
    }

    public function test_an_active_account_of_a_hidden_service_still_opens_it(): void
    {
        $this->fakeIdentityProvider();
        $user = User::factory()->create(['oidc_sub' => 'u1']);
        $service = Service::factory()->create(['visible' => false, 'login_url' => self::LOGIN_URL]);
        ServiceAccount::factory()->for($user)->for($service)->create();

        $this->actingAs($user)->get(route('services.open', $service))->assertRedirect(self::LOGIN_URL);
    }

    public function test_unknown_services_are_not_found(): void
    {
        $this->actingAs(User::factory()->create())->get('/services/nope/open')->assertNotFound();
    }

    public function test_the_service_form_shows_the_entry_url(): void
    {
        $service = Service::factory()->create(['key' => 'lists']);
        $this->actingAs(User::factory()->admin()->create());
        Filament::setCurrentPanel('admin');

        Livewire::test(EditService::class, ['record' => $service->getRouteKey()])
            ->assertSee(url('services/lists/open'));
    }
}
