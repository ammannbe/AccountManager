<?php

namespace Tests\Feature;

use App\Accounts\PersonEmail;
use App\Identity\IdentityProviderException;
use App\Identity\IdentityUser;
use App\Identity\PocketIdProvider;
use App\Models\Registration;
use App\Models\User;
use App\Notifications\ConfirmRegistration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class UsernameIdentityProviderTest extends TestCase
{
    use RefreshDatabase;

    private function provider(): PocketIdProvider
    {
        return new PocketIdProvider('https://login.example.com', 'api-key', '1h', apiVersion: 'v2');
    }

    /**
     * @param  list<array<string, mixed>>  $data
     * @return array<string, mixed>
     */
    private function page(array $data): array
    {
        return ['data' => $data, 'pagination' => ['totalPages' => 1, 'currentPage' => 1]];
    }

    public function test_an_explicit_username_is_used_exactly(): void
    {
        Http::fake([
            'login.example.com/api/users?*' => Http::response($this->page([['id' => 'u1', 'username' => 'anna.muster2']])),
            'login.example.com/api/users' => Http::response(['id' => 'new-id', 'username' => 'anna.muster', 'email' => 'anna@example.test', 'displayName' => 'Anna Muster']),
        ]);

        $user = $this->provider()->createUser('anna@example.test', 'Anna Muster', 'de', 'Anna.Muster');

        $this->assertSame('anna.muster', $user->username);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && $request['username'] === 'anna.muster' && $request['email'] === 'anna@example.test');
    }

    public function test_a_taken_username_fails_without_a_suffix(): void
    {
        Http::fake([
            'login.example.com/api/users?*' => Http::response($this->page([['id' => 'u1', 'username' => 'Anna.Muster']])),
            'login.example.com/api/users' => Http::response(['id' => 'new-id']),
        ]);

        try {
            $this->provider()->createUser('anna@example.test', 'Anna Muster', null, 'anna.muster');
            $this->fail('A taken username must fail.');
        } catch (IdentityProviderException $exception) {
            $this->assertStringContainsString('anna.muster', $exception->getMessage());
            $this->assertStringContainsString('taken', $exception->getMessage());
        }

        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
    }

    public function test_a_username_rejected_by_pocket_id_gets_the_clear_message(): void
    {
        Http::fake([
            'login.example.com/api/users?*' => Http::response($this->page([])),
            'login.example.com/api/users' => Http::response(['error' => 'Username is already in use'], 400),
        ]);

        $this->expectException(IdentityProviderException::class);
        $this->expectExceptionMessage('The username anna.muster is taken at the identity provider');

        $this->provider()->createUser('anna@example.test', 'Anna Muster', null, 'anna.muster');
    }

    public function test_without_a_username_it_is_derived_from_the_address_as_before(): void
    {
        Http::fake([
            'login.example.com/api/users?*' => Http::response($this->page([['id' => 'u1', 'username' => 'anna']])),
            'login.example.com/api/users' => Http::response(['id' => 'new-id']),
        ]);

        $this->provider()->createUser('anna@example.test', 'Anna Muster');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && $request['username'] === 'anna2');
    }

    public function test_updating_changes_the_username_or_fails_on_a_conflict(): void
    {
        $current = ['id' => 'u1', 'username' => 'anna', 'email' => 'anna@example.test', 'emailVerified' => true, 'locale' => 'de', 'isAdmin' => false, 'disabled' => false];

        Http::fake([
            'login.example.com/api/users/u1' => Http::sequence()->push($current)->push(['id' => 'u1'])->push($current)->push($current)->push(['id' => 'u1']),
            'login.example.com/api/users?*' => Http::response($this->page([
                ['id' => 'u1', 'username' => 'anna'],
                ['id' => 'u2', 'username' => 'taken.name'],
            ])),
        ]);

        $this->provider()->updateUser('u1', 'Anna Muster', null, 'Anna.Muster');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT' && $request['username'] === 'anna.muster' && $request['email'] === 'anna@example.test');

        try {
            $this->provider()->updateUser('u1', 'Anna Muster', null, 'taken.name');
            $this->fail('A taken username must fail.');
        } catch (IdentityProviderException $exception) {
            $this->assertStringContainsString('taken.name', $exception->getMessage());
        }

        // The own current username is no conflict.
        $this->provider()->updateUser('u1', 'Anna Muster', null, 'ANNA');
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT' && $request['username'] === 'anna');
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT' && $request['username'] === 'taken.name');
    }

    public function test_the_users_carry_their_username(): void
    {
        Http::fake(['login.example.com/api/users?*' => Http::response($this->page([['id' => 'u1', 'username' => 'anna.muster', 'email' => 'anna@example.test']]))]);

        $this->assertSame('anna.muster', $this->provider()->users()[0]->username);
    }

    public function test_adding_an_email_creates_the_identity_with_the_persons_username(): void
    {
        Http::fake();
        Notification::fake();
        $idp = $this->fakeIdentityProvider();
        $person = User::factory()->create(['name' => 'Test Listed', 'first_name' => 'Test', 'last_name' => 'Listed', 'email' => null, 'email_verified_at' => null, 'password' => null]);
        $person->username = 'test.listed';
        $person->save();

        $token = $this->requestEmail($person, 'listed@example.test');
        $this->post(route('registrations.confirm', ['token' => $token]))->assertOk();

        $person->refresh();
        $this->assertNotNull($person->oidc_sub);
        $this->assertSame(['test.listed'], $idp->requestedUsernames);
        $this->assertSame('test.listed', $idp->users[(string) $person->oidc_sub]->username);
    }

    public function test_a_username_taken_at_the_provider_rolls_the_confirmation_back(): void
    {
        Http::fake();
        Notification::fake();
        $idp = $this->fakeIdentityProvider();
        $idp->users['idp-9'] = new IdentityUser('idp-9', 'other@example.test', 'Other', username: 'test.listed');
        $person = User::factory()->create(['name' => 'Test Listed', 'email' => null, 'email_verified_at' => null, 'password' => null]);
        $person->username = 'test.listed';
        $person->save();

        $token = $this->requestEmail($person, 'listed@example.test');
        $this->post(route('registrations.confirm', ['token' => $token]))->assertOk()->assertViewIs('registrations.failed');

        $person->refresh();
        $this->assertNull($person->oidc_sub);
        $this->assertNull($person->email);
        $this->assertNull(Registration::query()->sole()->confirmed_at);
    }

    public function test_self_registrations_keep_the_derived_username(): void
    {
        Http::fake();
        Notification::fake();
        $idp = $this->fakeIdentityProvider();
        $registration = Registration::query()->create([
            'email' => 'new.person@example.test',
            'name' => 'New Person',
            'token_hash' => Registration::hash('self-token'),
            'expires_at' => now()->addDay(),
        ]);

        $this->post(route('registrations.confirm', ['token' => 'self-token']))->assertOk();

        $this->assertNotNull($registration->fresh()?->confirmed_at);
        $this->assertSame([null], $idp->requestedUsernames);
        $this->assertNull(User::query()->where('email', 'new.person@example.test')->value('username'));
    }

    private function requestEmail(User $person, string $email): string
    {
        app(PersonEmail::class)->request($person, $email);
        $token = null;

        Notification::assertSentTo(new AnonymousNotifiable, ConfirmRegistration::class, function (ConfirmRegistration $notification) use (&$token): bool {
            $token = $notification->token;

            return true;
        });

        return (string) $token;
    }
}
