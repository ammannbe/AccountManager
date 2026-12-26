<?php

namespace Tests\Feature;

use App\Accounts\PersonRegister;
use App\Connectors\ConnectorException;
use App\Connectors\Emby\EmbyUserDeletion;
use App\Connectors\EmbyConnector;
use App\Enums\AccountStatus;
use App\Enums\AuditAction;
use App\Enums\ConnectorAction;
use App\Enums\ModeratorLevel;
use App\Filament\Resources\ServiceUsers\Pages\ListServiceUsers;
use App\Filament\Resources\ServiceUsers\ServiceUserActions;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\RelationManagers\EmbyAccountActions;
use App\Filament\Resources\Users\RelationManagers\ServiceAccountsRelationManager;
use App\Models\AuditLog;
use App\Models\ConnectorRun;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\ServiceUser;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\FakesEmby;
use Tests\TestCase;

/**
 * «Delete Emby user»: admins only, the Emby name typed in, also for linked users and listed Emby
 * users without a person, never the template user or an Emby administrator, the tick «Also remove
 * the access in the account» without a second call, idempotent on 404, audited.
 */
class EmbyUserDeletionTest extends TestCase
{
    use FakesEmby, RefreshDatabase;

    private User $admin;

    private User $anna;

    private Service $emby;

    /**
     * @var array<string, mixed>
     */
    private array $template;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->fakeEmby();
        $this->admin = User::factory()->admin()->create(['email' => 'admin@example.test']);
        $this->anna = User::factory()->create(['first_name' => 'Anna', 'last_name' => 'Muster', 'email' => 'anna.muster@example.test', 'oidc_sub' => 'sub-anna']);
        $this->anna->forceFill(['username' => 'anna.muster'])->save();
        $this->template = $this->addEmbyUser('0_VORLAGE', ['IsDisabled' => true]);
        $this->emby = Service::factory()->create([
            'key' => 'emby',
            'name' => 'Emby',
            'access_group' => null,
            'connector' => EmbyConnector::KEY,
            'connector_config' => ['base_url' => self::EMBY_URL, 'api_key' => 'emby-key', 'template_user' => '0_VORLAGE'],
        ]);
        $this->actingAs($this->admin);
        Filament::setCurrentPanel('admin');
    }

    private function created(): ServiceAccount
    {
        return ServiceAccount::factory()->for($this->anna)->for($this->emby)->create(['status' => AccountStatus::Active])->refresh();
    }

    /**
     * An Emby user that existed before, linked by hand (like the adopted Wizarr users).
     */
    private function linked(): ServiceAccount
    {
        $this->addEmbyUser('Anna M');
        $account = ServiceAccount::factory()->for($this->anna)->for($this->emby)->create(['status' => AccountStatus::Active, 'external_id' => 'Anna M'])->refresh();
        $this->assertSame(EmbyConnector::LINKED, $account->connector_data['origin'] ?? null);

        return $account;
    }

    /**
     * The Emby users as connectors:check lists them in «Users per service».
     */
    private function listUsers(): void
    {
        app(EmbyConnector::class)->check($this->emby);
    }

    private function row(string $embyId): ServiceUser
    {
        return ServiceUser::query()->withMatchedUser()->where('service_id', $this->emby->id)->where('external_id', $embyId)->firstOrFail();
    }

    /**
     * @return Testable<ServiceAccountsRelationManager>
     */
    private function manager(): Testable
    {
        return Livewire::test(ServiceAccountsRelationManager::class, ['ownerRecord' => $this->anna, 'pageClass' => EditUser::class]);
    }

    private function deleteCalls(): int
    {
        return count(array_filter($this->embyCalls(), fn (string $call): bool => str_starts_with($call, 'DELETE ')));
    }

    private function moderator(ModeratorLevel $level): User
    {
        $moderator = User::factory()->create(['email' => "mod{$level->value}@example.test", 'oidc_sub' => "sub-mod-{$level->value}"]);
        $moderator->moderator_level = $level;
        $moderator->save();

        return $moderator;
    }

    public function test_the_dialog_names_the_user_and_the_person_and_needs_the_typed_name(): void
    {
        $account = $this->created();
        $id = (string) $account->external_id;
        $action = TestAction::make('embyDeleteUser')->table($account);

        $this->manager()
            ->assertActionVisible($action)
            ->mountAction($action)
            ->assertMountedActionModalSee('Delete Emby user anna.muster?')
            ->assertMountedActionModalSee('«anna.muster» (ID '.$id.') of Anna Muster')
            ->assertMountedActionModalSee('irrevocably, with its watch history, favourites and settings')
            ->assertMountedActionModalSee('Also remove the access in the account')
            ->assertMountedActionModalDontSee('did not create this Emby user')
            ->assertSchemaStateSet(['remove_access' => true], 'mountedActionSchema0')
            ->setActionData(['confirm_name' => ''])
            ->callMountedAction()
            ->assertHasFormErrors(['confirm_name' => 'required']);

        $this->manager()
            ->callAction($action, ['confirm_name' => 'someone.else'])
            ->assertHasFormErrors(['confirm_name']);

        $this->assertArrayHasKey($id, $this->embyUsers);
        $this->assertSame(0, $this->deleteCalls());
    }

    public function test_a_created_user_is_deleted_and_the_access_removed_with_one_call(): void
    {
        $account = $this->created();
        $id = (string) $account->external_id;
        $this->listUsers();
        $this->assertSame($this->anna->id, $this->row($id)->matched_user_id);

        $this->manager()
            ->callAction(TestAction::make('embyDeleteUser')->table($account), ['confirm_name' => ' Anna.Muster '])
            ->assertHasNoFormErrors()
            ->assertNotified('The Emby user was deleted.');

        $this->assertArrayNotHasKey($id, $this->embyUsers);
        $this->assertSame(1, $this->deleteCalls());
        $this->assertModelMissing($account);
        $this->assertFalse(ServiceUser::query()->where('external_id', $id)->exists());

        // The deprovision run of the removed access found no Emby user (no second call).
        $run = ConnectorRun::query()->latest('id')->firstOrFail();
        $this->assertSame(ConnectorAction::Deprovision, $run->action);
        $this->assertSame('skipped', $run->status->value);

        $entry = AuditLog::query()->where('action', AuditAction::ConnectorUserDeleted)->sole();
        $this->assertSame($this->admin->id, $entry->actor_id);
        $this->assertSame([
            'service' => 'emby',
            'external_id' => $id,
            'person_id' => $this->anna->id,
            'origin' => 'created',
            'deleted' => true,
            'access_removed' => true,
        ], $entry->context);
        $this->assertStringNotContainsString('emby-key', (string) json_encode($entry->context));

        // The next sync does not bring the row back.
        $this->listUsers();
        $this->assertFalse(ServiceUser::query()->where('external_id', $id)->exists());
    }

    public function test_a_linked_user_is_deleted_and_the_access_can_stay(): void
    {
        $account = $this->linked();
        $id = (string) $account->external_id;
        $action = TestAction::make('embyDeleteUser')->table($account);

        $this->manager()
            ->mountAction($action)
            ->assertMountedActionModalSee('The AccountManager did not create this Emby user (linked or adopted).');

        $this->manager()
            ->callAction($action, ['confirm_name' => 'anna m', 'remove_access' => false])
            ->assertHasNoFormErrors()
            ->assertNotified('The Emby user was deleted.');

        $this->assertArrayNotHasKey($id, $this->embyUsers);
        $account->refresh();
        $this->assertNull($account->external_id);
        $this->assertSame(EmbyConnector::REMOVED, $account->connector_data['state'] ?? null);
        $this->assertSame(AccountStatus::Active, $account->status);
        $this->assertSame('Account deleted in the service', app(EmbyConnector::class)->status($account)?->label);
        $this->assertSame(['origin' => 'linked', 'access_removed' => false], array_intersect_key(
            (array) AuditLog::query()->where('action', AuditAction::ConnectorUserDeleted)->sole()->context,
            ['origin' => true, 'access_removed' => true],
        ));
        $this->assertStringContainsString('the access stays', (string) ConnectorRun::query()->latest('id')->firstOrFail()->message);
    }

    public function test_a_linked_user_with_the_tick_is_deleted_once_and_the_access_goes(): void
    {
        $account = $this->linked();
        $id = (string) $account->external_id;

        $this->manager()
            ->callAction(TestAction::make('embyDeleteUser')->table($account), ['confirm_name' => 'Anna M'])
            ->assertHasNoFormErrors()
            ->assertNotified('The Emby user was deleted.');

        $this->assertArrayNotHasKey($id, $this->embyUsers);
        $this->assertSame(['DELETE /Users/'.$id], array_values(array_filter($this->embyCalls(), fn (string $call): bool => str_starts_with($call, 'DELETE '))));
        $this->assertModelMissing($account);
    }

    public function test_a_user_already_gone_in_emby_is_cleaned_up_without_a_delete_call(): void
    {
        $account = $this->created();
        $id = (string) $account->external_id;
        $this->listUsers();
        unset($this->embyUsers[$id]);

        $this->manager()
            ->callAction(TestAction::make('embyDeleteUser')->table($account), ['confirm_name' => 'anna.muster'])
            ->assertHasNoFormErrors()
            ->assertNotified('The Emby user was already gone in Emby.');

        $this->assertSame(0, $this->deleteCalls());
        $this->assertModelMissing($account);
        $this->assertFalse(ServiceUser::query()->where('external_id', $id)->exists());
        $this->assertFalse(AuditLog::query()->where('action', AuditAction::ConnectorUserDeleted)->sole()->context['deleted'] ?? true);
    }

    public function test_an_emby_failure_keeps_everything(): void
    {
        $account = $this->created();
        $id = (string) $account->external_id;
        $this->listUsers();
        $this->embyFailures['DELETE /Users/{id}'] = 500;

        $this->manager()
            ->callAction(TestAction::make('embyDeleteUser')->table($account), ['confirm_name' => 'anna.muster'])
            ->assertNotified('The Emby user was not deleted');

        $this->assertArrayHasKey($id, $this->embyUsers);
        $this->assertSame($id, $account->refresh()->external_id);
        $this->assertTrue(ServiceUser::query()->where('external_id', $id)->exists());
        $this->assertFalse(AuditLog::query()->where('action', AuditAction::ConnectorUserDeleted)->exists());
    }

    public function test_the_template_user_and_emby_administrators_are_never_deleted(): void
    {
        $boss = $this->addEmbyUser('Test Boss', ['IsAdministrator' => true]);
        $this->listUsers();
        $this->assertFalse(ServiceUser::query()->where('external_id', $this->template['Id'])->exists());

        // The template is refused even by the core when someone points an access at it.
        $this->expectExceptionThrown(fn () => app(EmbyUserDeletion::class)->delete($this->emby, $this->template['Id'], '0_VORLAGE'));
        $this->assertArrayHasKey($this->template['Id'], $this->embyUsers);

        // An administrator: the dialog refuses when it opens, the core when called directly.
        $row = $this->row($boss['Id']);
        Livewire::test(ListServiceUsers::class)
            ->assertActionVisible(TestAction::make('deleteInEmby')->table($row))
            ->mountAction(TestAction::make('deleteInEmby')->table($row))
            ->assertNotified('The Emby user was not deleted')
            ->assertActionNotMounted(TestAction::make('deleteInEmby')->table($row));
        $this->expectExceptionThrown(fn () => app(EmbyUserDeletion::class)->delete($this->emby, $boss['Id'], 'Test Boss'));

        $this->assertArrayHasKey($boss['Id'], $this->embyUsers);
        $this->assertSame(0, $this->deleteCalls());
        $this->assertTrue(ServiceUser::query()->where('external_id', $boss['Id'])->exists());
    }

    public function test_the_template_user_gets_no_action_on_an_access(): void
    {
        $account = ServiceAccount::factory()->for($this->anna)->for($this->emby)->create(['status' => AccountStatus::Active, 'external_id' => '0_VORLAGE'])->refresh();
        $this->assertSame($this->template['Id'], $account->external_id);

        $this->manager()->assertActionHidden(TestAction::make('embyDeleteUser')->table($account));
    }

    public function test_listed_emby_users_without_a_person_are_deleted_from_the_list(): void
    {
        $orphan = $this->addEmbyUser('Test Orphan');
        $account = $this->created();
        $this->listUsers();
        $owned = $this->row((string) $account->external_id);
        $row = $this->row($orphan['Id']);
        $action = TestAction::make('deleteInEmby')->table($row);

        Livewire::test(ListServiceUsers::class)
            ->assertActionHidden(TestAction::make('deleteInEmby')->table($owned))
            ->assertActionHidden(TestAction::make('deleteInApp')->table($row))
            ->assertActionVisible($action)
            ->mountAction($action)
            ->assertMountedActionModalSee('Delete Emby user Test Orphan?')
            ->assertMountedActionModalSee('It belongs to no person in the AccountManager.')
            ->assertMountedActionModalDontSee('Also remove the access in the account');

        Livewire::test(ListServiceUsers::class)
            ->callAction($action, ['confirm_name' => 'Test Orphan'])
            ->assertHasNoFormErrors()
            ->assertNotified('The Emby user was deleted.');

        $this->assertArrayNotHasKey($orphan['Id'], $this->embyUsers);
        $this->assertModelMissing($row);
        $this->assertSame(1, $this->deleteCalls());

        $entry = AuditLog::query()->where('action', AuditAction::ConnectorUserDeleted)->sole();
        $this->assertSame($this->admin->id, $entry->actor_id);
        $this->assertSame($this->emby->getMorphClass(), $entry->subject_type);
        $this->assertNull($entry->context['person_id'] ?? null);
        $this->assertSame($orphan['Id'], $entry->context['external_id'] ?? null);
    }

    public function test_rows_assigned_to_a_person_get_no_list_action(): void
    {
        $orphan = $this->addEmbyUser('Test Orphan');
        $this->listUsers();
        $row = ServiceUser::query()->where('external_id', $orphan['Id'])->firstOrFail();
        app(PersonRegister::class)->assign($row, $this->anna);
        $row = $this->row($orphan['Id']);

        Livewire::test(ListServiceUsers::class)->assertActionHidden(TestAction::make('deleteInEmby')->table($row));

        $this->expectException(AuthorizationException::class);
        ServiceUserActions::deleteInEmby()->call(['record' => $row, 'data' => ['confirm_name' => 'Test Orphan']]);
    }

    public function test_moderators_of_every_level_get_no_action(): void
    {
        $account = $this->created();
        $orphan = $this->addEmbyUser('Test Orphan');
        $this->listUsers();
        $row = $this->row($orphan['Id']);

        $moderators = array_map(fn (ModeratorLevel $level): array => [$level, $this->moderator($level)], [ModeratorLevel::Invite, ModeratorLevel::Manage, ModeratorLevel::Delete]);

        foreach ($moderators as [$level, $moderator]) {
            $this->actingAs($moderator);

            if ($level === ModeratorLevel::Invite) {
                $this->get(EditUser::getUrl(['record' => $this->anna]))->assertForbidden();

                continue;
            }

            $this->manager()->assertActionHidden(TestAction::make('embyDeleteUser')->table($account));
            Livewire::test(ListServiceUsers::class)->assertActionHidden(TestAction::make('deleteInEmby')->table($row));
        }

        $this->assertSame(0, $this->deleteCalls());
    }

    public function test_crafted_calls_by_moderators_are_refused_on_the_server(): void
    {
        $account = $this->created();
        $orphan = $this->addEmbyUser('Test Orphan');
        $this->listUsers();
        $row = $this->row($orphan['Id']);

        $moderators = array_map(fn (ModeratorLevel $level): array => [$level, $this->moderator($level)], [ModeratorLevel::Invite, ModeratorLevel::Manage, ModeratorLevel::Delete]);

        foreach ($moderators as [$level, $moderator]) {
            $this->actingAs($moderator);

            foreach ([
                fn () => EmbyAccountActions::deleteUser()->call(['record' => $account, 'data' => ['confirm_name' => 'anna.muster', 'remove_access' => true]]),
                fn () => ServiceUserActions::deleteInEmby()->call(['record' => $row, 'data' => ['confirm_name' => 'Test Orphan']]),
            ] as $call) {
                try {
                    $call();
                    $this->fail("Level {$level->value} must not delete Emby users.");
                } catch (AuthorizationException $exception) {
                    $this->assertSame(403, $this->app->make(ExceptionHandler::class)->render(request(), $exception)->getStatusCode());
                }
            }
        }

        $this->assertSame(0, $this->deleteCalls());
        $this->assertArrayHasKey($orphan['Id'], $this->embyUsers);
        $this->assertModelExists($account);
        $this->assertFalse(AuditLog::query()->where('action', AuditAction::ConnectorUserDeleted)->exists());
    }

    public function test_deprovisioning_still_never_deletes_linked_users(): void
    {
        $account = $this->linked();
        $id = (string) $account->external_id;

        $account->delete();

        $this->assertArrayHasKey($id, $this->embyUsers);
        $this->assertSame(0, $this->deleteCalls());
    }

    private function expectExceptionThrown(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected a refusal.');
        } catch (ConnectorException $exception) {
            $this->assertTrue($exception->permanent);
        }
    }
}
