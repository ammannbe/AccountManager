<?php

namespace Tests\Feature;

use App\Models\QuittoInvoice;
use App\Models\User;
use App\Quitto\QuittoSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\PendingCommand;
use Tests\Concerns\FakesQuitto;
use Tests\TestCase;

class QuittoSyncTest extends TestCase
{
    use FakesQuitto, RefreshDatabase;

    private User $anna;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->enableQuitto();
        $this->anna = User::factory()->create(['email' => 'anna@example.com']);
        $this->anna->forceFill(['quitto_customer_id' => 42])->save();
    }

    private function command(string $command): PendingCommand
    {
        $pending = $this->artisan($command);
        $this->assertInstanceOf(PendingCommand::class, $pending);

        return $pending;
    }

    public function test_a_full_run_loads_everything_of_the_linked_customers_and_removes_stale_copies(): void
    {
        $stale = QuittoInvoice::factory()->create(['user_id' => $this->anna->id, 'quitto_customer_id' => 42, 'quitto_id' => 500]);
        Http::fake([self::QUITTO_URL.'/api/v1/invoices*' => Http::response($this->quittoPage([
            $this->quittoInvoice(1, 42),
            $this->quittoInvoice(2, 42, ['status' => 'paid', 'paid_at' => now()->utc()->toIso8601String()]),
        ]))]);

        $this->command('quitto:sync --full')->expectsOutputToContain('Full sync of 1 linked user(s): stored 2 invoice(s), removed 1.')->assertSuccessful();

        $this->assertSame([1, 2], QuittoInvoice::query()->orderBy('quitto_id')->pluck('quitto_id')->all());
        $this->assertModelMissing($stale);
        Http::assertSent(fn (Request $request): bool => $request['customer_id'] === '42' || $request['customer_id'] === 42);
        $this->assertNotNull(Cache::get(QuittoSync::CACHE_KEY));
    }

    public function test_the_first_run_is_a_full_run(): void
    {
        Http::fake([self::QUITTO_URL.'/api/v1/invoices*' => Http::response($this->quittoPage([$this->quittoInvoice(1, 42)]))]);

        $this->command('quitto:sync')->expectsOutputToContain('Full sync of 1 linked user(s): stored 1 invoice(s), removed 0.')->assertSuccessful();
    }

    public function test_later_runs_only_ask_for_changes_and_skip_unknown_customers(): void
    {
        Cache::forever(QuittoSync::CACHE_KEY, now()->subHour()->toIso8601String());
        Http::fake([self::QUITTO_URL.'/api/v1/invoices*' => Http::response($this->quittoPage([
            $this->quittoInvoice(1, 42),
            $this->quittoInvoice(3, 999),
        ]))]);

        $this->command('quitto:sync')->expectsOutputToContain('Stored 1 changed invoice(s).')->assertSuccessful();

        $this->assertSame([1], QuittoInvoice::query()->pluck('quitto_id')->all());
        Http::assertSent(fn (Request $request): bool => $request['updated_since'] === now()->subHour()->subMinutes(10)->utc()->toIso8601ZuluString()
            && ! isset($request['customer_id']));
    }

    public function test_full_runs_can_be_forced_and_failures_are_reported(): void
    {
        Cache::forever(QuittoSync::CACHE_KEY, now()->subHour()->toIso8601String());
        Http::fake([self::QUITTO_URL.'/api/v1/invoices*' => Http::response(['message' => 'Invalid ability provided.'], 403)]);

        $this->command('quitto:sync --full')->expectsOutputToContain('HTTP 403')->assertFailed();
    }

    public function test_nothing_happens_while_quitto_is_off(): void
    {
        config(['quitto.enabled' => false]);

        $this->command('quitto:sync')->expectsOutputToContain('Quitto is off')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_link_command_is_a_dry_run_unless_applied(): void
    {
        $ben = User::factory()->create(['email' => 'ben@example.com']);
        $carla = User::factory()->create(['email' => 'carla@example.com']);

        Http::fake([
            self::QUITTO_URL.'/api/v1/customers?external_ref=konto-'.$ben->id.'*' => Http::response($this->quittoPage([])),
            self::QUITTO_URL.'/api/v1/customers?email=ben%40example.com*' => Http::response($this->quittoPage([$this->quittoCustomer(7, ['email' => 'ben@example.com', 'display_name' => 'Ben'])])),
            self::QUITTO_URL.'/api/v1/customers?external_ref=konto-'.$carla->id.'*' => Http::response($this->quittoPage([])),
            self::QUITTO_URL.'/api/v1/customers?email=carla%40example.com*' => Http::response($this->quittoPage([$this->quittoCustomer(8), $this->quittoCustomer(9)])),
            self::QUITTO_URL.'/api/v1/customers/7' => Http::sequence()
                ->push(['data' => $this->quittoCustomer(7, ['email' => 'ben@example.com'])])
                ->push(['data' => $this->quittoCustomer(7, ['email' => 'ben@example.com', 'external_ref' => 'konto-'.$ben->id])]),
            self::QUITTO_URL.'/api/v1/invoices*' => Http::response($this->quittoPage([$this->quittoInvoice(70, 7)])),
        ]);

        $this->command('quitto:link')
            ->expectsOutputToContain('link ben@example.com → customer 7 Ben (by email)')
            ->expectsOutputToContain('Skipped carla@example.com: 2 customers match')
            ->expectsOutputToContain('Dry run')
            ->assertSuccessful();
        $this->assertNull($ben->fresh()?->quitto_customer_id);

        $this->command('quitto:link --apply')->expectsOutputToContain('Linked 1 user(s).')->assertSuccessful();

        $this->assertSame(7, $ben->fresh()?->quitto_customer_id);
        $this->assertNull($carla->fresh()?->quitto_customer_id);
        $this->assertSame([70], $ben->quittoInvoices()->pluck('quitto_id')->all());
        // The external reference is set on the customer that had none.
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH' && $request->url() === self::QUITTO_URL.'/api/v1/customers/7' && $request['external_ref'] === 'konto-'.$ben->id);
    }

    public function test_cents_are_parsed_without_floats(): void
    {
        $this->assertSame(123450, QuittoInvoice::cents('1234.50'));
        $this->assertSame(10000, QuittoInvoice::cents('100'));
        $this->assertSame(-1250, QuittoInvoice::cents('-12.5'));
        $this->assertSame(1, QuittoInvoice::cents('0.01'));
        $this->assertSame(0, QuittoInvoice::cents('abc'));
    }
}
