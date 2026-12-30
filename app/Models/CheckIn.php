<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CheckIn extends Model
{
    public const RESULT_ADMITTED = 'admitted';

    public const RESULT_REJECTED = 'rejected';

    protected $fillable = [
        'event_id',
        'ticket_id',
        'band_id',
        'order_id',
        'session_id',
        'result',
        'reject_reason',
        'scanned_by',
        'device',
        'gate',
    ];

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function band(): BelongsTo
    {
        return $this->belongsTo(Band::class);
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(EventSession::class, 'session_id');
    }
}
