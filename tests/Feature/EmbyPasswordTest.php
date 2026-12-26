<?php

namespace Tests\Feature;

use App\Connectors\EmbyConnector;
use App\Enums\AccountStatus;
use App\Enums\AuditAction;
use App\Enums\ModeratorLevel;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\RelationManagers\ServiceAccountsRelationManager;
use App\Http\Middleware\EnsureRecentLogin;
use App\Models\AuditLog;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\User;
use App\Notifications\AccessGranted;
use App\Notifications\ServicePasswordHint;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Livewire\Livewire;
use Mockery;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\FakesEmby;
use Tests\TestCase;

/**
 * «Set password for Emby» in the portal and the «Password hint» of the staff.
 */
class EmbyPasswordTest extends TestCase
{
    use FakesEmby, RefreshDatabase;

    private const PASSWORD = 'Correct-Horse-Battery-42';

    private User $anna;

    private Service $emby;

    private ServiceAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        config(['login.oidc.enabled' => true]);
        $this->fakeEmby();
        $this->addEmbyUser('0_VORLAGE');
        $this->anna = User::factory()->create(['email' => 'anna@example.test', 'oidc_sub' => 'sub-anna']);
        $this->anna->forceFill(['username' => 'anna.muster'])->save();
        $this->emby = Service::factory()->create([
            'key' => 'emby',
            'name' => 'Emby',
            'access_group' => null,
            'connector' => EmbyConnector::KEY,
            'connector_config' => ['base_url' => self::EMBY_URL, 'api_key' => 'emby-key', 'template_user' => '0_VORLAGE'],
        ]);
        $this->account = ServiceAccount::factory()->for($this->anna)->for($this->emby)->create(['status' => AccountStatus::Active])->refresh();
    }

    /**
     * Logged in through the provider a minute ago.
     */
    private function recentlyLoggedIn(?User $user = null): static
    {
        return $this->actingAs($user ?? $this->anna)->withSession([EnsureRecentLogin::SESSION_KEY => now()->subMinute()->getTimestamp()]);
    }

    /**
     * @return TestResponse<Response>
     */
    private function setPassword(string $password = self::PASSWORD, ?string $confirmation = null): TestResponse
    {
        return $this->put(route('services.password.update', $this->emby), ['password' => $password, 'password_confirmation' => $confirmation ?? $password]);
    }

    public function test_the_portal_offers_to_set_the_password(): void
    {
        $this->actingAs($this->anna)->get('/')
            ->assertOk()
            ->assertSee('Set password for Emby')
            ->assertSee(route('services.password', $this->emby), false);

        $this->account->forceFill(['status' => AccountStatus::Suspended])->saveQuietly();
        $this->actingAs($this->anna)->get('/')->assertOk()->assertDontSee('Set password for Emby');
    }

    public function test_the_password_goes_straight_to_emby_and_is_stored_nowhere(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.' '.json_encode($event->context);
        });

        $this->recentlyLoggedIn()->get(route('services.password', $this->emby))
            ->assertOk()
            ->assertSee('Set password for Emby')
            ->assertSee('anna.muster');

        $this->recentlyLoggedIn()->setPassword()
            ->assertRedirect(route('portal'))
            ->assertSessionHas('status', 'Your password for Emby is set.');

        $this->assertContains(self::PASSWORD, $this->embyPasswords());
        $last = array_slice($this->embyCalls(), -1)[0];
        $this->assertSame('POST /Users/'.$this->account->external_id.'/Password', $last);

        $audit = AuditLog::query()->where('action', AuditAction::ConnectorPasswordSet)->sole();
        $this->assertSame($this->anna->id, $audit->actor_id);
        $this->assertSame(['service' => 'emby', 'person_id' => $this->anna->id], $audit->context);

        $this->assertNothingHolds(self::PASSWORD, $logged);
    }

    public function test_a_failure_in_emby_shows_an_error_and_logs_no_password(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.' '.json_encode($event->context);
        });
        $this->embyFailures['POST /Users/{id}/Password'] = 500;

        $this->recentlyLoggedIn()->from(route('services.password', $this->emby))->setPassword()
            ->assertRedirect(route('services.password', $this->emby))
            ->assertSessionHasErrors(['password' => 'The password could not be set in Emby. Please try again later.']);

        $this->assertNotEmpty($logged);
        $this->assertNothingHolds(self::PASSWORD, $logged);
        $this->assertSame(0, AuditLog::query()->where('action', AuditAction::ConnectorPasswordSet)->count());
    }

    public function test_the_password_is_validated_and_never_flashed(): void
    {
        $this->recentlyLoggedIn()->from(route('services.password', $this->emby))->setPassword('short-12345')
            ->assertSessionHasErrors('password');
        $this->assertNull(session()->getOldInput('password'));

        $this->recentlyLoggedIn()->from(route('services.password', $this->emby))->setPassword(self::PASSWORD, self::PASSWORD.'x')
            ->assertSessionHasErrors('password');
        $this->assertNull(session()->getOldInput('password_confirmation'));

        $this->assertSame([], $this->embyPasswordsAfterProvisioning());
    }

    public function test_it_needs_a_recent_login(): void
    {
        // Remembered or long ago: log in again and come back.
        $this->actingAs($this->anna)->get(route('services.password', $this->emby))
            ->assertRedirect(route('oidc.redirect'));
        $this->assertSame(route('services.password', $this->emby), session('url.intended'));

        $this->actingAs($this->anna)->withSession([EnsureRecentLogin::SESSION_KEY => now()->subMinutes(16)->getTimestamp()])
            ->setPassword()
            ->assertRedirect(route('oidc.redirect'));
        $this->assertSame([], $this->embyPasswordsAfterProvisioning());

        // Without the provider there is no way to confirm it.
        config(['login.oidc.enabled' => false]);
        $this->actingAs($this->anna)->get(route('services.password', $this->emby))->assertForbidden();
    }

    public function test_the_login_through_the_provider_counts_as_recent(): void
    {
        $identity = (new SocialiteUser)->setRaw(['sub' => 'sub-anna', 'email' => 'anna@example.test', 'email_verified' => true])
            ->map(['id' => 'sub-anna', 'email' => 'anna@example.test', 'name' => 'Anna']);
        $provider = Mockery::mock(AbstractProvider::class);
        $provider->shouldReceive('redirectUrl')->andReturnSelf();
        $provider->shouldReceive('redirect')->andReturn(redirect()->away('https://login.example.com/authorize'));
        $provider->shouldReceive('user')->andReturn($identity);
        Socialite::shouldReceive('driver')->with('oidc')->andReturn($provider);

        $this->get(route('services.password', $this->emby))->assertRedirect(route('login'));
        $this->get(route('oidc.callback'))->assertRedirect(route('services.password', $this->emby));

        $this->get(route('services.password', $this->emby))->assertOk()->assertSee('New password');
    }

    public function test_only_the_own_active_account_with_an_emby_user(): void
    {
        $bob = User::factory()->create(['oidc_sub' => 'sub-bob']);
        $this->recentlyLoggedIn($bob)->get(route('services.password', $this->emby))->assertNotFound();
        $this->recentlyLoggedIn($bob)->setPassword()->assertNotFound();

        $this->account->forceFill(['status' => AccountStatus::Suspended])->saveQuietly();
        $this->recentlyLoggedIn()->get(route('services.password', $this->emby))->assertNotFound();

        $recipes = Service::factory()->create(['key' => 'recipes']);
        ServiceAccount::factory()->for($this->anna)->for($recipes)->create(['status' => AccountStatus::Active]);
        $this->recentlyLoggedIn()->get(route('services.password', $recipes))->assertNotFound();

        $this->assertSame([], $this->embyPasswordsAfterProvisioning());
    }

    public function test_setting_the_password_is_throttled(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->recentlyLoggedIn()->setPassword()->assertRedirect(route('portal'));
        }

        $this->recentlyLoggedIn()->setPassword()->assertTooManyRequests();
    }

    public function test_the_access_granted_mail_points_to_the_portal_without_a_password(): void
    {
        $mail = (new AccessGranted($this->account))->toMail($this->anna);
        $text = implode(' ', $mail->introLines);

        $this->assertStringContainsString('Set your password for Emby in the portal', $text);
        $this->assertSame(route('portal'), $mail->actionUrl);
    }

    public function test_staff_send_a_password_hint_without_a_password(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        Filament::setCurrentPanel('admin');
        $manager = fn () => Livewire::test(ServiceAccountsRelationManager::class, ['ownerRecord' => $this->anna, 'pageClass' => EditUser::class]);

        $manager()->callAction(TestAction::make('passwordHint')->table($this->account));

        Notification::assertSentTo($this->anna, ServicePasswordHint::class, function (ServicePasswordHint $hint): bool {
            $mail = $hint->toMail($this->anna);

            return $mail->actionUrl === route('services.password', $this->emby)
                && str_contains(implode(' ', $mail->introLines), 'anna.muster');
        });
        $audit = AuditLog::query()->where('action', AuditAction::ConnectorPasswordHint)->sole();
        $this->assertSame($admin->id, $audit->actor_id);
        $this->assertSame([], $this->embyPasswordsAfterProvisioning());

        // Moderators who manage the person may send it too; persons without address get none.
        $moderator = User::factory()->create(['oidc_sub' => 'sub-mod']);
        $moderator->moderator_level = ModeratorLevel::Manage;
        $moderator->save();
        $this->actingAs($moderator);
        $manager()->callAction(TestAction::make('passwordHint')->table($this->account));
        Notification::assertSentToTimes($this->anna, ServicePasswordHint::class, 2);

        $this->actingAs($admin);
        $listed = User::factory()->create(['email' => null, 'email_verified_at' => null]);
        $listed->forceFill(['username' => 'listed.person'])->save();
        $this->emby->update(['requires_email' => false]);
        $account = ServiceAccount::factory()->for($listed)->for($this->emby)->create(['status' => AccountStatus::Active])->refresh();
        Livewire::test(ServiceAccountsRelationManager::class, ['ownerRecord' => $listed, 'pageClass' => EditUser::class])
            ->assertActionHidden(TestAction::make('passwordHint')->table($account));
    }

    /**
     * Passwords sent after the random one of the provisioning.
     *
     * @return list<string>
     */
    private function embyPasswordsAfterProvisioning(): array
    {
        return array_slice($this->embyPasswords(), 1);
    }

    /**
     * @param  list<string>  $logged
     */
    private function assertNothingHolds(string $password, array $logged): void
    {
        foreach ($logged as $line) {
            $this->assertStringNotContainsString($password, $line);
        }

        foreach (['service_accounts', 'connector_runs', 'audit_logs', 'sessions', 'jobs', 'failed_jobs', 'cache'] as $table) {
            foreach (DB::table($table)->get() as $row) {
                $this->assertStringNotContainsString($password, (string) json_encode($row), "Found in {$table}.");
            }
        }

        $this->assertStringNotContainsString($password, (string) json_encode(session()->all()));
    }
}
