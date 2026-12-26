<?php

namespace Tests\Feature;

use App\Accounts\Access;
use App\Connectors\EmbyConnector;
use App\Enums\AccountStatus;
use App\Enums\AuditAction;
use App\Enums\ConnectorRunStatus;
use App\Enums\ModeratorLevel;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\RelationManagers\ServiceAccountsRelationManager;
use App\Models\AuditLog;
use App\Models\ConnectorRun;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Concerns\FakesEmby;
use Tests\TestCase;

/**
 * Emby for persons without an email address (listed only, no portal login): granted in the panel
 * for a service with requires_email = false, provisioned without any mail, and «Set initial
 * password» shows a random password once to the staff member.
 */
class EmbyWithoutEmailTest extends TestCase
{
    use FakesEmby, RefreshDatabase;

    private User $admin;

    private User $listed;

    private Service $emby;

    protected function setUp(): void
    {
        parent::setUp();

        // Real notifications: the central skip must drop every mail to the person.
        Mail::fake();
        $this->fakeEmby();
        $this->addEmbyUser('0_VORLAGE');
        $this->admin = User::factory()->admin()->create();
        $this->listed = User::factory()->create(['name' => 'Opa Beispiel', 'email' => null, 'email_verified_at' => null, 'oidc_sub' => null]);
        $this->listed->forceFill(['username' => 'opa.beispiel'])->save();
        $this->emby = Service::factory()->create([
            'key' => 'emby',
            'name' => 'Emby',
            'access_group' => null,
            'requires_email' => false,
            'connector' => EmbyConnector::KEY,
            'connector_config' => ['base_url' => self::EMBY_URL, 'api_key' => 'emby-key', 'template_user' => '0_VORLAGE'],
        ]);
        $this->actingAs($this->admin);
        Filament::setCurrentPanel('admin');
    }

    private function manager(?User $owner = null): mixed
    {
        return Livewire::test(ServiceAccountsRelationManager::class, ['ownerRecord' => $owner ?? $this->listed, 'pageClass' => EditUser::class]);
    }

    private function grantInPanel(): ServiceAccount
    {
        $this->manager()->callAction(TestAction::make('create')->table(), ['service_id' => $this->emby->id, 'status' => AccountStatus::Active->value])->assertHasNoFormErrors();

        return ServiceAccount::query()->where('user_id', $this->listed->id)->where('service_id', $this->emby->id)->sole()->refresh();
    }

    public function test_a_listed_person_gets_an_emby_account_without_any_mail(): void
    {
        $account = $this->grantInPanel();

        $this->assertNotNull($this->embyUserNamed('opa.beispiel'));
        $this->assertSame($this->embyUserNamed('opa.beispiel')['Id'] ?? null, $account->external_id);
        $this->assertSame(ConnectorRunStatus::Succeeded, ConnectorRun::query()->latest('id')->firstOrFail()->status);

        $id = (string) $account->external_id;
        app(Access::class)->suspend($account, 'Test', $this->admin);
        $this->assertTrue($this->embyUsers[$id]['Policy']['IsDisabled']);
        app(Access::class)->reactivate($account->refresh(), null, $this->admin);
        $this->assertFalse($this->embyUsers[$id]['Policy']['IsDisabled']);

        // Deleting the person: the snapshot has no address and the created user goes.
        $this->listed->delete();
        $this->assertArrayNotHasKey($id, $this->embyUsers);
        $this->assertSame(ConnectorRunStatus::Succeeded, ConnectorRun::query()->latest('id')->firstOrFail()->status);

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_the_service_needs_requires_email_off_for_listed_persons(): void
    {
        $this->emby->update(['requires_email' => true]);

        $this->manager()->callAction(TestAction::make('create')->table(), ['service_id' => $this->emby->id, 'status' => AccountStatus::Active->value])
            ->assertHasFormErrors(['service_id']);

        $this->assertSame([], array_values(array_filter($this->embyCalls(), fn (string $call): bool => $call === 'POST /Users/New')));
    }

    public function test_staff_set_an_initial_password_shown_once_and_stored_nowhere(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.' '.json_encode($event->context);
        });
        $account = $this->grantInPanel();
        $runs = ConnectorRun::query()->count();
        $this->manager()->assertActionHidden(TestAction::make('passwordHint')->table($account));

        $manager = $this->manager()->callAction(TestAction::make('initialPassword')->table($account));

        $password = array_slice($this->embyPasswords(), -1)[0];
        $this->assertMatchesRegularExpression('/^[A-Za-z2-9]{5}(-[A-Za-z2-9]{5}){3}$/', $password);
        $this->assertNotContains($password, array_slice($this->embyPasswords(), 0, -1));
        $manager->assertMountedActionModalSee([$password, 'opa.beispiel']);

        $audit = AuditLog::query()->where('action', AuditAction::ConnectorPasswordSet)->sole();
        $this->assertSame($this->admin->id, $audit->actor_id);
        $this->assertSame(['service' => 'emby', 'person_id' => $this->listed->id, 'initial' => true], $audit->context);
        $this->assertSame($runs, ConnectorRun::query()->count());

        foreach ($logged as $line) {
            $this->assertStringNotContainsString($password, $line);
        }

        foreach (['service_accounts', 'connector_runs', 'audit_logs', 'jobs', 'failed_jobs', 'cache', 'users', 'services'] as $table) {
            foreach (DB::table($table)->get() as $row) {
                $this->assertStringNotContainsString($password, (string) json_encode($row), "Found in {$table}.");
            }
        }

        $this->assertStringNotContainsString($password, (string) json_encode(session()->all()));
        Mail::assertNothingSent();
    }

    public function test_moderators_who_manage_the_person_may_set_it_and_persons_with_a_login_keep_the_portal(): void
    {
        $account = $this->grantInPanel();
        $moderator = User::factory()->create(['oidc_sub' => 'sub-mod']);
        $moderator->moderator_level = ModeratorLevel::Manage;
        $moderator->save();
        $this->actingAs($moderator);

        $this->manager()->callAction(TestAction::make('initialPassword')->table($account));
        $this->assertSame(1, AuditLog::query()->where('action', AuditAction::ConnectorPasswordSet)->where('actor_id', $moderator->id)->count());

        // A person with a login sets it in the portal: no initial password from the staff.
        $this->actingAs($this->admin);
        $anna = User::factory()->create(['oidc_sub' => 'sub-anna']);
        $anna->forceFill(['username' => 'anna.muster'])->save();
        $annas = ServiceAccount::factory()->for($anna)->for($this->emby)->create(['status' => AccountStatus::Active])->refresh();
        $this->manager($anna)
            ->assertActionHidden(TestAction::make('initialPassword')->table($annas))
            ->assertActionVisible(TestAction::make('passwordHint')->table($annas));
    }

    public function test_a_failure_in_emby_shows_no_password(): void
    {
        $account = $this->grantInPanel();
        $this->embyFailures['POST /Users/{id}/Password'] = 500;

        $this->manager()->callAction(TestAction::make('initialPassword')->table($account))
            ->assertNotified('The password could not be set in Emby. Please try again later.');

        $this->assertSame(0, AuditLog::query()->where('action', AuditAction::ConnectorPasswordSet)->count());
    }
}
