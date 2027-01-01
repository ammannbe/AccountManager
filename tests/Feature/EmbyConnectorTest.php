<?php

namespace Tests\Feature;

use App\Accounts\Access;
use App\Connectors\ConnectorException;
use App\Connectors\Connectors;
use App\Connectors\Emby\EmbyClient;
use App\Connectors\EmbyConnector;
use App\Enums\AccountStatus;
use App\Enums\AuditAction;
use App\Enums\ConnectorAction;
use App\Enums\ConnectorRunStatus;
use App\Jobs\RunConnector;
use App\Models\AuditLog;
use App\Models\ConnectorRun;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\User;
use App\Notifications\ConnectorFailed;
use App\Notifications\ManualSetupNeeded;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\FakesEmby;
use Tests\TestCase;

/**
 * The Emby connector (App\Connectors\EmbyConnector) against a fake Emby server (Http::fake()).
 */
class EmbyConnectorTest extends TestCase
{
    use FakesEmby, RefreshDatabase;

    private User $admin;

    private User $anna;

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
        $this->admin = User::factory()->admin()->create();
        $this->anna = User::factory()->create(['first_name' => 'Anna', 'last_name' => 'Muster', 'oidc_sub' => 'sub-anna']);
        $this->anna->forceFill(['username' => 'anna.muster'])->save();
        $this->template = $this->addEmbyUser('0_VORLAGE', [
            'IsAdministrator' => true,
            'IsDisabled' => true,
            'IsHidden' => true,
            'EnableAllFolders' => false,
            'EnabledFolders' => ['lib-kids', 'lib-movies'],
            'MaxParentalRating' => 12,
            'EnableContentDownloading' => false,
            'AuthenticationProviderId' => 'Emby.Server.Implementations.Library.DefaultAuthenticationProvider',
            'EnabledDevices' => ['template-device'],
            'EnableAllDevices' => false,
        ], ['Configuration' => ['AudioLanguagePreference' => 'ger', 'SubtitleLanguagePreference' => 'ger']]);
        $this->emby = Service::factory()->create([
            'key' => 'emby',
            'name' => 'Emby',
            'url' => 'https://emby.example.com',
            'access_group' => null,
            'connector' => EmbyConnector::KEY,
            'connector_config' => ['base_url' => self::EMBY_URL, 'api_key' => 'emby-key', 'template_user' => '0_VORLAGE'],
        ]);
    }

    private function grant(?User $user = null, AccountStatus $status = AccountStatus::Active): ServiceAccount
    {
        return ServiceAccount::factory()->for($user ?? $this->anna)->for($this->emby)->create(['status' => $status]);
    }

    private function lastRun(): ConnectorRun
    {
        return ConnectorRun::query()->latest('id')->firstOrFail();
    }

    public function test_provisioning_creates_the_user_with_the_username_template_and_a_random_password(): void
    {
        $account = $this->grant()->refresh();
        $user = $this->embyUserNamed('anna.muster');

        $this->assertNotNull($user);
        $this->assertSame($user['Id'], $account->external_id);
        $this->assertSame('anna.muster', $account->external_username);
        $this->assertSame('created', $account->connector_data['origin'] ?? null);
        $this->assertSame('emby', $account->connector_data['source'] ?? null);
        $this->assertSame(ConnectorRunStatus::Succeeded, $this->lastRun()->status);
        $this->assertStringContainsString('template (live)', (string) $this->lastRun()->message);

        // Created, then the password right away, then the template.
        $this->assertSame([
            'GET /Users',
            'GET /Users',
            'GET /Users/'.$this->template['Id'],
            'POST /Users/New',
            'POST /Users/'.$user['Id'].'/Password',
            'POST /Users/'.$user['Id'].'/Policy',
            'POST /Users/'.$user['Id'].'/Configuration',
        ], $this->embyCalls());

        // Template: libraries and limits as they are, never admin, never disabled, no own fields.
        $this->assertFalse($user['Policy']['IsAdministrator']);
        $this->assertFalse($user['Policy']['IsDisabled']);
        $this->assertSame(['lib-kids', 'lib-movies'], $user['Policy']['EnabledFolders']);
        $this->assertFalse($user['Policy']['EnableAllFolders']);
        $this->assertSame(12, $user['Policy']['MaxParentalRating']);
        $this->assertTrue($user['Policy']['IsHidden']);
        $this->assertTrue($user['Policy']['EnableAllDevices']);
        $this->assertArrayNotHasKey('EnabledDevices', $user['Policy']);
        $this->assertArrayNotHasKey('AuthenticationProviderId', $user['Policy']);
        $this->assertSame('ger', $user['Configuration']['AudioLanguagePreference']);

        // The random password is long and stored nowhere.
        [$password] = $this->embyPasswords();
        $this->assertGreaterThanOrEqual(32, strlen($password));
        $this->assertDatabaseNotContains($password);
        $this->assertStringNotContainsString($password, (string) json_encode($account->connector_data));
        $this->assertStringNotContainsString($password, (string) $this->lastRun()->message);

        $audit = AuditLog::query()->where('action', AuditAction::ConnectorUserCreated)->sole();
        $this->assertNull($audit->actor_id);
        $this->assertSame(['service' => 'emby', 'person_id' => $this->anna->id, 'external_id' => $user['Id'], 'template' => 'live'], $audit->context);
    }

    public function test_a_person_without_username_gets_no_emby_account_and_the_admins_one_mail(): void
    {
        $bob = User::factory()->create(['name' => 'Bob Ohne', 'oidc_sub' => 'sub-bob']);
        $account = $this->grant($bob);

        $run = $this->lastRun();
        $this->assertSame(ConnectorRunStatus::Failed, $run->status);
        $this->assertStringContainsString('Benutzername fehlt', (string) $run->message);
        $this->assertNotContains('POST /Users/New', $this->embyCalls());
        $this->assertSame(1, $run->attempts);
        Notification::assertSentToTimes($this->admin, ConnectorFailed::class, 1);
        $this->assertSame('Username missing: set the username of the person, then «Retry»', app(Connectors::class)->status($account->refresh())?->adminLabel);
    }

    public function test_an_existing_emby_user_with_the_same_name_is_never_taken_over(): void
    {
        $existing = $this->addEmbyUser('Anna.Muster', extra: ['LastLoginDate' => '2026-12-01T10:00:00Z']);
        $account = $this->grant()->refresh();

        $run = $this->lastRun();
        $this->assertSame(ConnectorRunStatus::Failed, $run->status);
        $this->assertStringContainsString('existiert bereits', (string) $run->message);
        $this->assertStringContainsString('ID im Dienst', (string) $run->message);
        $this->assertNull($account->external_id);
        $this->assertNotContains('POST /Users/New', $this->embyCalls());
        $this->assertNotContains('POST /Users/'.$existing['Id'].'/Password', $this->embyCalls());
        $this->assertNotContains('POST /Users/'.$existing['Id'].'/Policy', $this->embyCalls());
    }

    public function test_a_retry_after_a_lost_answer_continues_with_the_created_user(): void
    {
        Queue::fake();
        $account = $this->grant();
        // The previous attempt created the user, but the answer got lost.
        $account->mergeConnectorData(['source' => 'emby', 'creating' => 'anna.muster', 'origin' => 'created'])->save();
        $created = $this->addEmbyUser('anna.muster');

        (new RunConnector($this->lastRun()))->withFakeQueueInteractions()->handle(app(Connectors::class));

        $this->assertSame($created['Id'], $account->refresh()->external_id);
        $this->assertNotContains('POST /Users/New', $this->embyCalls());
        $this->assertCount(2, $this->embyUsers);
        $this->assertNull($account->connector_data['creating'] ?? null);
    }

    public function test_a_failed_setup_removes_the_new_user_and_the_retry_creates_it_once(): void
    {
        Queue::fake();
        $this->embyFailures['POST /Users/{id}/Policy'] = [503];
        $account = $this->grant();
        $job = (new RunConnector($this->lastRun()))->withFakeQueueInteractions();

        try {
            $job->handle(app(Connectors::class));
            $this->fail('A server error must be retried.');
        } catch (ConnectorException $exception) {
            $this->assertFalse($exception->permanent);
        }

        // No Emby user is left without the template.
        $this->assertNull($this->embyUserNamed('anna.muster'));
        $this->assertNull($account->refresh()->external_id);

        (new RunConnector($this->lastRun()))->withFakeQueueInteractions()->handle(app(Connectors::class));

        $this->assertNotNull($this->embyUserNamed('anna.muster'));
        $this->assertSame($this->embyUserNamed('anna.muster')['Id'] ?? null, $account->refresh()->external_id);
        $this->assertCount(2, $this->embyUsers);
    }

    public function test_the_snapshot_is_used_when_switched_on_or_the_template_user_is_gone(): void
    {
        $snapshot = app(EmbyConnector::class)->captureTemplate($this->emby);
        $this->assertSame('0_VORLAGE', $snapshot['source_name']);
        $this->assertFalse($snapshot['policy']['IsAdministrator']);

        // The template user changes in Emby: with use_snapshot the stored settings win.
        $this->embyUsers[$this->template['Id']]['Policy']['MaxParentalRating'] = 18;
        $this->emby->update(['connector_config' => [...$this->emby->connector_config, 'use_snapshot' => true]]);
        $this->grant();
        $this->assertSame(12, $this->embyUserNamed('anna.muster')['Policy']['MaxParentalRating'] ?? null);
        $this->assertStringContainsString('template (snapshot)', (string) $this->lastRun()->message);

        // Without use_snapshot, but the template user was deleted: the snapshot as fallback.
        $this->emby->update(['connector_config' => [...$this->emby->connector_config, 'use_snapshot' => false]]);
        unset($this->embyUsers[$this->template['Id']]);
        $carla = User::factory()->create(['oidc_sub' => 'sub-carla']);
        $carla->forceFill(['username' => 'carla.beispiel'])->save();
        $this->grant($carla);
        $this->assertSame(12, $this->embyUserNamed('carla.beispiel')['Policy']['MaxParentalRating'] ?? null);
    }

    public function test_without_any_template_no_user_is_created(): void
    {
        unset($this->embyUsers[$this->template['Id']]);
        $this->grant();

        $this->assertSame(ConnectorRunStatus::Failed, $this->lastRun()->status);
        $this->assertStringContainsString('Emby-Vorlage fehlt', (string) $this->lastRun()->message);
        $this->assertNotContains('POST /Users/New', $this->embyCalls());
    }

    public function test_suspending_disables_the_user_stops_its_sessions_and_resuming_enables_it(): void
    {
        $account = $this->grant()->refresh();
        $id = (string) $account->external_id;
        $this->embySessions = [['Id' => 'session-1', 'UserId' => $id], ['Id' => 'session-2', 'UserId' => 'someone-else']];

        app(Access::class)->suspend($account, 'Test');

        $this->assertTrue($this->embyUsers[$id]['Policy']['IsDisabled']);
        // The rest of the policy stays.
        $this->assertSame(['lib-kids', 'lib-movies'], $this->embyUsers[$id]['Policy']['EnabledFolders']);
        $this->assertContains('POST /Sessions/session-1/Playing/Stop', $this->embyCalls());
        $this->assertNotContains('POST /Sessions/session-2/Playing/Stop', $this->embyCalls());
        $this->assertStringContainsString('Stopped 1 session(s)', (string) $this->lastRun()->message);
        $this->assertSame('Account disabled', app(Connectors::class)->status($account->refresh())?->label);

        app(Access::class)->reactivate($account->refresh());

        $this->assertFalse($this->embyUsers[$id]['Policy']['IsDisabled']);
        $this->assertSame('active', $account->refresh()->connector_data['state'] ?? null);
        $this->assertSame(1, AuditLog::query()->where('action', AuditAction::ConnectorUserSuspended)->count());
        $this->assertSame(1, AuditLog::query()->where('action', AuditAction::ConnectorUserResumed)->count());
    }

    public function test_removing_the_access_deletes_a_created_user(): void
    {
        $account = $this->grant()->refresh();
        $id = (string) $account->external_id;

        $account->delete();

        $this->assertArrayNotHasKey($id, $this->embyUsers);
        $this->assertContains('DELETE /Users/'.$id, $this->embyCalls());
        $audit = AuditLog::query()->where('action', AuditAction::ConnectorUserDeleted)->sole();
        $this->assertSame($id, $audit->context['external_id'] ?? null);
        $this->assertTrue($audit->context['deleted'] ?? null);
    }

    public function test_deleting_the_person_deletes_the_created_user(): void
    {
        $id = (string) $this->grant()->refresh()->external_id;

        $this->anna->delete();

        $this->assertArrayNotHasKey($id, $this->embyUsers);
    }

    /**
     * An admin entered an existing Emby user («ID in the service»).
     */
    private function linked(string $entered = 'juna'): ServiceAccount
    {
        $this->addEmbyUser('juna');

        return ServiceAccount::factory()->for($this->anna)->for($this->emby)->create([
            'status' => AccountStatus::Active,
            'external_id' => $entered,
        ])->refresh();
    }

    public function test_an_entered_emby_user_is_linked_and_never_created_or_deleted(): void
    {
        $account = $this->linked();
        $juna = $this->embyUserNamed('juna');
        $this->assertNotNull($juna);

        $this->assertSame($juna['Id'], $account->external_id);
        $this->assertSame('juna', $account->external_username);
        $this->assertSame('linked', $account->connector_data['origin'] ?? null);
        $this->assertNotContains('POST /Users/New', $this->embyCalls());
        $this->assertSame('Linked with Emby user juna (ID '.$juna['Id'].')', app(Connectors::class)->status($account)?->adminLabel);

        $account->delete();

        $this->assertArrayHasKey($juna['Id'], $this->embyUsers);
        $this->assertNotContains('DELETE /Users/'.$juna['Id'], $this->embyCalls());
        $this->assertStringContainsString('not deleted (not created by the connector)', (string) $this->lastRun()->message);
    }

    public function test_an_entered_name_is_looked_up_by_name_and_never_sent_as_a_user_id(): void
    {
        $dominik = $this->addEmbyUser('dominik');
        $account = ServiceAccount::factory()->for($this->anna)->for($this->emby)->create(['status' => AccountStatus::Active, 'external_id' => 'dominik'])->refresh();

        $this->assertSame($dominik['Id'], $account->external_id);
        $this->assertSame('linked', $account->connector_data['origin'] ?? null);
        $this->assertNotContains('GET /Users/dominik', $this->embyCalls());
    }

    public function test_only_guids_count_as_emby_user_ids(): void
    {
        $this->assertTrue(EmbyClient::isUserId('c109c3f1f98d47d0b9c1809136f63940'));
        $this->assertTrue(EmbyClient::isUserId('C109C3F1-F98D-47D0-B9C1-809136F63940'));
        $this->assertFalse(EmbyClient::isUserId('dominik'));
        $this->assertFalse(EmbyClient::isUserId('c109c3f1f98d47d0b9c1809136f6394'));
        $this->assertFalse(EmbyClient::isUserId('../Users'));
    }

    public function test_an_entered_id_resolves_too_and_an_unknown_value_fails_for_good(): void
    {
        $juna = $this->addEmbyUser('juna');
        $account = ServiceAccount::factory()->for($this->anna)->for($this->emby)->create(['status' => AccountStatus::Active, 'external_id' => $juna['Id']])->refresh();
        $this->assertSame('juna', $account->external_username);

        $bob = User::factory()->create(['oidc_sub' => 'sub-bob']);
        $unknown = ServiceAccount::factory()->for($bob)->for($this->emby)->create(['status' => AccountStatus::Active, 'external_id' => 'nobody'])->refresh();
        $this->assertSame(ConnectorRunStatus::Failed, $this->lastRun()->status);
        $this->assertStringContainsString('Emby-User "nobody" nicht gefunden', (string) $this->lastRun()->message);
        $this->assertSame('nobody', $unknown->external_id);
    }

    public function test_linked_users_are_only_disabled_with_the_setting_and_admins_never(): void
    {
        $account = $this->linked();
        $id = (string) $account->external_id;

        app(Access::class)->suspend($account, 'Test');

        $this->assertFalse($this->embyUsers[$id]['Policy']['IsDisabled']);
        $this->assertSame(ConnectorRunStatus::Manual, $this->lastRun()->status);
        Notification::assertSentTo($this->admin, ManualSetupNeeded::class, fn (ManualSetupNeeded $mail): bool => $mail->action === ConnectorAction::Suspend);
        $this->assertSame('Not disabled in Emby: disable juna by hand', app(Connectors::class)->status($account->refresh())?->adminLabel);

        app(Access::class)->reactivate($account->refresh());
        Notification::assertSentTo($this->admin, ManualSetupNeeded::class, fn (ManualSetupNeeded $mail): bool => $mail->action === ConnectorAction::Resume);

        $this->emby->update(['connector_config' => [...$this->emby->connector_config, 'suspend_linked_users' => true]]);
        app(Access::class)->suspend($account->refresh(), 'Test');
        $this->assertTrue($this->embyUsers[$id]['Policy']['IsDisabled']);

        app(Access::class)->reactivate($account->refresh());
        $this->assertFalse($this->embyUsers[$id]['Policy']['IsDisabled']);

        // An Emby administrator is never disabled automatically.
        $this->embyUsers[$id]['Policy']['IsAdministrator'] = true;
        app(Access::class)->suspend($account->refresh(), 'Test');
        $this->assertFalse($this->embyUsers[$id]['Policy']['IsDisabled']);
        $this->assertSame(ConnectorRunStatus::Manual, $this->lastRun()->status);
        $this->assertStringContainsString('Emby administrator', (string) $this->lastRun()->message);
    }

    public function test_a_created_user_deleted_in_emby_is_created_again_on_resume(): void
    {
        $account = $this->grant()->refresh();
        app(Access::class)->suspend($account, 'Test');
        unset($this->embyUsers[(string) $account->refresh()->external_id]);

        app(Access::class)->reactivate($account->refresh());

        $this->assertNotNull($this->embyUserNamed('anna.muster'));
        $this->assertSame($this->embyUserNamed('anna.muster')['Id'] ?? null, $account->refresh()->external_id);
    }

    public function test_the_portal_shows_the_state_and_the_open_link(): void
    {
        $this->grant();

        $this->actingAs($this->anna)->get('/')
            ->assertOk()
            ->assertSee('Account created')
            ->assertSee('https://emby.example.com')
            ->assertSee('Username: anna.muster')
            ->assertDontSee('Emby user anna.muster (ID');
    }

    public function test_a_rejected_api_key_fails_right_away_without_a_user(): void
    {
        $this->emby->update(['connector_config' => [...$this->emby->connector_config, 'api_key' => 'wrong']]);
        $this->embyFailures['GET /Users'] = 401;
        $this->grant();

        $this->assertSame(ConnectorRunStatus::Failed, $this->lastRun()->status);
        $this->assertStringContainsString('HTTP 401', (string) $this->lastRun()->message);
        $this->assertStringNotContainsString('wrong', (string) $this->lastRun()->message);
    }

    public function test_a_missing_configuration_fails_right_away(): void
    {
        $this->emby->update(['connector_config' => ['base_url' => self::EMBY_URL]]);
        $this->grant();

        $this->assertSame(ConnectorRunStatus::Failed, $this->lastRun()->status);
        $this->assertSame([], $this->embyCalls());
    }

    /**
     * No column of the database holds the value (plain or in the JSON of a row).
     */
    private function assertDatabaseNotContains(string $value): void
    {
        foreach (['service_accounts', 'connector_runs', 'audit_logs', 'services', 'jobs', 'failed_jobs'] as $table) {
            foreach (DB::table($table)->get() as $row) {
                $this->assertStringNotContainsString($value, (string) json_encode($row), "Found in {$table}.");
            }
        }
    }
}
