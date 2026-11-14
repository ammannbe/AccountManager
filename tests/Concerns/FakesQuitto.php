<?php

namespace Tests\Concerns;

/**
 * Configuration and API objects for tests of the Quitto integration (never calls Quitto).
 */
trait FakesQuitto
{
    protected const QUITTO_URL = 'https://quitto.test';

    protected const QUITTO_SECRET = 'whsec_test_secret';

    protected function enableQuitto(): void
    {
        config([
            'quitto.enabled' => true,
            'quitto.url' => self::QUITTO_URL,
            'quitto.token' => '12|quitto_test_token',
            'quitto.webhook_secret' => self::QUITTO_SECRET,
            'quitto.external_ref_prefix' => 'konto-',
        ]);
    }

    /**
     * An invoice object as the API returns it (docs: GET /invoices/{id}).
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function quittoInvoice(int $id, int $customerId, array $overrides = []): array
    {
        return [
            'id' => $id,
            'number' => 1000 + $id,
            'title' => 'Website maintenance',
            'status' => 'sent',
            'currency' => 'CHF',
            'total' => '1081.00',
            'total_chf' => '1081.00',
            'vat' => ['rate' => '8.10', 'amount' => '81.00'],
            'qr_reference' => null,
            'customer' => ['id' => $customerId, 'external_ref' => null, 'display_name' => 'Anna Muster', 'email' => 'anna@example.com'],
            'project_id' => null,
            'positions' => [['title' => 'Maintenance', 'quantity' => 10, 'unit' => 'h', 'unit_price' => '100.00', 'discount_type' => null, 'discount_value' => null, 'total' => '1000.00']],
            'sent_at' => now()->subDays(5)->utc()->toIso8601String(),
            'reminded_at' => null,
            'due_at' => now()->addDays(25)->startOfDay()->utc()->toIso8601String(),
            'paid_at' => null,
            'created_at' => now()->subDays(6)->utc()->toIso8601String(),
            'updated_at' => now()->subDays(5)->utc()->toIso8601String(),
            'pdf_url' => self::QUITTO_URL."/api/v1/invoices/{$id}/pdf",
            ...$overrides,
        ];
    }

    /**
     * A customer object as the API returns it.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function quittoCustomer(int $id, array $overrides = []): array
    {
        return [
            'id' => $id,
            'external_ref' => null,
            'display_name' => 'Anna Muster',
            'contact_name' => 'Anna Muster',
            'email' => 'anna@example.com',
            'phone' => null,
            'company' => null,
            'name' => 'Anna Muster',
            'street' => null,
            'extra_line_1' => null,
            'zip' => null,
            'city' => null,
            'invoice_address' => null,
            'currency' => 'CHF',
            'notes' => null,
            'archived' => false,
            'created_at' => now()->utc()->toIso8601String(),
            'updated_at' => now()->utc()->toIso8601String(),
            ...$overrides,
        ];
    }

    /**
     * A paginated list answer.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    protected function quittoPage(array $items, int $page = 1, int $lastPage = 1): array
    {
        return ['data' => $items, 'links' => [], 'meta' => ['current_page' => $page, 'last_page' => $lastPage, 'per_page' => 100, 'total' => count($items)]];
    }

    /**
     * Headers of a webhook delivery signed like Quitto does.
     *
     * @return array<string, string>
     */
    protected function quittoWebhookHeaders(string $body, string $event, string $deliveryId, ?int $timestamp = null, ?string $secret = null): array
    {
        $timestamp ??= now()->getTimestamp();

        return [
            'Content-Type' => 'application/json',
            'User-Agent' => 'Quitto-Webhooks/1.0',
            'X-Quitto-Event' => $event,
            'X-Quitto-Delivery' => $deliveryId,
            'X-Quitto-Timestamp' => (string) $timestamp,
            'X-Quitto-Signature' => 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret ?? self::QUITTO_SECRET),
        ];
    }
}
