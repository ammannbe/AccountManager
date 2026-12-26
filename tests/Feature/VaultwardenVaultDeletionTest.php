<?php

namespace Tests\Feature;

use App\Connectors\ConnectorException;
use App\Connectors\VaultwardenConnector;
use App\Enums\AccountStatus;
use App\Enums\AuditAction;
use App\Enums\ConnectorAction;
use App\Enums\ModeratorLevel;
use App\Filament\Resources\Services\Pages\EditService;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\RelationManagers\ServiceAccountsRelationManager;
use App\Filament\Resources\Users\RelationManagers\VaultwardenAccountActions;
use App\Models\AuditLog;
use App\Models\ConnectorRun;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\FakesVaultwarden;
use Tests\TestCase;

/**
 * «Delete vault in Vaultwarden»: only with allow_delete, only admins, the address typed in, the
 * extra tick for linked users, audited without the address.
 */
class VaultwardenVaultDeletionTest extends TestCase
{
    use FakesVaultwarden, RefreshDatabase;

    private User $admin;

    private User $anna;

    private Service $vault;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->fakeVaultwarden();
        $this->admin = User::factory()->admin()->create(['email' => 'admin@example.test']);
        $this->anna = User::factory()->create(['name' => 'Anna Muster', 'email' => 'anna.muster@example.test', 'oidc_sub' => 'sub-anna']);
        $this->vault = Service::factory()->create([
            'key' => 'vault',
            'name' => 'Vaultwarden',
            'access_group' => 'svc-vault',
            'connector' => VaultwardenConnector::KEY,
            'connector_config' => ['base_url' => self::VAULTWARDEN_URL, 'admin_token' => self::VAULTWARDEN_TOKEN, 'allow_delete' => true],
        ]);
        $this->actingAs($this->admin);
        Filament::setCurrentPanel('admin');
    }

    private function account(): ServiceAccount
    {
        $account = ServiceAccount::factory()->for($this->anna)->for($this->vault)->create(['status' => AccountStatus::Active])->refresh();
        $this->registerVaultwardenUser((string) $account->external_id);

        return $account;
    }

    /**
     * @return Testable<ServiceAccountsRelationManager>
     */
    private function manager(): Testable
    {
        return Livewire::test(ServiceAccountsRelationManager::class, ['ownerRecord' => $this->anna, 'pageClass' => EditUser::class]);
    }

    public function test_the_action_needs_the_service_setting(): void
    {
        $account = $this->account();
        $this->vault->update(['connector_config' => ['base_url' => self::VAULTWARDEN_URL, 'admin_token' => self::VAULTWARDEN_TOKEN]]);

        $this->manager()->assertActionHidden(TestAction::make('vaultwardenDeleteVault')->table($account->refresh()));

        // The connector refuses as well.
        $this->expectException(ConnectorException::class);
        app(VaultwardenConnector::class)->deleteVault($account->refresh());
    }

    public function test_the_setting_is_in_the_service_form(): void
    {
        $this->vault->update(['connector_config' => ['base_url' => self::VAULTWARDEN_URL, 'admin_token' => self::VAULTWARDEN_TOKEN]]);

        Livewire::test(EditService::class, ['record' => $this->vault->getRouteKey()])
            ->assertSee('Allow deleting vaults')
            ->fillForm(['connector_config.allow_delete' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue($this->vault->refresh()->connectorSetting('allow_delete'));
        $this->assertSame(self::VAULTWARDEN_TOKEN, $this->vault->connectorSetting('admin_token'));
    }

    public function test_the_dialog_names_the_person_and_needs_the_typed_address(): void
    {
        $account = $this->account();
        $id = (string) $account->external_id;
        $action = TestAction::make('vaultwardenDeleteVault')->table($account);

        $this->manager()
            ->assertActionVisible($action)
            ->mountAction($action)
            ->assertMountedActionModalSee('Anna Muster (anna.muster@example.test)')
            ->assertMountedActionModalSee('irrevocably')
            ->assertMountedActionModalDontSee('Also for linked users')
            ->callMountedAction()
            ->assertHasFormErrors(['confirm_email' => 'required']);

        $this->manager()
            ->callAction($action, ['confirm_email' => 'someone@example.test'])
            ->assertHasFormErrors(['confirm_email']);
        $this->assertArrayHasKey($id, $this->vaultwardenUsers);
        $this->assertNotContains("POST /admin/users/{$id}/delete", $this->vaultwardenCalls());

        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.json_encode($event->context);
        });
        $this->manager()
            ->callAction($action, ['confirm_email' => ' Anna.Muster@Example.test '])
            ->assertHasNoFormErrors()
            ->assertNotified('The vault was deleted in Vaultwarden.');

        $this->assertArrayNotHasKey($id, $this->vaultwardenUsers);
        $account->refresh();
        $this->assertNull($account->external_id);
        $this->assertSame('removed', $account->connector_data['state'] ?? null);
        $this->assertSame(AccountStatus::Active, $account->status);

        $entry = AuditLog::query()->where('action', AuditAction::ConnectorUserDeleted)->sole();
        $this->assertSame($this->admin->id, $entry->actor_id);
        $this->assertSame(['service' => 'vault', 'person_id' => $this->anna->id, 'external_id' => $id, 'linked' => false, 'deleted' => true], $entry->context);
        $this->assertStringNotContainsString('anna.muster', (string) json_encode($entry->context));

        $run = ConnectorRun::query()->latest('id')->firstOrFail();
        $this->assertSame(ConnectorAction::Deprovision, $run->action);
        $this->assertStringNotContainsString('anna.muster', (string) $run->message);
        $this->assertStringNotContainsString(self::VAULTWARDEN_TOKEN, (string) $run->message);
        $this->assertStringNotContainsString(self::VAULTWARDEN_TOKEN, implode("\n", $logged));
        $this->assertStringNotContainsString('jwt-', implode("\n", $logged));
    }

    public function test_linked_users_need_the_extra_tick(): void
    {
        $existing = $this->addVaultwardenUser('anna.muster@example.test');
        $account = ServiceAccount::factory()->for($this->anna)->for($this->vault)->create(['status' => AccountStatus::Active])->refresh();
        $this->assertSame('linked', $account->connector_data['origin'] ?? null);
        $action = TestAction::make('vaultwardenDeleteVault')->table($account);

        $this->manager()
            ->mountAction($action)
            ->assertMountedActionModalSee('Also for linked users')
            ->setActionData(['confirm_email' => 'anna.muster@example.test'])
            ->callMountedAction()
            ->assertHasFormErrors(['include_linked' => 'accepted']);
        $this->assertArrayHasKey($existing['id'], $this->vaultwardenUsers);

        $this->manager()
            ->callAction($action, ['confirm_email' => 'anna.muster@example.test', 'include_linked' => true])
            ->assertHasNoFormErrors();

        $this->assertArrayNotHasKey($existing['id'], $this->vaultwardenUsers);
        $this->assertTrue(AuditLog::query()->where('action', AuditAction::ConnectorUserDeleted)->sole()->context['linked'] ?? false);
    }

    public function test_the_connector_refuses_linked_users_without_the_tick(): void
    {
        $existing = $this->addVaultwardenUser('anna.muster@example.test');
        $account = ServiceAccount::factory()->for($this->anna)->for($this->vault)->create(['status' => AccountStatus::Active])->refresh();

        try {
            app(VaultwardenConnector::class)->deleteVault($account);
            $this->fail('Linked users need the tick.');
        } catch (ConnectorException $exception) {
            $this->assertTrue($exception->permanent);
        }

        $this->assertArrayHasKey($existing['id'], $this->vaultwardenUsers);
    }

    public function test_moderators_of_every_level_get_no_delete_action(): void
    {
        $account = $this->account();

        $moderators = [];

        foreach ([ModeratorLevel::Invite, ModeratorLevel::Manage, ModeratorLevel::Delete] as $level) {
            $moderator = User::factory()->create(['email' => "mod{$level->value}@example.test", 'oidc_sub' => "sub-mod-{$level->value}"]);
            $moderator->moderator_level = $level;
            $moderator->save();
            $moderators[] = [$level, $moderator];
        }

        foreach ($moderators as [$level, $moderator]) {
            $this->actingAs($moderator);

            // Level 1 does not see persons at all; the others see the access without the action.
            if ($level === ModeratorLevel::Invite) {
                $this->get(EditUser::getUrl(['record' => $this->anna]))->assertForbidden();

                continue;
            }

            $this->manager()->assertActionHidden(TestAction::make('vaultwardenDeleteVault')->table($account));
        }

        $this->assertArrayHasKey((string) $account->external_id, $this->vaultwardenUsers);
    }

    public function test_a_crafted_call_by_a_moderator_is_refused_on_the_server(): void
    {
        $account = $this->account();
        $moderator = User::factory()->create(['email' => 'mod@example.test', 'oidc_sub' => 'sub-mod']);
        $moderator->moderator_level = ModeratorLevel::Delete;
        $moderator->save();
        $this->actingAs($moderator);

        // The handler itself, like a crafted request past the hidden button.
        $action = VaultwardenAccountActions::deleteVault();

        $this->expectException(AuthorizationException::class);

        try {
            $action->call(['record' => $account, 'data' => ['confirm_email' => 'anna.muster@example.test']]);
        } finally {
            $this->assertArrayHasKey((string) $account->external_id, $this->vaultwardenUsers);
        }
    }
}
