<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Mail\PayoutStatus;
use App\Models\Event;
use App\Models\Payout;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class PayoutService
{
    public function __construct(private readonly LedgerService $ledger) {}

    /**
     * When this event's balance first becomes withdrawable — the day
     * after the last session plus the configured hold period.
     */
    public function settleAfter(Event $event): Carbon
    {
        $lastSession = $event->sessions()->max('starts_at')
            ?? $event->starts_at;

        $base = $lastSession ? Carbon::parse($lastSession) : now();

        return $base->copy()->addDays((int) Settings::get('accounting.payout_hold_days', 0))->endOfDay();
    }

    /** Host requests a settlement of their payable balance. */
    public function request(Event $event, User $host, float $amount, ?string $note = null, ?string $destination = null): Payout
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
            'destination' => $destination ?: $host->phone,
            'settle_after' => $this->settleAfter($event),
        ]);
    }

    /**
     * Admin approves a pending payout — moves the amount into
     * "Payouts in Transit" (1200). Funds are not out of collections
     * until settle() confirms the disbursement.
     */
    public function pay(Payout $payout, ?User $admin = null): Payout
    {
        if ($payout->status !== 'pending') {
            throw ApiException::unprocessable("Payout #{$payout->id} is already {$payout->status}.");
        }

        if ($payout->settle_after && now()->lt($payout->settle_after)) {
            throw ApiException::unprocessable(
                "Payout #{$payout->id} is still inside the settlement hold period until {$payout->settle_after->toDateString()}."
            );
        }

        return DB::transaction(function () use ($payout, $admin) {
            $payout->update(['status' => 'processing']);
            $entry = $this->ledger->recordPayout($payout->fresh('event'), $admin);
            $payout->update(['journal_entry_id' => $entry->id]);

            $fresh = $payout->fresh(['event', 'user', 'journalEntry']);

            if ($fresh->user?->email) {
                Mail::to($fresh->user->email)
                    ->send(new PayoutStatus($fresh));
            }

            return $fresh;
        });
    }

    /**
     * Confirms an approved payout actually left mobile money —
     * clears Payouts in Transit into Collections and marks it paid.
     */
    public function settle(Payout $payout, ?User $admin = null): Payout
    {
        if ($payout->status !== 'processing') {
            throw ApiException::unprocessable("Payout #{$payout->id} is {$payout->status} — only processing payouts can settle.");
        }

        return DB::transaction(function () use ($payout, $admin) {
            $payout->update(['status' => 'paid', 'paid_at' => now()]);
            $this->ledger->recordPayoutSettlement($payout->fresh('event'), $admin);

            $fresh = $payout->fresh(['event', 'user']);

            if ($fresh->user?->email) {
                Mail::to($fresh->user->email)
                    ->send(new PayoutStatus($fresh));
            }

            return $fresh;
        });
    }

    public function reject(Payout $payout, User $admin, ?string $note = null): Payout
    {
        if ($payout->status !== 'pending') {
            throw ApiException::unprocessable("Payout #{$payout->id} is already {$payout->status}.");
        }

        $payout->update(['status' => 'rejected', 'note' => $note ?? $payout->note]);

        $fresh = $payout->fresh(['event', 'user']);

        if ($fresh->user?->email) {
            Mail::to($fresh->user->email)
                ->send(new PayoutStatus($fresh));
        }

        return $fresh;
    }

    /**
     * Auto-settlement sweep: for every event whose hold period has
     * elapsed and which has a positive payable balance with no pending
     * payout, creates and immediately pays a full-balance payout.
     *
     * @return int number of payouts settled
     */
    public function settleDue(): int
    {
        $settled = 0;

        Event::query()
            ->with('sessions:id,event_id,starts_at')
            ->chunkById(50, function ($events) use (&$settled) {
                foreach ($events as $event) {
                    $event->loadMissing('host');
                    $settleAfter = $this->settleAfter($event);
                    if (now()->lt($settleAfter)) {
                        continue;
                    }

                    $currency = $event->currency;
                    $balance = $this->ledger->balance('1100', $event->id, $currency);
                    if ($balance <= 0.005) {
                        continue;
                    }

                    $hasPending = Payout::where('event_id', $event->id)
                        ->where('status', 'pending')->exists();
                    if ($hasPending) {
                        continue;
                    }

                    $payout = Payout::create([
                        'event_id' => $event->id,
                        'user_id' => $event->host_id,
                        'amount' => round($balance, 2),
                        'currency' => $currency,
                        'status' => 'pending',
                        'note' => 'Auto-settled',
                        'destination' => $event->host?->phone,
                        'settle_after' => $settleAfter,
                    ]);

                    $this->pay($payout);
                    // Auto-settlement completes the disbursement too.
                    $this->settle($payout->fresh());
                    $settled++;
                }
            });

        return $settled;
    }
}
