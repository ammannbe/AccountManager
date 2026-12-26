<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\ConnectorAction;
use App\Enums\ConnectorRunStatus;
use App\Enums\ServiceType;
use App\Filament\Resources\ConnectorRuns\Pages\ListConnectorRuns;
use App\Filament\Resources\Services\Pages\CreateService;
use App\Filament\Resources\Services\Pages\EditService;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\RelationManagers\ServiceAccountsRelationManager;
use App\Jobs\RunConnector;
use App\Models\ConnectorRun;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class ConnectorAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Notification::fake();
        $this->admin = User::factory()->admin()->create();
        $this->actingAs($this->admin);
        Filament::setCurrentPanel('admin');
    }

    public function test_switching_the_connector_keeps_only_what_the_new_one_needs(): void
    {
        $emby = Service::factory()->create(['key' => 'emby', 'type' => ServiceType::External, 'connector' => 'emby', 'connector_config' => [
            'base_url' => 'http://emby:8096', 'api_key' => 'first-key', 'template_user' => '0_VORLAGE', 'template_snapshot' => ['policy' => []],
        ]]);

        Livewire::test(EditService::class, ['record' => $emby->getRouteKey()])
            ->assertDontSee('first-key')
            ->fillForm(['connector' => 'manual', 'connector_config.instructions' => 'Log in at emby.example.com'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['instructions' => 'Log in at emby.example.com'], $emby->refresh()->connector_config);
    }

    public function test_services_keep_the_default_connector(): void
    {
        Livewire::test(CreateService::class)
            ->fillForm(['name' => 'Recipes', 'key' => 'recipes', 'access_group' => 'svc-recipes'])
            ->call('create')
            ->assertHasNoFormErrors();

        $recipes = Service::query()->where('key', 'recipes')->firstOrFail();
        $this->assertSame('oidc-group', $recipes->connector);
        $this->assertNull($recipes->connector_config);
    }

    public function test_the_user_page_shows_the_connector_state_log_and_retry(): void
    {
        Queue::fake();
        $emby = Service::factory()->create(['name' => 'Emby', 'connector' => 'emby', 'access_group' => null, 'connector_config' => ['base_url' => 'http://emby:8096', 'api_key' => 'k']]);
        $user = User::factory()->create();
        $account = ServiceAccount::factory()->for($user)->for($emby)->create(['status' => AccountStatus::Active]);
        ConnectorRun::query()->firstOrFail()->update(['status' => ConnectorRunStatus::Failed, 'message' => 'Emby is not reachable: timeout']);

        $manager = fn () => Livewire::test(ServiceAccountsRelationManager::class, ['ownerRecord' => $user, 'pageClass' => EditUser::class]);

        // The person has no username yet, so the Emby user cannot be created.
        $manager()->assertOk()->assertSee('Username missing: set the username of the person, then «Retry»');

        $manager()->mountAction(TestAction::make('connectorLog')->table($account))
            ->assertMountedActionModalSee(['Provision', 'Emby is not reachable: timeout']);

        $manager()->callAction(TestAction::make('connectorRetry')->table($account));
        $this->assertSame(2, ConnectorRun::query()->where('action', ConnectorAction::Provision)->count());
        Queue::assertPushed(RunConnector::class, 2);

        // An existing Emby user: the admin enters its name or id.
        $manager()->callAction(TestAction::make('edit')->table($account), ['external_id' => 'juna'])->assertHasNoFormErrors();
        $this->assertSame('juna', $account->fresh()?->external_id);
    }

    public function test_the_user_page_shows_when_a_service_was_requested_and_approved(): void
    {
        $service = Service::factory()->create(['name' => 'Emby']);
        $user = User::factory()->create();
        $account = ServiceAccount::withoutEvents(fn (): ServiceAccount => ServiceAccount::factory()->for($user)->for($service)->create([
            'status' => AccountStatus::Active,
            'approved_at' => '2026-12-24 10:30:00',
            'created_at' => '2026-12-23 08:15:00',
        ]));

        Livewire::test(ServiceAccountsRelationManager::class, ['ownerRecord' => $user, 'pageClass' => EditUser::class])
            ->assertOk()
            ->assertCanRenderTableColumn('created_at')
            ->assertTableColumnFormattedStateSet('created_at', 'Dec 23, 2026 09:15:00', $account)
            ->assertTableColumnFormattedStateSet('approved_at', 'Dec 24, 2026 11:30:00', $account);
    }

    public function test_the_user_page_shows_the_linked_emby_user_and_a_pending_manual_suspend(): void
    {
        $emby = Service::factory()->create(['name' => 'Emby', 'connector' => 'emby', 'access_group' => null, 'connector_config' => ['base_url' => 'http://emby:8096', 'api_key' => 'k']]);
        $user = User::factory()->create();
        $data = ['source' => 'emby', 'state' => 'active', 'matched_id' => 'abc10', 'origin' => 'linked'];
        $account = ServiceAccount::withoutEvents(fn (): ServiceAccount => ServiceAccount::factory()->for($user)->for($emby)->create([
            'status' => AccountStatus::Active,
            'external_id' => 'abc10',
            'external_username' => 'juna',
            'connector_data' => $data,
        ]));

        $manager = fn () => Livewire::test(ServiceAccountsRelationManager::class, ['ownerRecord' => $user, 'pageClass' => EditUser::class]);

        $manager()->assertOk()->assertSee('Linked with Emby user juna (ID abc10)')->assertDontSee('Failed');

        $account->forceFill(['status' => AccountStatus::Suspended, 'connector_data' => $data + ['manual_suspend' => true]])->saveQuietly();
        $manager()->assertSee('Not disabled in Emby: disable juna by hand');

        // The user only sees the plain state in the portal.
        $account->forceFill(['status' => AccountStatus::Active, 'connector_data' => $data])->saveQuietly();
        $this->actingAs($user)->get('/')->assertOk()->assertSee('Account created')->assertDontSee('Linked with Emby user');
    }

    public function test_accounts_of_services_with_the_default_connector_have_no_connector_actions(): void
    {
        $user = User::factory()->create();
        $account = ServiceAccount::factory()->for($user)->for(Service::factory()->create())->create();

        Livewire::test(ServiceAccountsRelationManager::class, ['ownerRecord' => $user, 'pageClass' => EditUser::class])
            ->assertActionHidden(TestAction::make('connectorRetry')->table($account))
            ->assertActionHidden(TestAction::make('connectorLog')->table($account));
    }

    public function test_failed_runs_are_retried_from_the_connector_log(): void
    {
        Queue::fake();
        $service = Service::factory()->create(['name' => 'Minecraft', 'connector' => 'manual']);
        ServiceAccount::factory()->for($service)->create(['status' => AccountStatus::Active]);
        $run = ConnectorRun::query()->firstOrFail();
        $run->update(['status' => ConnectorRunStatus::Failed, 'message' => 'Boom']);

        Livewire::test(ListConnectorRuns::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$run])
            ->assertSee('Boom')
            ->callAction(TestAction::make('retry')->table($run));

        $this->assertSame(ConnectorRunStatus::Pending, $run->fresh()?->status);
        Queue::assertPushed(RunConnector::class, 2);
    }
}
