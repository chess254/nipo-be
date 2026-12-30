<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventSession extends Model
{
    protected $fillable = ['event_id', 'starts_at', 'label', 'sort_order'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime'];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function tiers(): HasMany
    {
        return $this->hasMany(TicketTier::class, 'session_id');
    }
}
