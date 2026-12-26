<?php

namespace Tests\Feature;

use App\Accounts\PersonRegister;
use App\Enums\AuditAction;
use App\Enums\LinkSource;
use App\Filament\Resources\ServiceUsers\Pages\ListServiceUsers;
use App\Models\AuditLog;
use App\Models\Service;
use App\Models\ServiceUser;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\PendingCommand;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A new identity (oidc_sub) reported by an app beats the stored person link (PersonRegister::followIdentity()).
 */
class ServiceUserIdentityLinkTest extends TestCase
{
    use RefreshDatabase;

    private Service $shopping;

    private PersonRegister $register;

    /** @var array<string, string> */
    private array $auth;

    private User $anna;

    private User $berta;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Mail::fake();
        Notification::fake();
        $this->travelTo(Carbon::parse('2026-12-27 10:00'));
        $this->shopping = Service::factory()->create(['key' => 'shoppinglist', 'name' => 'Shoppinglist']);
        $this->auth = ['Authorization' => 'Basic '.base64_encode('shoppinglist:'.$this->shopping->rotateSecret())];
        $this->register = app(PersonRegister::class);
        $this->anna = User::factory()->create(['name' => 'Test Anna', 'email' => 'anna@example.test', 'oidc_sub' => 'sub-anna']);
        $this->berta = User::factory()->create(['name' => 'Test Berta', 'email' => 'berta@example.test', 'oidc_sub' => 'sub-berta']);
    }

    private function report(string $id, string $email, ?string $sub = null): ServiceUser
    {
        return ServiceUser::query()->create([
            'service_id' => $this->shopping->id,
            'external_id' => $id,
            'email' => $email,
            'oidc_sub' => $sub,
            'synced_at' => now(),
        ]);
    }

    private function fresh(ServiceUser $serviceUser): ServiceUser
    {
        return ServiceUser::query()->findOrFail($serviceUser->id);
    }

    private function personOf(ServiceUser $serviceUser): ?int
    {
        return ServiceUser::query()->withMatchedUser()->findOrFail($serviceUser->id)->matched_user_id;
    }

    /**
     * @param  array<string, mixed>  $user
     */
    private function reportOne(array $user): void
    {
        $this->postJson('/api/service-users', $user, $this->auth)->assertOk();
    }

    /**
     * @param  list<array<string, mixed>>  $users
     */
    private function reportAll(array $users): void
    {
        $this->putJson('/api/service-users', ['users' => $users], $this->auth)->assertOk();
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function reconcile(array $parameters = []): PendingCommand
    {
        $command = $this->artisan('service-users:reconcile-links', $parameters);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }

    private function replacedEntries(): int
    {
        return AuditLog::query()->where('action', AuditAction::ServiceUserIdentityReplaced)->count();
    }

    public function test_the_identity_of_the_linked_person_makes_the_link_computed(): void
    {
        $local = $this->report('1', 'anna.local@example.test');
        $this->register->assign($local, $this->anna);

        $this->reportOne(['id' => '1', 'email' => 'anna.local@example.test', 'oidc_sub' => 'sub-anna']);

        $row = $this->fresh($local);
        $this->assertNull($row->user_id);
        $this->assertNull($row->link_source);
        $this->assertNull($row->link_replaced_at);
        $this->assertSame($this->anna->id, $this->personOf($local));
        $this->assertSame(0, $this->replacedEntries());
    }

    public function test_the_identity_of_another_person_replaces_the_link_with_an_audit_entry(): void
    {
        $local = $this->report('1', 'shared@example.test');
        $this->register->assign($local, $this->anna);

        $this->reportAll([['id' => '1', 'email' => 'shared@example.test', 'name' => 'Test Berta', 'oidc_sub' => 'sub-berta']]);

        $row = $this->fresh($local);
        $this->assertNull($row->user_id);
        $this->assertNull($row->link_source);
        $this->assertTrue($row->link_replaced_at?->equalTo(now()));
        $this->assertSame($this->berta->id, $this->personOf($local));

        $entry = AuditLog::query()->where('action', AuditAction::ServiceUserIdentityReplaced)->sole();
        $this->assertNull($entry->actor_id);
        $this->assertSame($row->getMorphClass(), $entry->subject_type);
        $this->assertSame($row->id, $entry->subject_id);
        $this->assertSame([
            'service_id' => $this->shopping->id,
            'external_id' => '1',
            'previous_person_id' => $this->anna->id,
            'person_id' => $this->berta->id,
        ], $entry->context);

        $encoded = (string) json_encode($entry->context);
        foreach (['@', 'Anna', 'Berta', 'sub-'] as $needle) {
            $this->assertStringNotContainsString($needle, $encoded);
        }
    }

    public function test_an_unknown_identity_keeps_the_link(): void
    {
        $local = $this->report('1', 'anna.local@example.test');
        $this->register->assign($local, $this->anna);

        $this->reportOne(['id' => '1', 'email' => 'anna.local@example.test', 'oidc_sub' => 'sub-nobody']);

        $row = $this->fresh($local);
        $this->assertSame($this->anna->id, $row->user_id);
        $this->assertSame(LinkSource::Manual, $row->link_source);
        $this->assertSame('Identity without person', $row->linkHint());
        $this->assertSame(0, $this->replacedEntries());
    }

    public function test_the_identity_overrides_a_detached_row(): void
    {
        $detached = $this->report('1', 'anna@example.test');
        $this->register->unlink($detached);
        $this->assertNull($this->personOf($detached));

        $this->reportOne(['id' => '1', 'email' => 'anna@example.test', 'oidc_sub' => 'sub-anna']);

        $row = $this->fresh($detached);
        $this->assertNull($row->link_source);
        $this->assertNotNull($row->link_replaced_at);
        $this->assertSame($this->anna->id, $this->personOf($detached));

        $entry = AuditLog::query()->where('action', AuditAction::ServiceUserIdentityReplaced)->sole();
        $this->assertNull($entry->context['previous_person_id']);
        $this->assertSame($this->anna->id, $entry->context['person_id']);
    }

    public function test_an_unchanged_identity_never_touches_the_link_again(): void
    {
        // Linked to the identity before the admin assigned by hand: the admin's choice stands.
        $local = $this->report('1', 'shared@example.test', 'sub-berta');
        $this->register->assign($local, $this->anna, force: true);

        $this->reportAll([['id' => '1', 'email' => 'shared@example.test', 'oidc_sub' => 'sub-berta']]);
        $this->reportOne(['id' => '1', 'email' => 'shared@example.test', 'oidc_sub' => 'sub-berta']);

        $this->assertSame($this->anna->id, $this->fresh($local)->user_id);
        $this->assertSame(0, $this->replacedEntries());
    }

    public function test_a_new_identity_is_applied_only_once(): void
    {
        $local = $this->report('1', 'shared@example.test');
        $this->register->assign($local, $this->anna);

        $this->reportOne(['id' => '1', 'email' => 'shared@example.test', 'oidc_sub' => 'sub-berta']);
        $this->register->assign($this->fresh($local), $this->anna, force: true);
        $this->assertNull($this->fresh($local)->link_replaced_at);

        $this->travel(1)->minute();
        $this->reportAll([['id' => '1', 'email' => 'shared@example.test', 'oidc_sub' => 'sub-berta']]);
        $this->reportOne(['id' => '1', 'email' => 'shared@example.test', 'oidc_sub' => 'sub-berta']);

        $this->assertSame($this->anna->id, $this->fresh($local)->user_id);
        $this->assertSame(1, $this->replacedEntries());
    }

    public function test_a_changed_identity_is_applied(): void
    {
        $local = $this->report('1', 'shared@example.test', 'sub-nobody');
        $this->register->assign($local, $this->anna, force: true);

        $this->reportAll([['id' => '1', 'email' => 'shared@example.test', 'oidc_sub' => 'sub-berta']]);

        $this->assertNull($this->fresh($local)->user_id);
        $this->assertSame($this->berta->id, $this->personOf($local));
        $this->assertSame(1, $this->replacedEntries());
    }

    public function test_syncs_without_an_identity_keep_the_stored_link(): void
    {
        $manual = $this->report('1', 'one@example.test', 'sub-anna');
        $this->register->assign($manual, $this->berta, force: true);
        $other = $this->report('2', 'two@example.test');
        $this->register->assign($other, $this->anna);

        // The identity was removed in the app: no new identity, the link stays.
        $this->reportAll([
            ['id' => '1', 'email' => 'one@example.test', 'oidc_sub' => null],
            ['id' => '2', 'email' => 'two-new@example.test'],
        ]);
        $this->reportOne(['id' => '2', 'email' => 'two-new@example.test', 'name' => 'Two']);

        $this->assertSame($this->berta->id, $this->fresh($manual)->user_id);
        $this->assertSame($this->anna->id, $this->fresh($other)->user_id);
        $this->assertSame(LinkSource::Manual, $this->fresh($other)->link_source);
        $this->assertSame(0, $this->replacedEntries());
    }

    public function test_the_full_sync_applies_the_rule_per_user(): void
    {
        $same = $this->report('1', 'a@example.test');
        $this->register->assign($same, $this->anna);
        $other = $this->report('2', 'b@example.test');
        $this->register->import($other);
        $unknown = $this->report('3', 'c@example.test');
        $this->register->assign($unknown, $this->anna);
        $computed = $this->report('4', 'berta@example.test');

        $this->reportAll([
            ['id' => '1', 'email' => 'a@example.test', 'oidc_sub' => 'sub-anna'],
            ['id' => '2', 'email' => 'b@example.test', 'oidc_sub' => 'sub-berta'],
            ['id' => '3', 'email' => 'c@example.test', 'oidc_sub' => 'sub-nobody'],
            ['id' => '4', 'email' => 'berta@example.test', 'oidc_sub' => 'sub-berta'],
            ['id' => '5', 'email' => 'new@example.test', 'oidc_sub' => 'sub-anna'],
        ]);

        $this->assertNull($this->fresh($same)->link_source);
        $this->assertNull($this->fresh($same)->link_replaced_at);
        $this->assertNull($this->fresh($other)->link_source);
        $this->assertNotNull($this->fresh($other)->link_replaced_at);
        $this->assertSame($this->berta->id, $this->personOf($other));
        $this->assertSame($this->anna->id, $this->fresh($unknown)->user_id);
        $this->assertNull($this->fresh($computed)->link_replaced_at);
        $this->assertSame($this->berta->id, $this->personOf($computed));
        $this->assertSame(1, $this->replacedEntries());
    }

    public function test_the_list_shows_the_hints(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->admin()->create(['name' => 'Test Admin']));
        $replaced = $this->report('1', 'shared@example.test');
        $this->register->assign($replaced, $this->anna);
        $unknown = $this->report('2', 'other@example.test');
        $this->register->assign($unknown, $this->anna);
        $this->reportOne(['id' => '1', 'email' => 'shared@example.test', 'oidc_sub' => 'sub-berta']);
        $this->reportOne(['id' => '2', 'email' => 'other@example.test', 'oidc_sub' => 'sub-nobody']);

        $this->assertSame(0, AuditLog::query()->whereNotNull('actor_id')->where('action', AuditAction::ServiceUserIdentityReplaced)->count());

        Livewire::test(ListServiceUsers::class)
            ->assertTableColumnStateSet('link', 'Automatic (computed)', $replaced)
            ->assertTableColumnHasDescription('link', 'Assignment replaced by the identity', $replaced)
            ->assertTableColumnStateSet('link', 'Manual', $unknown)
            ->assertTableColumnHasDescription('link', 'Identity without person', $unknown);

        // The hint ends after REPLACED_HINT_DAYS or with the next assign or detach.
        $this->travel(PersonRegister::REPLACED_HINT_DAYS + 1)->days();
        $this->assertNull($this->fresh($replaced)->linkHint());
        $this->travelBack();
        $this->travelTo(Carbon::parse('2026-12-27 10:05'));
        $this->assertNotNull($this->fresh($replaced)->linkHint());
        $this->register->unlink($this->fresh($replaced));
        $this->assertNull($this->fresh($replaced)->link_replaced_at);
    }

    public function test_reconcile_links_dry_run_apply_and_idempotency(): void
    {
        $same = $this->report('1', 'a@example.test', 'sub-anna');
        $this->register->assign($same, $this->anna);
        $other = $this->report('2', 'b@example.test', 'sub-berta');
        $this->register->assign($other, $this->anna, force: true);
        $detached = $this->report('3', 'c@example.test', 'sub-berta');
        $this->register->unlink($detached);
        $unknown = $this->report('4', 'd@example.test', 'sub-nobody');
        $this->register->assign($unknown, $this->anna, force: true);
        $withoutSub = $this->report('5', 'berta@example.test');
        $this->register->assign($withoutSub, $this->anna, force: true);
        $auditsBefore = AuditLog::query()->count();

        $this->reconcile(['--dry-run' => true])
            ->expectsOutputToContain('Dry run')
            ->expectsOutputToContain('Would replace shoppinglist/2')
            ->expectsOutputToContain('Would change: 1 same person (link becomes computed), 2 replaced by the identity, 1 identity without person (link kept).')
            ->assertSuccessful();

        $this->assertSame($this->anna->id, $this->fresh($same)->user_id);
        $this->assertSame($this->anna->id, $this->fresh($other)->user_id);
        $this->assertSame(LinkSource::Manual, $this->fresh($detached)->link_source);
        $this->assertSame($auditsBefore, AuditLog::query()->count());

        $this->reconcile()
            ->expectsOutputToContain('Changed: 1 same person (link becomes computed), 2 replaced by the identity, 1 identity without person (link kept).')
            ->assertSuccessful();

        $this->assertNull($this->fresh($same)->link_source);
        $this->assertSame($this->anna->id, $this->personOf($same));
        $this->assertSame($this->berta->id, $this->personOf($other));
        $this->assertSame($this->berta->id, $this->personOf($detached));
        $this->assertSame($this->anna->id, $this->fresh($unknown)->user_id);
        $this->assertSame($this->anna->id, $this->fresh($withoutSub)->user_id);
        $this->assertSame(LinkSource::Manual, $this->fresh($withoutSub)->link_source);
        $this->assertSame(2, $this->replacedEntries());
        $this->assertSame(2, AuditLog::query()->where('action', AuditAction::ServiceUserIdentityReplaced)->whereNull('actor_id')->count());

        $this->reconcile()
            ->expectsOutputToContain('Changed: 0 same person (link becomes computed), 0 replaced by the identity, 1 identity without person (link kept).')
            ->assertSuccessful();
        $this->assertSame(2, $this->replacedEntries());
    }

    public function test_the_migration_rolls_back_and_forth(): void
    {
        $path = 'database/migrations/2026_12_27_100000_add_link_replaced_at_to_service_users_table.php';

        Artisan::call('migrate:rollback', ['--path' => $path, '--force' => true]);
        $this->assertFalse(Schema::hasColumn('service_users', 'link_replaced_at'));

        Artisan::call('migrate', ['--path' => $path, '--force' => true]);
        $this->assertTrue(Schema::hasColumn('service_users', 'link_replaced_at'));
    }
}
