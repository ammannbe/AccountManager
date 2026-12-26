<?php

namespace Tests\Feature;

use App\Accounts\Invitations;
use App\Auth\Permissions;
use App\Entitlements\Entitlements;
use App\Enums\AccountStatus;
use App\Enums\ModeratorLevel;
use App\Filament\Resources\AccountInvitations\AccountInvitationResource;
use App\Filament\Resources\AccountInvitations\Pages\ListAccountInvitations;
use App\Filament\Resources\Services\Pages\EditService;
use App\Filament\Resources\Services\ServiceResource;
use App\Filament\Resources\ServiceUsers\Pages\ListServiceUsers;
use App\Filament\Resources\ServiceUsers\ServiceUserActions;
use App\Filament\Resources\ServiceUsers\ServiceUserResource;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\RelationManagers\ServiceAccountsRelationManager;
use App\Filament\Resources\Users\RelationManagers\SubscriptionsRelationManager;
use App\Filament\Resources\Users\UserResource;
use App\Models\AccountInvitation;
use App\Models\Registration;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\ServiceUser;
use App\Models\User;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Moderator levels (App\Auth\Permissions): what admins, the three levels, plain users and guests
 * may do in the panel, also with crafted requests.
 */
class ModeratorPermissionsTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, User|null> */
    private array $as = [];

    private User $person;

    private Service $released;

    private Service $locked;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Mail::fake();
        Notification::fake();
        Filament::setCurrentPanel('admin');

        // Fixtures first: once a moderator is logged in, role changes are refused.
        $this->as = [
            'admin' => User::factory()->admin()->create(['name' => 'Test Admin', 'oidc_sub' => 'sub-admin']),
            'level1' => $this->moderator(ModeratorLevel::Invite, 'Test Inviter'),
            'level2' => $this->moderator(ModeratorLevel::Manage, 'Test Manager'),
            'level3' => $this->moderator(ModeratorLevel::Delete, 'Test Deleter'),
            'user' => User::factory()->create(['name' => 'Test Plain', 'oidc_sub' => 'sub-plain']),
            'guest' => null,
        ];
        $this->person = User::factory()->create(['name' => 'Test Person', 'email' => 'person@example.test']);
        $this->released = Service::factory()->create(['name' => 'Released', 'moderators_may_grant' => true, 'requires_email' => false]);
        $this->locked = Service::factory()->create(['name' => 'Locked', 'requires_email' => false]);
    }

    private function moderator(ModeratorLevel $level, string $name): User
    {
        $user = User::factory()->create(['name' => $name, 'oidc_sub' => 'sub-'.$level->value.'-'.str()->random(4)]);
        $user->moderator_level = $level;
        $user->save();

        return $user;
    }

    private function actAs(string $role): void
    {
        $user = $this->as[$role];
        $user === null ? auth()->logout() : $this->actingAs($user);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function roles(): array
    {
        return ['admin' => ['admin'], 'level 1' => ['level1'], 'level 2' => ['level2'], 'level 3' => ['level3'], 'plain user' => ['user'], 'guest' => ['guest']];
    }

    #[DataProvider('roles')]
    public function test_panel_access_per_role(string $role): void
    {
        $this->actAs($role);
        $response = $this->get(Filament::getPanel('admin')->getUrl());

        match ($role) {
            'guest' => $response->assertRedirect(Filament::getPanel('admin')->getLoginUrl()),
            'user' => $response->assertForbidden(),
            default => $response->assertOk(),
        };
    }

    #[DataProvider('roles')]
    public function test_every_resource_is_limited_to_the_abilities_of_the_role(string $role): void
    {
        $this->actAs($role);
        // Only the person area is open to moderators (from level 2) and the invitations to every level;
        // everything else stays with the admins.
        $personArea = [UserResource::class, ServiceUserResource::class];

        foreach (Filament::getPanel('admin')->getResources() as $resource) {
            $expected = match ($role) {
                'admin' => $resource::canAccess(),
                'level1' => $resource === AccountInvitationResource::class,
                'level2', 'level3' => in_array($resource, [...$personArea, AccountInvitationResource::class], true),
                default => false,
            };

            $this->assertSame($expected, $resource::canAccess(), "{$resource} for {$role}");

            if ($role === 'level3' && ! $expected) {
                $this->get($resource::getUrl())->assertForbidden();
            }
        }

        if ($role === 'admin') {
            $this->assertTrue(ServiceResource::canAccess());
            $this->get(ServiceResource::getUrl())->assertOk();
        }
    }

    public function test_level_1_gets_the_invitations_and_no_person_area(): void
    {
        $this->actAs('level1');

        $this->get(Filament::getPanel('admin')->getUrl())
            ->assertOk()
            ->assertSee('Create invitation')
            ->assertSee(AccountInvitationResource::getUrl())
            ->assertDontSee(UserResource::getUrl())
            ->assertDontSee(ServiceResource::getUrl());
        $this->get(AccountInvitationResource::getUrl())->assertOk();
        $this->get(UserResource::getUrl())->assertForbidden();
        $this->get(ServiceUserResource::getUrl())->assertForbidden();
    }

    /**
     * @return array<string, array{string, bool, bool, bool, bool}>
     */
    public static function invitationCases(): array
    {
        // role => [create, see others, act on others, offer a locked service]
        return [
            'admin' => ['admin', true, true, true, true],
            'level 1' => ['level1', true, false, false, false],
            'level 2' => ['level2', true, true, false, false],
            'level 3' => ['level3', true, true, false, false],
            'plain user' => ['user', false, false, false, false],
        ];
    }

    #[DataProvider('invitationCases')]
    public function test_invitation_abilities_per_role(string $role, bool $create, bool $seeOthers, bool $actOnOthers, bool $offerLocked): void
    {
        $this->fakeIdentityProvider();
        $actor = $this->as[$role];
        $this->assertNotNull($actor);
        $foreign = $this->invitationBy($this->as['level3']);
        $this->actAs($role);

        $this->assertSame($create, $actor->can(Permissions::INVITE), 'create');
        $this->assertSame($create, AccountInvitationResource::canAccess(), 'resource');
        $this->assertSame($seeOthers, AccountInvitationResource::getEloquentQuery()->whereKey($foreign->id)->exists(), 'see others');
        $this->assertSame($actOnOthers || $role === 'level3', Permissions::canManageInvitation($actor, $foreign), 'act on others');
        $this->assertSame($offerLocked, Permissions::canOfferService($actor, $this->locked), 'offer locked');
        $this->assertSame($create, Permissions::canOfferService($actor, $this->released), 'offer released');
        $this->assertSame($role === 'admin', $actor->can(Permissions::SET_USERNAME), 'username');
    }

    public function test_level_1_lists_and_changes_only_its_own_invitations(): void
    {
        $this->fakeIdentityProvider();
        $own = $this->invitationBy($this->as['level1']);
        $foreign = $this->invitationBy($this->as['level2']);
        $this->actAs('level1');

        Livewire::test(ListAccountInvitations::class)
            ->assertCanSeeTableRecords([$own])
            ->assertCanNotSeeTableRecords([$foreign])
            ->callAction(TestAction::make('revoke')->table($own));
        $this->assertNotNull($own->fresh()?->revoked_at);

        // A crafted call on somebody else's invitation finds nothing, and the service refuses it too.
        Livewire::test(ListAccountInvitations::class)
            ->call('mountAction', 'revoke', [], ['table' => true, 'recordKey' => (string) $foreign->id])
            ->call('callMountedAction');
        $this->assertNull($foreign->fresh()?->revoked_at);
        $this->assertThrows(fn () => app(Invitations::class)->revoke($foreign), AuthorizationException::class);
        $this->assertThrows(fn () => app(Invitations::class)->extend($foreign, 7), AuthorizationException::class);
        $this->assertThrows(fn () => app(Invitations::class)->renewLink($foreign), AuthorizationException::class);
        $this->assertNull($foreign->fresh()?->revoked_at);

        // Level 2 sees it, but acting stays with the creator and the admins.
        $this->actAs('level2');
        Livewire::test(ListAccountInvitations::class)
            ->assertCanSeeTableRecords([$own, $foreign])
            ->assertActionHidden(TestAction::make('revoke')->table($own))
            ->assertActionVisible(TestAction::make('revoke')->table($foreign));

        $this->actAs('user');
        $this->get(AccountInvitationResource::getUrl())->assertForbidden();
    }

    private function invitationBy(?User $creator): AccountInvitation
    {
        $invitation = new AccountInvitation;
        $invitation->token_hash = AccountInvitation::hash(AccountInvitation::newToken());
        $invitation->created_by = $creator?->id;
        $invitation->expires_at = now()->addDays(7);
        $invitation->save();

        return $invitation;
    }

    public function test_level_2_sees_only_the_person_area_in_the_navigation(): void
    {
        $this->actAs('level2');

        $this->get(Filament::getPanel('admin')->getUrl())
            ->assertOk()
            ->assertDontSee('Invitations follow')
            ->assertSee(UserResource::getUrl())
            ->assertSee(ServiceUserResource::getUrl())
            ->assertDontSee(ServiceResource::getUrl());
        $this->get(UserResource::getUrl())->assertOk()->assertSee('Test Person');
        $this->get(ServiceUserResource::getUrl())->assertOk();
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function editCases(): array
    {
        return [
            'admin edits a person' => ['admin', 'person', true],
            'admin edits a moderator' => ['admin', 'level3', true],
            'level 1 edits a person' => ['level1', 'person', false],
            'level 2 edits a person' => ['level2', 'person', true],
            'level 2 edits a lower level' => ['level2', 'level1', true],
            'level 2 edits itself' => ['level2', 'level2', false],
            'level 2 edits a higher level' => ['level2', 'level3', false],
            'level 3 edits an admin' => ['level3', 'admin', false],
            'plain user edits a person' => ['user', 'person', false],
        ];
    }

    #[DataProvider('editCases')]
    public function test_who_may_open_a_person(string $role, string $target, bool $allowed): void
    {
        $record = $target === 'person' ? $this->person : $this->as[$target];
        $this->actAs($role);

        $this->get(UserResource::getUrl('edit', ['record' => $record]))->assertStatus($allowed ? 200 : 403);
    }

    public function test_moderators_cannot_change_roles_through_the_form(): void
    {
        $this->actAs('level3');

        Livewire::test(EditUser::class, ['record' => $this->person->getRouteKey()])
            ->assertFormFieldHidden('is_admin')
            ->assertFormFieldHidden('moderator_level')
            ->assertFormFieldHidden('oidc_sub')
            ->assertFormFieldDisabled('email')
            // Crafted state for the hidden fields is not saved.
            ->set('data.is_admin', true)
            ->set('data.moderator_level', 3)
            ->set('data.oidc_sub', 'sub-crafted')
            ->set('data.email', 'crafted@example.test')
            ->fillForm(['name' => 'Test Person Renamed'])
            ->call('save')
            ->assertHasNoFormErrors();

        $person = $this->person->fresh();
        $this->assertSame('Test Person Renamed', $person?->name);
        $this->assertFalse($person->is_admin);
        $this->assertNull($person->moderator_level);
        $this->assertNull($person->oidc_sub);
        $this->assertSame('person@example.test', $person->email);

        Livewire::test(CreateUser::class)
            ->set('data.is_admin', true)
            ->set('data.moderator_level', 2)
            ->fillForm(['first_name' => 'Test', 'last_name' => 'New', 'email' => 'new@example.test'])
            ->call('create')
            ->assertHasNoFormErrors();

        $created = User::query()->where('email', 'new@example.test')->firstOrFail();
        $this->assertFalse($created->is_admin);
        $this->assertNull($created->moderator_level);
    }

    public function test_moderators_cannot_change_roles_in_code_either(): void
    {
        $this->actAs('level3');

        $this->assertThrows(fn () => $this->person->forceFill(['is_admin' => true])->save(), AuthorizationException::class);
        $this->assertThrows(fn () => $this->as['level3']?->forceFill(['moderator_level' => null])->save(), AuthorizationException::class);
        $this->assertThrows(fn () => $this->as['level1']?->forceFill(['moderator_level' => ModeratorLevel::Delete])->save(), AuthorizationException::class);
        $this->assertNull($this->person->fresh()?->moderator_level);
        $this->assertFalse((bool) $this->person->fresh()?->is_admin);
        $this->assertSame(ModeratorLevel::Invite, $this->as['level1']?->fresh()?->moderator_level);
    }

    public function test_admins_set_the_moderator_level(): void
    {
        $this->actAs('admin');
        $verified = User::factory()->create(['name' => 'Test Verified']);
        $unverified = User::factory()->unverified()->create(['name' => 'Test Unverified']);

        Livewire::test(EditUser::class, ['record' => $verified->getRouteKey()])
            ->assertFormFieldVisible('moderator_level')
            ->fillForm(['moderator_level' => ModeratorLevel::Manage->value])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(ModeratorLevel::Manage, $verified->fresh()?->moderator_level);

        // Moderators need a confirmed address or a login.
        Livewire::test(EditUser::class, ['record' => $unverified->getRouteKey()])
            ->fillForm(['moderator_level' => ModeratorLevel::Invite->value])
            ->call('save')
            ->assertHasFormErrors(['moderator_level']);
        $this->assertNull($unverified->fresh()?->moderator_level);

        // Admin wins: making a moderator an admin removes the level (the toggle works again, too).
        Livewire::test(EditUser::class, ['record' => $verified->getRouteKey()])
            ->fillForm(['is_admin' => true])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertTrue($this->reload($verified)->is_admin);
        $this->assertNull($this->reload($verified)->moderator_level);

        Livewire::test(ListUsers::class)
            ->filterTable('moderator_level', ModeratorLevel::Delete->value)
            ->assertCanSeeTableRecords([$this->as['level3']])
            ->assertCanNotSeeTableRecords([$this->as['level2'], $this->person]);
    }

    public function test_a_user_is_never_admin_and_moderator(): void
    {
        $moderator = $this->as['level2'];
        $this->assertNotNull($moderator);

        $this->assertThrows(fn () => $moderator->forceFill(['is_admin' => true])->save(), \DomainException::class);
        $this->assertThrows(fn () => User::factory()->unverified()->create()->forceFill(['moderator_level' => ModeratorLevel::Invite])->save(), \DomainException::class);
        $this->assertTrue($this->reload($moderator)->canAccessPanel(Filament::getPanel('admin')));
        $this->assertSame(ModeratorLevel::Manage, Permissions::level($this->reload($moderator)));
        $this->assertNull(Permissions::level($this->as['admin']));

        $this->assertSame(0, Artisan::call('accounts:make-admin', ['email' => (string) $moderator->email]));
        $this->assertTrue($this->reload($moderator)->is_admin);
        $this->assertNull($this->reload($moderator)->moderator_level);
    }

    private function reload(User $user): User
    {
        return User::query()->findOrFail($user->id);
    }

    private function linkOf(ServiceUser $serviceUser): ?int
    {
        return ServiceUser::query()->findOrFail($serviceUser->id)->user_id;
    }

    public function test_the_last_admin_stays(): void
    {
        $admin = $this->as['admin'];
        $this->assertNotNull($admin);
        $this->actAs('admin');

        Livewire::test(EditUser::class, ['record' => $admin->getRouteKey()])
            ->assertActionHidden(DeleteAction::class)
            ->fillForm(['is_admin' => false])
            ->call('save')
            ->assertHasFormErrors(['is_admin']);
        $this->assertTrue($admin->fresh()?->is_admin);
        $this->assertThrows(fn () => $admin->delete(), \DomainException::class);

        User::factory()->admin()->create();
        Livewire::test(EditUser::class, ['record' => $admin->getRouteKey()])->assertActionVisible(DeleteAction::class);
    }

    public function test_only_level_3_deletes_and_never_admins_itself_or_equal_levels(): void
    {
        $other = $this->moderator(ModeratorLevel::Delete, 'Test Deleter Two');
        $this->actAs('level2');
        Livewire::test(EditUser::class, ['record' => $this->person->getRouteKey()])->assertActionHidden(DeleteAction::class);

        $this->actAs('level3');
        Livewire::test(EditUser::class, ['record' => $this->person->getRouteKey()])
            ->assertActionVisible(DeleteAction::class)
            ->mountAction(DeleteAction::class)
            ->assertMountedActionModalSee('Delete Test Person?')
            ->callMountedAction();
        $this->assertNull($this->person->fresh());

        $this->assertFalse(Permissions::canDelete($this->as['level3'], $other));
        $this->assertFalse(Permissions::canDelete($this->as['level3'], $this->as['level3']));
        $this->assertFalse(Permissions::canDelete($this->as['level3'], $this->as['admin']));
        $this->assertTrue(Permissions::canDelete($this->as['level3'], $this->as['level2']));
        $this->get(UserResource::getUrl('edit', ['record' => $other]))->assertForbidden();
    }

    #[DataProvider('roles')]
    public function test_only_level_3_and_admins_delete_local_app_users(string $role): void
    {
        $shopping = Service::factory()->create(['key' => 'shoppinglist']);
        $local = ServiceUser::query()->create(['service_id' => $shopping->id, 'external_id' => '1', 'email' => 'local@example.test', 'name' => 'Test Local', 'synced_at' => now()]);
        $this->actAs($role);

        $this->assertSame(in_array($role, ['admin', 'level3'], true), ServiceUserActions::mayDeleteInApp($local), $role);
    }

    public function test_moderators_see_only_the_person_parts_of_the_person_page(): void
    {
        $this->actAs('level2');

        Livewire::test(EditUser::class, ['record' => $this->person->getRouteKey()])
            ->assertOk()
            ->assertDontSee('Billing address')
            ->assertDontSee('Effective entitlements')
            ->assertActionHidden('quittoLink');
        $this->assertFalse(SubscriptionsRelationManager::canViewForRecord($this->person, EditUser::class));
        $this->assertTrue(ServiceAccountsRelationManager::canViewForRecord($this->person, EditUser::class));
    }

    public function test_level_2_grants_only_released_services(): void
    {
        $this->actAs('level2');
        $manager = fn () => Livewire::test(ServiceAccountsRelationManager::class, ['ownerRecord' => $this->person, 'pageClass' => EditUser::class]);

        $manager()
            ->callAction(TestAction::make(CreateAction::class)->table(), ['service_id' => $this->locked->id])
            ->assertHasFormErrors(['service_id']);
        $manager()
            ->callAction(TestAction::make(CreateAction::class)->table(), ['service_id' => $this->released->id, 'is_admin' => true, 'external_id' => 'crafted'])
            ->assertHasNoFormErrors();

        $account = $this->person->serviceAccounts()->sole();
        $this->assertSame($this->released->id, $account->service_id);
        $this->assertSame(AccountStatus::Active, $account->status);
        $this->assertFalse($account->is_admin);
        $this->assertNull($account->external_id);

        $manager()
            ->assertActionHidden(TestAction::make('suspend')->table($account))
            ->assertActionHidden(TestAction::make('edit')->table($account))
            ->assertActionHidden(TestAction::make('delete')->table($account));
    }

    public function test_level_2_approves_requests_only_for_released_services(): void
    {
        $released = ServiceAccount::factory()->for($this->person)->for($this->released)->create(['status' => AccountStatus::Requested]);
        $locked = ServiceAccount::factory()->for($this->person)->for($this->locked)->create(['status' => AccountStatus::Requested]);
        $this->actAs('level2');
        $manager = fn () => Livewire::test(ServiceAccountsRelationManager::class, ['ownerRecord' => $this->person, 'pageClass' => EditUser::class]);

        $manager()->assertActionHidden(TestAction::make('approve')->table($locked));
        // A crafted call of the hidden action does nothing.
        $manager()
            ->call('mountAction', 'approve', [], ['table' => true, 'recordKey' => (string) $locked->id])
            ->call('callMountedAction');
        $this->assertSame(AccountStatus::Requested, $locked->fresh()?->status);

        $manager()->callAction(TestAction::make('approve')->table($released));
        $this->assertSame(AccountStatus::Active, $released->fresh()?->status);

        // Level 1 cannot open the person at all.
        $this->actAs('level1');
        $this->assertFalse(ServiceAccountsRelationManager::canViewForRecord($this->person, EditUser::class));
    }

    public function test_level_2_works_with_the_person_register_but_never_with_admins(): void
    {
        $shopping = Service::factory()->create(['key' => 'shoppinglist']);
        $local = ServiceUser::query()->create(['service_id' => $shopping->id, 'external_id' => '1', 'email' => 'local@example.test', 'name' => 'Test Local', 'synced_at' => now()]);
        $admins = ServiceUser::query()->create(['service_id' => $shopping->id, 'external_id' => '2', 'email' => $this->as['admin']?->email, 'name' => 'Test Admin', 'synced_at' => now()]);
        $this->actAs('level2');

        Livewire::test(ListServiceUsers::class)
            ->callAction(TestAction::make('assignPerson')->table($local), ['user_id' => $this->person->id])
            ->assertHasNoFormErrors();
        $this->assertSame($this->person->id, $this->linkOf($local));

        // An app account of an admin is not theirs to move, also not by a crafted call.
        Livewire::test(ListServiceUsers::class)
            ->assertActionHidden(TestAction::make('unlinkPerson')->table($admins))
            ->call('mountAction', 'unlinkPerson', [], ['table' => true, 'recordKey' => (string) $admins->id])
            ->call('callMountedAction');
        $this->assertNull(ServiceUser::query()->findOrFail($admins->id)->link_source);

        Livewire::test(ListServiceUsers::class)
            ->callAction(TestAction::make('assignPerson')->table($local), ['user_id' => $this->as['admin']?->id])
            ->assertForbidden();
        $this->assertDatabaseHas('service_users', ['id' => $local->id, 'user_id' => $this->person->id]);

        $csv = "service;external_id;app_email;app_name;person_email;person_name\nshoppinglist;1;local@example.test;Test Local;".$this->as['admin']?->email.";\n";
        Livewire::test(ListServiceUsers::class)
            ->callAction('importCsv', ['file' => UploadedFile::fake()->createWithContent('review.csv', $csv), 'dry_run' => false])
            ->assertNotified('1 errors, nothing was changed.');
        $this->assertDatabaseHas('service_users', ['id' => $local->id, 'user_id' => $this->person->id]);

        $this->actAs('level1');
        $this->get(ServiceUserResource::getUrl())->assertForbidden();
    }

    public function test_level_2_adds_an_email_address_to_a_listed_person(): void
    {
        $listed = User::factory()->create(['name' => 'Test Listed', 'email' => null, 'email_verified_at' => null, 'password' => null]);
        $this->actAs('level2');

        Livewire::test(EditUser::class, ['record' => $listed->getRouteKey()])
            ->callAction('addEmail', ['email' => 'listed@example.test'])
            ->assertHasNoActionErrors();

        $this->assertSame('listed@example.test', Registration::query()->where('user_id', $listed->id)->sole()->email);
    }

    public function test_admins_release_services_for_moderators(): void
    {
        $this->actAs('admin');

        $this->assertFalse(Service::factory()->create()->moderators_may_grant);
        Livewire::test(EditService::class, ['record' => $this->locked->getRouteKey()])
            ->assertFormFieldVisible('moderators_may_grant')
            ->fillForm(['moderators_may_grant' => true])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertTrue($this->locked->fresh()?->moderators_may_grant);
    }

    public function test_moderators_log_in_through_the_provider_and_land_in_the_panel(): void
    {
        config(['login.oidc.enabled' => true]);
        $moderator = $this->as['level2'];
        $this->assertNotNull($moderator);

        $identity = (new SocialiteUser)->setRaw(['sub' => $moderator->oidc_sub, 'email' => $moderator->email, 'email_verified' => true])
            ->map(['id' => $moderator->oidc_sub, 'email' => $moderator->email, 'name' => $moderator->name]);
        $provider = Mockery::mock(AbstractProvider::class);
        $provider->shouldReceive('redirectUrl')->andReturnSelf();
        $provider->shouldReceive('redirect')->andReturn(redirect()->away('https://login.example.test/authorize'));
        $provider->shouldReceive('user')->andReturn($identity);
        Socialite::shouldReceive('driver')->with('oidc')->andReturn($provider);

        $this->get(route('oidc.redirect', ['panel' => 'admin']))->assertRedirect('https://login.example.test/authorize');
        $this->get(route('oidc.callback'))->assertRedirect(Filament::getPanel('admin')->getUrl());
        $this->assertAuthenticatedAs($moderator);
    }

    public function test_the_entitlements_carry_no_moderator_information(): void
    {
        $moderator = $this->as['level3'];
        $this->assertNotNull($moderator);
        $account = ServiceAccount::factory()->for($moderator)->for($this->released)->create(['status' => AccountStatus::Active]);

        $snapshot = app(Entitlements::class)->compute($moderator, $this->released, $account);

        $this->assertSame(['sub', 'service', 'status', 'admin', 'features'], array_keys($snapshot));
        $this->assertFalse($snapshot['admin']);
        $this->assertStringNotContainsString('moderator', (string) json_encode($snapshot));
        $this->assertStringNotContainsString('moderator', (string) json_encode(app(Entitlements::class)->snapshot($moderator, $this->released)));
    }
}
