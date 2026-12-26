<?php

namespace Tests\Feature;

use App\Accounts\Access;
use App\Accounts\PersonEmail;
use App\Accounts\PersonEmailConflict;
use App\Enums\LoginState;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Identity\IdentityUser;
use App\Models\Registration;
use App\Models\Service;
use App\Models\User;
use App\Notifications\ConfirmRegistration;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Fakes\FakeIdentityProvider;
use Tests\TestCase;

class PersonEmailTest extends TestCase
{
    use RefreshDatabase;

    private FakeIdentityProvider $provider;

    private User $listed;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Notification::fake();
        $this->travelTo(Carbon::parse('2026-12-26 10:00'));
        $this->provider = $this->fakeIdentityProvider();
        $this->listed = User::factory()->create(['name' => 'Test Listed', 'email' => null, 'email_verified_at' => null, 'password' => null]);
    }

    /**
     * Requests the confirmation and returns the token of the mailed link.
     */
    private function request(User $user, string $email): string
    {
        app(PersonEmail::class)->request($user, $email);
        $token = null;

        Notification::assertSentTo(new AnonymousNotifiable, ConfirmRegistration::class, function (ConfirmRegistration $notification, array $channels, AnonymousNotifiable $notifiable) use (&$token, $email): bool {
            $token = $notification->token;

            return $notification->addedByAdmin && $notifiable->routes['mail'] === mb_strtolower($email);
        });

        return (string) $token;
    }

    public function test_adding_an_address_waits_for_the_confirmation(): void
    {
        $this->request($this->listed, 'Listed@Example.test');

        $this->listed->refresh();
        $this->assertNull($this->listed->email);
        $this->assertSame(LoginState::Pending, $this->listed->loginState());
        $this->assertSame('listed@example.test', $this->listed->pendingEmailRegistration()?->email);
        $this->assertFalse(app(Access::class)->allows($this->listed, Service::factory()->create()));

        // A new link replaces the open one.
        app(PersonEmail::class)->request($this->listed, 'second@example.test');
        $this->assertSame(1, $this->listed->registrations()->count());
        $this->assertSame('second@example.test', $this->listed->pendingEmailRegistration()?->email);

        // Expired links count as listed again.
        $this->travel(Registration::LIFETIME_DAYS + 1)->days();
        $this->assertSame(LoginState::Listed, $this->listed->fresh()?->loginState());
    }

    public function test_confirming_sets_the_address_and_creates_the_identity(): void
    {
        $token = $this->request($this->listed, 'listed@example.test');

        // The link only shows a button (mail scanners must not confirm).
        $this->get(route('registrations.show', ['token' => $token]))->assertOk()->assertSee('listed@example.test');
        $this->assertNull($this->listed->fresh()?->email);

        $this->post(route('registrations.confirm', ['token' => $token]))->assertOk()->assertSee('login code');

        $person = $this->listed->fresh();
        $this->assertNotNull($person);
        $this->assertSame('listed@example.test', $person->email);
        $this->assertNotNull($person->email_verified_at);
        $this->assertSame('idp-1', $person->oidc_sub);
        $this->assertSame(['idp-1'], $this->provider->loginCodes);
        $this->assertSame('Test Listed', $this->provider->users['idp-1']->name);
        $this->assertSame(LoginState::Account, $person->loginState());
        $this->assertTrue($person->canUseEmailServices());
        $this->assertSame(1, User::query()->count());

        // The link is used up.
        $this->post(route('registrations.confirm', ['token' => $token]))->assertRedirect(route('registrations.show', ['token' => $token]));
    }

    public function test_an_existing_identity_with_the_address_is_linked_without_a_login_code(): void
    {
        $this->provider->users['idp-9'] = new IdentityUser('idp-9', 'listed@example.test', 'Test Identity');
        $token = $this->request($this->listed, 'listed@example.test');

        $this->post(route('registrations.confirm', ['token' => $token]))->assertOk();

        $this->assertSame('idp-9', $this->listed->fresh()?->oidc_sub);
        $this->assertSame([], $this->provider->loginCodes);
        $this->assertTrue($this->provider->verified['idp-9']);
    }

    public function test_without_a_managed_provider_only_the_address_is_confirmed(): void
    {
        $this->fakeIdentityProvider(manages: false);
        $token = $this->request($this->listed, 'listed@example.test');

        $this->post(route('registrations.confirm', ['token' => $token]))->assertOk();

        $person = $this->listed->fresh();
        $this->assertNotNull($person);
        $this->assertSame('listed@example.test', $person->email);
        $this->assertNotNull($person->email_verified_at);
        $this->assertNull($person->oidc_sub);
        $this->assertTrue($person->canUseEmailServices());
    }

    public function test_an_address_of_another_person_is_refused(): void
    {
        $owner = User::factory()->create(['name' => 'Test Owner', 'email' => 'owner@example.test']);

        try {
            app(PersonEmail::class)->request($this->listed, 'OWNER@example.test');
            $this->fail('No conflict.');
        } catch (PersonEmailConflict $conflict) {
            $this->assertTrue($conflict->owner->is($owner));
            $this->assertStringContainsString('belongs to Test Owner already', $conflict->getMessage());
        }

        $this->assertSame(0, Registration::query()->count());
        Notification::assertNothingSent();
    }

    public function test_an_address_taken_before_the_confirmation_fails_without_changes(): void
    {
        $token = $this->request($this->listed, 'listed@example.test');
        User::factory()->create(['email' => 'listed@example.test']);

        $this->post(route('registrations.confirm', ['token' => $token]))->assertOk()->assertSee('contact an admin');

        $this->assertNull($this->listed->fresh()?->email);
        $this->assertNull($this->listed->fresh()?->oidc_sub);
        $this->assertSame([], $this->provider->users);
        $this->assertNull(Registration::query()->firstOrFail()->confirmed_at);
    }

    public function test_an_identity_of_another_person_fails_the_confirmation(): void
    {
        $this->provider->users['idp-9'] = new IdentityUser('idp-9', 'listed@example.test', 'Test Identity');
        User::factory()->create(['email' => 'other@example.test', 'oidc_sub' => 'idp-9']);
        $token = $this->request($this->listed, 'listed@example.test');

        $this->post(route('registrations.confirm', ['token' => $token]))->assertOk()->assertSee('contact an admin');

        $this->assertNull($this->listed->fresh()?->oidc_sub);
        $this->assertNull($this->listed->fresh()?->email);
    }

    public function test_only_persons_without_a_confirmed_address_or_login_can_get_the_link(): void
    {
        $email = app(PersonEmail::class);

        $this->assertTrue($email->canRequest($this->listed));
        $this->assertTrue($email->canRequest(User::factory()->unverified()->create()));
        $this->assertFalse($email->canRequest(User::factory()->create()));
        $this->assertFalse($email->canRequest(User::factory()->unverified()->create(['oidc_sub' => 'sub-x'])));

        $this->expectException(\DomainException::class);
        $email->request(User::factory()->create(), 'new@example.test');
    }

    public function test_the_person_page_shows_the_state_and_adds_the_address(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->admin()->create());
        User::factory()->create(['name' => 'Test Owner', 'email' => 'owner@example.test']);

        Livewire::test(EditUser::class, ['record' => $this->listed->getRouteKey()])
            ->assertSee('Listed only')
            ->assertFormFieldDisabled('email')
            ->callAction('addEmail', ['email' => 'owner@example.test'])
            ->assertNotified('The address belongs to another person');
        $this->assertSame(0, Registration::query()->count());

        Livewire::test(EditUser::class, ['record' => $this->listed->getRouteKey()])
            ->callAction('addEmail', ['email' => 'listed@example.test'])
            ->assertHasNoActionErrors()
            ->assertNotified('Confirmation link sent to listed@example.test.');
        $this->assertSame('listed@example.test', $this->listed->pendingEmailRegistration()?->email);

        Livewire::test(EditUser::class, ['record' => $this->listed->getRouteKey()])
            ->assertSee('Email pending')
            ->assertSee('Waiting for the confirmation of listed@example.test');

        $linked = User::factory()->create(['oidc_sub' => 'sub-linked']);
        Livewire::test(EditUser::class, ['record' => $linked->getRouteKey()])
            ->assertActionHidden('addEmail')
            ->assertSee('With account');
    }

    public function test_the_users_list_shows_and_filters_the_login_state(): void
    {
        Filament::setCurrentPanel('admin');
        // Only the local emergency password, no identity: still a login.
        $admin = User::factory()->admin()->create(['oidc_sub' => null]);
        $this->actingAs($admin);
        $pending = User::factory()->create(['name' => 'Test Pending', 'email' => null, 'email_verified_at' => null, 'password' => null]);
        app(PersonEmail::class)->request($pending, 'pending@example.test');

        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$admin, $pending, $this->listed])
            ->assertTableColumnStateSet('login_state', LoginState::Listed, $this->listed)
            ->assertTableColumnStateSet('login_state', LoginState::Pending, $pending)
            ->assertTableColumnStateSet('login_state', LoginState::Account, $admin)
            ->filterTable('login_state', LoginState::Listed->value)
            ->assertCanSeeTableRecords([$this->listed])
            ->assertCanNotSeeTableRecords([$admin, $pending])
            ->filterTable('login_state', LoginState::Pending->value)
            ->assertCanSeeTableRecords([$pending])
            ->assertCanNotSeeTableRecords([$admin, $this->listed])
            ->filterTable('login_state', LoginState::Account->value)
            ->assertCanSeeTableRecords([$admin])
            ->assertCanNotSeeTableRecords([$pending, $this->listed]);
    }
}
