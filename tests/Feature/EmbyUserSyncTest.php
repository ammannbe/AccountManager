<?php

namespace Tests\Feature;

use App\Accounts\PersonRegister;
use App\Connectors\EmbyConnector;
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
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\PendingCommand;
use Livewire\Livewire;
use Tests\Concerns\FakesEmby;
use Tests\TestCase;

/**
 * Emby users in «Users per service» (App\Connectors\Emby\EmbyUserSync through connectors:check).
 */
class EmbyUserSyncTest extends TestCase
{
    use FakesEmby, RefreshDatabase;

    private Service $emby;

    /**
     * @var array<string, mixed>
     */
    private array $template;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->fakeEmby();
        $this->template = $this->addEmbyUser('0_VORLAGE', ['IsDisabled' => true]);
        $this->emby = Service::factory()->create([
            'key' => 'emby',
            'name' => 'Emby',
            'access_group' => null,
            'connector' => EmbyConnector::KEY,
            'connector_config' => ['base_url' => self::EMBY_URL, 'api_key' => 'emby-key', 'template_user' => '0_VORLAGE', 'hidden_users' => ['Service-Account']],
        ]);
    }

    private function check(): void
    {
        $command = $this->artisan('connectors:check');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->assertSuccessful()->run();
    }

    public function test_emby_users_are_listed_without_the_template_and_hidden_users(): void
    {
        $juna = $this->addEmbyUser('juna', extra: ['LastLoginDate' => '2026-12-20T18:30:00.0000000Z', 'DateCreated' => '2025-03-01T08:00:00.0000000Z']);
        $this->addEmbyUser('service-account');
        $this->addEmbyUser('neverlogged', extra: ['LastLoginDate' => '0001-01-01T00:00:00.0000000Z']);

        $this->check();

        $rows = ServiceUser::query()->where('service_id', $this->emby->id)->orderBy('name')->get();
        $this->assertSame(['juna', 'neverlogged'], $rows->pluck('name')->all());
        $row = $rows->firstOrFail();
        $this->assertSame($juna['Id'], $row->external_id);
        $this->assertNull($row->email);
        $this->assertNull($row->oidc_sub);
        $this->assertSame('2026-12-20 18:30', $row->last_login_at?->utc()->format('Y-m-d H:i'));
        $this->assertSame('2025-03-01', $row->external_created_at?->format('Y-m-d'));
        $this->assertNull($rows->last()?->last_login_at);
        $this->assertNull(ServiceUser::query()->where('external_id', $this->template['Id'])->first());
    }

    public function test_deleted_emby_users_disappear_and_stored_links_stay(): void
    {
        $juna = $this->addEmbyUser('juna');
        $bob = $this->addEmbyUser('bob');
        $this->check();

        $person = User::factory()->create(['name' => 'Juna Beispiel', 'email' => null, 'email_verified_at' => null]);
        app(PersonRegister::class)->assign(ServiceUser::query()->where('external_id', $juna['Id'])->sole(), $person);
        unset($this->embyUsers[$bob['Id']]);
        $this->embyUsers[$juna['Id']]['Name'] = 'juna.b';

        $this->check();

        $row = ServiceUser::query()->where('service_id', $this->emby->id)->sole();
        $this->assertSame($juna['Id'], $row->external_id);
        $this->assertSame('juna.b', $row->name);
        $this->assertSame($person->id, $row->user_id);
        $this->assertSame(LinkSource::Manual, $row->link_source);
        $this->assertTrue(User::query()->whereKey($person->id)->exists());
    }

    public function test_rows_of_emby_users_with_an_access_get_its_person(): void
    {
        $anna = User::factory()->create(['oidc_sub' => 'sub-anna']);
        $juna = $this->addEmbyUser('juna');
        ServiceAccount::withoutEvents(fn () => ServiceAccount::factory()->for($anna)->for($this->emby)->create([
            'status' => AccountStatus::Active,
            'external_id' => $juna['Id'],
            'connector_data' => ['source' => 'emby', 'origin' => 'linked', 'matched_id' => $juna['Id'], 'state' => 'active'],
        ]));

        $this->check();

        $row = ServiceUser::query()->where('external_id', $juna['Id'])->sole();
        $this->assertSame($anna->id, $row->user_id);
        $this->assertSame(LinkSource::Auto, $row->link_source);
        $this->assertSame($anna->id, $row->linkedUser()?->id);
    }

    public function test_the_list_shows_emby_rows_without_the_app_user_deletion(): void
    {
        $this->addEmbyUser('juna');
        $this->check();
        $row = ServiceUser::query()->where('service_id', $this->emby->id)->sole();
        $this->actingAs(User::factory()->admin()->create());
        Filament::setCurrentPanel('admin');

        Livewire::test(ListServiceUsers::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$row])
            ->assertActionHidden(TestAction::make('deleteInApp')->table($row))
            ->assertActionVisible(TestAction::make('importPerson')->table($row));

        // Also a crafted call is refused without asking anyone.
        $result = app(AppUserDeletion::class)->delete($row);
        $this->assertSame(AppUserDeletionOutcome::Failed, $result->outcome);
        $this->assertTrue(ServiceUser::query()->whereKey($row->id)->exists());
        $this->assertSame(['GET /Users'], $this->embyCalls());
    }

    public function test_importing_an_emby_row_creates_a_listed_person_without_address(): void
    {
        $this->addEmbyUser('juna');
        $this->check();
        $row = ServiceUser::query()->where('service_id', $this->emby->id)->sole();

        $result = app(PersonRegister::class)->import($row);

        $this->assertCount(1, $result->created);
        $person = $row->refresh()->user;
        $this->assertNotNull($person);
        $this->assertNull($person->email);
        $this->assertSame('juna', $person->name);
    }

    public function test_a_service_without_url_or_key_is_skipped(): void
    {
        $this->emby->update(['connector_config' => ['template_user' => '0_VORLAGE']]);

        $this->check();

        $this->assertSame([], $this->embyCalls());
    }
}
