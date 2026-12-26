<?php

namespace Tests\Feature;

use App\Connectors\Connectors;
use App\Connectors\EmbyConnector;
use App\Enums\AccountStatus;
use App\Enums\AuditAction;
use App\Enums\ConnectorAction;
use App\Enums\ConnectorRunStatus;
use App\Models\AuditLog;
use App\Models\ConnectorRun;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\PendingCommand;
use Tests\Concerns\FakesEmby;
use Tests\TestCase;

/**
 * connectors:adopt-wizarr: accounts of the former Wizarr connector are linked with their Emby users.
 */
class WizarrAdoptionTest extends TestCase
{
    use FakesEmby, RefreshDatabase;

    private Service $emby;

    /**
     * @var array<string, ServiceAccount>
     */
    private array $accounts = [];

    /**
     * @var array<string, array<string, mixed>>
     */
    private array $users = [];

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->fakeEmby();
        $this->emby = Service::factory()->create([
            'key' => 'emby',
            'name' => 'Emby',
            'access_group' => null,
            'connector' => EmbyConnector::KEY,
            'connector_config' => ['base_url' => self::EMBY_URL, 'api_key' => 'emby-key', 'template_user' => '0_VORLAGE', 'suspend_linked_users' => true],
        ]);
        $this->addEmbyUser('0_VORLAGE');
        $this->users['anna'] = $this->addEmbyUser('Anna');
        $this->users['juna'] = $this->addEmbyUser('juna', ['IsDisabled' => true]);

        // As the Wizarr connector left them (no Emby connector data).
        $this->accounts['redeemed'] = $this->account('anna', AccountStatus::Active, '12', ['state' => 'active', 'redeemed_at' => '2026-11-10T10:00:00+00:00', 'matched_id' => '12', 'wizarr_username' => 'anna', 'origin' => 'invitation']);
        $this->accounts['linked'] = $this->account('juna', AccountStatus::Suspended, '10', ['state' => 'suspended', 'matched_id' => '10', 'matched_at' => '2026-12-24T10:00:00+00:00', 'wizarr_username' => 'juna', 'origin' => 'linked']);
        $this->accounts['ghost'] = $this->account('ghost', AccountStatus::Active, '13', ['state' => 'active', 'matched_id' => '13', 'wizarr_username' => 'ghost', 'origin' => 'invitation']);
        $this->accounts['invited'] = $this->account(null, AccountStatus::Active, null, ['state' => 'invited', 'invitation_id' => 5, 'invitation_code' => 'ABCDEF1234', 'invitation_url' => 'https://invite.example.com/j/ABCDEF1234']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function account(?string $username, AccountStatus $status, ?string $externalId, array $data): ServiceAccount
    {
        return ServiceAccount::withoutEvents(fn (): ServiceAccount => ServiceAccount::factory()->for(User::factory()->create(['oidc_sub' => 'sub-'.($username ?? 'x')]))->for($this->emby)->create([
            'status' => $status,
            'external_id' => $externalId,
            'external_username' => $username,
            'connector_data' => $data,
        ]));
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function adopt(array $parameters = [], int $exitCode = 2, string $service = 'emby'): PendingCommand
    {
        $command = $this->artisan('connectors:adopt-wizarr', ['service' => $service, ...$parameters]);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command->assertExitCode($exitCode);
    }

    public function test_the_dry_run_lists_everything_and_changes_nothing(): void
    {
        $before = ServiceAccount::query()->orderBy('id')->get()->map(fn (ServiceAccount $account): array => [$account->external_id, $account->connector_data])->all();
        $this->assertSame('From Wizarr, not adopted yet: run connectors:adopt-wizarr', app(Connectors::class)->status($this->accounts['redeemed'])?->adminLabel);

        $this->adopt(['--dry-run' => true])
            ->expectsOutputToContain('Linked with the Emby user: 2')
            ->expectsOutputToContain('Emby user Anna (ID '.$this->users['anna']['Id'].')')
            ->expectsOutputToContain('Emby user juna (ID '.$this->users['juna']['Id'].'), disabled in Emby')
            ->expectsOutputToContain('Without a Wizarr user: 1')
            ->expectsOutputToContain('Not found, unchanged: 1')
            ->expectsOutputToContain('no Emby user named "ghost"')
            ->expectsOutputToContain('Dry run: nothing was changed.')
            ->run();

        $after = ServiceAccount::query()->orderBy('id')->get()->map(fn (ServiceAccount $account): array => [$account->external_id, $account->connector_data])->all();
        $this->assertSame($before, $after);
        $this->assertSame(['GET /Users'], $this->embyCalls());
        $this->assertSame(0, AuditLog::query()->where('action', AuditAction::ConnectorAccountsAdopted)->count());
    }

    public function test_applying_links_the_emby_users_as_never_deleted(): void
    {
        $this->adopt()->run();

        $redeemed = $this->accounts['redeemed']->refresh();
        $this->assertSame($this->users['anna']['Id'], $redeemed->external_id);
        $this->assertSame('anna', $redeemed->external_username);
        $this->assertSame('linked', $redeemed->connector_data['origin'] ?? null);
        $this->assertSame('emby', $redeemed->connector_data['source'] ?? null);
        $this->assertSame('wizarr', $redeemed->connector_data['adopted_from'] ?? null);
        $this->assertArrayNotHasKey('wizarr_username', $redeemed->connector_data ?? []);
        $this->assertArrayNotHasKey('redeemed_at', $redeemed->connector_data ?? []);
        $this->assertSame('Linked with Emby user anna (ID '.$this->users['anna']['Id'].')', app(Connectors::class)->status($redeemed)?->adminLabel);

        // Disabled in Emby while suspended: resuming enables it again.
        $linked = $this->accounts['linked']->refresh();
        $this->assertSame($this->users['juna']['Id'], $linked->external_id);
        $this->assertSame('suspended', $linked->connector_data['state'] ?? null);

        $this->assertSame('13', $this->accounts['ghost']->refresh()->external_id);
        $this->assertSame('ghost', $this->accounts['ghost']->connector_data['wizarr_username'] ?? null);

        $invited = $this->accounts['invited']->refresh();
        $this->assertNull($invited->external_id);
        $this->assertNull($invited->connector_data);

        $audit = AuditLog::query()->where('action', AuditAction::ConnectorAccountsAdopted)->sole();
        $this->assertSame(['service' => 'emby', 'adopted' => 2, 'reset' => 1, 'unmatched' => 1], $audit->context);
        $this->assertStringContainsString('Adopted from Wizarr', (string) $redeemed->connectorRuns()->latest('id')->value('message'));

        // Never deleted by the AccountManager, even though Wizarr had invited it.
        $id = (string) $redeemed->external_id;
        $redeemed->delete();
        $this->assertArrayHasKey($id, $this->embyUsers);
        $this->assertNotContains('DELETE /Users/'.$id, $this->embyCalls());

        // Nothing but the Emby server was called.
        Http::assertNotSent(fn ($request): bool => ! str_contains($request->url(), self::EMBY_HOST));

        // A second run finds only the unmatched account.
        $this->adopt()->expectsOutputToContain('Linked with the Emby user: 0')->expectsOutputToContain('Not found, unchanged: 1')->run();
    }

    public function test_an_emby_user_linked_with_another_access_is_not_adopted_twice(): void
    {
        $this->accounts['ghost']->forceFill(['connector_data' => ['wizarr_username' => 'Anna', 'state' => 'active']])->saveQuietly();

        $this->adopt()->expectsOutputToContain('is linked with another access already')->run();

        $this->assertSame(1, ServiceAccount::query()->where('external_id', $this->users['anna']['Id'])->count());
    }

    public function test_the_migration_switches_wizarr_services_to_emby_and_keeps_only_what_applies(): void
    {
        $media = Service::factory()->create(['key' => 'media', 'connector' => 'wizarr', 'connector_config' => [
            'base_url' => 'http://wizarr:5690', 'api_key' => 'wizarr-key', 'server_id' => 1, 'expires_in_days' => 7, 'suspend_linked_users' => true,
        ]]);
        $plain = Service::factory()->create(['key' => 'old', 'connector' => 'wizarr', 'connector_config' => null]);
        $account = $this->account('kim', AccountStatus::Active, '20', ['state' => 'active']);
        $run = ConnectorRun::query()->create(['service_id' => $media->id, 'service_account_id' => $account->id, 'user_id' => $account->user_id, 'connector' => 'wizarr', 'action' => ConnectorAction::Suspend]);

        $migration = require database_path('migrations/2026_12_27_300000_switch_wizarr_services_to_emby.php');
        $migration->up();

        $media->refresh();
        $this->assertSame('emby', $media->connector);
        $this->assertSame(['suspend_linked_users' => true], $media->connector_config);
        $this->assertSame('emby', $plain->refresh()->connector);
        $this->assertNull($plain->connector_config);
        $this->assertSame(ConnectorRunStatus::Skipped, $run->refresh()->status);
        $this->assertSame('emby', $this->emby->refresh()->connector);
    }

    public function test_only_services_of_the_emby_connector(): void
    {
        $this->emby->update(['connector' => 'manual']);

        $this->adopt([], 1)->expectsOutputToContain('does not use the Emby connector')->run();
        $this->adopt([], 1, 'unknown')->expectsOutputToContain('Unknown service.')->run();
        $this->assertSame([], $this->embyCalls());
    }
}
