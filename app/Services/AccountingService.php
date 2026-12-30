<?php

namespace App\Services;

use App\Enums\AccountType;
use App\Enums\JournalEntryStatus;
use App\Models\Account;
use App\Models\Event;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Payout;
use App\Support\ChartOfAccounts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Read-side reporting over the ledger: account balances, trial balance,
 * income statement, aged payables — all filterable per event, currency,
 * session, entry type, or date range.
 */
class AccountingService
{
    public function __construct(private readonly LedgerService $ledger) {}

    /**
     * Every account with its signed balance for the scope.
     *
     * @return Collection<int, array{account: Account, debit: float, credit: float, balance: float, currency: ?string}>
     */
    public function trialBalance(?int $eventId = null, ?string $currency = null, ?int $sessionId = null): Collection
    {
        ChartOfAccounts::ensureSeeded();

        $lines = $this->balanceQuery($eventId, $currency, $sessionId)
            ->groupBy('accounts.id', 'accounts.code', 'accounts.name', 'accounts.type', 'journal_lines.currency')
            ->selectRaw('accounts.id, accounts.code, accounts.name, accounts.type')
            ->selectRaw('journal_lines.currency')
            ->selectRaw('COALESCE(SUM(journal_lines.debit),0) as total_debit')
            ->selectRaw('COALESCE(SUM(journal_lines.credit),0) as total_credit')
            ->get();

        return $lines->map(function ($row) {
            $debit = (float) $row->total_debit;
            $credit = (float) $row->total_credit;
            $type = AccountType::from($row->type);
            $balance = $type->isDebitNormal() ? $debit - $credit : $credit - $debit;

            return [
                'account' => new Account([
                    'id' => $row->id, 'code' => $row->code,
                    'name' => $row->name, 'type' => $type->value,
                ]),
                'debit' => $debit,
                'credit' => $credit,
                'balance' => round($balance, 2),
                'currency' => $row->currency,
            ];
        });
    }

    /**
     * Trial balance grouped per currency — mixing currencies in one
     * column of numbers is meaningless, so reports must never sum
     * across them.
     *
     * @return array<string, Collection>
     */
    public function trialBalanceByCurrency(?int $eventId = null): array
    {
        return $this->trialBalance($eventId)
            ->groupBy(fn ($row) => $row['currency'] ?? 'KES')
            ->all();
    }

    /**
     * Income statement: revenue credits minus expense debits.
     *
     * @return array{revenue: array, expenses: array, revenue_total: float, expense_total: float, net: float}
     */
    public function incomeStatement(?int $eventId = null, ?string $currency = null, ?int $sessionId = null): array
    {
        $rows = $this->trialBalance($eventId, $currency, $sessionId);

        return $this->shapeIncomeStatement($rows);
    }

    /** Income statement per currency. @return array<string, array> */
    public function incomeStatementByCurrency(?int $eventId = null): array
    {
        return $this->trialBalance($eventId)
            ->groupBy(fn ($row) => $row['currency'] ?? 'KES')
            ->map(fn (Collection $rows) => $this->shapeIncomeStatement($rows))
            ->all();
    }

    /** Journal entries with lines, newest first. */
    public function ledgerEntries(
        ?int $eventId = null,
        ?string $currency = null,
        ?string $type = null,
        ?int $sessionId = null,
        ?string $from = null,
        ?string $to = null,
    ) {
        return JournalEntry::query()
            ->with(['lines.account', 'lines.session:id,label', 'postedBy:id,name', 'reference'])
            ->when($eventId !== null, fn ($q) => $q->where('event_id', $eventId))
            ->when($type !== null, fn ($q) => $q->where('type', $type))
            ->when($sessionId !== null, fn ($q) => $q->whereHas('lines', fn ($l) => $l->where('session_id', $sessionId)))
            ->when($from !== null, fn ($q) => $q->whereDate('entry_date', '>=', $from))
            ->when($to !== null, fn ($q) => $q->whereDate('entry_date', '<=', $to))
            ->when($currency !== null, function ($q) use ($currency) {
                $q->whereHas('lines', fn ($l) => $l->where('currency', $currency));
            })
            ->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->paginate(25);
    }

    /** Net position per host-payable for an event, in the event currency. */
    public function hostPayableBalance(int $eventId, string $currency): float
    {
        return $this->ledger->balance('1100', $eventId, $currency);
    }

    /**
     * Aged payables — what the platform owes hosts, bucketed by how
     * long the balance has been outstanding. Pending payout requests
     * are aged by request date; unpaid event balances by days since
     * the event's last session.
     *
     * @return array{pending_payouts: array<string, array>, events: array<int, array>}
     */
    public function agedPayables(): array
    {
        // Bucket totals are per-currency — never sum across them.
        $buckets = [
            'current' => [], '1_30' => [], '31_60' => [], '60_plus' => [],
        ];
        $pendingByBucket = ['current' => [], '1_30' => [], '31_60' => [], '60_plus' => []];

        Payout::with(['event:id,title,currency', 'user:id,name'])
            ->where('status', 'pending')
            ->orderBy('created_at')
            ->get()
            ->each(function (Payout $payout) use (&$buckets, &$pendingByBucket) {
                $days = (int) $payout->created_at->diffInDays(now());
                $bucket = $days <= 7 ? 'current' : ($days <= 30 ? '1_30' : ($days <= 60 ? '31_60' : '60_plus'));
                $buckets[$bucket][$payout->currency] = ($buckets[$bucket][$payout->currency] ?? 0) + (float) $payout->amount;
                $pendingByBucket[$bucket][] = [
                    'id' => $payout->id,
                    'event' => $payout->event?->title,
                    'host' => $payout->user?->name,
                    'amount' => (float) $payout->amount,
                    'currency' => $payout->currency,
                    'age_days' => $days,
                ];
            });

        $events = Event::query()
            ->whereHas('orders', fn ($q) => $q->where('status', 'paid'))
            ->with('sessions:id,event_id,starts_at')
            ->get()
            ->map(function (Event $event) {
                $balance = $this->ledger->balance('1100', $event->id, $event->currency);
                if ($balance <= 0.005) {
                    return null;
                }
                $lastSession = $event->sessions->max('starts_at') ?? $event->starts_at;
                $days = $lastSession ? (int) Carbon::parse($lastSession)->diffInDays(now()) : 0;

                return [
                    'event_id' => $event->id,
                    'event' => $event->title,
                    'currency' => $event->currency,
                    'payable' => round($balance, 2),
                    'days_since_event' => max(0, $days),
                ];
            })
            ->filter()
            ->sortByDesc('payable')
            ->values();

        return [
            'pending_payouts' => [
                'totals' => collect($buckets)->map(
                    fn ($byCurrency) => collect($byCurrency)->map(fn ($v) => round($v, 2))->all()
                )->all(),
                'items' => $pendingByBucket,
            ],
            'unpaid_event_balances' => $events->all(),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /** CSV rows for the trial balance — one row per account+currency. */
    public function trialBalanceCsv(?int $eventId = null): string
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['code', 'account', 'type', 'currency', 'debit_total', 'credit_total', 'balance']);

        $this->trialBalance($eventId)->each(function (array $row) use ($out) {
            fputcsv($out, [
                $row['account']->code,
                $row['account']->name,
                $row['account']->type->value ?? $row['account']->type,
                $row['currency'] ?? '',
                number_format($row['debit'], 2, '.', ''),
                number_format($row['credit'], 2, '.', ''),
                number_format($row['balance'], 2, '.', ''),
            ]);
        });

        rewind($out);

        return stream_get_contents($out);
    }

    /** Shared posted-lines aggregation for trial balances. */
    private function balanceQuery(?int $eventId, ?string $currency, ?int $sessionId = null)
    {
        return JournalLine::query()
            ->join('journal_entries', 'journal_lines.journal_entry_id', '=', 'journal_entries.id')
            ->join('accounts', 'journal_lines.account_id', '=', 'accounts.id')
            ->where('journal_entries.status', JournalEntryStatus::Posted)
            ->when($eventId !== null, fn ($q) => $q->where('journal_lines.event_id', $eventId))
            ->when($currency !== null, fn ($q) => $q->where('journal_lines.currency', $currency))
            ->when($sessionId !== null, fn ($q) => $q->where('journal_lines.session_id', $sessionId));
    }

    /** @param Collection<int, array> $rows */
    private function shapeIncomeStatement(Collection $rows): array
    {
        $revenue = $rows->where('account.type', AccountType::Revenue);
        $expenses = $rows->where('account.type', AccountType::Expense);

        $revenueTotal = round($revenue->sum('balance'), 2);
        $expenseTotal = round($expenses->sum('balance'), 2);

        return [
            'revenue' => $revenue->values()->all(),
            'expenses' => $expenses->values()->all(),
            'revenue_total' => $revenueTotal,
            'expense_total' => $expenseTotal,
            'net' => round($revenueTotal - $expenseTotal, 2),
        ];
    }
}
