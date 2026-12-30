<?php

namespace App\Models;

use App\Enums\JournalEntryStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class JournalEntry extends Model
{
    protected $fillable = [
        'entry_number',
        'event_id',
        'entry_date',
        'memo',
        'type',
        'reference_type',
        'reference_id',
        'posted_by',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'entry_date' => 'date',
            'status' => JournalEntryStatus::class,
        ];
    }

    protected static function booted(): void
    {
        // Posted entries are immutable — corrections go through
        // reversing entries. Only the status may change (posted → void).
        static::updating(function (JournalEntry $entry) {
            if ($entry->getOriginal('status') === JournalEntryStatus::Posted->value
                && $entry->isDirty(array_diff($entry->getDirty(), ['status', 'updated_at']))) {
                throw new \LogicException('Posted journal entries cannot be modified.');
            }
        });

        static::deleting(function () {
            throw new \LogicException('Journal entries cannot be deleted.');
        });
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function postedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class);
    }

    public function reference(): MorphTo
    {
        return $this->morphTo();
    }

    public function isPosted(): bool
    {
        return $this->status === JournalEntryStatus::Posted;
    }

    public function void(): void
    {
        $this->update(['status' => JournalEntryStatus::Void]);
    }
}
