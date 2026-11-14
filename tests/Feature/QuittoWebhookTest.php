<?php

namespace Tests\Feature;

use App\Enums\QuittoInvoiceState;
use App\Models\QuittoInvoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\FakesQuitto;
use Tests\TestCase;

class QuittoWebhookTest extends TestCase
{
    use FakesQuitto, RefreshDatabase;

    private User $anna;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->enableQuitto();
        $this->anna = User::factory()->create();
        $this->anna->forceFill(['quitto_customer_id' => 42])->save();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return TestResponse<Response>
     */
    private function deliver(string $event, array $data, string $deliveryId = '9b2f6c1e-3f0a-4d8e-a3a5-0f8b1c2d3e4f', ?int $timestamp = null, ?string $secret = null): TestResponse
    {
        $body = (string) json_encode(['id' => $deliveryId, 'event' => $event, 'created_at' => now()->toIso8601String(), 'data' => $data]);

        return $this->call('POST', '/api/quitto/webhook', [], [], [], $this->transformHeadersToServerVars($this->quittoWebhookHeaders($body, $event, $deliveryId, $timestamp, $secret)), $body);
    }

    public function test_a_signed_event_stores_the_invoice(): void
    {
        $this->deliver('invoice.sent', $this->quittoInvoice(87, 42))->assertOk()->assertJson(['status' => 'processed']);

        $invoice = QuittoInvoice::query()->sole();
        $this->assertSame(87, $invoice->quitto_id);
        $this->assertSame($this->anna->id, $invoice->user_id);
        $this->assertSame('1087', $invoice->number);
        $this->assertSame(108100, $invoice->total_cents);
        $this->assertSame(QuittoInvoiceState::Open, $invoice->state());
        $this->assertSame(['vat_rate' => '8.10', 'vat_amount' => '81.00'], $invoice->payload);
        $this->assertDatabaseHas('quitto_webhook_deliveries', ['delivery_id' => '9b2f6c1e-3f0a-4d8e-a3a5-0f8b1c2d3e4f', 'result' => 'processed']);
    }

    public function test_a_wrong_signature_is_rejected(): void
    {
        $this->deliver('invoice.sent', $this->quittoInvoice(87, 42), secret: 'whsec_wrong')->assertStatus(400);

        $this->assertDatabaseCount('quitto_invoices', 0);
        $this->assertDatabaseCount('quitto_webhook_deliveries', 0);
    }

    public function test_a_changed_body_is_rejected(): void
    {
        $body = (string) json_encode(['id' => 'd-1', 'event' => 'invoice.paid', 'data' => $this->quittoInvoice(87, 42)]);
        $headers = $this->quittoWebhookHeaders($body, 'invoice.paid', 'd-1');
        $tampered = str_replace('1081.00', '1.00', $body);

        $this->call('POST', '/api/quitto/webhook', [], [], [], $this->transformHeadersToServerVars($headers), $tampered)->assertStatus(400);
        $this->assertDatabaseCount('quitto_invoices', 0);
    }

    public function test_old_and_future_timestamps_are_rejected(): void
    {
        $this->deliver('invoice.sent', $this->quittoInvoice(87, 42), timestamp: now()->subMinutes(6)->getTimestamp())->assertStatus(400);
        $this->deliver('invoice.sent', $this->quittoInvoice(87, 42), timestamp: now()->addMinutes(6)->getTimestamp())->assertStatus(400);
        $this->deliver('invoice.sent', $this->quittoInvoice(87, 42), timestamp: now()->subMinutes(4)->getTimestamp())->assertOk();
    }

    public function test_missing_headers_are_rejected(): void
    {
        $this->postJson('/api/quitto/webhook', ['id' => 'd-1', 'event' => 'ping'])->assertStatus(400);
    }

    public function test_a_replayed_delivery_is_not_processed_again(): void
    {
        $this->deliver('invoice.sent', $this->quittoInvoice(87, 42), 'delivery-1')->assertOk();
        QuittoInvoice::query()->update(['title' => 'Changed here']);

        $this->deliver('invoice.sent', $this->quittoInvoice(87, 42), 'delivery-1')->assertOk()->assertJson(['status' => 'duplicate']);

        $this->assertSame('Changed here', QuittoInvoice::query()->sole()->title);
        $this->assertDatabaseCount('quitto_webhook_deliveries', 1);
    }

    public function test_paid_and_reverted_events_update_the_invoice_but_older_ones_do_not(): void
    {
        $this->deliver('invoice.sent', $this->quittoInvoice(87, 42), 'd-1')->assertOk();

        $paid = $this->quittoInvoice(87, 42, ['status' => 'paid', 'paid_at' => now()->utc()->toIso8601String(), 'updated_at' => now()->subMinute()->utc()->toIso8601String()]);
        $this->deliver('invoice.paid', $paid, 'd-2')->assertOk();
        $this->assertSame(QuittoInvoiceState::Paid, QuittoInvoice::query()->sole()->state());

        // A retry of the older sent event arrives late: ignored.
        $this->deliver('invoice.sent', $this->quittoInvoice(87, 42), 'd-3')->assertOk();
        $this->assertDatabaseHas('quitto_invoices', ['quitto_id' => 87, 'status' => 'paid']);

        $reverted = $this->quittoInvoice(87, 42, ['status' => 'sent', 'due_at' => now()->subDays(3)->utc()->toIso8601String(), 'updated_at' => now()->utc()->toIso8601String()]);
        $this->deliver('invoice.updated', $reverted, 'd-4')->assertOk();
        $this->assertSame(QuittoInvoiceState::Overdue, QuittoInvoice::query()->sole()->state());
    }

    public function test_invoices_of_unknown_customers_are_accepted_and_ignored(): void
    {
        $this->deliver('invoice.sent', $this->quittoInvoice(88, 999))->assertStatus(202)->assertJson(['status' => 'ignored']);

        $this->assertDatabaseCount('quitto_invoices', 0);
        $this->assertDatabaseHas('quitto_webhook_deliveries', ['result' => 'ignored', 'quitto_invoice_id' => 88]);
    }

    public function test_ping_is_answered(): void
    {
        $this->deliver('ping', [])->assertOk()->assertJson(['status' => 'ok']);
    }

    public function test_the_webhook_does_not_exist_without_quitto_or_a_secret(): void
    {
        config(['quitto.webhook_secret' => '']);
        $this->deliver('ping', [])->assertNotFound();

        $this->enableQuitto();
        config(['quitto.enabled' => false]);
        $this->deliver('ping', [])->assertNotFound();
    }

    public function test_the_webhook_is_rate_limited(): void
    {
        for ($i = 0; $i < 120; $i++) {
            $this->postJson('/api/quitto/webhook', [])->assertStatus(400);
        }

        $this->postJson('/api/quitto/webhook', [])->assertStatus(429);
    }
}
