<?php

namespace App\Models;

use Database\Factories\TicketTierFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TicketTier extends Model
{
    /** @use HasFactory<TicketTierFactory> */
    use HasFactory;

    protected $fillable = ['event_id', 'name', 'price', 'perks', 'sort_order'];

    protected function casts(): array
    {
        return ['perks' => 'array'];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }
}
