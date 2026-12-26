<?php

namespace Tests\Feature;

use App\Accounts\Invitations;
use App\Enums\AccountStatus;
use App\Enums\AuditAction;
use App\Enums\ModeratorLevel;
use App\Models\AccountInvitation;
use App\Models\AuditLog;
use App\Models\Registration;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\User;
use App\Notifications\ConfirmInvitation;
use App\Notifications\InvitationAccountExists;
use App\Notifications\InvitationCreated;
use App\Notifications\InvitationRedeemed;
use App\Notifications\ManualSetupNeeded;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InvitesPersons;
use Tests\Fakes\FakeIdentityProvider;
use Tests\TestCase;

/**
 * Invitations by link (App\Accounts\Invitations): creating, the public join page, the double opt-in
 * through Registrar::confirm(), existing accounts, the neutral invalid page, limits and pruning.
 */
class AccountInvitationTest extends TestCase
{
    use InvitesPersons, RefreshDatabase;

    private FakeIdentityProvider $provider;

    private User $admin;

    private Service $recipes;

    private Service $media;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->provider = $this->fakeIdentityProvider();
        $this->admin = User::factory()->admin()->create(['name' => 'Test Admin', 'email' => 'admin@example.test']);
        $this->recipes = Service::factory()->create(['key' => 'recipes', 'name' => 'Recipes', 'access_group' => 'svc-recipes', 'invitation_default' => true]);
        $this->media = Service::factory()->create(['key' => 'media', 'name' => 'Media', 'access_group' => 'svc-media', 'moderators_may_grant' => true]);
    }

    private function moderator(ModeratorLevel $level): User
    {
        $user = User::factory()->create(['name' => 'Test Moderator', 'oidc_sub' => 'sub-mod-'.$level->value]);
        $user->moderator_level = $level;
        $user->save();

        return $user;
    }

    public function test_an_invitation_without_an_address_stores_only_the_hash_of_the_link(): void
    {
        [$invitation, $token] = $this->invite(['note' => 'For the neighbour']);

        $this->assertSame(AccountInvitation::TOKEN_LENGTH, strlen($token));
        $this->assertSame(hash('sha256', $token), $invitation->token_hash);
        $this->assertNull($invitation->email);
        $this->assertSame([$this->recipes->id], $invitation->services()->pluck('services.id')->all());
        $this->assertEqualsWithDelta(now()->addDays(14)->getTimestamp(), $invitation->expires_at->getTimestamp(), 5);
        $this->assertStringContainsString('/join/'.$token, $invitation->url($token));
        $this->assertDatabaseMissing('account_invitations', ['token_hash' => $token]);
        $this->assertStringNotContainsString($token, (string) json_encode(AccountInvitation::query()->get()->map->getAttributes()));
    }

    public function test_the_invited_person_confirms_the_address_and_gets_person_identity_and_services(): void
    {
        $this->recipes->update(['requires_email' => true]);
        [$invitation, $token] = $this->invite(['service_ids' => [$this->recipes->id, $this->media->id]]);

        $this->get(route('invitations.join', ['token' => $token]))
            ->assertOk()
            ->assertSee('name="first_name"', false)
            ->assertSee('name="website"', false)
            ->assertSee('Recipes')
            ->assertSee('Media');

        $this->join($token)->assertRedirect(route('invitations.join.sent'));

        // Nothing is created before the confirmation.
        $this->assertDatabaseMissing('users', ['email' => 'anna.muster@example.test']);
        $this->assertSame([], $this->provider->users());
        $registration = Registration::query()->where('account_invitation_id', $invitation->id)->sole();
        $this->assertSame('anna.muster@example.test', $registration->email);
        $confirm = $this->confirmToken();

        // The mail link only shows a button (mail scanners must not confirm).
        $this->get(route('registrations.show', ['token' => $confirm]))->assertOk()->assertSee(route('registrations.confirm', ['token' => $confirm]), false);
        $this->assertDatabaseMissing('users', ['email' => 'anna.muster@example.test']);

        $this->post(route('registrations.confirm', ['token' => $confirm]))
            ->assertOk()
            ->assertSee('Registration complete')
            ->assertSee('anna.muster');

        $user = User::query()->where('email', 'anna.muster@example.test')->sole();
        $this->assertSame('Anna', $user->first_name);
        $this->assertSame('Muster', $user->last_name);
        $this->assertSame('Anna Muster', $user->name);
        $this->assertSame('anna.muster', $user->username);
        $this->assertNotNull($user->email_verified_at);
        $this->assertSame('idp-1', $user->oidc_sub);
        $this->assertSame(['anna.muster'], $this->provider->requestedUsernames);
        $this->assertSame(['idp-1'], $this->provider->loginCodes);
        $this->assertSame(['svc-media', 'svc-recipes'], $this->provider->groups['idp-1']);

        $accounts = ServiceAccount::query()->where('user_id', $user->id)->get();
        $this->assertCount(2, $accounts);
        $this->assertTrue($accounts->every(fn (ServiceAccount $account): bool => $account->status === AccountStatus::Active && $account->approved_at !== null));

        $invitation->refresh();
        $this->assertNotNull($invitation->completed_at);
        $this->assertSame($user->id, $invitation->completed_user_id);
        $this->assertNotNull($registration->fresh()?->confirmed_at);

        // One use: the link and the confirmation are spent.
        $this->get(route('invitations.join', ['token' => $token]))->assertNotFound()->assertSee('This link is not valid (anymore). Ask the person who invited you.');
        $this->post(route('registrations.confirm', ['token' => $confirm]))->assertRedirect(route('registrations.show', ['token' => $confirm]));
        $this->assertSame(1, User::query()->where('email', 'anna.muster@example.test')->count());
    }

    public function test_preset_names_and_address_are_used_and_cannot_be_changed(): void
    {
        [$invitation, $token] = $this->invite(['first_name' => 'Jörg', 'last_name' => 'van der Berg', 'email' => 'Joerg@Example.test']);
        $this->assertSame('joerg@example.test', $invitation->email);

        $this->get(route('invitations.join', ['token' => $token]))
            ->assertOk()
            ->assertSee('Welcome, Jörg')
            ->assertDontSee('name="first_name"', false)
            ->assertSee('joerg@example.test');

        $this->join($token, ['first_name' => 'Crafted', 'last_name' => 'Name', 'email' => 'other@example.test'])->assertRedirect(route('invitations.join.sent'));
        $this->assertSame('joerg@example.test', Registration::query()->where('account_invitation_id', $invitation->id)->sole()->email);

        $this->post(route('registrations.confirm', ['token' => $this->confirmToken('joerg@example.test')]))->assertOk();

        $user = User::query()->where('email', 'joerg@example.test')->sole();
        $this->assertSame('Jörg van der Berg', $user->name);
        $this->assertSame('joerg.van-der-berg', $user->username);
        $this->assertDatabaseMissing('users', ['email' => 'other@example.test']);
    }

    public function test_a_taken_username_sends_the_person_to_the_inviter_and_an_admin_presets_another(): void
    {
        User::factory()->create(['first_name' => 'Anna', 'last_name' => 'Muster'])->forceFill(['username' => 'anna.muster'])->save();

        // Preset names: the page says so right away and shows no form.
        [, $preset] = $this->invite(['first_name' => 'Anna', 'last_name' => 'Muster']);
        $this->get(route('invitations.join', ['token' => $preset]))
            ->assertOk()
            ->assertSee('Your account cannot be set up automatically with this name')
            ->assertDontSee('name="email"', false);

        // Entered names: an error on the form, no mail, never a number.
        [, $open] = $this->invite();
        $this->join($open)->assertSessionHasErrors('first_name');
        Notification::assertNotSentTo(new AnonymousNotifiable, ConfirmInvitation::class);

        // An admin presets a free one.
        [, $token] = $this->invite(['first_name' => 'Anna', 'last_name' => 'Muster', 'username' => 'Anna.M']);
        $this->join($token)->assertRedirect(route('invitations.join.sent'));
        $this->post(route('registrations.confirm', ['token' => $this->confirmToken()]))->assertOk();

        $this->assertSame('anna.m', User::query()->where('email', 'anna.muster@example.test')->sole()->username);
        $this->assertSame(['anna.m'], $this->provider->requestedUsernames);
    }

    public function test_a_username_taken_before_the_confirmation_creates_nothing(): void
    {
        [$invitation, $token] = $this->invite();
        $this->join($token)->assertRedirect(route('invitations.join.sent'));
        $confirm = $this->confirmToken();

        // Somebody got the same username at the provider in the meantime.
        $this->provider->createUser('other@example.test', 'Other', null, 'anna.muster');

        $this->post(route('registrations.confirm', ['token' => $confirm]))
            ->assertOk()
            ->assertSee('Your account cannot be set up automatically with this name');

        $this->assertDatabaseMissing('users', ['email' => 'anna.muster@example.test']);
        $this->assertTrue($this->reload($invitation)->isOpen());
        $this->assertSame(0, ServiceAccount::query()->count());
    }

    public function test_an_existing_address_is_never_merged_and_the_person_adds_the_services_after_logging_in(): void
    {
        $existing = User::factory()->create(['first_name' => 'Existing', 'last_name' => 'Person', 'email' => 'anna.muster@example.test', 'oidc_sub' => 'sub-existing']);
        $existing->forceFill(['username' => 'existing.person'])->save();
        $otherAdmin = User::factory()->admin()->create(['email' => 'other-admin@example.test']);
        [$invitation, $token] = $this->invite(['first_name' => 'Anna', 'last_name' => 'Muster', 'service_ids' => [$this->recipes->id]]);

        // Same answer as for a new address, but the mail says "you already have an account".
        $this->join($token)->assertRedirect(route('invitations.join.sent'));
        Notification::assertNotSentTo(new AnonymousNotifiable, ConfirmInvitation::class);
        Notification::assertSentTo(new AnonymousNotifiable, InvitationAccountExists::class, fn (InvitationAccountExists $notification, array $channels, AnonymousNotifiable $notifiable): bool => $notifiable->routes['mail'] === 'anna.muster@example.test'
            && $notification->joinUrl === route('invitations.join', ['token' => $token]));
        $this->assertSame(0, Registration::query()->count());
        $this->assertSame(1, $this->reload($invitation)->confirmation_sent_count);

        // «I already have an account» comes back to the invitation after the login.
        $this->get(route('invitations.join.login', ['token' => $token]))->assertRedirect(route('login'));
        $this->assertSame(route('invitations.join', ['token' => $token]), session('url.intended'));

        $this->actingAs($existing);
        $this->get(route('invitations.join', ['token' => $token]))
            ->assertOk()
            ->assertSee('Add to my account')
            ->assertSee('Recipes');
        $this->post(route('invitations.join.accept', ['token' => $token]))->assertRedirect(route('portal'));

        $existing->refresh();
        $this->assertSame('existing.person', $existing->username);
        $this->assertSame('Existing Person', $existing->name);
        $this->assertSame(AccountStatus::Active, $existing->serviceAccounts()->sole()->status);
        $this->assertSame($existing->id, $this->reload($invitation)->completed_user_id);
        $this->assertSame(1, User::query()->where('email', 'anna.muster@example.test')->count());

        // The admins (not the creator) get a hint that the names differ.
        $audit = AuditLog::query()->where('action', AuditAction::InvitationRedeemed)->sole();
        $this->assertTrue($audit->context['existing_account'] ?? null);
        $this->assertTrue($audit->context['names_differ'] ?? null);
        Notification::assertNotSentTo($this->admin, InvitationRedeemed::class);
        Notification::assertSentTo($otherAdmin, InvitationRedeemed::class, fn (InvitationRedeemed $notification): bool => $notification->existingAccount
            && str_contains((string) json_encode($notification->toMail($otherAdmin)->toArray()), 'Please check'));
    }

    public function test_an_address_taken_after_the_mail_went_out_is_not_merged_either(): void
    {
        [$invitation, $token] = $this->invite();
        $this->join($token);
        $confirm = $this->confirmToken();
        User::factory()->create(['email' => 'anna.muster@example.test']);

        $this->post(route('registrations.confirm', ['token' => $confirm]))
            ->assertOk()
            ->assertSee('This address belongs to an account already');

        $this->assertSame(1, User::query()->where('email', 'anna.muster@example.test')->count());
        $this->assertNull($this->reload($invitation)->completed_at);
    }

    public function test_a_preset_address_binds_the_invitation_for_logged_in_persons_too(): void
    {
        $other = User::factory()->create(['email' => 'other@example.test', 'oidc_sub' => 'sub-other']);
        [$invitation, $token] = $this->invite(['email' => 'anna.muster@example.test']);

        $this->actingAs($other);
        $this->get(route('invitations.join', ['token' => $token]))->assertOk()->assertSee('This invitation is for another email address');
        $this->post(route('invitations.join.accept', ['token' => $token]))->assertSessionHasErrors('invitation');

        $this->assertNull($this->reload($invitation)->completed_at);
        $this->assertSame(0, $other->serviceAccounts()->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidStates(): array
    {
        return ['unknown' => ['unknown'], 'wrong length' => ['short'], 'expired' => ['expired'], 'revoked' => ['revoked'], 'redeemed' => ['redeemed']];
    }

    #[DataProvider('invalidStates')]
    public function test_every_invalid_link_gets_the_same_neutral_page(string $state): void
    {
        [$invitation, $token] = $this->invite();

        match ($state) {
            'unknown' => $token = AccountInvitation::newToken(),
            'short' => $token = 'abc',
            'expired' => $invitation->forceFill(['expires_at' => now()->subMinute()])->save(),
            'revoked' => $invitation->forceFill(['revoked_at' => now()])->save(),
            'redeemed' => $invitation->forceFill(['completed_at' => now(), 'completed_user_id' => $this->admin->id])->save(),
            default => throw new \LogicException("Unknown state {$state}"),
        };

        $neutral = 'This link is not valid (anymore). Ask the person who invited you.';

        $this->get(route('invitations.join', ['token' => $token]))->assertNotFound()->assertSee($neutral)->assertDontSee('name="email"', false);
        $this->join($token)->assertNotFound()->assertSee($neutral);
        $this->get(route('invitations.join.login', ['token' => $token]))->assertNotFound()->assertSee($neutral);
        $this->actingAs($this->admin)->post(route('invitations.join.accept', ['token' => $token]))->assertNotFound()->assertSee($neutral);
        $this->assertSame(0, Registration::query()->count());
    }

    public function test_a_pending_confirmation_of_a_revoked_invitation_is_not_valid(): void
    {
        [$invitation, $token] = $this->invite();
        $this->join($token);
        $confirm = $this->confirmToken();

        $invitation->forceFill(['revoked_at' => now()])->save();

        $this->get(route('registrations.show', ['token' => $confirm]))->assertOk()->assertSee('Link not valid');
        $this->post(route('registrations.confirm', ['token' => $confirm]))->assertNotFound()->assertSee('This link is not valid (anymore)');
        $this->assertDatabaseMissing('users', ['email' => 'anna.muster@example.test']);
    }

    public function test_the_honeypot_and_the_time_trap_stop_bots(): void
    {
        [, $token] = $this->invite();

        $this->join($token, ['website' => 'https://spam.example'])->assertSessionHasErrors('form');
        $this->join($token, [], secondsAgo: 1)->assertSessionHasErrors('form');
        $this->join($token, ['rendered_at' => 'garbage'])->assertSessionHasErrors('form');

        Notification::assertNotSentTo(new AnonymousNotifiable, ConfirmInvitation::class);
        $this->assertSame(0, Registration::query()->count());
    }

    public function test_the_join_form_is_throttled(): void
    {
        [, $token] = $this->invite();

        for ($i = 0; $i < 10; $i++) {
            $this->join($token, ['website' => 'x']);
        }

        $this->join($token)->assertTooManyRequests();
    }

    public function test_at_most_three_confirmation_mails_per_invitation(): void
    {
        [$invitation, $token] = $this->invite();

        $this->join($token)->assertRedirect(route('invitations.join.sent'));
        $this->join($token, ['email' => 'second@example.test'])->assertRedirect(route('invitations.join.sent'));
        $this->join($token, ['email' => 'third@example.test'])->assertRedirect(route('invitations.join.sent'));
        $this->join($token, ['email' => 'fourth@example.test'])->assertSessionHasErrors('email');

        $this->assertSame(3, $this->reload($invitation)->confirmation_sent_count);
        Notification::assertSentTimes(ConfirmInvitation::class, 3);
        // A new address replaces the open confirmation.
        $this->assertSame('third@example.test', Registration::query()->sole()->email);

        $this->actingAs($this->admin);
        $this->assertThrows(fn () => app(Invitations::class)->resendConfirmation($this->reload($invitation)), \DomainException::class);
    }

    public function test_resending_the_confirmation_replaces_the_link(): void
    {
        [$invitation, $token] = $this->invite();
        $this->join($token);
        $first = $this->confirmToken();

        $this->actingAs($this->admin);
        app(Invitations::class)->resendConfirmation($invitation);
        auth()->logout();

        $second = $this->confirmToken();
        $this->assertNotSame($first, $second);
        $this->get(route('registrations.show', ['token' => $first]))->assertSee('Link not valid');
        $this->post(route('registrations.confirm', ['token' => $second]))->assertOk();
        $this->assertSame(2, $this->reload($invitation)->confirmation_sent_count);
    }

    public function test_a_new_link_invalidates_the_old_one(): void
    {
        [$invitation, $old] = $this->invite();
        $this->join($old);

        $this->actingAs($this->admin);
        $new = app(Invitations::class)->renewLink($invitation);
        auth()->logout();

        $this->get(route('invitations.join', ['token' => $old]))->assertNotFound();
        $this->get(route('invitations.join', ['token' => $new]))->assertOk();
        // The open confirmation of the old link is gone, too.
        $this->assertSame(0, Registration::query()->count());
    }

    public function test_extend_and_revoke(): void
    {
        [$invitation] = $this->invite(['validity_days' => 1]);
        $invitation->forceFill(['expires_at' => now()->subDay()])->save();
        $this->actingAs($this->admin);

        app(Invitations::class)->extend($invitation, 30);
        $this->assertTrue($this->reload($invitation)->isOpen());
        $this->assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), $this->reload($invitation)->expires_at->getTimestamp(), 5);
        $this->assertThrows(fn () => app(Invitations::class)->extend($invitation, 12), \DomainException::class);

        app(Invitations::class)->revoke($invitation);
        $this->assertSame($this->admin->id, $this->reload($invitation)->revoked_by);
        $this->assertThrows(fn () => app(Invitations::class)->extend($this->reload($invitation), 7), \DomainException::class);
    }

    public function test_redeeming_runs_the_connectors_like_any_activation(): void
    {
        $manual = Service::factory()->create(['key' => 'manual-service', 'connector' => 'manual', 'requires_email' => false]);
        // Only services without an email requirement: the confirmation is switched on explicitly.
        [, $token] = $this->invite(['service_ids' => [$manual->id], 'requires_email' => true]);

        $this->join($token);
        $this->post(route('registrations.confirm', ['token' => $this->confirmToken()]))->assertOk();

        Notification::assertSentTo($this->admin, ManualSetupNeeded::class);
        $this->assertSame(AccountStatus::Active, ServiceAccount::query()->where('service_id', $manual->id)->sole()->status);
    }

    public function test_a_suspended_account_stays_suspended(): void
    {
        $existing = User::factory()->create(['email' => 'anna.muster@example.test', 'oidc_sub' => 'sub-existing']);
        ServiceAccount::factory()->for($existing)->for($this->recipes)->create(['status' => AccountStatus::Suspended]);
        [, $token] = $this->invite();

        $this->actingAs($existing)->post(route('invitations.join.accept', ['token' => $token]))->assertRedirect(route('portal'));

        $this->assertSame(AccountStatus::Suspended, $existing->serviceAccounts()->sole()->status);
    }

    public function test_invitations_work_without_the_public_sign_up_but_need_a_managed_provider(): void
    {
        config(['login.signup' => false]);
        $this->get(route('registrations.account'))->assertNotFound();

        [, $token] = $this->invite();
        $this->get(route('invitations.join', ['token' => $token]))->assertOk();
        $this->join($token)->assertRedirect(route('invitations.join.sent'));
        $this->post(route('registrations.confirm', ['token' => $this->confirmToken()]))->assertOk();
        $this->assertDatabaseHas('users', ['email' => 'anna.muster@example.test']);

        [, $later] = $this->invite();
        $this->provider->manages = false;
        $this->get(route('invitations.join', ['token' => $later]))->assertNotFound()->assertSee('This link is not valid (anymore)');
        $this->actingAs($this->admin);
        $this->assertThrows(fn () => app(Invitations::class)->create([]), \DomainException::class);
    }

    public function test_moderators_offer_only_released_services_never_set_a_username_and_have_a_quota(): void
    {
        config(['invitations.max_open_per_moderator' => 2]);
        $moderator = $this->moderator(ModeratorLevel::Invite);
        $this->actingAs($moderator);
        $invitations = app(Invitations::class);

        $this->assertSame([$this->media->id], $invitations->offerableServices($moderator)->modelKeys());
        // invitation_default only preselects what the moderator may offer.
        $this->assertSame([], $invitations->defaultServiceIds($moderator));
        $this->assertThrows(fn () => $invitations->create(['service_ids' => [$this->recipes->id]]), AuthorizationException::class);
        $this->assertThrows(fn () => $invitations->create(['first_name' => 'Anna', 'last_name' => 'Muster', 'username' => 'anna.crafted']), AuthorizationException::class);
        $this->assertSame(0, AccountInvitation::query()->count());

        $invitations->create(['service_ids' => [$this->media->id]]);
        $invitations->create([]);
        $this->assertTrue($invitations->quotaReached($moderator));
        $this->assertThrows(fn () => $invitations->create([]), \DomainException::class);

        // Admins have no quota.
        $this->actingAs($this->admin);
        for ($i = 0; $i < 3; $i++) {
            $invitations->create([]);
        }
        $this->assertFalse($invitations->quotaReached($this->admin));
    }

    public function test_the_admins_but_not_the_creator_get_mails(): void
    {
        $other = User::factory()->admin()->create(['email' => 'other-admin@example.test']);
        $moderator = $this->moderator(ModeratorLevel::Invite);

        [, $token] = $this->invite(['service_ids' => [$this->media->id]], as: $moderator);
        Notification::assertSentTo([$this->admin, $other], InvitationCreated::class);
        Notification::assertNotSentTo($moderator, InvitationCreated::class);

        $this->invite(as: $this->admin);
        Notification::assertSentToTimes($this->admin, InvitationCreated::class, 1);
        Notification::assertSentToTimes($other, InvitationCreated::class, 2);

        $this->join($token);
        $this->post(route('registrations.confirm', ['token' => $this->confirmToken()]))->assertOk();
        Notification::assertSentTo([$this->admin, $other], InvitationRedeemed::class);
        Notification::assertNotSentTo($moderator, InvitationRedeemed::class);
    }

    public function test_a_confirmation_opened_while_a_moderator_is_logged_in_runs_as_the_system(): void
    {
        $moderator = $this->moderator(ModeratorLevel::Invite);
        [$invitation, $token] = $this->invite(['first_name' => 'Anna', 'last_name' => 'Muster', 'username' => 'anna.m']);
        $this->join($token);
        $confirm = $this->confirmToken();

        $this->actingAs($moderator)->post(route('registrations.confirm', ['token' => $confirm]))->assertOk();

        $this->assertSame('anna.m', User::query()->where('email', 'anna.muster@example.test')->sole()->username);
        $this->assertSame(0, AuditLog::query()->where('action', AuditAction::PersonCreated)->count());
        $this->assertNull(AuditLog::query()->where('action', AuditAction::InvitationRedeemed)->sole()->actor_id);
        $this->assertNotNull($this->reload($invitation)->completed_at);
    }

    public function test_every_staff_action_is_audited_without_secrets(): void
    {
        [$invitation, $token] = $this->invite(['email' => 'anna.muster@example.test', 'note' => 'Test note']);
        $this->join($token);
        $confirm = $this->confirmToken();

        $this->actingAs($this->admin);
        $invitations = app(Invitations::class);
        $invitations->resendConfirmation($invitation);
        $renewed = $invitations->renewLink($invitation);
        $invitations->extend($invitation, 7);
        $invitations->revoke($invitation);

        $actions = AuditLog::query()->where('subject_type', $invitation->getMorphClass())->where('subject_id', $invitation->id)->pluck('action')->all();
        $this->assertSame([
            AuditAction::InvitationCreated,
            AuditAction::InvitationConfirmationResent,
            AuditAction::InvitationLinkRenewed,
            AuditAction::InvitationExtended,
            AuditAction::InvitationRevoked,
        ], $actions);
        $this->assertTrue(AuditLog::query()->where('action', AuditAction::InvitationCreated)->sole()->actor?->is($this->admin));

        $log = (string) json_encode(AuditLog::query()->get()->map->getAttributes());
        foreach ([$token, $renewed, $confirm, hash('sha256', $token), 'anna.muster@example.test', 'Test note'] as $secret) {
            $this->assertStringNotContainsString($secret, $log);
        }
    }

    private function reload(AccountInvitation $invitation): AccountInvitation
    {
        return AccountInvitation::query()->findOrFail($invitation->id);
    }
}
