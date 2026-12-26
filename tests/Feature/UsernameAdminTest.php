<?php

namespace Tests\Feature;

use App\Accounts\Usernames;
use App\Enums\AuditAction;
use App\Enums\ModeratorLevel;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Identity\IdentityUser;
use App\Models\AuditLog;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Fakes\FakeIdentityProvider;
use Tests\TestCase;

class UsernameAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $moderator;

    private FakeIdentityProvider $idp;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Mail::fake();
        Notification::fake();
        Filament::setCurrentPanel('admin');
        $this->idp = $this->fakeIdentityProvider();

        $this->admin = User::factory()->admin()->create(['name' => 'Test Admin', 'oidc_sub' => 'sub-admin']);
        $this->moderator = User::factory()->create(['name' => 'Test Manager', 'oidc_sub' => 'sub-manager']);
        $this->moderator->moderator_level = ModeratorLevel::Manage;
        $this->moderator->save();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function person(array $attributes = [], ?string $username = null): User
    {
        $user = User::factory()->create(['name' => 'Test Person', 'email' => 'person@example.test', ...$attributes]);

        if ($username !== null) {
            $user->username = $username;
            $user->save();
        }

        return $user;
    }

    public function test_the_display_name_follows_first_and_last_name(): void
    {
        $user = User::factory()->create(['name' => 'Old', 'first_name' => '  Anna ', 'last_name' => 'van  der Berg']);

        $this->assertSame('Anna van der Berg', $user->name);
        $this->assertSame('van der Berg', $user->last_name);
        $this->assertTrue($user->hasCompleteName());

        $user->update(['last_name' => 'Muster']);
        $this->assertSame('Anna Muster', $user->fresh()?->name);

        // A direct change of only the name (profile) wins: the parts follow it or are cleared.
        $user->update(['name' => 'Anna Beispiel']);
        $this->assertSame(['Anna', 'Beispiel'], [$user->first_name, $user->last_name]);
        $user->update(['name' => 'Anna Maria Beispiel']);
        $user->refresh();
        $this->assertSame('Anna Maria Beispiel', $user->name);
        $this->assertFalse($user->hasCompleteName());

        // Existing persons without names stay as they are.
        $legacy = User::factory()->create(['name' => 'Only One Name Here']);
        $this->assertSame('Only One Name Here', $legacy->fresh()?->name);
        $this->assertNull($legacy->username);
    }

    public function test_admins_create_a_person_with_the_live_suggestion(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(CreateUser::class)
            ->fillForm(['first_name' => 'Jürg', 'last_name' => 'Müller-Meier'])
            ->assertSchemaStateSet(['username' => 'juerg.mueller-meier'])
            ->assertSee('The username juerg.mueller-meier is free.')
            ->fillForm(['email' => 'juerg@example.test'])
            ->call('create')
            ->assertHasNoFormErrors();

        $person = User::query()->where('email', 'juerg@example.test')->firstOrFail();
        $this->assertSame(['Jürg', 'Müller-Meier', 'Jürg Müller-Meier', 'juerg.mueller-meier'], [$person->first_name, $person->last_name, $person->name, $person->username]);

        $log = AuditLog::query()->where('action', AuditAction::UsernameChanged)->sole();
        $this->assertSame(['from' => null, 'to' => 'juerg.mueller-meier', 'source' => 'generated'], $log->context);
        $this->assertSame($this->admin->id, $log->actor_id);
    }

    public function test_admins_may_override_the_username_and_a_taken_one_is_refused(): void
    {
        $this->person(['name' => 'Anna Muster', 'first_name' => 'Anna', 'last_name' => 'Muster', 'email' => 'anna@example.test'], 'anna.muster');
        $this->actingAs($this->admin);

        Livewire::test(CreateUser::class)
            ->fillForm(['first_name' => 'Anna', 'last_name' => 'Muster', 'email' => 'anna2@example.test'])
            ->assertSchemaStateSet(['username' => 'anna.muster'])
            ->assertSee('belongs to another person')
            ->call('create')
            ->assertHasFormErrors(['username']);

        $this->assertSame(1, User::query()->where('first_name', 'Anna')->count());

        Livewire::test(CreateUser::class)
            ->fillForm(['first_name' => 'Anna', 'last_name' => 'Muster', 'email' => 'anna2@example.test', 'username' => 'Anna.Muster2'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame('anna.muster2', User::query()->where('email', 'anna2@example.test')->value('username'));
        $this->assertSame('admin', AuditLog::query()->where('action', AuditAction::UsernameChanged)->latest('id')->first()?->context['source']);

        Livewire::test(CreateUser::class)
            ->fillForm(['first_name' => 'Root', 'last_name' => 'User', 'username' => 'root'])
            ->call('create')
            ->assertHasFormErrors(['username']);
    }

    public function test_new_persons_need_first_and_last_name(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(CreateUser::class)
            ->fillForm(['first_name' => '', 'last_name' => '', 'email' => 'x@example.test', 'username' => 'some.one'])
            ->call('create')
            ->assertHasFormErrors(['first_name' => 'required', 'last_name' => 'required']);

        $this->actingAs($this->moderator);

        Livewire::test(CreateUser::class)
            ->fillForm(['first_name' => 'Test', 'last_name' => ''])
            ->call('create')
            ->assertHasFormErrors(['last_name' => 'required']);
    }

    public function test_moderators_get_the_generated_username_and_cannot_choose_another(): void
    {
        $this->actingAs($this->moderator);

        Livewire::test(CreateUser::class)
            ->fillForm(['first_name' => 'Eva', 'last_name' => 'Beispiel'])
            ->assertSchemaStateSet(['username' => 'eva.beispiel'])
            ->assertFormFieldIsDisabled('username')
            // A crafted request with another username is ignored.
            ->set('data.username', 'crafted.name')
            ->call('create')
            ->assertHasNoFormErrors();

        $person = User::query()->where('first_name', 'Eva')->firstOrFail();
        $this->assertSame('eva.beispiel', $person->username);
        $this->assertSame('generated', AuditLog::query()->where('action', AuditAction::UsernameChanged)->sole()->context['source']);
    }

    public function test_moderators_create_a_person_without_username_when_it_is_taken(): void
    {
        $this->person(['first_name' => 'Eva', 'last_name' => 'Beispiel'], 'eva.beispiel');
        $this->actingAs($this->moderator);

        Livewire::test(CreateUser::class)
            ->fillForm(['first_name' => 'Eva', 'last_name' => 'Beispiel'])
            ->assertSee('belongs to another person')
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified('Saved without a username');

        $this->assertNull(User::query()->where('first_name', 'Eva')->whereNull('email')->value('username'));
    }

    public function test_a_crafted_request_of_a_moderator_cannot_change_a_username(): void
    {
        $person = $this->person(['first_name' => 'Test', 'last_name' => 'Person'], 'test.person');
        $this->actingAs($this->moderator);

        Livewire::test(EditUser::class, ['record' => $person->getRouteKey()])
            ->assertFormFieldIsDisabled('username')
            ->set('data.username', 'crafted.name')
            ->fillForm(['last_name' => 'Renamed'])
            ->call('save')
            ->assertHasNoFormErrors();

        $person->refresh();
        $this->assertSame('test.person', $person->username);
        $this->assertSame('Test Renamed', $person->name);
        $this->assertSame(['fields' => 'name,last_name'], AuditLog::query()->where('action', AuditAction::NameChanged)->sole()->context);

        // In code too: the model refuses username changes of moderators.
        $this->assertThrows(fn () => $person->forceFill(['username' => 'other.name'])->save(), AuthorizationException::class);
        $this->assertThrows(fn () => app(Usernames::class)->change($person, 'other.name'), AuthorizationException::class);
        $this->assertThrows(fn () => User::factory()->create(['first_name' => 'Eva', 'last_name' => 'Beispiel', 'username' => 'not.generated']), AuthorizationException::class);
        $this->assertSame('test.person', $person->fresh()?->username);
    }

    public function test_plain_users_cannot_open_the_person_forms(): void
    {
        $person = $this->person();
        $this->actingAs(User::factory()->create(['oidc_sub' => 'sub-plain']));

        $this->get(EditUser::getUrl(['record' => $person]))->assertForbidden();
        $this->get(CreateUser::getUrl())->assertForbidden();
    }

    public function test_admins_change_the_username_also_at_the_identity_provider(): void
    {
        $this->idp->users['idp-1'] = new IdentityUser('idp-1', 'person@example.test', 'Test Person', username: 'person');
        $person = $this->person(['oidc_sub' => 'idp-1', 'first_name' => 'Test', 'last_name' => 'Person']);
        $this->actingAs($this->admin);

        Livewire::test(EditUser::class, ['record' => $person->getRouteKey()])
            ->fillForm(['username' => 'Test.Person'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('test.person', $person->fresh()?->username);
        $this->assertSame('test.person', $this->idp->users['idp-1']->username);
        $this->assertSame(['from' => null, 'to' => 'test.person', 'source' => 'admin'], AuditLog::query()->where('action', AuditAction::UsernameChanged)->sole()->context);
    }

    public function test_a_conflict_at_the_identity_provider_keeps_the_local_username(): void
    {
        $this->idp->users['idp-1'] = new IdentityUser('idp-1', 'person@example.test', 'Test Person', username: 'test.person');
        $this->idp->users['idp-2'] = new IdentityUser('idp-2', 'other@example.test', 'Other', username: 'taken.name');
        $person = $this->person(['oidc_sub' => 'idp-1'], 'test.person');
        $this->actingAs($this->admin);

        // The form already refuses names taken at the provider …
        Livewire::test(EditUser::class, ['record' => $person->getRouteKey()])
            ->fillForm(['username' => 'taken.name'])
            ->call('save')
            ->assertHasFormErrors(['username']);

        // … and a race at the provider (taken after the check) changes nothing locally.
        $this->idp->failUpdates = true;
        Livewire::test(EditUser::class, ['record' => $person->getRouteKey()])
            ->fillForm(['username' => 'free.name'])
            ->call('save')
            ->assertNotified('The username was not changed');

        $this->assertSame('test.person', $person->fresh()?->username);
        $this->assertSame('test.person', $this->idp->users['idp-1']->username);
        $this->assertSame(0, AuditLog::query()->where('action', AuditAction::UsernameChanged)->where('context->to', 'free.name')->count());
    }

    public function test_admins_may_clear_a_username_locally(): void
    {
        $person = $this->person([], 'test.person');
        $this->actingAs($this->admin);

        Livewire::test(EditUser::class, ['record' => $person->getRouteKey()])
            ->fillForm(['username' => ''])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($person->fresh()?->username);
    }

    public function test_existing_persons_keep_their_name_without_first_and_last_name(): void
    {
        $person = $this->person(['name' => 'Legacy Three Names']);
        $this->actingAs($this->admin);

        Livewire::test(EditUser::class, ['record' => $person->getRouteKey()])
            ->assertSee('Name incomplete')
            ->fillForm(['name' => 'Legacy Renamed Person'])
            ->call('save')
            ->assertHasNoFormErrors();

        $person->refresh();
        $this->assertSame('Legacy Renamed Person', $person->name);
        $this->assertNull($person->username);
        $this->assertNull($person->first_name);
    }

    public function test_the_list_shows_the_username_and_filters_incomplete_names(): void
    {
        $complete = $this->person(['name' => 'Anna Muster', 'first_name' => 'Anna', 'last_name' => 'Muster', 'email' => 'anna@example.test'], 'anna.muster');
        $legacy = $this->person(['name' => 'Legacy Person', 'email' => 'legacy@example.test']);
        $this->actingAs($this->admin);

        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$complete, $legacy])
            ->assertSee('anna.muster')
            ->assertSee('Name incomplete')
            ->searchTable('anna.muster')
            ->assertCanSeeTableRecords([$complete])
            ->assertCanNotSeeTableRecords([$legacy]);

        Livewire::test(ListUsers::class)
            ->filterTable('name_incomplete')
            ->assertCanSeeTableRecords([$legacy])
            ->assertCanNotSeeTableRecords([$complete]);

        Livewire::test(ListUsers::class)
            ->filterTable('without_username')
            ->assertCanSeeTableRecords([$legacy])
            ->assertCanNotSeeTableRecords([$complete]);
    }
}
