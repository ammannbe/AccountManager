<?php

namespace Tests\Feature;

use App\Accounts\InvitationsWithoutEmail;
use App\Accounts\InvitationUnavailable;
use App\Connectors\Connectors;
use App\Connectors\EmbyConnector;
use App\Enums\AccountStatus;
use App\Enums\AuditAction;
use App\Enums\ConnectorAction;
use App\Enums\ConnectorRunStatus;
use App\Enums\LoginState;
use App\Jobs\RunConnector;
use App\Models\AccountInvitation;
use App\Models\AuditLog;
use App\Models\ConnectorRun;
use App\Models\Registration;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\User;
use App\Notifications\ConfirmInvitation;
use App\Notifications\ConfirmRegistration;
use App\Notifications\ConnectorFailed;
use App\Notifications\InvitationRedeemed;
use App\Notifications\ManualSetupNeeded;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\FakesEmby;
use Tests\Concerns\InvitesPersons;
use Tests\Fakes\FakeIdentityProvider;
use Tests\TestCase;

/**
 * Invitations without an email address (KONZEPT «Einladungen ohne E-Mail»): all services need no
 * address (Emby), the join page creates the listed person in one step and sets the chosen password
 * directly in Emby (Http::fake, the stateful FakesEmby server). Failure orders, single use, the
 * neutral page, the bot traps, the optional address and that the password ends up nowhere.
 */
class InvitationWithoutEmailTest extends TestCase
{
    use FakesEmby, InvitesPersons, RefreshDatabase;

    private const PASSWORD = 'correct-horse-battery-42';

    private FakeIdentityProvider $provider;

    private User $admin;

    /** Gets the admin mails (the creator does not). */
    private User $otherAdmin;

    private Service $recipes;

    private Service $emby;

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->provider = $this->fakeIdentityProvider();
        $this->fakeEmby();
        $this->addEmbyUser('0_VORLAGE', ['IsDisabled' => true]);
        $this->admin = User::factory()->admin()->create(['name' => 'Test Admin', 'email' => 'admin@example.test']);
        $this->otherAdmin = User::factory()->admin()->create(['name' => 'Other Admin', 'email' => 'admin2@example.test']);
        $this->recipes = Service::factory()->create(['key' => 'recipes', 'name' => 'Recipes', 'access_group' => 'svc-recipes']);
        $this->emby = Service::factory()->create([
            'key' => 'emby',
            'name' => 'Emby',
            'type' => 'external',
            'url' => 'https://media.example.test',
            'access_group' => null,
            'requires_email' => false,
            'moderators_may_grant' => true,
            'connector' => EmbyConnector::KEY,
            'connector_config' => ['base_url' => self::EMBY_URL, 'api_key' => 'emby-key', 'template_user' => '0_VORLAGE'],
        ]);

        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->logged[] = $event->message.' '.json_encode($event->context);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: AccountInvitation, 1: string}
     */
    private function inviteWithoutEmail(array $data = []): array
    {
        [$invitation, $token] = $this->invite(['service_ids' => [$this->emby->id], ...$data]);
        $this->assertFalse($invitation->requires_email);

        return [$invitation, $token];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return TestResponse<Response>
     */
    private function redeem(string $token, array $data = [], int $secondsAgo = 5): TestResponse
    {
        return $this->post(route('invitations.join.store', ['token' => $token]), [
            'first_name' => 'Anna',
            'last_name' => 'Muster',
            'email' => '',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
            'rendered_at' => Crypt::encryptString((string) now()->subSeconds($secondsAgo)->getTimestamp()),
            ...$data,
        ]);
    }

    /**
     * @return list<string>
     */
    private function newUserCalls(): array
    {
        return array_values(array_filter($this->embyCalls(), fn (string $call): bool => $call === 'POST /Users/New'));
    }

    private function assertNothingRedeemed(AccountInvitation $invitation): void
    {
        $this->assertDatabaseMissing('users', ['username' => 'anna.muster']);
        $this->assertSame(0, ServiceAccount::query()->count());
        $this->assertTrue($invitation->fresh()?->isOpen());
        $this->assertNull($this->embyUserNamed('anna.muster'));
        $this->assertSame(0, AuditLog::query()->where('action', AuditAction::InvitationRedeemed)->count());
        Notification::assertNotSentTo($this->otherAdmin, InvitationRedeemed::class);
        Notification::assertNotSentTo($this->otherAdmin, ConnectorFailed::class);
    }

    /**
     * The password is nowhere: not in a log line, the audit log, a connector run (message and the
     * decrypted snapshot), the session or any database row.
     */
    private function assertPasswordStoredNowhere(): void
    {
        foreach ($this->logged as $line) {
            $this->assertStringNotContainsString(self::PASSWORD, $line);
        }

        $this->assertStringNotContainsString(self::PASSWORD, (string) json_encode(AuditLog::query()->get()->map->context));
        $this->assertStringNotContainsString(self::PASSWORD, (string) json_encode(ConnectorRun::query()->get()->map(fn (ConnectorRun $run): array => [$run->message, $run->snapshot])));
        $this->assertStringNotContainsString(self::PASSWORD, (string) json_encode(session()->all()));

        $tables = DB::table('sqlite_master')->where('type', 'table')->pluck('name')->map(fn (mixed $name): string => (string) $name)->all();

        foreach ($tables as $table) {
            $this->assertStringNotContainsString(self::PASSWORD, (string) json_encode(DB::table($table)->get()), "Table {$table} holds the password.");
        }
    }

    public function test_the_join_page_asks_for_the_names_the_password_and_an_optional_address(): void
    {
        [, $token] = $this->inviteWithoutEmail();

        $this->get(route('invitations.join', ['token' => $token]))
            ->assertOk()
            ->assertSee('Emby')
            ->assertSee('name="first_name"', false)
            ->assertSee('name="password"', false)
            ->assertSee('name="password_confirmation"', false)
            ->assertSee('minlength="12"', false)
            ->assertSee('name="email"', false)
            ->assertSee('Email (optional)')
            ->assertSee('name="website"', false)
            ->assertSee('Set up my account')
            ->assertDontSee('You will receive an email to confirm your address');
    }

    public function test_with_preset_names_the_page_shows_the_username_for_password_managers(): void
    {
        [, $token] = $this->inviteWithoutEmail(['first_name' => 'Jörg', 'last_name' => 'van der Berg']);

        $this->get(route('invitations.join', ['token' => $token]))
            ->assertOk()
            ->assertSee('Welcome, Jörg')
            ->assertDontSee('name="first_name"', false)
            ->assertSee('value="joerg.van-der-berg"', false)
            ->assertSee('autocomplete="username"', false);
    }

    public function test_redeeming_creates_a_listed_person_with_the_emby_user_and_the_chosen_password(): void
    {
        [$invitation, $token] = $this->inviteWithoutEmail(['note' => 'For grandpa']);

        $this->redeem($token)->assertRedirect(route('invitations.join.done'));

        $user = User::query()->where('username', 'anna.muster')->sole();
        $this->assertSame('Anna Muster', $user->name);
        $this->assertNull($user->email);
        $this->assertNull($user->email_verified_at);
        $this->assertNull($user->oidc_sub);
        $this->assertSame(LoginState::Listed, $user->loginState());
        $this->assertSame([], $this->provider->users());
        $this->assertSame([], $this->provider->loginCodes);

        $account = ServiceAccount::query()->where('user_id', $user->id)->sole();
        $this->assertSame(AccountStatus::Active, $account->status);
        $this->assertNotNull($account->approved_at);
        $emby = $this->embyUserNamed('anna.muster');
        $this->assertNotNull($emby);
        $this->assertSame($emby['Id'], $account->external_id);
        $this->assertSame(EmbyConnector::CREATED, $account->connector_data['origin'] ?? null);
        $this->assertFalse($emby['Policy']['IsAdministrator']);
        $this->assertFalse($emby['Policy']['IsDisabled']);

        // Created once (the queued provision run after the commit finds it done), then the random
        // password of the connector and right after it the chosen one.
        $this->assertCount(1, $this->newUserCalls());
        $passwords = $this->embyPasswords();
        $this->assertCount(2, $passwords);
        $this->assertSame(self::PASSWORD, $passwords[1]);
        $this->assertNotSame(self::PASSWORD, $passwords[0]);
        $run = ConnectorRun::query()->sole();
        $this->assertSame(ConnectorAction::Provision, $run->action);
        $this->assertSame(ConnectorRunStatus::Succeeded, $run->status);

        $invitation->refresh();
        $this->assertNotNull($invitation->completed_at);
        $this->assertSame($user->id, $invitation->completed_user_id);

        $this->get(route('invitations.join.done'))
            ->assertOk()
            ->assertSee('Your account is set up')
            ->assertSee('anna.muster')
            ->assertSee('Open Emby')
            ->assertSee('https://media.example.test')
            ->assertDontSee('We sent you an email');

        // No mail to the invited person, the usual mail and audit entries for the admins.
        Notification::assertNotSentTo(new AnonymousNotifiable, ConfirmInvitation::class);
        Notification::assertNotSentTo(new AnonymousNotifiable, ConfirmRegistration::class);
        Notification::assertNotSentTo($this->admin, InvitationRedeemed::class);
        Notification::assertSentTo($this->otherAdmin, InvitationRedeemed::class, fn (InvitationRedeemed $mail): bool => $mail->withoutEmail
            && str_contains((string) json_encode($mail->toMail($this->otherAdmin)->toArray()), 'without an email address'));

        $redeemed = AuditLog::query()->where('action', AuditAction::InvitationRedeemed)->sole();
        $this->assertNull($redeemed->actor_id);
        $this->assertSame(['person_id' => $user->id, 'existing_account' => false, 'services' => 'emby', 'names_differ' => false, 'without_email' => true, 'email_entered' => false], $redeemed->context);
        $passwordSet = AuditLog::query()->where('action', AuditAction::ConnectorPasswordSet)->sole();
        $this->assertNull($passwordSet->actor_id);
        $this->assertSame(['service' => 'emby', 'person_id' => $user->id, 'invitation' => true], $passwordSet->context);
        $this->assertSame('invitation', AuditLog::query()->where('action', AuditAction::UsernameChanged)->sole()->context['source'] ?? null);

        $this->assertPasswordStoredNowhere();
    }

    public function test_emby_down_keeps_nothing_and_the_link_stays_usable(): void
    {
        [$invitation, $token] = $this->inviteWithoutEmail();
        $this->embyFailures = ['POST /Users/New' => [503]];

        $this->redeem($token)
            ->assertRedirect(route('invitations.join', ['token' => $token]))
            ->assertSessionHasErrors(['password' => 'Your account could not be set up right now. Nothing was saved; please try again in a few minutes.'])
            ->assertSessionMissing('_old_input.password');

        $this->assertNothingRedeemed($invitation);
        $this->assertSame(0, ConnectorRun::query()->count());

        // Emby is back: the same link works.
        $this->redeem($token)->assertRedirect(route('invitations.join.done'));
        $this->assertNotNull($this->embyUserNamed('anna.muster'));
        $this->assertSame(1, User::query()->where('username', 'anna.muster')->count());
        $this->assertPasswordStoredNowhere();
    }

    public function test_an_existing_emby_user_with_the_name_is_never_taken_over(): void
    {
        $this->addEmbyUser('anna.muster', extra: ['LastLoginDate' => '2026-12-01T10:00:00.0000000Z']);
        [$invitation, $token] = $this->inviteWithoutEmail();

        $this->redeem($token)->assertSessionHasErrors(['password' => 'Your account cannot be set up automatically. Please ask the person who invited you.']);

        $this->assertDatabaseMissing('users', ['username' => 'anna.muster']);
        $this->assertTrue($invitation->fresh()?->isOpen());
        $this->assertNotContains('DELETE /Users/'.$this->embyUserNamed('anna.muster')['Id'], $this->embyCalls());
        $this->assertSame([], $this->embyPasswords());
    }

    public function test_a_failing_password_call_deletes_the_new_emby_user_again(): void
    {
        [$invitation, $token] = $this->inviteWithoutEmail();
        // The random password of the connector works, the chosen one fails.
        $this->embyFailures = ['POST /Users/{id}/Password' => [204, 500]];

        $this->redeem($token)->assertSessionHasErrors('password');

        $this->assertNothingRedeemed($invitation);
        $this->assertCount(1, $this->newUserCalls());
        $this->assertCount(1, array_filter($this->embyCalls(), fn (string $call): bool => str_starts_with($call, 'DELETE /Users/')));
        $this->assertSame(1, AuditLog::query()->where('action', AuditAction::ConnectorUserDeleted)->count());
        $this->assertSame(0, AuditLog::query()->where('action', AuditAction::ConnectorPasswordSet)->count());
        $this->assertPasswordStoredNowhere();
    }

    public function test_a_local_failure_after_emby_deletes_the_new_emby_user(): void
    {
        [$invitation, $token] = $this->inviteWithoutEmail();
        // Completing the invitation (the last local step before the commit) fails.
        AccountInvitation::saving(function (AccountInvitation $saving): void {
            if ($saving->isDirty('completed_at')) {
                throw new \RuntimeException('Database gone');
            }
        });

        $this->redeem($token)->assertSessionHasErrors(['password' => 'Your account could not be set up right now. Nothing was saved; please try again in a few minutes.']);

        $this->assertNothingRedeemed($invitation);
        $this->assertCount(1, $this->newUserCalls());
        $this->assertSame([self::PASSWORD], array_slice($this->embyPasswords(), -1));
        $this->assertCount(1, array_filter($this->embyCalls(), fn (string $call): bool => str_starts_with($call, 'DELETE /Users/')));
        $this->assertSame(0, ConnectorRun::query()->count());
        $this->assertPasswordStoredNowhere();
    }

    public function test_a_failing_cleanup_is_queued_as_a_deprovision_run(): void
    {
        Queue::fake();
        [$invitation, $token] = $this->inviteWithoutEmail();
        AccountInvitation::saving(function (AccountInvitation $saving): void {
            if ($saving->isDirty('completed_at')) {
                throw new \RuntimeException('Database gone');
            }
        });
        $this->embyFailures = ['DELETE /Users/{id}' => 503];

        $this->redeem($token)->assertSessionHasErrors('password');

        $this->assertDatabaseMissing('users', ['username' => 'anna.muster']);
        $this->assertNotNull($this->embyUserNamed('anna.muster'));
        $run = ConnectorRun::query()->sole();
        $this->assertSame(ConnectorAction::Deprovision, $run->action);
        $this->assertSame(ConnectorRunStatus::Pending, $run->status);
        $this->assertNull($run->service_account_id);
        $this->assertNull($run->user_id);
        $this->assertSame($this->embyUserNamed('anna.muster')['Id'], $run->snapshot['external_id'] ?? null);
        Queue::assertPushed(RunConnector::class, fn (RunConnector $job): bool => $job->run->is($run));

        // The queued run deletes the user once Emby answers again (origin created).
        $this->embyFailures = [];
        $this->app->make(Connectors::class)->execute($run->fresh() ?? $run);
        $this->assertNull($this->embyUserNamed('anna.muster'));
        $this->assertPasswordStoredNowhere();
    }

    public function test_the_link_works_once(): void
    {
        [$invitation, $token] = $this->inviteWithoutEmail();
        $this->redeem($token)->assertRedirect(route('invitations.join.done'));

        $this->redeem($token, ['first_name' => 'Eva', 'last_name' => 'Beispiel'])
            ->assertNotFound()
            ->assertSee('This link is not valid (anymore). Ask the person who invited you.');
        $this->get(route('invitations.join', ['token' => $token]))->assertNotFound();

        $this->assertSame(1, User::query()->where('is_admin', false)->count());
        $this->assertCount(1, $this->newUserCalls());
    }

    public function test_a_redemption_that_lost_the_race_creates_nothing(): void
    {
        [$invitation] = $this->inviteWithoutEmail();
        // Loaded before another request completed it: the row lock sees the redeemed invitation.
        $stale = AccountInvitation::query()->findOrFail($invitation->id);
        DB::table('account_invitations')->where('id', $invitation->id)->update(['completed_at' => now()]);

        try {
            app(InvitationsWithoutEmail::class)->redeem($stale, 'Eva', 'Beispiel', null, self::PASSWORD, 'de');
            $this->fail('The second redemption must fail.');
        } catch (InvitationUnavailable $exception) {
            $this->assertSame(InvitationUnavailable::INVALID, $exception->reason);
        }

        $this->assertDatabaseMissing('users', ['username' => 'eva.beispiel']);
        $this->assertSame([], $this->newUserCalls());
    }

    public function test_expired_revoked_and_unknown_links_get_the_same_neutral_page(): void
    {
        [$expired, $expiredToken] = $this->inviteWithoutEmail();
        $expired->forceFill(['expires_at' => now()->subMinute()])->save();
        [$revoked, $revokedToken] = $this->inviteWithoutEmail();
        $revoked->forceFill(['revoked_at' => now()])->save();

        foreach ([$expiredToken, $revokedToken, str_repeat('x', AccountInvitation::TOKEN_LENGTH)] as $token) {
            $this->get(route('invitations.join', ['token' => $token]))->assertNotFound()->assertSee('This link is not valid (anymore). Ask the person who invited you.');
            $this->redeem($token)->assertNotFound()->assertSee('This link is not valid (anymore). Ask the person who invited you.');
        }

        $this->assertSame([], $this->newUserCalls());
        $this->assertSame(2, User::query()->count());
    }

    public function test_the_bot_traps_and_the_throttle_apply(): void
    {
        [$invitation, $token] = $this->inviteWithoutEmail();

        $this->redeem($token, ['website' => 'https://spam.example'])->assertSessionHasErrors('form');
        $this->redeem($token, secondsAgo: 0)->assertSessionHasErrors('form');
        $this->assertNothingRedeemed($invitation);

        for ($i = 0; $i < 8; $i++) {
            $this->redeem($token, ['password_confirmation' => 'something-else-entirely']);
        }

        $this->redeem($token)->assertTooManyRequests();
        $this->assertNothingRedeemed($invitation);
        $this->assertSame([], $this->newUserCalls());
    }

    public function test_the_password_rules_and_it_is_never_flashed_back(): void
    {
        [$invitation, $token] = $this->inviteWithoutEmail();

        $this->redeem($token, ['password' => 'short', 'password_confirmation' => 'short'])
            ->assertSessionHasErrors('password')
            ->assertSessionHasInput('first_name', 'Anna')
            ->assertSessionMissing('_old_input.password');
        $this->redeem($token, ['password_confirmation' => 'another-long-password'])
            ->assertSessionHasErrors('password')
            ->assertSessionMissing('_old_input.password_confirmation');
        $this->redeem($token, ['password' => '', 'password_confirmation' => ''])->assertSessionHasErrors('password');

        $this->assertNothingRedeemed($invitation);
        $this->assertSame([], $this->embyCalls());
    }

    public function test_an_optional_address_stays_unconfirmed_and_gets_the_normal_confirmation(): void
    {
        [, $token] = $this->inviteWithoutEmail();

        $this->redeem($token, ['email' => 'Anna.Muster@Example.test'])->assertRedirect(route('invitations.join.done'));
        $this->get(route('invitations.join.done'))->assertSee('We sent you an email to confirm your address.');

        $user = User::query()->where('username', 'anna.muster')->sole();
        $this->assertSame('anna.muster@example.test', $user->email);
        $this->assertNull($user->email_verified_at);
        $this->assertNull($user->oidc_sub);
        $this->assertFalse($user->canUseEmailServices());
        $this->assertSame(LoginState::Pending, $user->fresh()?->loginState());

        $registration = Registration::query()->where('user_id', $user->id)->sole();
        $this->assertNull($registration->account_invitation_id);
        $token = null;
        Notification::assertSentTo(new AnonymousNotifiable, ConfirmRegistration::class, function (ConfirmRegistration $mail, array $channels, AnonymousNotifiable $notifiable) use (&$token): bool {
            $token = $mail->token;

            return ($notifiable->routes['mail'] ?? null) === 'anna.muster@example.test' && ! $mail->addedByAdmin;
        });
        $this->assertSame(['registration_id' => $registration->id, 'had_email' => true, 'by_person' => true], AuditLog::query()->where('action', AuditAction::EmailRequested)->sole()->context);
        $this->assertTrue(AuditLog::query()->where('action', AuditAction::InvitationRedeemed)->sole()->context['email_entered'] ?? false);

        // Confirming later gives the person the identity with exactly the username (PersonEmail flow).
        $this->assertIsString($token);
        $this->post(route('registrations.confirm', ['token' => $token]))->assertOk();
        $user->refresh();
        $this->assertNotNull($user->email_verified_at);
        $this->assertSame('idp-1', $user->oidc_sub);
        $this->assertSame(['anna.muster'], $this->provider->requestedUsernames);
        $this->assertPasswordStoredNowhere();
    }

    public function test_an_address_of_another_person_is_refused_neutrally_and_never_merged(): void
    {
        $other = User::factory()->create(['email' => 'anna.muster@example.test', 'oidc_sub' => 'sub-other']);
        [$invitation, $token] = $this->inviteWithoutEmail();

        $this->redeem($token, ['email' => 'ANNA.MUSTER@example.test'])
            ->assertRedirect(route('invitations.join', ['token' => $token]))
            ->assertSessionHasErrors(['email' => 'This email address cannot be used here. Leave the field empty; the address can be added later.'])
            ->assertSessionHasInput('email', 'ANNA.MUSTER@example.test');

        $this->assertNothingRedeemed($invitation);
        $this->assertSame([], $this->embyCalls());
        $this->assertSame(0, $other->serviceAccounts()->count());
        Notification::assertNotSentTo(new AnonymousNotifiable, ConfirmRegistration::class);
    }

    public function test_a_taken_username_is_refused_before_emby_is_called(): void
    {
        $taken = User::factory()->create(['email' => 'someone@example.test']);
        $taken->forceFill(['username' => 'anna.muster'])->save();
        [$invitation, $token] = $this->inviteWithoutEmail();

        $this->redeem($token)->assertSessionHasErrors('first_name');

        $this->assertTrue($invitation->fresh()?->isOpen());
        $this->assertSame([], $this->embyCalls());
    }

    public function test_an_admin_preset_username_is_used(): void
    {
        [, $token] = $this->inviteWithoutEmail(['first_name' => 'Anna', 'last_name' => 'Muster', 'username' => 'anna.m']);

        $this->get(route('invitations.join', ['token' => $token]))->assertSee('value="anna.m"', false);
        $this->redeem($token, ['first_name' => '', 'last_name' => ''])->assertRedirect(route('invitations.join.done'));

        $this->assertSame('Anna Muster', User::query()->where('username', 'anna.m')->sole()->name);
        $this->assertNotNull($this->embyUserNamed('anna.m'));
    }

    public function test_services_without_a_password_need_no_password_field(): void
    {
        $manual = Service::factory()->create(['key' => 'manual-service', 'name' => 'Manual service', 'connector' => 'manual', 'requires_email' => false]);
        [, $token] = $this->invite(['service_ids' => [$manual->id]]);

        $this->get(route('invitations.join', ['token' => $token]))->assertOk()->assertDontSee('name="password"', false)->assertSee('Set up my account');
        $this->redeem($token, ['password' => '', 'password_confirmation' => ''])->assertRedirect(route('invitations.join.done'));

        $user = User::query()->where('username', 'anna.muster')->sole();
        $this->assertSame(AccountStatus::Active, $user->serviceAccounts()->sole()->status);
        Notification::assertSentTo($this->admin, ManualSetupNeeded::class);
        $this->get(route('invitations.join.done'))->assertDontSee('the password you just chose');
    }

    public function test_a_service_that_needs_an_address_by_now_falls_back_to_the_confirmation(): void
    {
        [$invitation, $token] = $this->inviteWithoutEmail();
        $this->emby->update(['requires_email' => true]);

        $this->get(route('invitations.join', ['token' => $token]))
            ->assertOk()
            ->assertDontSee('name="password"', false)
            ->assertSee('You will receive an email to confirm your address');

        $this->redeem($token, ['email' => 'anna.muster@example.test'])->assertRedirect(route('invitations.join.sent'));
        $this->assertDatabaseMissing('users', ['username' => 'anna.muster']);
        $this->assertSame([], $this->embyCalls());
        $this->assertSame('anna.muster@example.test', Registration::query()->where('account_invitation_id', $invitation->id)->sole()->email);
    }

    public function test_a_logged_in_person_adds_the_services_to_the_own_account_instead(): void
    {
        $existing = User::factory()->create(['email' => 'eva@example.test', 'oidc_sub' => 'sub-eva']);
        $existing->forceFill(['username' => 'eva.beispiel'])->save();
        [, $token] = $this->inviteWithoutEmail();

        $this->actingAs($existing)->get(route('invitations.join', ['token' => $token]))->assertOk()->assertSee('Add to my account')->assertDontSee('name="password"', false);
        $this->actingAs($existing)->post(route('invitations.join.store', ['token' => $token]), ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertRedirect(route('invitations.join', ['token' => $token]));
        $this->assertSame(1, User::query()->where('is_admin', false)->count());

        $this->actingAs($existing)->post(route('invitations.join.accept', ['token' => $token]))->assertRedirect(route('portal'));
        $this->assertSame(AccountStatus::Active, $existing->serviceAccounts()->sole()->status);
        $this->assertNotNull($this->embyUserNamed('eva.beispiel'));
    }

    public function test_the_done_page_needs_a_redemption_in_the_session(): void
    {
        $this->get(route('invitations.join.done'))->assertRedirect(route('login'));
    }
}
