<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Enums\PaymentProvider;
use App\Exceptions\ApiException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Order extends Model
{
    /** Minutes a pending order holds its tickets before expiry. */
    public const RESERVE_TTL_MINUTES = 15;

    protected $fillable = [
        'user_id',
        'order_code',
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
        'status',
        'purchased_at',
        'paid_at',
        'refunded_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'provider' => PaymentProvider::class,
            'purchased_at' => 'datetime',
            'paid_at' => 'datetime',
            'refunded_at' => 'datetime',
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

    public function markAsRefunded(): void
    {
        if ($this->status !== OrderStatus::Paid) {
            throw ApiException::unprocessable(
                "Only paid orders can be refunded — {$this->order_code} is {$this->status->value}."
            );
        }

        $this->update(['status' => OrderStatus::Refunded, 'refunded_at' => now()]);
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
}
