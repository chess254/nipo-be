<?php

namespace App\Services;

use App\Enums\JournalEntryStatus;
use App\Exceptions\ApiException;
use App\Models\Event;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Order;
use App\Models\Payout;
use App\Models\Refund;
use App\Models\User;
use App\Support\ChartOfAccounts;
use App\Support\LedgerLine;
use App\Support\Settings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Double-entry ledger. Every posting is a balanced journal entry whose
 * lines carry event_id (and session_id where relevant), giving
 * per-event books as filtered views of the platform chart of accounts.
 *
 * Entries are immutable once posted — corrections happen through
 * reversing entries, never edits.
 */
class LedgerService
{
    public const TYPE_SALE = 'sale';

    public const TYPE_REFUND = 'refund';

    public const TYPE_CHARGEBACK = 'chargeback';

    public const TYPE_PAYOUT = 'payout';

    public const TYPE_EXPENSE = 'expense';

    public const TYPE_ADJUSTMENT = 'adjustment';

    public const TYPE_REVERSAL = 'reversal';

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
        string $type = self::TYPE_ADJUSTMENT,
        ?int $sessionId = null,
    ): JournalEntry {
        if (count($lines) < 2) {
            throw ApiException::unprocessable('A journal entry needs at least two lines.');
        }

        $date = $entryDate ?? now()->toDateString();
        $this->assertOpenPeriod($date);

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

        try {
            return DB::transaction(function () use ($lines, $memo, $event, $reference, $actor, $date, $currency, $type, $sessionId) {
                // One ledger entry per (reference, type) — guards against
                // double-posting even if a caller retries concurrently.
                if ($reference) {
                    $alreadyPosted = JournalEntry::query()
                        ->where('reference_type', $reference->getMorphClass())
                        ->where('reference_id', $reference->getKey())
                        ->where('type', $type)
                        ->exists();

                    if ($alreadyPosted) {
                        throw ApiException::unprocessable('This transaction was already posted to the ledger.');
                    }
                }

                $entry = JournalEntry::create([
                    'entry_number' => $this->nextEntryNumber(),
                    'event_id' => $event?->id,
                    'entry_date' => $date,
                    'memo' => $memo,
                    'type' => $type,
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
                        'session_id' => $sessionId,
                        'debit' => $line->side === 'debit' ? $line->amount : 0,
                        'credit' => $line->side === 'credit' ? $line->amount : 0,
                        'currency' => $currency ?? $event?->currency ?? 'KES',
                        'memo' => $line->memo,
                    ]);
                }

                return $entry->load('lines.account');
            });
        } catch (QueryException $e) {
            // Unique (reference_type, reference_id, type) violation —
            // this business event was already posted to the ledger.
            if (str_contains($e->getMessage(), 'UNIQUE constraint failed')
                || str_contains($e->getMessage(), 'Duplicate entry')) {
                throw ApiException::unprocessable('This transaction was already posted to the ledger.');
            }
            throw $e;
        }
    }

    /**
     * Sale split for a gross amount, honouring the configured
     * commission, VAT-on-commission, and processor fee percentages.
     * The platform absorbs the processor fee.
     *
     * @return array{collections: float, fee: float, payable: float, commission: float, vat: float}
     */
    public function saleSplit(float $gross): array
    {
        $commission = round($gross * (float) Settings::get('accounting.commission_percent') / 100, 2);
        $vat = round($commission * (float) Settings::get('accounting.vat_percent') / 100, 2);
        $fee = round($gross * (float) Settings::get('accounting.processor_fee_percent') / 100, 2);

        return [
            'collections' => round($gross - $fee, 2), // net actually received
            'fee' => $fee,
            'payable' => round($gross - $commission, 2),
            'commission' => round($commission - $vat, 2), // net of VAT
            'vat' => $vat,
        ];
    }

    /**
     * Posts the sale entry when an order is paid:
     * DR Collections (net of processor fee) + DR Processing Fees /
     * CR Host Payable / CR Commission (net of VAT) / CR VAT Payable.
     */
    public function recordSale(Order $order, ?User $actor = null): JournalEntry
    {
        $order->loadMissing(['event', 'session']);
        $gross = (float) $order->total;
        $s = $this->saleSplit($gross);

        $lines = [
            LedgerLine::debit('1000', $s['collections'], "Collections {$order->order_code}"),
        ];
        if ($s['fee'] > 0) {
            $lines[] = LedgerLine::debit('5000', $s['fee'], "M-Pesa fee {$order->order_code}");
        }
        $lines[] = LedgerLine::credit('1100', $s['payable'], "Host payable {$order->order_code}");
        if ($s['commission'] > 0) {
            $lines[] = LedgerLine::credit('4000', $s['commission'], "Commission {$order->order_code}");
        }
        if ($s['vat'] > 0) {
            $lines[] = LedgerLine::credit('2300', $s['vat'], "VAT {$order->order_code}");
        }

        return $this->post(
            $lines,
            "Ticket sale {$order->order_code} — {$order->event?->title}",
            $order->event,
            $order,
            $actor,
            $order->paid_at?->toDateString(),
            $order->currency,
            self::TYPE_SALE,
            $order->session_id,
        );
    }

    /**
     * Refund or chargeback — reverses the sale split pro-rata for the
     * refund amount. Each Refund row gets exactly one ledger entry.
     */
    public function recordRefund(Refund $refund, ?User $actor = null): JournalEntry
    {
        $refund->loadMissing('order.event', 'order.session');
        $order = $refund->order;
        $gross = (float) $order->total;
        $amount = (float) $refund->amount;
        $ratio = $gross > 0 ? $amount / $gross : 1.0;
        $s = $this->saleSplit($gross);

        $payablePart = round($s['payable'] * $ratio, 2);
        $commissionPart = round($s['commission'] * $ratio, 2);
        $vatPart = round($s['vat'] * $ratio, 2);
        // Collections leg takes the residual so the entry always balances.
        $collectionsPart = round($payablePart + $commissionPart + $vatPart, 2);

        $kind = $refund->kind === Refund::KIND_CHARGEBACK ? 'Chargeback' : 'Refund';
        $type = $refund->kind === Refund::KIND_CHARGEBACK
            ? self::TYPE_CHARGEBACK
            : self::TYPE_REFUND;

        $lines = [
            LedgerLine::debit('1100', $payablePart, "Reverse host payable {$order->order_code}"),
        ];
        if ($commissionPart > 0) {
            $lines[] = LedgerLine::debit('4000', $commissionPart, "Commission reversal {$order->order_code}");
        }
        if ($vatPart > 0) {
            $lines[] = LedgerLine::debit('2300', $vatPart, "VAT reversal {$order->order_code}");
        }
        $lines[] = LedgerLine::credit('1000', $collectionsPart, "{$kind} paid {$order->order_code}");

        return $this->post(
            $lines,
            "{$kind} {$order->order_code} — {$order->event?->title}",
            $order->event,
            $refund,
            $actor,
            now()->toDateString(),
            $order->currency,
            $type,
            $order->session_id,
        );
    }

    /**
     * Settles host payable out of the collections account.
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
            self::TYPE_PAYOUT,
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
            self::TYPE_EXPENSE,
        );
    }

    /**
     * Reverses a posted entry by creating a mirror-image entry that
     * references it. The original stays posted — voiding it too would
     * double-count the reversal. The pair nets to zero.
     */
    public function reverse(JournalEntry $entry, ?User $actor = null, ?string $reason = null): JournalEntry
    {
        if (! $entry->isPosted()) {
            throw ApiException::unprocessable("Entry {$entry->entry_number} is not posted.");
        }

        $entry->loadMissing(['lines.account', 'event']);

        $lines = $entry->lines->map(fn (JournalLine $l) => new LedgerLine(
            accountCode: $l->account->code,
            side: (float) $l->debit > 0 ? 'credit' : 'debit',
            amount: (float) max($l->debit, $l->credit),
            memo: 'Reversal',
        ))->all();

        return $this->post(
            $lines,
            'Reversal of '.$entry->entry_number.($reason ? " — {$reason}" : ''),
            $entry->event,
            $entry,
            $actor,
            now()->toDateString(),
            $entry->lines->first()?->currency,
            self::TYPE_REVERSAL,
        );
    }

    /** Sum of debits minus credits for an account, optionally scoped. */
    public function balance(
        string $accountCode,
        ?int $eventId = null,
        ?string $currency = null,
        ?int $sessionId = null,
    ): float {
        ChartOfAccounts::ensureSeeded();
        $account = ChartOfAccounts::find($accountCode);

        $query = JournalLine::query()
            ->join('journal_entries', 'journal_lines.journal_entry_id', '=', 'journal_entries.id')
            ->where('journal_lines.account_id', $account->id)
            ->where('journal_entries.status', JournalEntryStatus::Posted);

        if ($eventId !== null) {
            $query->where('journal_lines.event_id', $eventId);
        }
        if ($sessionId !== null) {
            $query->where('journal_lines.session_id', $sessionId);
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

    /** Rejects postings into a closed accounting period. */
    private function assertOpenPeriod(string $date): void
    {
        $lockedThrough = Settings::get('accounting.locked_through');
        if ($lockedThrough && $date <= $lockedThrough) {
            throw ApiException::unprocessable(
                "Accounting period is closed through {$lockedThrough}."
            );
        }
    }

    private function nextEntryNumber(): string
    {
        $last = JournalEntry::orderByDesc('id')->value('entry_number');
        $next = $last ? ((int) substr($last, 3)) + 1 : 1;

        return 'JE-'.str_pad((string) $next, 6, '0', STR_PAD_LEFT);
    }
}
