<?php

namespace Tests\Feature;

use App\Quitto\QuittoClient;
use App\Quitto\QuittoException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Concerns\FakesQuitto;
use Tests\TestCase;

class QuittoClientTest extends TestCase
{
    use FakesQuitto;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enableQuitto();
        Sleep::fake();
    }

    private function client(): QuittoClient
    {
        return app(QuittoClient::class);
    }

    public function test_it_sends_the_token_and_reads_customers_with_filters(): void
    {
        Http::fake([self::QUITTO_URL.'/api/v1/customers*' => Http::response($this->quittoPage([$this->quittoCustomer(42, ['external_ref' => 'konto-7'])]))]);

        $customers = $this->client()->customers(['external_ref' => 'konto-7']);

        $this->assertSame(42, $customers[0]['id']);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer 12|quitto_test_token')
            && $request->hasHeader('Accept', 'application/json')
            && str_starts_with($request->url(), self::QUITTO_URL.'/api/v1/customers?')
            && $request['external_ref'] === 'konto-7');
    }

    public function test_invoices_are_read_over_all_pages(): void
    {
        Http::fake([
            self::QUITTO_URL.'/api/v1/invoices?*&page=1' => Http::response($this->quittoPage([$this->quittoInvoice(1, 42)], 1, 2)),
            self::QUITTO_URL.'/api/v1/invoices?*&page=2' => Http::response($this->quittoPage([$this->quittoInvoice(2, 42)], 2, 2)),
        ]);

        $invoices = $this->client()->invoices(['customer_id' => 42]);

        $this->assertSame([1, 2], array_column($invoices, 'id'));
        Http::assertSentCount(2);
    }

    public function test_missing_records_are_null_and_errors_never_contain_the_token(): void
    {
        Http::fake([
            self::QUITTO_URL.'/api/v1/invoices/5' => Http::response(['message' => 'Not found.'], 404),
            self::QUITTO_URL.'/api/v1/customers/5' => Http::response(['message' => 'Unauthenticated.'], 401),
        ]);

        $this->assertNull($this->client()->invoice(5));

        try {
            $this->client()->customer(5);
            $this->fail('No exception.');
        } catch (QuittoException $exception) {
            $this->assertSame(401, $exception->status);
            $this->assertStringContainsString('Unauthenticated.', $exception->getMessage());
            $this->assertStringNotContainsString('quitto_test_token', $exception->getMessage());
        }
    }

    public function test_reading_is_retried_on_rate_limits_and_server_errors(): void
    {
        Http::fake([
            self::QUITTO_URL.'/api/v1/invoices/9' => Http::sequence()
                ->push(['message' => 'Too Many Attempts.'], 429, ['Retry-After' => '30'])
                ->push(['message' => 'Server Error'], 503)
                ->push(['data' => $this->quittoInvoice(9, 42)]),
        ]);

        $this->assertSame(9, $this->client()->invoice(9)['id'] ?? null);
        Http::assertSentCount(3);
        // Retry-After is capped at 10 seconds.
        Sleep::assertSlept(fn ($duration): bool => (int) $duration->totalMilliseconds === 10_000, 1);
    }

    public function test_creating_is_not_retried_and_reports_validation_errors(): void
    {
        Http::fake([self::QUITTO_URL.'/api/v1/customers' => Http::response([
            'message' => 'The external ref has already been taken.',
            'errors' => ['external_ref' => ['The external ref has already been taken.']],
        ], 422)]);

        try {
            $this->client()->createCustomer(['contact_name' => 'Anna', 'name' => 'Anna', 'external_ref' => 'konto-1']);
            $this->fail('No exception.');
        } catch (QuittoException $exception) {
            $this->assertSame(422, $exception->status);
            $this->assertSame(['external_ref' => ['The external ref has already been taken.']], $exception->errors);
        }

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && $request['external_ref'] === 'konto-1');
    }

    public function test_server_errors_on_writes_are_not_retried(): void
    {
        Http::fake([self::QUITTO_URL.'/api/v1/customers/3' => Http::response(['message' => 'Server Error'], 500)]);

        $this->expectException(QuittoException::class);

        try {
            $this->client()->updateCustomer(3, ['external_ref' => 'konto-1']);
        } finally {
            Http::assertSentCount(1);
        }
    }

    public function test_the_pdf_is_streamed(): void
    {
        Http::fake([self::QUITTO_URL.'/api/v1/invoices/9/pdf' => Http::response('%PDF-1.7 test', 200, ['Content-Type' => 'application/pdf'])]);

        $this->assertSame('%PDF-1.7 test', $this->client()->pdf(9)?->getContents());
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Accept', 'application/pdf'));
    }
}
