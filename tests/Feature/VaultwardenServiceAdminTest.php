<?php

namespace Tests\Feature;

use App\Connectors\VaultwardenConnector;
use App\Enums\AccountStatus;
use App\Enums\AuditAction;
use App\Enums\ModeratorLevel;
use App\Enums\ServiceType;
use App\Filament\Resources\Services\Pages\CreateService;
use App\Filament\Resources\Services\Pages\EditService;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\RelationManagers\ServiceAccountsRelationManager;
use App\Models\AuditLog;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Concerns\FakesVaultwarden;
use Tests\TestCase;

/**
 * The Vaultwarden connector in the panel: service form (encrypted admin token), «Test
 * connection», «Resend invitation», portal status and who may use them.
 */
class VaultwardenServiceAdminTest extends TestCase
{
    use FakesVaultwarden, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->fakeVaultwarden();
        $this->admin = User::factory()->admin()->create(['email' => 'admin@example.test']);
        $this->actingAs($this->admin);
        Filament::setCurrentPanel('admin');
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function vaultService(array $config = []): Service
    {
        return Service::factory()->create([
            'key' => 'vault',
            'name' => 'Vaultwarden',
            'url' => 'https://vault.example.test',
            'access_group' => 'svc-vault',
            'connector' => VaultwardenConnector::KEY,
            'connector_config' => $config + ['base_url' => self::VAULTWARDEN_URL, 'admin_token' => self::VAULTWARDEN_TOKEN],
        ]);
    }

    private function storedToken(Service $service): mixed
    {
        return Service::query()->findOrFail($service->id)->connectorSetting('admin_token');
    }

    public function test_admins_configure_the_connector_and_the_token_never_reaches_the_browser(): void
    {
        Livewire::test(CreateService::class)
            ->fillForm(['name' => 'Vaultwarden', 'key' => 'vault', 'type' => ServiceType::Oidc, 'connector' => 'vaultwarden'])
            ->call('create')
            ->assertHasFormErrors(['connector_config.base_url' => 'required', 'connector_api_key' => 'required']);

        Livewire::test(CreateService::class)
            ->fillForm(['name' => 'Vaultwarden', 'key' => 'vault', 'type' => ServiceType::Oidc, 'connector' => 'vaultwarden', 'connector_config.base_url' => 'ftp://vault.test', 'connector_api_key' => 't'])
            ->call('create')
            ->assertHasFormErrors(['connector_config.base_url']);

        Livewire::test(CreateService::class)
            ->fillForm([
                'name' => 'Vaultwarden',
                'key' => 'vault',
                'type' => ServiceType::Oidc,
                'access_group' => 'svc-vault',
                'connector' => 'vaultwarden',
                'connector_config.base_url' => self::VAULTWARDEN_URL,
                'connector_config.public_url' => 'https://vault.example.test',
                'connector_api_key' => 'first-admin-token',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $vault = Service::query()->where('key', 'vault')->firstOrFail();
        $this->assertSame('vaultwarden', $vault->connector);
        $this->assertSame('first-admin-token', $vault->connectorSetting('admin_token'));
        $this->assertNull($vault->connectorSetting('api_key'));
        $raw = (string) Service::query()->toBase()->where('id', $vault->id)->value('connector_config');
        $this->assertStringNotContainsString('first-admin-token', $raw);

        // The token never goes to the browser; an empty field keeps it.
        $edit = Livewire::test(EditService::class, ['record' => $vault->getRouteKey()]);
        $this->assertArrayNotHasKey('admin_token', $edit->get('data.connector_config'));
        $edit->assertDontSee('first-admin-token')
            ->assertSee('Admin token')
            ->fillForm(['connector_config.suspend_linked_users' => true])
            ->call('save')
            ->assertHasNoFormErrors();
        $vault->refresh();
        $this->assertSame('first-admin-token', $vault->connectorSetting('admin_token'));
        $this->assertTrue($vault->connectorSetting('suspend_linked_users'));

        // A new token replaces it; a crafted config value is ignored.
        Livewire::test(EditService::class, ['record' => $vault->getRouteKey()])
            ->fillForm(['connector_api_key' => 'second-admin-token'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('second-admin-token', $vault->refresh()->connectorSetting('admin_token'));

        Livewire::test(EditService::class, ['record' => $vault->getRouteKey()])
            ->set('data.connector_config.admin_token', 'crafted-token')
            ->call('save');
        $this->assertSame('second-admin-token', $this->storedToken($vault));
    }

    public function test_switching_from_emby_needs_the_admin_token(): void
    {
        $service = Service::factory()->create(['key' => 'vault', 'connector' => 'emby', 'connector_config' => ['base_url' => 'http://emby.test:8096', 'api_key' => 'emby-key', 'template_user' => 'x']]);

        Livewire::test(EditService::class, ['record' => $service->getRouteKey()])
            ->fillForm(['connector' => 'vaultwarden', 'connector_config.base_url' => self::VAULTWARDEN_URL])
            ->call('save')
            ->assertHasFormErrors(['connector_api_key' => 'required']);

        $this->assertSame('emby', $service->refresh()->connector);
    }

    public function test_test_connection_logs_in_and_counts_the_users_without_secrets(): void
    {
        $this->addVaultwardenUser('anna@example.test');
        $this->addVaultwardenUser('ben@example.test', registered: false);
        $vault = $this->vaultService();

        Livewire::test(EditService::class, ['record' => $vault->getRouteKey()])
            ->callAction('vaultwardenTestConnection')
            ->assertNotified('Connected with Vaultwarden');

        $this->assertSame(['POST /admin', 'GET /admin/users'], $this->vaultwardenCalls());

        $vault->update(['connector_config' => ['base_url' => self::VAULTWARDEN_URL, 'admin_token' => 'wrong-token-789']]);
        $page = Livewire::test(EditService::class, ['record' => $vault->getRouteKey()])
            ->callAction('vaultwardenTestConnection')
            ->assertNotified('No connection to Vaultwarden');
        $page->assertDontSee('wrong-token-789');
    }

    public function test_resend_invitation_is_offered_for_open_invitations_only(): void
    {
        $vault = $this->vaultService();
        $anna = User::factory()->create(['email' => 'anna@example.test', 'oidc_sub' => 'sub-anna']);
        $account = ServiceAccount::factory()->for($anna)->for($vault)->create(['status' => AccountStatus::Active])->refresh();
        $this->assertSame('invited', $account->connector_data['state'] ?? null);
        $manager = fn () => Livewire::test(ServiceAccountsRelationManager::class, ['ownerRecord' => $anna, 'pageClass' => EditUser::class]);

        $manager()->callAction(TestAction::make('vaultwardenResendInvitation')->table($account))
            ->assertNotified('Vaultwarden sent the invitation again.');

        $this->assertContains("POST /admin/users/{$account->external_id}/invite/resend", $this->vaultwardenCalls());
        $entry = AuditLog::query()->where('action', AuditAction::ConnectorUserInvited)->latest('id')->firstOrFail();
        $this->assertSame($this->admin->id, $entry->actor_id);
        $this->assertTrue($entry->context['resent'] ?? false);

        $this->registerVaultwardenUser((string) $account->external_id);
        $this->artisan('connectors:check');
        $manager()->assertActionHidden(TestAction::make('vaultwardenResendInvitation')->table($account->refresh()));
    }

    public function test_the_portal_shows_the_invitation_and_the_active_account(): void
    {
        $vault = $this->vaultService(['public_url' => 'https://vault.example.test/']);
        $anna = User::factory()->create(['email' => 'anna@example.test', 'oidc_sub' => 'sub-anna']);
        $account = ServiceAccount::factory()->for($anna)->for($vault)->create(['status' => AccountStatus::Active])->refresh();

        $this->actingAs($anna)->get(route('portal'))
            ->assertOk()
            ->assertSee('Invitation open – please register through the mail')
            ->assertSee('https://vault.example.test/')
            ->assertDontSee((string) $account->external_id);

        $this->registerVaultwardenUser((string) $account->external_id);
        $this->artisan('connectors:check');

        $this->actingAs($anna)->get(route('portal'))
            ->assertOk()
            ->assertSee('Account active')
            ->assertSee('Open Vaultwarden');
    }

    public function test_moderators_cannot_edit_the_service_or_run_the_vaultwarden_actions(): void
    {
        $vault = $this->vaultService(['allow_delete' => true]);
        $anna = User::factory()->create(['email' => 'anna@example.test', 'oidc_sub' => 'sub-anna']);
        $account = ServiceAccount::factory()->for($anna)->for($vault)->create(['status' => AccountStatus::Active])->refresh();
        $calls = count($this->vaultwardenCalls());

        $moderator = User::factory()->create(['email' => 'mod@example.test', 'oidc_sub' => 'sub-mod']);
        $moderator->moderator_level = ModeratorLevel::Delete;
        $moderator->save();
        $this->actingAs($moderator);

        $this->get(EditService::getUrl(['record' => $vault]))->assertForbidden();
        Livewire::test(EditService::class, ['record' => $vault->getRouteKey()])->assertForbidden();

        Livewire::test(ServiceAccountsRelationManager::class, ['ownerRecord' => $anna, 'pageClass' => EditUser::class])
            ->assertActionHidden(TestAction::make('vaultwardenResendInvitation')->table($account))
            ->assertActionHidden(TestAction::make('vaultwardenDeleteVault')->table($account));

        $this->assertCount($calls, $this->vaultwardenCalls());
        $this->assertNotNull($account->refresh()->external_id);
    }
}
