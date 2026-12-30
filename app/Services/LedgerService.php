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
use Illuminate\Support\Carbon;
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

    public const TYPE_PAYOUT_SETTLEMENT = 'payout_settlement';

    public const TYPE_REVENUE_RECOGNITION = 'revenue_recognition';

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
        $vatRate = (float) Settings::get('accounting.vat_percent');
        $fee = round($gross * (float) Settings::get('accounting.processor_fee_percent') / 100, 2);

        // vat_inclusive: the commission figure already contains VAT, so
        // back the tax out (vat = gross × rate/(100+rate)). Exclusive
        // (default): VAT is added on top of the net commission.
        $vat = Settings::get('accounting.vat_inclusive') === 'inclusive'
            ? round($commission * $vatRate / (100 + $vatRate), 2)
            : round($commission * $vatRate / 100, 2);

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
            // Accrual mode defers commission into 2400 until the event
            // occurs; cash mode recognises it immediately in 4000.
            $commissionAccount = Settings::get('accounting.revenue_recognition') === 'accrual'
                ? '2400'
                : '4000';
            $lines[] = LedgerLine::credit($commissionAccount, $s['commission'], "Commission {$order->order_code}");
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

        // Reverse commission out of whichever account the original sale
        // credited — 2400 while deferred (accrual), 4000 once earned.
        $commissionAccount = $this->commissionAccountFor($order);

        $kind = $refund->kind === Refund::KIND_CHARGEBACK ? 'Chargeback' : 'Refund';
        $type = $refund->kind === Refund::KIND_CHARGEBACK
            ? self::TYPE_CHARGEBACK
            : self::TYPE_REFUND;

        $lines = [
            LedgerLine::debit('1100', $payablePart, "Reverse host payable {$order->order_code}"),
        ];
        if ($commissionPart > 0) {
            $lines[] = LedgerLine::debit($commissionAccount, $commissionPart, "Commission reversal {$order->order_code}");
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
     * Approves a payout: DR Host Payable / CR Payouts in Transit (1200).
     * Money is not out of collections until settlement is confirmed.
     */
    public function recordPayout(Payout $payout, ?User $actor = null): JournalEntry
    {
        $payout->loadMissing('event');

        return $this->post(
            [
                LedgerLine::debit('1100', (float) $payout->amount, "Payout #{$payout->id}"),
                LedgerLine::credit('1200', (float) $payout->amount, "Payout in transit #{$payout->id}"),
            ],
            "Host payout approved #{$payout->id} — {$payout->event?->title}",
            $payout->event,
            $payout,
            $actor,
            $payout->paid_at?->toDateString(),
            $payout->currency,
            self::TYPE_PAYOUT,
        );
    }

    /**
     * Confirms the payout actually left mobile money:
     * DR Payouts in Transit / CR Collections.
     */
    public function recordPayoutSettlement(Payout $payout, ?User $actor = null): JournalEntry
    {
        $payout->loadMissing('event');

        return $this->post(
            [
                LedgerLine::debit('1200', (float) $payout->amount, "Payout settled #{$payout->id}"),
                LedgerLine::credit('1000', (float) $payout->amount, "Paid out #{$payout->id}"),
            ],
            "Host payout settled #{$payout->id} — {$payout->event?->title}",
            $payout->event,
            $payout,
            $actor,
            now()->toDateString(),
            $payout->currency,
            self::TYPE_PAYOUT_SETTLEMENT,
        );
    }

    /**
     * Moves deferred commission (2400) into earned revenue (4000) for
     * an event — run after the event's last session has ended. Safe to
     * call repeatedly: it recognises whatever deferred balance remains.
     */
    public function recognizeRevenue(Event $event, ?User $actor = null): ?JournalEntry
    {
        $deferred = $this->balance('2400', $event->id, $event->currency);

        if ($deferred <= 0.005) {
            return null;
        }

        $amount = round($deferred, 2);

        // Recognition is earned on the event's last day, not before.
        $lastSession = $event->sessions()->max('ends_at')
            ?? $event->sessions()->max('starts_at')
            ?? $event->starts_at;
        $entryDate = $lastSession ? Carbon::parse($lastSession)->toDateString() : now()->toDateString();
        if ($entryDate > now()->toDateString()) {
            $entryDate = now()->toDateString();
        }

        return $this->post(
            [
                LedgerLine::debit('2400', $amount, "Commission earned — {$event->title}"),
                LedgerLine::credit('4000', $amount, "Commission earned — {$event->title}"),
            ],
            "Revenue recognition — {$event->title}",
            $event,
            null,
            $actor,
            $entryDate,
            $event->currency,
            self::TYPE_REVENUE_RECOGNITION,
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

    /**
     * Which account holds this order's commission — inspect the original
     * sale entry (2400 deferred vs 4000 earned). Falls back to the
     * current revenue-recognition setting when no sale entry exists.
     */
    private function commissionAccountFor(Order $order): string
    {
        $saleEntry = JournalEntry::query()
            ->where('type', self::TYPE_SALE)
            ->where('reference_type', $order->getMorphClass())
            ->where('reference_id', $order->getKey())
            ->with('lines.account')
            ->first();

        if ($saleEntry) {
            foreach ($saleEntry->lines as $line) {
                if (in_array($line->account->code, ['4000', '2400'], true) && (float) $line->credit > 0) {
                    return $line->account->code;
                }
            }
        }

        return Settings::get('accounting.revenue_recognition') === 'accrual' ? '2400' : '4000';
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
