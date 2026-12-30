<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Ticket extends Model
{
    public const STATUS_VALID = 'valid';

    public const STATUS_VOID = 'void';

    protected $fillable = [
        'order_id',
        'event_id',
        'session_id',
        'ticket_code',
        'attendee_name',
        'status',
        'checked_in_at',
        'checked_in_by',
    ];

    protected function casts(): array
    {
        return [
            'checked_in_at' => 'datetime',
        ];
    }

    public function isValid(): bool
    {
        return $this->status === self::STATUS_VALID;
    }

    /** First admission stamps the ticket; re-entries live in check_ins. */
    public function markCheckedIn(User $by): void
    {
        if ($this->checked_in_at === null) {
            $this->update([
                'checked_in_at' => now(),
                'checked_in_by' => $by->id,
            ]);
        }
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(EventSession::class, 'session_id');
    }

    public function bands(): HasMany
    {
        return $this->hasMany(Band::class);
    }

    public function checkIns(): HasMany
    {
        return $this->hasMany(CheckIn::class);
    }
}
