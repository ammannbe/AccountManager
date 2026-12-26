<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\AuditAction;
use App\Enums\ModeratorLevel;
use App\Filament\Resources\AuditLogs\AuditLogResource;
use App\Filament\Resources\AuditLogs\Pages\ListAuditLogs;
use App\Filament\Resources\ServiceUsers\Pages\ListServiceUsers;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\RelationManagers\ServiceAccountsRelationManager;
use App\Models\AuditLog;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\ServiceUser;
use App\Models\User;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The audit log of the person area: every sensitive admin and moderator change leaves an entry
 * without addresses or secrets; audit:prune keeps 24 months.
 */
class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $moderator;

    private User $person;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Mail::fake();
        Notification::fake();
        $this->travelTo(Carbon::parse('2026-12-26 10:00'));
        Filament::setCurrentPanel('admin');

        $this->admin = User::factory()->admin()->create(['name' => 'Test Admin']);
        $this->moderator = User::factory()->create(['name' => 'Test Moderator', 'oidc_sub' => 'sub-moderator']);
        $this->moderator->moderator_level = ModeratorLevel::Delete;
        $this->moderator->save();
        $this->person = User::factory()->create(['name' => 'Test Person', 'email' => 'person@example.test']);
        $this->service = Service::factory()->create(['key' => 'shoppinglist', 'moderators_may_grant' => true, 'requires_email' => false]);
    }

    /**
     * @return array<int, AuditAction>
     */
    private function actions(): array
    {
        return AuditLog::query()->orderBy('id')->get()->map(fn (AuditLog $entry): AuditAction => $entry->action)->all();
    }

    private function latest(AuditAction $action): AuditLog
    {
        return AuditLog::query()->where('action', $action)->latest('id')->firstOrFail();
    }

    public function test_role_changes_are_logged_with_the_actor(): void
    {
        $this->assertSame(['from' => null, 'to' => ModeratorLevel::Delete->value], $this->latest(AuditAction::ModeratorLevelChanged)->context);
        $this->assertNull($this->latest(AuditAction::ModeratorLevelChanged)->actor_id);

        $this->actingAs($this->admin);
        Livewire::test(EditUser::class, ['record' => $this->person->getRouteKey()])
            ->fillForm(['moderator_level' => ModeratorLevel::Manage->value])
            ->call('save')
            ->assertHasNoFormErrors();

        $entry = $this->latest(AuditAction::ModeratorLevelChanged);
        $this->assertSame($this->admin->id, $entry->actor_id);
        $this->assertTrue($entry->subject?->is($this->person));
        $this->assertSame(['from' => null, 'to' => 2], $entry->context);

        Artisan::call('accounts:make-admin', ['email' => 'person@example.test']);
        $this->assertSame(['from' => false, 'to' => true], $this->latest(AuditAction::AdminChanged)->context);
        $this->assertSame(['from' => 2, 'to' => null], $this->latest(AuditAction::ModeratorLevelChanged)->context);
    }

    public function test_person_register_changes_are_logged(): void
    {
        $local = ServiceUser::query()->create(['service_id' => $this->service->id, 'external_id' => '1', 'email' => 'local@example.test', 'name' => 'Test Local', 'synced_at' => now()]);
        $new = ServiceUser::query()->create(['service_id' => $this->service->id, 'external_id' => '2', 'email' => 'new@example.test', 'name' => 'Test New', 'synced_at' => now()]);
        $this->actingAs($this->moderator);

        Livewire::test(ListServiceUsers::class)
            ->callAction(TestAction::make('assignPerson')->table($local), ['user_id' => $this->person->id]);
        $assigned = $this->latest(AuditAction::ServiceUserAssigned);
        $this->assertSame($this->moderator->id, $assigned->actor_id);
        $this->assertTrue($assigned->subject?->is($local));
        $this->assertSame($this->person->id, $assigned->context['person_id'] ?? null);

        Livewire::test(ListServiceUsers::class)->callAction(TestAction::make('unlinkPerson')->table($local));
        $this->assertSame($this->person->id, $this->latest(AuditAction::ServiceUserDetached)->context['previous_person_id'] ?? null);

        Livewire::test(ListServiceUsers::class)->callAction(TestAction::make('importPerson')->table($new));
        $this->assertSame(['created' => 1, 'assigned' => 0, 'skipped' => 0], $this->latest(AuditAction::PersonsImported)->context);
        $created = $this->latest(AuditAction::PersonCreated)->subject;
        $this->assertInstanceOf(User::class, $created);
        $this->assertSame('Test New', $created->name);

        $csv = "service;external_id;app_email;app_name;person_email;person_name\nshoppinglist;1;local@example.test;Test Local;person@example.test;\n";
        Livewire::test(ListServiceUsers::class)
            ->callAction('importCsv', ['file' => UploadedFile::fake()->createWithContent('review.csv', $csv), 'dry_run' => false]);
        $this->assertSame(['created' => 0, 'assigned' => 1, 'unchanged' => 0], $this->latest(AuditAction::PersonsCsvImported)->context);

        // Dry runs change nothing and log nothing.
        $count = AuditLog::query()->count();
        Livewire::test(ListServiceUsers::class)
            ->callAction('importCsv', ['file' => UploadedFile::fake()->createWithContent('review.csv', $csv), 'dry_run' => true]);
        $this->assertSame($count, AuditLog::query()->count());
    }

    public function test_access_and_email_changes_are_logged_without_the_address(): void
    {
        $requested = ServiceAccount::factory()->for($this->person)->for(Service::factory()->create(['moderators_may_grant' => true]))->create(['status' => AccountStatus::Requested]);
        $listed = User::factory()->create(['name' => 'Test Listed', 'email' => null, 'email_verified_at' => null, 'password' => null]);
        $this->actingAs($this->moderator);
        $manager = fn () => Livewire::test(ServiceAccountsRelationManager::class, ['ownerRecord' => $this->person, 'pageClass' => EditUser::class]);

        $manager()->callAction(TestAction::make(CreateAction::class)->table(), ['service_id' => $this->service->id])->assertHasNoFormErrors();
        $granted = $this->latest(AuditAction::AccessGranted);
        $this->assertSame(['person_id' => $this->person->id, 'service' => 'shoppinglist', 'status' => 'active'], $granted->context);

        $manager()->callAction(TestAction::make('approve')->table($requested));
        $this->assertTrue($this->latest(AuditAction::AccessApproved)->subject?->is($requested));

        Livewire::test(EditUser::class, ['record' => $listed->getRouteKey()])->callAction('addEmail', ['email' => 'listed@example.test']);
        $entry = $this->latest(AuditAction::EmailRequested);
        $this->assertSame($this->moderator->id, $entry->actor_id);
        $this->assertFalse($entry->context['had_email'] ?? true);
        $this->assertStringNotContainsString('listed@example.test', (string) json_encode(AuditLog::query()->get()->toArray()));
    }

    public function test_own_claims_and_logins_are_not_logged(): void
    {
        $this->service->update(['self_signup' => true]);
        $this->actingAs($this->person)->post(route('services.claim', $this->service));

        $this->assertSame(AccountStatus::Active, $this->person->serviceAccounts()->sole()->status);
        $this->assertNotContains(AuditAction::AccessGranted, $this->actions());
        $this->assertNotContains(AuditAction::PersonCreated, $this->actions());
    }

    public function test_deleting_a_person_is_logged_with_the_name(): void
    {
        $this->actingAs($this->moderator);

        Livewire::test(EditUser::class, ['record' => $this->person->getRouteKey()])->callAction(DeleteAction::class);

        $entry = $this->latest(AuditAction::PersonDeleted);
        $this->assertSame($this->moderator->id, $entry->actor_id);
        $this->assertSame($this->person->id, $entry->subject_id);
        $this->assertSame(['name' => 'Test Person'], $entry->context);
    }

    public function test_only_admins_see_the_audit_log_and_filter_it(): void
    {
        $this->actingAs($this->moderator)->get(AuditLogResource::getUrl())->assertForbidden();

        $this->actingAs($this->admin)->get(AuditLogResource::getUrl())->assertOk()->assertSee('Moderator level changed');

        $deletion = AuditLog::query()->create(['actor_id' => $this->moderator->id, 'action' => AuditAction::PersonDeleted, 'subject_type' => (new User)->getMorphClass(), 'subject_id' => 999, 'context' => ['name' => 'Test Gone']]);
        Livewire::test(ListAuditLogs::class)
            ->filterTable('action', AuditAction::PersonDeleted->value)
            ->assertCanSeeTableRecords([$deletion])
            ->assertCanNotSeeTableRecords([$this->latest(AuditAction::ModeratorLevelChanged)])
            ->removeTableFilters()
            ->filterTable('actor', $this->moderator->id)
            ->assertCanSeeTableRecords([$deletion])
            ->assertSee('name: Test Gone');
    }

    public function test_prune_keeps_24_months_and_runs_daily(): void
    {
        $old = AuditLog::query()->create(['action' => AuditAction::PersonCreated]);
        $old->forceFill(['created_at' => now()->subMonths(24)->subDay()])->save();
        $recent = AuditLog::query()->create(['action' => AuditAction::PersonCreated]);
        $recent->forceFill(['created_at' => now()->subMonths(23)])->save();

        $this->assertSame(0, Artisan::call('audit:prune'));

        $this->assertNull(AuditLog::query()->find($old->id));
        $this->assertNotNull(AuditLog::query()->find($recent->id));

        $events = collect(app(Schedule::class)->events())->filter(fn (Event $event): bool => str_contains((string) $event->command, 'audit:prune'));
        $this->assertCount(1, $events);
        $this->assertSame('0 0 * * *', $events->first()?->expression);
    }
}
