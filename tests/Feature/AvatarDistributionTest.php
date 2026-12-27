<?php

namespace Tests\Feature;

use App\Avatars\Avatars;
use App\Connectors\ConnectorException;
use App\Connectors\EmbyConnector;
use App\Enums\AccountStatus;
use App\Enums\AuditAction;
use App\Enums\AvatarSource;
use App\Enums\ConnectorRunStatus;
use App\Identity\IdentityProvider;
use App\Identity\PocketIdProvider;
use App\Jobs\SyncAvatar;
use App\Models\AuditLog;
use App\Models\AvatarSync;
use App\Models\ConnectorRun;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\User;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\PendingCommand;
use Tests\Concerns\FakesEmby;
use Tests\Concerns\MakesImages;
use Tests\Fakes\FakeIdentityProvider;
use Tests\TestCase;

/**
 * Distribution of avatars to Pocket ID (profile picture) and Emby (primary image), the catch-up
 * command and taking pictures over from Emby, against Http::fake() only.
 */
class AvatarDistributionTest extends TestCase
{
    use FakesEmby, MakesImages, RefreshDatabase;

    private User $anna;

    private Service $emby;

    private FakeIdentityProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Storage::fake('local');
        $this->fakeEmby();
        $this->provider = $this->fakeIdentityProvider();
        $this->anna = User::factory()->create(['first_name' => 'Anna', 'last_name' => 'Muster', 'oidc_sub' => 'sub-anna']);
        $this->anna->forceFill(['username' => 'anna.muster'])->save();
        $this->addEmbyUser('0_VORLAGE', ['IsDisabled' => true]);
        $this->emby = Service::factory()->create([
            'key' => 'emby',
            'name' => 'Emby',
            'access_group' => null,
            'connector' => EmbyConnector::KEY,
            'connector_config' => ['base_url' => self::EMBY_URL, 'api_key' => 'emby-key', 'template_user' => '0_VORLAGE'],
        ]);
    }

    private function avatars(): Avatars
    {
        return app(Avatars::class);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function command(string $name, array $parameters = []): PendingCommand
    {
        $command = $this->artisan($name, $parameters);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }

    private function linkedEmbyAccount(): ServiceAccount
    {
        $existing = $this->addEmbyUser('anna-alt');

        return ServiceAccount::factory()->for($this->anna)->for($this->emby)->create([
            'status' => AccountStatus::Active,
            'external_id' => $existing['Id'],
        ])->refresh();
    }

    public function test_emby_gets_the_picture_base64_encoded_and_removal_deletes_it(): void
    {
        $account = $this->linkedEmbyAccount();
        $this->avatars()->store($this->anna, $this->pngBytes(), AvatarSource::Person);
        $stored = $this->avatars()->contents($this->anna->refresh());

        $this->assertSame($stored, $this->embyImages[$account->external_id] ?? null);
        $this->assertSame($stored, $this->provider->pictures['sub-anna'] ?? null);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/Users/'.$account->external_id.'/Images/Primary')
            && $request->header('Content-Type') === ['image/jpeg']
            && $request->body() === base64_encode((string) $stored));

        $this->assertSame(2, AvatarSync::query()->where('status', ConnectorRunStatus::Succeeded)->count());
        $this->assertSame(2, AuditLog::query()->where('action', AuditAction::AvatarSynced)->count());

        $this->avatars()->remove($this->anna);

        $this->assertArrayNotHasKey((string) $account->external_id, $this->embyImages);
        $this->assertArrayNotHasKey('sub-anna', $this->provider->pictures);
        $this->assertSame(4, AvatarSync::query()->where('status', ConnectorRunStatus::Succeeded)->count());
    }

    public function test_a_new_emby_account_gets_the_avatar_after_it_was_created(): void
    {
        $this->avatars()->store($this->anna, $this->pngBytes(), AvatarSource::Person);

        $account = ServiceAccount::factory()->for($this->anna)->for($this->emby)->create(['status' => AccountStatus::Active])->refresh();

        $this->assertNotNull($account->external_id);
        $this->assertSame(ConnectorRunStatus::Succeeded, ConnectorRun::query()->latest('id')->firstOrFail()->status);
        $this->assertSame($this->avatars()->contents($this->anna->refresh()), $this->embyImages[$account->external_id] ?? null);

        $calls = $this->embyCalls();
        $this->assertSame('POST /Users/'.$account->external_id.'/Images/Primary', end($calls));
    }

    public function test_a_failing_picture_never_fails_the_provisioning(): void
    {
        $this->avatars()->store($this->anna, $this->pngBytes(), AvatarSource::Person);
        $this->embyFailures['POST /Users/{id}/Images/Primary'] = 500;

        $account = ServiceAccount::factory()->for($this->anna)->for($this->emby)->create(['status' => AccountStatus::Active])->refresh();

        $this->assertNotNull($account->external_id);
        $this->assertSame('created', $account->connector_data['origin'] ?? null);
        $this->assertSame(ConnectorRunStatus::Succeeded, ConnectorRun::query()->latest('id')->firstOrFail()->status);

        $sync = AvatarSync::query()->where('target', Avatars::TARGET_EMBY)->sole();
        $this->assertSame(ConnectorRunStatus::Failed, $sync->status);
        $this->assertStringContainsString('HTTP 500', (string) $sync->message);
        $this->assertStringNotContainsString(base64_encode((string) $this->avatars()->contents($this->anna)), (string) $sync->message);
    }

    public function test_the_job_retries_temporary_errors_and_stops_on_permanent_ones(): void
    {
        $account = $this->linkedEmbyAccount();
        Queue::fake();
        $this->avatars()->store($this->anna, $this->pngBytes(), AvatarSource::Person);
        Queue::assertPushed(SyncAvatar::class, 2);

        $sync = AvatarSync::query()->where('target', Avatars::TARGET_EMBY)->sole();
        $job = new SyncAvatar($sync);
        $this->assertSame(5, $job->tries);
        $this->assertSame([60, 600, 3600, 10800], $job->backoff());

        $this->embyFailures['POST /Users/{id}/Images/Primary'] = [503];
        try {
            $job->withFakeQueueInteractions()->handle($this->avatars());
            $this->fail('Expected a retry.');
        } catch (ConnectorException $exception) {
            $this->assertFalse($exception->permanent);
        }
        $this->assertSame(ConnectorRunStatus::Pending, $sync->refresh()->status);
        $this->assertSame(1, $sync->attempts);

        // The next attempt goes through.
        (new SyncAvatar($sync))->withFakeQueueInteractions()->handle($this->avatars());
        $this->assertSame(ConnectorRunStatus::Succeeded, $sync->refresh()->status);
        $this->assertArrayHasKey((string) $account->external_id, $this->embyImages);

        // A rejected key is permanent.
        $second = AvatarSync::query()->create(['user_id' => $this->anna->id, 'target' => Avatars::TARGET_EMBY, 'service_account_id' => $account->id, 'action' => Avatars::SET, 'avatar_version' => $this->avatars()->version($this->anna)]);
        $this->embyFailures['POST /Users/{id}/Images/Primary'] = 401;
        $job = (new SyncAvatar($second))->withFakeQueueInteractions();
        $job->handle($this->avatars());
        $job->assertFailed();
    }

    public function test_an_outdated_sync_is_skipped(): void
    {
        $this->linkedEmbyAccount();
        Queue::fake();
        $this->avatars()->store($this->anna, $this->pngBytes(), AvatarSource::Person);
        $old = AvatarSync::query()->where('target', Avatars::TARGET_EMBY)->sole();
        $this->avatars()->store($this->anna->refresh(), $this->jpegBytes(), AvatarSource::Person);

        (new SyncAvatar($old))->withFakeQueueInteractions()->handle($this->avatars());

        $this->assertSame(ConnectorRunStatus::Skipped, $old->refresh()->status);
        $this->assertSame([], $this->embyImages);
    }

    public function test_persons_without_identity_or_emby_user_are_skipped(): void
    {
        $listed = User::factory()->create(['oidc_sub' => null]);
        ServiceAccount::factory()->for($listed)->for($this->emby)->create(['status' => AccountStatus::Requested]);

        $this->avatars()->store($listed, $this->pngBytes(), AvatarSource::Staff);

        $this->assertSame(0, AvatarSync::query()->count());
        $this->assertSame([], $this->provider->pictureCalls);
    }

    public function test_without_a_managed_provider_only_emby_gets_it(): void
    {
        $this->fakeIdentityProvider(manages: false);
        $account = $this->linkedEmbyAccount();

        $this->avatars()->store($this->anna, $this->pngBytes(), AvatarSource::Person);

        $this->assertSame([Avatars::TARGET_EMBY], AvatarSync::query()->pluck('target')->all());
        $this->assertArrayHasKey((string) $account->external_id, $this->embyImages);
    }

    public function test_a_new_identity_gets_the_avatar(): void
    {
        $person = User::factory()->create(['oidc_sub' => null]);
        $this->avatars()->store($person, $this->pngBytes(), AvatarSource::Staff);
        $this->assertSame([], $this->provider->pictureCalls);

        $person->forceFill(['oidc_sub' => 'sub-new'])->save();

        $this->assertSame(['set sub-new'], $this->provider->pictureCalls);
    }

    public function test_avatars_sync_dry_run_shows_and_then_sends_only_what_is_missing(): void
    {
        $account = $this->linkedEmbyAccount();
        Queue::fake();
        $this->avatars()->store($this->anna, $this->pngBytes(), AvatarSource::Person);
        AvatarSync::query()->delete();

        $this->command('avatars:sync', ['--dry-run' => true])
            ->expectsOutputToContain('Would set #'.$this->anna->id.' → Login provider')
            ->expectsOutputToContain('Would set #'.$this->anna->id.' → Emby')
            ->expectsOutputToContain('Dry run: 2 avatar sync(s) due.')
            ->assertSuccessful();
        $this->assertSame(0, AvatarSync::query()->count());

        $this->command('avatars:sync', ['--user' => $this->anna->id])->expectsOutputToContain('2 avatar sync(s) queued.')->assertSuccessful();
        // Two from the upload, two from the catch-up.
        Queue::assertPushed(SyncAvatar::class, 4);

        // Queued or done: nothing due again unless forced.
        $this->command('avatars:sync')->expectsOutputToContain('0 avatar sync(s) queued.')->assertSuccessful();
        AvatarSync::query()->update(['status' => ConnectorRunStatus::Succeeded]);
        $this->command('avatars:sync', ['--dry-run' => true])->expectsOutputToContain('Dry run: 0 avatar sync(s) due.')->assertSuccessful();
        $this->command('avatars:sync', ['--dry-run' => true, '--force' => true])->expectsOutputToContain('Dry run: 2 avatar sync(s) due.')->assertSuccessful();

        // A failed removal is due again.
        $this->avatars()->remove($this->anna->refresh());
        AvatarSync::query()->where('action', Avatars::REMOVE)->where('service_account_id', $account->id)->update(['status' => ConnectorRunStatus::Failed]);
        AvatarSync::query()->where('action', Avatars::REMOVE)->whereNull('service_account_id')->update(['status' => ConnectorRunStatus::Succeeded]);
        $this->command('avatars:sync', ['--dry-run' => true])
            ->expectsOutputToContain('Would remove #'.$this->anna->id.' → Emby')
            ->expectsOutputToContain('Dry run: 1 avatar sync(s) due.')
            ->assertSuccessful();
    }

    public function test_emby_pictures_are_taken_over_and_distributed_right_away(): void
    {
        $account = $this->linkedEmbyAccount();
        $this->embyImages[$account->external_id] = $this->pngBytes(400, 400);
        $other = User::factory()->create();
        $empty = $this->addEmbyUser('ohne-bild');
        ServiceAccount::factory()->for($other)->for($this->emby)->create(['status' => AccountStatus::Active, 'external_id' => $empty['Id']]);

        $this->command('avatars:import-emby', ['service' => 'emby', '--dry-run' => true])
            ->expectsOutputToContain('#'.$this->anna->id.': imported')
            ->expectsOutputToContain('#'.$other->id.': none')
            ->expectsOutputToContain('Dry run: imported 1, none 1')
            ->assertSuccessful();
        $this->assertNull($this->anna->refresh()->avatar_path);

        $this->command('avatars:import-emby', ['service' => 'emby'])->expectsOutputToContain('imported 1, none 1')->assertSuccessful();

        $this->anna->refresh();
        $this->assertTrue($this->anna->hasAvatar());
        $this->assertSame(AvatarSource::Emby, $this->anna->avatar_source);
        $this->assertNotNull($this->anna->avatar_consent_at);
        $this->assertSame(['set sub-anna'], $this->provider->pictureCalls);
        $this->assertSame(2, AvatarSync::query()->where('action', Avatars::SET)->where('status', ConnectorRunStatus::Succeeded)->count());
        $this->assertSame($this->avatars()->contents($this->anna), $this->embyImages[$account->external_id]);
        $this->assertSame(['service_id' => $this->emby->id, 'service_account_id' => $account->id], AuditLog::query()->where('action', AuditAction::AvatarImported)->sole()->context);

        // Persons with an avatar are not candidates anymore; Emby only got the distributed picture.
        $this->command('avatars:import-emby', ['service' => 'emby'])->expectsOutputToContain('none 1')->assertSuccessful();
        $this->assertSame(
            ['POST /Users/'.$account->external_id.'/Images/Primary'],
            array_values(array_filter($this->embyCalls(), fn (string $call): bool => ! str_starts_with($call, 'GET '))),
        );

        $this->command('avatars:import-emby', ['service' => 'unknown'])->assertFailed();
    }

    public function test_a_portal_upload_without_any_consent_field_goes_to_pocket_id_and_emby(): void
    {
        $account = $this->linkedEmbyAccount();
        $this->app->instance(IdentityProvider::class, new PocketIdProvider('https://login.example.com', 'api-key', apiVersion: 'v3'));
        Http::swap(new HttpFactory(app('events')));
        Http::preventStrayRequests();
        Http::fake(fn (Request $request): PromiseInterface => str_starts_with($request->url(), 'https://login.example.com/')
            ? Http::response('', 204)
            : $this->embyAnswer($request));

        $this->actingAs($this->anna)
            ->put(route('profile.avatar'), ['avatar' => UploadedFile::fake()->createWithContent('bild.png', $this->pngBytes())])
            ->assertRedirect(route('profile'))
            ->assertSessionHasNoErrors();

        $stored = (string) $this->avatars()->contents($this->anna->refresh());
        $this->assertNotNull($this->anna->avatar_consent_at);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && $request->url() === 'https://login.example.com/api/admin/users/sub-anna/profile-picture'
            && collect($request->data())->firstWhere('name', 'file')['contents'] === $stored);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/Users/'.$account->external_id.'/Images/Primary')
            && $request->body() === base64_encode($stored));
        $this->assertSame(2, AvatarSync::query()->where('status', ConnectorRunStatus::Succeeded)->count());
        $this->assertSame(['source' => 'self'], AuditLog::query()->where('action', AuditAction::AvatarSet)->sole()->context);
    }

    public function test_older_avatars_without_a_release_time_are_distributed_by_avatars_sync(): void
    {
        $account = $this->linkedEmbyAccount();
        Queue::fake();
        $this->avatars()->store($this->anna, $this->pngBytes(), AvatarSource::Emby);
        AvatarSync::query()->delete();
        $this->anna->forceFill(['avatar_consent_at' => null])->save();

        $this->assertTrue($this->avatars()->distributable($this->anna->refresh()));
        $this->command('avatars:sync')
            ->expectsOutputToContain('set #'.$this->anna->id.' → Login provider')
            ->expectsOutputToContain('set #'.$this->anna->id.' → Emby')
            ->expectsOutputToContain('2 avatar sync(s) queued.')
            ->assertSuccessful();
        $this->assertSame([null, $account->id], AvatarSync::query()->where('action', Avatars::SET)->orderBy('id')->pluck('service_account_id')->all());
    }

    public function test_an_invalid_emby_picture_is_not_taken_over(): void
    {
        $account = $this->linkedEmbyAccount();
        $this->embyImages[$account->external_id] = '<svg xmlns="http://www.w3.org/2000/svg"/>';

        $this->command('avatars:import-emby', ['service' => 'emby'])->expectsOutputToContain('invalid 1')->assertSuccessful();

        $this->assertNull($this->anna->refresh()->avatar_path);
    }
}
