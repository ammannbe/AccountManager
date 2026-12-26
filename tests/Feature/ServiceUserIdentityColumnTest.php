<?php

namespace Tests\Feature;

use App\Accounts\PersonRegister;
use App\Connectors\EmbyConnector;
use App\Connectors\VaultwardenConnector;
use App\Filament\Resources\ServiceUsers\Pages\ListServiceUsers;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\RelationManagers\ServiceUsersRelationManager;
use App\Models\Service;
use App\Models\ServiceUser;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Tables\Columns\IconColumn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The «Identity provider» column and filter of «Users per service»: app rows are linked or not,
 * rows a connector lists (Emby, Vaultwarden) have no such link and show a dash.
 */
class ServiceUserIdentityColumnTest extends TestCase
{
    use RefreshDatabase;

    private ServiceUser $appLinked;

    private ServiceUser $appLocal;

    private ServiceUser $embyRow;

    private ServiceUser $vaultRow;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->admin()->create(['email' => 'admin@example.test']));
        Filament::setCurrentPanel('admin');
        $app = Service::factory()->create(['key' => 'shop', 'name' => 'Shoppinglist']);
        $emby = Service::factory()->create(['key' => 'emby', 'name' => 'Emby', 'access_group' => null, 'connector' => EmbyConnector::KEY, 'connector_config' => []]);
        $vault = Service::factory()->create(['key' => 'vault', 'name' => 'Vaultwarden', 'connector' => VaultwardenConnector::KEY, 'connector_config' => []]);
        $this->appLinked = $this->row($app, '1', 'Test Linked', 'sub-linked');
        $this->appLocal = $this->row($app, '2', 'Test Local');
        $this->embyRow = $this->row($emby, str_repeat('a', 32), 'Test Emby');
        $this->vaultRow = $this->row($vault, '0f8fad5b-d9cb-469f-a165-70867728950e', 'Test Vault');
    }

    private function row(Service $service, string $id, string $name, ?string $sub = null): ServiceUser
    {
        return ServiceUser::query()->create(['service_id' => $service->id, 'external_id' => $id, 'name' => $name, 'oidc_sub' => $sub, 'synced_at' => now()]);
    }

    public function test_the_column_shows_a_dash_for_services_without_an_identity_provider_link(): void
    {
        $this->assertTrue($this->appLinked->identityLinked());
        $this->assertFalse($this->appLocal->identityLinked());
        $this->assertNull($this->embyRow->identityLinked());
        $this->assertNull($this->vaultRow->identityLinked());

        Livewire::test(ListServiceUsers::class)
            ->assertTableColumnExists('linked', fn ($column): bool => $column->getLabel() === 'Identity provider')
            ->assertTableColumnStateSet('linked', 'linked', $this->appLinked)
            ->assertTableColumnStateSet('linked', 'local', $this->appLocal)
            ->assertTableColumnExists('linked', fn (IconColumn $column): bool => $column->getState() === 'none' && $column->getColor('none') === 'gray', $this->embyRow)
            ->assertTableColumnExists('linked', fn (IconColumn $column): bool => $column->getState() === 'none', $this->vaultRow)
            ->assertTableColumnExists('linked', fn (IconColumn $column): bool => $column->getColor('local') === 'danger', $this->appLocal)
            ->assertSee('Emby is not linked to the identity provider; the connector lists its users.')
            ->assertSee('Linked to the identity provider: the account in the app is linked to the identity provider.')
            ->assertSee('Not linked to the identity provider: local account in the app.');
    }

    public function test_the_filter_only_covers_app_rows(): void
    {
        Livewire::test(ListServiceUsers::class)
            ->filterTable('linked', false)
            ->assertCanSeeTableRecords([$this->appLocal])
            ->assertCanNotSeeTableRecords([$this->appLinked, $this->embyRow, $this->vaultRow])
            ->filterTable('linked', true)
            ->assertCanSeeTableRecords([$this->appLinked])
            ->assertCanNotSeeTableRecords([$this->appLocal, $this->embyRow, $this->vaultRow])
            ->resetTableFilters()
            ->assertCanSeeTableRecords([$this->appLinked, $this->appLocal, $this->embyRow, $this->vaultRow]);
    }

    public function test_the_person_page_uses_the_same_rule(): void
    {
        $person = User::factory()->create(['email' => 'test.person@example.test']);

        foreach ([$this->appLocal, $this->embyRow] as $row) {
            app(PersonRegister::class)->assign($row, $person);
        }

        Livewire::test(ServiceUsersRelationManager::class, ['ownerRecord' => $person, 'pageClass' => EditUser::class])
            ->assertTableColumnStateSet('linked', 'local', $this->appLocal)
            ->assertTableColumnExists('linked', fn (IconColumn $column): bool => $column->getState() === 'none', $this->embyRow)
            ->assertSee('Emby is not linked to the identity provider; the connector lists its users.');
    }
}
