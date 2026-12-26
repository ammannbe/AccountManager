<?php

namespace Tests\Feature;

use App\Accounts\Access;
use App\Accounts\AccessRefused;
use App\Enums\AccountStatus;
use App\Filament\Resources\Services\Pages\EditService;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\RelationManagers\ServiceAccountsRelationManager;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class ServiceEmailRequirementTest extends TestCase
{
    use RefreshDatabase;

    private Service $withEmail;

    private Service $withoutEmail;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Notification::fake();
        $this->withEmail = Service::factory()->create(['name' => 'Test Mail Service']);
        $this->withoutEmail = Service::factory()->create(['name' => 'Test Manual Service', 'requires_email' => false, 'connector' => 'manual']);
    }

    private function listed(): User
    {
        return User::factory()->create(['name' => 'Test Listed', 'email' => null, 'email_verified_at' => null, 'password' => null]);
    }

    public function test_services_need_an_email_address_by_default(): void
    {
        $this->assertTrue(Service::factory()->create()->fresh()?->requires_email);
        $this->assertTrue((new Service)->requires_email);
    }

    public function test_listed_persons_only_get_services_without_the_requirement(): void
    {
        $listed = $this->listed();
        $access = app(Access::class);

        $this->assertFalse($access->allows($listed, $this->withEmail));
        $this->assertTrue($access->allows($listed, $this->withoutEmail));

        $account = ServiceAccount::query()->create(['user_id' => $listed->id, 'service_id' => $this->withoutEmail->id, 'status' => AccountStatus::Active]);
        $this->assertTrue($account->exists);

        try {
            ServiceAccount::query()->create(['user_id' => $listed->id, 'service_id' => $this->withEmail->id, 'status' => AccountStatus::Active]);
            $this->fail('The account was created.');
        } catch (AccessRefused $exception) {
            $this->assertStringContainsString('Test Mail Service needs a confirmed email address', $exception->getMessage());
        }

        $this->expectException(AccessRefused::class);
        $access->claim($listed, $this->withEmail);
    }

    public function test_unconfirmed_addresses_without_an_identity_are_refused_and_confirmed_ones_or_identities_allowed(): void
    {
        $access = app(Access::class);
        $imported = User::factory()->unverified()->create(['oidc_sub' => null]);
        $confirmed = User::factory()->create(['oidc_sub' => null]);
        $linked = User::factory()->unverified()->create(['oidc_sub' => 'sub-linked']);

        $this->assertFalse($access->allows($imported, $this->withEmail));
        $this->assertTrue($access->allows($confirmed, $this->withEmail));
        $this->assertTrue($access->allows($linked, $this->withEmail));
        $this->assertSame(AccountStatus::Requested, $access->claim($linked, $this->withEmail)->status);
    }

    public function test_approving_is_refused_for_listed_persons(): void
    {
        $listed = $this->listed();
        $account = ServiceAccount::withoutEvents(fn (): ServiceAccount => ServiceAccount::factory()->for($listed)->for($this->withEmail)->create(['status' => AccountStatus::Requested]));

        $this->expectException(AccessRefused::class);
        app(Access::class)->approve($account);
    }

    public function test_the_panel_only_offers_services_without_the_requirement_to_listed_persons(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->admin()->create());
        $listed = $this->listed();
        $manager = fn () => Livewire::test(ServiceAccountsRelationManager::class, ['ownerRecord' => $listed, 'pageClass' => EditUser::class]);

        $manager()
            ->mountAction(TestAction::make('create')->table())
            ->assertMountedActionModalSee('only services without an email requirement can be added');

        $manager()
            ->callAction(TestAction::make('create')->table(), ['service_id' => $this->withEmail->id, 'status' => AccountStatus::Active->value])
            ->assertHasFormErrors(['service_id']);
        $this->assertSame(0, ServiceAccount::query()->count());

        $manager()
            ->callAction(TestAction::make('create')->table(), ['service_id' => $this->withoutEmail->id, 'status' => AccountStatus::Active->value])
            ->assertHasNoFormErrors();
        $this->assertSame(1, $listed->serviceAccounts()->count());

        $requested = ServiceAccount::withoutEvents(fn (): ServiceAccount => ServiceAccount::factory()->for($listed)->for($this->withEmail)->create(['status' => AccountStatus::Requested]));
        $manager()->assertActionHidden(TestAction::make('approve')->table($requested));
    }

    public function test_the_service_form_switches_the_requirement(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(EditService::class, ['record' => $this->withEmail->getRouteKey()])
            ->assertSee('Requires an email address')
            ->fillForm(['requires_email' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse($this->withEmail->refresh()->requires_email);
    }
}
