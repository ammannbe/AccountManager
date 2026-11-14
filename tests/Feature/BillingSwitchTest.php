<?php

namespace Tests\Feature;

use App\Billing\Billing;
use App\Billing\BillingConfig;
use App\Enums\InvoiceStatus;
use App\Enums\PlanInterval;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Plans\Pages\EditPlan;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\RelationManagers\InvoicesRelationManager;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Service;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\InvoiceIssued;
use App\Notifications\InvoiceReminder;
use App\Notifications\InvoicesOverdue;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\PendingCommand;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * BILLING_ENABLED: off hides everything invoice related, plans and entitlements keep working.
 */
class BillingSwitchTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $anna;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Notification::fake();
        Storage::fake('local');
        Filament::setCurrentPanel('admin');
        $this->admin = User::factory()->admin()->create();
        $this->anna = User::factory()->create(['billing_postal_code' => '3000', 'billing_city' => 'Bern', 'billing_country' => 'CH']);

        config([
            'billing.creditor.name' => 'Narrenhaus GmbH',
            'billing.creditor.street' => 'Bahnhofstrasse 1',
            'billing.creditor.postal_code' => '8001',
            'billing.creditor.city' => 'Zürich',
            'billing.creditor.country' => 'CH',
            'billing.creditor.iban' => 'CH9300762011623852957',
        ]);
    }

    private function switchOff(): void
    {
        config(['billing.enabled' => false]);
    }

    private function billingCommand(): PendingCommand
    {
        $command = $this->artisan('billing:run');
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }

    private function subscribe(): Subscription
    {
        $plan = Plan::factory()->for(Service::factory())->create(['price_cents' => 1200, 'interval' => PlanInterval::Month]);

        return Subscription::factory()->for($this->anna)->for($plan)->create(['starts_at' => now()]);
    }

    public function test_the_switch_turns_billing_off_regardless_of_the_iban(): void
    {
        $config = app(BillingConfig::class);
        $this->assertTrue($config->available());
        $this->assertTrue($config->enabled());

        $this->switchOff();

        $this->assertFalse($config->available());
        $this->assertFalse($config->enabled());
        $this->assertSame(['BILLING_ENABLED is false.'], $config->errors());
    }

    public function test_the_run_does_nothing_when_switched_off(): void
    {
        $this->switchOff();
        $this->subscribe();
        $overdue = Invoice::factory()->for($this->anna)->create(['due_at' => now()->subDays(20)]);

        $this->billingCommand()->expectsOutputToContain('BILLING_ENABLED=false')->assertSuccessful();
        $run = app(Billing::class)->run();

        $this->assertSame([0, 0, 0, 0], [$run->created, $run->issued, $run->overdue, $run->reminded]);
        $this->assertSame(1, Invoice::query()->count());
        $this->assertSame(InvoiceStatus::Open, $overdue->fresh()?->status);
        Notification::assertNotSentTo($this->admin, InvoicesOverdue::class);
        Notification::assertNotSentTo($this->anna, InvoiceReminder::class);
        Notification::assertNotSentTo($this->anna, InvoiceIssued::class);
    }

    public function test_the_run_bills_when_switched_on(): void
    {
        $this->subscribe();

        $this->billingCommand()->expectsOutputToContain('Created 1 invoice(s)')->assertSuccessful();

        Notification::assertSentTo($this->anna, InvoiceIssued::class);
    }

    public function test_the_portal_hides_invoices_and_the_billing_address_when_switched_off(): void
    {
        $invoice = Invoice::factory()->for($this->anna)->create();

        $this->actingAs($this->anna)->get(route('portal'))->assertOk()->assertSee(route('invoices.index'));
        $this->actingAs($this->anna)->get(route('profile'))->assertOk()->assertSee(route('profile.billing'));
        $this->actingAs($this->anna)->get(route('invoices.index'))->assertOk();

        $this->switchOff();

        // Hidden even though the user has invoices and an address.
        $this->actingAs($this->anna)->get(route('portal'))->assertOk()->assertDontSee(route('invoices.index'));
        $this->actingAs($this->anna)->get(route('profile'))->assertOk()->assertDontSee(route('profile.billing'));
        $this->actingAs($this->anna)->get(route('invoices.index'))->assertNotFound();
        $this->actingAs($this->anna)->get(route('invoices.pdf', $invoice))->assertNotFound();
        $this->actingAs($this->anna)->put(route('profile.billing'), ['billing_postal_code' => '8000', 'billing_city' => 'Zürich', 'billing_country' => 'CH'])->assertNotFound();
        $this->assertSame('Bern', $this->anna->fresh()?->billing_city);
    }

    public function test_the_panel_hides_invoices_when_switched_off(): void
    {
        $invoice = Invoice::factory()->for($this->anna)->create();
        $this->actingAs($this->admin);

        $this->assertTrue(InvoiceResource::canAccess());
        $this->assertTrue(InvoicesRelationManager::canViewForRecord($this->anna, EditUser::class));
        $this->get('/admin/users/'.$this->anna->id.'/edit')->assertOk()->assertSee('Billing address');

        $this->switchOff();

        $this->assertFalse(InvoiceResource::canAccess());
        $this->assertFalse(InvoicesRelationManager::canViewForRecord($this->anna, EditUser::class));
        $this->get('/admin/invoices')->assertForbidden();
        $this->get("/admin/invoices/{$invoice->id}")->assertForbidden();
        $this->get('/admin/users/'.$this->anna->id.'/edit')->assertOk()->assertDontSee('Billing address');

        // Saving the user keeps the hidden address.
        Livewire::test(EditUser::class, ['record' => $this->anna->getRouteKey()])
            ->fillForm(['name' => 'Anna Neu'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(['Anna Neu', 'Bern'], [$this->anna->fresh()?->name, $this->anna->fresh()?->billing_city]);
    }

    public function test_the_navigation_has_no_invoices_when_switched_off(): void
    {
        // The panel registers its navigation once per request (the first one in a test).
        $this->switchOff();

        $this->actingAs($this->admin)->get('/admin')->assertOk()->assertDontSee('/admin/invoices');
    }

    public function test_the_navigation_has_invoices_when_switched_on(): void
    {
        $this->actingAs($this->admin)->get('/admin')->assertOk()->assertSee('/admin/invoices');
    }

    public function test_plans_keep_their_prices_with_the_section_hidden(): void
    {
        $plan = Plan::factory()->for(Service::factory())->create(['name' => 'KI', 'price_cents' => 1200, 'currency' => 'CHF', 'interval' => PlanInterval::Month]);
        $this->actingAs($this->admin);

        $this->get("/admin/plans/{$plan->id}/edit")->assertOk()->assertSee('Price in cents');

        $this->switchOff();

        $this->get("/admin/plans/{$plan->id}/edit")->assertOk()->assertDontSee('Price in cents')->assertDontSee('billed in advance');

        Livewire::test(EditPlan::class, ['record' => $plan->getRouteKey()])
            ->fillForm(['name' => 'KI Plus'])
            ->call('save')
            ->assertHasNoFormErrors();

        $plan->refresh();
        $this->assertSame(['KI Plus', 1200, 'CHF', PlanInterval::Month], [$plan->name, $plan->price_cents, $plan->currency, $plan->interval]);
    }
}
