<?php

namespace Tests\Feature;

use App\Accounts\PersonRegister;
use App\Billing\Billing;
use App\Enums\AccountStatus;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\Invoice;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\ServiceUser;
use App\Models\User;
use App\Notifications\AccessGranted;
use App\Notifications\ManualSetupNeeded;
use App\Quitto\QuittoCustomers;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Concerns\FakesQuitto;
use Tests\TestCase;

class PersonWithoutEmailTest extends TestCase
{
    use FakesQuitto, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        $this->travelTo(Carbon::parse('2026-12-26 10:00'));
    }

    private function listed(string $name = 'Test Listed'): User
    {
        return User::factory()->create(['name' => $name, 'email' => null, 'email_verified_at' => null, 'password' => null]);
    }

    public function test_several_persons_can_exist_without_an_email_address(): void
    {
        $first = $this->listed('Test One');
        $second = $this->listed('Test Two');

        $this->assertNull($first->fresh()?->email);
        $this->assertNull($second->fresh()?->email);
        $this->assertFalse($first->hasEmail());
        $this->assertFalse($first->canUseEmailServices());
        $this->assertSame('Test One (no email address)', $first->adminLabel());
    }

    public function test_admins_need_an_email_address(): void
    {
        $this->expectException(\DomainException::class);

        User::factory()->admin()->create(['email' => null]);
    }

    public function test_mails_to_persons_without_an_address_are_skipped(): void
    {
        Event::fake([NotificationSent::class]);
        $service = Service::factory()->create(['requires_email' => false]);
        $listed = $this->listed();
        $account = ServiceAccount::factory()->create(['user_id' => $listed->id, 'service_id' => $service->id, 'status' => AccountStatus::Active]);
        $withEmail = User::factory()->create(['email' => 'mail@example.test']);

        $listed->notify(new AccessGranted($account));
        Event::assertNotDispatched(NotificationSent::class);

        $withEmail->notify(new AccessGranted($account));
        Event::assertDispatched(NotificationSent::class, fn (NotificationSent $event): bool => $event->notifiable->is($withEmail) && $event->channel === 'mail');
        $this->assertNull($listed->routeNotificationForMail());
    }

    public function test_admin_mails_about_a_person_without_an_address_do_not_crash(): void
    {
        $service = Service::factory()->create(['name' => 'Manual Service', 'requires_email' => false]);
        $account = ServiceAccount::factory()->create(['user_id' => $this->listed()->id, 'service_id' => $service->id, 'status' => AccountStatus::Active]);
        $admin = User::factory()->admin()->create();

        $mail = (new ManualSetupNeeded($account))->toMail($admin);

        $this->assertStringContainsString('Test Listed (no email address)', implode(' ', $mail->introLines));
    }

    public function test_invoices_of_persons_without_an_address_are_not_mailed(): void
    {
        $invoice = Invoice::factory()->create(['user_id' => $this->listed()->id]);

        $this->assertFalse(app(Billing::class)->send($invoice));
        $this->assertNull($invoice->fresh()?->sent_at);
        $this->assertNull($invoice->recipient['email']);
    }

    public function test_reported_users_without_an_address_are_never_matched_by_email(): void
    {
        $service = Service::factory()->create();
        $this->listed();
        $reported = ServiceUser::query()->create(['service_id' => $service->id, 'external_id' => '7', 'email' => null, 'name' => 'Test Emby', 'synced_at' => now()]);

        $this->assertNull($reported->linkedUser());
        $this->assertNull(ServiceUser::query()->withMatchedUser()->findOrFail($reported->id)->matched_user_id);
        $this->assertSame(0, ServiceUser::query()->matched()->count());
        $this->assertSame('Test Emby', $reported->label());
    }

    public function test_the_import_creates_one_listed_person_per_reported_user_without_an_address(): void
    {
        $service = Service::factory()->create();
        $named = ServiceUser::query()->create(['service_id' => $service->id, 'external_id' => '7', 'email' => null, 'name' => 'Test Emby', 'synced_at' => now()]);
        $unnamed = ServiceUser::query()->create(['service_id' => $service->id, 'external_id' => 'emby-8', 'email' => null, 'name' => null, 'synced_at' => now()]);

        $dry = app(PersonRegister::class)->import([$named, $unnamed], dryRun: true);
        $this->assertSame(['created' => 2, 'assigned' => 0, 'skipped' => 0], $dry->counts());
        $this->assertSame(0, User::query()->count());

        $result = app(PersonRegister::class)->import(ServiceUser::query()->orderBy('id')->get());

        $this->assertSame(['created' => 2, 'assigned' => 0, 'skipped' => 0], $result->counts());
        $this->assertSame(['Test Emby', 'emby-8'], User::query()->orderBy('id')->pluck('name')->all());
        $this->assertSame(0, User::query()->whereNotNull('email')->count());
        $this->assertSame(2, ServiceUser::query()->whereNotNull('user_id')->count());
    }

    public function test_quitto_finds_persons_without_an_address_only_by_the_external_reference(): void
    {
        $this->enableQuitto();
        $listed = $this->listed();

        $this->assertSame([], app(QuittoCustomers::class)->candidates($listed));
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'external_ref=') && ! str_contains($request->url(), 'email='));
    }

    public function test_admins_create_a_person_without_an_email_address_in_the_panel(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(CreateUser::class)
            ->fillForm(['first_name' => 'Test', 'last_name' => 'Listed', 'email' => null, 'is_admin' => false])
            ->call('create')
            ->assertHasNoFormErrors();

        $person = User::query()->where('name', 'Test Listed')->firstOrFail();
        $this->assertNull($person->email);
        $this->assertNull($person->oidc_sub);

        Livewire::test(CreateUser::class)
            ->fillForm(['first_name' => 'Test', 'last_name' => 'Admin Two', 'email' => null, 'is_admin' => true])
            ->call('create')
            ->assertHasFormErrors(['email' => 'required']);

        Livewire::test(EditUser::class, ['record' => $person->getRouteKey()])
            ->fillForm(['is_admin' => true])
            ->call('save')
            ->assertHasFormErrors(['is_admin']);
        $this->assertFalse($person->fresh()?->is_admin);

        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$person])
            ->assertSee('no email address');
    }
}
