<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\QuittoInvoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\FakesQuitto;
use Tests\TestCase;

class QuittoPortalTest extends TestCase
{
    use FakesQuitto, RefreshDatabase;

    private User $anna;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Storage::fake('local');
        $this->enableQuitto();
        config(['billing.enabled' => false]);
        $this->anna = User::factory()->create();
        $this->anna->forceFill(['quitto_customer_id' => 42])->save();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function invoice(array $attributes = []): QuittoInvoice
    {
        return QuittoInvoice::factory()->create(['user_id' => $this->anna->id, 'quitto_customer_id' => 42, ...$attributes]);
    }

    public function test_linked_users_see_their_quitto_invoices_with_billing_switched_off(): void
    {
        $open = $this->invoice(['number' => '1042', 'title' => 'Website maintenance', 'total_cents' => 108100]);
        $overdue = $this->invoice(['number' => '1043', 'due_at' => now()->subDays(3), 'sent_at' => now()->subDays(33)]);
        $paid = $this->invoice(['number' => '1044', 'status' => QuittoInvoice::STATUS_PAID, 'paid_at' => now()->subDay()]);
        $this->invoice(['number' => '1045', 'status' => QuittoInvoice::STATUS_CREATED, 'sent_at' => null]);

        $this->actingAs($this->anna)->get('/')->assertOk()->assertSee(route('invoices.index'));

        $this->get('/invoices')
            ->assertOk()
            ->assertSee('Invoice 1042')
            ->assertSee('Website maintenance')
            ->assertSee("CHF 1'081.00")
            ->assertSee('Overdue')
            ->assertSee('Paid')
            ->assertSee(route('invoices.quitto.pdf', $open))
            ->assertSee(route('invoices.quitto.pdf', $overdue))
            ->assertSee(route('invoices.quitto.pdf', $paid))
            ->assertDontSee('Invoice 1045')
            ->assertDontSee('The billing address is in your profile.');
    }

    public function test_unlinked_users_and_quitto_off_hide_the_tab(): void
    {
        $other = User::factory()->create();
        $this->actingAs($other)->get('/')->assertOk()->assertDontSee(route('invoices.index'));
        $this->get('/invoices')->assertNotFound();

        config(['quitto.enabled' => false]);
        $this->actingAs($this->anna)->get('/')->assertOk()->assertDontSee(route('invoices.index'));
        $this->get('/invoices')->assertNotFound();
    }

    public function test_both_sections_with_own_billing_and_quitto(): void
    {
        config(['billing.enabled' => true]);
        $own = Invoice::factory()->for($this->anna)->create();
        $this->invoice(['number' => '1042']);

        $this->actingAs($this->anna)->get('/invoices')
            ->assertOk()
            ->assertSee('Invoices for plans')
            ->assertSee("Invoice {$own->number}")
            ->assertSee('Further invoices')
            ->assertSee('Invoice 1042');
    }

    public function test_the_pdf_is_proxied_without_exposing_the_token(): void
    {
        $invoice = $this->invoice(['quitto_id' => 87, 'number' => '1042']);
        Http::fake([self::QUITTO_URL.'/api/v1/invoices/87/pdf' => Http::response('%PDF-1.7 quitto', 200, ['Content-Type' => 'application/pdf'])]);

        $response = $this->actingAs($this->anna)->get(route('invoices.quitto.pdf', $invoice));

        $response->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertDownload('invoice-1042.pdf');
        $this->assertSame('%PDF-1.7 quitto', $response->streamedContent());
        $this->assertStringNotContainsString('quitto_test_token', (string) json_encode($response->headers->all()));
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer 12|quitto_test_token'));
    }

    public function test_other_users_drafts_and_unlinked_users_get_404(): void
    {
        $invoice = $this->invoice(['quitto_id' => 87]);
        $draft = $this->invoice(['quitto_id' => 88, 'status' => QuittoInvoice::STATUS_CREATED]);
        $ben = User::factory()->create();
        $ben->forceFill(['quitto_customer_id' => 43])->save();

        $this->actingAs($ben)->get(route('invoices.quitto.pdf', $invoice))->assertNotFound();
        $this->actingAs($this->anna)->get(route('invoices.quitto.pdf', $draft))->assertNotFound();
        $this->get('/invoices/quitto/999999/pdf')->assertNotFound();

        // Linked to another customer meanwhile: the old copy is not served.
        $this->anna->forceFill(['quitto_customer_id' => 44])->save();
        $this->actingAs($this->anna)->get(route('invoices.quitto.pdf', $invoice))->assertNotFound();

        config(['quitto.enabled' => false]);
        $this->anna->forceFill(['quitto_customer_id' => 42])->save();
        $this->actingAs($this->anna)->get(route('invoices.quitto.pdf', $invoice))->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_guests_are_sent_to_the_login(): void
    {
        $invoice = $this->invoice();

        $this->get(route('invoices.quitto.pdf', $invoice))->assertRedirect(route('login'));
    }

    public function test_quitto_failures_lead_back_with_a_message(): void
    {
        $invoice = $this->invoice(['quitto_id' => 87]);
        Http::fake([self::QUITTO_URL.'/api/v1/invoices/87/pdf' => Http::response('', 500)]);

        $this->actingAs($this->anna)->get(route('invoices.quitto.pdf', $invoice))
            ->assertRedirect(route('invoices.index'))
            ->assertSessionHasErrors('pdf');
    }

    public function test_an_invoice_quitto_no_longer_has_answers_404(): void
    {
        $invoice = $this->invoice(['quitto_id' => 87]);
        Http::fake([self::QUITTO_URL.'/api/v1/invoices/87/pdf' => Http::response(['message' => 'Not found.'], 404)]);

        $this->actingAs($this->anna)->get(route('invoices.quitto.pdf', $invoice))->assertNotFound();
    }
}
