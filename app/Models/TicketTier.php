<?php

namespace App\Models;

use App\Enums\OrderStatus;
use Database\Factories\TicketTierFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TicketTier extends Model
{
    /** @use HasFactory<TicketTierFactory> */
    use HasFactory;

    protected $fillable = ['event_id', 'session_id', 'name', 'price', 'capacity', 'perks', 'sort_order'];

    protected function casts(): array
    {
        return [
            'perks' => 'array',
            'capacity' => 'integer',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /** Null = all-days pass; set = this session/day only. */
    public function session(): BelongsTo
    {
        return $this->belongsTo(EventSession::class, 'session_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'ticket_tier_id');
    }

    /**
     * Adds paid_qty / reserving_qty aggregates used to compute
     * remaining availability in TicketTierResource.
     */
    public function scopeWithAvailability(Builder $query): Builder
    {
        return $query
            ->withSum(['orders as paid_qty' => fn ($q) => $q->where('status', OrderStatus::Paid)], 'quantity')
            ->withSum(['orders as reserving_qty' => fn ($q) => $q
                ->where('status', OrderStatus::Pending)
                ->where('created_at', '>=', now()->subMinutes(Order::RESERVE_TTL_MINUTES))], 'quantity');
    }
}
