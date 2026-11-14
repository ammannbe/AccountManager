<?php

namespace Tests\Feature;

use App\Filament\Resources\QuittoInvoices\Pages\ListQuittoInvoices;
use App\Filament\Resources\QuittoInvoices\QuittoInvoiceResource;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\RelationManagers\QuittoInvoicesRelationManager;
use App\Filament\Resources\Users\UserResource;
use App\Models\QuittoInvoice;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Concerns\FakesQuitto;
use Tests\TestCase;

class QuittoAdminTest extends TestCase
{
    use FakesQuitto, RefreshDatabase;

    private User $admin;

    private User $anna;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->enableQuitto();
        $this->admin = User::factory()->admin()->create();
        $this->actingAs($this->admin);
        Filament::setCurrentPanel('admin');
        $this->anna = User::factory()->create([
            'name' => 'Anna Muster',
            'email' => 'anna@example.com',
            'billing_street' => 'Rosenweg 3',
            'billing_postal_code' => '3000',
            'billing_city' => 'Bern',
            'billing_country' => 'CH',
        ]);
    }

    private function ref(): string
    {
        return 'konto-'.$this->anna->id;
    }

    public function test_admins_link_a_user_to_the_customer_found_by_the_external_reference(): void
    {
        Http::fake([
            self::QUITTO_URL.'/api/v1/customers?external_ref=*' => Http::response($this->quittoPage([$this->quittoCustomer(42, ['external_ref' => $this->ref()])])),
            self::QUITTO_URL.'/api/v1/customers/42' => Http::response(['data' => $this->quittoCustomer(42, ['external_ref' => $this->ref()])]),
            self::QUITTO_URL.'/api/v1/invoices*' => Http::response($this->quittoPage([$this->quittoInvoice(87, 42)])),
        ]);

        Livewire::test(EditUser::class, ['record' => $this->anna->getRouteKey()])
            ->assertActionVisible('quittoLink')
            ->assertActionHidden('quittoUnlink')
            ->mountAction('quittoLink')
            ->assertMountedActionModalSee('found by the external reference')
            ->assertSchemaStateSet(['choice' => '42'])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertNotified('Linked to the Quitto customer 42.');

        $this->assertSame(42, $this->anna->fresh()?->quitto_customer_id);
        $this->assertSame([87], $this->anna->quittoInvoices()->pluck('quitto_id')->all());
        Http::assertNotSent(fn (Request $request): bool => in_array($request->method(), ['POST', 'PATCH'], true));
    }

    public function test_admins_create_a_customer_from_the_user(): void
    {
        Http::fake([
            self::QUITTO_URL.'/api/v1/customers?*' => Http::response($this->quittoPage([])),
            self::QUITTO_URL.'/api/v1/customers' => Http::response(['data' => $this->quittoCustomer(43, ['external_ref' => $this->ref()])], 201),
            self::QUITTO_URL.'/api/v1/invoices*' => Http::response($this->quittoPage([])),
        ]);

        Livewire::test(EditUser::class, ['record' => $this->anna->getRouteKey()])
            ->callAction('quittoLink', ['choice' => 'new'])
            ->assertHasNoFormErrors()
            ->assertNotified('Linked to the Quitto customer 43.');

        $this->assertSame(43, $this->anna->fresh()?->quitto_customer_id);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->data() === [
                'contact_name' => 'Anna Muster',
                'name' => 'Anna Muster',
                'email' => 'anna@example.com',
                'street' => 'Rosenweg 3',
                'zip' => '3000',
                'city' => 'Bern',
                'external_ref' => $this->ref(),
            ]);
    }

    public function test_a_customer_linked_to_another_user_is_refused(): void
    {
        $ben = User::factory()->create(['email' => 'ben@example.com']);
        $ben->forceFill(['quitto_customer_id' => 42])->save();
        Http::fake([
            self::QUITTO_URL.'/api/v1/customers?*' => Http::response($this->quittoPage([])),
            self::QUITTO_URL.'/api/v1/customers/42' => Http::response(['data' => $this->quittoCustomer(42, ['external_ref' => 'other'])]),
        ]);

        Livewire::test(EditUser::class, ['record' => $this->anna->getRouteKey()])
            ->callAction('quittoLink', ['choice' => 'id', 'customer_id' => 42])
            ->assertNotified('Linking failed');

        $this->assertNull($this->anna->fresh()?->quitto_customer_id);
    }

    public function test_search_failures_still_allow_entering_an_id(): void
    {
        Http::fake([self::QUITTO_URL.'/api/v1/customers?*' => Http::response(['message' => 'Unauthenticated.'], 401)]);

        Livewire::test(EditUser::class, ['record' => $this->anna->getRouteKey()])
            ->mountAction('quittoLink')
            ->assertMountedActionModalSee('Quitto could not be searched')
            ->assertMountedActionModalDontSee('quitto_test_token');
    }

    public function test_admins_unlink_a_user_and_the_copies_are_removed(): void
    {
        $this->anna->forceFill(['quitto_customer_id' => 42])->save();
        QuittoInvoice::factory()->create(['user_id' => $this->anna->id, 'quitto_customer_id' => 42]);

        Livewire::test(EditUser::class, ['record' => $this->anna->getRouteKey()])
            ->assertActionHidden('quittoLink')
            ->callAction('quittoUnlink')
            ->assertNotified('Unlinked from Quitto.');

        $this->assertNull($this->anna->fresh()?->quitto_customer_id);
        $this->assertDatabaseCount('quitto_invoices', 0);
        Http::assertNothingSent();
    }

    public function test_the_user_page_shows_the_quitto_invoices_with_the_open_amount(): void
    {
        $this->anna->forceFill(['quitto_customer_id' => 42])->save();
        $open = QuittoInvoice::factory()->create(['user_id' => $this->anna->id, 'quitto_customer_id' => 42, 'total_cents' => 108100]);
        $overdue = QuittoInvoice::factory()->overdue()->create(['user_id' => $this->anna->id, 'quitto_customer_id' => 42, 'total_cents' => 5000]);
        $paid = QuittoInvoice::factory()->paid()->create(['user_id' => $this->anna->id, 'quitto_customer_id' => 42]);

        $this->get(UserResource::getUrl('edit', ['record' => $this->anna]))->assertOk()->assertSee('Quitto invoices');

        Livewire::test(QuittoInvoicesRelationManager::class, ['ownerRecord' => $this->anna, 'pageClass' => EditUser::class])
            ->assertOk()
            ->assertCanSeeTableRecords([$open, $overdue, $paid])
            ->assertSee("open: CHF 1'131.00")
            ->assertSee('1 overdue');

        $this->assertSame('1 overdue', QuittoInvoicesRelationManager::getBadge($this->anna, EditUser::class));
    }

    public function test_admins_download_the_pdf_through_the_account_portal(): void
    {
        $this->anna->forceFill(['quitto_customer_id' => 42])->save();
        $invoice = QuittoInvoice::factory()->create(['user_id' => $this->anna->id, 'quitto_customer_id' => 42, 'quitto_id' => 87, 'number' => '1087']);
        Http::fake([self::QUITTO_URL.'/api/v1/invoices/87/pdf' => Http::response('%PDF-1.7', 200, ['Content-Type' => 'application/pdf'])]);

        Livewire::test(QuittoInvoicesRelationManager::class, ['ownerRecord' => $this->anna, 'pageClass' => EditUser::class])
            ->callAction(TestAction::make('pdf')->table($invoice))
            ->assertFileDownloaded('invoice-1087.pdf');
    }

    public function test_the_list_opens_with_the_unpaid_invoices_and_leads_to_the_suspend_actions(): void
    {
        $this->anna->forceFill(['quitto_customer_id' => 42])->save();
        $open = QuittoInvoice::factory()->create(['user_id' => $this->anna->id, 'quitto_customer_id' => 42]);
        $overdue = QuittoInvoice::factory()->overdue()->create(['user_id' => $this->anna->id, 'quitto_customer_id' => 42]);
        $paid = QuittoInvoice::factory()->paid()->create(['user_id' => $this->anna->id, 'quitto_customer_id' => 42]);
        $draft = QuittoInvoice::factory()->draft()->create(['user_id' => $this->anna->id, 'quitto_customer_id' => 42]);

        $this->get(QuittoInvoiceResource::getUrl('index'))->assertOk();

        Livewire::test(ListQuittoInvoices::class)
            ->assertCanSeeTableRecords([$open, $overdue])
            ->assertCanNotSeeTableRecords([$paid, $draft])
            ->filterTable('state', 'overdue')
            ->assertCanSeeTableRecords([$overdue])
            ->assertCanNotSeeTableRecords([$open, $paid])
            ->assertActionHasLabel(TestAction::make('user')->table($overdue), 'Suspend plan or access')
            ->assertActionHasUrl(TestAction::make('user')->table($overdue), UserResource::getUrl('edit', ['record' => $this->anna]))
            ->filterTable('state', 'paid')
            ->assertCanSeeTableRecords([$paid])
            ->assertCanNotSeeTableRecords([$open, $overdue]);

        $this->assertSame('1', QuittoInvoiceResource::getNavigationBadge());
    }

    public function test_everything_is_hidden_while_quitto_is_off(): void
    {
        config(['quitto.enabled' => false]);
        $this->anna->forceFill(['quitto_customer_id' => 42])->save();
        QuittoInvoice::factory()->create(['user_id' => $this->anna->id, 'quitto_customer_id' => 42]);

        $this->get(QuittoInvoiceResource::getUrl('index'))->assertForbidden();
        $this->assertFalse(QuittoInvoicesRelationManager::canViewForRecord($this->anna, EditUser::class));

        Livewire::test(EditUser::class, ['record' => $this->anna->getRouteKey()])
            ->assertActionHidden('quittoLink')
            ->assertActionHidden('quittoUnlink')
            ->assertActionHidden('quittoSync');
    }

    public function test_only_admins_see_the_list(): void
    {
        $this->actingAs($this->anna)->get(QuittoInvoiceResource::getUrl('index'))->assertForbidden();
    }
}
