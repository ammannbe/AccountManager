<?php

namespace App\Quitto;

use App\Models\QuittoInvoice;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Keeps the local copies of the Quitto invoices of linked users up to date (docs/QUITTO.md): one
 * invoice from a webhook, the changes since the last run (`quitto:sync`, hourly) or everything
 * of the linked customers (`quitto:sync --full`, also removes invoices Quitto no longer has).
 */
class QuittoSync
{
    // Start of the last successful run; the next one asks Quitto for changes since then.
    public const CACHE_KEY = 'quitto:sync:since';

    // Overlap of incremental runs, so nothing changed during a run is missed.
    private const OVERLAP_MINUTES = 10;

    public function __construct(private QuittoClient $client) {}

    /**
     * Stores an invoice object of the API (or a webhook). Invoices of customers no user is linked
     * to are not kept (an existing copy is removed); older data never overwrites newer data.
     *
     * @param  array<string, mixed>  $data
     */
    public function store(array $data): ?QuittoInvoice
    {
        $id = (int) ($data['id'] ?? 0);
        $customerId = (int) data_get($data, 'customer.id', 0);

        if ($id <= 0) {
            return null;
        }

        $user = $customerId > 0 ? User::query()->where('quitto_customer_id', $customerId)->first() : null;

        if ($user === null) {
            QuittoInvoice::query()->where('quitto_id', $id)->delete();

            return null;
        }

        $remoteUpdatedAt = self::date($data['updated_at'] ?? null);

        return DB::transaction(function () use ($id, $customerId, $user, $remoteUpdatedAt, $data): QuittoInvoice {
            $invoice = QuittoInvoice::query()->where('quitto_id', $id)->lockForUpdate()->first() ?? new QuittoInvoice(['quitto_id' => $id]);

            if ($invoice->exists && $invoice->user_id === $user->id && $invoice->remote_updated_at !== null && $remoteUpdatedAt !== null && $remoteUpdatedAt->lt($invoice->remote_updated_at)) {
                return $invoice;
            }

            $status = (string) ($data['status'] ?? '');
            $vat = is_array($data['vat'] ?? null) ? $data['vat'] : null;

            $invoice->fill([
                'user_id' => $user->id,
                'quitto_customer_id' => $customerId,
                'number' => mb_substr((string) ($data['number'] ?? $id), 0, 50),
                'title' => filled($data['title'] ?? null) ? mb_substr((string) $data['title'], 0, 255) : null,
                'currency' => strtoupper(mb_substr((string) ($data['currency'] ?? 'CHF'), 0, 3)),
                'total_cents' => QuittoInvoice::cents($data['total'] ?? '0'),
                'status' => in_array($status, [QuittoInvoice::STATUS_CREATED, QuittoInvoice::STATUS_SENT, QuittoInvoice::STATUS_PAID], true) ? $status : QuittoInvoice::STATUS_CREATED,
                'sent_at' => self::date($data['sent_at'] ?? null),
                'due_at' => self::date($data['due_at'] ?? null),
                'paid_at' => self::date($data['paid_at'] ?? null),
                'reminded_at' => self::date($data['reminded_at'] ?? null),
                'remote_updated_at' => $remoteUpdatedAt,
                'payload' => array_filter([
                    'vat_rate' => $vat['rate'] ?? null,
                    'vat_amount' => $vat['amount'] ?? null,
                    'qr_reference' => $data['qr_reference'] ?? null,
                ], fn (mixed $value): bool => is_string($value) && $value !== ''),
            ])->save();

            return $invoice;
        });
    }

    /**
     * All invoices of one linked user's customer; removes copies Quitto no longer has.
     *
     * @return array{stored: int, removed: int}
     */
    public function user(User $user): array
    {
        if ($user->quitto_customer_id === null) {
            return ['stored' => 0, 'removed' => $user->quittoInvoices()->delete()];
        }

        $seen = [];

        foreach ($this->client->invoices(['customer_id' => $user->quitto_customer_id]) as $data) {
            if ($this->store($data) !== null) {
                $seen[] = (int) $data['id'];
            }
        }

        $removed = $user->quittoInvoices()->whereNotIn('quitto_id', $seen === [] ? [0] : $seen)->delete();

        return ['stored' => count($seen), 'removed' => $removed];
    }

    /**
     * The changes since the last run, or everything if there was none yet.
     *
     * @return array{full: bool, users: int, stored: int, removed: int}
     */
    public function run(bool $full = false): array
    {
        $startedAt = now();
        $since = $full ? null : $this->since();

        if ($since === null) {
            $result = ['full' => true, ...$this->full()];
        } else {
            $stored = 0;

            foreach ($this->client->invoices(['updated_since' => $since->copy()->subMinutes(self::OVERLAP_MINUTES)->utc()->toIso8601ZuluString()]) as $data) {
                $stored += $this->store($data) !== null ? 1 : 0;
            }

            $result = ['full' => false, 'users' => 0, 'stored' => $stored, 'removed' => 0];
        }

        Cache::forever(self::CACHE_KEY, $startedAt->toIso8601String());

        return $result;
    }

    /**
     * @return array{users: int, stored: int, removed: int}
     */
    private function full(): array
    {
        // Copies whose user is no longer linked to that customer (e.g. linked by hand in the database).
        $removed = QuittoInvoice::query()
            ->whereNotExists(fn ($query) => $query->from('users')
                ->whereColumn('users.id', 'quitto_invoices.user_id')
                ->whereColumn('users.quitto_customer_id', 'quitto_invoices.quitto_customer_id'))
            ->delete();

        $users = User::query()->whereNotNull('quitto_customer_id')->get();
        $stored = 0;

        foreach ($users as $user) {
            $result = $this->user($user);
            $stored += $result['stored'];
            $removed += $result['removed'];
        }

        return ['users' => $users->count(), 'stored' => $stored, 'removed' => $removed];
    }

    private function since(): ?Carbon
    {
        $since = self::date(Cache::get(self::CACHE_KEY));

        if ($since !== null) {
            return $since;
        }

        // Cache cleared: a day before the newest copy; without copies a full run.
        $newest = self::date(QuittoInvoice::query()->max('remote_updated_at'));

        return $newest?->subDay();
    }

    private static function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            // Quitto sends UTC; the database stores the app's timezone.
            return Carbon::parse($value)->setTimezone((string) config('app.timezone'));
        } catch (Throwable) {
            return null;
        }
    }
}
