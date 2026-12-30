<?php

namespace App\Services;

use App\Enums\AccountType;
use App\Enums\JournalEntryStatus;
use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Support\ChartOfAccounts;
use Illuminate\Support\Collection;

/**
 * Read-side reporting over the ledger: account balances, trial balance,
 * and income statement — all filterable per event or platform-wide.
 */
class AccountingService
{
    public function __construct(private readonly LedgerService $ledger) {}

    /**
     * Every account with its signed balance for the scope.
     *
     * @return Collection<int, array{account: Account, debit: float, credit: float, balance: float}>
     */
    public function trialBalance(?int $eventId = null, ?string $currency = null): Collection
    {
        ChartOfAccounts::ensureSeeded();

        $lines = JournalLine::query()
            ->join('journal_entries', 'journal_lines.journal_entry_id', '=', 'journal_entries.id')
            ->join('accounts', 'journal_lines.account_id', '=', 'accounts.id')
            ->where('journal_entries.status', JournalEntryStatus::Posted)
            ->when($eventId !== null, fn ($q) => $q->where('journal_lines.event_id', $eventId))
            ->when($currency !== null, fn ($q) => $q->where('journal_lines.currency', $currency))
            ->groupBy('accounts.id', 'accounts.code', 'accounts.name', 'accounts.type')
            ->selectRaw('accounts.id, accounts.code, accounts.name, accounts.type')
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
            ];
        });
    }

    /**
     * Income statement: revenue credits minus expense debits.
     *
     * @return array{revenue: array, expenses: array, net: float}
     */
    public function incomeStatement(?int $eventId = null, ?string $currency = null): array
    {
        $rows = $this->trialBalance($eventId, $currency);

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

    /** Journal entries with lines, newest first. */
    public function ledgerEntries(?int $eventId = null, ?string $currency = null)
    {
        return JournalEntry::query()
            ->with(['lines.account', 'postedBy:id,name', 'reference'])
            ->when($eventId !== null, fn ($q) => $q->where('event_id', $eventId))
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
}
