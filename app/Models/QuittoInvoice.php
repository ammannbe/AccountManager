<?php

namespace App\Models;

use App\Enums\QuittoInvoiceState;
use Database\Factories\QuittoInvoiceFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Local copy of an invoice in Quitto (docs/QUITTO.md). Quitto stays the source: rows are replaced
 * by webhooks and quitto:sync and removed when the user is unlinked.
 *
 * @property int $quitto_id
 * @property int $user_id
 * @property int $quitto_customer_id
 * @property string $number
 * @property string|null $title
 * @property string $currency
 * @property int $total_cents
 * @property string $status created|sent|paid
 * @property Carbon|null $sent_at
 * @property Carbon|null $due_at
 * @property Carbon|null $paid_at
 * @property Carbon|null $reminded_at
 * @property Carbon|null $remote_updated_at
 * @property array<string, mixed>|null $payload
 */
class QuittoInvoice extends Model
{
    /** @use HasFactory<QuittoInvoiceFactory> */
    use HasFactory;

    public const STATUS_CREATED = 'created';

    public const STATUS_SENT = 'sent';

    public const STATUS_PAID = 'paid';

    protected $fillable = [
        'quitto_id', 'user_id', 'quitto_customer_id', 'number', 'title', 'currency', 'total_cents', 'status',
        'sent_at', 'due_at', 'paid_at', 'reminded_at', 'remote_updated_at', 'payload',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quitto_id' => 'integer',
            'quitto_customer_id' => 'integer',
            'total_cents' => 'integer',
            'sent_at' => 'datetime',
            'due_at' => 'datetime',
            'paid_at' => 'datetime',
            'reminded_at' => 'datetime',
            'remote_updated_at' => 'datetime',
            'payload' => 'array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function state(): QuittoInvoiceState
    {
        return match (true) {
            $this->status === self::STATUS_PAID => QuittoInvoiceState::Paid,
            $this->status !== self::STATUS_SENT => QuittoInvoiceState::Draft,
            $this->due_at !== null && $this->due_at->lt(now()->startOfDay()) => QuittoInvoiceState::Overdue,
            default => QuittoInvoiceState::Open,
        };
    }

    /**
     * Sent or paid, i.e. what the user got (drafts stay in Quitto).
     *
     * @param  Builder<QuittoInvoice>  $query
     * @return Builder<QuittoInvoice>
     */
    public function scopeIssued(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_SENT, self::STATUS_PAID]);
    }

    /**
     * Sent and not paid yet.
     *
     * @param  Builder<QuittoInvoice>  $query
     * @return Builder<QuittoInvoice>
     */
    public function scopeUnpaid(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_SENT);
    }

    /**
     * Sent, not paid and the due date is over.
     *
     * @param  Builder<QuittoInvoice>  $query
     * @return Builder<QuittoInvoice>
     */
    public function scopeOverdue(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_SENT)->whereNotNull('due_at')->where('due_at', '<', now()->startOfDay());
    }

    /**
     * @param  Builder<QuittoInvoice>  $query
     * @return Builder<QuittoInvoice>
     */
    public function scopeInState(Builder $query, QuittoInvoiceState $state): Builder
    {
        return match ($state) {
            QuittoInvoiceState::Paid => $query->where('status', self::STATUS_PAID),
            QuittoInvoiceState::Draft => $query->whereNotIn('status', [self::STATUS_SENT, self::STATUS_PAID]),
            QuittoInvoiceState::Overdue => $query->overdue(),
            QuittoInvoiceState::Open => $query->where('status', self::STATUS_SENT)
                ->where(fn (Builder $query) => $query->whereNull('due_at')->orWhere('due_at', '>=', now()->startOfDay())),
        };
    }

    /**
     * File name of the PDF download.
     */
    public function fileName(): string
    {
        $number = preg_replace('/[^A-Za-z0-9._-]+/', '-', $this->number) ?: (string) $this->quitto_id;

        return "invoice-{$number}.pdf";
    }

    /**
     * Amount string of the API ("1234.50", also "-12.5" or "100") in cents, without floats.
     */
    public static function cents(mixed $amount): int
    {
        $amount = trim((string) $amount);

        if (preg_match('/^(-)?(\d+)(?:\.(\d{1,2}))?$/', $amount, $matches) !== 1) {
            return 0;
        }

        $cents = (int) $matches[2] * 100 + (int) str_pad($matches[3] ?? '0', 2, '0');

        return $matches[1] === '-' ? -$cents : $cents;
    }
}
