<?php

namespace Tests\Feature;

use App\Enums\AuditAction;
use App\Enums\ModeratorLevel;
use App\Filament\Resources\ServiceUsers\Pages\ListServiceUsers;
use App\Filament\Resources\ServiceUsers\ServiceUserActions;
use App\Models\AuditLog;
use App\Models\Service;
use App\Models\ServiceUser;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * «Delete local app user» in «Users per service»: who sees it, the confirmation, the result
 * notifications and the bulk run.
 */
class AppUserDeletionAdminTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://shopping.example.test/api/account-manager/webhook';

    private Service $shopping;

    private User $admin;

    /** @var array<int, User> */
    private array $moderators = [];

    private ServiceUser $local;

    private ServiceUser $linked;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Filament::setCurrentPanel('admin');
        $this->admin = User::factory()->admin()->create(['email' => 'admin@example.test']);

        foreach (ModeratorLevel::cases() as $level) {
            $moderator = User::factory()->create(['oidc_sub' => 'sub-moderator-'.$level->value]);
            $moderator->moderator_level = $level;
            $moderator->save();
            $this->moderators[$level->value] = $moderator;
        }

        $this->shopping = Service::factory()->create(['key' => 'shoppinglist', 'name' => 'Shoppinglist', 'webhook_url' => self::URL]);
        $this->shopping->rotateSecret();
        $this->local = $this->report('1', 'test.local@example.test', 'Test Local');
        $this->linked = $this->report('2', 'test.linked@example.test', 'Test Linked', 'sub-linked');
    }

    private function report(string $id, string $email, string $name, ?string $sub = null, ?Service $service = null): ServiceUser
    {
        return ServiceUser::query()->create([
            'service_id' => ($service ?? $this->shopping)->id,
            'external_id' => $id,
            'email' => $email,
            'name' => $name,
            'oidc_sub' => $sub,
            'synced_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function answer(int $status, array $body): void
    {
        Http::fake([self::URL => Http::response($body, $status)]);
    }

    private function exists(ServiceUser $serviceUser): bool
    {
        return ServiceUser::query()->whereKey($serviceUser->id)->exists();
    }

    public function test_admins_delete_a_local_app_user_after_confirming(): void
    {
        $this->answer(200, ['result' => 'deleted']);
        $this->actingAs($this->admin);

        Livewire::test(ListServiceUsers::class)
            ->assertActionVisible(TestAction::make('deleteInApp')->table($this->local))
            ->assertActionHidden(TestAction::make('deleteInApp')->table($this->linked))
            ->mountAction(TestAction::make('deleteInApp')->table($this->local))
            ->assertMountedActionModalSee('Delete local app user in Shoppinglist?')
            ->assertMountedActionModalSee('Test Local (test.local@example.test)')
            ->assertMountedActionModalSee('This cannot be undone.')
            ->assertMountedActionModalSee('Hand over (to another member)')
            ->assertMountedActionModalSee('App default')
            ->setActionData(['shared_content' => 'delete'])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertNotified('Deleted in Shoppinglist.');

        $this->assertFalse($this->exists($this->local));
        Http::assertSent(fn (Request $request): bool => ($request->data()['data']['shared_content'] ?? null) === 'delete');
        $this->assertSame(AuditAction::AppUserDeleted, AuditLog::query()->latest('id')->firstOrFail()->action);
    }

    public function test_a_refusal_is_explained_and_the_row_stays(): void
    {
        $this->answer(409, ['result' => 'refused', 'reason' => 'protected']);
        $this->actingAs($this->admin);

        Livewire::test(ListServiceUsers::class)
            ->callAction(TestAction::make('deleteInApp')->table($this->local), ['shared_content' => 'default'])
            ->assertNotified('Shoppinglist refused the deletion');

        $this->assertTrue($this->exists($this->local));
        Http::assertSent(fn (Request $request): bool => ! array_key_exists('shared_content', $request->data()['data']));
    }

    public function test_a_failure_is_shown_and_the_row_stays(): void
    {
        $this->answer(503, ['message' => 'down']);
        $this->actingAs($this->admin);

        Livewire::test(ListServiceUsers::class)
            ->callAction(TestAction::make('deleteInApp')->table($this->local), ['shared_content' => 'default'])
            ->assertNotified('Not deleted in Shoppinglist');

        $this->assertTrue($this->exists($this->local));
        $this->assertSame(AuditAction::AppUserDeletionFailed, AuditLog::query()->latest('id')->firstOrFail()->action);
    }

    public function test_a_service_without_webhook_gets_a_message_instead_of_a_crash(): void
    {
        Http::fake();
        $recipes = Service::factory()->create(['name' => 'RecipeManager', 'webhook_url' => null]);
        $orphan = $this->report('5', 'test.orphan@example.test', 'Test Orphan', service: $recipes);
        $this->actingAs($this->admin);

        Livewire::test(ListServiceUsers::class)
            ->mountAction(TestAction::make('deleteInApp')->table($orphan))
            ->assertMountedActionModalSee('Without webhook URL or secret (cannot be asked): RecipeManager.')
            ->setActionData(['shared_content' => 'default'])
            ->callMountedAction()
            ->assertNotified('Not deleted in RecipeManager');

        Http::assertNothingSent();
        $this->assertTrue($this->exists($orphan));
    }

    public function test_level_3_deletes_but_not_app_users_of_persons_it_does_not_manage(): void
    {
        $this->answer(200, ['result' => 'deleted']);
        $ofAdmin = $this->report('3', 'admin@example.test', 'Test Admin App');
        $this->actingAs($this->moderators[3]);

        Livewire::test(ListServiceUsers::class)
            ->assertActionHidden(TestAction::make('deleteInApp')->table($ofAdmin))
            ->callAction(TestAction::make('deleteInApp')->table($this->local), ['shared_content' => 'default'])
            ->assertNotified('Deleted in Shoppinglist.');
        $this->assertFalse($this->exists($this->local));

        $this->assertThrows(fn () => ServiceUserActions::deleteLocalUser($ofAdmin, null), AuthorizationException::class);
        $this->assertTrue($this->exists($ofAdmin));
    }

    public function test_level_1_and_2_get_403_also_for_direct_calls(): void
    {
        Http::fake();

        foreach ([1, 2] as $level) {
            $this->actingAs($this->moderators[$level]);

            $this->assertFalse(ServiceUserActions::mayDeleteInApp($this->local));
            $this->assertThrows(fn () => ServiceUserActions::deleteLocalUser($this->local, null), AuthorizationException::class);
        }

        Livewire::test(ListServiceUsers::class)
            ->assertActionHidden(TestAction::make('deleteInApp')->table($this->local))
            ->call('mountAction', 'deleteInApp', [], ['table' => true, 'recordKey' => (string) $this->local->id])
            ->call('callMountedAction');

        Http::assertNothingSent();
        $this->assertTrue($this->exists($this->local));
        $this->assertSame(0, AuditLog::query()->where('action', AuditAction::AppUserDeleted)->count());
    }

    public function test_linked_users_are_refused_on_the_server_too(): void
    {
        Http::fake();
        $this->actingAs($this->admin);

        $this->assertFalse(ServiceUserActions::mayDeleteInApp($this->linked));
        $this->assertThrows(fn () => ServiceUserActions::deleteLocalUser($this->linked, null), AuthorizationException::class);

        Livewire::test(ListServiceUsers::class)
            ->call('mountAction', 'deleteInApp', [], ['table' => true, 'recordKey' => (string) $this->linked->id])
            ->call('callMountedAction');

        Http::assertNothingSent();
        $this->assertTrue($this->exists($this->linked));
    }

    public function test_the_bulk_action_asks_each_app_and_summarises(): void
    {
        $refused = $this->report('6', 'test.refused@example.test', 'Test Refused');
        $failed = $this->report('7', 'test.failed@example.test', 'Test Failed');
        Http::fake(fn (Request $request) => match ($request->data()['data']['user']['external_id']) {
            '1' => Http::response(['result' => 'deleted']),
            '6' => Http::response(['result' => 'refused', 'reason' => 'mismatch'], 409),
            default => Http::response('', 500),
        });
        $this->actingAs($this->admin);

        Livewire::test(ListServiceUsers::class)
            ->assertActionVisible(TestAction::make('deleteInApp')->table()->bulk())
            ->selectTableRecords([$this->local, $refused, $failed, $this->linked])
            ->callAction(TestAction::make('deleteInApp')->table()->bulk(), ['shared_content' => 'transfer'])
            ->assertNotified('1 deleted, 1 refused, 1 failed.');

        Http::assertSentCount(3);
        $this->assertFalse($this->exists($this->local));
        $this->assertTrue($this->exists($refused));
        $this->assertTrue($this->exists($failed));
        $this->assertTrue($this->exists($this->linked));
    }

    public function test_the_bulk_action_takes_at_most_25(): void
    {
        Http::fake();
        $records = collect(range(10, 35))->map(fn (int $id): ServiceUser => $this->report((string) $id, "test.{$id}@example.test", "Test {$id}"));
        $this->actingAs($this->admin);

        Livewire::test(ListServiceUsers::class)
            ->selectTableRecords($records->all())
            ->callAction(TestAction::make('deleteInApp')->table()->bulk(), ['shared_content' => 'default'])
            ->assertNotified('At most 25 at once');

        Http::assertNothingSent();
        $this->assertSame(26, ServiceUser::query()->whereIn('id', $records->pluck('id'))->count());
    }

    public function test_the_bulk_action_is_hidden_below_level_3(): void
    {
        $this->actingAs($this->moderators[2]);

        Livewire::test(ListServiceUsers::class)
            ->assertActionHidden(TestAction::make('deleteInApp')->table()->bulk());
    }
}
