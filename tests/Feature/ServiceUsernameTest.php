<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\ModeratorLevel;
use App\Filament\Resources\Services\Pages\CreateService;
use App\Filament\Resources\Services\Pages\EditService;
use App\Filament\Resources\Services\ServiceResource;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\RelationManagers\ServiceAccountsRelationManager;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class ServiceUsernameTest extends TestCase
{
    use RefreshDatabase;

    private User $person;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Notification::fake();
        Filament::setCurrentPanel('admin');
        // Set before anybody logs in: only admins or the console set usernames.
        $this->person = User::factory()->create(['name' => 'Test Person', 'oidc_sub' => 'sub-person']);
        $this->person->forceFill(['username' => 'test.person'])->save();
    }

    private function forgejo(string $setting = Service::USERNAME_FROM_ACCOUNT): Service
    {
        return Service::factory()->create(['name' => 'Forgejo', 'key' => 'forgejo', 'access_group' => 'svc-forgejo', 'connector_config' => ['service_username' => $setting]]);
    }

    private function account(Service $service, ?string $externalUsername = null, ?User $user = null): ServiceAccount
    {
        return ServiceAccount::factory()->for($user ?? $this->person)->for($service)->create(['status' => AccountStatus::Active, 'external_username' => $externalUsername]);
    }

    public function test_the_username_is_only_shown_when_the_service_uses_it(): void
    {
        $this->assertNull($this->account(Service::factory()->create())->serviceUsername());
        $this->assertNull($this->account($this->forgejo(Service::USERNAME_NONE))->serviceUsername());
        $this->assertSame('test.person', $this->account(Service::factory()->create(['connector_config' => ['service_username' => 'account']]))->serviceUsername());

        // Only for the OIDC connector: a leftover setting of another connector does nothing.
        $manual = Service::factory()->create(['connector' => 'manual', 'connector_config' => ['service_username' => 'account']]);
        $this->assertNull($this->account($manual)->serviceUsername());
    }

    public function test_an_entered_username_wins_and_is_never_overwritten(): void
    {
        $account = $this->account($this->forgejo(), 'legacy_name');

        $this->assertSame('legacy_name', $account->serviceUsername());
        $this->assertSame('legacy_name', $account->fresh()?->external_username);
    }

    public function test_the_username_is_computed_not_stored(): void
    {
        $account = $this->account($this->forgejo());

        $this->assertSame('test.person', $account->serviceUsername());
        $this->assertNull($account->fresh()?->external_username);
    }

    public function test_persons_without_username_show_nothing(): void
    {
        $nameless = User::factory()->create(['name' => 'Test Nameless']);
        $account = $this->account($this->forgejo(), user: $nameless);

        $this->assertNull($account->serviceUsername());

        $this->actingAs($nameless)->get(route('portal'))->assertOk()->assertDontSee('Username:');
    }

    public function test_the_portal_shows_the_username(): void
    {
        $this->account($this->forgejo());
        $this->account(Service::factory()->create(['name' => 'Nextcloud', 'access_group' => 'svc-nextcloud']));

        $response = $this->actingAs($this->person)->get(route('portal'))
            ->assertOk()
            ->assertSee('Username: test.person');

        // Exactly once: Nextcloud stays without a username.
        $this->assertSame(1, substr_count((string) $response->getContent(), 'Username:'));
    }

    public function test_the_portal_shows_an_entered_username_first(): void
    {
        $this->account($this->forgejo(), 'legacy_name');

        $this->actingAs($this->person)->get(route('portal'))
            ->assertSee('Username: legacy_name')
            ->assertDontSee('Username: test.person');
    }

    public function test_the_user_page_shows_the_username_in_the_service(): void
    {
        $admin = User::factory()->admin()->create();
        $this->account($this->forgejo());
        $this->account(Service::factory()->create(['name' => 'Gitea']), 'legacy_name');
        $this->actingAs($admin);

        Livewire::test(ServiceAccountsRelationManager::class, ['ownerRecord' => $this->person, 'pageClass' => EditUser::class])
            ->assertOk()
            ->assertSee('test.person')
            ->assertSee('Username in the account')
            ->assertSee('legacy_name');
    }

    public function test_admins_save_the_setting_inside_the_encrypted_config(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(CreateService::class)
            ->assertFormFieldVisible('connector_config.service_username')
            ->fillForm(['name' => 'Nextcloud', 'key' => 'nextcloud', 'access_group' => 'svc-nextcloud'])
            ->call('create')
            ->assertHasNoFormErrors();
        // The default is not stored.
        $this->assertNull(Service::query()->where('key', 'nextcloud')->firstOrFail()->connector_config);

        $forgejo = Service::factory()->create(['key' => 'forgejo', 'access_group' => 'svc-forgejo']);

        Livewire::test(EditService::class, ['record' => $forgejo->getRouteKey()])
            ->assertSee('Only choose «Username in the account»', false)
            ->assertFormSet(['connector_config.service_username' => Service::USERNAME_NONE])
            ->fillForm(['connector_config.service_username' => Service::USERNAME_FROM_ACCOUNT])
            ->call('save')
            ->assertHasNoFormErrors();

        $forgejo->refresh();
        $this->assertSame(['service_username' => 'account'], $forgejo->connector_config);
        $this->assertTrue($forgejo->usesAccountUsername());
        $raw = (string) $forgejo->getRawOriginal('connector_config');
        $this->assertStringNotContainsString('service_username', $raw);

        Livewire::test(EditService::class, ['record' => $forgejo->getRouteKey()])
            ->assertFormSet(['connector_config.service_username' => Service::USERNAME_FROM_ACCOUNT])
            ->fillForm(['connector_config.service_username' => Service::USERNAME_NONE])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertNull($forgejo->refresh()->connector_config);

        // Other connectors do not get the field; their keys (also the write-only API key) stay.
        $config = ['base_url' => 'http://wizarr:5690', 'api_key' => 'secret-key', 'server_id' => 1, 'library_ids' => ['2']];
        $emby = Service::factory()->create(['key' => 'emby', 'connector' => 'wizarr', 'access_group' => null, 'connector_config' => $config]);

        Livewire::test(EditService::class, ['record' => $emby->getRouteKey()])
            ->assertFormFieldHidden('connector_config.service_username')
            ->call('save')
            ->assertHasNoFormErrors();
        $saved = (array) $emby->refresh()->connector_config;
        $this->assertEquals($config, array_intersect_key($saved, $config));
        $this->assertArrayNotHasKey('service_username', $saved);

        // Switching away from the OIDC connector drops the setting.
        $forgejo->update(['connector_config' => ['service_username' => 'account']]);
        Livewire::test(EditService::class, ['record' => $forgejo->getRouteKey()])
            ->fillForm(['connector' => 'manual', 'connector_config.instructions' => 'Log in at git.example.test'])
            ->assertFormFieldHidden('connector_config.service_username')
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(['instructions' => 'Log in at git.example.test'], $forgejo->refresh()->connector_config);
    }

    public function test_moderators_cannot_edit_services(): void
    {
        $forgejo = $this->forgejo(Service::USERNAME_NONE);
        $moderator = User::factory()->create(['name' => 'Test Moderator', 'oidc_sub' => 'sub-moderator']);
        $moderator->moderator_level = ModeratorLevel::Delete;
        $moderator->save();

        $this->actingAs($moderator)
            ->get(ServiceResource::getUrl('edit', ['record' => $forgejo]))
            ->assertForbidden();

        $this->assertSame(['service_username' => 'none'], $forgejo->refresh()->connector_config);
    }
}
