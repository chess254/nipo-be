<?php

namespace App\Models;

use Database\Factories\EventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Event extends Model
{
    /** @use HasFactory<EventFactory> */
    use HasFactory;

    protected $fillable = [
        'host_id',
        'title',
        'city',
        'neighborhood',
        'genre',
        'description',
        'venue',
        'address',
        'doors_open',
        'age_limit',
        'lineup',
        'theme',
        'tag',
        'verified',
        'currency',
        'capacity',
        'starts_at',
    ];

    protected function casts(): array
    {
        return [
            'lineup' => 'array',
            'verified' => 'boolean',
            'capacity' => 'integer',
            'starts_at' => 'datetime',
        ];
    }

    public function host(): BelongsTo
    {
        return $this->belongsTo(User::class, 'host_id');
    }

    public function tiers(): HasMany
    {
        return $this->hasMany(TicketTier::class)->orderBy('sort_order');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(EventSession::class)->orderBy('sort_order')->orderBy('starts_at');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function payouts(): HasMany
    {
        return $this->hasMany(Payout::class);
    }

    public function journalEntries(): HasMany
    {
        return $this->hasMany(JournalEntry::class);
    }
}
