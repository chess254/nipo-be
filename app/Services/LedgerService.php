<?php

namespace App\Services;

use App\Enums\JournalEntryStatus;
use App\Exceptions\ApiException;
use App\Models\Event;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Order;
use App\Models\Payout;
use App\Models\User;
use App\Support\ChartOfAccounts;
use App\Support\LedgerLine;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Double-entry ledger. Every posting is a balanced journal entry whose
 * lines carry event_id, giving per-event books as filtered views of the
 * platform chart of accounts.
 */
class LedgerService
{
    /**
     * Posts a balanced journal entry.
     *
     * @param  LedgerLine[]  $lines
     */
    public function post(
        array $lines,
        string $memo,
        ?Event $event = null,
        ?Model $reference = null,
        ?User $actor = null,
        ?string $entryDate = null,
        ?string $currency = null,
    ): JournalEntry {
        if (count($lines) < 2) {
            throw ApiException::unprocessable('A journal entry needs at least two lines.');
        }

        $debits = 0.0;
        $credits = 0.0;
        foreach ($lines as $line) {
            if ($line->amount <= 0) {
                throw ApiException::unprocessable('Journal line amounts must be positive.');
            }
            $line->side === 'debit' ? $debits += $line->amount : $credits += $line->amount;
        }

        if (abs($debits - $credits) > 0.005) {
            throw ApiException::unprocessable(
                "Journal entry is unbalanced: debits {$debits} vs credits {$credits}."
            );
        }

        ChartOfAccounts::ensureSeeded();

        return DB::transaction(function () use ($lines, $memo, $event, $reference, $actor, $entryDate, $currency, $debits) {
            $entry = JournalEntry::create([
                'entry_number' => $this->nextEntryNumber(),
                'event_id' => $event?->id,
                'entry_date' => $entryDate ?? now()->toDateString(),
                'memo' => $memo,
                'reference_type' => $reference?->getMorphClass(),
                'reference_id' => $reference?->getKey(),
                'posted_by' => $actor?->id,
                'status' => JournalEntryStatus::Posted,
            ]);

            foreach ($lines as $line) {
                $account = ChartOfAccounts::find($line->accountCode);
                JournalLine::create([
                    'journal_entry_id' => $entry->id,
                    'account_id' => $account->id,
                    'event_id' => $event?->id,
                    'debit' => $line->side === 'debit' ? $line->amount : 0,
                    'credit' => $line->side === 'credit' ? $line->amount : 0,
                    'currency' => $currency ?? $event?->currency ?? 'KES',
                    'memo' => $line->memo,
                ]);
            }

            return $entry->load('lines.account');
        });
    }

    /**
     * Posts the sale entry when an order is paid:
     * DR Collections (gross) / CR Host Payable (net) / CR Commission (fee).
     */
    public function recordSale(Order $order, ?User $actor = null): JournalEntry
    {
        $order->loadMissing('event');
        $gross = (float) $order->total;
        $commission = round($gross * (float) config('accounting.commission_percent') / 100, 2);
        $net = round($gross - $commission, 2);

        $lines = [
            LedgerLine::debit('1000', $gross, "Collections {$order->order_code}"),
            LedgerLine::credit('1100', $net, "Host payable {$order->order_code}"),
        ];
        if ($commission > 0) {
            $lines[] = LedgerLine::credit('4000', $commission, "Commission {$order->order_code}");
        }

        return $this->post(
            $lines,
            "Ticket sale {$order->order_code} — {$order->event?->title}",
            $order->event,
            $order,
            $actor,
            $order->paid_at?->toDateString(),
            $order->currency,
        );
    }

    /**
     * Posts a refund: reverses the sale split — host payable and
     * commission revenue are debited back, collections credited.
     */
    public function recordRefund(Order $order, ?User $actor = null): JournalEntry
    {
        $order->loadMissing('event');
        $gross = (float) $order->total;
        $commission = round($gross * (float) config('accounting.commission_percent') / 100, 2);
        $net = round($gross - $commission, 2);

        $lines = [
            LedgerLine::debit('1100', $net, "Reverse host payable {$order->order_code}"),
        ];
        if ($commission > 0) {
            $lines[] = LedgerLine::debit('4000', $commission, "Commission reversal {$order->order_code}");
        }
        $lines[] = LedgerLine::credit('1000', $gross, "Refund paid {$order->order_code}");

        return $this->post(
            $lines,
            "Refund {$order->order_code} — {$order->event?->title}",
            $order->event,
            $order,
            $actor,
            now()->toDateString(),
            $order->currency,
        );
    }

    /**
     * Settles host payable to the platform's collections account.
     */
    public function recordPayout(Payout $payout, ?User $actor = null): JournalEntry
    {
        $payout->loadMissing('event');

        return $this->post(
            [
                LedgerLine::debit('1100', (float) $payout->amount, "Payout #{$payout->id}"),
                LedgerLine::credit('1000', (float) $payout->amount, "Paid out #{$payout->id}"),
            ],
            "Host payout #{$payout->id} — {$payout->event?->title}",
            $payout->event,
            $payout,
            $actor,
            $payout->paid_at?->toDateString(),
            $payout->currency,
        );
    }

    /**
     * Host-reported event expense — deducted from their payable
     * balance. DR payable / CR expense recovery (the expense account
     * carries a credit balance = amount recovered from settlement).
     */
    public function recordExpense(Event $event, float $amount, string $description, ?User $actor = null): JournalEntry
    {
        return $this->post(
            [
                LedgerLine::debit('1100', $amount, "Expense deduction — {$description}"),
                LedgerLine::credit('5200', $amount, $description),
            ],
            "Event expense — {$event->title}: {$description}",
            $event,
            null,
            $actor,
            null,
            $event->currency,
        );
    }

    /** Sum of debits minus credits for an account, optionally per event. */
    public function balance(string $accountCode, ?int $eventId = null, ?string $currency = null): float
    {
        ChartOfAccounts::ensureSeeded();
        $account = ChartOfAccounts::find($accountCode);

        $query = JournalLine::query()
            ->join('journal_entries', 'journal_lines.journal_entry_id', '=', 'journal_entries.id')
            ->where('journal_lines.account_id', $account->id)
            ->where('journal_entries.status', JournalEntryStatus::Posted);

        if ($eventId !== null) {
            $query->where('journal_lines.event_id', $eventId);
        }
        if ($currency !== null) {
            $query->where('journal_lines.currency', $currency);
        }

        $debits = (clone $query)->sum('journal_lines.debit');
        $credits = (clone $query)->sum('journal_lines.credit');

        // Debit-normal accounts: debit - credit. Credit-normal: credit - debit.
        return $account->type->isDebitNormal()
            ? (float) $debits - (float) $credits
            : (float) $credits - (float) $debits;
    }

    private function nextEntryNumber(): string
    {
        $last = JournalEntry::orderByDesc('id')->value('entry_number');
        $next = $last ? ((int) substr($last, 3)) + 1 : 1;

        return 'JE-'.str_pad((string) $next, 6, '0', STR_PAD_LEFT);
    }
}
