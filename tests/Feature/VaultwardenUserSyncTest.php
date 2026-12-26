<?php

namespace Tests\Feature;

use App\Accounts\PersonRegister;
use App\Connectors\VaultwardenConnector;
use App\Enums\AccountStatus;
use App\Enums\AppUserDeletionOutcome;
use App\Enums\LinkSource;
use App\Filament\Resources\ServiceUsers\Pages\ListServiceUsers;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\ServiceUser;
use App\Models\User;
use App\Webhooks\AppUserDeletion;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\PendingCommand;
use Livewire\Livewire;
use Tests\Concerns\FakesVaultwarden;
use Tests\TestCase;

/**
 * The Vaultwarden users in «Users per service» (connectors:check → Vaultwarden\VaultwardenUserSync).
 */
class VaultwardenUserSyncTest extends TestCase
{
    use FakesVaultwarden, RefreshDatabase;

    private Service $vault;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->fakeVaultwarden();
        $this->vault = Service::factory()->create([
            'key' => 'vault',
            'name' => 'Vaultwarden',
            'access_group' => 'svc-vault',
            'connector' => VaultwardenConnector::KEY,
            'connector_config' => ['base_url' => self::VAULTWARDEN_URL, 'admin_token' => self::VAULTWARDEN_TOKEN],
        ]);
    }

    private function check(): void
    {
        $command = $this->artisan('connectors:check');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->assertSuccessful();
    }

    public function test_vaultwarden_users_are_listed_without_the_vault_keys(): void
    {
        $juna = $this->addVaultwardenUser('Juna.Beispiel@example.test');
        $this->addVaultwardenUser('pending@example.test', registered: false);

        $this->check();

        $rows = ServiceUser::query()->where('service_id', $this->vault->id)->orderBy('email')->get();
        $this->assertSame(['juna.beispiel@example.test', 'pending@example.test'], $rows->pluck('email')->all());
        $row = $rows->first();
        $this->assertSame($juna['id'], $row?->external_id);
        $this->assertSame('Juna.Beispiel', $row->name);
        $this->assertNull($row->oidc_sub);
        $this->assertSame('2026-12-20', $row->last_login_at?->toDateString());
        $this->assertSame('2026-03-04', $row->external_created_at?->toDateString());
        $this->assertNull($rows->last()?->name);
        $this->assertNull($rows->last()->last_login_at);

        $stored = json_encode(DB::table('service_users')->get());
        $this->assertStringNotContainsString('secret', (string) $stored);
    }

    public function test_rows_are_matched_by_address_and_deleted_users_disappear(): void
    {
        $person = User::factory()->create(['email' => 'juna.beispiel@example.test']);
        $juna = $this->addVaultwardenUser('juna.beispiel@example.test');
        $bob = $this->addVaultwardenUser('bob@example.test');
        $this->check();

        $row = ServiceUser::query()->withMatchedUser()->where('external_id', $juna['id'])->sole();
        $this->assertSame($person->id, $row->matched_user_id);

        $other = User::factory()->create(['email' => 'bob.private@example.test']);
        app(PersonRegister::class)->assign(ServiceUser::query()->where('external_id', $bob['id'])->sole(), $other);
        unset($this->vaultwardenUsers[$juna['id']]);
        $this->check();

        $remaining = ServiceUser::query()->where('service_id', $this->vault->id)->sole();
        $this->assertSame($bob['id'], $remaining->external_id);
        $this->assertSame($other->id, $remaining->user_id);
        $this->assertSame(LinkSource::Manual, $remaining->link_source);
        $this->assertTrue(User::query()->whereKey($person->id)->exists());
    }

    public function test_rows_of_vaultwarden_users_with_an_access_get_its_person(): void
    {
        $anna = User::factory()->create(['email' => 'anna@example.test', 'oidc_sub' => 'sub-anna']);
        $other = $this->addVaultwardenUser('anna.private@example.test');
        $account = ServiceAccount::factory()->for($anna)->for($this->vault)->create(['status' => AccountStatus::Active, 'external_id' => $other['id']]);
        $this->assertSame($other['id'], $account->refresh()->external_id);

        $this->check();

        $row = ServiceUser::query()->where('external_id', $other['id'])->sole();
        $this->assertSame($anna->id, $row->user_id);
        $this->assertSame(LinkSource::Auto, $row->link_source);
    }

    public function test_the_list_shows_vaultwarden_rows_without_the_app_user_deletion(): void
    {
        $this->addVaultwardenUser('juna@example.test');
        $this->check();
        $row = ServiceUser::query()->where('service_id', $this->vault->id)->sole();
        $this->assertTrue($row->listedByConnector());
        $this->actingAs(User::factory()->admin()->create());
        Filament::setCurrentPanel('admin');

        Livewire::test(ListServiceUsers::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$row])
            ->assertActionHidden(TestAction::make('deleteInApp')->table($row))
            ->assertActionVisible(TestAction::make('importPerson')->table($row));

        // Also a crafted call is refused without asking anyone.
        $calls = count($this->vaultwardenCalls());
        $result = app(AppUserDeletion::class)->delete($row);
        $this->assertSame(AppUserDeletionOutcome::Failed, $result->outcome);
        $this->assertTrue(ServiceUser::query()->whereKey($row->id)->exists());
        $this->assertCount($calls, $this->vaultwardenCalls());
    }

    public function test_a_service_without_url_or_token_is_skipped(): void
    {
        $this->vault->update(['connector_config' => ['base_url' => self::VAULTWARDEN_URL]]);
        $this->addVaultwardenUser('juna@example.test');

        $this->check();

        $this->assertSame([], $this->vaultwardenCalls());
        $this->assertSame(0, ServiceUser::query()->count());
    }
}
