<?php

namespace Tests\Feature;

use App\Accounts\PersonRegister;
use App\Enums\LinkSource;
use App\Filament\Resources\ServiceUsers\Pages\ListServiceUsers;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\RelationManagers\ServiceUsersRelationManager;
use App\Filament\Resources\Users\UserResource;
use App\Models\Service;
use App\Models\ServiceUser;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class PersonRegisterAdminTest extends TestCase
{
    use RefreshDatabase;

    private Service $shopping;

    private User $anna;

    private ServiceUser $matched;

    private ServiceUser $local;

    private ServiceUser $namesake;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Mail::fake();
        Notification::fake();
        $this->travelTo(Carbon::parse('2026-12-26 10:00'));
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->admin()->create(['name' => 'Test Admin']));

        $this->shopping = Service::factory()->create(['key' => 'shoppinglist', 'name' => 'Shoppinglist']);
        $this->anna = User::factory()->create(['name' => 'Test Anna', 'email' => 'anna@example.test', 'oidc_sub' => 'sub-anna']);
        $this->matched = $this->report('1', 'anna@example.test', 'Anna', 'sub-anna');
        $this->local = $this->report('2', 'local@example.test', 'Test Local', null);
        $this->namesake = $this->report('3', 'other-anna@example.test', 'test anna', null);
    }

    private function report(string $id, string $email, ?string $name, ?string $sub): ServiceUser
    {
        return ServiceUser::query()->create([
            'service_id' => $this->shopping->id,
            'external_id' => $id,
            'email' => $email,
            'name' => $name,
            'oidc_sub' => $sub,
            'synced_at' => now(),
        ]);
    }

    private function fresh(ServiceUser $serviceUser): ServiceUser
    {
        return ServiceUser::query()->findOrFail($serviceUser->id);
    }

    public function test_non_admins_cannot_open_the_person_register(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/admin/service-users')->assertForbidden();
        $this->actingAs($user)->get(UserResource::getUrl('edit', ['record' => $this->anna]))->assertForbidden();
    }

    public function test_the_list_shows_the_assignment_the_suggestion_and_filters_without_person(): void
    {
        app(PersonRegister::class)->assign($this->local, $this->anna);

        Livewire::test(ListServiceUsers::class)
            ->assertTableColumnStateSet('link', 'Automatic (computed)', $this->matched)
            ->assertTableColumnStateSet('link', 'Manual', $this->local)
            ->assertTableColumnStateSet('link', null, $this->namesake)
            ->assertTableColumnStateSet('suggestion', 'Test Anna (same name)', $this->namesake)
            ->assertTableColumnStateSet('suggestion', null, $this->matched)
            ->assertTableColumnStateSet('matchedUser.name', 'Test Anna', $this->local);

        Livewire::test(ListServiceUsers::class)
            ->filterTable('without_person')
            ->assertCanSeeTableRecords([$this->namesake])
            ->assertCanNotSeeTableRecords([$this->matched, $this->local]);
    }

    public function test_import_as_person_shows_the_dry_run_and_creates_the_person(): void
    {
        Livewire::test(ListServiceUsers::class)
            ->mountAction(TestAction::make('importPerson')->table($this->local))
            ->assertMountedActionModalSee(['1 new persons, 0 assigned to existing persons, 0 skipped.', 'Nothing is mailed']);
        $this->assertSame(2, User::query()->count());

        Livewire::test(ListServiceUsers::class)
            ->callAction(TestAction::make('importPerson')->table($this->local))
            ->assertNotified('1 persons created, 0 assigned to existing persons, 0 skipped.');

        $person = User::query()->where('email', 'local@example.test')->firstOrFail();
        $this->assertSame('Test Local', $person->name);
        $this->assertNull($person->email_verified_at);
        $this->assertSame(LinkSource::Auto, $this->fresh($this->local)->link_source);
        Mail::assertNothingSent();
        Notification::assertNothingSent();

        Livewire::test(ListServiceUsers::class)
            ->assertActionHidden(TestAction::make('importPerson')->table($this->fresh($this->local)));
    }

    public function test_bulk_import_merges_and_skips(): void
    {
        $second = ServiceUser::query()->create([
            'service_id' => Service::factory()->create()->id,
            'external_id' => '9',
            'email' => 'LOCAL@example.test',
            'name' => null,
            'synced_at' => now(),
        ]);

        Livewire::test(ListServiceUsers::class)
            ->selectTableRecords([$this->local, $second, $this->matched])
            ->callAction(TestAction::make('importPersons')->table()->bulk())
            ->assertNotified();

        $this->assertSame(3, User::query()->count());
        $this->assertSame($this->fresh($this->local)->user_id, $this->fresh($second)->user_id);
        $this->assertSame($this->anna->id, $this->fresh($this->matched)->user_id);
    }

    public function test_assign_person_warns_about_contradictions_and_needs_force(): void
    {
        $other = User::factory()->create(['name' => 'Test Other', 'email' => 'other@example.test', 'oidc_sub' => 'sub-other']);

        // Another identity: not assigned without force.
        Livewire::test(ListServiceUsers::class)
            ->callAction(TestAction::make('assignPerson')->table($this->matched), ['user_id' => $other->id])
            ->assertNotified('Not assigned');
        $this->assertNull($this->fresh($this->matched)->link_source);

        Livewire::test(ListServiceUsers::class)
            ->callAction(TestAction::make('assignPerson')->table($this->matched), ['user_id' => $other->id, 'force' => true])
            ->assertHasNoFormErrors();
        $this->assertSame($other->id, $this->fresh($this->matched)->user_id);
        $this->assertSame(LinkSource::Manual, $this->fresh($this->matched)->link_source);

        Livewire::test(ListServiceUsers::class)
            ->callAction(TestAction::make('assignPerson')->table($this->local), ['user_id' => $this->anna->id])
            ->assertNotified('Assigned to Test Anna.');
        $this->assertSame($this->anna->id, $this->fresh($this->local)->user_id);
    }

    public function test_bulk_assign_skips_contradicting_users_without_force(): void
    {
        $other = User::factory()->create(['name' => 'Test Other', 'email' => 'other@example.test']);

        Livewire::test(ListServiceUsers::class)
            ->selectTableRecords([$this->matched, $this->local])
            ->callAction(TestAction::make('assignPersons')->table()->bulk(), ['user_id' => $other->id])
            ->assertNotified('1 assigned to Test Other, 1 skipped because they contradict the person.');

        $this->assertNull($this->fresh($this->matched)->user_id);
        $this->assertSame($other->id, $this->fresh($this->local)->user_id);
    }

    public function test_detach_person(): void
    {
        Livewire::test(ListServiceUsers::class)
            ->assertActionHidden(TestAction::make('unlinkPerson')->table($this->local))
            ->callAction(TestAction::make('unlinkPerson')->table($this->matched));

        $this->assertSame(LinkSource::Manual, $this->fresh($this->matched)->link_source);
        $this->assertNull(ServiceUser::query()->withMatchedUser()->findOrFail($this->matched->id)->matched_user_id);

        Livewire::test(ListServiceUsers::class)
            ->selectTableRecords([$this->local])
            ->callAction(TestAction::make('unlinkPersons')->table()->bulk());
        $this->assertSame(LinkSource::Manual, $this->fresh($this->local)->link_source);
    }

    public function test_the_person_page_lists_the_accounts_in_services(): void
    {
        app(PersonRegister::class)->assign($this->local, $this->anna);

        Livewire::test(ServiceUsersRelationManager::class, ['ownerRecord' => $this->anna, 'pageClass' => EditUser::class])
            ->assertSee('Accounts in services')
            ->assertCanSeeTableRecords([$this->matched, $this->local])
            ->assertCanNotSeeTableRecords([$this->namesake])
            ->callAction(TestAction::make('unlinkPerson')->table($this->local));

        $this->assertNull($this->fresh($this->local)->user_id);
    }

    public function test_csv_export_and_import_actions(): void
    {
        Livewire::test(ListServiceUsers::class)
            ->filterTable('without_person')
            ->callAction('exportCsv')
            ->assertFileDownloaded('service-users-2026-12-26.csv');

        $file = UploadedFile::fake()->createWithContent('review.csv', "service;external_id;app_email;app_name;person_email;person_name\nshoppinglist;3;;;anna@example.test;\n");

        Livewire::test(ListServiceUsers::class)
            ->callAction('importCsv', ['file' => $file, 'dry_run' => true])
            ->assertNotified('Check only: 0 new persons, 1 lines to assign, 0 unchanged.');
        $this->assertNull($this->fresh($this->namesake)->user_id);

        Livewire::test(ListServiceUsers::class)
            ->callAction('importCsv', ['file' => $file, 'dry_run' => false])
            ->assertNotified('0 persons created, 1 lines assigned, 0 unchanged.');
        $this->assertSame($this->anna->id, $this->fresh($this->namesake)->user_id);
        $this->assertSame(LinkSource::Manual, $this->fresh($this->namesake)->link_source);
    }
}
