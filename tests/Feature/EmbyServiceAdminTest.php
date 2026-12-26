<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\AuditAction;
use App\Enums\ModeratorLevel;
use App\Enums\ServiceType;
use App\Filament\Resources\Services\Pages\CreateService;
use App\Filament\Resources\Services\Pages\EditService;
use App\Models\AuditLog;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Concerns\FakesEmby;
use Tests\Concerns\InvitesPersons;
use Tests\TestCase;

/**
 * The Emby connector in the panel: service form (encrypted key, template, snapshot), «Test
 * connection», «Capture template», who may use them, and the invitation path.
 */
class EmbyServiceAdminTest extends TestCase
{
    use FakesEmby, InvitesPersons, RefreshDatabase;

    private User $admin;

    private Service $recipes;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->fakeEmby();
        $this->admin = User::factory()->admin()->create(['email' => 'admin@example.test']);
        $this->recipes = Service::factory()->create(['key' => 'recipes', 'access_group' => 'svc-recipes']);
        $this->actingAs($this->admin);
        Filament::setCurrentPanel('admin');
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function embyService(array $config = []): Service
    {
        return Service::factory()->create([
            'key' => 'emby',
            'name' => 'Emby',
            'access_group' => null,
            'connector' => 'emby',
            'connector_config' => $config + ['base_url' => self::EMBY_URL, 'api_key' => 'emby-key', 'template_user' => '0_VORLAGE'],
        ]);
    }

    public function test_admins_configure_the_emby_connector_and_the_key_never_reaches_the_browser(): void
    {
        Livewire::test(CreateService::class)
            ->fillForm(['name' => 'Emby', 'key' => 'emby', 'type' => ServiceType::External, 'connector' => 'emby'])
            ->call('create')
            ->assertHasFormErrors(['connector_config.base_url' => 'required', 'connector_api_key' => 'required']);

        Livewire::test(CreateService::class)
            ->fillForm(['name' => 'Emby', 'key' => 'emby', 'type' => ServiceType::External, 'connector' => 'emby', 'connector_config.base_url' => 'ftp://emby.test', 'connector_api_key' => 'k'])
            ->call('create')
            ->assertHasFormErrors(['connector_config.base_url']);

        Livewire::test(CreateService::class)
            ->fillForm([
                'name' => 'Emby',
                'key' => 'emby',
                'type' => ServiceType::External,
                'connector' => 'emby',
                'connector_config.base_url' => self::EMBY_URL,
                'connector_config.public_url' => 'https://emby.example.com',
                'connector_config.template_user' => '0_VORLAGE',
                'connector_api_key' => 'first-emby-key',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $emby = Service::query()->where('key', 'emby')->firstOrFail();
        $this->assertSame('emby', $emby->connector);
        $this->assertSame('first-emby-key', $emby->connectorSetting('api_key'));
        $this->assertSame('0_VORLAGE', $emby->connectorSetting('template_user'));
        $raw = (string) Service::query()->toBase()->where('id', $emby->id)->value('connector_config');
        $this->assertStringNotContainsString('first-emby-key', $raw);
        $this->assertStringNotContainsString('0_VORLAGE', $raw);

        // Neither the key nor the snapshot go to the browser; an empty field keeps the key.
        $emby->update(['connector_config' => [...$emby->connector_config, 'template_snapshot' => ['source_name' => '0_VORLAGE', 'policy' => ['EnableAllFolders' => true], 'configuration' => []]]]);
        $edit = Livewire::test(EditService::class, ['record' => $emby->getRouteKey()]);
        $this->assertArrayNotHasKey('api_key', $edit->get('data.connector_config'));
        $this->assertArrayNotHasKey('template_snapshot', $edit->get('data.connector_config'));
        $edit->assertDontSee('first-emby-key')
            ->assertSee('All libraries')
            ->fillForm(['connector_config.use_snapshot' => true, 'connector_config.suspend_linked_users' => true])
            ->call('save')
            ->assertHasNoFormErrors();
        $emby->refresh();
        $this->assertSame('first-emby-key', $emby->connectorSetting('api_key'));
        $this->assertTrue($emby->connectorSetting('use_snapshot'));
        $this->assertTrue($emby->connectorSetting('suspend_linked_users'));
        $this->assertSame('0_VORLAGE', $emby->connectorSetting('template_snapshot.source_name'));

        // Crafted form data cannot write a snapshot.
        Livewire::test(EditService::class, ['record' => $emby->getRouteKey()])
            ->set('data.connector_config.template_snapshot', ['policy' => ['IsAdministrator' => true]])
            ->call('save');
        $this->assertSame('0_VORLAGE', $emby->refresh()->connectorSetting('template_snapshot.source_name'));
    }

    public function test_switching_from_wizarr_needs_a_new_key(): void
    {
        $service = Service::factory()->create(['key' => 'emby', 'connector' => 'wizarr', 'connector_config' => ['base_url' => 'http://wizarr:5690', 'api_key' => 'wizarr-key', 'server_id' => 1]]);

        Livewire::test(EditService::class, ['record' => $service->getRouteKey()])
            ->fillForm(['connector' => 'emby', 'connector_config.base_url' => self::EMBY_URL])
            ->call('save')
            ->assertHasFormErrors(['connector_api_key' => 'required']);

        $this->assertSame('wizarr-key', $service->refresh()->connectorSetting('api_key'));
    }

    public function test_test_connection_shows_the_server_without_secrets(): void
    {
        $this->addEmbyUser('0_VORLAGE');
        $this->addEmbyUser('anna.muster');
        $emby = $this->embyService();

        Livewire::test(EditService::class, ['record' => $emby->getRouteKey()])
            ->callAction('embyTestConnection')
            ->assertNotified('Connected with Test Emby');

        $this->assertSame(['GET /System/Info', 'GET /Users'], $this->embyCalls());

        $this->embyFailures['GET /System/Info'] = 401;
        Livewire::test(EditService::class, ['record' => $emby->getRouteKey()])
            ->callAction('embyTestConnection')
            ->assertNotified('No connection to Emby');
    }

    public function test_capture_template_stores_the_sanitised_snapshot_and_is_audited(): void
    {
        $this->addEmbyUser('0_VORLAGE', ['IsAdministrator' => true, 'IsDisabled' => true, 'EnableAllFolders' => false, 'EnabledFolders' => ['lib-a'], 'MaxParentalRating' => 12]);
        $emby = $this->embyService();

        Livewire::test(EditService::class, ['record' => $emby->getRouteKey()])
            ->callAction('embyCaptureTemplate')
            ->assertNotified('Template captured: 0_VORLAGE');

        $snapshot = $emby->refresh()->connectorSetting('template_snapshot');
        $this->assertFalse($snapshot['policy']['IsAdministrator']);
        $this->assertFalse($snapshot['policy']['IsDisabled']);
        $this->assertSame(['lib-a'], $snapshot['policy']['EnabledFolders']);
        $this->assertSame('emby-key', $emby->connectorSetting('api_key'));

        $audit = AuditLog::query()->where('action', AuditAction::ConnectorTemplateCaptured)->sole();
        $this->assertSame($this->admin->id, $audit->actor_id);
        $this->assertSame(['service' => 'emby', 'template' => '0_VORLAGE'], $audit->context);

        // Re-runnable; an unknown template user changes nothing.
        $emby->update(['connector_config' => [...$emby->connector_config, 'template_user' => 'gone']]);
        Livewire::test(EditService::class, ['record' => $emby->getRouteKey()])
            ->callAction('embyCaptureTemplate')
            ->assertNotified('Template not captured');
        $this->assertSame(['lib-a'], $emby->refresh()->connectorSetting('template_snapshot.policy.EnabledFolders'));
    }

    public function test_moderators_cannot_edit_the_service_or_run_its_actions(): void
    {
        $emby = $this->embyService();
        $moderator = User::factory()->create(['oidc_sub' => 'sub-mod']);
        $moderator->moderator_level = ModeratorLevel::Delete;
        $moderator->save();
        $this->actingAs($moderator);

        $this->get(EditService::getUrl(['record' => $emby]))->assertForbidden();

        Livewire::test(EditService::class, ['record' => $emby->getRouteKey()])->assertForbidden();
        $this->assertSame([], $this->embyCalls());
        $this->assertNull($emby->refresh()->connectorSetting('template_snapshot'));
    }

    public function test_an_invitation_with_the_emby_service_creates_the_emby_user_with_the_username(): void
    {
        $this->fakeIdentityProvider();
        $this->addEmbyUser('0_VORLAGE');
        $emby = $this->embyService();
        [, $token] = $this->invite(['service_ids' => [$emby->id]]);

        $this->join($token);
        $this->post(route('registrations.confirm', ['token' => $this->confirmToken()]))->assertOk();

        $person = User::query()->where('email', 'anna.muster@example.test')->sole();
        $account = ServiceAccount::query()->where('service_id', $emby->id)->sole();
        $this->assertSame(AccountStatus::Active, $account->status);
        $this->assertSame('anna.muster', $person->username);
        $this->assertNotNull($this->embyUserNamed('anna.muster'));
        $this->assertSame($this->embyUserNamed('anna.muster')['Id'] ?? null, $account->external_id);
        $this->assertSame('created', $account->connector_data['origin'] ?? null);
    }

    public function test_a_service_that_still_uses_wizarr_does_not_break_the_panel_or_the_portal(): void
    {
        $service = Service::factory()->create(['key' => 'old-media', 'connector' => 'wizarr-gone', 'connector_config' => ['api_key' => 'k']]);
        $user = User::factory()->create(['oidc_sub' => 'sub-u']);
        ServiceAccount::withoutEvents(fn () => ServiceAccount::factory()->for($user)->for($service)->create(['status' => AccountStatus::Active, 'external_id' => '10']));

        Livewire::test(EditService::class, ['record' => $service->getRouteKey()])->assertOk();
        $this->actingAs($user)->get('/')->assertOk();
    }
}
