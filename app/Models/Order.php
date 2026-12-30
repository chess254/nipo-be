<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Enums\PaymentProvider;
use App\Exceptions\ApiException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    /** Minutes a pending order holds its tickets before expiry. */
    public const RESERVE_TTL_MINUTES = 15;

    protected $fillable = [
        'user_id',
        'order_code',
        'invoice_number',
        'checkout_request_id',
        'event_id',
        'session_id',
        'ticket_tier_id',
        'quantity',
        'unit_price',
        'total',
        'currency',
        'provider',
        'phone',
        'attendee_names',
        'status',
        'purchased_at',
        'paid_at',
        'refunded_at',
        'refunded_amount',
    ];

    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'provider' => PaymentProvider::class,
            'attendee_names' => 'array',
            'purchased_at' => 'datetime',
            'paid_at' => 'datetime',
            'refunded_at' => 'datetime',
            'refunded_amount' => 'decimal:2',
        ];
    }

    public function isPending(): bool
    {
        return $this->status === OrderStatus::Pending;
    }

    /**
     * Pending orders still inside their reserve window — these hold
     * stock against capacity until they settle or expire.
     */
    public function scopeReserving(Builder $query): Builder
    {
        return $query->where('status', OrderStatus::Pending)
            ->where('created_at', '>=', now()->subMinutes(self::RESERVE_TTL_MINUTES));
    }

    public function markAsPaid(): void
    {
        $this->transitionTo(OrderStatus::Paid, ['paid_at' => now()]);
    }

    public function markAsFailed(): void
    {
        $this->transitionTo(OrderStatus::Failed);
    }

    /** Amount still refundable on this order. */
    public function refundableAmount(): float
    {
        return round((float) $this->total - (float) $this->refunded_amount, 2);
    }

    /** Records a (possibly partial) refund against this paid order. */
    public function applyRefund(float $amount): void
    {
        if ($this->status !== OrderStatus::Paid) {
            throw ApiException::unprocessable(
                "Only paid orders can be refunded — {$this->order_code} is {$this->status->value}."
            );
        }

        $updates = ['refunded_amount' => $this->refundableAmount() >= $amount
            ? round((float) $this->refunded_amount + $amount, 2)
            : $this->total];

        if ($updates['refunded_amount'] >= (float) $this->total) {
            $updates += ['status' => OrderStatus::Refunded, 'refunded_at' => now()];
        }

        $this->update($updates);
    }

    private function transitionTo(OrderStatus $status, array $extra = []): void
    {
        if (! $this->isPending()) {
            throw ApiException::unprocessable(
                "Order {$this->order_code} is already {$this->status->value}."
            );
        }

        $this->update(['status' => $status, ...$extra]);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function tier(): BelongsTo
    {
        return $this->belongsTo(TicketTier::class, 'ticket_tier_id');
    }

    /** Null = all-days pass. */
    public function session(): BelongsTo
    {
        return $this->belongsTo(EventSession::class, 'session_id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }
}
