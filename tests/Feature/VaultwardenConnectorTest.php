<?php

namespace Tests\Feature;

use App\Accounts\Access;
use App\Connectors\ConnectorException;
use App\Connectors\Connectors;
use App\Connectors\VaultwardenConnector;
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
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\PendingCommand;
use Tests\Concerns\FakesVaultwarden;
use Tests\TestCase;

/**
 * The Vaultwarden connector (App\Connectors\VaultwardenConnector) against a fake admin API.
 */
class VaultwardenConnectorTest extends TestCase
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
        $this->anna = User::factory()->create(['name' => 'Anna Muster', 'email' => 'Anna.Muster@example.test', 'oidc_sub' => 'sub-anna']);
        $this->vault = Service::factory()->create([
            'key' => 'vault',
            'name' => 'Vaultwarden',
            'url' => 'https://vault.example.test',
            'access_group' => 'svc-vault',
            'connector' => VaultwardenConnector::KEY,
            'connector_config' => ['base_url' => self::VAULTWARDEN_URL, 'admin_token' => self::VAULTWARDEN_TOKEN],
        ]);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function configure(array $config): void
    {
        $this->vault->update(['connector_config' => $config + ($this->vault->connector_config ?? [])]);
    }

    private function grant(AccountStatus $status = AccountStatus::Active, ?string $externalId = null): ServiceAccount
    {
        return ServiceAccount::factory()->for($this->anna)->for($this->vault)->create(['status' => $status, 'external_id' => $externalId]);
    }

    private function check(): PendingCommand
    {
        $command = $this->artisan('connectors:check');
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }

    private function lastRun(): ConnectorRun
    {
        return ConnectorRun::query()->latest('id')->firstOrFail();
    }

    /**
     * Calls to the user endpoints only (without the login).
     *
     * @return list<string>
     */
    private function userCalls(): array
    {
        return array_values(array_filter($this->vaultwardenCalls(), fn (string $call): bool => $call !== 'POST /admin'));
    }

    public function test_access_invites_the_verified_address_once(): void
    {
        $account = $this->grant()->refresh();

        $invited = $this->vaultwardenUserWithMail('anna.muster@example.test');
        $this->assertNotNull($invited);
        $this->assertSame($invited['id'], $account->external_id);
        $this->assertSame(['source' => 'vaultwarden', 'origin' => 'created', 'state' => 'invited'], array_intersect_key($account->connector_data ?? [], array_flip(['source', 'origin', 'state'])));
        $this->assertArrayNotHasKey('inviting', $account->connector_data ?? []);
        $this->assertSame(['GET /admin/users/by-mail/anna.muster%40example.test', 'POST /admin/invite'], $this->userCalls());
        $this->assertSame(ConnectorRunStatus::Succeeded, $this->lastRun()->status);
        $this->assertStringNotContainsString('example.test', (string) $this->lastRun()->message);

        $audit = AuditLog::query()->where('action', AuditAction::ConnectorUserInvited)->sole();
        $this->assertSame(['service' => 'vault', 'person_id' => $this->anna->id, 'external_id' => $invited['id']], $audit->context);

        // «Retry» (or approving again) never sends a second invitation.
        app(Connectors::class)->resync($account);
        $this->assertSame(1, collect($this->vaultwardenCalls())->filter(fn (string $call): bool => $call === 'POST /admin/invite')->count());
        $this->assertSame('invited', $account->refresh()->connector_data['state'] ?? null);
        $this->assertCount(1, $this->vaultwardenUsers);

        $status = app(Connectors::class)->status($account);
        $this->assertSame('Invitation open – please register through the mail', $status?->label);
        $this->assertSame('https://vault.example.test', $status->url);
    }

    public function test_an_existing_vaultwarden_user_with_the_address_is_linked_not_invited(): void
    {
        $existing = $this->addVaultwardenUser('anna.muster@example.test');

        $account = $this->grant()->refresh();

        $this->assertSame($existing['id'], $account->external_id);
        $this->assertSame('linked', $account->connector_data['origin'] ?? null);
        $this->assertSame('active', $account->connector_data['state'] ?? null);
        $this->assertNotContains('POST /admin/invite', $this->vaultwardenCalls());
        $this->assertTrue(AuditLog::query()->where('action', AuditAction::ConnectorUserLinked)->exists());
        $this->assertSame('Account active', app(Connectors::class)->status($account)?->label);
        $this->assertSame('Linked with Vaultwarden user anna.muster@example.test', app(Connectors::class)->status($account)->adminLabel);
    }

    public function test_a_lost_answer_of_the_invitation_is_taken_over_on_the_retry(): void
    {
        // The first attempt sent the invitation (Vaultwarden created the user) but the answer got lost.
        $account = ServiceAccount::withoutEvents(fn (): ServiceAccount => $this->grant());
        $account->forceFill(['connector_data' => ['source' => 'vaultwarden', 'inviting' => 'anna.muster@example.test']])->save();
        $invited = $this->addVaultwardenUser('anna.muster@example.test', registered: false);

        app(VaultwardenConnector::class)->provision($account->refresh());

        $this->assertSame($invited['id'], $account->external_id);
        $this->assertSame('created', $account->connector_data['origin'] ?? null);
        $this->assertNotContains('POST /admin/invite', $this->vaultwardenCalls());
    }

    public function test_a_parallel_invitation_conflict_is_resolved_by_the_address(): void
    {
        $this->vaultwardenFailures['GET /admin/users/by-mail/{mail}'] = [404];
        $existing = $this->addVaultwardenUser('anna.muster@example.test', registered: false);

        $account = $this->grant()->refresh();

        $this->assertSame($existing['id'], $account->external_id);
        $this->assertSame(['GET /admin/users/by-mail/anna.muster%40example.test', 'POST /admin/invite', 'GET /admin/users/by-mail/anna.muster%40example.test'], $this->userCalls());
    }

    public function test_the_check_notices_the_registration_and_deleted_users(): void
    {
        $account = $this->grant()->refresh();
        $runs = ConnectorRun::query()->count();

        $this->check()->assertSuccessful();
        $this->assertSame($runs, ConnectorRun::query()->count(), 'No change, no run.');

        $this->registerVaultwardenUser((string) $account->external_id);
        $this->check()->assertSuccessful();

        $account->refresh();
        $this->assertSame('active', $account->connector_data['state'] ?? null);
        $this->assertArrayHasKey('registered_at', $account->connector_data ?? []);
        $this->assertSame(ConnectorAction::Check, $this->lastRun()->action);
        $this->assertStringContainsString('invited → active', (string) $this->lastRun()->message);
        $this->assertSame('Account active', app(Connectors::class)->status($account)?->label);

        // Disabled in Vaultwarden by someone else: shown as disabled, never enabled by the connector.
        $this->vaultwardenUsers[(string) $account->external_id]['userEnabled'] = false;
        $this->check()->assertSuccessful();
        $this->assertSame('disabled', $account->refresh()->connector_data['state'] ?? null);
        $this->assertSame('Disabled', app(Connectors::class)->status($account)?->label);

        // Deleted in Vaultwarden.
        $this->vaultwardenUsers = [];
        $this->check()->assertSuccessful();
        $account->refresh();
        $this->assertNull($account->external_id);
        $this->assertSame('removed', $account->connector_data['state'] ?? null);
        $this->assertStringContainsString('does not exist anymore', (string) $this->lastRun()->message);
    }

    public function test_suspending_disables_and_signs_out_and_lifting_enables_again(): void
    {
        $account = $this->grant()->refresh();
        $id = (string) $account->external_id;
        $this->registerVaultwardenUser($id);
        $before = count($this->vaultwardenCalls());

        app(Access::class)->suspend($account, 'Test', $this->admin);

        $calls = array_slice($this->vaultwardenCalls(), $before);
        $this->assertSame(["GET /admin/users/{$id}", "POST /admin/users/{$id}/disable", "POST /admin/users/{$id}/deauth"], $calls);
        $this->assertFalse($this->vaultwardenUsers[$id]['userEnabled']);
        $this->assertSame('suspended', $account->refresh()->connector_data['state'] ?? null);
        $this->assertTrue(AuditLog::query()->where('action', AuditAction::ConnectorUserSuspended)->exists());

        app(Access::class)->reactivate($account->refresh(), null, $this->admin);

        $this->assertTrue($this->vaultwardenUsers[$id]['userEnabled']);
        $this->assertSame('active', $account->refresh()->connector_data['state'] ?? null);
        $this->assertTrue(AuditLog::query()->where('action', AuditAction::ConnectorUserResumed)->exists());
        $this->assertNotContains("POST /admin/users/{$id}/delete", $this->vaultwardenCalls());
    }

    public function test_linked_users_are_only_disabled_with_the_setting(): void
    {
        $existing = $this->addVaultwardenUser('anna.muster@example.test');
        $account = $this->grant()->refresh();

        app(Access::class)->suspend($account, 'Test', $this->admin);

        $this->assertTrue($this->vaultwardenUsers[$existing['id']]['userEnabled']);
        $this->assertSame(ConnectorRunStatus::Manual, $this->lastRun()->status);
        Notification::assertSentTo($this->admin, ManualSetupNeeded::class, fn (ManualSetupNeeded $mail): bool => $mail->action === ConnectorAction::Suspend);
        $this->assertTrue($account->refresh()->connector_data['manual_suspend'] ?? false);

        app(Access::class)->reactivate($account->refresh(), null, $this->admin);
        $this->assertSame(ConnectorRunStatus::Manual, $this->lastRun()->status);
        $this->assertNotContains("POST /admin/users/{$existing['id']}/enable", $this->vaultwardenCalls());

        $this->configure(['suspend_linked_users' => true]);
        app(Access::class)->suspend($account->refresh(), 'Test', $this->admin);
        $this->assertFalse($this->vaultwardenUsers[$existing['id']]['userEnabled']);
        $this->assertContains("POST /admin/users/{$existing['id']}/deauth", $this->vaultwardenCalls());
    }

    public function test_removing_the_access_never_deletes_the_vault(): void
    {
        $account = $this->grant()->refresh();
        $id = (string) $account->external_id;
        $this->registerVaultwardenUser($id);

        $account->delete();

        $this->assertArrayHasKey($id, $this->vaultwardenUsers);
        $this->assertFalse($this->vaultwardenUsers[$id]['userEnabled']);
        $this->assertContains("POST /admin/users/{$id}/deauth", $this->vaultwardenCalls());
        $this->assertNotContains("POST /admin/users/{$id}/delete", $this->vaultwardenCalls());
        $this->assertStringContainsString('not deleted', (string) $this->lastRun()->message);
        $this->assertSame(ConnectorAction::Deprovision, $this->lastRun()->action);
    }

    public function test_deleting_the_person_disables_an_open_invitation_but_never_deletes(): void
    {
        $account = $this->grant()->refresh();
        $id = (string) $account->external_id;

        $this->anna->delete();

        $this->assertArrayHasKey($id, $this->vaultwardenUsers);
        $this->assertFalse($this->vaultwardenUsers[$id]['userEnabled']);
        $this->assertNotContains("POST /admin/users/{$id}/delete", $this->vaultwardenCalls());
    }

    public function test_removing_a_linked_user_mails_the_admins_and_changes_nothing(): void
    {
        $existing = $this->addVaultwardenUser('anna.muster@example.test');
        $account = $this->grant()->refresh();
        $before = count($this->vaultwardenCalls());

        $account->delete();

        $this->assertSame([], array_slice($this->vaultwardenCalls(), $before));
        $this->assertTrue($this->vaultwardenUsers[$existing['id']]['userEnabled']);
        $this->assertSame(ConnectorRunStatus::Manual, $this->lastRun()->status);
        Notification::assertSentTo($this->admin, ManualSetupNeeded::class, fn (ManualSetupNeeded $mail): bool => $mail->action === ConnectorAction::Suspend);
    }

    public function test_an_entered_id_or_address_links_that_user(): void
    {
        $other = $this->addVaultwardenUser('anna.private@example.test');

        $account = $this->grant(externalId: 'anna.private@example.test')->refresh();

        $this->assertSame($other['id'], $account->external_id);
        $this->assertSame('linked', $account->connector_data['origin'] ?? null);
        $this->assertNotContains('POST /admin/invite', $this->vaultwardenCalls());

        $unknown = ServiceAccount::factory()->for(User::factory()->create())->for($this->vault)->create(['status' => AccountStatus::Active, 'external_id' => '6c1f0000-0000-4000-8000-000000000000']);
        $this->assertSame(ConnectorRunStatus::Failed, $this->lastRun()->status);
        $this->assertSame('6c1f0000-0000-4000-8000-000000000000', $unknown->refresh()->external_id);
    }

    public function test_a_rejected_token_fails_right_away_and_mails_the_admins(): void
    {
        $this->configure(['admin_token' => 'wrong-token-456']);
        Queue::fake();
        $this->grant();
        $run = $this->lastRun();

        $job = (new RunConnector($run))->withFakeQueueInteractions();
        $job->handle(app(Connectors::class));

        $job->assertFailed();
        $this->assertStringContainsString('rejected the admin token', (string) $run->refresh()->message);
        $this->assertStringNotContainsString('wrong-token-456', (string) $run->message);

        // The queue then calls failed(): the run fails and the admins get a mail.
        $job->failed(ConnectorException::permanent((string) $run->message));
        $this->assertSame(ConnectorRunStatus::Failed, $run->refresh()->status);
        Notification::assertSentTo($this->admin, ConnectorFailed::class);
    }

    public function test_server_errors_are_retried(): void
    {
        $this->vaultwardenFailures['POST /admin/invite'] = 503;
        Queue::fake();
        $this->grant();
        $run = $this->lastRun();

        $job = (new RunConnector($run))->withFakeQueueInteractions();

        try {
            $job->handle(app(Connectors::class));
            $this->fail('Server errors must be retried.');
        } catch (ConnectorException $exception) {
            $this->assertFalse($exception->permanent);
        }

        $job->assertNotFailed();
        $this->assertSame(ConnectorRunStatus::Pending, $run->refresh()->status);
        Notification::assertNotSentTo($this->admin, ConnectorFailed::class);
    }

    public function test_nothing_is_called_without_a_configuration(): void
    {
        $this->vault->update(['connector_config' => null]);

        $this->check()->assertSuccessful();

        $this->assertSame([], $this->vaultwardenCalls());
    }
}
