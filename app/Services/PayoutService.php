<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Event;
use App\Models\Payout;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class PayoutService
{
    public function __construct(private readonly LedgerService $ledger) {}

    /** Host requests a settlement of their payable balance. */
    public function request(Event $event, User $host, float $amount, ?string $note = null): Payout
    {
        $available = $this->ledger->balance('1100', $event->id, $event->currency);

        if ($amount <= 0) {
            throw ApiException::unprocessable('Payout amount must be positive.');
        }
        if ($amount > $available + 0.005) {
            throw ApiException::unprocessable(
                'Amount exceeds the host payable balance of '.number_format($available, 2)." {$event->currency}."
            );
        }

        $pending = Payout::where('event_id', $event->id)->where('status', 'pending')->sum('amount');
        if ($amount > $available - (float) $pending + 0.005) {
            throw ApiException::unprocessable('Amount exceeds the unsettled payable balance.');
        }

        return Payout::create([
            'event_id' => $event->id,
            'user_id' => $host->id,
            'amount' => $amount,
            'currency' => $event->currency,
            'status' => 'pending',
            'note' => $note,
        ]);
    }

    /** Admin marks a pending payout as paid and posts the ledger entry. */
    public function pay(Payout $payout, User $admin): Payout
    {
        if ($payout->status !== 'pending') {
            throw ApiException::unprocessable("Payout #{$payout->id} is already {$payout->status}.");
        }

        return DB::transaction(function () use ($payout, $admin) {
            $payout->update(['status' => 'paid', 'paid_at' => now()]);
            $entry = $this->ledger->recordPayout($payout->fresh('event'), $admin);
            $payout->update(['journal_entry_id' => $entry->id]);

            return $payout->fresh(['event', 'user', 'journalEntry']);
        });
    }

    public function reject(Payout $payout, User $admin, ?string $note = null): Payout
    {
        if ($payout->status !== 'pending') {
            throw ApiException::unprocessable("Payout #{$payout->id} is already {$payout->status}.");
        }

        $payout->update(['status' => 'rejected', 'note' => $note ?? $payout->note]);

        return $payout->fresh();
    }
}
