<?php

namespace App\Models;

use App\Exceptions\ApiException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Band extends Model
{
    public const STATUS_UNASSIGNED = 'unassigned';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_DEACTIVATED = 'deactivated';

    public const STATUS_VOID = 'void';

    protected $fillable = [
        'code',
        'event_id',
        'ticket_id',
        'session_id',
        'color',
        'status',
        'issued_at',
        'issued_by',
        'deactivated_at',
        'deactivated_by',
    ];

    protected function casts(): array
    {
        return [
            'issued_at' => 'datetime',
            'deactivated_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /** Binds a pool band to a ticket — only unassigned bands can bind. */
    public function activateFor(Ticket $ticket, User $by): void
    {
        if ($this->status !== self::STATUS_UNASSIGNED) {
            throw ApiException::unprocessable(
                "Band {$this->code} is already {$this->status}."
            );
        }

        $this->update([
            'ticket_id' => $ticket->id,
            'session_id' => $ticket->session_id,
            'status' => self::STATUS_ACTIVE,
            'issued_at' => now(),
            'issued_by' => $by->id,
        ]);
    }

    public function deactivate(User $by): void
    {
        if ($this->status === self::STATUS_UNASSIGNED || $this->status === self::STATUS_VOID) {
            throw ApiException::unprocessable(
                "Band {$this->code} cannot be deactivated (status: {$this->status})."
            );
        }

        $this->update([
            'status' => self::STATUS_DEACTIVATED,
            'deactivated_at' => now(),
            'deactivated_by' => $by->id,
        ]);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(EventSession::class, 'session_id');
    }
}
