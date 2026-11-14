<?php

namespace App\Quitto;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\StreamInterface;
use SensitiveParameter;
use Throwable;

/**
 * REST API v1 of Quitto (docs/QUITTO.md): bearer token, JSON under /api/v1, 60 requests per minute.
 * Reading requests are retried on connection errors, 5xx and 429 (Retry-After, at most 10 s);
 * creating and updating are not, so nothing is created twice.
 */
class QuittoClient
{
    private const PER_PAGE = 100;

    private const MAX_RETRY_SECONDS = 10;

    public function __construct(
        private readonly string $baseUrl,
        #[SensitiveParameter] private readonly string $token,
        private readonly int $timeout = 15,
    ) {}

    /**
     * GET /customers with exact filters (email, external_ref); the first page is enough for them.
     *
     * @param  array{email?: string, external_ref?: string}  $filters
     * @return list<array<string, mixed>>
     */
    public function customers(array $filters): array
    {
        return $this->items($this->get('customers', [...$filters, 'per_page' => self::PER_PAGE])->json('data'));
    }

    /**
     * GET /customers/{id}; null if it does not exist or belongs to another Quitto user.
     *
     * @return array<string, mixed>|null
     */
    public function customer(int $id): ?array
    {
        $customer = $this->get("customers/{$id}", allowMissing: true)?->json('data');

        return is_array($customer) ? $customer : null;
    }

    /**
     * POST /customers → 201 {data: customer}.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function createCustomer(array $data): array
    {
        return $this->customerFrom($this->write('post', 'customers', $data));
    }

    /**
     * PATCH /customers/{id} (only the given fields).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function updateCustomer(int $id, array $data): array
    {
        return $this->customerFrom($this->write('patch', "customers/{$id}", $data));
    }

    /**
     * GET /invoices over all pages. Filters: customer_id, external_ref, status, updated_since (ISO 8601).
     *
     * @param  array<string, string|int>  $filters
     * @return list<array<string, mixed>>
     */
    public function invoices(array $filters = []): array
    {
        $invoices = [];
        $page = 1;

        do {
            $response = $this->get('invoices', [...$filters, 'per_page' => self::PER_PAGE, 'page' => $page]);
            array_push($invoices, ...$this->items($response->json('data')));
            $lastPage = (int) ($response->json('meta.last_page') ?? $page);
            $page++;
        } while ($page <= $lastPage && $page <= 1000);

        return $invoices;
    }

    /**
     * GET /invoices/{id}; null if it does not exist (anymore).
     *
     * @return array<string, mixed>|null
     */
    public function invoice(int $id): ?array
    {
        $invoice = $this->get("invoices/{$id}", allowMissing: true)?->json('data');

        return is_array($invoice) ? $invoice : null;
    }

    /**
     * GET /invoices/{id}/pdf as a stream; null if the invoice does not exist (anymore).
     */
    public function pdf(int $id): ?StreamInterface
    {
        $response = $this->send('get', "invoices/{$id}/pdf", [], allowMissing: true, retry: true, accept: 'application/pdf', stream: true);

        return $response?->toPsrResponse()->getBody();
    }

    /**
     * @param  array<string, mixed>  $query
     * @return ($allowMissing is true ? Response|null : Response)
     */
    private function get(string $path, array $query = [], bool $allowMissing = false): ?Response
    {
        return $this->send('get', $path, $query, $allowMissing, retry: true);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function write(string $method, string $path, array $data): Response
    {
        return $this->send($method, $path, $data, retry: false);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return ($allowMissing is true ? Response|null : Response)
     */
    private function send(string $method, string $path, array $data, bool $allowMissing = false, bool $retry = false, string $accept = 'application/json', bool $stream = false): ?Response
    {
        $request = $this->request($accept, $stream);

        if ($retry) {
            $request->retry(3, $this->retryDelay(...), $this->shouldRetry(...), throw: false);
        }

        try {
            /** @var Response $response */
            $response = $request->{$method}($path, $data);
        } catch (ConnectionException $exception) {
            throw new QuittoException('Quitto is not reachable: '.$exception->getMessage(), previous: $exception);
        }

        if ($response->successful()) {
            return $response;
        }

        if ($response->status() === 404 && $allowMissing) {
            return null;
        }

        $message = $stream ? '' : (string) ($response->json('message') ?? '');
        $errors = $stream ? [] : $response->json('errors');

        throw new QuittoException(
            trim(sprintf('Quitto answered HTTP %d on %s /api/v1/%s. %s', $response->status(), strtoupper($method), $path, mb_substr($message, 0, 300))),
            $response->status(),
            is_array($errors) ? $errors : [],
        );
    }

    private function request(string $accept, bool $stream): PendingRequest
    {
        $request = Http::baseUrl($this->baseUrl.'/api/v1/')
            ->withToken($this->token)
            ->accept($accept)
            ->asJson()
            // Never send the token on to another host.
            ->withoutRedirecting()
            ->withUserAgent('AccountManager-Quitto')
            ->timeout($this->timeout)
            ->connectTimeout(5);

        return $stream ? $request->withOptions(['stream' => true]) : $request;
    }

    private function retryDelay(int $attempt, Throwable $exception): int
    {
        if ($exception instanceof RequestException && $exception->response->status() === 429) {
            $seconds = (int) $exception->response->header('Retry-After');

            return max(1, min($seconds, self::MAX_RETRY_SECONDS)) * 1000;
        }

        return 300 * $attempt;
    }

    private function shouldRetry(Throwable $exception): bool
    {
        if ($exception instanceof ConnectionException) {
            return true;
        }

        if ($exception instanceof RequestException) {
            $status = $exception->response->status();

            return $status === 429 || $status >= 500;
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function customerFrom(Response $response): array
    {
        $customer = $response->json('data');

        if (! is_array($customer) || ! isset($customer['id'])) {
            throw new QuittoException('Quitto answered without a customer.');
        }

        return $customer;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function items(mixed $items): array
    {
        return is_array($items) ? array_values(array_filter($items, 'is_array')) : [];
    }
}
